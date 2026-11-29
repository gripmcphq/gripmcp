<?php
/**
 * Canonical validation for anything that lands a file on the site through MCP.
 *
 * The dangerous-extension rules and the upload size ceiling are security
 * checks, so they must have exactly one implementation. Both the media tools
 * (via Abstract_Media_Tool, at library-insertion time) and the browser-facing
 * upload endpoint (Upload_Endpoint, at staging time) validate through here, so
 * the two paths can never drift apart and quietly disagree about what is safe.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

defined( 'ABSPATH' ) || exit;

final class Media_Guard {

	/**
	 * Extensions refused regardless of what the site's own upload rules permit.
	 *
	 * WordPress already blocks most of these, but a site can widen
	 * get_allowed_mime_types() through the upload_mimes filter and plenty do —
	 * commonly to allow SVG. An MCP client is a remote writer acting on a
	 * prompt, so it must not be able to drop executable server code, an
	 * HTML/JS page on the site's own origin, or a scriptable SVG into the
	 * uploads directory just because the site relaxed its rules for humans.
	 *
	 * This list is a fixed minimum: `gripmcp/media_blocked_extensions` can add
	 * extensions to it but never remove one (see blocked_extensions()).
	 */
	public const BLOCKED_EXTENSIONS = array(
		'php',
		'php3',
		'php4',
		'php5',
		'php7',
		'php8',
		'phps',
		'phtml',
		'phtm',
		'pht',
		'phar',
		'shtml',
		'shtm',
		'inc',
		'cgi',
		'pl',
		'py',
		'rb',
		'sh',
		'bash',
		'zsh',
		'bat',
		'cmd',
		'com',
		'exe',
		'dll',
		'so',
		'msi',
		'jsp',
		'jspx',
		'asp',
		'aspx',
		'ascx',
		'ashx',
		'cfm',
		'htaccess',
		'htpasswd',
		'svg',
		'svgz',
		'html',
		'htm',
		'xhtml',
		'js',
		'mjs',
		'jar',
	);

	/**
	 * The extensions this site refuses through MCP, lowercased.
	 *
	 * The built-in list is always included, so a filter callback that drops
	 * an entry changes nothing: code and script files never arrive over the
	 * connection, whatever the site's own upload rules allow.
	 *
	 * @return array<int, string>
	 */
	public static function blocked_extensions(): array {
		/**
		 * Filter the extensions refused for files added through MCP.
		 *
		 * Add extensions to refuse more types. The built-in ones stay refused
		 * even if a callback removes them.
		 *
		 * @param array<int, string> $blocked Lowercase extensions, no leading dot.
		 */
		$filtered = apply_filters( 'gripmcp/media_blocked_extensions', self::BLOCKED_EXTENSIONS );

		$blocked = self::BLOCKED_EXTENSIONS;

		foreach ( (array) $filtered as $extension ) {
			if ( ! is_scalar( $extension ) ) {
				continue;
			}

			$extension = strtolower( ltrim( trim( (string) $extension ), '.' ) );

			if ( '' !== $extension ) {
				$blocked[] = $extension;
			}
		}

		return array_values( array_unique( $blocked ) );
	}

	/**
	 * Largest payload this site will accept, in bytes.
	 */
	public static function max_upload_bytes(): int {
		$max = (int) wp_max_upload_size();

		if ( $max <= 0 ) {
			$max = 8 * MB_IN_BYTES;
		}

		/**
		 * Filter the byte ceiling for media uploaded through MCP.
		 *
		 * @param int $max Bytes. Defaults to the site's own upload limit.
		 */
		return (int) apply_filters( 'gripmcp/media_max_upload_bytes', $max );
	}

	/**
	 * A filename for a file downloaded from a URL: the URL's own name, or,
	 * when that has no extension (/image?id=5), one made from what the
	 * file's bytes say it is. Shared by wp_media_upload and wp_cli media
	 * import, so a URL one of them accepts the other does too.
	 *
	 * @param string $url    Source URL.
	 * @param string $temp   The downloaded file.
	 * @param string $prefix Start of a made-up name, e.g. "upload-".
	 */
	public static function download_name( string $url, string $temp, string $prefix ): string {
		$name = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );

		if ( '' !== $name && false !== strpos( $name, '.' ) ) {
			return $name;
		}

		$mime = '';

		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$mime = (string) finfo_file( $finfo, $temp );
				// PHP 8.1 frees the object itself, and 8.5 deprecates closing it.
				if ( PHP_VERSION_ID < 80100 ) {
					finfo_close( $finfo );
				}
			}
		}

		// Without fileinfo, WordPress can still tell an image by its bytes.
		if ( '' === $mime ) {
			$mime = (string) wp_get_image_mime( $temp );
		}

		$extension = '';

		foreach ( wp_get_mime_types() as $extensions => $type ) {
			if ( '' !== $mime && $type === $mime ) {
				$parts     = explode( '|', $extensions );
				$extension = '.' . $parts[0];
				break;
			}
		}

		return $prefix . gmdate( 'YmdHis' ) . ( '' !== $extension ? $extension : '.bin' );
	}

	/**
	 * Reject a filename whose *any* extension segment is one we refuse.
	 *
	 * Checking every segment and not only the last one matters: a server
	 * configured with AddHandler will happily execute "invoice.php.png".
	 *
	 * @param string $filename Raw, unsanitized filename.
	 * @return string|null Error message, or null when the name is acceptable.
	 */
	public static function filename_error( string $filename ): ?string {
		$filename = trim( $filename );

		if ( '' === $filename ) {
			return __( 'A filename is required, including its extension — the extension is how WordPress decides the file type.', 'gripmcp' );
		}

		if ( false !== strpos( $filename, "\0" ) ) {
			return __( 'That filename contains a null byte and was refused.', 'gripmcp' );
		}

		// Traversal has no business in a filename. basename() would silently
		// accept "../../wp-config.php" as "wp-config.php" instead of complaining.
		if ( false !== strpos( $filename, '/' ) || false !== strpos( $filename, '\\' ) || false !== strpos( $filename, '..' ) ) {
			return __( 'Give a plain filename such as "photo.jpg" — paths and directory separators are not accepted.', 'gripmcp' );
		}

		if ( false === strpos( $filename, '.' ) ) {
			return sprintf(
				/* translators: %s: filename. */
				__( 'The filename "%s" has no extension. Include one (for example ".jpg" or ".pdf") so WordPress can tell what the file is.', 'gripmcp' ),
				$filename
			);
		}

		$blocked = self::blocked_extensions();

		// The name as given, and the name WordPress stores for it.
		// sanitize_file_name() drops punctuation and folds accented letters,
		// so "page.h$tml" and "page.ĥtml" are both stored as "page.html". A
		// name is refused when either form has a refused part: checking only
		// what was typed lets the stored name through unchecked.
		foreach ( array_unique( array( $filename, sanitize_file_name( $filename ) ) ) as $candidate ) {
			$segment = self::blocked_segment( $candidate, $blocked );

			if ( null !== $segment ) {
				return sprintf(
					/* translators: 1: extension, 2: filename. */
					__( 'Files with a ".%1$s" part in the name are not accepted through MCP ("%2$s"), because they can run code or script on the site once uploaded. If this site accepts that type, a person can upload it in wp-admin under Media.', 'gripmcp' ),
					$segment,
					$filename
				);
			}
		}

		return null;
	}

	/**
	 * The first part of a name, after its first dot, that is refused.
	 *
	 * Every part and not only the last one, so double extensions are caught
	 * too.
	 *
	 * @param string             $name    Filename.
	 * @param array<int, string> $blocked Refused extensions, lowercase.
	 */
	private static function blocked_segment( string $name, array $blocked ): ?string {
		foreach ( array_slice( explode( '.', strtolower( $name ) ), 1 ) as $segment ) {
			if ( in_array( $segment, $blocked, true ) ) {
				return $segment;
			}
		}

		return null;
	}

	/**
	 * Picture formats the in-chat upload accepts: binary formats a browser
	 * shows as a picture. Left out on purpose are the ones that are text
	 * underneath (SVG, XBM, XPM, the portable bitmaps), because a page of
	 * HTML or script can be written to pass for one of those.
	 */
	private const PICTURE_TYPES = array(
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'image/avif',
		'image/heic',
		'image/heif',
		'image/heic-sequence',
		'image/heif-sequence',
		'image/bmp',
		'image/x-ms-bmp',
		'image/tiff',
		'image/x-icon',
		'image/vnd.microsoft.icon',
	);

	/**
	 * Whether a MIME type is one of the picture formats above.
	 *
	 * @param string $mime MIME type.
	 */
	public static function is_picture( string $mime ): bool {
		return in_array( strtolower( trim( $mime ) ), self::PICTURE_TYPES, true );
	}

	/**
	 * Move a file into the uploads folder: wp_handle_sideload(), with the
	 * name rules applied to the name going in and to the name that was
	 * written. Every route that adds a file to the library ends here.
	 *
	 * The second check is not a repeat of the first. WordPress cleans the
	 * name and runs other plugins' filters on it inside wp_handle_sideload(),
	 * after anything a caller can check, so what lands on disk is looked at
	 * as well, and a refused name is removed before anything links to it.
	 *
	 * @param string $temp_path File to move.
	 * @param string $filename  Name to give it.
	 * @return array<string, mixed> wp_handle_sideload()'s result: `file`,
	 *                              `url` and `type`, or `error` with a message.
	 */
	public static function sideload( string $temp_path, string $filename ): array {
		$error = self::filename_error( $filename );

		if ( null !== $error ) {
			return array( 'error' => $error );
		}

		// Not loaded outside wp-admin, and calling it unloaded is fatal.
		require_once ABSPATH . 'wp-admin/includes/file.php';

		// wp_handle_sideload() takes its file by reference.
		$file_array = array(
			'name'     => $filename,
			'tmp_name' => $temp_path,
		);

		$sideload = wp_handle_sideload( $file_array, array( 'test_form' => false ) );

		if ( ! is_array( $sideload ) || isset( $sideload['error'] ) || empty( $sideload['file'] ) ) {
			return is_array( $sideload ) && isset( $sideload['error'] )
				? $sideload
				: array( 'error' => __( 'WordPress could not store the file.', 'gripmcp' ) );
		}

		$error = self::filename_error( wp_basename( (string) $sideload['file'] ) );

		if ( null !== $error ) {
			wp_delete_file( (string) $sideload['file'] );
			return array( 'error' => $error );
		}

		return $sideload;
	}
}
