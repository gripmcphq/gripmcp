<?php
/**
 * What every plan needs to know about plugins and themes: a theme's name as
 * plain text, and whether this host lets WordPress install packages at all.
 *
 * Installing, updating and removing them is Package_Manager's, which only the
 * paid zip has.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Packages;

defined( 'ABSPATH' ) || exit;

final class Package_Service {

	/**
	 * Text from the WordPress.org directory or a package header, as plain
	 * text: the directory sends names with HTML entities ("Elementor Website
	 * Builder &#8211; …"), which would reach the person as code.
	 *
	 * @param mixed $value Text.
	 */
	public static function plain_text( $value ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * A theme's name as plain text. WordPress runs the header through kses,
	 * which turns "Bold & Bright" into "Bold &amp; Bright", and the
	 * assistant would pass that on as it is.
	 *
	 * @param \WP_Theme $theme Theme.
	 */
	public static function theme_name( \WP_Theme $theme ): string {
		return self::plain_text( $theme->get( 'Name' ) );
	}

	/**
	 * Load the admin includes the upgrader APIs need.
	 */
	public static function load_admin(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		if ( ! function_exists( 'themes_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		if ( ! class_exists( '\WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'show_message' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
	}

	/**
	 * Explain why package management would fail, or return true if it should
	 * work, initialising the filesystem abstraction for direct writes.
	 *
	 * Exposed so a diagnostic tool can report the precise blocker instead of a
	 * generic failure after the fact.
	 *
	 * @return true|\WP_Error
	 */
	public function preflight() {
		self::load_admin();

		// WordPress disables all package management when this constant is set,
		// by stripping the install_* capabilities. Report it explicitly rather
		// than letting it surface as a confusing permissions error.
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return new \WP_Error(
				'gripmcp_file_mods_disabled',
				__( 'Plugin and theme installation is disabled by the DISALLOW_FILE_MODS constant in wp-config.php. Remove it (or set it to false) to allow installs.', 'gripmcp' )
			);
		}

		global $wp_filesystem;

		$method = get_filesystem_method();

		if ( 'direct' !== $method ) {
			return new \WP_Error(
				'gripmcp_filesystem',
				sprintf(
					/* translators: %s: filesystem method. */
					__( 'This host requires "%s" filesystem access (FTP/SSH credentials), which cannot be supplied through the API. Ask your host to enable direct file writes, or define FS_METHOD as "direct" in wp-config.php if the web user owns the files.', 'gripmcp' ),
					(string) $method
				)
			);
		}

		if ( ! $wp_filesystem && ! WP_Filesystem() ) {
			return new \WP_Error(
				'gripmcp_filesystem',
				__( 'WordPress could not initialise its filesystem layer. Check that wp-content is writable by the web server.', 'gripmcp' )
			);
		}

		return true;
	}
}
