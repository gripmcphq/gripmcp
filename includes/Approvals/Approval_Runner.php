<?php
/**
 * Runs a held call once a person has approved it.
 *
 * This happens in the approval request itself — the moment someone clicks
 * "Approve and run" — rather than waiting for the assistant to come back and
 * ask. An assistant's turn ends once it has handed over the link, and nothing
 * wakes it when the person clicks, so a call left for the assistant's next
 * check would not run until the person typed something into the chat.
 *
 * The call still runs as the MCP user whose call was held, not as whoever
 * approved it, and that user must still hold the capability the tool needs.
 * Approving is a decision, not a grant: it cannot make a call succeed that the
 * requester could not have made directly.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Approvals;

use GripMCP\Admin\Support_Report;
use GripMCP\Support\Logger;
use GripMCP\Tasks\Task_Recorder;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Registry;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Approval_Runner {

	/**
	 * Run a request that has been marked running, store its outcome for the
	 * assistant, and return that outcome.
	 *
	 * The caller must already have moved the request to "running" (through
	 * Approval_Request::decide() or ::claim()). That transition is what makes
	 * the approval single-use; this method never checks or sets it.
	 *
	 * @param string               $approval_id Approval id.
	 * @param array<string, mixed> $request     Stored request, as claimed.
	 * @param Tool_Registry        $registry    Tool registry.
	 * @param Logger|null          $logger      Audit log, when the caller is not
	 *                                          already logging the call itself.
	 */
	public static function run( string $approval_id, array $request, Tool_Registry $registry, ?Logger $logger = null ): Tool_Result {
		$name = (string) ( $request['tool'] ?? '' );
		$tool = $registry->get( $name );

		// The plan is checked again here: it may have ended or changed since
		// the call was held.
		$locked = null === $tool ? $registry->locked( $name ) : null;

		if ( null !== $locked ) {
			return self::finish( $approval_id, $request, Tool_Result::error( $locked->get_error_message() ) );
		}

		if ( null === $tool ) {
			return self::finish(
				$approval_id,
				$request,
				Tool_Result::error(
					sprintf(
						/* translators: %s: tool name. */
						__( 'The approved call used "%s", which is no longer available on this site. Nothing was run.', 'gripmcp' ),
						$name
					)
				)
			);
		}

		$requester = get_userdata( (int) ( $request['user_id'] ?? 0 ) );

		if ( ! $requester instanceof \WP_User ) {
			return self::finish(
				$approval_id,
				$request,
				Tool_Result::error( __( 'The account that asked for this call no longer exists. Nothing was run.', 'gripmcp' ) )
			);
		}

		// The call runs as the account that asked for it, so whoever approved
		// it must be that account or one that may edit it, as on the approval
		// page. Checked here too, whatever path brought the approval in.
		$approver = (int) ( $request['decided_by'] ?? 0 );

		if ( $approver !== $requester->ID && ( $approver <= 0 || ! user_can( $approver, 'edit_user', $requester->ID ) ) ) {
			return self::finish(
				$approval_id,
				$request,
				Tool_Result::error( __( 'Not run: this call was approved by an account that cannot act for the one that asked for it. It needs approval from that account or from an administrator.', 'gripmcp' ) )
			);
		}

		$context = new Request_Context( $requester, 'approval:' . $approval_id );
		$context->mark_approved();

		// Tools read the current user as well as the context (post authorship,
		// core's own capability checks), so the switch is not optional. It is
		// undone in `finally` so the approver's own request carries on as them.
		$previous = get_current_user_id();
		wp_set_current_user( $requester->ID );

		$start = microtime( true );

		$ran = false;

		try {
			$arguments = isset( $request['arguments'] ) && is_array( $request['arguments'] ) ? $request['arguments'] : array();

			// The call was asked for over the REST API, where WordPress has
			// fired rest_api_init: plugins register their routes there, and
			// some register who may edit their custom fields there too
			// (Elementor's own fields among them). An approval runs from
			// admin-post.php, where that never happens, so the same call would
			// reach no route or be refused a field. Set things up the same way.
			if ( function_exists( 'rest_get_server' ) ) {
				rest_get_server();
			}

			// Approval is not a capability grant. If the requester lost the
			// capability between asking and being approved, the call does not run.
			$permitted = $tool->check_permission( $context );

			// The site may also have changed while the call waited: the target
			// deleted, a refund already issued, a setting switched off. The
			// up-front checks run again, so an approval never acts on a state
			// that nobody saw.
			$ready = ! is_wp_error( $permitted ) && method_exists( $tool, 'preflight' )
				? $tool->preflight( $arguments, $context )
				: true;

			// What the call acts on may have changed without making it fail:
			// another edit to the page, a different restore point. Then it
			// would no longer do what the approval page described.
			$state = (string) ( $request['state'] ?? '' );

			if ( true === $ready && '' !== $state && method_exists( $tool, 'approval_state' ) && (string) $tool->approval_state( $arguments ) !== $state ) {
				$ready = new \WP_Error(
					'gripmcp_approval_stale',
					__( 'Not run: what this acts on changed after it was requested, so it would no longer do what the approval page described. Ask for it again to see what it would do now.', 'gripmcp' )
				);
			}

			if ( is_wp_error( $permitted ) ) {
				$result = Tool_Result::error( $permitted->get_error_message() );
			} elseif ( is_wp_error( $ready ) && 'gripmcp_approval_stale' === $ready->get_error_code() ) {
				$result = Tool_Result::error( $ready->get_error_message() );
			} elseif ( is_wp_error( $ready ) ) {
				$result = Tool_Result::error(
					sprintf(
						/* translators: %s: reason the call can no longer run. */
						__( 'Not run, because the site changed after this call was requested: %s', 'gripmcp' ),
						$ready->get_error_message()
					)
				);
			} else {
				$ran    = true;
				$result = $tool->execute( $arguments, $context );
			}
		} catch ( \Throwable $e ) {
			$result = Tool_Result::error(
				sprintf(
					/* translators: 1: tool name, 2: error message. */
					__( 'The approved call "%1$s" failed: %2$s', 'gripmcp' ),
					$name,
					Support_Report::strip_roots( $e->getMessage() )
				)
			);
		} finally {
			wp_set_current_user( $previous );
		}

		$duration = (int) round( ( microtime( true ) - $start ) * 1000 );
		$status   = $result->is_error() ? 'error' : 'ok';

		// The requester's progress card showed this call as waiting; it now
		// shows what actually happened.
		Task_Recorder::approval_settled( (int) ( $request['user_id'] ?? 0 ), $approval_id, $result, $duration );

		// Same runtime signal every other call fires, so usage totals are not
		// silently short by every approved operation.
		do_action( 'gripmcp/tool_called', $tool->get_group(), $status, $duration );

		if ( null !== $logger ) {
			$logger->log_call(
				$name,
				$context,
				$status,
				$duration,
				// What it did, after the marker the Activity tab reads.
				$result->is_error() ? $result->get_text() : trim( __( 'Run after approval.', 'gripmcp' ) . ' ' . Logger::summary_of( $result ) )
			);
		}

		/**
		 * Fires after an approved call has run.
		 *
		 * This is how anything auditing approvals learns which tool actually
		 * ran and who signed it off.
		 *
		 * @param string $name       Tool that ran.
		 * @param int    $decided_by WordPress user who approved it.
		 * @param int    $user_id    MCP user whose call it was.
		 */
		do_action( 'gripmcp/approval_executed', $name, (int) ( $request['decided_by'] ?? 0 ), (int) ( $request['user_id'] ?? 0 ) );

		$approver      = get_userdata( (int) ( $request['decided_by'] ?? 0 ) );
		$approver_name = $approver instanceof \WP_User
			? ( '' !== trim( (string) $approver->display_name ) ? (string) $approver->display_name : (string) $approver->user_login )
			: '';
		$note          = '' !== $approver_name
			? sprintf(
				/* translators: %s: approver's name. */
				__( 'Approved by %s.', 'gripmcp' ),
				$approver_name
			)
			: __( 'Approved.', 'gripmcp' );
		$done          = '';

		// Said in the same words the person saw on the approval page, so the
		// assistant relays the outcome as "what happened", not "which tool ran".
		if ( ! $result->is_error() ) {
			$done  = Action_Summary::done_of( $request );
			$note .= ' ' . sprintf(
				/* translators: %s: what was done, e.g. 'Permanently deleted the page "About" (#12).' */
				__( 'Done: %s', 'gripmcp' ),
				$done
			);
		} elseif ( $ran ) {
			$note .= ' ' . sprintf(
				/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
				__( 'Could not complete: %s.', 'gripmcp' ),
				Action_Summary::text_of( $request )
			);
		} else {
			$note .= ' ' . sprintf(
				/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
				__( 'Not run, so nothing was changed: %s.', 'gripmcp' ),
				Action_Summary::text_of( $request )
			);
		}

		$text = $note . "\n\n" . $result->get_text();

		// Carry the inner result's structured payload through, so a client that
		// reads structuredContent is no worse off for the call having been
		// approved rather than run directly. Such a client shows that payload
		// in place of the text, so the "Done" sentence goes into it too.
		$structured = $result->get_structured();

		if ( ! $result->is_error() && null !== $structured ) {
			$approval = array(
				'status'     => 'done',
				'approvedBy' => $approver_name,
				'action'     => Action_Summary::text_of( $request ),
				'done'       => $done,
			);

			// A list keeps its shape under "result"; an object gains a key.
			$structured = wp_is_numeric_array( $structured )
				? array(
					'approval' => $approval,
					'result'   => $structured,
				)
				: array( 'approval' => $approval ) + $structured;
		}

		$outcome = $result->is_error()
			? Tool_Result::error( $text )
			: Tool_Result::text( $text, $structured );

		return self::finish( $approval_id, $request, $outcome );
	}

	/**
	 * Store an outcome for the assistant and hand it back.
	 *
	 * @param string               $approval_id Approval id.
	 * @param array<string, mixed> $request     Stored request.
	 * @param Tool_Result          $result      Outcome.
	 */
	private static function finish( string $approval_id, array $request, Tool_Result $result ): Tool_Result {
		Approval_Request::finish(
			$approval_id,
			$request,
			! $result->is_error(),
			$result->get_text(),
			$result->get_structured()
		);

		return $result;
	}
}
