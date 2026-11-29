<?php
/**
 * Notices for tools a connected client cannot see yet.
 *
 * Some tool groups exist only while a plugin provides what they work on
 * (Elementor, WooCommerce, WPBakery or Divi, the Abilities API; see
 * Tool_Registry::plugin_groups()). Clients fetch the tool list when they
 * connect and keep it: over stateless HTTP there is no open stream to tell
 * them it changed, so a plugin activated afterwards adds tools that no
 * connected assistant has. The assistant cannot see what it was never sent,
 * and falls back to tools that do the job badly (editing an Elementor page's
 * body, which visitors never see).
 *
 * So this keeps two dates: when each plugin-dependent group appeared on the
 * site, and when each user's client last fetched the tool list. A group that
 * appeared after that fetch is named once, in the result of that user's next
 * tool call, with what to do about it. Site admins also get a notice in
 * wp-admin for a week, until they dismiss it.
 *
 * An upgrade to a higher plan adds tools in the same way, so the plan a
 * client's list was loaded under is kept too, and the tools a later plan
 * added are named once as well.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Protocol;

use GripMCP\Licensing\Plans;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Tool_List_Watch {

	/**
	 * Option: group id => unix time it appeared on the site (0 = it was there
	 * before this tracking began).
	 */
	private const OPTION = 'gripmcp_plugin_groups';

	/**
	 * Per-site user options: when the user's client last fetched the tool
	 * list; the groups the assistant was already told about; the groups the
	 * admin dismissed the notice for. The last two map group => appearance
	 * time, so a group that goes away and comes back is announced again.
	 */
	private const LISTED_KEY    = 'gripmcp_tools_listed_at';
	private const TOLD_KEY      = 'gripmcp_tools_told';
	private const DISMISSED_KEY = 'gripmcp_tools_notice_dismissed';

	/**
	 * Per-site user option: the plugin groups present when the user's client
	 * fetched the tool list. Only a group outside it is news, so a plugin
	 * switched off and on again (or replaced by an update) mid-session is not
	 * announced as new.
	 */
	private const LISTED_GROUPS_KEY = 'gripmcp_tools_listed_groups';

	/**
	 * Per-site user options: the plan the user's client fetched the tool list
	 * under, and the plan whose new tools the assistant was last told about
	 * for that list.
	 */
	private const LISTED_PLAN_KEY = 'gripmcp_tools_listed_plan';
	private const TOLD_PLAN_KEY   = 'gripmcp_tools_told_plan';

	private const DISMISS_ACTION = 'gripmcp_dismiss_tools_notice';

	/**
	 * How long the wp-admin notice stays up after a group appears.
	 */
	private const NOTICE_SECONDS = 7 * 86400;

	/**
	 * Attach the wp-admin notice and its dismiss handler.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Bring the record of plugin-dependent groups up to date.
	 *
	 * @return array<string, int> Group id => when it appeared.
	 */
	public static function sync(): array {
		$present = Tool_Registry::plugin_groups();
		$stored  = get_option( self::OPTION, null );

		// First run on this site: what is there now counts as always there,
		// so updating to this release tells no one about tools they have.
		if ( ! is_array( $stored ) ) {
			$map = array_fill_keys( $present, 0 );
			update_option( self::OPTION, $map, true );

			return $map;
		}

		$map = array();
		foreach ( $present as $group ) {
			$map[ $group ] = isset( $stored[ $group ] ) ? (int) $stored[ $group ] : time();
		}

		if ( $map !== $stored ) {
			update_option( self::OPTION, $map, true );
		}

		return $map;
	}

	/**
	 * Record that this user's client fetched the tool list.
	 *
	 * @param Request_Context $context Context.
	 */
	public static function listed( Request_Context $context ): void {
		$groups = self::sync();

		if ( $context->user_id() > 0 ) {
			update_user_option( $context->user_id(), self::LISTED_KEY, time() );
			update_user_option( $context->user_id(), self::LISTED_GROUPS_KEY, array_keys( $groups ) );
			update_user_option( $context->user_id(), self::LISTED_PLAN_KEY, Plans::current() );
			delete_user_option( $context->user_id(), self::TOLD_PLAN_KEY );
		}
	}

	/**
	 * A note for the assistant naming tools that reached the site after its
	 * client fetched the tool list, or '' when there is nothing new to say.
	 * Each group is named once per user.
	 *
	 * @param Request_Context $context  Context.
	 * @param Tool_Registry   $registry Registry.
	 */
	public static function notice_for( Request_Context $context, Tool_Registry $registry ): string {
		$user_id = $context->user_id();

		if ( $user_id <= 0 ) {
			return '';
		}

		// Never recorded (a client that connected before this release):
		// there is no way to tell what it has, so say nothing.
		$listed = (int) get_user_option( self::LISTED_KEY, $user_id );

		if ( $listed <= 0 ) {
			return '';
		}

		$upgrade = self::upgrade_notice( $context, $registry );
		$groups  = self::groups_notice( $context, $registry, $listed );

		return trim( $upgrade . ' ' . $groups );
	}

	/**
	 * The note for tools the site's plan gained since the client fetched its
	 * tool list, or ''. Said once per tool list and plan.
	 *
	 * @param Request_Context $context  Context.
	 * @param Tool_Registry   $registry Registry.
	 */
	private static function upgrade_notice( Request_Context $context, Tool_Registry $registry ): string {
		$user_id = $context->user_id();
		$had     = get_user_option( self::LISTED_PLAN_KEY, $user_id );
		$now     = Plans::current();

		// Listed before plans were recorded, or no higher plan since.
		if ( ! is_string( $had ) || '' === $had || Plans::rank( $now ) <= Plans::rank( $had ) || get_user_option( self::TOLD_PLAN_KEY, $user_id ) === $now ) {
			return '';
		}

		$names = $registry->names_beyond( $context, $had );

		if ( empty( $names ) ) {
			return '';
		}

		update_user_option( $user_id, self::TOLD_PLAN_KEY, $now );

		return sprintf(
			/* translators: 1: plan name, e.g. "Operator", 2: comma-separated tool names. */
			__( 'Note: this site is now on GripMCP %1$s, which adds tools that are not in your tool list: %2$s. Ask the person to reconnect GripMCP in their AI app to load them.', 'gripmcp' ),
			Plans::label( $now ),
			implode( ', ', $names )
		);
	}

	/**
	 * The note for plugin-dependent groups that appeared since the client
	 * fetched its tool list, or ''.
	 *
	 * @param Request_Context $context  Context.
	 * @param Tool_Registry   $registry Registry.
	 * @param int             $listed   When the client fetched it.
	 */
	private static function groups_notice( Request_Context $context, Tool_Registry $registry, int $listed ): string {
		$user_id = $context->user_id();
		$told    = get_user_option( self::TOLD_KEY, $user_id );
		$told    = is_array( $told ) ? $told : array();
		$had     = get_user_option( self::LISTED_GROUPS_KEY, $user_id );
		$new     = array();

		foreach ( self::sync() as $group => $since ) {
			// What the client had is known when it listed after this release;
			// before that, a group counts as new when it appeared later.
			$missing = is_array( $had ) ? ! in_array( $group, $had, true ) : $since > $listed;

			// Told once per tool list: the listing time stands in for when
			// a group that was missing from it appeared.
			$mark = is_array( $had ) ? $listed : $since;

			if ( $missing && (int) ( $told[ $group ] ?? 0 ) !== $mark ) {
				$new[ $group ] = $mark;
			}
		}

		if ( empty( $new ) ) {
			return '';
		}

		// A group with no tools for this connection yet (switched off in
		// settings, or the plugin was activated during this very request, after
		// the tools were assembled) is not marked as told, so a later call
		// can still name it.
		$names = array();
		foreach ( $registry->listed_names( $context, array_keys( $new ) ) as $group => $group_names ) {
			$names = array_merge( $names, $group_names );
			$told[ $group ] = $new[ $group ];
		}

		if ( empty( $names ) ) {
			return '';
		}

		update_user_option( $user_id, self::TOLD_KEY, $told );

		return sprintf(
			/* translators: %s: comma-separated tool names. */
			__( 'Note: since your tool list was loaded, this site gained GripMCP tools that are probably not in it: %s. Ask the person to reconnect GripMCP in their AI app to load them.', 'gripmcp' ),
			implode( ', ', $names )
		);
	}

	/**
	 * The wp-admin notice: which tools are new, and that connected AI apps
	 * need reconnecting to see them.
	 */
	public static function admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// On the Plugins screen and GripMCP's own screens only.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = null !== $screen ? (string) $screen->id : '';
		if ( 'plugins' !== $id && false === strpos( $id, 'gripmcp' ) ) {
			return;
		}

		$dismissed = get_user_option( self::DISMISSED_KEY );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		$labels    = array();

		foreach ( self::sync() as $group => $since ) {
			// A group the site's plan does not include brings it no tools.
			if ( ! Plans::allows( Plans::group_plan( $group ) ) ) {
				continue;
			}

			if ( $since > 0 && $since > time() - self::NOTICE_SECONDS && (int) ( $dismissed[ $group ] ?? 0 ) !== $since ) {
				$labels[] = self::label( $group );
			}
		}

		if ( empty( $labels ) ) {
			return;
		}

		// The handler returns to the page the link was clicked on, through
		// the browser's referrer.
		$dismiss = wp_nonce_url(
			add_query_arg( 'action', self::DISMISS_ACTION, admin_url( 'admin-post.php' ) ),
			self::DISMISS_ACTION
		);

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: tool groups, e.g. "Elementor" or "Elementor, WooCommerce". */
					__( 'GripMCP now offers its %s tools. AI apps that connected before this keep their old tool list, so reconnect GripMCP in them to use the new tools.', 'gripmcp' ),
					implode( ', ', $labels )
				)
			),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'gripmcp' )
		);
	}

	/**
	 * Hide the notice for the groups it currently names.
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'gripmcp' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::DISMISS_ACTION );

		update_user_option( get_current_user_id(), self::DISMISSED_KEY, self::sync() );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * A group's name as a site owner knows it.
	 *
	 * @param string $group Group id.
	 */
	private static function label( string $group ): string {
		switch ( $group ) {
			case 'elementor':
				return __( 'Elementor', 'gripmcp' );
			case 'woocommerce':
				return __( 'WooCommerce', 'gripmcp' );
			case 'builders':
				return __( 'WPBakery and Divi', 'gripmcp' );
			case 'abilities':
				return __( 'Abilities', 'gripmcp' );
			default:
				return $group;
		}
	}
}
