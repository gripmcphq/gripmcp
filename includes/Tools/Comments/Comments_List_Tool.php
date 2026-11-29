<?php
/**
 * Tool: wp_comments_list — browse and filter comments.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Comments;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Comments_List_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_comments_list';
	}

	public function get_title(): string {
		return __( 'List comments', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List comments, optionally filtered by status (approved, pending/hold, spam, trash) or by post. Use this to find comments awaiting moderation. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'comments';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'status'   => array(
					'type'        => 'string',
					'description' => __( 'Comment status filter.', 'gripmcp' ),
					'enum'        => array( 'all', 'approve', 'hold', 'spam', 'trash' ),
					'default'     => 'all',
				),
				'post_id'  => array(
					'type'        => 'integer',
					'description' => __( 'Only comments on this post.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'search'   => array(
					'type'        => 'string',
					'description' => __( 'Search comment content and author.', 'gripmcp' ),
				),
				'per_page' => array(
					'type'        => 'integer',
					'description' => __( 'Results per page (1-50).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 50,
					'default'     => 20,
				),
				'page'     => array(
					'type'        => 'integer',
					'description' => __( 'Page number.', 'gripmcp' ),
					'minimum'     => 1,
					'default'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'moderate_comments';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$per_page = (int) ( $arguments['per_page'] ?? 20 );
		$page     = (int) ( $arguments['page'] ?? 1 );

		$args = array(
			'status' => (string) ( $arguments['status'] ?? 'all' ),
			'number' => $per_page,
			'paged'  => $page,
		);

		if ( ! empty( $arguments['post_id'] ) ) {
			$args['post_id'] = (int) $arguments['post_id'];
		}
		if ( ! empty( $arguments['search'] ) ) {
			$args['search'] = (string) $arguments['search'];
		}

		$query    = new \WP_Comment_Query();
		$comments = $query->query( $args );

		$count_args           = $args;
		$count_args['number'] = 0;
		$count_args['paged']  = 0;
		$count_args['count']  = true;
		$total                = (int) ( new \WP_Comment_Query() )->query( $count_args );

		$items = array();
		foreach ( (array) $comments as $comment ) {
			$items[] = array(
				'id'          => (int) $comment->comment_ID,
				'post_id'     => (int) $comment->comment_post_ID,
				'post_title'  => Post_Presenter::title( (int) $comment->comment_post_ID ),
				// Stored as "O'Brien &amp; Co"; read as "O'Brien & Co".
				'author'      => Post_Presenter::decoded( (string) $comment->comment_author ),
				'author_email' => $context->user_can( 'moderate_comments' ) ? $comment->comment_author_email : null,
				'date'        => $comment->comment_date_gmt,
				'status'      => wp_get_comment_status( $comment ),
				'parent'      => (int) $comment->comment_parent,
				'content'     => wp_trim_words( (string) $comment->comment_content, 60 ),
			);
		}

		return $this->data(
			array(
				'comments' => $items,
				'total'    => $total,
				'page'     => $page,
			),
			sprintf(
				/* translators: 1: returned, 2: total. */
				__( 'Returned %1$d of %2$d comments.', 'gripmcp' ),
				count( $items ),
				$total
			)
		);
	}
}
