<?php
/**
 * Browser-facing decision page for held tool calls.
 *
 * This is the only place an approval can be granted, and that is deliberate.
 * Authority here is a signed-in WordPress user holding the capability the held
 * call requires, plus a nonce — not a bearer token in a link. The assistant
 * receives the link and can pass it on, but holding the link grants nothing:
 * without a WordPress session it only ever renders a login redirect.
 *
 * Contrast the upload endpoint next door, which is token-authorised precisely
 * because the person uploading a file may not be a WordPress user at all. An
 * approval is the opposite case: the whole point is that a real administrator,
 * authenticated to this site, says yes.
 *
 * Approving runs the call right here, in the same request, as the MCP user
 * whose call it was (Approval_Runner). It does not wait for the assistant's
 * next wp_approval_check, because nothing wakes an assistant whose turn has
 * ended.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

use GripMCP\Admin\Admin;
use GripMCP\Approvals\Action_Summary;
use GripMCP\Approvals\Approval_Gate;
use GripMCP\Approvals\Approval_Request;
use GripMCP\Approvals\Approval_Runner;
use GripMCP\Approvals\Impact_Check;
use GripMCP\Plugin;
use GripMCP\Settings;
use GripMCP\Support\Logger;
use GripMCP\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Approval_Endpoint {

	/**
	 * admin-post action that serves the decision page.
	 */
	private const ACTION_PAGE = 'gripmcp_approval_page';

	/**
	 * admin-post action that records a decision.
	 */
	private const ACTION_DECIDE = 'gripmcp_approval_decide';

	/**
	 * admin-post action that decides the requests ticked on the GripMCP
	 * screen, and the name of its nonce.
	 */
	public const ACTION_BULK = 'gripmcp_approvals_decide';

	/**
	 * Seconds after which a list sent in one go starts no further call, so it
	 * ends well inside the 30 seconds PHP allows by default.
	 */
	private const BULK_SECONDS = 15;

	/**
	 * Capability required when a held call did not declare one of its own.
	 */
	private const FALLBACK_CAPABILITY = 'manage_options';

	/**
	 * The "from" value of a review link on the GripMCP screen's list of
	 * waiting requests.
	 */
	private const FROM_LIST = 'gripmcp';

	private Settings $settings;

	/**
	 * Where "Back to GripMCP" leads on this request's pages, or '' when the
	 * person did not come from the GripMCP screen.
	 */
	private string $back = '';

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * The review URL for a held call. No secret in it: the page is guarded by
	 * the visitor's own WordPress session, so the link is safe to put in a chat
	 * transcript the assistant can read.
	 *
	 * @param string $approval_id Approval id.
	 * @param bool   $from_list   Whether the link is on the GripMCP screen, so
	 *                            its pages lead back there.
	 */
	public static function page_url( string $approval_id, bool $from_list = false ): string {
		$args = array(
			'action' => self::ACTION_PAGE,
			'a'      => $approval_id,
		);

		if ( $from_list ) {
			$args['from'] = self::FROM_LIST;
		}

		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Attach the handlers. The logged-out variants exist only to bounce the
	 * visitor through the login form and back here.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION_PAGE, array( $this, 'serve_page' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_PAGE, array( $this, 'require_login' ) );
		add_action( 'admin_post_' . self::ACTION_DECIDE, array( $this, 'handle_decision' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_DECIDE, array( $this, 'require_login' ) );
		add_action( 'admin_post_' . self::ACTION_BULK, array( $this, 'handle_bulk_decision' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_BULK, array( $this, 'require_login_bulk' ) );
	}

	/**
	 * Send a logged-out visitor to the login form, returning here afterwards.
	 */
	public function require_login(): void {
		$approval_id = $this->requested_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks where a link on the page leads.
		$from_list   = isset( $_GET['from'] ) && self::FROM_LIST === sanitize_key( wp_unslash( $_GET['from'] ) );
		$target      = '' !== $approval_id ? self::page_url( $approval_id, $from_list ) : admin_url();

		wp_safe_redirect( wp_login_url( $target ) );
		exit;
	}

	/**
	 * Render the decision page.
	 */
	public function serve_page(): void {
		nocache_headers();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks where a link on the page leads.
		$this->note_origin( isset( $_GET['from'] ) ? sanitize_key( wp_unslash( $_GET['from'] ) ) : '' );

		if ( ! $this->feature_available() ) {
			$this->shell(
				__( 'Approvals are turned off', 'gripmcp' ),
				__( 'This site is not holding tool calls for approval.', 'gripmcp' )
			);
		}

		$approval_id = $this->requested_id();
		$request     = '' !== $approval_id ? Approval_Request::get( $approval_id ) : null;

		if ( null === $request ) {
			$this->gone( $approval_id );
		}

		// Deliberately does not name the action: someone who cannot approve it
		// has no reason to learn whose account or which page it concerns.
		if ( ! self::may_decide( $request ) ) {
			$this->shell(
				__( 'Not allowed', 'gripmcp' ),
				sprintf(
					/* translators: %s: capability name. */
					__( 'You are signed in, but your account cannot approve this request. It needs the "%s" capability, and a request someone else made also needs the right to edit their account. Ask the person who made it, or an administrator, to review it.', 'gripmcp' ),
					self::capability_for( $request )
				)
			);
		}

		$status = (string) ( $request['status'] ?? 'pending' );

		if ( 'pending' !== $status ) {
			$outcome = $status;
			if ( 'done' === $status && empty( $request['result']['ok'] ) ) {
				$outcome = 'failed';
			}

			$this->decided_page(
				$outcome,
				Action_Summary::text_of( $request ),
				Action_Summary::done_of( $request )
			);
		}

		$this->render_decision( $approval_id, $request );
	}

	/**
	 * The page for a link whose request record has gone: it expired, or the
	 * assistant already collected the result. What the request was and how it
	 * ended are remembered for a day, and shown to anyone who could have
	 * decided it.
	 *
	 * @param string $approval_id Approval id, or ''.
	 */
	private function gone( string $approval_id ): void {
		$trace = '' !== $approval_id ? Approval_Request::trace( $approval_id ) : null;

		if ( null !== $trace && self::may_decide( $trace ) ) {
			$outcome = (string) ( $trace['outcome'] ?? '' );
			$text    = (string) ( $trace['text'] ?? '' );

			if ( 'pending' === $outcome ) {
				$this->shell(
					__( 'Request expired', 'gripmcp' ),
					sprintf(
						/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
						__( 'This request expired before anyone decided, so nothing was changed: %s. Ask your assistant to try again if you still want it.', 'gripmcp' ),
						$text
					)
				);
			}

			if ( in_array( $outcome, array( 'denied', 'done', 'failed' ), true ) ) {
				$this->decided_page( $outcome, $text, (string) ( $trace['done'] ?? '' ) );
			}
		}

		$this->shell(
			__( 'Request expired', 'gripmcp' ),
			__( 'This approval link has expired, was already decided, or is not valid. Nothing was changed. Ask your assistant to try the action again if you still want it.', 'gripmcp' )
		);
	}

	/**
	 * The page for a request someone already decided.
	 *
	 * @param string $outcome running|approved|denied|done|failed.
	 * @param string $text    What the call was to do.
	 * @param string $done    What it did, if it ran.
	 */
	private function decided_page( string $outcome, string $text, string $done ): void {
		switch ( $outcome ) {
			case 'denied':
				/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
				$message = sprintf( __( 'This was already declined, so nothing was changed: %s.', 'gripmcp' ), $text );
				break;
			case 'done':
				/* translators: %s: what was done, e.g. 'Permanently deleted the page "About" (#12).' */
				$message = sprintf( __( 'This was already approved and has run. %s Go back to your chat and tell your assistant it is done.', 'gripmcp' ), $done );
				break;
			case 'failed':
				/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
				$message = sprintf( __( 'This was already approved, but it did not complete: %s. Your assistant has the reason.', 'gripmcp' ), $text );
				break;
			default:
				/* translators: %s: what the call is doing, e.g. 'Permanently delete the page "About" (#12)'. */
				$message = sprintf( __( 'This was already approved and is running now: %s. Go back to your chat and tell your assistant.', 'gripmcp' ), $text );
		}

		$this->shell( __( 'Already decided', 'gripmcp' ), $message );
	}

	/**
	 * Record a decision.
	 */
	public function handle_decision(): void {
		nocache_headers();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only picks where a link on the page leads; the decision is nonce-checked below.
		$this->note_origin( isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '' );

		if ( ! $this->feature_available() ) {
			$this->shell(
				__( 'Approvals are turned off', 'gripmcp' ),
				__( 'This site is not holding tool calls for approval.', 'gripmcp' )
			);
		}

		$approval_id = isset( $_POST['approval_id'] ) ? sanitize_text_field( wp_unslash( $_POST['approval_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.

		if ( ! Approval_Request::is_valid_id( $approval_id ) ) {
			$this->shell(
				__( 'Request expired', 'gripmcp' ),
				__( 'This approval link is no longer valid. Nothing was changed.', 'gripmcp' )
			);
		}

		check_admin_referer( 'gripmcp_approve_' . $approval_id );

		$request = Approval_Request::get( $approval_id );

		if ( null === $request ) {
			$this->gone( $approval_id );
		}

		$text     = Action_Summary::text_of( $request );
		$decision = isset( $_POST['decision'] ) && 'approve' === $_POST['decision'] ? 'approved' : 'denied';
		$settled  = $this->settle( $approval_id, $request, $decision, ! empty( $_POST['impact_ack'] ) );

		switch ( $settled['outcome'] ) {
			case 'not_allowed':
				$this->shell(
					__( 'Not allowed', 'gripmcp' ),
					__( 'Your account cannot approve this request.', 'gripmcp' )
				);
				break;

			case 'needs_review':
				$this->shell(
					__( 'Please confirm first', 'gripmcp' ),
					sprintf(
						/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
						__( 'This was flagged as high risk: %s. Go back, read what the impact check found, and tick the box to confirm before approving. Nothing was changed.', 'gripmcp' ),
						$text
					)
				);
				break;

			case 'expired':
				$this->shell(
					__( 'Request expired', 'gripmcp' ),
					sprintf(
						/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
						__( 'This request expired before anyone decided, so nothing was changed: %s. Ask your assistant to try again if you still want it.', 'gripmcp' ),
						$text
					)
				);
				break;

			case 'taken':
				$this->shell(
					__( 'Already decided', 'gripmcp' ),
					sprintf(
						/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
						__( 'Someone decided this request first: %s. Nothing was changed by this click.', 'gripmcp' ),
						$text
					)
				);
				break;

			case 'failed':
				$this->shell(
					__( 'Approved, but it failed', 'gripmcp' ),
					sprintf(
						/* translators: 1: what the call was to do, e.g. 'Permanently delete the page "About" (#12)', 2: error message. */
						__( 'Could not complete: %1$s. Reason: %2$s', 'gripmcp' ),
						$text,
						$settled['reason']
					)
				);
				break;

			case 'done':
				$this->shell(
					__( 'Approved and done', 'gripmcp' ),
					sprintf(
						/* translators: %s: what was done, e.g. 'Permanently deleted the page "About" (#12).' */
						__( '%s Go back to your chat and tell your assistant it is done — it will pick up the result. You can close this tab.', 'gripmcp' ),
						Action_Summary::done_of( $request )
					)
				);
				break;

			default:
				$this->shell(
					__( 'Declined', 'gripmcp' ),
					sprintf(
						/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
						__( 'You declined, so nothing was changed: %s. You can close this tab.', 'gripmcp' ),
						$text
					)
				);
		}
	}

	/**
	 * Decide one held call for the signed-in user and, when approved, run it.
	 * Every way of deciding goes through here, so the approval page and the
	 * list on the GripMCP screen hold a person to the same checks.
	 *
	 * @param string               $approval_id  Approval id.
	 * @param array<string, mixed> $request      Stored request.
	 * @param string               $decision     approved|denied.
	 * @param bool                 $acknowledged Whether the person ticked that they
	 *                                           read the impact check.
	 * @return array{outcome: string, reason: string} outcome: not_allowed,
	 *                needs_review, expired, taken, failed, done or declined.
	 *                reason: why it failed, or ''.
	 */
	private function settle( string $approval_id, array $request, string $decision, bool $acknowledged ): array {
		if ( ! self::may_decide( $request ) ) {
			return self::outcome( 'not_allowed' );
		}

		// A high-risk call is only approved by someone who ticked that they read
		// the impact check. The checkbox is required in the form; this holds
		// even if the form is bypassed, and for the list, which has no such box.
		if ( 'approved' === $decision && ! $acknowledged && self::needs_acknowledgement( $request ) ) {
			return self::outcome( 'needs_review' );
		}

		// Its window closed while the page was open; decide() refuses it too.
		if ( 'pending' === ( $request['status'] ?? '' ) && Approval_Request::seconds_left( $request ) <= 0 ) {
			return self::outcome( 'expired' );
		}

		$decided = Approval_Request::decide( $approval_id, $decision, get_current_user_id() );

		if ( null === $decided ) {
			return self::outcome( 'taken' );
		}

		/**
		 * Fires when a held tool call is approved or declined.
		 *
		 * @param string $approval_id Approval id.
		 * @param string $decision    approved|denied.
		 * @param string $tool        Tool name.
		 * @param int    $user_id     WordPress user who decided.
		 */
		do_action( 'gripmcp/approval_decided', $approval_id, $decision, (string) ( $request['tool'] ?? '' ), get_current_user_id() );

		if ( 'approved' !== $decision ) {
			return self::outcome( 'declined' );
		}

		$container = Plugin::instance()->container();
		$result    = Approval_Runner::run(
			$approval_id,
			$decided,
			$container->get( Tool_Registry::class ),
			$container->get( Logger::class )
		);

		return $result->is_error()
			? self::outcome( 'failed', $this->excerpt( $result->get_text() ) )
			: self::outcome( 'done' );
	}

	/**
	 * What settle() returns.
	 *
	 * @param string $outcome Outcome.
	 * @param string $reason  Why it failed, or ''.
	 * @return array{outcome: string, reason: string}
	 */
	private static function outcome( string $outcome, string $reason = '' ): array {
		return array(
			'outcome' => $outcome,
			'reason'  => $reason,
		);
	}

	/**
	 * Decide the requests ticked on the GripMCP screen's list.
	 *
	 * The screen's script sends them one at a time (reply=json) and shows each
	 * result in its row, the way WordPress runs its own bulk updates: a slow
	 * or broken call costs only itself, and runs alone in its request exactly
	 * as it does from the approval page. Without the script the form posts all
	 * of them here at once; then no new call is started once BULK_SECONDS have
	 * passed, and what is left simply goes on waiting.
	 */
	public function handle_bulk_decision(): void {
		nocache_headers();

		// Anything a plugin prints while a call runs would break the reply.
		$level = ob_get_level();
		ob_start();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only picks the form of the answer; the nonce is checked below.
		$json = isset( $_POST['reply'] ) && 'json' === $_POST['reply'];

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::ACTION_BULK ) ) {
			$this->bulk_refused( $json, __( 'This page has been open too long. Reload it and try again.', 'gripmcp' ) );
		}

		if ( ! $this->feature_available() ) {
			$this->bulk_refused( $json, __( 'This site is not holding tool calls for approval.', 'gripmcp' ) );
		}

		// Anything but a clear yes or no decides nothing.
		$choice    = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$decisions = array(
			'approve' => 'approved',
			'deny'    => 'denied',
		);
		$ids       = isset( $_POST['approval_ids'] ) && is_array( $_POST['approval_ids'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['approval_ids'] ) )
			: array();
		$ids       = array_values( array_unique( array_filter( $ids, array( Approval_Request::class, 'is_valid_id' ) ) ) );

		if ( empty( $ids ) || ! isset( $decisions[ $choice ] ) ) {
			$this->bulk_refused( $json, __( 'Nothing was selected.', 'gripmcp' ) );
		}

		// The list shows the newest first; calls run in the order they were
		// asked for, since a later one may rest on an earlier one.
		$ids     = array_reverse( $ids );
		$started = microtime( true );
		$items   = array();

		foreach ( $ids as $approval_id ) {
			if ( ! empty( $items ) && microtime( true ) - $started > self::BULK_SECONDS ) {
				$outcome = self::outcome( 'waiting' );
				$request = (array) Approval_Request::get( $approval_id );
			} else {
				$request = Approval_Request::get( $approval_id );
				$outcome = null === $request
					? self::outcome( 'gone' )
					: $this->settle( $approval_id, $request, $decisions[ $choice ], false );
				$request = (array) $request;
			}

			$items[] = array(
				'id'      => $approval_id,
				'outcome' => $outcome['outcome'],
				'action'  => empty( $request ) || 'not_allowed' === $outcome['outcome'] ? '' : Action_Summary::text_of( $request ),
				'message' => self::bulk_message( $outcome, $request ),
			);
		}

		while ( ob_get_level() > $level && ob_end_clean() ) {
			continue;
		}

		if ( $json ) {
			$waiting = count( self::waiting() );

			wp_send_json(
				array(
					'ok'      => true,
					'items'   => $items,
					'waiting' => $waiting,
					'title'   => self::waiting_title( $waiting ),
					'notice'  => self::waiting_notice( $waiting ),
				)
			);
		}

		$this->note_origin( self::FROM_LIST );
		$this->shell(
			__( 'Your decisions', 'gripmcp' ),
			__( 'Here is what happened to each request. Go back to your chat and tell your assistant, and it will pick up the results.', 'gripmcp' ),
			$items
		);
	}

	/**
	 * Answer a logged-out visitor who sent the list: the script is told so,
	 * and the plain form goes through the login form.
	 */
	public function require_login_bulk(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only picks the form of the answer; nothing is decided here.
		if ( isset( $_POST['reply'] ) && 'json' === $_POST['reply'] ) {
			$this->bulk_refused( true, __( 'You are signed out. Reload this page, sign in and try again.', 'gripmcp' ) );
		}

		wp_safe_redirect( wp_login_url( Admin::screen_url( 'approvals' ) ) );
		exit;
	}

	/**
	 * Say why none of the ticked requests was decided, and stop.
	 *
	 * @param bool   $json    Whether the screen's script asked.
	 * @param string $message Reason.
	 */
	private function bulk_refused( bool $json, string $message ): void {
		if ( $json ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => $message,
				)
			);
		}

		$this->note_origin( self::FROM_LIST );
		$this->shell( __( 'Nothing was changed', 'gripmcp' ), $message );
	}

	/**
	 * One line on what happened to a request decided from the list.
	 *
	 * @param array{outcome: string, reason: string} $outcome From settle(), or
	 *                                                        gone or waiting.
	 * @param array<string, mixed>                   $request Stored request.
	 */
	private static function bulk_message( array $outcome, array $request ): string {
		switch ( $outcome['outcome'] ) {
			case 'done':
				/* translators: %s: what was done, e.g. 'Permanently deleted the page "About" (#12).' */
				return sprintf( __( 'Approved. %s', 'gripmcp' ), Action_Summary::done_of( $request ) );
			case 'failed':
				/* translators: %s: error message. */
				return sprintf( __( 'Approved, but it failed: %s', 'gripmcp' ), $outcome['reason'] );
			case 'declined':
				return __( 'Declined. Nothing was changed.', 'gripmcp' );
			case 'needs_review':
				return __( 'Not approved: it is high risk, so open Review to read what the impact check found first.', 'gripmcp' );
			case 'not_allowed':
				return __( 'Your account cannot approve this request.', 'gripmcp' );
			case 'taken':
				return __( 'Someone decided this request first. Nothing was changed by this click.', 'gripmcp' );
			case 'waiting':
				return __( 'Not started, because the ones before it took a while. It is still waiting for your approval.', 'gripmcp' );
			default:
				return __( 'This request is no longer waiting, so nothing was changed. Ask your assistant to try again if you still want it.', 'gripmcp' );
		}
	}

	/**
	 * A short, single-paragraph version of a result for the status page. The
	 * first line of a runner result is the "Approved by…" note, which the page
	 * title already says, so it is dropped.
	 *
	 * @param string $text Result text.
	 */
	private function excerpt( string $text ): string {
		$parts = preg_split( '/\n\s*\n/', trim( $text ), 2 );
		$body  = ( is_array( $parts ) && isset( $parts[1] ) ) ? $parts[1] : $text;
		$body  = trim( preg_replace( '/\s+/', ' ', $body ) ?? $body );

		// Multibyte-safe on purpose: esc_html() blanks a string with a
		// half-cut UTF-8 character, which would leave the page saying nothing.
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $body ) > 400 ) {
				$body = mb_substr( $body, 0, 397 ) . '...';
			}
		} elseif ( strlen( $body ) > 400 ) {
			$body = wp_html_excerpt( $body, 397, '...' );
		}

		return $body;
	}

	/**
	 * Whether approvals are reachable at all on this site.
	 */
	private function feature_available(): bool {
		return $this->settings->is_enabled() && Approval_Gate::enabled();
	}

	/**
	 * Remember whether the person came from the GripMCP screen's list, so
	 * each page of this request offers the way back to it.
	 *
	 * @param string $from The request's "from" value.
	 */
	private function note_origin( string $from ): void {
		$this->back = self::FROM_LIST === $from ? Admin::screen_url( 'approvals' ) : '';
	}

	/**
	 * The approval id from the query string, sanitised.
	 */
	private function requested_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only lookup; the decision POST is nonce-checked.
		$raw = isset( $_GET['a'] ) ? sanitize_text_field( wp_unslash( $_GET['a'] ) ) : '';

		return Approval_Request::is_valid_id( $raw ) ? $raw : '';
	}

	/**
	 * The requests waiting that the signed-in user can decide, newest first.
	 *
	 * @return array<int, array<string, mixed>> Each entry carries its `id`.
	 */
	public static function waiting(): array {
		$waiting = array();

		foreach ( Approval_Request::pending() as $request ) {
			if ( Approval_Request::seconds_left( $request ) > 0 && self::may_decide( $request ) ) {
				$waiting[] = $request;
			}
		}

		return $waiting;
	}

	/**
	 * The heading of the list on the GripMCP screen.
	 *
	 * @param int $count How many requests wait.
	 */
	public static function waiting_title( int $count ): string {
		if ( 0 === $count ) {
			return __( 'Nothing is waiting for your approval', 'gripmcp' );
		}

		return sprintf(
			/* translators: %d: number of actions waiting for approval. */
			_n( '%d action is waiting for your approval', '%d actions are waiting for your approval', $count, 'gripmcp' ),
			$count
		);
	}

	/**
	 * The line above the tabs of the GripMCP screen.
	 *
	 * @param int $count How many requests wait.
	 */
	public static function waiting_notice( int $count ): string {
		return sprintf(
			/* translators: %d: number of actions waiting for approval. */
			_n( '%d action is waiting for your approval.', '%d actions are waiting for your approval.', $count, 'gripmcp' ),
			$count
		);
	}

	/**
	 * Whether the signed-in user may see and decide a request.
	 *
	 * They need the capability the call needs. An approved call runs as the
	 * account that asked for it, so someone else deciding must also be able
	 * to edit that account, the rule WordPress uses for acting on another
	 * user: otherwise a contributor holding the link could approve an
	 * administrator's delete with the general "delete_posts" capability.
	 *
	 * Public so the GripMCP screen lists only the requests this page would
	 * let the person decide.
	 *
	 * @param array<string, mixed> $request Stored request or its trace.
	 */
	public static function may_decide( array $request ): bool {
		if ( ! current_user_can( self::capability_for( $request ) ) ) {
			return false;
		}

		$requester = (int) ( $request['user_id'] ?? 0 );

		return $requester === get_current_user_id() || ( $requester > 0 && current_user_can( 'edit_user', $requester ) );
	}

	/**
	 * The capability someone needs to decide a given request.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	private static function capability_for( array $request ): string {
		$capability = (string) ( $request['capability'] ?? '' );

		if ( '' === $capability ) {
			$capability = self::FALLBACK_CAPABILITY;
		}

		/**
		 * Filter the capability required to approve a held call.
		 *
		 * Defaults to the capability the call itself needs, so approving cannot
		 * be an escalation. Raise it (e.g. always manage_options) for a site
		 * that wants approvals concentrated with administrators.
		 *
		 * @param string               $capability Capability.
		 * @param string               $tool       Tool name.
		 * @param array<string, mixed> $request    Stored request.
		 */
		return (string) apply_filters( 'gripmcp/approval_capability', $capability, (string) ( $request['tool'] ?? '' ), $request );
	}

	/**
	 * Whether approving a request needs the "I read the impact check" tick.
	 * Public so the GripMCP screen can say which ones its list cannot approve.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	public static function needs_acknowledgement( array $request ): bool {
		return isset( $request['impact']['level'] ) && Impact_Check::HIGH === $request['impact']['level'];
	}

	/**
	 * Render the review-and-decide page.
	 *
	 * @param string               $approval_id Approval id.
	 * @param array<string, mixed> $request     Stored request.
	 */
	private function render_decision( string $approval_id, array $request ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );

		$rows      = Approval_Gate::detail_rows( isset( $request['arguments'] ) && is_array( $request['arguments'] ) ? $request['arguments'] : array() );
		$requester = get_userdata( (int) ( $request['user_id'] ?? 0 ) );
		$minutes   = (int) ceil( Approval_Request::seconds_left( $request ) / 60 );
		$impact    = isset( $request['impact'] ) && is_array( $request['impact'] ) ? Impact_Check::display( $request['impact'] ) : array();
		$findings  = $impact['findings'] ?? array();
		$level     = (string) ( $impact['level'] ?? Impact_Check::NONE );
		$must_ack  = self::needs_acknowledgement( $request );
		$via       = Action_Summary::via_of( $request );
		$undo      = Action_Summary::undo_of( $request );

		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php esc_html_e( 'Approve this action', 'gripmcp' ); ?></title>
<?php Page_Assets::style( 'gripmcp-approval-page', 'approval-page.css' ); ?>
</head>
<body>
<div class="card">
	<img class="logo" src="<?php echo esc_url( GRIPMCP_URL . 'assets/img/gripmcp-lockup.svg' ); ?>" alt="">
	<h1><?php esc_html_e( 'Approve this action?', 'gripmcp' ); ?></h1>
	<p class="sub">
		<?php
		// Said as it is: a move to the trash is not presented like a permanent
		// delete, so the person keeps the warnings that matter in proportion.
		if ( Action_Summary::UNDO_YES === $undo ) {
			/* translators: %s: site name. */
			$intro = __( 'An assistant connected to %s is asking to make this change. It can be undone afterwards, and nothing has changed yet.', 'gripmcp' );
		} elseif ( Action_Summary::UNDO_NO === $undo ) {
			/* translators: %s: site name. */
			$intro = __( 'An assistant connected to %s is asking to make this change. It cannot be undone from WordPress afterwards, so check it before approving. Nothing has changed yet.', 'gripmcp' );
		} else {
			/* translators: %s: site name. */
			$intro = __( 'An assistant connected to %s is asking to make this change. Nothing has changed yet.', 'gripmcp' );
		}
		echo esc_html( sprintf( $intro, get_bloginfo( 'name' ) ) );
		?>
	</p>

	<div class="warn<?php echo Action_Summary::UNDO_NO === $undo ? ' is-final' : ''; ?>">
		<p class="action"><?php echo esc_html( Action_Summary::text_of( $request ) ); ?></p>
		<?php if ( '' !== $via ) : ?>
		<p class="via"><?php echo esc_html( $via ); ?></p>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $findings ) ) : ?>
	<div class="impact impact-<?php echo esc_attr( $level ); ?>">
		<h2><?php echo esc_html( sprintf( /* translators: %s: risk level, e.g. "High risk". */ __( 'Impact check: %s', 'gripmcp' ), $impact['label'] ) ); ?></h2>
		<ul>
		<?php foreach ( $findings as $finding ) : ?>
			<li class="lvl-<?php echo esc_attr( (string) ( $finding['level'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $finding['text'] ?? '' ) ); ?></li>
		<?php endforeach; ?>
		</ul>
		<?php if ( '' !== $impact['advice'] ) : ?>
		<p class="advice"><?php echo esc_html( $impact['advice'] ); ?></p>
		<?php endif; ?>
		<?php if ( $must_ack ) : ?>
		<?php // Read with the findings, and outside the buttons' row, so ticking it is its own decision. ?>
		<label class="ack" for="gripmcp-ack"><input type="checkbox" id="gripmcp-ack" name="impact_ack" value="1" form="gripmcp-approve" required> <span><?php esc_html_e( 'I read the impact check and want to run this on the live site anyway.', 'gripmcp' ); ?></span></label>
		<?php endif; ?>
	</div>
	<?php elseif ( ! empty( $impact ) ) : ?>
	<p class="meta"><?php esc_html_e( 'Impact check: nothing on the site appears to depend on this.', 'gripmcp' ); ?></p>
	<?php endif; ?>

	<?php if ( ! empty( $rows ) ) : ?>
	<table>
		<tbody>
		<?php foreach ( $rows as $row ) : ?>
			<tr>
				<th scope="row"><?php echo esc_html( $row['label'] ); ?></th>
				<td><?php echo esc_html( $row['value'] ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php else : ?>
		<p class="meta"><?php esc_html_e( 'This action takes no arguments.', 'gripmcp' ); ?></p>
	<?php endif; ?>

	<p class="meta">
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: tool name, 2: requesting user, 3: minutes remaining. */
				__( 'Tool: %1$s · Requested by: %2$s · Expires in about %3$d minutes', 'gripmcp' ),
				(string) ( $request['tool'] ?? '' ),
				$requester instanceof \WP_User
					? ( '' !== trim( (string) $requester->display_name ) ? $requester->display_name : $requester->user_login )
					: __( 'an unknown connection', 'gripmcp' ),
				max( 1, $minutes )
			)
		);
		?>
	</p>

	<div class="actions">
		<form method="post" id="gripmcp-approve" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'gripmcp_approve_' . $approval_id ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DECIDE ); ?>">
			<input type="hidden" name="approval_id" value="<?php echo esc_attr( $approval_id ); ?>">
			<input type="hidden" name="decision" value="approve">
			<?php if ( '' !== $this->back ) : ?>
			<input type="hidden" name="from" value="<?php echo esc_attr( self::FROM_LIST ); ?>">
			<?php endif; ?>
			<?php if ( $must_ack ) : ?>
			<button type="submit" class="approve risky" id="gripmcp-approve-button" aria-describedby="gripmcp-ack-hint"><?php esc_html_e( 'Approve anyway', 'gripmcp' ); ?></button>
			<?php else : ?>
			<button type="submit" class="approve"><?php esc_html_e( 'Approve and run', 'gripmcp' ); ?></button>
			<?php endif; ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'gripmcp_approve_' . $approval_id ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DECIDE ); ?>">
			<input type="hidden" name="approval_id" value="<?php echo esc_attr( $approval_id ); ?>">
			<input type="hidden" name="decision" value="deny">
			<?php if ( '' !== $this->back ) : ?>
			<input type="hidden" name="from" value="<?php echo esc_attr( self::FROM_LIST ); ?>">
			<?php endif; ?>
			<button type="submit" class="deny"><?php esc_html_e( 'Decline', 'gripmcp' ); ?></button>
		</form>
	</div>
	<?php if ( $must_ack ) : ?>
	<p class="hint" id="gripmcp-ack-hint" hidden><?php esc_html_e( 'Tick the box in the impact check above to enable "Approve anyway".', 'gripmcp' ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $this->back ) : ?>
	<p class="back"><a href="<?php echo esc_url( $this->back ); ?>"><?php esc_html_e( 'Back to GripMCP without deciding', 'gripmcp' ); ?></a></p>
	<?php endif; ?>
</div>
<?php
if ( $must_ack ) {
	// Greys out "Approve anyway" until the box is ticked. Without scripts the
	// button stays enabled and the required box, then the server, still hold.
	Page_Assets::script( 'gripmcp-approval-page', 'approval-page.js' );
}
?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * A minimal status page. Mirrors the upload endpoint's shell so the two
	 * browser-facing flows look like one product.
	 *
	 * @param string                            $title   Title, plain text.
	 * @param string                            $message Message, plain text.
	 * @param array<int, array<string, string>> $items   Requests decided together,
	 *                                                   each with its action and
	 *                                                   message.
	 */
	private function shell( string $title, string $message, array $items = array() ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );

		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow">';
		echo '<title>' . esc_html( $title ) . '</title>';
		Page_Assets::style( 'gripmcp-page-shell', 'page-shell.css' );
		echo '</head><body><div class="b"><img src="' . esc_url( GRIPMCP_URL . 'assets/img/gripmcp-lockup.svg' ) . '" alt=""><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p>';
		if ( ! empty( $items ) ) {
			echo '<ul class="results">';
			foreach ( $items as $item ) {
				echo '<li>';
				if ( '' !== $item['action'] ) {
					echo '<strong>' . esc_html( $item['action'] ) . '</strong> ';
				}
				echo esc_html( $item['message'] ) . '</li>';
			}
			echo '</ul>';
		}
		// Someone who came from the list on the GripMCP screen goes back to it,
		// where what they just decided is no longer waiting.
		if ( '' !== $this->back ) {
			echo '<p class="back"><a href="' . esc_url( $this->back ) . '">' . esc_html__( 'Back to GripMCP', 'gripmcp' ) . '</a></p>';
		}
		echo '</div></body></html>';
		exit;
	}
}
