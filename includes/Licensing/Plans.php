<?php
/**
 * The GripMCP plans and what each one adds.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Licensing;

use GripMCP\Premium\License;
use GripMCP\Premium\Paid_Writes;

defined( 'ABSPATH' ) || exit;

/**
 * Explorer is the free plugin. Creator, Operator and Fleet come with the paid
 * version of GripMCP, whose licence decides which one a site is on.
 *
 * This class describes the plans, the way the pricing page does. It unlocks
 * nothing: the paid tools ship only in the paid version (Freemius leaves them
 * out of the WordPress.org plugin), so the free plugin has nothing to unlock,
 * and in the paid version these checks keep a site to the plan it pays for.
 * Tool_Registry asks tool_allowed() before it lists or runs any tool, which
 * covers every way in: the tool list, tool calls, and held calls that are
 * approved later.
 */
final class Plans {

	public const EXPLORER = 'explorer';
	public const CREATOR  = 'creator';
	public const OPERATOR = 'operator';
	public const FLEET    = 'fleet';

	/**
	 * Lowest first. These are also the plans' unique names in Freemius.
	 */
	public const ORDER = array( self::EXPLORER, self::CREATOR, self::OPERATOR, self::FLEET );

	/**
	 * The full audit log: every call kept for 90 days, with filters and a CSV
	 * export. Every plan keeps the latest calls on the Activity tab.
	 */
	public const AUDIT_LOG = 'audit_log';

	/**
	 * wp_options_set changes any setting the protected lists allow, other
	 * plugins' included. The tool itself comes with Creator (TOOLS); every
	 * plan reads settings.
	 */
	public const ALL_SETTINGS = 'all_settings';

	/**
	 * The post, revision and meta tools change a theme's Additional CSS, its
	 * global styles CSS and Elementor's custom CSS. Every plan reads them.
	 */
	public const CSS_EDITING = 'css_editing';

	/**
	 * wp_abilities_discover and wp_abilities_run reach every plugin ability.
	 * Every plan lists and runs the read-only ones a plugin opened to MCP or
	 * REST clients (Tools\Abilities\Ability_Access).
	 */
	public const ABILITY_WRITES = 'ability_writes';

	/**
	 * Settings switches that only matter with a plan's tools, by that plan.
	 */
	public const SWITCH_PLANS = array(
		'allow_package_management' => self::CREATOR,
		'allow_rest_writes'        => self::OPERATOR,
		'allow_file_writes'        => self::FLEET,
	);

	/**
	 * The tools each paid plan adds, by name. A tool named nowhere here is in
	 * every plan, Explorer included; so is any tool another plugin adds.
	 */
	private const TOOLS = array(
		self::CREATOR  => array(
			// Plugin and theme management.
			'wp_plugins_list',
			'wp_plugins_search',
			'wp_plugins_install',
			'wp_plugins_toggle',
			'wp_plugins_update',
			'wp_plugins_delete',
			'wp_themes_list',
			'wp_themes_install',
			'wp_themes_activate',
			'wp_themes_update',
			'wp_themes_delete',
			// Creating, changing and removing users.
			'wp_users_save',
			'wp_users_delete',
			// Temporary debug logging.
			'wp_debug_logging',
			// Changing site settings (reading them is in every plan).
			'wp_options_set',
		),
		self::OPERATOR => array(
			// WooCommerce.
			'wc_orders_list',
			'wc_orders_get',
			'wc_orders_update_status',
			'wc_orders_refund',
			'wc_products_list',
			'wc_products_get',
			'wc_products_create',
			'wc_products_update',
			'wc_products_delete',
			'wc_customers_list',
			'wc_customers_get',
			'wc_coupons_list',
			'wc_coupons_create',
			'wc_sales_report',
			// Elementor.
			'wp_elementor_list',
			'wp_elementor_get',
			'wp_elementor_create_page',
			'wp_elementor_add_element',
			'wp_elementor_update_widget',
			'wp_elementor_move_element',
			'wp_elementor_duplicate_element',
			'wp_elementor_remove_element',
			'wp_elementor_page_settings',
			'wp_elementor_site_settings',
			'wp_elementor_save_template',
			'wp_elementor_restore',
			// WPBakery and Divi.
			'wp_builder_list',
			'wp_builder_get',
			'wp_builder_insert',
			'wp_builder_update',
			'wp_builder_remove',
			'wp_builder_restore',
			// WP-CLI, read-only SQL and raw REST requests.
			'wp_cli',
			'wp_cli_info',
			'wp_db_query',
			'wp_db_tables',
			'wp_rest_request',
		),
		self::FLEET    => array(
			// Theme and plugin files.
			'wp_files_list',
			'wp_files_read',
			'wp_files_outline',
			'wp_files_search',
			'wp_files_write',
			'wp_files_edit',
			'wp_files_delete',
			'wp_files_backups',
			'wp_files_restore',
			// Theme drafts and new themes.
			'wp_theme_draft',
			'wp_themes_create',
			// Database search and replace.
			'wp_search_replace',
		),
	);

	/**
	 * Tool groups, by the plan their first tool comes with. A group not named
	 * here is in every plan, though one of its tools may still need more: the
	 * site group's REST tool, or the themes group's new-theme tool.
	 */
	private const GROUPS = array(
		'plugins'     => self::CREATOR,
		'themes'      => self::CREATOR,
		'woocommerce' => self::OPERATOR,
		'elementor'   => self::OPERATOR,
		'builders'    => self::OPERATOR,
		'cli'         => self::OPERATOR,
		'database'    => self::OPERATOR,
		'files'       => self::FLEET,
		'maintenance' => self::FLEET,
	);

	/**
	 * Features other than tools, by the plan they come with.
	 */
	private const FEATURES = array(
		self::ALL_SETTINGS   => self::CREATOR,
		self::CSS_EDITING    => self::CREATOR,
		self::ABILITY_WRITES => self::CREATOR,
		self::AUDIT_LOG      => self::OPERATOR,
	);

	/**
	 * Days of activity log each plan keeps.
	 */
	private const LOG_DAYS = array(
		self::EXPLORER => 3,
		self::CREATOR  => 7,
		self::OPERATOR => 90,
		self::FLEET    => 90,
	);

	/**
	 * Where the plans are compared when the Freemius SDK is not loaded.
	 */
	private const PRICING_URL = 'https://gripmcp.com/pricing/';

	/**
	 * This request's plan, once read.
	 *
	 * @var string|null
	 */
	private static ?string $current = null;

	/**
	 * The plan this site is on.
	 *
	 * Only the paid version can say: its licence is read from Freemius by
	 * Premium\License, which the WordPress.org plugin does not have. Read
	 * once per request.
	 */
	public static function current(): string {
		if ( null === self::$current ) {
			$plan = class_exists( License::class ) ? License::plan() : self::EXPLORER;

			self::$current = in_array( $plan, self::ORDER, true ) ? $plan : self::EXPLORER;
		}

		return self::$current;
	}

	/**
	 * Read the plan again on the next call, after a licence change.
	 */
	public static function forget(): void {
		self::$current = null;

		if ( class_exists( License::class ) ) {
			License::forget();
		}
	}

	/**
	 * Whether this is the paid version of the plugin, licensed or not.
	 */
	public static function is_paid_version(): bool {
		return class_exists( License::class );
	}

	/**
	 * A plan's place in ORDER; an unknown plan counts as Explorer.
	 *
	 * @param string $plan Plan id.
	 */
	public static function rank( string $plan ): int {
		$rank = array_search( $plan, self::ORDER, true );

		return false === $rank ? 0 : (int) $rank;
	}

	/**
	 * Whether one plan includes everything another one does. A needed plan
	 * that is not a plan id includes nothing, so a typo fails closed.
	 *
	 * @param string $plan   The plan a site is on.
	 * @param string $needed The plan something comes with.
	 */
	public static function includes( string $plan, string $needed ): bool {
		return in_array( $needed, self::ORDER, true ) && self::rank( $plan ) >= self::rank( $needed );
	}

	/**
	 * Whether this site's plan includes a plan, a feature (a FEATURES key) or a
	 * settings switch (a key of SWITCH_PLANS). Any other name is refused.
	 *
	 * @param string $needed Plan id, feature or switch.
	 */
	public static function allows( string $needed ): bool {
		if ( ! in_array( $needed, self::ORDER, true ) ) {
			if ( ! isset( self::FEATURES[ $needed ] ) && ! isset( self::SWITCH_PLANS[ $needed ] ) ) {
				return false;
			}

			$needed = self::feature_plan( $needed );
		}

		return self::includes( self::current(), $needed );
	}

	/**
	 * The plan a tool comes with.
	 *
	 * @param string $name Tool name.
	 */
	public static function tool_plan( string $name ): string {
		foreach ( self::TOOLS as $plan => $names ) {
			if ( in_array( $name, $names, true ) ) {
				return $plan;
			}
		}

		return self::EXPLORER;
	}

	/**
	 * Whether this site's plan includes a tool.
	 *
	 * @param string $name Tool name.
	 */
	public static function tool_allowed( string $name ): bool {
		return self::allows( self::tool_plan( $name ) );
	}

	/**
	 * The tools a paid plan adds over the plan below it.
	 *
	 * @param string $plan Plan id.
	 * @return array<int, string>
	 */
	public static function tools_added_by( string $plan ): array {
		return self::TOOLS[ $plan ] ?? array();
	}

	/**
	 * The plan a tool group's first tool comes with.
	 *
	 * @param string $group Group id.
	 */
	public static function group_plan( string $group ): string {
		return self::GROUPS[ $group ] ?? self::EXPLORER;
	}

	/**
	 * The plan a feature or a settings switch comes with.
	 *
	 * @param string $feature A feature constant, or a key of SWITCH_PLANS.
	 */
	public static function feature_plan( string $feature ): string {
		return self::FEATURES[ $feature ] ?? self::SWITCH_PLANS[ $feature ] ?? self::EXPLORER;
	}

	/**
	 * Days of activity log a plan keeps (this site's, by default).
	 *
	 * @param string|null $plan Plan id.
	 */
	public static function log_days( ?string $plan = null ): int {
		return self::LOG_DAYS[ $plan ?? self::current() ] ?? self::LOG_DAYS[ self::EXPLORER ];
	}

	/**
	 * A plan's name, as the pricing page shows it.
	 *
	 * @param string $plan Plan id.
	 */
	public static function label( string $plan ): string {
		switch ( $plan ) {
			case self::CREATOR:
				return __( 'Creator', 'gripmcp' );
			case self::OPERATOR:
				return __( 'Operator', 'gripmcp' );
			case self::FLEET:
				return __( 'Fleet', 'gripmcp' );
			default:
				return __( 'Explorer', 'gripmcp' );
		}
	}

	/**
	 * The plan after this one, or null for the highest.
	 *
	 * @param string $plan Plan id.
	 */
	public static function next( string $plan ): ?string {
		$rank = self::rank( $plan );

		return self::ORDER[ $rank + 1 ] ?? null;
	}

	/**
	 * What a plan includes (Explorer) or adds over the plan below it (the
	 * others), in a few short lines for the settings screen and the
	 * assistant. The paid plans' lines come from the paid version, through
	 * the gripmcp/plan_highlights filter; the WordPress.org plugin describes
	 * only Explorer and leaves the paid plans to the Upgrade page.
	 *
	 * @param string $plan Plan id.
	 * @return array<int, string>
	 */
	public static function highlights( string $plan ): array {
		/**
		 * Filter what the settings screen and wp_capabilities_check say a
		 * plan includes or adds.
		 *
		 * @param string[] $lines Short lines.
		 * @param string   $plan  Plan id.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'gripmcp/plan_highlights', self::base_highlights( $plan ), $plan ) ) );
	}

	/**
	 * The lines highlights() starts from.
	 *
	 * @param string $plan Plan id.
	 * @return array<int, string>
	 */
	private static function base_highlights( string $plan ): array {
		if ( in_array( $plan, array( self::CREATOR, self::OPERATOR, self::FLEET ), true ) ) {
			return array();
		}

		return array(
			__( 'Posts, pages, media, categories, menus, comments, custom fields, the list of users, and reading WordPress\'s settings', 'gripmcp' ),
			__( 'Deletes held for your approval, revisions and restore', 'gripmcp' ),
			__( 'Site health, the debug log and crash recorder, cron, cache flush and page checks', 'gripmcp' ),
			__( 'Read-only plugin abilities on WordPress 6.9 and later, and unlimited access tokens', 'gripmcp' ),
		);
	}

	/**
	 * Where to compare plans and upgrade: the Freemius pricing page when the
	 * SDK is loaded, else the plans on gripmcp.com.
	 */
	public static function upgrade_url(): string {
		$fs = self::sdk();

		if ( null !== $fs && method_exists( $fs, 'get_upgrade_url' ) ) {
			$url = (string) $fs->get_upgrade_url();

			if ( '' !== $url ) {
				return $url;
			}
		}

		return self::PRICING_URL;
	}

	/**
	 * The Freemius account page (licence, billing, sites), or '' without the
	 * SDK.
	 */
	public static function account_url(): string {
		$fs = self::sdk();

		if ( null !== $fs && method_exists( $fs, 'get_account_url' ) ) {
			return (string) $fs->get_account_url();
		}

		return '';
	}

	/**
	 * What a tool call outside this site's plan returns, for the assistant to
	 * pass on.
	 *
	 * @param string $title  Tool title (or name).
	 * @param string $needed The plan it comes with.
	 */
	public static function locked_message( string $title, string $needed ): string {
		return sprintf(
			/* translators: 1: tool title, 2: plan that includes it, e.g. "Operator", 3: this site's plan, e.g. "Explorer". */
			__( 'Not run: "%1$s" is part of GripMCP %2$s, and this site is on %3$s. Tell the person which plan includes it. A site administrator can upgrade on the GripMCP screen in WordPress, then reconnect GripMCP in the AI app so it loads the new tools.', 'gripmcp' ),
			$title,
			self::label( $needed ),
			self::label( self::current() )
		);
	}

	/**
	 * A sentence for a note that would point at a tool this site's plan does
	 * not have. The paid version names the plan the tool comes with
	 * (Paid_Writes::tool_plan_note()); the plugin from WordPress.org, which
	 * describes no paid tool, adds nothing. The sentence ends with a space,
	 * so it goes straight before the next one.
	 *
	 * @param string $tool Tool name.
	 * @return string The sentence and a space, or ''.
	 */
	public static function adds_note( string $tool ): string {
		$note = class_exists( Paid_Writes::class ) ? Paid_Writes::tool_plan_note( $tool ) : '';

		return '' === $note ? '' : $note . ' ';
	}

	/**
	 * The Freemius SDK instance, when it is loaded.
	 *
	 * @return object|null
	 */
	private static function sdk() {
		if ( ! function_exists( 'gripmcp_fs' ) ) {
			return null;
		}

		$fs = \gripmcp_fs();

		return is_object( $fs ) ? $fs : null;
	}
}
