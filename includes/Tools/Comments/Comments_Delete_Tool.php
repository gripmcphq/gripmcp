<?php
/**
 * Tool: wp_comments_delete — permanently delete a comment.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Comments;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Comments_Delete_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_comments_delete';
	}

	public function get_title(): string {
		return __( 'Delete comment', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Permanently delete a comment, bypassing the trash. This cannot be undone.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'comments';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'description' => __( 'Comment ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'moderate_comments';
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
		$id = (int) ( $arguments['id'] ?? 0 );

		if ( ! get_comment( $id ) ) {
			return new \WP_Error( 'gripmcp_not_found', __( 'No comment found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'edit_comment', $id ) ) {
			return new \WP_Error( 'gripmcp_forbidden', __( 'You do not have permission to delete that comment.', 'gripmcp' ) );
		}

		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$check = $this->preflight( $arguments, $context );
		if ( is_wp_error( $check ) ) {
			return $this->fail( $check->get_error_message() );
		}

		$id = (int) $arguments['id'];

		if ( ! wp_delete_comment( $id, true ) ) {
			return $this->fail( __( 'The comment could not be deleted.', 'gripmcp' ) );
		}

		return $this->data(
			array(
				'id'      => $id,
				'deleted' => true,
			),
			sprintf(
				/* translators: %d: comment id. */
				__( 'Permanently deleted comment #%d.', 'gripmcp' ),
				$id
			)
		);
	}
}
