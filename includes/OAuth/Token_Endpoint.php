<?php
/**
 * Token endpoint (OAuth 2.1).
 *
 * Exchanges an authorization code (verifying the PKCE code_verifier) for an
 * access token + refresh token, and rotates refresh tokens on the
 * refresh_token grant.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

use GripMCP\Settings;
use GripMCP\Transport\Header_Check;

defined( 'ABSPATH' ) || exit;

final class Token_Endpoint {

	/**
	 * The request fields the two grants read. Nothing else in the body is.
	 */
	private const PARAMS = array( 'grant_type', 'code', 'redirect_uri', 'code_verifier', 'refresh_token', 'client_id', 'client_secret' );

	private Storage $storage;

	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Handle POST /gripmcp-oauth/token.
	 */
	public function handle(): void {
		$params     = $this->read_params();
		$grant_type = isset( $params['grant_type'] ) ? (string) $params['grant_type'] : '';

		if ( 'authorization_code' === $grant_type ) {
			$this->handle_code( $params );
			return;
		}
		if ( 'refresh_token' === $grant_type ) {
			$this->handle_refresh( $params );
			return;
		}

		// Anyone can post here without signing in, so the grant they sent is
		// not logged as they wrote it: the log is shown on the Activity tab
		// and quoted in the support email.
		$this->fail(
			'unsupported_grant_type',
			__( 'Unsupported grant_type.', 'gripmcp' ),
			400,
			'' === $grant_type ? '' : 'other',
			$this->client_id( $params ),
			'unsupported_grant_type'
		);
	}

	/**
	 * authorization_code grant.
	 *
	 * @param array<string, mixed> $params Request params.
	 */
	private function handle_code( array $params ): void {
		$code          = (string) ( $params['code'] ?? '' );
		$client_id     = $this->client_id( $params );
		$redirect_uri  = (string) ( $params['redirect_uri'] ?? '' );
		$code_verifier = (string) ( $params['code_verifier'] ?? '' );

		if ( '' === $code ) {
			$this->fail( 'invalid_request', __( 'Missing code.', 'gripmcp' ), 400, 'authorization_code', $client_id, 'no_code' );
		}

		$row = $this->storage->consume_code( $code );
		if ( ! $row ) {
			$this->fail( 'invalid_grant', __( 'The authorization code is invalid or expired.', 'gripmcp' ), 400, 'authorization_code', $client_id, 'code_not_found_or_expired' );
		}

		// A public client may omit client_id when it is unambiguous from the
		// grant itself; RFC 6749 only requires it for unauthenticated clients,
		// and rejecting the request outright turns a recoverable omission into
		// a permanently broken connection.
		if ( '' === $client_id ) {
			$client_id = (string) $row['client_id'];
		}

		$client = $this->storage->get_client( $client_id );
		if ( ! $client ) {
			$this->fail( 'invalid_client', __( 'Unknown client.', 'gripmcp' ), 401, 'authorization_code', $client_id, 'client_not_registered' );
		}
		if ( ! $this->client_authenticated( $client, $params ) ) {
			$this->fail( 'invalid_client', __( 'Client authentication failed.', 'gripmcp' ), 401, 'authorization_code', $client_id, 'client_secret_mismatch' );
		}

		if ( (string) $row['client_id'] !== $client_id || (string) $row['redirect_uri'] !== $redirect_uri ) {
			$this->fail( 'invalid_grant', __( 'The authorization code does not match this request.', 'gripmcp' ), 400, 'authorization_code', $client_id, 'code_client_or_redirect_mismatch' );
		}

		// Verify PKCE.
		if ( '' === $code_verifier || ! $this->verify_pkce( $code_verifier, (string) $row['code_challenge'] ) ) {
			$this->fail( 'invalid_grant', __( 'PKCE verification failed.', 'gripmcp' ), 400, 'authorization_code', $client_id, 'pkce_mismatch' );
		}

		// Every token descended from this approval shares a family, so a
		// replayed refresh token can revoke all of them at once.
		$this->issue_tokens(
			(int) $row['user_id'],
			$client_id,
			(string) $row['scope'],
			(string) $row['resource'],
			Storage::new_family(),
			0,
			0,
			'authorization_code'
		);
	}

	/**
	 * refresh_token grant.
	 *
	 * @param array<string, mixed> $params Request params.
	 */
	private function handle_refresh( array $params ): void {
		$refresh   = (string) ( $params['refresh_token'] ?? '' );
		$client_id = $this->client_id( $params );

		if ( '' === $refresh ) {
			$this->fail( 'invalid_request', __( 'Missing refresh_token.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'no_refresh_token' );
		}

		// Read the row whether or not it is still valid: a rotated or revoked
		// token turning up again is the theft signal rotation exists for.
		$row = $this->storage->find_refresh_token( $refresh );
		if ( ! $row ) {
			$this->fail( 'invalid_grant', __( 'The refresh token is invalid or expired.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'refresh_token_unknown', $refresh );
		}

		// The refresh token itself identifies the client. Requiring the client
		// to restate it in the body is stricter than the spec and turns a
		// harmless omission into a dead connector.
		if ( '' === $client_id ) {
			$client_id = (string) $row['client_id'];
		}

		if ( (string) $row['client_id'] !== $client_id ) {
			$this->fail( 'invalid_grant', __( 'The refresh token was not issued to this client.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'refresh_client_mismatch', $refresh );
		}

		$client = $this->storage->get_client( $client_id );
		if ( ! $client ) {
			$this->fail( 'invalid_client', __( 'Unknown client.', 'gripmcp' ), 401, 'refresh_token', $client_id, 'client_registration_missing', $refresh );
		}
		if ( ! $this->client_authenticated( $client, $params ) ) {
			$this->fail( 'invalid_client', __( 'Client authentication failed.', 'gripmcp' ), 401, 'refresh_token', $client_id, 'client_secret_mismatch', $refresh );
		}

		$now     = time();
		$expires = (int) strtotime( (string) $row['expires_at'] . ' UTC' );
		$rotated = empty( $row['rotated_at'] ) ? 0 : (int) strtotime( (string) $row['rotated_at'] . ' UTC' );

		// Signed out on purpose: the account's password changed. The app
		// holds the token honestly, so this is no theft signal, and saying
		// "already used" would send the owner looking for a copy that
		// doesn't exist.
		if ( ! empty( $row['revoked_at'] ) && Storage::REVOKED_PASSWORD === (string) ( $row['revoked_reason'] ?? '' ) ) {
			$this->fail( 'invalid_grant', __( 'This connection was signed out because the WordPress account\'s password was changed. Connect the app again.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'refresh_token_revoked', $refresh );
		}

		// Reuse (RFC 9700, section 4.14.2). The token was cancelled, or was
		// rotated and is back after the grace window, or was rotated and the
		// token that replaced it has been used since, so the client did get
		// its replacement. Whoever presents it now, someone else holds a copy,
		// and the server cannot tell which party is honest: every token of
		// this approval is revoked, and the app connects again.
		$reused = ! empty( $row['revoked_at'] )
			|| ( $rotated > 0 && ( $expires <= $now || $this->storage->successor_used( (int) $row['id'] ) ) );

		if ( $reused ) {
			$this->storage->revoke_family( $row );
			Event_Log::record(
				'refresh_token_reused',
				array(
					'client_id' => (string) $row['client_id'],
					'user_id'   => (string) $row['user_id'],
					'reason'    => 'family_revoked',
					'token'     => Event_Log::fingerprint( $refresh ),
				)
			);
			$this->fail( 'invalid_grant', __( 'This refresh token was already used, so the connection was signed out to keep it safe. Connect the app again.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'refresh_token_reused', $refresh );
		}

		if ( $expires <= $now ) {
			$this->fail( 'invalid_grant', __( 'The refresh token is invalid or expired.', 'gripmcp' ), 400, 'refresh_token', $client_id, 'refresh_token_expired', $refresh );
		}

		// A rotated token back inside the grace window whose replacement was
		// never used. Within a minute of the rotation it is a second request
		// the client had in flight, and both sets of tokens stand. Later, the
		// client evidently never received the response: the tokens it missed
		// are cancelled, so only the set issued now is live. If the cancelled
		// ones turn up after all, the check above revokes the family.
		if ( $rotated > 0 ) {
			// One refresh token is good for a few exchanges in a minute (the
			// requests a client had in flight, a retry), not for hundreds:
			// nothing else limits this endpoint, and every exchange stores
			// two rows. Refused before anything is changed, so waiting is
			// all the client has to do.
			if ( $this->storage->recent_exchanges( (int) $row['id'], Storage::CONCURRENT_LEEWAY ) >= Storage::MAX_EXCHANGES ) {
				$this->fail( 'temporarily_unavailable', __( 'This refresh token is being used too often. Wait a minute, then try again.', 'gripmcp' ), 429, 'refresh_token', $client_id, 'refresh_token_throttled', $refresh );
			}

			$concurrent = $now - $rotated <= Storage::CONCURRENT_LEEWAY;

			if ( ! $concurrent ) {
				$this->storage->revoke_successors( (int) $row['id'] );
			}

			Event_Log::record(
				'refresh_token_replayed',
				array(
					'client_id' => (string) $row['client_id'],
					'user_id'   => (string) $row['user_id'],
					'reason'    => $concurrent ? 'concurrent_refresh' : 'lost_response_retry',
					'token'     => Event_Log::fingerprint( $refresh ),
				)
			);
		}

		$this->issue_tokens(
			(int) $row['user_id'],
			$client_id,
			(string) $row['scope'],
			(string) $row['resource'],
			Storage::family_of( $row ),
			(int) $row['id'],
			$rotated > 0 ? 0 : (int) $row['id'],
			'refresh_token'
		);
	}

	/**
	 * Mint and emit an access + refresh token pair.
	 *
	 * @param int    $user_id   User id.
	 * @param string $client_id Client id.
	 * @param string $scope     Scope.
	 * @param string $resource  Resource indicator.
	 * @param string $family    Family of the approval the tokens descend from.
	 * @param int    $parent_id Refresh token they replace, or 0.
	 * @param int    $retire_refresh_id Refresh token to retire once they are stored, or 0.
	 * @param string $grant     Grant type, for the log.
	 */
	private function issue_tokens( int $user_id, string $client_id, string $scope, string $resource, string $family, int $parent_id = 0, int $retire_refresh_id = 0, string $grant = '' ): void {
		// A connection outlives nothing it should not: an account no longer
		// allowed to connect gets no new tokens.
		$user = get_userdata( $user_id );
		if ( ! $user || ! ( new Settings() )->user_may_connect( $user ) ) {
			$this->fail( 'invalid_grant', __( 'This WordPress account is not allowed to connect apps to GripMCP.', 'gripmcp' ), 400, $grant, $client_id, 'user_not_allowed' );
		}

		$fields = array(
			'client_id' => $client_id,
			'user_id'   => $user_id,
			'scope'     => $scope,
			'resource'  => $resource,
			'family'    => $family,
			'parent_id' => $parent_id,
		);

		// Tokens issued in exchange for a refresh token are stored only while
		// that refresh token is still valid, in the same statement. A revoke
		// (one connection, all of them, a password change, a reuse) that
		// lands while this request runs would otherwise remove the old rows
		// and miss the new ones, and the connection would outlive it.
		$guard = 'refresh_token' === $grant ? $parent_id : 0;

		$access  = $this->storage->issue_access_token( $fields, $guard );
		$refresh = '' !== $access ? $this->storage->issue_refresh_token( $fields, $guard ) : '';

		// Nothing was stored because the refresh token stopped being valid
		// while this request ran: the connection was revoked. Whatever was
		// stored before that went with it. The app is told to connect again,
		// not to retry.
		if ( ( '' === $access || '' === $refresh ) && $guard > 0 && ! $this->storage->refresh_token_live( $guard ) ) {
			$this->fail( 'invalid_grant', __( 'This connection was signed out while it was being renewed. Connect the app again.', 'gripmcp' ), 400, $grant, $client_id, 'refresh_token_revoked_meanwhile' );
		}

		// If either token failed to persist, do not hand the client something
		// the server cannot honour — and critically, do not retire the old
		// refresh token, so the client can retry with what it already has.
		if ( '' === $access || '' === $refresh ) {
			$this->fail(
				'server_error',
				__( 'The tokens could not be stored. Your existing session remains valid; please retry.', 'gripmcp' ),
				500,
				$grant,
				$client_id,
				'token_storage_failed'
			);
			return;
		}

		// Only now is it safe to retire the token being replaced.
		if ( $retire_refresh_id > 0 ) {
			$this->storage->retire_refresh_token( $retire_refresh_id );
		}

		Event_Log::record(
			'token_issued',
			array(
				'client_id' => $client_id,
				'user_id'   => (string) $user_id,
				'grant'     => $grant,
				'token'     => Event_Log::fingerprint( $refresh ),
			)
		);
		Header_Check::note_token_issued();

		$body = array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => Storage::access_ttl(),
			'refresh_token' => $refresh,
		);

		// An empty scope member is legal but confuses some clients; omit it.
		if ( '' !== $scope ) {
			$body['scope'] = $scope;
		}

		Http::json( $body, 200, 'token' );
	}

	/**
	 * Log a failure and emit the OAuth error response.
	 *
	 * Every path that refuses a token request goes through here, so the event
	 * log always answers "why did the connector stop working?" without
	 * guesswork.
	 *
	 * @param string $error       OAuth error code.
	 * @param string $description Human description.
	 * @param int    $status      HTTP status.
	 * @param string $grant       Grant type being attempted.
	 * @param string $client_id   Client id, if known.
	 * @param string $reason      Machine-readable reason for the log.
	 * @param string $token       Token presented, if any (only fingerprinted).
	 */
	private function fail( string $error, string $description, int $status, string $grant, string $client_id, string $reason, string $token = '' ): void {
		Event_Log::record(
			'token_denied',
			array(
				'client_id' => $client_id,
				'grant'     => $grant,
				'reason'    => $reason,
				'token'     => Event_Log::fingerprint( $token ),
			)
		);

		Http::error( $error, $description, $status, 'token' );
	}

	/**
	 * Resolve the client id from the body or from HTTP Basic credentials.
	 *
	 * `client_secret_basic` is advertised in our discovery document, so it must
	 * actually work. On CGI/FastCGI hosts (LiteSpeed, which many shared hosts
	 * run) PHP_AUTH_USER and PHP_AUTH_PW are frequently never populated, and
	 * the credentials are only reachable by parsing the raw Authorization
	 * header — so we do that too.
	 *
	 * @param array<string, mixed> $params Request params.
	 */
	private function client_id( array $params ): string {
		$from_body = (string) ( $params['client_id'] ?? '' );
		if ( '' !== $from_body ) {
			return $from_body;
		}

		$basic = $this->basic_credentials();
		return $basic['user'];
	}

	/**
	 * Extract HTTP Basic credentials, falling back to parsing the raw header.
	 *
	 * @return array{user:string, pass:string}
	 */
	private function basic_credentials(): array {
		// The client ids and secrets this site issues are a prefix and hex
		// digits, which plain-text sanitizing leaves as they are.
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			return array(
				'user' => sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ),
				'pass' => isset( $_SERVER['PHP_AUTH_PW'] ) ? sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ) : '',
			);
		}

		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$header = trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
				break;
			}
		}

		if ( '' === $header && function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					$header = sanitize_text_field( (string) $value );
					break;
				}
			}
		}

		if ( '' === $header || 0 !== stripos( $header, 'basic ' ) ) {
			return array(
				'user' => '',
				'pass' => '',
			);
		}

		$decoded = base64_decode( trim( substr( $header, 6 ) ), true );
		if ( ! is_string( $decoded ) || false === strpos( $decoded, ':' ) ) {
			return array(
				'user' => '',
				'pass' => '',
			);
		}

		list( $user, $pass ) = explode( ':', $decoded, 2 );

		// RFC 6749 §2.3.1 requires form-urlencoding before Basic encoding.
		return array(
			'user' => sanitize_text_field( urldecode( $user ) ),
			'pass' => sanitize_text_field( urldecode( $pass ) ),
		);
	}

	/**
	 * Confirm client authentication. Public clients (auth method "none") pass
	 * on PKCE alone; confidential clients must present a valid secret.
	 *
	 * @param array<string, mixed> $client Client row.
	 * @param array<string, mixed> $params Request params.
	 */
	private function client_authenticated( array $client, array $params ): bool {
		if ( 'none' === (string) $client['token_endpoint_auth_method'] ) {
			return true;
		}

		$secret = (string) ( $params['client_secret'] ?? '' );
		if ( '' === $secret ) {
			$basic  = $this->basic_credentials();
			$secret = $basic['pass'];
		}

		return '' !== $secret && $this->storage->verify_client_secret( $client, $secret );
	}

	/**
	 * Verify a PKCE code_verifier against the stored S256 challenge.
	 *
	 * @param string $verifier  code_verifier.
	 * @param string $challenge Stored code_challenge.
	 */
	private function verify_pkce( string $verifier, string $challenge ): bool {
		$computed = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		return hash_equals( $challenge, $computed );
	}

	/**
	 * Read the token request's parameters from the form body (standard) or
	 * JSON: only the fields this endpoint uses, each sanitized, and never a
	 * list where one value belongs.
	 *
	 * @return array<string, string>
	 */
	private function read_params(): array {
		$params = array();

		// The app's server calls this endpoint with the code and PKCE
		// verifier, a refresh token or a client secret as its credential,
		// never a browser form, so there is no nonce to check.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST ) ) {
			foreach ( self::PARAMS as $key ) {
				if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
					$params[ $key ] = 'redirect_uri' === $key
						? trim( esc_url_raw( wp_unslash( $_POST[ $key ] ) ) )
						: sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
				}
			}
			return $params;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$raw     = file_get_contents( 'php://input' );
		$decoded = array();
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				$decoded = array();

				// A form body never holds a raw NUL byte (it would be sent as
				// %00), and PHP 8.6 throws on one instead of parsing it. Such
				// a body is read as empty, so it gets the usual error answer.
				if ( false === strpos( $raw, "\0" ) ) {
					parse_str( $raw, $decoded );
				}
			}
		}

		foreach ( self::PARAMS as $key ) {
			if ( isset( $decoded[ $key ] ) && is_scalar( $decoded[ $key ] ) ) {
				$params[ $key ] = 'redirect_uri' === $key
					? trim( esc_url_raw( (string) $decoded[ $key ] ) )
					: sanitize_text_field( (string) $decoded[ $key ] );
			}
		}

		return $params;
	}
}
