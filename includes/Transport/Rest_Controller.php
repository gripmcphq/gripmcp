<?php
/**
 * HTTP transport for MCP.
 *
 * Registers a single endpoint at /wp-json/gripmcp/v1/ implementing the
 * request/response half of MCP's Streamable HTTP transport: clients POST
 * JSON-RPC messages and receive a JSON-RPC response. (Server-initiated SSE
 * streaming is a documented extension point and is not required for
 * tools/list + tools/call, which cover the core workflow.)
 *
 * Short_Endpoint additionally makes the same route reachable at the site root
 * as /mcp. That is a URL translation done before dispatch, so everything in
 * this class applies identically to both URLs.
 *
 * This class owns HTTP concerns only — authentication is resolved by the
 * WordPress REST pipeline (Application Passwords / cookies) plus the Bearer
 * provider, and all protocol logic lives in Protocol\Server.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

use GripMCP\OAuth\Discovery;
use GripMCP\OAuth\Event_Log;
use GripMCP\Protocol\Server;
use GripMCP\Settings;
use GripMCP\Support\Client_Address;
use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

final class Rest_Controller {

	/**
	 * Access decisions already made, keyed by request object id.
	 *
	 * @var array<int, true|\WP_Error>
	 */
	private array $decisions = array();

	/**
	 * Whether an MCP request is being handled in this PHP request. A tool
	 * that dispatches a REST request in process (raw REST, an ability) must
	 * never reach this endpoint again: the inner call would run as a new MCP
	 * session of the same signed-in user.
	 *
	 * @var bool
	 */
	private static bool $handling = false;

	private Server $server;
	private Settings $settings;

	public function __construct( Server $server, Settings $settings ) {
		$this->server   = $server;
		$this->settings = $settings;
	}

	/**
	 * Register REST routes.
	 *
	 * The canonical endpoint is `/gripmcp/v1/rpc`. We deliberately do NOT register
	 * the namespace root (`/`): WordPress strips the trailing slash from the
	 * incoming route and serves its auto-generated namespace index for
	 * `/gripmcp/v1`, which would shadow a root route. A named segment avoids that
	 * collision entirely and dispatches reliably.
	 */
	public function register_routes(): void {
		$args = array(
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_rpc' ),
				'permission_callback' => array( $this, 'authorize' ),
			),
			array(
				// GET advertises server metadata for discovery/health checks and
				// is reserved for future SSE stream negotiation.
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_discovery' ),
				'permission_callback' => array( $this, 'authorize' ),
			),
		);

		// Canonical endpoint plus a friendly alias; both are named segments so
		// neither collides with the namespace index.
		register_rest_route( GRIPMCP_REST_NAMESPACE, '/rpc', $args );
		register_rest_route( GRIPMCP_REST_NAMESPACE, '/mcp', $args );

		// Guarantee no-store on EVERY MCP response, including the 401/403/429
		// errors produced by the permission callback. Those errors are built by
		// the REST server before handle_rpc() runs, so they never pass through
		// finalize() and would otherwise ship without cache headers. On hosts
		// with an aggressive edge cache (LiteSpeed, a CDN), a cached 401 keeps
		// being served after the client has already refreshed its token, which
		// looks exactly like "the connection drops and needs reconnecting after
		// a while". This closes that gap for the error path too.
		add_filter( 'rest_post_dispatch', array( $this, 'force_no_store' ), 8, 3 );
	}

	/**
	 * Attach no-store cache headers to any response on the MCP namespace,
	 * whatever its status code.
	 *
	 * @param mixed            $response Response (usually WP_REST_Response).
	 * @param mixed            $server   REST server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function force_no_store( $response, $server, $request ) {
		if ( ! ( $response instanceof \WP_REST_Response ) || ! ( $request instanceof \WP_REST_Request ) ) {
			return $response;
		}

		// WordPress matches routes ignoring letter case.
		$route = strtolower( ltrim( (string) $request->get_route(), '/' ) );
		if ( 0 !== strpos( $route, GRIPMCP_REST_NAMESPACE ) ) {
			return $response;
		}

		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		$response->header( 'X-Accel-Expires', '0' );

		return $response;
	}

	/**
	 * Permission callback: gate on the master switch, HTTPS policy, and a
	 * resolved authenticated user.
	 *
	 * Decided once per request. WordPress calls a route's permission callback
	 * again for every method the route supports when it builds the Allow
	 * header of a refused response, so a single bad request would otherwise
	 * run the checks three times — tripling its weight against the auth
	 * lockout and logging every refusal three times over.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_REST_Request $request ) {
		$id = spl_object_id( $request );

		if ( ! array_key_exists( $id, $this->decisions ) ) {
			$this->decisions[ $id ] = $this->check_access( $request );
		}

		return $this->decisions[ $id ];
	}

	/**
	 * The checks behind authorize(), run once per request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	private function check_access( \WP_REST_Request $request ) {
		if ( self::$handling ) {
			return new \WP_Error(
				'gripmcp_forbidden',
				__( 'The MCP endpoint cannot call itself.', 'gripmcp' ),
				array( 'status' => 403 )
			);
		}

		if ( ! $this->settings->is_enabled() ) {
			return new \WP_Error(
				'gripmcp_disabled',
				__( 'GripMCP is switched off on this site, so nothing can be done through it. A site administrator can turn it on with the switch at the top of the GripMCP page in wp-admin.', 'gripmcp' ),
				array( 'status' => 403 )
			);
		}

		if ( $this->settings->get( 'require_https', true ) && ! $this->request_is_https() && ! $this->is_local_request() ) {
			Event_Log::record( 'mcp_blocked', array( 'reason' => 'https_required' ) );

			/**
			 * Fires when a request is refused at the endpoint gate.
			 *
			 * @param string $reason Short machine-readable reason.
			 */
			do_action( 'gripmcp/blocked', 'https_required' );

			return new \WP_Error(
				'gripmcp_https_required',
				__( 'The MCP endpoint requires HTTPS.', 'gripmcp' ),
				array( 'status' => 403 )
			);
		}

		if ( ! is_user_logged_in() ) {
			// The lockout gates the failure path only. Gating successful
			// requests too would be actively harmful: when an access token
			// expires, a client with several requests in flight collects a
			// burst of 401s at once, and locking it out afterwards would break
			// the connection even though it had just refreshed correctly. A
			// valid credential is therefore never refused here.
			if ( $this->is_auth_locked_out() ) {
				return new \WP_Error(
					'gripmcp_auth_locked',
					__( 'Too many failed authentication attempts from this address. Try again shortly.', 'gripmcp' ),
					array( 'status' => 429 )
				);
			}

			$this->record_auth_failure();

			return new \WP_Error(
				'gripmcp_unauthorized',
				__( 'Authentication required. Provide a Bearer token or Application Password.', 'gripmcp' ),
				array( 'status' => 401 )
			);
		}

		// Signing in is not enough: on a shop or membership site anyone can
		// have an account. Only administrators, and roles the site allowed.
		if ( ! $this->settings->user_may_connect( wp_get_current_user() ) ) {
			return new \WP_Error(
				'gripmcp_role_not_allowed',
				__( 'This WordPress account is not allowed to use GripMCP. A site administrator can allow its role on the GripMCP page in wp-admin, under Permissions.', 'gripmcp' ),
				array( 'status' => 403 )
			);
		}

		// An app signed in and may connect, so its Authorization header got
		// through. The Activity tab and the support report read this when
		// the header has not been tested, and as the last successful sign-in.
		Header_Check::note_signed_in();

		if ( ! $this->within_rate_limit( get_current_user_id() ) ) {
			return new \WP_Error(
				'gripmcp_rate_limited',
				sprintf(
					/* translators: %d: requests allowed per minute. */
					__( 'Too many requests from this account: more than %d in one minute. Wait a minute, then carry on.', 'gripmcp' ),
					$this->rate_limit( get_current_user_id() )
				),
				array( 'status' => 429 )
			);
		}

		/**
		 * Final authorization gate. Return a WP_Error to deny (e.g. IP allowlist
		 * or per-user policy from a premium module).
		 *
		 * @param true|\WP_Error   $result  Current result.
		 * @param \WP_REST_Request $request Request.
		 */
		return apply_filters( 'gripmcp/authorize', true, $request );
	}

	/**
	 * Handle a POST containing one or more JSON-RPC messages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_rpc( \WP_REST_Request $request ): \WP_REST_Response {
		$context = $this->build_context( $request );

		self::$handling = true;
		try {
			// An internal request built without a body has null here.
			$response = $this->server->handle( (string) $request->get_body(), $context );
		} finally {
			self::$handling = false;
		}

		// Notification-only batches produce no body (JSON-RPC 202 Accepted).
		if ( null === $response ) {
			return $this->finalize( new \WP_REST_Response( null, 202 ), $context, $request );
		}

		return $this->finalize( new \WP_REST_Response( $response, 200 ), $context, $request );
	}

	/**
	 * GET discovery/health response.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_discovery( \WP_REST_Request $request ): \WP_REST_Response {
		$body = array(
			'protocol'    => 'mcp',
			'transport'   => 'streamable-http',
			'endpoint'    => Short_Endpoint::url(),
			'endpoints'   => Discovery::resource_urls(),
			'server'      => get_bloginfo( 'name' ),
			'version'     => GRIPMCP_VERSION,
			'authMethods' => array( 'oauth2', 'bearer', 'application-password' ),
			'oauth'       => array(
				'authorization_server' => Discovery::authorization_server_metadata_url(),
				'protected_resource'   => Discovery::protected_resource_metadata_url(),
			),
		);

		return new \WP_REST_Response( $body, 200 );
	}

	/**
	 * Attach session, protocol, and caching headers to the outgoing response.
	 *
	 * Every MCP response is user-specific and must never be cached by proxies,
	 * CDNs, or LiteSpeed. Without explicit no-store headers, some hosts cache
	 * authenticated REST responses, which silently breaks token-bearing flows.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param Request_Context   $context  Context.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	private function finalize( \WP_REST_Response $response, Request_Context $context, \WP_REST_Request $request ): \WP_REST_Response {
		$session = $context->get_session_id();
		if ( '' !== $session ) {
			$response->header( 'Mcp-Session-Id', $session );
		}

		$version = $context->get_protocol_version();
		if ( '' !== $version ) {
			$response->header( 'MCP-Protocol-Version', $version );
		}

		// Prevent proxy / CDN / LiteSpeed from caching authenticated responses.
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );
		// LiteSpeed-specific: explicitly tell LSCache to skip this response.
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );

		return $response;
	}

	/**
	 * Build the per-request context object.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function build_context( \WP_REST_Request $request ): Request_Context {
		$session = $request->get_header( 'Mcp-Session-Id' );
		$sent    = ! empty( $session );
		if ( ! $sent ) {
			// Stateless-friendly: mint a session id but do not require server state.
			$session = 'sess_' . wp_generate_password( 24, false, false );
		}

		$version = $request->get_header( 'MCP-Protocol-Version' );

		$context = new Request_Context(
			wp_get_current_user(),
			(string) $session,
			$version ? (string) $version : '',
			$this->client_ip( $request )
		);

		if ( $sent ) {
			$context->mark_client_session();
		}

		return $context;
	}

	/**
	 * Best-effort client IP for logging (never trusted for auth).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function client_ip( \WP_REST_Request $request ): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $ip;
	}

	/**
	 * Simple fixed-window rate limiter: N requests per user per minute.
	 *
	 * @param int $user_id User id.
	 * @return bool True if the request is allowed.
	 */
	private function within_rate_limit( int $user_id ): bool {
		$limit = $this->rate_limit( $user_id );
		if ( $limit <= 0 ) {
			return true; // Unlimited.
		}

		$key   = 'gripmcp_rl_' . $user_id . '_' . gmdate( 'YmdHi' );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Requests one user may send in a minute; 0 for no ceiling.
	 *
	 * @param int $user_id User id.
	 */
	private function rate_limit( int $user_id ): int {
		/**
		 * Filter how many requests one user may send to the MCP endpoint in a
		 * minute. The ceiling is not on the settings screen; this is the way
		 * to change it.
		 *
		 * @param int $limit   Requests per minute; 0 for no ceiling.
		 * @param int $user_id User id.
		 */
		return max( 0, (int) apply_filters( 'gripmcp/rate_limit', $this->settings->rate_limit(), $user_id ) );
	}

	/**
	 * Failed authentication attempts tolerated from one address before further
	 * failures are refused outright.
	 *
	 * Set well above anything a working client produces. A connector whose
	 * access token has just expired can emit a handful of 401s at once, and the
	 * ceiling must sit far above that. Token entropy (256 bits) is what makes
	 * guessing infeasible; this is a speed bump and an audit-trail signal, not
	 * the thing standing between an attacker and a valid token.
	 */
	private const AUTH_FAILURE_LIMIT = 30;

	/**
	 * Lockout duration once the failure limit is reached.
	 */
	private const AUTH_LOCKOUT = 300;

	/**
	 * Transient key for the current source address.
	 */
	private function auth_failure_key(): string {
		// An IPv6 client counts by its /64, which it can pick addresses from.
		$ip = Client_Address::bucket();
		return 'gripmcp_authfail_' . md5( '' !== $ip ? $ip : 'unknown' );
	}

	/**
	 * Count a failed authentication attempt against this address.
	 */
	private function record_auth_failure(): void {
		$key   = $this->auth_failure_key();
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::AUTH_LOCKOUT );

		/**
		 * Fires on a failed authentication attempt against the MCP endpoint.
		 *
		 * Carries nothing: the address is already rate-limited above, and
		 * listeners only ever need the count.
		 */
		do_action( 'gripmcp/auth_failure' );
	}

	/**
	 * Whether this address is currently locked out.
	 */
	private function is_auth_locked_out(): bool {
		$limit = (int) apply_filters( 'gripmcp/auth_failure_limit', self::AUTH_FAILURE_LIMIT );
		if ( $limit <= 0 ) {
			return false;
		}
		return (int) get_transient( $this->auth_failure_key() ) >= $limit;
	}

	/**
	 * Whether the request arrived over HTTPS, accounting for TLS termination.
	 *
	 * `is_ssl()` only inspects $_SERVER['HTTPS'] and SERVER_PORT. On managed
	 * hosts that terminate TLS at a proxy or load balancer — which includes
	 * LiteSpeed setups and every CDN — those are unset on the PHP side even
	 * though the client genuinely connected over HTTPS. Trusting is_ssl()
	 * alone there produces a 403, and a 403 is not recoverable by refreshing a
	 * token: the client can only report the connection as broken. That failure
	 * mode is indistinguishable from an expired session but has nothing to do
	 * with tokens.
	 *
	 * The forwarded headers are only consulted when the site's own home URL is
	 * HTTPS, so a plain-HTTP site cannot be tricked into lowering the gate by
	 * spoofing a header.
	 */
	private function request_is_https(): bool {
		if ( is_ssl() ) {
			return true;
		}

		if ( 'https' !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ) ) {
			return false;
		}

		$forwarded = array(
			'HTTP_X_FORWARDED_PROTO' => 'https',
			'HTTP_X_FORWARDED_SSL'   => 'on',
			'HTTP_X_FORWARDED_SCHEME' => 'https',
			'HTTP_FRONT_END_HTTPS'   => 'on',
			'HTTP_X_URL_SCHEME'      => 'https',
		);

		foreach ( $forwarded as $key => $expected ) {
			if ( ! isset( $_SERVER[ $key ] ) ) {
				continue;
			}
			// Proxy chains send a comma-separated list. Read the last entry,
			// the one the proxy nearest this server added: the earlier ones
			// arrive from the client, which can write anything there.
			$hops  = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
			$value = strtolower( trim( (string) end( $hops ) ) );
			if ( $value === $expected ) {
				return true;
			}
		}

		// Cloudflare.
		if ( isset( $_SERVER['HTTP_CF_VISITOR'] ) ) {
			$visitor = json_decode( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ) ), true );
			if ( is_array( $visitor ) && 'https' === strtolower( (string) ( $visitor['scheme'] ?? '' ) ) ) {
				return true;
			}
		}

		/**
		 * Last-resort override for hosts that expose the scheme in some other
		 * way entirely.
		 *
		 * @param bool $is_https Current determination.
		 */
		return (bool) apply_filters( 'gripmcp/request_is_https', false );
	}

	/**
	 * Whether this looks like a loopback/local request, exempted from the HTTPS gate.
	 */
	private function is_local_request(): bool {
		$host = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return in_array( $host, array( '127.0.0.1', '::1' ), true );
	}
}
