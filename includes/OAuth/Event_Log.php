<?php
/**
 * OAuth event log.
 *
 * Records what actually happened at the authorization boundary: every token
 * issued, every refresh accepted or refused, every 401 the MCP endpoint
 * returned, and the reason for each. It is a bounded ring buffer stored in a
 * single non-autoloaded option, so it costs nothing when nobody is looking.
 *
 * The purpose is diagnostic, not audit. When a connector stops working, the
 * question "did the client ever call the token endpoint, and what did we tell
 * it?" is the only question that matters. This log answers it, so a dropped
 * connection can be diagnosed in seconds rather than guessed at.
 *
 * Nothing secret is stored: tokens appear only as a short hash prefix, which is
 * enough to correlate an issue with a later use but useless to an attacker.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class Event_Log {

	public const OPTION = 'gripmcp_oauth_log';

	/**
	 * Maximum retained events. At roughly one refresh every eight hours plus
	 * occasional failures, 300 covers several weeks of history.
	 */
	private const MAX_EVENTS = 300;

	/** Longest value kept for any field. A client id is well under this. */
	private const MAX_FIELD = 100;

	/**
	 * Events a request can cause without signing in, and how many of each
	 * reason are kept a minute. A scanner or a retrying app then adds a few
	 * rows, not hundreds, and cannot push the real causes out of the log.
	 */
	private const PER_MINUTE = array(
		'mcp_unauthorized'   => 1,
		'token_denied'       => 3,
		'register_denied'    => 3,
		'register_throttled' => 1,
		'mcp_blocked'        => 1,
	);

	/**
	 * Record an event.
	 *
	 * @param string               $event   Short machine-readable event name.
	 * @param array<string, mixed> $data    Extra context (client_id, user_id, reason...).
	 */
	public static function record( string $event, array $data = array() ): void {
		if ( ! (bool) apply_filters( 'gripmcp/oauth_logging', true ) ) {
			return;
		}

		$entry = array(
			'time'   => gmdate( 'Y-m-d H:i:s' ),
			'event'  => $event,
			'ip'     => self::ip(),
			'agent'  => self::agent(),
		);

		// Some of these come from the request itself (a client id anyone can
		// send), so each is cut to one short line of plain text.
		foreach ( array( 'client_id', 'user_id', 'reason', 'token', 'grant', 'age' ) as $key ) {
			if ( isset( $data[ $key ] ) && '' !== $data[ $key ] ) {
				$value         = is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : (string) wp_json_encode( $data[ $key ] );
				$entry[ $key ] = substr( sanitize_text_field( $value ), 0, self::MAX_FIELD );
			}
		}

		if ( self::over_limit( $event, (string) ( $entry['reason'] ?? '' ) ) ) {
			return;
		}

		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		$log[] = $entry;
		if ( count( $log ) > self::MAX_EVENTS ) {
			$log = array_slice( $log, -self::MAX_EVENTS );
		}

		update_option( self::OPTION, $log, false );
	}

	/**
	 * Whether this minute already holds as many of this event and reason as
	 * PER_MINUTE keeps. Counted per reason, so one kind of refusal never
	 * hides another (a scanner's request no longer hides an app's rejected
	 * token in the same minute).
	 *
	 * @param string $event  Event name.
	 * @param string $reason Reason, or ''.
	 */
	private static function over_limit( string $event, string $reason ): bool {
		if ( ! isset( self::PER_MINUTE[ $event ] ) ) {
			return false;
		}

		$key   = 'gripmcp_evt_' . md5( $event . '|' . $reason . '|' . gmdate( 'YmdHi' ) );
		$count = (int) get_transient( $key );
		if ( $count >= self::PER_MINUTE[ $event ] ) {
			return true;
		}
		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * Read the log, newest first.
	 *
	 * @param int $limit Maximum entries to return.
	 * @return array<int, array<string, string>>
	 */
	public static function read( int $limit = 100 ): array {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}
		$log = array_slice( array_reverse( $log ), 0, max( 1, $limit ) );

		// Rows stored before fields were capped can hold anything a request sent.
		foreach ( $log as $i => $entry ) {
			$log[ $i ] = is_array( $entry )
				? array_map(
					static function ( $value ): string {
						return substr( is_scalar( $value ) ? (string) $value : '', 0, 120 );
					},
					$entry
				)
				: array();
		}

		return $log;
	}

	/**
	 * Empty the log.
	 */
	public static function clear(): void {
		update_option( self::OPTION, array(), false );
	}

	/**
	 * A short, non-reversible fingerprint of a token, for correlating an issue
	 * with a later use without ever storing the token itself.
	 *
	 * @param string $token Plaintext token.
	 */
	public static function fingerprint( string $token ): string {
		if ( '' === $token ) {
			return '';
		}
		return substr( hash( 'sha256', $token ), 0, 12 );
	}

	/**
	 * Best-effort client IP, for logging only.
	 */
	private static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( sanitize_text_field( $ip ), 0, 45 );
	}

	/**
	 * Truncated user agent, useful for telling Claude's connector apart from
	 * a browser hitting the same endpoint.
	 */
	private static function agent(): string {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return substr( sanitize_text_field( $agent ), 0, 120 );
	}
}
