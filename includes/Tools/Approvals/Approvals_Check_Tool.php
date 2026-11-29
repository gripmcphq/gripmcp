<?php
/**
 * Tool: wp_approval_check — find out what happened to a held call.
 *
 * This is the other half of the approval gate. The call itself runs the moment
 * the site owner approves it in WordPress (see Approval_Runner); this tool is
 * how the assistant learns the outcome. While the request is pending it says
 * so; once it has run, it returns that call's own result, once.
 *
 * The arguments are the ones captured when the call was held — they are never
 * resent by the assistant. That is what makes the approval meaningful: what the
 * person read on the approval screen is exactly what runs.
 *
 * Only the MCP user whose call was held can read its outcome, and the runner
 * re-checks that user's capability before running anything, so a role changed
 * between request and approval takes effect immediately.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Approvals;

use GripMCP\Approvals\Action_Summary;
use GripMCP\Approvals\Approval_Gate;
use GripMCP\Approvals\Approval_Request;
use GripMCP\Approvals\Approval_Runner;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Registry;
use GripMCP\Tools\Tool_Result;
use GripMCP\Transport\Approval_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Approvals_Check_Tool extends Abstract_Tool {

	private Tool_Registry $registry;

	public function __construct( Tool_Registry $registry ) {
		$this->registry = $registry;
	}

	public function get_name(): string {
		return 'wp_approval_check';
	}

	public function get_title(): string {
		return __( 'Check an approval and run it', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Find out what happened to a call that was held for approval. Call this with the "approval_id" you were given when the call was held — when the person says they have approved or declined it, or every few seconds while you wait. You cannot approve anything yourself: the person approves in WordPress, signed in, and the call runs on the site at that moment. While it is still "pending", make sure they have the review link and know what the call will do. Once they have approved it, this returns the result of the call that ran; if they declined, it says so and nothing was changed. Do not re-send the arguments or retry the original tool: the stored call is what runs, and retrying would hold a second one.', 'gripmcp' );
	}

	public function get_group(): string {
		return Approval_Gate::GROUP;
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'approval_id' ),
			'properties'           => array(
				'approval_id' => array(
					'type'        => 'string',
					'description' => __( 'The id you were given when the call was held, e.g. "apr_1a2b3c4d5e6f708192".', 'gripmcp' ),
				),
			),
		);
	}

	/**
	 * Polling is read-only; the call it may run carries its own annotations.
	 * The gate re-checks the original tool's capability before running it, so
	 * this tool needs no capability of its own beyond being a connected user.
	 */
	protected function required_capability(): string {
		return 'read';
	}

	protected function is_read_only(): bool {
		return false;
	}

	protected function is_idempotent(): bool {
		return false;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$approval_id = isset( $arguments['approval_id'] ) ? (string) $arguments['approval_id'] : '';

		if ( ! Approval_Request::is_valid_id( $approval_id ) ) {
			return $this->fail( __( 'That is not a valid approval id. Use the id returned when the call was held, which looks like "apr_" followed by 18 hex characters.', 'gripmcp' ) );
		}

		$request = Approval_Request::get( $approval_id );

		if ( null === $request ) {
			return $this->gone( $approval_id, $context );
		}

		// An approval belongs to the call that was held. Another connected user
		// polling someone else's approval id must not be able to run it.
		if ( (int) ( $request['user_id'] ?? 0 ) !== $context->user_id() ) {
			return $this->fail( __( 'That approval belongs to a different connection and cannot be completed here.', 'gripmcp' ) );
		}

		$status = (string) ( $request['status'] ?? 'pending' );
		$action = Action_Summary::text_of( $request );

		if ( 'denied' === $status ) {
			Approval_Request::consume( $approval_id );

			return $this->declined_result( $approval_id, $action );
		}

		if ( 'pending' === $status ) {
			$seconds = Approval_Request::seconds_left( $request );

			// Its window has closed; the record only has not lapsed yet.
			if ( $seconds <= 0 ) {
				return $this->data(
					array(
						'approvalId' => $approval_id,
						'status'     => 'expired',
						'action'     => $action,
					),
					sprintf(
						/* translators: %s: what the call was to do. */
						__( 'The request expired before anyone decided, so nothing was changed: %s. Tell the person it timed out and ask whether to try again.', 'gripmcp' ),
						$action
					)
				);
			}

			return $this->data(
				array(
					'approvalId'  => $approval_id,
					'status'      => 'pending',
					'toolName'    => (string) ( $request['tool'] ?? '' ),
					'action'      => $action,
					'secondsLeft' => $seconds,
					'reviewUrl'   => Approval_Endpoint::page_url( $approval_id ),
				),
				sprintf(
					/* translators: 1: what the call does, e.g. 'Permanently delete the page "About" (#12)', 2: seconds remaining. */
					__( 'Still waiting for approval: %1$s. It expires in %2$d seconds. Make sure the person has the review link — it must be opened in a browser where they are already signed in to WordPress — then check again in a few seconds.', 'gripmcp' ),
					$action,
					$seconds
				)
			);
		}

		if ( 'running' === $status ) {
			return $this->data(
				array(
					'approvalId' => $approval_id,
					'status'     => 'running',
					'toolName'   => (string) ( $request['tool'] ?? '' ),
					'action'     => $action,
				),
				sprintf(
					/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
					__( 'Approved and running on the site right now: %s. Check again in a few seconds for the result.', 'gripmcp' ),
					$action
				)
			);
		}

		if ( 'done' === $status ) {
			// The call already ran when the person approved it. Hand over what
			// it returned, once — the record goes with it.
			Approval_Request::consume( $approval_id );

			$outcome = isset( $request['result'] ) && is_array( $request['result'] ) ? $request['result'] : array();
			$text    = (string) ( $outcome['text'] ?? '' );

			if ( empty( $outcome['ok'] ) ) {
				return $this->fail( '' !== $text ? $text : __( 'The approved call ran but reported a failure.', 'gripmcp' ) );
			}

			$structured = isset( $outcome['structured'] ) && is_array( $outcome['structured'] ) ? $outcome['structured'] : null;

			return Tool_Result::text( $text, $structured );
		}

		// Approved but not yet run. Claim it first so it runs once, then run it
		// the same way the approval page does, and hand over the result.
		if ( 'approved' === $status ) {
			$claimed = Approval_Request::claim( $approval_id );

			if ( null === $claimed ) {
				return $this->fail( __( 'That approval is already being run. Check again in a few seconds for the result.', 'gripmcp' ) );
			}

			$result = Approval_Runner::run( $approval_id, $claimed, $this->registry );
			Approval_Request::consume( $approval_id );

			return $result;
		}

		return $this->fail( __( 'That approval is in an unexpected state and will not be run.', 'gripmcp' ) );
	}

	/**
	 * The answer for a declined request. Declining is a normal outcome, not a
	 * failed call, and the activity log shows it as "Declined".
	 *
	 * @param string $approval_id Approval id.
	 * @param string $action      What the call was to do ('' when not known).
	 */
	private function declined_result( string $approval_id, string $action ): Tool_Result {
		return $this->data(
			array(
				'approvalId' => $approval_id,
				'status'     => 'declined',
				'action'     => $action,
			),
			'' !== $action
				/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
				? sprintf( __( 'The person declined, so nothing was changed: %s. Do not retry the same call unless they ask for it.', 'gripmcp' ), $action )
				: __( 'The person declined, so nothing was changed. Do not retry the same call unless they ask for it.', 'gripmcp' )
		)->declined();
	}

	/**
	 * The answer for a request whose record has gone, from the trace kept of
	 * how it ended: it expired undecided, it was declined, or it ran and its
	 * result was collected already. A call that ran is never reported as
	 * timed out.
	 *
	 * @param string          $approval_id Approval id.
	 * @param Request_Context $context     Context.
	 */
	private function gone( string $approval_id, Request_Context $context ): Tool_Result {
		$trace = Approval_Request::trace( $approval_id );

		if ( null === $trace ) {
			return $this->data(
				array(
					'approvalId' => $approval_id,
					'status'     => 'unknown',
				),
				__( 'No approval with this id is known here: it never existed, or it ended more than a day ago. Nothing is waiting on it. If the person still wants the change, check the site for it before asking again.', 'gripmcp' )
			);
		}

		// Traces from before the owner was recorded say how it ended, not what it was.
		$owner = isset( $trace['user_id'] ) ? (int) $trace['user_id'] : 0;
		if ( $owner > 0 && $owner !== $context->user_id() ) {
			return $this->fail( __( 'That approval belongs to a different connection and cannot be completed here.', 'gripmcp' ) );
		}
		$text = $owner > 0 ? (string) ( $trace['text'] ?? '' ) : '';
		$done = $owner > 0 ? (string) ( $trace['done'] ?? '' ) : '';

		switch ( (string) ( $trace['outcome'] ?? '' ) ) {
			case 'pending':
				return $this->data(
					array(
						'approvalId' => $approval_id,
						'status'     => 'expired',
						'action'     => $text,
					),
					'' !== $text
						/* translators: %s: what the call was to do. */
						? sprintf( __( 'The request expired before anyone decided, so nothing was changed: %s. Tell the person it timed out and ask whether to try again.', 'gripmcp' ), $text )
						: __( 'The request expired before anyone decided, so nothing was changed. Tell the person it timed out and ask whether to try again.', 'gripmcp' )
				);

			case 'denied':
				return $this->declined_result( $approval_id, $text );

			case 'done':
				return $this->data(
					array(
						'approvalId' => $approval_id,
						'status'     => 'done',
						'action'     => $done,
					),
					( '' !== $done ? $done . ' ' : __( 'It was approved and ran.', 'gripmcp' ) . ' ' )
						. __( 'Its full result was handed over when it was first checked, so it is not repeated here.', 'gripmcp' )
				);

			case 'failed':
				return $this->fail(
					'' !== $text
						/* translators: %s: what the call was to do. */
						? sprintf( __( 'It was approved and ran, but failed: %s. The error was handed over when it was first checked.', 'gripmcp' ), $text )
						: __( 'It was approved and ran, but failed. The error was handed over when it was first checked.', 'gripmcp' )
				);
		}

		// Approved and started, but the record lapsed before it finished.
		return $this->data(
			array(
				'approvalId' => $approval_id,
				'status'     => 'unknown',
				'action'     => $text,
			),
			__( 'It was approved and started, but its result is no longer available. Check the site to see whether the change was made before doing anything else.', 'gripmcp' )
		);
	}
}
