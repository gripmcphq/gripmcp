<?php
/**
 * Tool: wp_approval_list — the calls currently waiting for approval.
 *
 * Mostly a recovery path: a long conversation loses the approval id, or the
 * person asks what is still outstanding. Only this connection's own pending
 * requests are listed.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Approvals;

use GripMCP\Approvals\Action_Summary;
use GripMCP\Approvals\Approval_Gate;
use GripMCP\Approvals\Approval_Request;
use GripMCP\Approvals\Impact_Check;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;
use GripMCP\Transport\Approval_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Approvals_List_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_approval_list';
	}

	public function get_title(): string {
		return __( 'List calls waiting for approval', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List the calls on this connection that are held waiting for the person to approve them, with the review link for each. Use this when you have lost an approval id, or when the person asks what is still outstanding. Each one runs as soon as the person approves it from its link, opened in a browser where they are signed in to WordPress; call wp_approval_check with its id to get the result.', 'gripmcp' );
	}

	public function get_group(): string {
		return Approval_Gate::GROUP;
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			// Must be an object. A bare array() encodes as [], and one tool
			// carrying "properties": [] makes Claude reject the whole list.
			'properties'           => (object) array(),
		);
	}

	protected function required_capability(): string {
		return 'read';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$pending = Approval_Request::pending( $context->user_id() );

		if ( empty( $pending ) ) {
			return $this->ok( __( 'Nothing is waiting for approval on this connection.', 'gripmcp' ) );
		}

		$rows = array();
		foreach ( $pending as $request ) {
			$impact = Impact_Check::display( isset( $request['impact'] ) && is_array( $request['impact'] ) ? $request['impact'] : array() );

			$rows[] = array(
				'approvalId'  => (string) $request['id'],
				'toolName'    => (string) ( $request['tool'] ?? '' ),
				'toolTitle'   => (string) ( $request['title'] ?? '' ),
				'action'      => Action_Summary::text_of( $request ),
				'via'         => Action_Summary::via_of( $request ),
				'impact'      => array(
					'level' => $impact['level'],
					'label' => $impact['label'],
				),
				'secondsLeft' => Approval_Request::seconds_left( $request ),
				'reviewUrl'   => Approval_Endpoint::page_url( (string) $request['id'] ),
				'details'     => Approval_Gate::detail_rows(
					isset( $request['arguments'] ) && is_array( $request['arguments'] ) ? $request['arguments'] : array()
				),
			);
		}

		return $this->data(
			array( 'pending' => $rows ),
			sprintf(
				/* translators: %d: number of pending approvals. */
				_n( '%d call is waiting for approval.', '%d calls are waiting for approval.', count( $rows ), 'gripmcp' ),
				count( $rows )
			)
		);
	}
}
