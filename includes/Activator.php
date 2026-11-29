<?php
/**
 * Runs on plugin activation.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP;

use GripMCP\OAuth\Storage;
use GripMCP\Support\Logger;
use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Activator {

	/**
	 * Activation routine.
	 */
	public static function activate(): void {
		if ( version_compare( get_bloginfo( 'version' ), GRIPMCP_MIN_WP, '<' ) ) {
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			deactivate_plugins( plugin_basename( GRIPMCP_FILE ) );
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: required WordPress version. */
						__( 'GripMCP requires WordPress %s or higher.', 'gripmcp' ),
						GRIPMCP_MIN_WP
					)
				)
			);
		}

		self::seed_settings();
		Logger::install_table();

		// Deleting the plugin must remove its data. With the Freemius SDK
		// loaded, Freemius holds the uninstall hook and fires after_uninstall
		// (see bootstrap.php).
		if ( ! function_exists( 'gripmcp_fs' ) ) {
			register_uninstall_hook( GRIPMCP_FILE, array( Uninstaller::class, 'run' ) );
		}

		// Make the next request rebuild the rewrite rules, so site.com/mcp
		// starts answering without the owner having to re-save permalinks.
		Short_Endpoint::invalidate_rules();

		update_option( 'gripmcp_version', GRIPMCP_VERSION, false );

		do_action( 'gripmcp/activated' );
	}

	/**
	 * Write default settings only if none exist yet (idempotent).
	 *
	 * No settings means a fresh install: the plugin was never here, or it was
	 * deleted, which removes everything. Access granted to an earlier install
	 * that survived (an uninstall that stopped part-way) would otherwise come
	 * back to life the moment the endpoint is switched on, so a fresh install
	 * starts with no connections and no tokens.
	 */
	private static function seed_settings(): void {
		if ( false === get_option( Settings::OPTION, false ) ) {
			Storage::forget_all();
			delete_option( 'gripmcp_tokens' );
			delete_option( 'gripmcp_tokens_used' );
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
	}
}
