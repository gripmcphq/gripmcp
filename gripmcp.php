<?php

/**
 * Plugin Name:       GripMCP
 * Plugin URI:        https://gripmcp.com
 * Description:       Connect Claude and other AI assistants to WordPress over MCP. Every action runs as a real WordPress user, with that user's permissions.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            GripMCP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gripmcp
 *
 * Freemius builds the free WordPress.org version from this code, without the
 * paid plans' code (Licensing\Plans lists what each plan adds).
 *
 *
 * @package GripMCP
 */
declare (strict_types = 1);
// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;
if ( function_exists( 'gripmcp_fs' ) ) {
    // The free and the paid version of GripMCP are both active. This copy
    // stops here, and Freemius switches over to the paid one. true says this
    // file is the paid version; the free build says false.
    gripmcp_fs()->set_basename( false, __FILE__ );
    // The copy that runs names the idle ones itself (Admin\Plugin_Copies).
    // One from before that notice says nothing, so when this copy is the
    // newer one it says that it is not running.
    $gripmcp_idle_notice = static function () {
        $network = is_network_admin();
        if ( class_exists( '\\GripMCP\\Admin\\Plugin_Copies' ) || !defined( 'GRIPMCP_VERSION' ) || !current_user_can( ( $network ? 'manage_network_plugins' : 'activate_plugins' ) ) ) {
            return;
        }
        $screen = ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
        if ( null === $screen || !in_array( $screen->id, array('plugins', 'plugins-network'), true ) ) {
            return;
        }
        $mine = (string) get_file_data( __FILE__, array(
            'version' => 'Version',
        ) )['version'];
        if ( !version_compare( $mine, (string) GRIPMCP_VERSION, '>' ) ) {
            return;
        }
        printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
            /* translators: 1: version of this copy, 2: its folder, 3: version of the copy that runs. */
            __( 'GripMCP %1$s is installed in plugins/%2$s but is not running: an older copy, GripMCP %3$s, is active too and runs instead. Deactivate the older copy on the Plugins screen, and GripMCP %1$s runs.', 'gripmcp' ),
            $mine,
            basename( __DIR__ ),
            (string) GRIPMCP_VERSION
        ) ) );
    };
    add_action( 'admin_notices', $gripmcp_idle_notice );
    add_action( 'network_admin_notices', $gripmcp_idle_notice );
    unset($gripmcp_idle_notice);
} else {
    /*
     * Freemius: the licence, plans, checkout and updates of the paid version,
     * and the opt-in, upgrade and account pages. The SDK goes in
     * vendor/freemius/; until it is there (a development copy), Freemius is
     * not loaded and the plugin runs on the free Explorer plan. The id and
     * public_key are the product's, from Freemius → Settings → Keys.
     */
    // DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
    if ( !function_exists( 'gripmcp_fs' ) && is_readable( __DIR__ . '/vendor/freemius/start.php' ) ) {
        /**
         * The Freemius SDK instance.
         *
         * @return Freemius
         */
        function gripmcp_fs() {
            global $gripmcp_fs;
            if ( !isset( $gripmcp_fs ) ) {
                // Include the Freemius SDK.
                require_once __DIR__ . '/vendor/freemius/start.php';
                $gripmcp_fs = fs_dynamic_init( array(
                    'id'               => '41016',
                    'slug'             => 'gripmcp',
                    'premium_slug'     => 'gripmcp-premium',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_705952818fd7b207e8888d68fd2a0',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Pro',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'is_org_compliant' => true,
                    'menu'             => array(
                        'slug' => 'gripmcp',
                    ),
                    'is_live'          => true,
                ) );
            }
            return $gripmcp_fs;
        }

        // Init Freemius.
        gripmcp_fs();
        // GripMCP's icon and look on the Freemius screens (opt-in, account,
        // Upgrade), and yearly prices shown per year as on gripmcp.com.
        gripmcp_fs()->add_filter( 'plugin_icon', static function () {
            return __DIR__ . '/assets/img/gripmcp-icon-180.png';
        } );
        gripmcp_fs()->add_filter( 'pricing/css_path', static function () {
            return __DIR__ . '/assets/css/freemius-pricing.css';
        } );
        gripmcp_fs()->add_filter( 'pricing/show_annual_in_monthly', '__return_false' );
        // The Support Forum link leads to the WordPress.org forum, which is for
        // the free plugin only and exists only once WordPress.org lists it. It
        // shows when Report a problem writes forum posts too; otherwise people
        // write in through Report a problem's email or Contact Us.
        gripmcp_fs()->add_filter(
            'is_submenu_visible',
            static function ( $is_visible, $menu_id ) {
                if ( 'support' !== $menu_id ) {
                    return $is_visible;
                }
                return ( !gripmcp_fs()->is_premium() && class_exists( \GripMCP\Admin\Support_Report::class ) && \GripMCP\Admin\Support_Report::uses_forum() ? $is_visible : false );
            },
            10,
            2
        );
        // Signal that the SDK was initiated.
        do_action( 'gripmcp_fs_loaded' );
    }
    define( 'GRIPMCP_VERSION', '1.0.2' );
    define( 'GRIPMCP_FILE', __FILE__ );
    require __DIR__ . '/includes/bootstrap.php';
}