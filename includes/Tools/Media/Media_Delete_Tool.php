<?php
/**
 * Tool: wp_media_delete — remove an attachment.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Delete_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_media_delete';
	}

	public function get_title(): string {
		return __( 'Delete media', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Permanently delete a media item and its generated image sizes from disk. This cannot be undone.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'media';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'description' => __( 'Attachment ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'upload_files';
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

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new \WP_Error( 'gripmcp_not_found', __( 'No attachment found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'delete_post', $id ) ) {
			return new \WP_Error( 'gripmcp_forbidden', __( 'You do not have permission to delete that attachment.', 'gripmcp' ) );
		}

		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$check = $this->preflight( $arguments, $context );
		if ( is_wp_error( $check ) ) {
			return $this->fail( $check->get_error_message() );
		}

		$id = (int) $arguments['id'];

		$result = wp_delete_attachment( $id, true );

		if ( ! $result ) {
			return $this->fail( __( 'The attachment could not be deleted.', 'gripmcp' ) );
		}

		return $this->data(
			array(
				'id'      => $id,
				'deleted' => true,
			),
			sprintf(
				/* translators: %d: attachment id. */
				__( 'Deleted media item #%d.', 'gripmcp' ),
				$id
			)
		);
	}
}
