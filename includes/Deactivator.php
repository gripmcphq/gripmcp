<?php
/**
 * Runs on plugin deactivation.
 *
 * Deliberately conservative: deactivation does NOT delete tokens, logs, or
 * settings (that belongs in uninstall). It only clears transient runtime state.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP;

use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Deactivator {

	/**
	 * Deactivation routine.
	 */
	public static function deactivate(): void {
		// Withdraw the site.com/mcp rewrite rule so a deactivated plugin does
		// not leave a live path pointing at a route that no longer exists.
		Short_Endpoint::remove_rules();

		// Deleting the plugin next must still remove its data. Freemius
		// registers its uninstall hook here only when an admin deactivates;
		// from WP-CLI without --user or a host's panel nothing would be
		// registered, and WordPress would delete the files and keep the
		// settings, tokens and connections. When Freemius did register its
		// hook, this leaves it in place.
		Uninstaller::ensure_registered();

		// Clear any scheduled events / caches introduced by add-on modules.
		do_action( 'gripmcp/deactivated' );
	}
}
