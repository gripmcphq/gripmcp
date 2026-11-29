<?php
/**
 * Keeps GripMCP access tokens to the GripMCP endpoint.
 *
 * A `wpmcp_` or `wpmcpo_` token signs its user in only when all of this
 * holds, the same way WordPress scopes its Application Passwords and
 * WooCommerce its REST API keys:
 * - WordPress is serving a REST request, and its address names the gripmcp
 *   namespace (Short_Endpoint::is_mcp_request()). Nothing is signed in
 *   earlier in the request, on a page load, or on a script that only loads
 *   WordPress;
 * - the endpoint is switched on (may_sign_in());
 * - the route WordPress actually serves is in the gripmcp namespace
 *   (check_route()). The address is the caller's to write, so the served
 *   route is checked once it is known.
 * Should a token's user ever be signed in on a request WordPress goes on to
 * handle as a page, leave_page_loads() signs it out again.
 *
 * Without this, a token would be a general WordPress credential that skips
 * every control the MCP endpoint applies: the master switch, the tool
 * groups, the destructive and approval gates, the rate limit and the audit
 * log.
 *
 * Requests the endpoint makes on its own behalf (wp_rest_request runs
 * rest_do_request(), which never calls rest_authentication_errors) are not
 * affected: only the route the HTTP request was dispatched to is checked.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

use GripMCP\Settings;
use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Token_Scope {

	/**
	 * The user a GripMCP token signed in during this request, or 0.
	 */
	private static int $user_id = 0;

	/**
	 * The decision for this request's route, once made.
	 *
	 * @var true|\WP_Error|null
	 */
	private static $decision = null;

	/**
	 * Attach the checks.
	 */
	public static function register(): void {
		// After every provider has had its say (core's cookie check is 100,
		// ours 19 and 20), so a refusal here is the last word.
		add_filter( 'rest_authentication_errors', array( self::class, 'check_route' ), 999 );

		// The REST API serves its requests at parse_request priority 10 and
		// exits. A request still being handled after that is a page load, and
		// a token must not sign anyone in to one. parse_request does not fire
		// when another plugin answers the do_parse_request filter, so the
		// stages after it sign out as well.
		add_action( 'parse_request', array( self::class, 'leave_page_loads' ), 1000 );
		add_action( 'wp', array( self::class, 'leave_page_loads' ), 0 );
		add_action( 'template_redirect', array( self::class, 'leave_page_loads' ), 0 );
	}

	/**
	 * Whether a GripMCP token may sign anyone in on this request: only on an
	 * MCP request WordPress is serving, and only while the endpoint is
	 * switched on. Both token providers ask here, so they cannot differ.
	 *
	 * Switched off means no token signs anyone in anywhere. The endpoint
	 * answers "switched off" before it looks at who is asking, so what it
	 * says does not change. Whether the account's role may connect is the
	 * endpoint's to decide and not checked here: refusing the token for that
	 * would answer "sign in again" in place of the reason, and count against
	 * the address as a failed sign-in.
	 */
	public static function may_sign_in(): bool {
		return Short_Endpoint::is_mcp_request() && ( new Settings() )->is_enabled();
	}

	/**
	 * Record that a GripMCP token signed in this user for this request.
	 *
	 * @param int $user_id User id.
	 */
	public static function mark( int $user_id ): void {
		if ( $user_id > 0 ) {
			self::$user_id = $user_id;
		}
	}

	/**
	 * Whether a GripMCP token signed in the current user.
	 */
	public static function active(): bool {
		return self::$user_id > 0 && get_current_user_id() === self::$user_id;
	}

	/**
	 * Refuse a token-authenticated REST request to a route outside the
	 * gripmcp namespace.
	 *
	 * @param mixed $errors Current authentication result.
	 * @return mixed
	 */
	public static function check_route( $errors ) {
		if ( ! self::active() || is_wp_error( $errors ) ) {
			return $errors;
		}

		if ( null === self::$decision ) {
			self::$decision = self::in_scope( self::served_route() )
				? true
				: new \WP_Error(
					'gripmcp_token_scope',
					__( 'This access token works only for the GripMCP endpoint. Use an Application Password for other parts of the REST API.', 'gripmcp' ),
					array( 'status' => 403 )
				);
		}

		return true === self::$decision ? $errors : self::$decision;
	}

	/**
	 * Sign out a token-authenticated request that WordPress is serving as a
	 * page rather than through the REST API.
	 */
	public static function leave_page_loads(): void {
		if ( ! self::active() ) {
			return;
		}

		self::$user_id = 0;
		wp_set_current_user( 0 );
	}

	/**
	 * Whether a REST route belongs to GripMCP.
	 *
	 * @param mixed $route Route, with or without its leading slash.
	 */
	public static function in_scope( $route ): bool {
		if ( ! is_string( $route ) ) {
			return false;
		}

		$route = trim( $route, '/' );

		return GRIPMCP_REST_NAMESPACE === $route || 0 === strpos( $route, GRIPMCP_REST_NAMESPACE . '/' );
	}

	/**
	 * The route WordPress is serving: the rest_route query var that
	 * rest_api_loaded() hands to the REST server. Null when it is not known,
	 * which in_scope() treats as out of scope.
	 *
	 * @return mixed
	 */
	private static function served_route() {
		$wp = $GLOBALS['wp'] ?? null;

		if ( ! ( $wp instanceof \WP ) || ! isset( $wp->query_vars['rest_route'] ) ) {
			return null;
		}

		return $wp->query_vars['rest_route'];
	}
}
