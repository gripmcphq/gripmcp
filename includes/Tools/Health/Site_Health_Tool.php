<?php
/**
 * Tool: wp_site_health — environment diagnostics.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Packages\Package_Service;
use GripMCP\Packages\Update_Check;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Site_Health_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_site_health';
	}

	public function get_title(): string {
		return __( 'Site health', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Report environment diagnostics: PHP version and limits, database version, active theme, plugin/theme update counts, filesystem writability, HTTPS status, and debug configuration. Useful for troubleshooting before making changes. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => (object) array(),
		);
	}

	protected function required_capability(): string {
		return 'manage_options';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		global $wpdb, $wp_version;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Counted the same way wp_plugins_list and wp_themes_list report them.
		$plugin_updates = Update_Check::plugins();
		$theme_updates  = Update_Check::themes();
		$core_updates   = Update_Check::core();

		$theme = wp_get_theme();

		$uploads     = wp_upload_dir();
		$themes_root = get_theme_root();

		$data = array(
			'wordpress' => array(
				'version'      => $wp_version,
				'multisite'    => is_multisite(),
				'language'     => get_locale(),
				'home_url'     => home_url(),
				'is_ssl'       => is_ssl(),
				'permalinks'   => get_option( 'permalink_structure' ) ? 'pretty' : 'plain',
				'update_ready' => isset( $core_updates->updates[0]->response ) && 'upgrade' === $core_updates->updates[0]->response,
			),
			'php'       => array(
				'version'             => PHP_VERSION,
				'memory_limit'        => ini_get( 'memory_limit' ),
				'max_execution_time'  => ini_get( 'max_execution_time' ),
				'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
				'post_max_size'       => ini_get( 'post_max_size' ),
				'max_input_vars'      => ini_get( 'max_input_vars' ),
				'extensions'          => array(
					'curl'  => extension_loaded( 'curl' ),
					'gd'    => extension_loaded( 'gd' ),
					'imagick' => extension_loaded( 'imagick' ),
					'mbstring' => extension_loaded( 'mbstring' ),
					'zip'   => extension_loaded( 'zip' ),
				),
				'exec_available'      => $this->exec_available(),
			),
			'database'  => array(
				'server_version' => $wpdb->db_version(),
				'prefix'         => $wpdb->prefix,
				'charset'        => $wpdb->charset,
			),
			'theme'     => array(
				'name'     => Package_Service::theme_name( $theme ),
				'version'  => $theme->get( 'Version' ),
				'stylesheet' => $theme->get_stylesheet(),
				'parent'   => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
				'is_block' => method_exists( $theme, 'is_block_theme' ) ? $theme->is_block_theme() : false,
			),
			'updates'   => array(
				'plugins' => count( $plugin_updates ),
				'themes'  => count( $theme_updates ),
			),
			'plugins'   => array(
				'installed' => count( get_plugins() ),
				'active'    => count( (array) get_option( 'active_plugins', array() ) ),
			),
			'filesystem' => array(
				'themes_writable'  => wp_is_writable( $themes_root ),
				'plugins_writable' => wp_is_writable( WP_PLUGIN_DIR ),
				'uploads_writable' => empty( $uploads['error'] ) && wp_is_writable( $uploads['basedir'] ),
				'file_edit_blocked' => defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT,
			),
			'debug'     => array(
				'wp_debug'         => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'wp_debug_log'     => defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG,
				'wp_debug_display' => defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY,
				'script_debug'     => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
			),
		);

		return $this->data(
			$data,
			sprintf(
				/* translators: 1: WP version, 2: PHP version. */
				__( 'WordPress %1$s on PHP %2$s.', 'gripmcp' ),
				$wp_version,
				PHP_VERSION
			)
		);
	}

	/**
	 * Whether shell execution is available (usually disabled on shared hosting).
	 */
	private function exec_available(): bool {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}

		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		return ! in_array( 'exec', $disabled, true );
	}
}
