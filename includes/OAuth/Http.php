<?php
/**
 * Minimal HTTP helpers for the OAuth endpoints, which live outside the REST
 * pipeline and therefore emit responses directly.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class Http {

	/**
	 * Endpoints that are public documents by design and are safe to expose to
	 * any origin. Everything else — notably the token endpoint — gets no CORS
	 * header at all, so a browser on an unrelated origin cannot read the
	 * response even if it manages to send the request.
	 */
	private const PUBLIC_ENDPOINTS = array( 'discovery', 'register' );

	/**
	 * Emit a JSON response and stop.
	 *
	 * @param array<string, mixed> $data     Body.
	 * @param int                  $status   HTTP status.
	 * @param string               $endpoint Endpoint id, used to scope CORS.
	 */
	public static function json( array $data, int $status = 200, string $endpoint = 'discovery' ): void {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );

		// RFC 6749 section 5.1 requires no-store on token responses, and there
		// is no OAuth response any intermediary should ever retain.
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		// LiteSpeed-specific: explicitly tell LSCache to skip this response.
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Accel-Expires: 0' );

		if ( in_array( $endpoint, self::PUBLIC_ENDPOINTS, true ) ) {
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Protocol-Version' );
			header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		}

		echo wp_json_encode( $data );
		exit;
	}

	/**
	 * Emit an OAuth error object and stop.
	 *
	 * @param string $error       OAuth error code.
	 * @param string $description Human description.
	 * @param int    $status      HTTP status.
	 * @param string $endpoint    Endpoint id, used to scope CORS.
	 */
	public static function error( string $error, string $description = '', int $status = 400, string $endpoint = 'discovery' ): void {
		self::json(
			array(
				'error'             => $error,
				'error_description' => $description,
			),
			$status,
			$endpoint
		);
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string $url Destination.
	 */
	public static function redirect( string $url ): void {
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external OAuth redirect_uri, validated against registered clients.
		exit;
	}

	/**
	 * Append query args to a redirect URI, preserving any existing ones.
	 *
	 * @param string                $uri  Base URI.
	 * @param array<string, string> $args Query args.
	 */
	public static function build_redirect( string $uri, array $args ): string {
		$sep = ( false === strpos( $uri, '?' ) ) ? '?' : '&';
		return $uri . $sep . http_build_query( $args );
	}
}
