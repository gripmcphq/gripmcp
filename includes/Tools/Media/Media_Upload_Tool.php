<?php
/**
 * Tool: wp_media_upload — add a file to the media library from a URL.
 *
 * Uses Remote_File (public addresses only) + wp_handle_sideload() rather than media_sideload_image(),
 * which only accepts images and fails opaquely on anything else. This path
 * handles any permitted MIME type and surfaces the real reason on failure.
 *
 * For a file the assistant already holds and that has no public URL, use
 * wp_media_upload_file instead.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Upload_Tool extends Abstract_Media_Tool {

	public function get_name(): string {
		return 'wp_media_upload';
	}

	public function get_title(): string {
		return __( 'Upload media from URL', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Download a file from a public URL and add it to the media library, generating image sizes automatically. Takes images, audio, video and documents (PDF, Office, OpenDocument) the site permits, from public internet addresses only. Use wp_media_upload_file instead when you hold the file yourself and it has no public URL — a user attachment, or an image you generated. Set "post_id" with "insert_into_post" to place it in that post or page in one step, and "set_featured" to make it the featured image.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'url' ),
			'properties'           => array(
				'url'              => array(
					'type'        => 'string',
					'description' => __( 'Publicly reachable http(s) URL of the file to import.', 'gripmcp' ),
				),
				'filename'         => array(
					'type'        => 'string',
					'description' => __( 'Override the stored filename, including extension. Useful when the URL has no clean filename.', 'gripmcp' ),
					'maxLength'   => 255,
				),
				'title'            => array(
					'type'        => 'string',
					'description' => __( 'Title for the attachment. Defaults to the filename.', 'gripmcp' ),
				),
				'alt'              => array(
					'type'        => 'string',
					'description' => __( 'Alt text (recommended for images).', 'gripmcp' ),
				),
				'caption'          => array(
					'type'        => 'string',
					'description' => __( 'Caption text.', 'gripmcp' ),
				),
				'description'      => array(
					'type'        => 'string',
					'description' => __( 'Long description for the attachment.', 'gripmcp' ),
				),
				'post_id'          => array(
					'type'        => 'integer',
					'description' => __( 'Attach the media to this post.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'insert_into_post' => array(
					'type'        => 'boolean',
					'description' => __( 'Also append the image or file to that post\'s content as a block, so it appears on the page. Use wp_media_insert afterwards if you need it somewhere other than the end.', 'gripmcp' ),
					'default'     => false,
				),
				'set_featured'     => array(
					'type'        => 'boolean',
					'description' => __( 'Set as the featured image of post_id.', 'gripmcp' ),
					'default'     => false,
				),
			),
		);
	}

	public function get_annotations(): array {
		return array_merge( parent::get_annotations(), array( 'openWorldHint' => true ) );
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$url = esc_url_raw( trim( (string) $arguments['url'] ) );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return $this->fail( __( 'That URL is not valid or is not permitted. It must be a publicly reachable http(s) address.', 'gripmcp' ) );
		}

		$post_id = isset( $arguments['post_id'] ) ? (int) $arguments['post_id'] : 0;

		$post_error = $this->post_target_error( $post_id, $context );
		if ( null !== $post_error ) {
			return $this->fail( $post_error );
		}

		// Check an explicit filename before spending a download on it.
		if ( isset( $arguments['filename'] ) ) {
			$name_error = $this->filename_error( (string) $arguments['filename'] );
			if ( null !== $name_error ) {
				return $this->fail( $name_error );
			}
		}

		$this->load_media_includes();

		// From public addresses only, each redirect checked too.
		$temp = Remote_File::download( $url, 60 );

		if ( is_wp_error( $temp ) ) {
			return $this->fail(
				sprintf(
					/* translators: %s: error message. */
					__( 'Could not download the file: %s', 'gripmcp' ),
					$temp->get_error_message()
				)
			);
		}

		$size = (int) filesize( $temp );
		$max  = $this->max_upload_bytes();

		if ( $size > $max ) {
			$this->cleanup( $temp );
			return $this->fail(
				sprintf(
					/* translators: 1: downloaded size, 2: maximum size. */
					__( 'That file is %1$s, which is over this site\'s %2$s upload limit.', 'gripmcp' ),
					size_format( $size, 1 ),
					size_format( $max )
				)
			);
		}

		$filename = $this->resolve_filename( $arguments, $url, $temp );

		// The name derived from the URL is attacker-influenced too.
		$name_error = $this->filename_error( $filename );
		if ( null !== $name_error ) {
			$this->cleanup( $temp );
			return $this->fail( $name_error );
		}

		$type_error = Remote_File::type_error( $temp, $filename );
		if ( null !== $type_error ) {
			$this->cleanup( $temp );
			return $this->fail( $type_error );
		}

		$attachment = $this->sideload_into_library( $temp, $filename, $arguments, $post_id );

		if ( is_wp_error( $attachment ) ) {
			return $this->fail( $attachment->get_error_message() );
		}

		$actions = $this->apply_post_actions( (int) $attachment['id'], $post_id, $arguments );

		$summary = sprintf(
			/* translators: 1: attachment id, 2: title. */
			__( 'Uploaded media #%1$d ("%2$s").', 'gripmcp' ),
			(int) $attachment['id'],
			(string) $attachment['title']
		);

		if ( $actions['inserted'] ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: post id. */
				__( 'Added it to the content of post %d.', 'gripmcp' ),
				$post_id
			);
		}

		if ( null !== $actions['warning'] ) {
			$summary .= ' ' . $actions['warning'];
		}

		return $this->data(
			array_merge(
				$attachment,
				array(
					'attached_to' => $post_id > 0 ? $post_id : null,
					'featured'    => $actions['featured'],
					'inserted'    => $actions['inserted'],
				)
			),
			$summary
		);
	}

	/**
	 * Work out a safe filename for the download.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param string               $url       Source URL.
	 * @param string               $temp      Temp file path.
	 */
	private function resolve_filename( array $arguments, string $url, string $temp ): string {
		if ( ! empty( $arguments['filename'] ) ) {
			return sanitize_file_name( (string) $arguments['filename'] );
		}

		// URLs without a usable filename (e.g. /image?id=5) still need one.
		return Media_Guard::download_name( $url, $temp, 'upload-' );
	}
}
