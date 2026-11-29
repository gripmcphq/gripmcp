<?php
/**
 * Tool: wp_comments_moderate — change a comment's status.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Comments;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Comments_Moderate_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_comments_moderate';
	}

	public function get_title(): string {
		return __( 'Moderate comment', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Approve, unapprove, spam, unspam, trash, or restore a comment. To delete one permanently, use wp_comments_delete.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'comments';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'action' ),
			'properties'           => array(
				'id'     => array(
					'type'        => 'integer',
					'description' => __( 'Comment ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'action' => array(
					'type'        => 'string',
					'description' => __( 'Moderation action to apply.', 'gripmcp' ),
					'enum'        => array( 'approve', 'unapprove', 'spam', 'unspam', 'trash', 'untrash' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'moderate_comments';
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$id     = (int) $arguments['id'];
		$action = (string) $arguments['action'];

		$comment = get_comment( $id );
		if ( ! $comment ) {
			return $this->fail( __( 'No comment found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'edit_comment', $id ) ) {
			return $this->fail( __( 'You do not have permission to moderate that comment.', 'gripmcp' ) );
		}

		// Permanent deletion is destructive; require the destructive toggle by
		// routing callers to the dedicated delete tool instead.
		if ( 'delete' === $action ) {
			return $this->fail( __( 'Use wp_comments_delete to permanently remove a comment.', 'gripmcp' ) );
		}

		// Asking for the status a comment already has changes nothing. Core
		// would answer false for that (nothing to update), and its unspam and
		// restore put a comment back to "pending" when it was never in spam
		// or the trash, so an approved comment would lose its approval.
		$status = (string) wp_get_comment_status( $comment );
		$status = '' !== $status ? $status : (string) $comment->comment_approved;
		$wanted = array(
			'approve'   => 'approved',
			'unapprove' => 'unapproved',
			'spam'      => 'spam',
			'trash'     => 'trash',
		);

		if ( ( isset( $wanted[ $action ] ) && $wanted[ $action ] === $status )
			|| ( 'unspam' === $action && 'spam' !== $status )
			|| ( 'untrash' === $action && 'trash' !== $status ) ) {
			return $this->data(
				array(
					'id'      => $id,
					'status'  => $status,
					'changed' => false,
				),
				sprintf(
					/* translators: 1: comment id, 2: current status. */
					__( 'Comment #%1$d is already "%2$s", so nothing was changed.', 'gripmcp' ),
					$id,
					$status
				)
			);
		}

		$ok = false;
		switch ( $action ) {
			case 'approve':
				$ok = wp_set_comment_status( $id, 'approve' );
				break;
			case 'unapprove':
				$ok = wp_set_comment_status( $id, 'hold' );
				break;
			case 'spam':
				$ok = (bool) wp_spam_comment( $id );
				break;
			case 'unspam':
				$ok = (bool) wp_unspam_comment( $id );
				break;
			case 'trash':
				$ok = (bool) wp_trash_comment( $id );
				break;
			case 'untrash':
				$ok = (bool) wp_untrash_comment( $id );
				break;
		}

		if ( ! $ok ) {
			return $this->fail( __( 'The moderation action could not be applied.', 'gripmcp' ) );
		}

		return $this->data(
			array(
				'id'      => $id,
				'status'  => wp_get_comment_status( $id ),
				'changed' => true,
			),
			sprintf(
				/* translators: 1: comment id, 2: new status. */
				__( 'Comment #%1$d is now "%2$s".', 'gripmcp' ),
				$id,
				(string) wp_get_comment_status( $id )
			)
		);
	}
}
