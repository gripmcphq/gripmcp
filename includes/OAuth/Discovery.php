<?php
/**
 * OAuth discovery metadata.
 *
 * Produces the two documents Claude's connector probes for when it encounters a
 * protected MCP server: RFC 9728 protected-resource metadata and RFC 8414
 * authorization-server metadata. Also owns the canonical endpoint URLs so every
 * other class agrees on them.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Discovery {

	/**
	 * The OAuth issuer the protected-resource metadata names.
	 *
	 * GripMCP's REST namespace (https://example.com/wp-json/gripmcp/v1) where
	 * pretty permalinks are on, else the site root. An issuer with a path
	 * gives clients a second place to find the sign-in metadata: after the
	 * host-root /.well-known/ forms they try openid-configuration appended to
	 * the issuer, which is an ordinary REST address. Hosts that keep
	 * /.well-known/ for themselves, and sites whose own code redirects it,
	 * still let that one through. A query string can't be part of an issuer,
	 * so plain permalinks keep the site root.
	 */
	public static function issuer(): string {
		$root = self::root_issuer();

		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return $root;
		}

		$rest = untrailingslashit( rest_url( GRIPMCP_REST_NAMESPACE ) );

		// Only on this site's own scheme and host, without a query: anything
		// else could not be reached by appending a path.
		$parts = wp_parse_url( $rest );
		$home  = wp_parse_url( $root );
		if ( ! is_array( $parts ) || ! is_array( $home ) || isset( $parts['query'] )
			|| strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) )
			|| strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== strtolower( (string) ( $home['scheme'] ?? '' ) ) ) {
			return $root;
		}

		return $rest;
	}

	/**
	 * The site-root issuer, which the bare host-root metadata document keeps
	 * naming for clients that read it without discovery.
	 */
	public static function root_issuer(): string {
		return untrailingslashit( home_url( '/' ) );
	}

	/**
	 * Whether the issuer is the REST namespace rather than the site root.
	 */
	public static function has_namespace_issuer(): bool {
		return self::issuer() !== self::root_issuer();
	}

	/**
	 * The issuer's path below the host root, without slashes ('' for a
	 * site-root issuer on a site at the root of its domain).
	 */
	public static function issuer_path(): string {
		return trim( (string) wp_parse_url( self::issuer(), PHP_URL_PATH ), '/' );
	}

	/**
	 * The protected resource identifier — the endpoint we advertise by default.
	 *
	 * This is the short URL where it is reachable, and the REST URL otherwise.
	 */
	public static function resource(): string {
		return untrailingslashit( Short_Endpoint::url() );
	}

	/**
	 * Every URL this server answers MCP on, most preferred first.
	 *
	 * A client may legitimately have been configured with any of these, and
	 * RFC 9728 expects the metadata we hand back to name the one it actually
	 * asked about — see resource_for().
	 *
	 * @return string[]
	 */
	public static function resource_urls(): array {
		$urls = array();

		if ( Short_Endpoint::is_available() ) {
			$urls[] = untrailingslashit( home_url( '/' . Short_Endpoint::path() ) );
		}

		$urls[] = untrailingslashit( rest_url( GRIPMCP_REST_NAMESPACE . '/rpc' ) );
		$urls[] = untrailingslashit( rest_url( GRIPMCP_REST_NAMESPACE . '/mcp' ) );

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Resolve the resource identifier to advertise for a given requested URL.
	 *
	 * MCP clients following the 2025-06-18 spec compare the `resource` value in
	 * protected-resource metadata against the server URL they were configured
	 * with, and refuse the handshake on a mismatch. Since the same server now
	 * answers on both a short and a long URL, echoing one fixed value would
	 * break whichever client used the other. Unrecognised input falls back to
	 * the default rather than being reflected.
	 *
	 * @param string $requested URL the client is asking about.
	 */
	public static function resource_for( string $requested ): string {
		$requested = untrailingslashit( trim( $requested ) );
		if ( '' === $requested ) {
			return self::resource();
		}

		foreach ( self::resource_urls() as $url ) {
			if ( 0 === strcasecmp( $url, $requested ) ) {
				return $url;
			}
		}

		return self::resource();
	}

	public static function authorize_url(): string {
		return home_url( '/gripmcp-oauth/authorize' );
	}

	public static function token_url(): string {
		return home_url( '/gripmcp-oauth/token' );
	}

	public static function register_url(): string {
		return home_url( '/gripmcp-oauth/register' );
	}

	/**
	 * The RFC 9728 metadata URL for a resource.
	 *
	 * The resource's own path is appended to the well-known prefix, which is
	 * the form the spec defines and the form MCP clients probe. With no
	 * argument it describes the default endpoint.
	 *
	 * @param string $resource Resource URL to describe. Defaults to resource().
	 */
	public static function protected_resource_metadata_url( string $resource = '' ): string {
		$base = home_url( '/.well-known/oauth-protected-resource' );
		$path = self::resource_path( $resource );

		return '' === $path ? $base : $base . '/' . $path;
	}

	/**
	 * The same metadata at its REST address, in the ?rest_route= form: the
	 * URL the MCP endpoint's 401 points clients at.
	 *
	 * RFC 9728 lets the WWW-Authenticate header name any URL. This one
	 * reaches WordPress where /.well-known/ does not: hosts that answer
	 * /.well-known/ themselves, server rules that refuse paths with a dot
	 * segment (a query string is never matched by them), sites whose own
	 * code redirects /.well-known/, and sites in a subfolder. The host-root
	 * form keeps working for clients that probe it themselves.
	 *
	 * @param string $resource Resource URL to describe. Defaults to resource().
	 */
	public static function protected_resource_metadata_rest_url( string $resource = '' ): string {
		$path  = self::resource_path( $resource );
		$route = '/' . GRIPMCP_REST_NAMESPACE . '/.well-known/oauth-protected-resource' . ( '' === $path ? '' : '/' . $path );

		return add_query_arg( 'rest_route', $route, home_url( '/' ) );
	}

	/**
	 * A resource URL's path below the site's home, without slashes: the part
	 * appended to the metadata address to name that resource.
	 *
	 * @param string $resource Resource URL. Defaults to resource().
	 */
	private static function resource_path( string $resource ): string {
		if ( '' === $resource ) {
			$resource = self::resource();
		}

		$path = trim( (string) wp_parse_url( $resource, PHP_URL_PATH ), '/' );
		$home = Short_Endpoint::home_path();

		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) + 1 );
		}

		return $path;
	}

	/**
	 * Where the issuer's RFC 8414 metadata is: the well-known prefix with
	 * the issuer's path inserted after it.
	 */
	public static function authorization_server_metadata_url(): string {
		if ( ! self::has_namespace_issuer() ) {
			return home_url( '/.well-known/oauth-authorization-server' );
		}

		return self::origin() . '/.well-known/oauth-authorization-server/' . self::issuer_path();
	}

	/**
	 * The site's scheme, host and port: where an RFC 8414 well-known address
	 * starts, whatever folder WordPress is in.
	 */
	private static function origin(): string {
		$home = wp_parse_url( home_url( '/' ) );
		$home = is_array( $home ) ? $home : array();
		$port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';

		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . $port;
	}

	/**
	 * The empty key set the OpenID document points at: GripMCP issues no
	 * ID tokens, so there are no signing keys to publish.
	 */
	public static function jwks_url(): string {
		return rest_url( GRIPMCP_REST_NAMESPACE . '/oauth/jwks' );
	}

	/**
	 * RFC 9728 protected-resource metadata.
	 *
	 * @param string $requested The resource URL the client probed for, if any.
	 * @return array<string, mixed>
	 */
	public static function protected_resource_metadata( string $requested = '' ): array {
		return array(
			'resource'                 => self::resource_for( $requested ),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => array( 'mcp' ),
		);
	}

	/**
	 * RFC 8414 authorization-server metadata.
	 *
	 * RFC 8414 requires the `issuer` to be the one whose address the client
	 * built, so the caller says which: the site root for the bare host-root
	 * document, the namespace issuer for the documents found from it. Both
	 * name the same endpoints.
	 *
	 * @param string $issuer Issuer the document is for. Defaults to issuer().
	 * @return array<string, mixed>
	 */
	public static function authorization_server_metadata( string $issuer = '' ): array {
		return array(
			'issuer'                                => '' === $issuer ? self::issuer() : $issuer,
			'authorization_endpoint'                => self::authorize_url(),
			'token_endpoint'                        => self::token_url(),
			'registration_endpoint'                 => self::register_url(),
			'scopes_supported'                      => array( 'mcp' ),
			'response_types_supported'              => array( 'code' ),
			'response_modes_supported'              => array( 'query' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post', 'client_secret_basic' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
		);
	}

	/**
	 * The same metadata as an OpenID Connect discovery document, for the
	 * openid-configuration addresses clients try after the OAuth one.
	 *
	 * Clients that read it check it against the OpenID schema, which requires
	 * three fields RFC 8414 does not. GripMCP issues no ID tokens, so the key
	 * set they point at is empty.
	 *
	 * @param string $issuer Issuer the document is for.
	 * @return array<string, mixed>
	 */
	public static function openid_configuration( string $issuer ): array {
		return array_merge(
			self::authorization_server_metadata( $issuer ),
			array(
				'jwks_uri'                              => self::jwks_url(),
				'subject_types_supported'               => array( 'public' ),
				'id_token_signing_alg_values_supported' => array( 'RS256' ),
			)
		);
	}
}
