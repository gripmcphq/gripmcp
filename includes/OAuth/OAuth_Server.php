<?php
/**
 * OAuth subsystem orchestrator.
 *
 * Wires the OAuth authorization-server endpoints into WordPress without relying
 * on REST (so it can emit redirects, HTML consent pages, and custom headers):
 *
 *   /.well-known/oauth-authorization-server   discovery (RFC 8414)
 *   /.well-known/oauth-protected-resource     discovery (RFC 9728)
 *   /.well-known/openid-configuration/<issuer path>, and the same documents
 *   under the REST namespace (/wp-json/gripmcp/v1/.well-known/…, or
 *   ?rest_route=), answered by serve_discovery() on init
 *   /gripmcp-oauth/register                    dynamic client registration
 *   /gripmcp-oauth/authorize                    user consent + code issuance
 *   /gripmcp-oauth/token                        code/refresh -> access token
 *
 * It also (a) registers the resource-server bearer provider that validates the
 * issued access tokens, and (b) adds a WWW-Authenticate header to the MCP
 * endpoint's 401 responses so Claude can discover this authorization server.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

use GripMCP\Settings;
use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class OAuth_Server {

	private Settings $settings;
	private Storage $storage;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->storage  = new Storage();
	}

	/**
	 * Attach hooks. Must run before the Authenticator service is resolved so the
	 * resource-server provider is included via the gripmcp/auth_providers filter.
	 */
	public function register(): void {
		$storage = $this->storage;

		// Resource-server side: validate OAuth access tokens.
		add_filter(
			'gripmcp/auth_providers',
			static function ( array $providers ) use ( $storage ): array {
				$providers[] = new OAuth_Bearer_Provider( $storage );
				return $providers;
			}
		);

		// Ensure OAuth tables exist (fresh installs and upgrades).
		add_action( 'init', array( Storage::class, 'maybe_install' ) );
		add_action( 'gripmcp/activated', array( Storage::class, 'install' ) );

		// Housekeeping: purge expired codes and tokens once a day. Without this
		// the token table grows without bound.
		add_action( 'gripmcp/oauth_gc', array( $this, 'run_gc' ) );
		add_action( 'init', array( $this, 'ensure_gc_scheduled' ) );
		add_action( 'gripmcp/deactivated', array( $this, 'unschedule_gc' ) );

		// A connection approved by someone who knew the old password does not
		// outlive it (RFC 9700, section 4.14.2: revoke on a security event),
		// and a deleted account leaves nothing behind.
		add_action( 'wp_set_password', array( $this, 'on_password_set' ), 10, 3 );
		add_action( 'after_password_reset', array( $this, 'on_password_reset' ), 10, 1 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 2 );
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ), 10, 1 );

		// The discovery documents, before anything else on init; then the
		// OAuth endpoints while WordPress parses the request.
		add_action( 'init', array( $this, 'serve_discovery' ), PHP_INT_MIN );
		add_action( 'parse_request', array( $this, 'route' ) );

		// Advertise the authorization server on the MCP endpoint's 401s.
		add_filter( 'rest_post_dispatch', array( $this, 'add_www_authenticate' ), 10, 3 );
	}

	/**
	 * The OAuth storage layer (used by the admin screen).
	 */
	public function storage(): Storage {
		return $this->storage;
	}

	/**
	 * Register the daily cleanup event if it is not already scheduled.
	 */
	public function ensure_gc_scheduled(): void {
		if ( ! wp_next_scheduled( 'gripmcp/oauth_gc' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gripmcp/oauth_gc' );
		}
	}

	/**
	 * Remove the scheduled cleanup on deactivation.
	 */
	public function unschedule_gc(): void {
		$timestamp = wp_next_scheduled( 'gripmcp/oauth_gc' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'gripmcp/oauth_gc' );
		}
	}

	/**
	 * Purge expired codes and tokens.
	 */
	public function run_gc(): void {
		$this->storage->gc();
	}

	/**
	 * wp_set_password (WordPress 6.2+): a password was set directly.
	 *
	 * WordPress 6.8 and later also call wp_set_password() at login to store
	 * the same password under a newer hash. That is not a new password, and
	 * revoking then would sign every app out on an ordinary login, so a
	 * password the old hash still accepts is left alone.
	 *
	 * @param mixed $password      New password, in plain text.
	 * @param mixed $user_id       User id.
	 * @param mixed $old_user_data The user before the change (WordPress 6.7+).
	 */
	public function on_password_set( $password, $user_id = 0, $old_user_data = null ): void {
		if ( $old_user_data instanceof \WP_User && is_string( $password )
			&& wp_check_password( $password, (string) $old_user_data->user_pass, (int) $user_id ) ) {
			return;
		}

		$this->revoke_for_password( (int) $user_id );
	}

	/**
	 * after_password_reset: the lost-password flow set a new password.
	 *
	 * @param mixed $user User.
	 */
	public function on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			$this->revoke_for_password( (int) $user->ID );
		}
	}

	/**
	 * profile_update: the profile screen, the REST API or wp_update_user()
	 * saved a user, which may include a new password.
	 *
	 * @param mixed $user_id       User id.
	 * @param mixed $old_user_data The user before the update.
	 */
	public function on_profile_update( $user_id, $old_user_data = null ): void {
		$user = get_userdata( (int) $user_id );

		if ( $user && $old_user_data instanceof \WP_User && ! hash_equals( (string) $old_user_data->user_pass, (string) $user->user_pass ) ) {
			$this->revoke_for_password( (int) $user_id );
		}
	}

	/**
	 * deleted_user: remove the account's OAuth rows.
	 *
	 * @param mixed $user_id User id.
	 */
	public function on_user_deleted( $user_id ): void {
		if ( (int) $user_id > 0 ) {
			$this->storage->forget_user( (int) $user_id );
		}
	}

	/**
	 * Revoke a user's OAuth tokens after their password changed. Access
	 * tokens made on the GripMCP page are kept, as WordPress keeps
	 * Application Passwords: they are credentials the person manages there.
	 *
	 * @param int $user_id User id.
	 */
	private function revoke_for_password( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		if ( $this->storage->revoke_user( $user_id ) > 0 ) {
			Event_Log::record(
				'tokens_revoked',
				array(
					'user_id' => (string) $user_id,
					'reason'  => 'password_changed',
				)
			);
		}
	}

	/**
	 * Answer the discovery documents, first thing on init.
	 *
	 * An app reads these before it has a token, to find where to register
	 * and sign in. Answering them while the request is parsed, as the OAuth
	 * endpoints are, left a window: a site's own code that redirects
	 * /.well-known/ or unknown addresses on init, wp_loaded or early in
	 * parse_request answered first, the app got the home page, and
	 * one-click connect failed with "Couldn't register". Plugins and the
	 * theme are loaded by init, so filters on home_url() and rest_url()
	 * still apply.
	 *
	 * Three forms, all with the same content:
	 *  - the host-root /.well-known/ addresses of RFC 8414 and RFC 9728;
	 *  - openid-configuration with the issuer's path appended, which clients
	 *    try after the OAuth form;
	 *  - the REST addresses (/wp-json/gripmcp/v1/.well-known/…, or
	 *    ?rest_route=), for hosts and sites that keep /.well-known/ from
	 *    WordPress. They are answered here rather than as REST routes, so a
	 *    plugin that closes the REST API to visitors does not hide documents
	 *    the host-root form serves to anyone anyway.
	 */
	public function serve_discovery(): void {
		if ( ! $this->settings->get( 'oauth_enabled', true ) ) {
			return;
		}

		$path = $this->current_path();

		// RFC 8414 / RFC 9728 both allow a path after the well-known prefix,
		// and MCP clients probe that form. For the authorization server it is
		// the issuer's path; the bare form keeps the site-root issuer for
		// clients that read it without discovery.
		if ( $this->path_starts_with( $path, '.well-known/oauth-authorization-server' ) ) {
			$suffix = $this->path_suffix( $path, '.well-known/oauth-authorization-server' );
			$issuer = $this->is_issuer_suffix( $suffix ) ? Discovery::issuer() : Discovery::root_issuer();

			Http::json( Discovery::authorization_server_metadata( $issuer ), 200, 'discovery' );
		}

		if ( $this->path_starts_with( $path, '.well-known/oauth-protected-resource' ) ) {
			$this->send_protected_resource( $this->path_suffix( $path, '.well-known/oauth-protected-resource' ) );
		}

		// A bare /.well-known/openid-configuration belongs to whatever OpenID
		// provider the site runs; only the form carrying our issuer is ours.
		if ( $this->path_starts_with( $path, '.well-known/openid-configuration' )
			&& $this->is_issuer_suffix( $this->path_suffix( $path, '.well-known/openid-configuration' ) ) ) {
			Http::json( Discovery::openid_configuration( Discovery::issuer() ), 200, 'discovery' );
		}

		$sub = $this->rest_subpath( $path );
		if ( null === $sub ) {
			return;
		}

		if ( '.well-known/oauth-protected-resource' === $sub || 0 === strpos( $sub, '.well-known/oauth-protected-resource/' ) ) {
			$this->send_protected_resource( trim( substr( $sub, strlen( '.well-known/oauth-protected-resource' ) ), '/' ) );
		}

		// The rest belong to the namespace issuer, which plain permalinks
		// don't have.
		if ( ! Discovery::has_namespace_issuer() ) {
			return;
		}

		if ( '.well-known/oauth-authorization-server' === $sub ) {
			Http::json( Discovery::authorization_server_metadata( Discovery::issuer() ), 200, 'discovery' );
		}

		if ( '.well-known/openid-configuration' === $sub ) {
			Http::json( Discovery::openid_configuration( Discovery::issuer() ), 200, 'discovery' );
		}

		if ( 'oauth/jwks' === $sub ) {
			Http::json( array( 'keys' => array() ), 200, 'discovery' );
		}
	}

	/**
	 * Send the protected-resource metadata for the resource a path names.
	 *
	 * The path after the metadata address names the resource the client is
	 * asking about. Echo that one back (once we recognise it) so the
	 * `resource` value matches whichever endpoint, short or REST, the client
	 * was configured with.
	 *
	 * @param string $suffix Path after the metadata address, below the home.
	 */
	private function send_protected_resource( string $suffix ): void {
		$requested = '' === $suffix ? '' : home_url( '/' . $suffix );

		Http::json( Discovery::protected_resource_metadata( $requested ), 200, 'discovery' );
	}

	/**
	 * Whether the path after a host-root well-known prefix is the namespace
	 * issuer's: its path below the host root, or below the home for a site
	 * in a subfolder.
	 *
	 * @param string $suffix Path after the prefix.
	 */
	private function is_issuer_suffix( string $suffix ): bool {
		if ( '' === $suffix || ! Discovery::has_namespace_issuer() ) {
			return false;
		}

		$issuer = Discovery::issuer_path();
		if ( $suffix === $issuer ) {
			return true;
		}

		$home = Short_Endpoint::home_path();

		return '' !== $home && 0 === strpos( $issuer, $home . '/' ) && substr( $issuer, strlen( $home ) + 1 ) === $suffix;
	}

	/**
	 * The part of a request to GripMCP's REST namespace after the namespace,
	 * in either form (/wp-json/gripmcp/v1/… or ?rest_route=/gripmcp/v1/…), or
	 * null when the request is not to the namespace.
	 *
	 * @param string $path Current path.
	 */
	private function rest_subpath( string $path ): ?string {
		$namespace = GRIPMCP_REST_NAMESPACE . '/';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with fixed addresses only; nothing is stored or changed.
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
			$route = ltrim( sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ), '/' );

			return 0 === strpos( $route, $namespace ) ? trim( substr( $route, strlen( $namespace ) ), '/' ) : null;
		}

		$rest       = trim( rest_get_url_prefix(), '/' ) . '/' . $namespace;
		$home       = Short_Endpoint::home_path();
		$candidates = '' === $home ? array( $rest ) : array( $rest, $home . '/' . $rest );

		foreach ( $candidates as $candidate ) {
			if ( 0 === strpos( $path, $candidate ) ) {
				return trim( substr( $path, strlen( $candidate ) ), '/' );
			}
		}

		return null;
	}

	/**
	 * Inspect the request path and dispatch the OAuth endpoints.
	 *
	 * @param \WP $wp Environment (unused; path read from the request).
	 */
	public function route( $wp ): void {
		if ( ! $this->settings->get( 'oauth_enabled', true ) ) {
			return;
		}

		$path = $this->current_path();

		// While the MCP endpoint is switched off, nothing could use a new
		// connection, so none is registered or authorized; refreshing an
		// existing one still works, ready for when it is switched on again.
		$off = __( 'GripMCP is switched off on this site, so no app can connect to it. A site administrator can turn it on with the switch at the top of the GripMCP page in wp-admin.', 'gripmcp' );

		if ( $this->path_is( $path, 'gripmcp-oauth/register' ) ) {
			$this->require_post();
			if ( ! $this->settings->is_enabled() ) {
				Http::error( 'access_denied', $off, 403, 'register' );
			}
			( new Register_Endpoint( $this->storage, $this->settings ) )->handle();
		}

		if ( $this->path_is( $path, 'gripmcp-oauth/authorize' ) ) {
			if ( ! $this->settings->is_enabled() ) {
				wp_die( esc_html( $off ), esc_html__( 'GripMCP is switched off', 'gripmcp' ), array( 'response' => 403 ) );
			}
			( new Authorize_Endpoint( $this->storage ) )->handle();
		}

		if ( $this->path_is( $path, 'gripmcp-oauth/token' ) ) {
			$this->require_post();
			( new Token_Endpoint( $this->storage ) )->handle();
		}

		// Not an OAuth route — let WordPress continue.
	}

	/**
	 * Add the WWW-Authenticate header to unauthorized MCP responses.
	 *
	 * @param mixed            $response Response (usually WP_REST_Response).
	 * @param mixed            $server   REST server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function add_www_authenticate( $response, $server, $request ) {
		if ( ! $this->settings->get( 'oauth_enabled', true ) ) {
			return $response;
		}

		if ( ! ( $response instanceof \WP_REST_Response ) || ! ( $request instanceof \WP_REST_Request ) ) {
			return $response;
		}

		$route = ltrim( (string) $request->get_route(), '/' );
		if ( 0 !== strpos( $route, GRIPMCP_REST_NAMESPACE ) ) {
			return $response;
		}

		if ( 401 === $response->get_status() ) {
			// Point the client at metadata for the URL it actually called, not
			// a fixed one: a connector configured with /mcp must be told about
			// /mcp, and one configured with the REST route about the REST route.
			// The REST address, not /.well-known/: it reaches WordPress where
			// /.well-known/ is kept from it (see Discovery).
			$resource = Discovery::resource_for( $this->current_request_url() );

			$response->header(
				'WWW-Authenticate',
				sprintf(
					'Bearer realm="%s", resource_metadata="%s"',
					esc_attr( $resource ),
					Discovery::protected_resource_metadata_rest_url( $resource )
				)
			);

			// A 401 on the MCP endpoint is the moment a working connector turns
			// into a broken one. Record why, so the cause is a fact rather than
			// a hypothesis. Deduplicated per minute so a retrying client cannot
			// flood the log.
			$this->log_unauthorized( $request );
		}

		return $response;
	}

	/**
	 * Log an unauthorized MCP request, with the most likely cause.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function log_unauthorized( \WP_REST_Request $request ): void {
		// Event_Log keeps one of these a minute for each reason.
		$header = (string) $request->get_header( 'authorization' );

		if ( '' === $header ) {
			// No Authorization header reached PHP at all. On LiteSpeed and
			// other CGI setups this usually means the header is being stripped
			// before PHP sees it, which is a server configuration problem, not
			// a token problem.
			$reason = 'no_authorization_header';
			$token  = '';
		} elseif ( 0 !== stripos( $header, 'bearer ' ) ) {
			// Another scheme (Basic), or a header too short to hold one:
			// on PHP 7 substr() past the end returns false, a TypeError here.
			$reason = 'non_oauth_credential';
			$token  = '';
		} else {
			$token  = trim( substr( $header, 7 ) );
			$reason = 0 === strncmp( $token, 'wpmcpo_', 7 )
				? 'access_token_rejected'
				: 'non_oauth_credential';
		}

		Event_Log::record(
			'mcp_unauthorized',
			array(
				'reason' => $reason,
				'token'  => Event_Log::fingerprint( $token ),
			)
		);
	}

	/**
	 * Current request path, trimmed of slashes.
	 */
	private function current_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
	}

	/**
	 * The current request rebuilt as an absolute URL on this site, without any
	 * query string. Used only to recognise which of our own endpoints was
	 * called; never trusted as input.
	 */
	private function current_request_url(): string {
		$path = $this->current_path();
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) + 1 );
		}

		return home_url( '/' . $path );
	}

	/**
	 * The portion of a path that follows a matched route prefix.
	 *
	 * Returns '' when the path is exactly the route (no appended resource).
	 *
	 * @param string $path  Current path.
	 * @param string $route Route prefix that already matched.
	 */
	private function path_suffix( string $path, string $route ): string {
		$candidates = array( $route );
		$home       = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home ) {
			$candidates[] = $home . '/' . $route;
		}

		foreach ( $candidates as $candidate ) {
			if ( 0 === strpos( $path, $candidate . '/' ) ) {
				return trim( substr( $path, strlen( $candidate ) + 1 ), '/' );
			}
		}

		return '';
	}

	/**
	 * Match a path against a route, tolerating a subdirectory install prefix.
	 *
	 * @param string $path  Current path.
	 * @param string $route Target route.
	 */
	private function path_is( string $path, string $route ): bool {
		if ( $path === $route ) {
			return true;
		}
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && $path === $home . '/' . $route ) {
			return true;
		}
		return false;
	}

	/**
	 * Match a path against a route, allowing an appended resource path.
	 *
	 * @param string $path  Current path.
	 * @param string $route Target route prefix.
	 */
	private function path_starts_with( string $path, string $route ): bool {
		if ( $this->path_is( $path, $route ) ) {
			return true;
		}

		$candidates = array( $route );
		$home       = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home ) {
			$candidates[] = $home . '/' . $route;
		}

		foreach ( $candidates as $candidate ) {
			if ( 0 === strpos( $path, $candidate . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Require POST; otherwise emit 405.
	 */
	private function require_post(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method ) {
			Http::error( 'invalid_request', __( 'This endpoint requires POST.', 'gripmcp' ), 405, 'discovery' );
		}
	}
}
