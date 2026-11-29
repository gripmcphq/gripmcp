<?php
/**
 * Pending updates for plugins, themes and core, as WordPress itself sees them.
 *
 * WordPress keeps what it last heard from WordPress.org in the update_plugins,
 * update_themes and update_core site transients and refreshes them on its own
 * schedule. Reading those transients directly reports nothing at all once they
 * are gone (an object-cache flush clears them on sites that keep transients in
 * the object cache) and stale versions after a plugin is installed or updated.
 *
 * So every reader goes through here. wp_update_plugins() and its siblings are
 * cheap when the stored data is current, since they return without contacting
 * WordPress.org unless the data is missing, more than 12 hours old, or the set
 * of installed plugins or themes has changed.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Packages;

defined( 'ABSPATH' ) || exit;

final class Update_Check {

	/**
	 * Pending plugin updates, keyed by plugin file, for installed plugins only.
	 *
	 * @return array<string, object>
	 */
	public static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		wp_update_plugins();

		return array_intersect_key( self::response( get_site_transient( 'update_plugins' ) ), get_plugins() );
	}

	/**
	 * Pending theme updates, keyed by stylesheet, for installed themes only.
	 *
	 * @return array<string, mixed>
	 */
	public static function themes(): array {
		wp_update_themes();

		return array_intersect_key( self::response( get_site_transient( 'update_themes' ) ), wp_get_themes() );
	}

	/**
	 * Core update data, as stored in the update_core transient.
	 *
	 * @return object|null
	 */
	public static function core() {
		wp_version_check();

		$data = get_site_transient( 'update_core' );

		return is_object( $data ) ? $data : null;
	}

	/**
	 * The "response" list of an update transient.
	 *
	 * @param mixed $data Transient value.
	 * @return array<string, mixed>
	 */
	private static function response( $data ): array {
		return is_object( $data ) && isset( $data->response ) && is_array( $data->response ) ? $data->response : array();
	}
}
