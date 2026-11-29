<?php
/**
 * Tool: wp_media_list — browse the media library.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_List_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_media_list';
	}

	public function get_title(): string {
		return __( 'List media', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List items in the media library, optionally filtered by MIME type or search term. Returns attachment ids and URLs usable as featured images or in post content. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'media';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'search'    => array(
					'type'        => 'string',
					'description' => __( 'Search filenames, titles, and captions.', 'gripmcp' ),
				),
				'mime_type' => array(
					'type'        => 'string',
					'description' => __( 'Filter by MIME type or prefix, e.g. "image", "image/png", "application/pdf".', 'gripmcp' ),
				),
				'per_page'  => array(
					'type'        => 'integer',
					'description' => __( 'Results per page (1-50).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 50,
					'default'     => 20,
				),
				'page'      => array(
					'type'        => 'integer',
					'description' => __( 'Page number.', 'gripmcp' ),
					'minimum'     => 1,
					'default'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'upload_files';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => (int) ( $arguments['per_page'] ?? 20 ),
			'paged'          => (int) ( $arguments['page'] ?? 1 ),
		);

		if ( ! empty( $arguments['search'] ) ) {
			$args['s'] = (string) $arguments['search'];
		}
		if ( ! empty( $arguments['mime_type'] ) ) {
			$args['post_mime_type'] = (string) $arguments['mime_type'];
		}

		$query = new \WP_Query( $args );
		$items = array();

		foreach ( $query->posts as $post ) {
			$meta    = wp_get_attachment_metadata( $post->ID );
			$items[] = array(
				'id'        => (int) $post->ID,
				'title'     => Post_Presenter::title( $post ),
				'filename'  => wp_basename( (string) get_attached_file( $post->ID ) ),
				'url'       => wp_get_attachment_url( $post->ID ),
				'mime_type' => $post->post_mime_type,
				'alt'       => get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
				'width'     => $meta['width'] ?? null,
				'height'    => $meta['height'] ?? null,
				'date'      => $post->post_date_gmt,
			);
		}

		return $this->data(
			array(
				'items'       => $items,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
				'page'        => (int) ( $arguments['page'] ?? 1 ),
			),
			sprintf(
				/* translators: 1: returned, 2: total. */
				__( 'Returned %1$d of %2$d media items.', 'gripmcp' ),
				count( $items ),
				(int) $query->found_posts
			)
		);
	}
}
