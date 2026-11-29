<?php
/**
 * More than one copy of GripMCP active at once.
 *
 * WordPress loads every active plugin, but only the first GripMCP copy it
 * loads runs: the next one finds Freemius already set up and stops there
 * (gripmcp.php). WordPress loads active plugins in the order of their folder
 * names, so plugins/gripmcp-premium comes before plugins/gripmcp, and a
 * network-activated copy before the site's own. Freemius turns the other
 * edition off when an administrator activates one in wp-admin, but not when
 * a plugin is activated from WP-CLI or a host's control panel, and a second
 * paid copy is not a case it handles. Nothing is changed here: the Plugins
 * screen, the Dashboard and GripMCP's screens name the copy that runs and
 * the idle ones, with a link to deactivate the one not worth keeping, and the
 * support report and wp_capabilities_check name them too.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Admin;

use GripMCP\Licensing\Plans;

defined( 'ABSPATH' ) || exit;

final class Plugin_Copies {

	/**
	 * The idle copies, once read in this request.
	 *
	 * @var array<int, array{file: string, folder: string, version: string, edition: string, network: bool}>|null
	 */
	private static ?array $idle = null;

	/**
	 * Show the notice on the Plugins screen, where the copies are looked
	 * after, and on GripMCP's own screens.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'network_admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * The copy that runs.
	 *
	 * @return array{file: string, folder: string, version: string, edition: string, network: bool}
	 */
	public static function running(): array {
		return array(
			'file'    => GRIPMCP_BASENAME,
			'folder'  => self::folder( GRIPMCP_BASENAME ),
			'version' => GRIPMCP_VERSION,
			'edition' => Plans::is_paid_version() ? 'paid' : 'free',
			'network' => self::network_active( GRIPMCP_BASENAME ),
		);
	}

	/**
	 * The other active copies: loaded by WordPress, doing nothing.
	 *
	 * @return array<int, array{file: string, folder: string, version: string, edition: string, network: bool}>
	 */
	public static function idle(): array {
		if ( null !== self::$idle ) {
			return self::$idle;
		}

		$site    = (array) get_option( 'active_plugins', array() );
		$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$idle    = array();

		foreach ( array_unique( array_map( 'strval', array_merge( $network, $site ) ) ) as $file ) {
			if ( GRIPMCP_BASENAME === $file || 'gripmcp.php' !== basename( $file ) || false === strpos( $file, '/' ) || 0 !== validate_file( $file ) ) {
				continue;
			}

			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( ! is_file( $path ) ) {
				continue;
			}

			$header = get_file_data(
				$path,
				array(
					'version' => 'Version',
					'domain'  => 'Text Domain',
				)
			);
			if ( 'gripmcp' !== strtolower( trim( (string) $header['domain'] ) ) ) {
				continue;
			}

			$idle[] = array(
				'file'    => $file,
				'folder'  => self::folder( $file ),
				'version' => trim( (string) $header['version'] ),
				// The paid version carries the licence code the free one is
				// built without, as Plans::is_paid_version() reads it.
				'edition' => is_file( dirname( $path ) . '/includes/Premium/License.php' ) ? 'paid' : 'free',
				'network' => in_array( $file, $network, true ),
			);
		}

		self::$idle = $idle;

		return $idle;
	}

	/**
	 * The copy worth keeping: the paid version over the free one, as
	 * Freemius has it, then the newest; the running copy when they tie.
	 *
	 * @return array{file: string, folder: string, version: string, edition: string, network: bool}
	 */
	public static function keep(): array {
		$keep = self::running();

		foreach ( self::idle() as $copy ) {
			$better = ( 'paid' === $copy['edition'] && 'paid' !== $keep['edition'] )
				|| ( $copy['edition'] === $keep['edition'] && version_compare( $copy['version'], $keep['version'], '>' ) );

			if ( $better ) {
				$keep = $copy;
			}
		}

		return $keep;
	}

	/**
	 * The running copy and the idle ones in a line of plain text, for the
	 * support report and the assistant: '' when only one copy is active.
	 */
	public static function summary(): string {
		$idle = self::idle();
		if ( empty( $idle ) ) {
			return '';
		}

		// In English, like the rest of the support report.
		$english = static function ( array $copy ): string {
			return sprintf( 'GripMCP %1$s (%2$s version) in plugins/%3$s', '' !== $copy['version'] ? $copy['version'] : '?', $copy['edition'], $copy['folder'] );
		};

		return 'Also active, but not running (only the copy WordPress loads first runs): ' . implode( '; ', array_map( $english, $idle ) ) . '.';
	}

	/**
	 * The admin notice, for whoever can deactivate plugins.
	 */
	public static function notice(): void {
		$network_screen = is_network_admin();
		if ( ! current_user_can( $network_screen ? 'manage_network_plugins' : 'activate_plugins' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = null !== $screen ? (string) $screen->id : '';
		if ( ! in_array( $id, array( 'plugins', 'plugins-network' ), true ) && false === strpos( $id, 'gripmcp' ) ) {
			return;
		}

		$idle = self::idle();
		if ( empty( $idle ) ) {
			return;
		}

		$running = self::running();
		$keep    = self::keep();
		$names   = array();
		foreach ( $idle as $copy ) {
			$names[] = self::label( $copy );
		}

		$first = sprintf(
			/* translators: 1: the copy that runs, e.g. "GripMCP 1.0.0 (paid version) in plugins/gripmcp-premium", 2: the other copies. */
			_n(
				'GripMCP is active more than once. %1$s is the copy that runs; %2$s is active too but does nothing, because only the copy WordPress loads first runs.',
				'GripMCP is active more than once. %1$s is the copy that runs; %2$s are active too but do nothing, because only the copy WordPress loads first runs.',
				count( $idle ),
				'gripmcp'
			),
			self::label( $running ),
			wp_sprintf( '%l', $names )
		);

		// Every copy but the one worth keeping, each with its deactivate link.
		$drop = array();
		foreach ( array_merge( array( $running ), $idle ) as $copy ) {
			if ( $copy['file'] !== $keep['file'] ) {
				$drop[] = self::deactivate_link( $copy );
			}
		}
		$drop = wp_sprintf( '%l', $drop );

		if ( $keep['file'] === $running['file'] ) {
			/* translators: %s: links that deactivate the idle copies. */
			$second = sprintf( esc_html__( 'You can deactivate %s: the site keeps working exactly as it does now.', 'gripmcp' ), $drop );
			$class  = 'notice-info';
		} elseif ( 'paid' === $keep['edition'] && 'paid' !== $running['edition'] ) {
			/* translators: 1: links that deactivate the copies not worth keeping, 2: the paid copy. */
			$second = sprintf( esc_html__( 'The paid version is installed but not running, so the tools of the paid plan are off. Deactivate %1$s, and %2$s runs instead.', 'gripmcp' ), $drop, esc_html( self::label( $keep ) ) );
			$class  = 'notice-warning';
		} else {
			/* translators: 1: links that deactivate the copies not worth keeping, 2: the newer copy. */
			$second = sprintf( esc_html__( 'A newer copy is installed but not running. Deactivate %1$s, and %2$s runs instead.', 'gripmcp' ), $drop, esc_html( self::label( $keep ) ) );
			$class  = 'notice-warning';
		}

		printf(
			'<div class="notice %1$s"><p>%2$s</p><p>%3$s</p></div>',
			esc_attr( $class ),
			esc_html( $first ),
			// The sentence and its deactivate links (deactivate_link()).
			wp_kses( $second, array( 'a' => array( 'href' => array() ) ) )
		);
	}

	/**
	 * A copy in words: "GripMCP 1.0.0 (paid version) in plugins/gripmcp".
	 *
	 * @param array{folder: string, version: string, edition: string} $copy Copy.
	 */
	public static function label( array $copy ): string {
		return sprintf(
			/* translators: 1: version number, 2: folder name. */
			'paid' === $copy['edition'] ? __( 'GripMCP %1$s (paid version) in plugins/%2$s', 'gripmcp' ) : __( 'GripMCP %1$s (free version) in plugins/%2$s', 'gripmcp' ),
			'' !== $copy['version'] ? $copy['version'] : '?',
			$copy['folder']
		);
	}

	/**
	 * "the copy in plugins/gripmcp", linked to deactivate it when this user
	 * can: core's own deactivate link, from the network's Plugins screen for
	 * a network-activated copy.
	 *
	 * @param array{file: string, folder: string, network: bool} $copy Copy.
	 */
	private static function deactivate_link( array $copy ): string {
		/* translators: %s: folder name. */
		$text = esc_html( sprintf( __( 'the copy in plugins/%s', 'gripmcp' ), $copy['folder'] ) );

		if ( $copy['network'] && ! current_user_can( 'manage_network_plugins' ) ) {
			/* translators: %s: "the copy in plugins/gripmcp". */
			return sprintf( esc_html__( '%s (network-activated, so a network administrator deactivates it)', 'gripmcp' ), $text );
		}

		$base = $copy['network'] ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
		$url  = wp_nonce_url( add_query_arg( array( 'action' => 'deactivate', 'plugin' => rawurlencode( $copy['file'] ) ), $base ), 'deactivate-plugin_' . $copy['file'] );

		return '<a href="' . esc_url( $url ) . '">' . $text . '</a>';
	}

	/**
	 * The plugin's folder name, from its basename ("gripmcp-premium").
	 *
	 * @param string $file Plugin basename.
	 */
	private static function folder( string $file ): string {
		$folder = dirname( $file );

		return '.' === $folder ? $file : $folder;
	}

	/**
	 * Whether a plugin is network-activated, without wp-admin's plugin.php.
	 *
	 * @param string $file Plugin basename.
	 */
	private static function network_active( string $file ): bool {
		return is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $file ] );
	}
}
