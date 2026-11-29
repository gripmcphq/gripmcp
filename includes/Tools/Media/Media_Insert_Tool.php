<?php
/**
 * Tool: wp_media_insert — place an existing media item into a post or page.
 *
 * Uploading a file only puts it in the library; it does not make it appear on
 * any page. This writes the corresponding block into the post body, matching
 * the markup the block editor itself would produce, so the image stays
 * editable rather than arriving as an inert lump of HTML.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Licensing\Plans;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Insert_Tool extends Abstract_Media_Tool {

	public function get_name(): string {
		return 'wp_media_insert';
	}

	public function get_title(): string {
		return __( 'Insert media into a post', 'gripmcp' );
	}

	public function get_description(): string {
		return Plans::tool_allowed( 'wp_builder_insert' )
			? __( 'Place a media item that is already in the library into a post or page so it appears on the published page. Images become a core image block and other files a file block, matching what the editor would produce; a post whose body is classic HTML gets plain HTML instead. By default the media is appended to the end — use "position" with "anchor" to put it next to specific existing text. Get the attachment id from wp_media_upload_file, wp_media_upload, or wp_media_list. This writes to the post body only: Elementor and Beaver Builder pages store their layout elsewhere, so the change will not show on those, and on WPBakery or Divi pages it would land outside the layout — use wp_builder_insert with an image module there instead.', 'gripmcp' )
			: __( 'Place a media item that is already in the library into a post or page so it appears on the published page. Images become a core image block and other files a file block, matching what the editor would produce; a post whose body is classic HTML gets plain HTML instead. By default the media is appended to the end — use "position" with "anchor" to put it next to specific existing text. Get the attachment id from wp_media_upload_file, wp_media_upload, or wp_media_list. This writes to the post body only: Elementor and Beaver Builder pages store their layout elsewhere, so the change will not show on those, and on WPBakery or Divi pages it would land outside the layout — there the person adds the image in the page builder itself.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id', 'attachment_id' ),
			'properties'           => array(
				'post_id'       => array(
					'type'        => 'integer',
					'description' => __( 'The post or page to insert into.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'attachment_id' => array(
					'type'        => 'integer',
					'description' => __( 'The media item to insert.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'position'      => array(
					'type'        => 'string',
					'description' => __( 'Where to put it. "append" (default) adds it at the end, "prepend" at the start. "before", "after" and "replace" act on the text given in "anchor": the media goes before or after the paragraph (or other block) containing that text, never inside it. "replace" swaps out the whole paragraph when the anchor is all of its text, and otherwise removes the anchor and places the media just after that paragraph.', 'gripmcp' ),
					'enum'        => array( 'append', 'prepend', 'before', 'after', 'replace' ),
					'default'     => 'append',
				),
				'anchor'        => array(
					'type'        => 'string',
					'description' => __( 'Existing text in the post to position against, required for "before", "after" and "replace". It must appear exactly once, so include enough surrounding text to be unique. Use "replace" with a placeholder such as [IMAGE HERE] to drop the media into a spot you left for it.', 'gripmcp' ),
				),
				'size'          => array(
					'type'        => 'string',
					'description' => __( 'Registered image size to display. Defaults to "large". Ignored for non-image files.', 'gripmcp' ),
					'default'     => 'large',
				),
				'align'         => array(
					'type'        => 'string',
					'description' => __( 'Alignment of the image block.', 'gripmcp' ),
					'enum'        => array( 'none', 'left', 'center', 'right', 'wide', 'full' ),
					'default'     => 'none',
				),
				'caption'       => array(
					'type'        => 'string',
					'description' => __( 'Caption shown beneath the image. Defaults to no caption; it does not fall back to the attachment\'s stored caption.', 'gripmcp' ),
				),
				'alt'           => array(
					'type'        => 'string',
					'description' => __( 'Override the alt text for this placement. Defaults to the alt text stored on the attachment.', 'gripmcp' ),
				),
				'link_to'       => array(
					'type'        => 'string',
					'description' => __( 'What clicking the image does: nothing, open the full-size file, or go to the attachment page.', 'gripmcp' ),
					'enum'        => array( 'none', 'media', 'attachment' ),
					'default'     => 'none',
				),
				'format'        => array(
					'type'        => 'string',
					'description' => __( 'Markup style. "auto" (default) matches the post: block markup for a block post or an empty one, classic HTML otherwise.', 'gripmcp' ),
					'enum'        => array( 'auto', 'blocks', 'html' ),
					'default'     => 'auto',
				),
				'set_featured'  => array(
					'type'        => 'boolean',
					'description' => __( 'Also set this image as the post\'s featured image.', 'gripmcp' ),
					'default'     => false,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$post_id       = (int) $arguments['post_id'];
		$attachment_id = (int) $arguments['attachment_id'];

		$post_error = $this->post_target_error( $post_id, $context );
		if ( null !== $post_error ) {
			return $this->fail( $post_error );
		}

		$attachment = get_post( $attachment_id );

		if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
			return $this->fail(
				sprintf(
					/* translators: %d: attachment id. */
					__( 'No media item found with id %d. Use wp_media_list to find the right id.', 'gripmcp' ),
					$attachment_id
				)
			);
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return $this->fail(
				sprintf(
					/* translators: %d: post id. */
					__( 'No post or page found with id %d.', 'gripmcp' ),
					$post_id
				)
			);
		}

		// The image would land in a body visitors never see.
		if ( Elementor_Support::builds( $post_id ) ) {
			return $this->fail( Elementor_Support::image_note( $post_id ) );
		}

		$format = $this->resolve_format( $post, (string) ( $arguments['format'] ?? 'auto' ) );

		$markup = $this->build_embed_markup(
			$attachment_id,
			array(
				'format'  => $format,
				'size'    => (string) ( $arguments['size'] ?? 'large' ),
				'align'   => (string) ( $arguments['align'] ?? 'none' ),
				'link_to' => (string) ( $arguments['link_to'] ?? 'none' ),
				'alt'     => isset( $arguments['alt'] ) ? (string) $arguments['alt'] : '',
				'caption' => isset( $arguments['caption'] ) ? (string) $arguments['caption'] : '',
			)
		);

		$spliced = $this->splice_into_post(
			$post,
			$markup,
			(string) ( $arguments['position'] ?? 'append' ),
			isset( $arguments['anchor'] ) ? (string) $arguments['anchor'] : ''
		);

		if ( is_wp_error( $spliced ) ) {
			return $this->fail( $spliced->get_error_message() );
		}

		$featured = false;
		$summary  = sprintf(
			/* translators: 1: attachment id, 2: post id, 3: position. */
			__( 'Inserted media #%1$d into post %2$d (%3$s).', 'gripmcp' ),
			$attachment_id,
			$post_id,
			(string) ( $arguments['position'] ?? 'append' )
		);

		if ( ! empty( $arguments['set_featured'] ) ) {
			$made     = self::set_featured( $post_id, $attachment_id );
			$featured = true === $made;

			if ( is_string( $made ) ) {
				$summary .= ' ' . $made;
			}
		}

		return $this->data(
			array_merge(
				$spliced,
				array(
					'attachment_id' => $attachment_id,
					'format'        => $format,
					'featured'      => $featured,
					'markup'        => $markup,
				)
			),
			$summary
		);
	}
}
