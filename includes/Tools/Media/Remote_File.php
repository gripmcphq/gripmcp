<?php
/**
 * Downloads a file for the media library from a URL, from public addresses only.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Core's wp_http_validate_url() refuses loopback and private network
 * addresses, but not link-local ones (169.254.169.254 is the cloud metadata
 * service), shared carrier addresses (100.64.0.0/10) or IPv6, and the host is
 * looked up again when the request connects, so a name can point somewhere
 * else by then. Here a non-ASCII host is converted to ASCII first, every
 * address the host has is checked, the request is pinned to the checked
 * address with cURL (and refused where it cannot be: no cURL, or a proxy),
 * and each redirect is followed by hand and checked the same way. The site's
 * own address, and
 * hosts a site allows with core's http_request_host_is_external filter, are
 * fetched as core fetches them.
 *
 * Shared by wp_media_upload and wp_cli media import, so the two accept the
 * same URLs.
 */
final class Remote_File {

	private const MAX_REDIRECTS = 5;

	/**
	 * IPv4 ranges that are not the public internet (RFC 6890).
	 */
	private const V4_BLOCKED = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/**
	 * IPv6 ranges that are not the public internet. IPv4-mapped and NAT64
	 * addresses are checked by the IPv4 address they carry instead. ::/96
	 * covers the unspecified and loopback addresses and the old
	 * IPv4-compatible form; ::ffff:0:0:0/96 is the IPv4-translated form and
	 * 64:ff9b:1::/48 the local-use NAT64 prefix (RFC 8215). 2001::/23 is
	 * IANA's protocol block (Teredo, benchmarking, ORCHID and others: no
	 * file is hosted there), 3fff::/20 a documentation range (RFC 9637),
	 * 5f00::/16 segment routing (RFC 9602) and 100:0:0:1::/64 the dummy
	 * prefix (RFC 9780).
	 */
	private const V6_BLOCKED = array(
		'::/96',
		'::ffff:0:0:0/96',
		'64:ff9b:1::/48',
		'100::/64',
		'100:0:0:1::/64',
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'3fff::/20',
		'5f00::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	);

	/**
	 * Media types a URL import accepts: what a media library is for. Other
	 * types (text, CSV, JSON) are added with wp_media_upload_file, so a reply
	 * from some other service is never published as a file.
	 */
	private const DOCUMENT_TYPES = array(
		'application/pdf',
		'application/msword',
		'application/vnd.ms-excel',
		'application/vnd.ms-powerpoint',
	);

	/**
	 * Download a URL to a temporary file, as download_url() does.
	 *
	 * @param string $url     Source URL.
	 * @param int    $timeout Seconds per request.
	 * @return string|\WP_Error The temporary file, which the caller removes.
	 */
	public static function download( string $url, int $timeout = 60 ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$limit = Media_Guard::max_upload_bytes();

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			// The host checked, pinned and connected to is the same ASCII
			// name: WordPress would otherwise convert a non-ASCII host only
			// as it connects, after the check and outside the pin.
			$url = self::ascii_url( $url );

			$address = self::address_for( $url );
			if ( is_wp_error( $address ) ) {
				return $address;
			}

			$temp = wp_tempnam( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			if ( '' === (string) $temp ) {
				return new \WP_Error( 'gripmcp_download', __( 'Could not create a temporary file for the download.', 'gripmcp' ) );
			}

			$response = self::get( $url, $address, $temp, $timeout, $limit );

			if ( is_wp_error( $response ) ) {
				wp_delete_file( $temp );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( $code >= 300 && $code < 400 ) {
				wp_delete_file( $temp );

				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
				if ( '' === $location ) {
					/* translators: %d: HTTP status code. */
					return new \WP_Error( 'gripmcp_download', sprintf( __( 'The server answered with a redirect (%d) but did not say where to.', 'gripmcp' ), $code ) );
				}

				$url = \WP_Http::make_absolute_url( $location, $url );
				continue;
			}

			if ( 200 !== $code ) {
				wp_delete_file( $temp );
				return new \WP_Error(
					'gripmcp_download',
					sprintf(
						/* translators: 1: HTTP status code, 2: status text, e.g. "Not Found". */
						__( 'The server answered %1$d %2$s, so nothing was downloaded.', 'gripmcp' ),
						$code,
						(string) wp_remote_retrieve_response_message( $response )
					)
				);
			}

			return $temp;
		}

		/* translators: %d: number of redirects. */
		return new \WP_Error( 'gripmcp_download', sprintf( __( 'The URL redirected more than %d times, so nothing was downloaded.', 'gripmcp' ), self::MAX_REDIRECTS ) );
	}

	/**
	 * Why a downloaded file is not imported from a URL, or null when it is:
	 * images, audio, video and documents only.
	 *
	 * @param string $temp     The downloaded file.
	 * @param string $filename The name it would be stored under.
	 */
	public static function type_error( string $temp, string $filename ): ?string {
		$checked = wp_check_filetype_and_ext( $temp, $filename );
		$type    = (string) ( $checked['type'] ?? '' );

		// An unknown or mismatched type is refused later, with its own reason.
		if ( '' === $type || 1 === preg_match( '#^(image|audio|video)/#', $type ) || in_array( $type, self::DOCUMENT_TYPES, true )
			|| 0 === strpos( $type, 'application/vnd.openxmlformats-officedocument.' ) || 0 === strpos( $type, 'application/vnd.oasis.opendocument.' ) ) {
			return null;
		}

		return sprintf(
			/* translators: 1: filename, 2: media type, e.g. "text/plain". */
			__( '"%1$s" (%2$s) is not imported from a URL: only images, audio, video and documents are. To add it to the media library, send the file itself with wp_media_upload_file.', 'gripmcp' ),
			$filename,
			$type
		);
	}

	/**
	 * The checked address to connect to, '' when the request goes out as core
	 * sends it (the site's own address, or a host the site allows), or why
	 * the URL is refused.
	 *
	 * @param string $url URL.
	 * @return string|\WP_Error
	 */
	private static function address_for( string $url ) {
		$refused = new \WP_Error( 'gripmcp_download', __( 'That URL is not valid or is not permitted. It must be a publicly reachable http(s) address.', 'gripmcp' ) );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return $refused;
		}

		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
		$home = strtolower( (string) wp_parse_url( self::ascii_url( home_url() ), PHP_URL_HOST ) );

		if ( '' === $host ) {
			return $refused;
		}

		if ( $host === $home ) {
			return '';
		}

		$addresses = self::resolve( $host );
		if ( empty( $addresses ) ) {
			/* translators: %s: host name. */
			return new \WP_Error( 'gripmcp_download', sprintf( __( 'The address of %s could not be found, so nothing was downloaded.', 'gripmcp' ), $host ) );
		}

		foreach ( $addresses as $address ) {
			if ( self::is_public( $address ) ) {
				continue;
			}

			/** This filter is documented in wp-includes/http.php */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter, applied as wp_http_validate_url() applies it, so a host the site allows is reached.
			if ( apply_filters( 'http_request_host_is_external', false, $host, $url ) ) {
				return '';
			}

			return new \WP_Error(
				'gripmcp_download',
				sprintf(
					/* translators: %s: host name. */
					__( '%s points to a private or internal network address, so it was not downloaded: a URL import fetches files from the public internet only. To add a file from there, send the file itself with wp_media_upload_file.', 'gripmcp' ),
					$host
				)
			);
		}

		// IPv4 first: the cURL pin takes one address.
		usort(
			$addresses,
			static function ( string $a, string $b ): int {
				return (int) ( false !== strpos( $a, ':' ) ) - (int) ( false !== strpos( $b, ':' ) );
			}
		);

		return $addresses[0];
	}

	/**
	 * A URL with its host in ASCII (punycode, "xn--…"), as it goes on the
	 * wire; the URL unchanged when the host already is ASCII, or '' when a
	 * non-ASCII host cannot be converted.
	 *
	 * @param string $url URL.
	 */
	private static function ascii_url( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( '' === $host || 1 !== preg_match( '/[^\x00-\x7f]/', $host ) ) {
			return $url;
		}

		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : strtolower( $host );
		$ascii = '';

		if ( function_exists( 'idn_to_ascii' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) ) {
			// Non-transitional, as browsers and cURL convert: "ß" stays a
			// letter of its own instead of becoming "ss", another domain.
			$flags = defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) ? IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_ASCII : IDNA_DEFAULT;
			$ascii = (string) idn_to_ascii( $lower, $flags, INTL_IDNA_VARIANT_UTS46 );
		} elseif ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
			try {
				$ascii = (string) \WpOrg\Requests\IdnaEncoder::encode( $lower );
			} catch ( \Throwable $e ) {
				$ascii = '';
			}
		}

		if ( '' === $ascii || 1 === preg_match( '/[^a-z0-9.\-]/i', $ascii ) ) {
			return '';
		}

		$pattern = '#^([a-z][a-z0-9+.\-]*://(?:[^/?\#@]*@)?)' . preg_quote( $host, '#' ) . '(?=[:/?\#]|$)#i';
		$swapped = preg_replace( $pattern, '${1}' . $ascii, $url, 1, $count );

		return 1 === $count ? (string) $swapped : '';
	}

	/**
	 * Why a download cannot be pinned to the address that was checked, or ''
	 * when it can: the pin is a cURL option, and through a proxy the proxy
	 * looks the host up instead (core's WP_PROXY_* settings, or the
	 * http_proxy, https_proxy and all_proxy variables cURL reads itself).
	 *
	 * @param string $url URL.
	 */
	private static function pin_problem( string $url ): string {
		$https = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		$curl = defined( 'CURLOPT_RESOLVE' ) && class_exists( '\WpOrg\Requests\Transport\Curl' )
			&& \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => $https ) );

		$proxy = new \WP_HTTP_Proxy();
		$via   = $proxy->is_enabled() && $proxy->send_through_proxy( $url );

		foreach ( $https ? array( 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY' ) : array( 'http_proxy', 'all_proxy', 'ALL_PROXY' ) as $variable ) {
			if ( '' !== trim( (string) getenv( $variable ) ) ) {
				$via = true;
			}
		}

		if ( $curl && ! $via ) {
			return '';
		}

		return $via
			? __( 'This site sends its downloads through a proxy, which looks the address up itself, so GripMCP cannot make sure the file comes from the public address it checked. Nothing was downloaded. To add the file, send the file itself with wp_media_upload_file.', 'gripmcp' )
			: __( 'This site\'s PHP has no cURL to download with, so GripMCP cannot make sure the file comes from the public address it checked. Nothing was downloaded. To add the file, send the file itself with wp_media_upload_file.', 'gripmcp' );
	}

	/**
	 * Every IPv4 and IPv6 address a host name has.
	 *
	 * @param string $host Host name or address literal.
	 * @return array<int, string>
	 */
	private static function resolve( string $host ): array {
		$literal = trim( $host, '[]' );
		if ( false !== filter_var( $literal, FILTER_VALIDATE_IP ) ) {
			return array( $literal );
		}

		$addresses = gethostbynamel( $host );
		$addresses = is_array( $addresses ) ? $addresses : array();

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup warns; no AAAA record is an answer.
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$addresses[] = (string) $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( $addresses ) );
	}

	/**
	 * Whether an address is on the public internet.
	 *
	 * @param string $address IPv4 or IPv6 address.
	 */
	private static function is_public( string $address ): bool {
		$binary = @inet_pton( $address ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid address warns.
		if ( false === $binary ) {
			return false;
		}

		if ( 16 === strlen( $binary ) ) {
			// IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d)
			// addresses reach the IPv4 address they carry.
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $binary, 0, 12 ) || "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === substr( $binary, 0, 12 ) ) {
				return self::is_public( (string) inet_ntop( substr( $binary, 12 ) ) );
			}

			return ! self::in_ranges( $binary, self::V6_BLOCKED );
		}

		return ! self::in_ranges( $binary, self::V4_BLOCKED );
	}

	/**
	 * Whether a packed address falls in any of the ranges.
	 *
	 * @param string             $binary Packed address.
	 * @param array<int, string> $ranges CIDR ranges.
	 */
	private static function in_ranges( string $binary, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			list( $network, $bits ) = explode( '/', $range );

			$prefix = (string) inet_pton( $network );
			if ( strlen( $prefix ) !== strlen( $binary ) ) {
				continue;
			}

			$bits  = (int) $bits;
			$bytes = intdiv( $bits, 8 );
			if ( substr( $binary, 0, $bytes ) !== substr( $prefix, 0, $bytes ) ) {
				continue;
			}

			$rest = $bits % 8;
			if ( 0 === $rest ) {
				return true;
			}

			$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
			if ( ( ord( $binary[ $bytes ] ) & $mask ) === ( ord( $prefix[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One GET, streamed to the temporary file, with no redirects followed
	 * and, under cURL, pinned to the checked address so a second lookup
	 * cannot send it elsewhere.
	 *
	 * @param string $url     URL.
	 * @param string $address Checked address, or '' to connect as core does.
	 * @param string $temp    Temporary file.
	 * @param int    $timeout Seconds.
	 * @param int    $limit   Largest file the site accepts, in bytes.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function get( string $url, string $address, string $temp, int $timeout, int $limit ) {
		if ( '' !== $address ) {
			$problem = self::pin_problem( $url );
			if ( '' !== $problem ) {
				return new \WP_Error( 'gripmcp_download', $problem );
			}
		}

		$pinned = false;
		$pin    = static function ( $handle ) use ( $url, $address, &$pinned ): void {
			if ( '' === $address || ! defined( 'CURLOPT_RESOLVE' ) ) {
				return;
			}

			$parts = wp_parse_url( $url );
			$port  = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80 );
			$ip    = false !== strpos( $address, ':' ) ? '[' . $address . ']' : $address;

			// A proxy looks the host up itself, and "connect to" sends the
			// connection elsewhere; either would undo the pin. The proxy
			// settings core and the environment give are refused up front
			// (pin_problem); one another plugin set on this hook is cleared
			// here, last in line ("" turns cURL's proxy off).
			$cleared = true;
			if ( defined( 'CURLOPT_PROXY' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- core's own http_api_curl hook, on core's handle.
				$cleared = curl_setopt( $handle, CURLOPT_PROXY, '' );
			}
			if ( $cleared && defined( 'CURLOPT_CONNECT_TO' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- core's own http_api_curl hook, on core's handle.
				$cleared = curl_setopt( $handle, CURLOPT_CONNECT_TO, array() );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- core's own http_api_curl hook, on core's handle.
			$pinned = $cleared && curl_setopt( $handle, CURLOPT_RESOLVE, array( trim( (string) ( $parts['host'] ?? '' ), '[]' ) . ':' . $port . ':' . $ip ) );
		};

		// Whether the request went out at all: a plugin answering it on
		// pre_http_request connects nowhere, so there is nothing to pin.
		$sent = false;
		$went = static function () use ( &$sent ): void {
			$sent = true;
		};

		add_action( 'http_api_curl', $pin, PHP_INT_MAX );
		add_action( 'requests-requests.before_request', $went );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => $timeout,
				'stream'              => true,
				'filename'            => $temp,
				'redirection'         => 0,
				// One byte over the limit, so the caller sees the file is too big.
				'limit_response_size' => $limit + 1,
			)
		);

		remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		remove_action( 'requests-requests.before_request', $went );

		// Checked above, and again here in case another transport answered:
		// a reply fetched from the network outside the pin is not used.
		if ( '' !== $address && $sent && ! $pinned && ! is_wp_error( $response ) ) {
			return new \WP_Error( 'gripmcp_download', __( 'GripMCP could not make sure the file came from the public address it checked, so it was not used. To add the file, send the file itself with wp_media_upload_file.', 'gripmcp' ) );
		}

		return $response;
	}
}
