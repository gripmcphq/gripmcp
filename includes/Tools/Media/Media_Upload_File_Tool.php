<?php
/**
 * Tool: wp_media_upload_file — add a file to the media library from bytes the
 * assistant already holds, rather than from a URL.
 *
 * This is the path for a file the user attached to their chat, or an image the
 * assistant generated: there is no public URL for wp_media_upload to fetch, so
 * the content arrives base64-encoded in the call itself.
 *
 * Large files are sent in parts. A first call with `more: true` opens a session
 * and returns an `upload_id`; each following call appends to the same temporary
 * file; the call that omits `more` (or sets it false) finalizes and creates the
 * attachment. The partial file lives outside the media library until then, so
 * an abandoned upload never appears as a broken attachment.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Upload_File_Tool extends Abstract_Media_Tool {

	/**
	 * Prefix for the transient holding an in-progress upload session.
	 */
	private const SESSION_PREFIX = 'gripmcp_media_part_';

	/**
	 * Prefix for the on-disk partial file. Kept distinctive so the sweep below
	 * can only ever remove files this tool created.
	 */
	private const PART_PREFIX = 'gripmcp-part-';

	/**
	 * How long an interrupted upload session stays resumable.
	 */
	private const SESSION_TTL = HOUR_IN_SECONDS;

	/**
	 * Age at which an abandoned partial file is swept from the temp directory.
	 */
	private const SWEEP_AGE = DAY_IN_SECONDS;

	/**
	 * Arguments that describe the attachment rather than carry its bytes. Any
	 * part of a multi-part upload may send them, so each part's are kept in
	 * the session, and the latest value of each applies when the upload ends.
	 */
	private const META_FIELDS = array( 'title', 'alt', 'caption', 'description', 'post_id', 'insert_into_post', 'set_featured' );

	/**
	 * Base64 text: the standard alphabet, padding only at the very end.
	 */
	private const BASE64_PATTERN = '#^[A-Za-z0-9+/]*+={0,2}$#';

	public function get_name(): string {
		return 'wp_media_upload_file';
	}

	public function get_title(): string {
		return __( 'Upload file to media library', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Upload a file you already hold — one the user attached to the conversation, or an image you generated — straight into the WordPress media library by sending its bytes base64-encoded. Use this whenever there is no public URL to fetch from; use wp_media_upload instead when the file is already reachable at an http(s) address. Give "filename" with a real extension: WordPress decides the file type from it, and the contents are verified against it. Set "post_id" with "insert_into_post" to place the image or file in that post or page in one step, and "set_featured" to make it the featured image. For anything over roughly 1 MB, send it in parts: call once with "more": true to get an "upload_id", pass that id on each following call, and omit "more" on the last part to finish. The base64 text may be split anywhere, and title, alt text, post_id and the other details may come with any part. Executable and scriptable types (PHP, HTML, JS, SVG and similar) are refused.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'filename'         => array(
					'type'        => 'string',
					'description' => __( 'Filename to store, including its extension, e.g. "team-photo.jpg". Required when starting an upload; ignored on later parts. A data: URI prefix on "data" is accepted but the extension here still decides the type.', 'gripmcp' ),
					'maxLength'   => 255,
				),
				'data'             => array(
					'type'        => 'string',
					'description' => __( 'The file content, base64-encoded. A "data:<mime>;base64," prefix is stripped if present. When sending in parts, this is one piece of the base64 text: the pieces are joined in the order sent and decoded as one, so a piece may end anywhere.', 'gripmcp' ),
				),
				'upload_id'        => array(
					'type'        => 'string',
					'description' => __( 'Identifier returned by the first part of a multi-part upload. Pass it on every following part, including the final one.', 'gripmcp' ),
					'maxLength'   => 64,
				),
				'more'             => array(
					'type'        => 'boolean',
					'description' => __( 'True if more parts follow. Leave unset or false on a single-shot upload and on the final part, which is what actually creates the attachment.', 'gripmcp' ),
					'default'     => false,
				),
				'title'            => array(
					'type'        => 'string',
					'description' => __( 'Title for the attachment. Defaults to the filename without its extension.', 'gripmcp' ),
				),
				'alt'              => array(
					'type'        => 'string',
					'description' => __( 'Alt text. Write real descriptive text for images — it is what screen readers announce.', 'gripmcp' ),
				),
				'caption'          => array(
					'type'        => 'string',
					'description' => __( 'Caption text, shown under the image when inserted into a post.', 'gripmcp' ),
				),
				'description'      => array(
					'type'        => 'string',
					'description' => __( 'Long description stored on the attachment.', 'gripmcp' ),
				),
				'post_id'          => array(
					'type'        => 'integer',
					'description' => __( 'Attach the media to this post or page.', 'gripmcp' ),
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

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$upload_id = isset( $arguments['upload_id'] ) ? $this->sanitize_upload_id( (string) $arguments['upload_id'] ) : '';
		$more      = ! empty( $arguments['more'] );

		if ( isset( $arguments['upload_id'] ) && '' === $upload_id ) {
			return $this->fail( __( 'That upload_id is not in the expected format. Use the value returned by the first part of the upload.', 'gripmcp' ) );
		}

		$post_id = isset( $arguments['post_id'] ) ? (int) $arguments['post_id'] : 0;

		$post_error = $this->post_target_error( $post_id, $context );
		if ( null !== $post_error ) {
			return $this->fail( $post_error );
		}

		$encoded = $this->clean_base64( isset( $arguments['data'] ) ? (string) $arguments['data'] : '' );

		if ( is_wp_error( $encoded ) ) {
			return $this->fail( $encoded->get_error_message() );
		}

		if ( '' !== $upload_id ) {
			return $this->continue_session( $upload_id, $encoded, $more, $arguments, $context );
		}

		if ( '' === $encoded ) {
			return $this->fail( __( 'No file content was supplied. Send the file base64-encoded in "data".', 'gripmcp' ) );
		}

		$filename = isset( $arguments['filename'] ) ? (string) $arguments['filename'] : '';

		$name_error = $this->filename_error( $filename );
		if ( null !== $name_error ) {
			return $this->fail( $name_error );
		}

		if ( $more ) {
			return $this->start_session( $filename, $encoded, $arguments, $context );
		}

		$bytes = $this->decode( $encoded );

		if ( is_wp_error( $bytes ) ) {
			return $this->fail( $bytes->get_error_message() );
		}

		return $this->store( $filename, $bytes, $arguments, $post_id );
	}

	/**
	 * Single-shot upload: write the bytes to a temp file and sideload them.
	 *
	 * @param string               $filename  Filename.
	 * @param string               $bytes     Raw file content.
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param int                  $post_id   Target post, or 0.
	 */
	private function store( string $filename, string $bytes, array $arguments, int $post_id ): Tool_Result {
		$max = $this->max_upload_bytes();

		if ( strlen( $bytes ) > $max ) {
			return $this->fail( $this->too_large_message( strlen( $bytes ), $max ) );
		}

		$temp = $this->write_temp_file( $bytes );

		if ( is_wp_error( $temp ) ) {
			return $this->fail( $temp->get_error_message() );
		}

		return $this->finish( $temp, $filename, $arguments, $post_id );
	}

	/**
	 * Open a multi-part upload session and write its first part.
	 *
	 * @param string               $filename  Filename.
	 * @param string               $encoded   First part, as cleaned base64 text.
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request_Context      $context   Context.
	 */
	private function start_session( string $filename, string $encoded, array $arguments, Request_Context $context ): Tool_Result {
		list( $aligned, $carry ) = self::split_aligned( $encoded );

		$bytes = '' === $aligned ? '' : $this->decode( $aligned );

		if ( is_wp_error( $bytes ) ) {
			return $this->fail( $bytes->get_error_message() );
		}

		$max = $this->max_upload_bytes();

		if ( strlen( $bytes ) > $max ) {
			return $this->fail( $this->too_large_message( strlen( $bytes ), $max ) );
		}

		$this->sweep_abandoned_parts();

		$upload_id = wp_generate_password( 24, false, false );
		$path      = $this->part_path( $upload_id );

		$written = file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( false === $written ) {
			return $this->fail( __( 'Could not open a temporary file for the upload. The server\'s temp directory may not be writable.', 'gripmcp' ) );
		}

		set_transient(
			self::SESSION_PREFIX . $upload_id,
			array(
				'user_id'  => $context->user_id(),
				'filename' => $filename,
				'path'     => $path,
				'bytes'    => strlen( $bytes ),
				'carry'    => $carry,
				'meta'     => self::meta_of( $arguments ),
			),
			self::SESSION_TTL
		);

		return $this->data(
			array(
				'upload_id'      => $upload_id,
				'filename'       => $filename,
				'bytes_received' => strlen( $bytes ),
				'complete'       => false,
			),
			sprintf(
				/* translators: 1: bytes received, 2: upload id. */
				__( 'Started a multi-part upload (%1$d bytes so far). Send the next part with "upload_id": "%2$s", and omit "more" on the final part to finish.', 'gripmcp' ),
				strlen( $bytes ),
				$upload_id
			)
		);
	}

	/**
	 * Append to an existing session, finalizing it when no more parts follow.
	 *
	 * @param string               $upload_id Session id.
	 * @param string               $encoded   This part, as cleaned base64 text.
	 * @param bool                 $more      Whether further parts follow.
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request_Context      $context   Context.
	 */
	private function continue_session( string $upload_id, string $encoded, bool $more, array $arguments, Request_Context $context ): Tool_Result {
		$key     = self::SESSION_PREFIX . $upload_id;
		$session = get_transient( $key );

		if ( ! is_array( $session ) || empty( $session['path'] ) ) {
			return $this->fail( __( 'That upload session is unknown or has expired — sessions last one hour. Start the upload again from the first part.', 'gripmcp' ) );
		}

		// A session belongs to the user who opened it. Without this, knowing an
		// id would be enough to append to, or hijack, someone else's upload.
		if ( (int) ( $session['user_id'] ?? 0 ) !== $context->user_id() ) {
			return $this->fail( __( 'That upload session belongs to a different user.', 'gripmcp' ) );
		}

		$path = (string) $session['path'];

		if ( ! file_exists( $path ) ) {
			delete_transient( $key );
			return $this->fail( __( 'The partial upload file is no longer on the server. Start the upload again from the first part.', 'gripmcp' ) );
		}

		// The characters left over from the previous part start this one.
		$encoded = (string) ( $session['carry'] ?? '' ) . $encoded;

		if ( 1 !== preg_match( self::BASE64_PATTERN, $encoded ) ) {
			return $this->fail( $this->invalid_base64_message() );
		}

		list( $aligned, $carry ) = $more ? self::split_aligned( $encoded ) : array( $encoded, '' );

		$bytes = '' === $aligned ? '' : $this->decode( $aligned );

		if ( is_wp_error( $bytes ) ) {
			return $this->fail( $bytes->get_error_message() );
		}

		$meta = array_merge( (array) ( $session['meta'] ?? array() ), self::meta_of( $arguments ) );

		// The post may have been named on an earlier part, so it is checked
		// again now, before anything is written.
		$post_id = (int) ( $meta['post_id'] ?? 0 );

		if ( ! $more ) {
			$post_error = $this->post_target_error( $post_id, $context );
			if ( null !== $post_error ) {
				return $this->fail( $post_error );
			}
		}

		$total = (int) ( $session['bytes'] ?? 0 ) + strlen( $bytes );
		$max   = $this->max_upload_bytes();

		if ( $total > $max ) {
			$this->discard_session( $key, $path );
			return $this->fail( $this->too_large_message( $total, $max ) );
		}

		if ( '' !== $bytes ) {
			$appended = file_put_contents( $path, $bytes, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			if ( false === $appended ) {
				$this->discard_session( $key, $path );
				return $this->fail( __( 'Could not write the next part to the temporary file. The upload has been discarded; start again from the first part.', 'gripmcp' ) );
			}
		}

		$session['bytes'] = $total;
		$session['carry'] = $carry;
		$session['meta']  = $meta;

		if ( $more ) {
			set_transient( $key, $session, self::SESSION_TTL );

			return $this->data(
				array(
					'upload_id'      => $upload_id,
					'filename'       => (string) $session['filename'],
					'bytes_received' => $total,
					'complete'       => false,
				),
				sprintf(
					/* translators: %d: bytes received so far. */
					__( 'Part received (%d bytes so far). Send the next part with the same upload_id, and omit "more" on the final part to finish.', 'gripmcp' ),
					$total
				)
			);
		}

		delete_transient( $key );

		return $this->finish( $path, (string) $session['filename'], array_merge( $arguments, $meta ), $post_id );
	}

	/**
	 * Create the attachment from a completed temp file and apply post actions.
	 *
	 * @param string               $path      Temp file path.
	 * @param string               $filename  Filename.
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param int                  $post_id   Target post, or 0.
	 */
	private function finish( string $path, string $filename, array $arguments, int $post_id ): Tool_Result {
		$attachment = $this->sideload_into_library( $path, $filename, $arguments, $post_id );

		if ( is_wp_error( $attachment ) ) {
			// sideload_into_library() removes the temp file on every failure path.
			return $this->fail( $attachment->get_error_message() );
		}

		$actions = $this->apply_post_actions( (int) $attachment['id'], $post_id, $arguments );

		$payload = array_merge(
			$attachment,
			array(
				'attached_to' => $post_id > 0 ? $post_id : null,
				'featured'    => $actions['featured'],
				'inserted'    => $actions['inserted'],
				'complete'    => true,
			)
		);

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

		return $this->data( $payload, $summary );
	}

	/**
	 * Clean a base64 payload, tolerating a data: URI wrapper and whitespace,
	 * and check it before anything is decoded.
	 *
	 * The encoded length is checked here so an oversized payload is refused
	 * without first materialising it in memory.
	 *
	 * @param string $data Encoded content.
	 * @return string|\WP_Error Base64 text, or '' when none was sent.
	 */
	private function clean_base64( string $data ) {
		if ( '' === $data ) {
			return '';
		}

		// "data:image/png;base64,AAAA..." — take what follows the comma.
		if ( 0 === strpos( $data, 'data:' ) ) {
			$comma = strpos( $data, ',' );
			$data  = false === $comma ? '' : substr( $data, $comma + 1 );
		}

		// Some clients wrap long base64 at a fixed column.
		$data = preg_replace( '/\s+/', '', $data );
		$data = null === $data ? '' : $data;

		if ( '' === $data ) {
			return new \WP_Error( 'gripmcp_media_data', __( 'The "data" value contained no base64 content once its prefix was removed.', 'gripmcp' ) );
		}

		if ( 1 !== preg_match( self::BASE64_PATTERN, $data ) ) {
			return new \WP_Error( 'gripmcp_media_data', $this->invalid_base64_message() );
		}

		$max = $this->max_upload_bytes();

		// 4 base64 characters carry 3 bytes; compare before allocating.
		if ( (int) ( strlen( $data ) / 4 * 3 ) > $max ) {
			return new \WP_Error( 'gripmcp_media_data', $this->too_large_message( (int) ( strlen( $data ) / 4 * 3 ), $max ) );
		}

		return $data;
	}

	/**
	 * Decode base64 text that clean_base64() has already checked.
	 *
	 * @param string $encoded Base64 text.
	 * @return string|\WP_Error Raw bytes.
	 */
	private function decode( string $encoded ) {
		$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		if ( false === $decoded || '' === $decoded ) {
			return new \WP_Error( 'gripmcp_media_data', $this->invalid_base64_message() );
		}

		return $decoded;
	}

	/**
	 * Split base64 text after its last whole group of four characters.
	 *
	 * Only whole groups decode to whole bytes. Decoding a part that ends
	 * mid-group would drop its last bits and shift every byte after it, so the
	 * leftover characters wait in the session and start the next part.
	 *
	 * @param string $encoded Base64 text.
	 * @return array{0:string, 1:string} Text to decode now, and the leftover.
	 */
	private static function split_aligned( string $encoded ): array {
		$cut = strlen( $encoded ) - strlen( $encoded ) % 4;

		return array( substr( $encoded, 0, $cut ), (string) substr( $encoded, $cut ) );
	}

	/**
	 * The attachment details sent with one call.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @return array<string, mixed>
	 */
	private static function meta_of( array $arguments ): array {
		return array_intersect_key( $arguments, array_flip( self::META_FIELDS ) );
	}

	private function invalid_base64_message(): string {
		return __( 'The "data" value is not valid base64. Send the raw file bytes base64-encoded, with no additional escaping. When sending in parts, send consecutive pieces of one base64 text.', 'gripmcp' );
	}

	/**
	 * Write bytes to a fresh temp file.
	 *
	 * @param string $bytes Content.
	 * @return string|\WP_Error Path.
	 */
	private function write_temp_file( string $bytes ) {
		$this->load_media_includes();

		$path = wp_tempnam( 'gripmcp-upload' );

		if ( ! $path ) {
			return new \WP_Error(
				'gripmcp_media_temp',
				__( 'Could not create a temporary file for the upload. The server\'s temp directory may not be writable.', 'gripmcp' )
			);
		}

		$written = file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( false === $written ) {
			$this->cleanup( $path );
			return new \WP_Error(
				'gripmcp_media_temp',
				__( 'Could not write the uploaded bytes to a temporary file.', 'gripmcp' )
			);
		}

		return $path;
	}

	/**
	 * Path of the partial file for a session.
	 *
	 * @param string $upload_id Sanitized session id.
	 */
	private function part_path( string $upload_id ): string {
		return get_temp_dir() . self::PART_PREFIX . $upload_id . '.tmp';
	}

	/**
	 * Session ids are alphanumeric only, so they can be pasted into a path.
	 *
	 * @param string $upload_id Raw id.
	 * @return string Sanitized id, or '' when the input is not a valid id.
	 */
	private function sanitize_upload_id( string $upload_id ): string {
		$upload_id = trim( $upload_id );

		return preg_match( '/^[A-Za-z0-9]{8,64}$/', $upload_id ) ? $upload_id : '';
	}

	/**
	 * Drop a session and its partial file.
	 *
	 * @param string $key  Transient key.
	 * @param string $path Partial file path.
	 */
	private function discard_session( string $key, string $path ): void {
		delete_transient( $key );
		$this->cleanup( $path );
	}

	/**
	 * Remove partial files left by uploads that were never finished.
	 *
	 * Transients expire on their own, but the file they point at does not, and
	 * nothing else in WordPress cleans the temp directory. Only files matching
	 * this tool's own prefix are considered.
	 */
	private function sweep_abandoned_parts(): void {
		$matches = glob( get_temp_dir() . self::PART_PREFIX . '*.tmp' );

		if ( ! is_array( $matches ) ) {
			return;
		}

		$cutoff = time() - self::SWEEP_AGE;

		foreach ( $matches as $file ) {
			$modified = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

			if ( false !== $modified && $modified < $cutoff ) {
				$this->cleanup( $file );
			}
		}
	}

	/**
	 * Consistent "too large" wording, with sizes a human can read.
	 *
	 * @param int $size Attempted size in bytes.
	 * @param int $max  Ceiling in bytes.
	 */
	private function too_large_message( int $size, int $max ): string {
		return sprintf(
			/* translators: 1: attempted size, 2: maximum size. */
			__( 'That file is %1$s, which is over this site\'s %2$s upload limit. Resize or compress it, or ask an administrator to raise the limit.', 'gripmcp' ),
			size_format( $size, 1 ),
			size_format( $max )
		);
	}
}
