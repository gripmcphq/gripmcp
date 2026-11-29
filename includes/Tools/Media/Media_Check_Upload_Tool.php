<?php
/**
 * Tool: wp_media_check_upload — poll an in-chat upload for staged files.
 *
 * After wp_media_request_upload returns an upload link, the person picks files
 * on the hosted page and the browser stages them on the site. This tool reports
 * what has been staged so far, without touching the media library. The assistant
 * polls it until files appear, shows them to the person, and only then calls
 * wp_media_finalize_upload.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Check_Upload_Tool extends Abstract_Media_Tool {

	public function get_name(): string {
		return 'wp_media_check_upload';
	}

	public function get_title(): string {
		return __( 'Check an in-chat upload', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Check whether the person has finished picking files for an upload started with wp_media_request_upload. Pass the "upload_id" it returned. Returns "waiting" (nothing picked yet — wait a few seconds and call again), "ready" (lists each staged file with its name, size and type), "done" (already added to the library, by the upload panel or an earlier call: do not add them again), or "expired" (the link lapsed — start again with wp_media_request_upload). Files reported here are only staged, not yet in the media library: call wp_media_finalize_upload straight away, since uploading them was the person\'s approval, then tell the person what was added and where. The person may add more files between checks, so the list can grow.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'upload_id' ),
			'properties'           => array(
				'upload_id' => array(
					'type'        => 'string',
					'description' => __( 'The upload_id returned by wp_media_request_upload.', 'gripmcp' ),
					'maxLength'   => 64,
				),
			),
		);
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$upload_id = isset( $arguments['upload_id'] ) ? (string) $arguments['upload_id'] : '';

		$session = Upload_Session::get( $upload_id );

		// Finalized already (by the upload panel, or an earlier call): say
		// what was added rather than "expired".
		$done = null === $session ? Upload_Session::finished( $upload_id ) : null;

		if ( null !== $done ) {
			if ( (int) ( $done['user_id'] ?? 0 ) !== $context->user_id() ) {
				return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
			}

			$ids = array_values( array_map( 'intval', (array) ( $done['added'] ?? array() ) ) );

			return $this->data(
				array(
					'upload_id' => $upload_id,
					'status'    => 'done',
					'files'     => array(),
					'added'     => $ids,
				),
				empty( $ids )
					? __( 'This upload was already finished, and none of its files could be added. Start a new one with wp_media_request_upload if the person wants to try again.', 'gripmcp' )
					: Media_Finalize_Upload_Tool::done_sentence( $done )
			);
		}

		if ( null === $session ) {
			return $this->data(
				array(
					'upload_id' => $upload_id,
					'status'    => 'expired',
					'files'     => array(),
				),
				__( 'That upload link has expired or is unknown. Start a new one with wp_media_request_upload.', 'gripmcp' )
			);
		}

		// A session belongs to the user who started it; do not let one MCP user
		// read another's upload.
		if ( (int) ( $session['user_id'] ?? 0 ) !== $context->user_id() ) {
			return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
		}

		$files = array();
		foreach ( (array) ( $session['files'] ?? array() ) as $file ) {
			$files[] = array(
				'name' => (string) ( $file['name'] ?? '' ),
				'size' => (int) ( $file['size'] ?? 0 ),
				'type' => (string) ( $file['type'] ?? '' ),
			);
		}

		$ready = ! empty( $files );

		if ( ! $ready ) {
			return $this->data(
				array(
					'upload_id' => $upload_id,
					'status'    => 'waiting',
					'files'     => array(),
				),
				__( 'No files picked yet. Wait a few seconds and check again.', 'gripmcp' )
			);
		}

		$names = array();
		foreach ( $files as $file ) {
			$names[] = $file['name'] . ' (' . size_format( $file['size'], 1 ) . ')';
		}

		$summary = sprintf(
			/* translators: 1: number of files, 2: comma-separated file list. */
			_n(
				'%1$d file is staged and ready: %2$s. Call wp_media_finalize_upload now to add it to the media library (uploading it was the person\'s approval), then tell the person what was added and where.',
				'%1$d files are staged and ready: %2$s. Call wp_media_finalize_upload now to add them to the media library (uploading them was the person\'s approval), then tell the person what was added and where.',
				count( $files ),
				'gripmcp'
			),
			count( $files ),
			implode( ', ', $names )
		);

		return $this->data(
			array(
				'upload_id' => $upload_id,
				'status'    => 'ready',
				'files'     => $files,
			),
			$summary
		);
	}
}
