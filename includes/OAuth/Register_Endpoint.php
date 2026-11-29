<?php
/**
 * Dynamic Client Registration endpoint (RFC 7591).
 *
 * Claude registers itself here when you add the connector, since there is no
 * pre-shared client id. Registration only creates a client record; it grants no
 * access until a user actually logs in and consents at the authorize endpoint.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

use GripMCP\Settings;
use GripMCP\Support\Client_Address;

defined( 'ABSPATH' ) || exit;

final class Register_Endpoint {

	private Storage $storage;
	private Settings $settings;

	public function __construct( Storage $storage, Settings $settings ) {
		$this->storage  = $storage;
		$this->settings = $settings;
	}

	/**
	 * Handle POST /gripmcp-oauth/register.
	 */
	/**
	 * Maximum registrations accepted from one IP per hour.
	 */
	private const RATE_PER_IP = 5;

	/**
	 * Maximum registrations accepted site-wide per hour; 0 for no site-wide
	 * ceiling (the default). A site-wide ceiling let anyone stop everyone
	 * connecting by spending it; the pending-registration pool
	 * (Storage::make_room_for_pending()) is what bounds the table now.
	 */
	private const RATE_GLOBAL = 0;

	/**
	 * Ceiling on connected apps (registrations someone approved). Only an
	 * account allowed to connect can add one, so registering junk cannot
	 * reach it.
	 */
	private const MAX_CLIENTS = 100;

	public function handle(): void {
		if ( ! $this->settings->dcr_allowed() ) {
			Http::error( 'access_denied', __( 'Dynamic client registration is disabled.', 'gripmcp' ), 403, 'register' );
		}

		$throttled = $this->throttle();
		if ( '' !== $throttled ) {
			Event_Log::record( 'register_throttled', array( 'reason' => $throttled ) );
			Http::error(
				'temporarily_unavailable',
				__( 'Too many registration attempts. Try again later.', 'gripmcp' ),
				429,
				'register'
			);
		}

		// Registrations nobody approved go after a day, and only so many are
		// kept at once: the oldest makes room. Registering needs no login, so
		// this is what stops the table filling and refusing every real app.
		$this->storage->prune_clients();
		$this->storage->make_room_for_pending();

		if ( $this->storage->count_connected_clients() >= $this->max_clients() ) {
			Event_Log::record( 'register_denied', array( 'reason' => 'client_cap_reached' ) );
			Http::error(
				'access_denied',
				__( 'This site has reached its limit of registered apps, so a new one cannot register. A site administrator can raise the limit with the gripmcp/oauth_max_clients filter.', 'gripmcp' ),
				403,
				'register'
			);
		}

		$body = $this->read_json_body();

		$redirect_uris = $body['redirect_uris'];

		if ( empty( $redirect_uris ) ) {
			Http::error( 'invalid_redirect_uri', __( 'At least one redirect_uri is required.', 'gripmcp' ), 400, 'register' );
		}

		foreach ( $redirect_uris as $uri ) {
			if ( ! $this->is_valid_redirect_uri( $uri ) ) {
				Http::error( 'invalid_redirect_uri', __( 'Redirect URIs must be HTTPS (or localhost).', 'gripmcp' ), 400, 'register' );
			}
		}

		$auth_method = '' !== $body['token_endpoint_auth_method'] ? $body['token_endpoint_auth_method'] : 'none';
		if ( ! in_array( $auth_method, array( 'none', 'client_secret_post', 'client_secret_basic' ), true ) ) {
			$auth_method = 'none';
		}

		$name = '' !== $body['client_name'] ? $body['client_name'] : 'MCP client';

		$created = $this->storage->create_client( $name, $redirect_uris, $auth_method );

		$response = array(
			'client_id'                  => $created['client_id'],
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $redirect_uris,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $auth_method,
		);

		if ( ! empty( $created['client_secret'] ) ) {
			$response['client_secret']            = $created['client_secret'];
			$response['client_secret_expires_at'] = 0; // Non-expiring.
		}

		Event_Log::record(
			'client_registered',
			array(
				'client_id' => $created['client_id'],
				'reason'    => $auth_method,
			)
		);

		Http::json( $response, 201, 'register' );
	}

	/**
	 * Read the registration request, a JSON body as RFC 7591 defines it:
	 * only the three fields registration uses, each sanitized. Redirect URIs
	 * are kept in the form esc_url_raw() gives, the form they are stored and
	 * matched in.
	 *
	 * @return array{redirect_uris: array<int, string>, client_name: string, token_endpoint_auth_method: string}
	 */
	private function read_json_body(): array {
		$decoded = null;
		$raw     = file_get_contents( 'php://input' );
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
		}
		$decoded = is_array( $decoded ) ? $decoded : array();

		$uris = array();
		if ( isset( $decoded['redirect_uris'] ) && is_array( $decoded['redirect_uris'] ) ) {
			foreach ( $decoded['redirect_uris'] as $uri ) {
				if ( ! is_string( $uri ) || '' === trim( $uri ) ) {
					continue;
				}
				// One the sanitizer empties (a scheme WordPress does not allow)
				// stays empty, so the scheme check refuses the registration
				// rather than registering what the app did not send.
				$uris[] = trim( esc_url_raw( $uri ) );
			}
		}

		return array(
			'redirect_uris'              => $uris,
			'client_name'                => isset( $decoded['client_name'] ) && is_scalar( $decoded['client_name'] ) ? sanitize_text_field( (string) $decoded['client_name'] ) : '',
			'token_endpoint_auth_method' => isset( $decoded['token_endpoint_auth_method'] ) && is_scalar( $decoded['token_endpoint_auth_method'] ) ? sanitize_key( (string) $decoded['token_endpoint_auth_method'] ) : '',
		);
	}

	/**
	 * Registration ceiling, filterable for sites that legitimately connect many
	 * clients.
	 */
	private function max_clients(): int {
		return max( 1, (int) apply_filters( 'gripmcp/oauth_max_clients', self::MAX_CLIENTS ) );
	}

	/**
	 * Fixed-window throttle on registrations, per IP and site-wide.
	 *
	 * Registration is unauthenticated by design (RFC 7591), so without this an
	 * attacker can grow the clients table without bound. Returns the reason for
	 * refusal, or an empty string when the request may proceed.
	 */
	private function throttle(): string {
		$window = gmdate( 'YmdH' );

		// An IPv6 client counts by its /64, which it can pick addresses from.
		$ip = Client_Address::bucket();
		if ( '' !== $ip ) {
			$key   = 'gripmcp_dcr_' . md5( $ip ) . '_' . $window;
			$count = (int) get_transient( $key );
			if ( $count >= (int) apply_filters( 'gripmcp/oauth_dcr_rate_per_ip', self::RATE_PER_IP ) ) {
				return 'per_ip_limit';
			}
			set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		}

		$global_limit = (int) apply_filters( 'gripmcp/oauth_dcr_rate_global', self::RATE_GLOBAL );
		if ( $global_limit > 0 ) {
			$global_key   = 'gripmcp_dcr_all_' . $window;
			$global_count = (int) get_transient( $global_key );
			if ( $global_count >= $global_limit ) {
				return 'global_limit';
			}
			set_transient( $global_key, $global_count + 1, HOUR_IN_SECONDS );
		}

		return '';
	}

	/**
	 * Only HTTPS redirect URIs (or loopback) are allowed.
	 *
	 * @param string $uri Candidate URI.
	 */
	private function is_valid_redirect_uri( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === strtolower( $parts['scheme'] ) ) {
			return true;
		}
		$host = strtolower( $parts['host'] );
		return 'http' === strtolower( $parts['scheme'] ) && in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}
}
