<?php
/**
 * Bearer-token authentication provider.
 *
 * Resolves `Authorization: Bearer wpmcp_...` headers to a WordPress user via
 * the `determine_current_user` filter. It only touches requests carrying our
 * token prefix, so it never interferes with JWT/OAuth plugins or normal auth.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

use GripMCP\Contracts\Auth_Provider_Interface;

defined( 'ABSPATH' ) || exit;

final class Bearer_Token_Provider implements Auth_Provider_Interface {

	private Token_Repository $tokens;

	/**
	 * Per-request memoized result to avoid re-verifying on repeated filter calls.
	 *
	 * @var int|null
	 */
	private ?int $resolved = null;

	public function __construct( Token_Repository $tokens ) {
		$this->tokens = $tokens;
	}

	public function get_id(): string {
		return 'bearer';
	}

	public function register(): void {
		add_filter( 'determine_current_user', array( $this, 'resolve_user' ), 20 );
		// Ensure REST does not reject the request before our user is applied.
		add_filter( 'rest_authentication_errors', array( $this, 'allow_when_authenticated' ), 20 );
	}

	/**
	 * Resolve the current user from a Bearer token when present.
	 *
	 * @param int|false $user_id Current determination.
	 * @return int|false
	 */
	public function resolve_user( $user_id ) {
		if ( ! empty( $user_id ) ) {
			return $user_id; // Another method already authenticated the user.
		}

		// An MCP token authenticates MCP requests only, once WordPress is
		// serving one. Resolving it anywhere else would make it a general
		// WordPress credential, bypassing every per-request gate in
		// Rest_Controller, and reaching admin-post, where it could approve its
		// own held calls. A "no" here is not remembered: WordPress asks again
		// when it serves the REST request.
		if ( ! Token_Scope::may_sign_in() ) {
			return $user_id;
		}

		if ( null !== $this->resolved ) {
			return $this->resolved > 0 ? $this->resolved : $user_id;
		}

		$token = $this->extract_token();
		if ( '' === $token ) {
			$this->resolved = 0;
			return $user_id;
		}

		$resolved       = $this->tokens->verify( $token );
		$this->resolved = $resolved;

		// The URL only suggested an MCP request; Token_Scope checks the route
		// WordPress actually serves.
		Token_Scope::mark( $resolved );

		return $resolved > 0 ? $resolved : $user_id;
	}

	/**
	 * Prevent REST from short-circuiting with a 401 once we've authenticated.
	 *
	 * @param mixed $errors Current auth errors.
	 * @return mixed
	 */
	public function allow_when_authenticated( $errors ) {
		if ( true === $errors || is_wp_error( $errors ) ) {
			return $errors;
		}

		if ( $this->resolved && $this->resolved > 0 ) {
			return true;
		}

		return $errors;
	}

	/**
	 * Extract the Bearer token from the Authorization header.
	 */
	private function extract_token(): string {
		$header = '';

		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) );
		} elseif ( function_exists( 'getallheaders' ) ) {
			$all = getallheaders();
			foreach ( $all as $key => $value ) {
				if ( 'authorization' === strtolower( (string) $key ) ) {
					$header = trim( sanitize_text_field( (string) $value ) );
					break;
				}
			}
		}

		if ( '' === $header || 0 !== stripos( $header, 'bearer ' ) ) {
			return '';
		}

		$token = trim( substr( $header, 7 ) );

		// Only claim tokens with our prefix.
		return 0 === strncmp( $token, 'wpmcp_', 6 ) ? $token : '';
	}
}
