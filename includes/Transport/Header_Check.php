<?php
/**
 * Authorization header check.
 *
 * Many hosts (LiteSpeed and other CGI or FastCGI setups) drop the
 * Authorization header before PHP sees it, and then every app is refused
 * however good its token. The connection log can only hint at that, so the
 * GripMCP screen tests it, the way core's Site Health tests the same header:
 * after the page has loaded, the administrator's browser sends the site one
 * request carrying a made-up Bearer header, and the site answers whether it
 * arrived and remembers the answer. The server never calls itself, so a host
 * whose loopback requests hang cannot stall the screen, and the request comes
 * in from outside through any proxy or CDN in front of the site, as an app's
 * does.
 *
 * Until it has been tested (the first visit, or a site behind HTTP password
 * protection, where the browser's own credentials would be replaced), the
 * result is "unknown" and the screen falls back to the log, helped by the
 * time of the last request that signed in.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

defined( 'ABSPATH' ) || exit;

final class Header_Check {

	public const PASSES   = 'passes';
	public const STRIPPED = 'stripped';
	public const UNKNOWN  = 'unknown';

	/** Query argument that marks the check request. */
	private const QUERY_ARG = 'gripmcp_header_check';

	/** Cached result. */
	private const TRANSIENT = 'gripmcp_header_check';

	/** When a request last signed in to the endpoint (Unix time). */
	private const SIGNED_IN_OPTION = 'gripmcp_last_signed_in';

	/** When the token endpoint last issued a token (Unix time). */
	private const TOKEN_ISSUED_OPTION = 'gripmcp_last_token_issued';

	/** The made-up token the check sends; it never signs anyone in. */
	private const TOKEN_PREFIX = 'gripmcp-selftest-';

	/** Nonce action: only the GripMCP screen's own test is remembered. */
	private const NONCE_ACTION = 'gripmcp_header_check';

	/** Who may record a result: whoever can open the GripMCP screen. */
	private const CAPABILITY = 'manage_options';

	/**
	 * Attach the answering side of the check.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_answer' ), 0 );
	}

	/**
	 * Answer a check request: whether the Authorization header it carried
	 * reached PHP. The answer holds nothing but the request's own random id
	 * and a yes or no, so calling it tells a stranger nothing. The answer is
	 * remembered only for the GripMCP screen's own test, signed with its
	 * nonce by someone who can open that screen, so no other page can set it.
	 */
	public function maybe_answer(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a yes/no about the request itself; the nonce is checked below before anything is stored.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) || ! is_string( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		$id = substr( sanitize_key( wp_unslash( $_GET[ self::QUERY_ARG ] ) ), 0, 40 );
		if ( '' === $id ) {
			return;
		}

		// sanitize_key() lowercased the id, so a hand-made test with capitals
		// is compared the same way.
		$received = strtolower( 'Bearer ' . self::TOKEN_PREFIX . $id ) === strtolower( self::authorization_header() );
		$recorded = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] )
			&& false !== wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE_ACTION )
			&& current_user_can( self::CAPABILITY );
		if ( $recorded ) {
			set_transient( self::TRANSIENT, $received ? self::PASSES : self::STRIPPED, DAY_IN_SECONDS );
		}

		nocache_headers();
		wp_send_json(
			array(
				'check'    => $id,
				'received' => $received,
				'recorded' => $recorded,
			)
		);
	}

	/**
	 * Whether apps' Authorization header reaches WordPress, as last tested
	 * from the GripMCP screen: one of PASSES, STRIPPED or UNKNOWN (not tested
	 * in the past day). Nothing is sent from here; see browser_test().
	 */
	public static function status(): string {
		$cached = get_transient( self::TRANSIENT );

		return in_array( $cached, array( self::PASSES, self::STRIPPED ), true ) ? (string) $cached : self::UNKNOWN;
	}

	/**
	 * What the GripMCP screen's script needs to run the test: whether to run
	 * it, where to send it and the header to send. It runs on every visit
	 * until the header has passed, so a fixed .htaccess shows at once, and
	 * then once a day. A site behind HTTP password protection is not tested,
	 * as in Site Health: the test header would replace the browser's own.
	 *
	 * @return array{run: bool, id: string, url: string, header: string}
	 */
	public static function browser_test(): array {
		$id = strtolower( wp_generate_password( 20, false ) );

		return array(
			'run'    => self::PASSES !== self::status() && ! wp_is_site_protected_by_basic_auth( 'front' ),
			'id'     => $id,
			'url'    => add_query_arg(
				array(
					self::QUERY_ARG => $id,
					'_wpnonce'      => wp_create_nonce( self::NONCE_ACTION ),
				),
				home_url( '/' )
			),
			'header' => 'Bearer ' . self::TOKEN_PREFIX . $id,
		);
	}

	/**
	 * Note that a request signed in to the endpoint, which proves its
	 * Authorization header arrived. Written at most once a minute, except
	 * that the first request after a token was issued is always written, so
	 * "an app got a token and nothing has signed in since" is exact.
	 */
	public static function note_signed_in(): void {
		$last = self::last_signed_in();
		if ( $last < time() - MINUTE_IN_SECONDS || $last <= (int) get_option( self::TOKEN_ISSUED_OPTION, 0 ) ) {
			// The memory limit too: wp-admin raises it before its screens are
			// built, so only a request like this one shows what apps get.
			$memory = function_exists( 'ini_get' ) ? (string) ini_get( 'memory_limit' ) : '';
			update_option(
				self::SIGNED_IN_OPTION,
				array(
					'time'   => time(),
					'memory' => substr( sanitize_text_field( $memory ), 0, 20 ),
				),
				true
			);
		}
	}

	/**
	 * Note that the token endpoint issued a token.
	 */
	public static function note_token_issued(): void {
		update_option( self::TOKEN_ISSUED_OPTION, time(), true );
	}

	/**
	 * When a request last signed in to the endpoint, or 0 if none has since
	 * this was first recorded.
	 */
	public static function last_signed_in(): int {
		$last = get_option( self::SIGNED_IN_OPTION, array() );

		return is_array( $last ) ? (int) ( $last['time'] ?? 0 ) : 0;
	}

	/**
	 * PHP's memory limit during the last request that signed in, or '' if
	 * none has been seen.
	 */
	public static function request_memory_limit(): string {
		$last = get_option( self::SIGNED_IN_OPTION, array() );

		return is_array( $last ) ? (string) ( $last['memory'] ?? '' ) : '';
	}

	/**
	 * The Authorization header as the sign-in code reads it: the server
	 * variable, its rewritten form, or the raw request headers.
	 */
	private static function authorization_header(): string {
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) );
		}
		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return trim( sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) );
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $key => $value ) {
				if ( 'authorization' === strtolower( (string) $key ) ) {
					return trim( sanitize_text_field( (string) $value ) );
				}
			}
		}

		return '';
	}
}
