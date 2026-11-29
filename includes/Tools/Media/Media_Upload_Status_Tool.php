<?php
/**
 * Tool: wp_media_upload_status — what the upload panel checks while the
 * person uploads.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

/**
 * Called by the upload panel, not the assistant, through the chat app's own
 * connection to the site (MCP Apps lets a panel call tools on its server). So
 * the panel learns the images arrived even when the app's sandbox will not let
 * it reach the site itself, which is when the person uses the upload page.
 * "visibility": ["app"] keeps it out of the assistant's tool list on hosts
 * that implement it. Calls are not written to the activity log or a progress
 * card: a panel checking every few seconds is not activity.
 *
 * It answers with counts only, never file names, for the upload's own user.
 */
final class Media_Upload_Status_Tool extends Abstract_Media_Tool {

	public const NAME = 'wp_media_upload_status';

	public function get_name(): string {
		return self::NAME;
	}

	public function get_title(): string {
		return __( 'Upload panel status', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Used by the GripMCP upload panel to see whether the person\'s images have arrived. Do not call this yourself: use wp_media_check_upload.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'upload_id' ),
			'properties'           => array(
				'upload_id' => array(
					'type'      => 'string',
					'maxLength' => 64,
				),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_meta(): array {
		return array(
			'ui'                      => array( 'visibility' => array( 'app' ) ),
			'openai/widgetAccessible' => true,
		);
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$upload_id = trim( (string) ( $arguments['upload_id'] ?? '' ) );
		$session   = Upload_Session::get( $upload_id );

		if ( null !== $session ) {
			if ( (int) ( $session['user_id'] ?? 0 ) !== $context->user_id() ) {
				return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
			}

			$staged = count( (array) ( $session['files'] ?? array() ) );

			// No summary: the text block is then the bare JSON, which is what
			// a host that passes only text gives the panel to parse.
			return $this->data(
				array(
					'status'     => $staged > 0 ? 'ready' : 'waiting',
					'staged'     => $staged,
					// The upload page finished sending everything staged.
					'settled'    => Upload_Session::is_settled( $session ),
					'expires_in' => max( 0, Upload_Session::expires_at( $session ) - time() ),
				)
			);
		}

		$done = Upload_Session::finished( $upload_id );

		if ( null !== $done ) {
			if ( (int) ( $done['user_id'] ?? 0 ) !== $context->user_id() ) {
				return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
			}

			return $this->data(
				array(
					'status' => 'done',
					'staged' => 0,
					'added'  => count( (array) ( $done['added'] ?? array() ) ),
				)
			);
		}

		return $this->data(
			array(
				'status' => 'expired',
				'staged' => 0,
			)
		);
	}
}
