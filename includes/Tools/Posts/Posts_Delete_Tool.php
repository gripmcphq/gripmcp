<?php
/**
 * Tool: wp_posts_delete — trash or permanently delete a post.
 *
 * Annotated destructive; hidden unless "allow destructive tools" is enabled in
 * settings. Trashing is reversible; force delete is not. Without force an
 * item of any type is trashed or refused (Post_Trash), never deleted for
 * good, as the REST API does: wp_delete_post() alone trashes only posts and
 * pages.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Posts;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Posts_Delete_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_posts_delete';
	}

	public function get_title(): string {
		return __( 'Delete a post', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Move a post, page or other content item (an Elementor template, a custom type) to the trash, where it can be restored, or permanently delete it with force=true (irreversible). An item WordPress keeps no trash for is refused without force.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'content';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id'    => array(
					'type'        => 'integer',
					'description' => __( 'The post id to delete.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'force' => array(
					'type'        => 'boolean',
					'description' => __( 'If true, permanently delete instead of trashing. Irreversible.', 'gripmcp' ),
					'default'     => false,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'delete_posts';
	}

	protected function is_destructive(): bool {
		return true;
	}

	/**
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 * @return true|\WP_Error
	 */
	public function preflight( array $arguments, Request_Context $context ) {
		$id   = (int) ( $arguments['id'] ?? 0 );
		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error(
				'gripmcp_not_found',
				sprintf(
					/* translators: %d: post id. */
					__( 'No post found with id %d.', 'gripmcp' ),
					$id
				)
			);
		}

		if ( ! $context->user_can( 'delete_post', $id ) ) {
			return new \WP_Error( 'gripmcp_forbidden', __( 'You do not have permission to delete this post.', 'gripmcp' ) );
		}

		// An order is trashed or deleted by WooCommerce, with its refunds,
		// items and customer records.
		$change = Post_Access::change_error( $post, Post_Access::CHANGE_DELETE );
		if ( '' !== $change ) {
			return new \WP_Error( 'gripmcp_forbidden', $change );
		}

		// Without force: the trash or nothing, as the REST API does.
		if ( empty( $arguments['force'] ) ) {
			$problem = Post_Trash::problem( $post );
			if ( '' !== $problem ) {
				return new \WP_Error( 'gripmcp_no_trash', $problem );
			}
		}

		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$check = $this->preflight( $arguments, $context );
		if ( is_wp_error( $check ) ) {
			return $this->fail( $check->get_error_message() );
		}

		$id     = (int) $arguments['id'];
		$force  = ! empty( $arguments['force'] );
		$result = $force ? wp_delete_post( $id, true ) : wp_trash_post( $id );

		if ( ! $result ) {
			return $this->fail(
				sprintf(
					/* translators: %d: post id. */
					__( 'Failed to delete post %d.', 'gripmcp' ),
					$id
				)
			);
		}

		return $this->data(
			array(
				'id'      => $id,
				'deleted' => true,
				'force'   => $force,
			),
			$force
				? sprintf( /* translators: %d: post id. */ __( 'Permanently deleted post %d.', 'gripmcp' ), $id )
				: sprintf( /* translators: %d: post id. */ __( 'Moved post %d to trash.', 'gripmcp' ), $id )
		);
	}
}
