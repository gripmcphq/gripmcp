<?php
/**
 * The address a per-address limit counts a request against.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Support;

defined( 'ABSPATH' ) || exit;

/**
 * REMOTE_ADDR, with an IPv6 address cut to its /64 network: one connection
 * is usually given a whole /64, so counting single IPv6 addresses would let
 * one client step round a per-address limit with a new address each time.
 * Never used to decide who someone is, only how often they may try.
 */
final class Client_Address {

	/**
	 * The address or network to count this request against, or '' when the
	 * server gives none.
	 */
	public static function bucket(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		if ( false === strpos( $ip, ':' ) ) {
			return $ip;
		}

		$binary = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid address warns.
		if ( false === $binary || 16 !== strlen( $binary ) ) {
			return $ip;
		}

		// An IPv4-mapped address is that IPv4 address.
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $binary, 0, 12 ) ) {
			return (string) inet_ntop( substr( $binary, 12 ) );
		}

		return inet_ntop( substr( $binary, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}
}
