<?php
/**
 * OAuth resource-server auth provider.
 *
 * Validates `Authorization: Bearer wpmcpo_...` access tokens issued by this
 * plugin's OAuth server and resolves them to the mapped WordPress user. It only
 * claims the `wpmcpo_` prefix, so it never collides with personal access tokens
 * (`wpmcp_`) or other auth plugins.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

use GripMCP\Auth\Token_Scope;
use GripMCP\Contracts\Auth_Provider_Interface;

defined( 'ABSPATH' ) || exit;

final class OAuth_Bearer_Provider implements Auth_Provider_Interface {

	private Storage $storage;

	/**
	 * Memoized resolution for the current request.
	 *
	 * @var int|null
	 */
	private ?int $resolved = null;

	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	public function get_id(): string {
		return 'oauth';
	}

	public function register(): void {
		add_filter( 'determine_current_user', array( $this, 'resolve_user' ), 19 );
		add_filter( 'rest_authentication_errors', array( $this, 'allow_when_authenticated' ), 19 );
	}

	/**
	 * Resolve the current user from an OAuth access token.
	 *
	 * @param int|false $user_id Current determination.
	 * @return int|false
	 */
	public function resolve_user( $user_id ) {
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		// An MCP access token authenticates MCP requests only, once WordPress is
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

		$resolved       = $this->storage->validate_access_token( $token );
		$this->resolved = $resolved;

		// The URL only suggested an MCP request; Token_Scope checks the route
		// WordPress actually serves.
		Token_Scope::mark( $resolved );

		return $resolved > 0 ? $resolved : $user_id;
	}

	/**
	 * Let REST proceed once we've authenticated the user.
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
	 * Extract a `wpmcpo_` Bearer token from the Authorization header.
	 */
	private function extract_token(): string {
		$header = '';

		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = trim( sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) );
		} elseif ( function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $key => $value ) {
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

		// Only claim OAuth access tokens.
		return 0 === strncmp( $token, 'wpmcpo_', 7 ) ? $token : '';
	}
}
