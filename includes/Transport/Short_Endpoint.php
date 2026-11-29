<?php
/**
 * Short, human-friendly MCP endpoint.
 *
 * Makes the MCP server answer at `https://example.com/mcp` in addition to the
 * canonical REST route `/wp-json/gripmcp/v1/rpc`. This is presentation only — the
 * short path is translated into the same REST route before anything is served,
 * so authentication, permission callbacks, rate limiting, and every
 * `rest_post_dispatch` filter behave exactly as they do on the long URL. The
 * long URL keeps working forever; connectors already bound to it are untouched.
 *
 * Two mechanisms, deliberately:
 *
 *   1. A rewrite rule (`^mcp/?$` -> `index.php?rest_route=/gripmcp/v1/rpc`). This
 *      is the WordPress-native form and is what other plugins and caches see.
 *   2. A `parse_request` fallback that sets the same query var directly. The
 *      rewrite rule only exists once the rules have been flushed, and a plugin
 *      *update* never flushes them. Without the fallback, every site that
 *      updated instead of reactivating would get a 404 on the new URL.
 *
 * Both need pretty permalinks, because on a plain-permalink site the web server
 * never hands `/mcp` to WordPress at all. `is_available()` reports that, and
 * the admin screen falls back to advertising the long URL.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

defined( 'ABSPATH' ) || exit;

final class Short_Endpoint {

	/**
	 * Option holding the path + schema version the rewrite rules were flushed for.
	 */
	private const REWRITE_OPTION = 'gripmcp_rewrite_stamp';

	/**
	 * Bump when the shape of the rules changes, to force a re-flush.
	 */
	private const REWRITE_VERSION = '1';

	/**
	 * The path segment the endpoint answers on, without slashes.
	 *
	 * Empty disables the short endpoint entirely — useful if the site already
	 * has a page at /mcp. Override with `define( 'GRIPMCP_SHORT_PATH', 'ai' )`
	 * in wp-config.php, or with the filter below.
	 */
	public static function path(): string {
		$path = defined( 'GRIPMCP_SHORT_PATH' ) ? (string) GRIPMCP_SHORT_PATH : 'mcp';

		/**
		 * Filter the short MCP endpoint path.
		 *
		 * @param string $path Path segment, without slashes. Empty to disable.
		 */
		$path = (string) apply_filters( 'gripmcp/short_endpoint_path', $path );

		// The path is interpolated into a rewrite *regex*, so anything that
		// could carry regex meaning is stripped rather than escaped. A site
		// owner setting this cannot accidentally (or otherwise) inject a
		// pattern that matches more than the literal path they asked for.
		$path = (string) preg_replace( '#[^A-Za-z0-9_\-/]#', '', $path );

		return trim( $path, '/' );
	}

	/**
	 * Whether a short path is configured at all.
	 */
	public static function is_enabled(): bool {
		return '' !== self::path();
	}

	/**
	 * Whether the short path can actually be reached on this site.
	 *
	 * Plain permalinks mean the web server has no rule sending unknown paths to
	 * index.php, so WordPress never sees `/mcp` and cannot route it.
	 */
	public static function is_available(): bool {
		return self::is_enabled() && '' !== (string) get_option( 'permalink_structure', '' );
	}

	/**
	 * The URL to advertise to MCP clients.
	 *
	 * Falls back to the canonical REST URL wherever the short one would 404, so
	 * whatever this returns is always connectable.
	 */
	public static function url(): string {
		return self::is_available()
			? home_url( '/' . self::path() )
			: self::rest_url();
	}

	/**
	 * The canonical REST endpoint URL.
	 */
	public static function rest_url(): string {
		return rest_url( GRIPMCP_REST_NAMESPACE . '/rpc' );
	}

	/**
	 * The REST route the short path resolves to.
	 */
	public static function rest_route(): string {
		return '/' . GRIPMCP_REST_NAMESPACE . '/rpc';
	}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_rules' ) );

		// Flushing is deferred to wp_loaded, never done during init. Plugins
		// register rewrite rules across the whole of init, some later than us;
		// regenerating the rule set midway through would persist a set missing
		// theirs and break their URLs until something flushed again.
		add_action( 'wp_loaded', array( $this, 'maybe_flush' ) );

		// Priority 4: ahead of core's rest_api_loaded() at 10, which is what
		// actually serves the request once the query var is set.
		add_action( 'parse_request', array( $this, 'maybe_route' ), 4 );
	}

	/**
	 * Register the rewrite rule, flushing once if it is new.
	 */
	public function add_rules(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		add_rewrite_rule(
			'^' . self::path() . '/?$',
			'index.php?rest_route=' . self::rest_route(),
			'top'
		);
	}

	/**
	 * Flush rewrite rules once per path change, never on every request.
	 */
	public function maybe_flush(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$stamp = self::path() . '|' . self::REWRITE_VERSION;

		if ( (string) get_option( self::REWRITE_OPTION, '' ) === $stamp ) {
			return;
		}

		// Recorded *before* flushing: if the flush fails for any reason, the
		// parse_request fallback still serves the endpoint and we do not retry
		// an expensive operation on every subsequent request. Autoloaded,
		// because it is read on every request and a non-autoloaded option would
		// mean an extra query each time.
		update_option( self::REWRITE_OPTION, $stamp, true );

		// Soft flush — regenerates the in-database rules without touching
		// .htaccess, so no filesystem write is attempted.
		flush_rewrite_rules( false );
	}

	/**
	 * Drop the stamp so the next request re-adds and re-flushes the rules.
	 *
	 * Called on activation. Flushing here would be worse than useless: the
	 * activation request includes the plugin file without booting it, so the
	 * rewrite rule has not been added yet and we would flush it straight back
	 * out. Deferring to the next request's init gets it right.
	 */
	public static function invalidate_rules(): void {
		delete_option( self::REWRITE_OPTION );
	}

	/**
	 * Withdraw the rewrite rule, for deactivation.
	 *
	 * At deactivation the plugin is still loaded, so init has already
	 * registered the rule — a plain flush would simply write it back. It has to
	 * be pulled out of the pending rule set first.
	 */
	public static function remove_rules(): void {
		global $wp_rewrite;

		delete_option( self::REWRITE_OPTION );

		if ( $wp_rewrite instanceof \WP_Rewrite ) {
			unset( $wp_rewrite->extra_rules_top[ '^' . self::path() . '/?$' ] );
		}

		flush_rewrite_rules( false );
	}

	/**
	 * Translate a matching request into the MCP REST route.
	 *
	 * @param \WP $wp Environment.
	 */
	public function maybe_route( $wp ): void {
		if ( ! ( $wp instanceof \WP ) || ! self::is_enabled() ) {
			return;
		}

		// The rewrite rule already matched (or this is a genuine REST request).
		if ( ! empty( $wp->query_vars['rest_route'] ) ) {
			return;
		}

		if ( ! self::path_matches( self::current_path() ) ) {
			return;
		}

		$wp->query_vars['rest_route'] = self::rest_route();
	}

	/**
	 * Whether a request path (no leading slash) is the short endpoint.
	 *
	 * Tolerates a subdirectory install prefix and the `/index.php/...`
	 * permalink style.
	 *
	 * @param string $path Request path.
	 */
	public static function path_matches( string $path ): bool {
		$target = self::path();
		if ( '' === $target ) {
			return false;
		}

		$path = trim( $path, '/' );
		$home = self::home_path();

		$candidates = array( $target, 'index.php/' . $target );
		if ( '' !== $home ) {
			$candidates[] = $home . '/' . $target;
			$candidates[] = $home . '/index.php/' . $target;
		}

		return in_array( $path, $candidates, true );
	}

	/**
	 * Current request path, trimmed of slashes.
	 */
	public static function current_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
	}

	/**
	 * The site's home path (empty for a root install).
	 */
	public static function home_path(): string {
		return trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * Whether WordPress is serving a request to the MCP endpoint: the REST
	 * route (long or short URL, pretty or plain permalinks) and nothing else.
	 *
	 * The bearer auth providers ask this (through Auth\Token_Scope) so an MCP
	 * token resolves a user only on an MCP request. Without it, a token valid
	 * for the endpoint would also authenticate every other REST route,
	 * admin-ajax and admin-post, letting it act outside every GripMCP control
	 * (the group toggles, the destructive and approval gates, the rate limit
	 * and the audit log all live on the MCP route's permission callback and
	 * never run for those other requests).
	 *
	 * The answer is "no" until WordPress has started serving a REST request,
	 * so it is "no" when WordPress first works out who is signed in, before
	 * `init`. That is intended. WordPress asks again once it serves the REST
	 * request: WP_REST_Server::serve_request() clears its cached "no user"
	 * for exactly this, because its own Application Passwords follow the same
	 * rule.
	 */
	public static function is_mcp_request(): bool {
		// Not before WordPress itself is serving a REST request. The checks
		// below read the URL, which the caller writes, and a URL that names
		// the MCP route proves nothing about what will run: a script that
		// only loads WordPress (wp-comments-post.php, a plugin's own endpoint
		// file) never serves REST, a page load does not either, and a plugin
		// that acts for the signed-in user on `init` runs before any route is
		// known. In all of those a token must sign nobody in.
		if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		// The MCP route is only ever served by the front controller. Every other
		// entry point is refused as well, by name: admin-post.php?rest_route=/gripmcp/v1/x
		// or admin-post.php/wp-json/gripmcp/v1/ would pass the URL checks, and
		// a token could then load the approval page and approve its own calls.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) ) {
			return false;
		}

		// Plain permalinks: the route travels as a query var, e.g.
		// index.php?rest_route=/gripmcp/v1/rpc. WordPress lets a rest_route in
		// the query string or the POST body override the route a pretty URL
		// names, so a request to /mcp?rest_route=/wp/v2/users is served as
		// /wp/v2/users. Whenever one is present it alone decides: anything
		// outside our namespace is not an MCP request, whatever the path says.
		// phpcs:disable WordPress.Security.NonceVerification -- read-only route detection, not form handling.
		foreach ( array( $_POST, $_GET ) as $source ) {
			if ( ! array_key_exists( 'rest_route', $source ) ) {
				continue;
			}
			if ( ! is_string( $source['rest_route'] ) ) {
				return false;
			}
			$route = ltrim( sanitize_text_field( wp_unslash( $source['rest_route'] ) ), '/' );
			return 0 === strpos( $route, GRIPMCP_REST_NAMESPACE . '/' );
		}
		// phpcs:enable WordPress.Security.NonceVerification

		$path = self::current_path();
		if ( '' === $path ) {
			return false;
		}

		// Pretty permalinks: .../wp-json/gripmcp/v1/... . The REST prefix is
		// filterable, so read it rather than assuming "wp-json". Anchored to the
		// start of the path (after the home path), as WordPress's own REST
		// rewrite is, so /any-page/wp-json/gripmcp/v1/ does not count.
		$prefix = trim( (string) rest_get_url_prefix(), '/' );
		if ( '' !== $prefix ) {
			$route = $prefix . '/' . GRIPMCP_REST_NAMESPACE . '/';
			$home  = self::home_path();
			$roots = array( '', 'index.php/' );
			if ( '' !== $home ) {
				$roots[] = $home . '/';
				$roots[] = $home . '/index.php/';
			}
			foreach ( $roots as $root ) {
				if ( 0 === strpos( $path . '/', $root . $route ) ) {
					return true;
				}
			}
		}

		// The short, human-friendly endpoint (site.com/mcp), which is translated
		// into the REST route before dispatch but keeps its own REQUEST_URI.
		return self::path_matches( $path );
	}
}
