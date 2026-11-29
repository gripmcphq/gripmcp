<?php
/**
 * Stylesheets and scripts for the standalone browser pages.
 *
 * The approval, upload and consent pages are complete HTML documents that
 * never run wp_head(), so their assets cannot be enqueued the usual way. They
 * are registered and printed on the spot instead, through the same
 * wp_print_styles() / wp_print_scripts() machinery wp_head() uses.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

defined( 'ABSPATH' ) || exit;

final class Page_Assets {

	/**
	 * Print a stylesheet from assets/css/.
	 *
	 * @param string $handle Style handle.
	 * @param string $file   File name inside assets/css/.
	 */
	public static function style( string $handle, string $file ): void {
		wp_register_style( $handle, GRIPMCP_URL . 'assets/css/' . $file, array(), self::version( 'assets/css/' . $file ) );
		wp_print_styles( $handle );
	}

	/**
	 * The ?ver= value for a file under the plugin folder: the plugin version
	 * plus a short hash of the file's contents.
	 *
	 * The plugin version alone is not enough. Several builds can ship under
	 * one version number, and a browser that cached a stylesheet at
	 * "?ver=1.0.0" would keep the old file through every one of them.
	 *
	 * @param string $relative Path relative to the plugin folder.
	 */
	public static function version( string $relative ): string {
		$path = GRIPMCP_DIR . $relative;
		$hash = is_readable( $path ) ? md5_file( $path ) : false;

		return is_string( $hash ) ? GRIPMCP_VERSION . '-' . substr( $hash, 0, 10 ) : GRIPMCP_VERSION;
	}

	/**
	 * Print CSS held in PHP as an inline <style> element. For a page whose
	 * Content-Security-Policy allows inline styles but no stylesheet URL.
	 *
	 * @param string $handle Style handle.
	 * @param string $css    The CSS.
	 */
	public static function inline_style( string $handle, string $css ): void {
		wp_register_style( $handle, false, array(), GRIPMCP_VERSION );
		wp_add_inline_style( $handle, $css );
		wp_print_styles( $handle );
	}

	/**
	 * Print a script from assets/js/, optionally preceded by a data global.
	 *
	 * @param string                    $handle Script handle.
	 * @param string                    $file   File name inside assets/js/.
	 * @param string                    $global Name of the window global for $data.
	 * @param array<string, mixed>|null $data   Data the script reads, or null.
	 */
	public static function script( string $handle, string $file, string $global = '', ?array $data = null ): void {
		wp_register_script( $handle, GRIPMCP_URL . 'assets/js/' . $file, array(), self::version( 'assets/js/' . $file ), true );

		if ( '' !== $global && null !== $data ) {
			wp_add_inline_script( $handle, 'window.' . $global . ' = ' . wp_json_encode( $data ) . ';', 'before' );
		}

		wp_print_scripts( $handle );
	}
}
