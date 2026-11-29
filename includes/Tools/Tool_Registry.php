<?php
/**
 * Registry of MCP tools.
 *
 * Assembles the default first-party tools, lets extensions add or remove tools
 * via the `gripmcp/tools` filter, and filters out tools that the site's plan
 * does not include, whose group is disabled, or whose destructive nature is
 * not permitted by settings.
 *
 * The tools here are the Explorer plan's, which is the free plugin. The paid
 * plans' tools are added through the same filter by the paid version (see
 * Premium\Paid_Tools), which only its zip contains.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools;

defined( 'ABSPATH' ) || exit;

use GripMCP\Approvals\Approval_Gate;
use GripMCP\Contracts\Tool_Interface;
use GripMCP\Licensing\Plans;
use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Packages\Package_Service;
use GripMCP\Settings;
use GripMCP\Tasks\Task_Store;
use GripMCP\Tools\Abilities\Abilities_Discover_Tool;
use GripMCP\Tools\Abilities\Abilities_Run_Tool;
use GripMCP\Tools\Approvals\Approvals_Check_Tool;
use GripMCP\Tools\Approvals\Approvals_List_Tool;
use GripMCP\Tools\Tasks\Task_Finish_Tool;
use GripMCP\Tools\Tasks\Task_Start_Tool;
use GripMCP\Tools\Tasks\Task_Status_Tool;
use GripMCP\Tools\Comments\Comments_Delete_Tool;
use GripMCP\Tools\Comments\Comments_List_Tool;
use GripMCP\Tools\Comments\Comments_Moderate_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Builders\Builder_Detector;
use GripMCP\Tools\Health\Cron_Tool;
use GripMCP\Tools\Health\Page_Html_Tool;
use GripMCP\Tools\Menus\Menus_Save_Tool;
use GripMCP\Tools\Menus\Menus_Tool;
use GripMCP\Tools\Meta\Meta_Add_Tool;
use GripMCP\Tools\Meta\Meta_Delete_Tool;
use GripMCP\Tools\Meta\Meta_Get_Tool;
use GripMCP\Tools\Meta\Meta_Set_Tool;
use GripMCP\Tools\Revisions\Revisions_Restore_Tool;
use GripMCP\Tools\Revisions\Revisions_Tool;
use GripMCP\Tools\Site\Content_Types_Tool;
use GripMCP\Tools\Health\Cache_Flush_Tool;
use GripMCP\Tools\Health\Capabilities_Tool;
use GripMCP\Tools\Health\Connection_Diagnostics_Tool;
use GripMCP\Tools\Health\Debug_Log_Tool;
use GripMCP\Tools\Health\Site_Health_Tool;
use GripMCP\Tools\Media\Media_Check_Upload_Tool;
use GripMCP\Tools\Media\Media_Delete_Tool;
use GripMCP\Tools\Media\Media_Finalize_Upload_Tool;
use GripMCP\Tools\Media\Media_Insert_Tool;
use GripMCP\Tools\Media\Media_List_Tool;
use GripMCP\Tools\Media\Media_Request_Upload_Tool;
use GripMCP\Tools\Media\Media_Upload_File_Tool;
use GripMCP\Tools\Media\Media_Upload_Status_Tool;
use GripMCP\Tools\Media\Media_Upload_Tool;
use GripMCP\Tools\Options\Options_Get_Tool;
use GripMCP\Tools\Posts\Posts_Create_Tool;
use GripMCP\Tools\Posts\Posts_Delete_Tool;
use GripMCP\Tools\Posts\Posts_Edit_Tool;
use GripMCP\Tools\Posts\Posts_Get_Tool;
use GripMCP\Tools\Posts\Posts_List_Tool;
use GripMCP\Tools\Posts\Posts_Update_Tool;
use GripMCP\Tools\Site\Site_Info_Tool;
use GripMCP\Tools\Taxonomy\Terms_Assign_Tool;
use GripMCP\Tools\Taxonomy\Terms_Delete_Tool;
use GripMCP\Tools\Taxonomy\Terms_List_Tool;
use GripMCP\Tools\Taxonomy\Terms_Save_Tool;
use GripMCP\Tools\Users\Users_List_Tool;

final class Tool_Registry {

	/**
	 * Every group whose tools exist only while a plugin (or a WordPress
	 * release) provides what they work on. plugin_groups() says which of them
	 * are present on a given request.
	 */
	public const PLUGIN_GROUPS = array( 'abilities', 'elementor', 'builders', 'woocommerce' );

	private Settings $settings;
	private Package_Service $packages;

	/**
	 * @var array<string, Tool_Interface>
	 */
	private array $tools = array();

	private bool $booted = false;

	public function __construct( Settings $settings, Package_Service $packages ) {
		$this->settings = $settings;
		$this->packages = $packages;
	}

	/**
	 * Assemble the tool set once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$defaults = array(
			// Site.
			new Site_Info_Tool(),
			new Content_Types_Tool(),

			// Content.
			new Posts_List_Tool(),
			new Posts_Get_Tool(),
			new Posts_Create_Tool(),
			new Posts_Update_Tool(),
			new Posts_Edit_Tool(),
			new Posts_Delete_Tool(),

			// Users: listing. Creating, changing and removing users are
			// Creator tools (Premium\Paid_Tools).
			new Users_List_Tool(),

			// Media.
			new Media_List_Tool(),
			new Media_Upload_Tool(),
			new Media_Upload_File_Tool(),
			new Media_Request_Upload_Tool(),
			new Media_Check_Upload_Tool(),
			new Media_Finalize_Upload_Tool(),
			// Called by the upload panel itself, never listed for the assistant
			// on hosts that honour "visibility": ["app"].
			new Media_Upload_Status_Tool(),
			new Media_Insert_Tool(),
			new Media_Delete_Tool(),

			// Taxonomy.
			new Terms_List_Tool(),
			new Terms_Save_Tool(),
			new Terms_Delete_Tool(),
			new Terms_Assign_Tool(),

			// Options.
			new Options_Get_Tool(),

			// Comments.
			new Comments_List_Tool(),
			new Comments_Moderate_Tool(),
			new Comments_Delete_Tool(),

			// Post meta / custom fields.
			new Meta_Get_Tool(),
			new Meta_Set_Tool(),
			new Meta_Add_Tool(),
			new Meta_Delete_Tool(),

			// Revisions.
			new Revisions_Tool(),
			new Revisions_Restore_Tool(),

			// Menus.
			new Menus_Tool(),
			new Menus_Save_Tool(),

			// Health & maintenance.
			new Site_Health_Tool(),
			new Debug_Log_Tool(),
			new Cache_Flush_Tool(),
			new Cron_Tool(),
			new Page_Html_Tool(),
			new Capabilities_Tool( $this->settings, $this->packages, $this ),
			new Connection_Diagnostics_Tool(),

			// Approvals. Registered always, surfaced only while the gate is on
			// (see is_available). The check tool holds a reference to this
			// registry so it can run the call that was approved.
			new Approvals_Check_Tool( $this ),
			new Approvals_List_Tool(),

			// Progress card. One card per request: opened by wp_task_start,
			// refreshed by the card itself through wp_task_status, closed by
			// wp_task_finish. Surfaced only while cards are on (see is_available).
			new Task_Start_Tool(),
			new Task_Finish_Tool(),
			new Task_Status_Tool(),
		);

		// Abilities API — only when the site actually has it (WordPress 6.9+, or
		// the feature plugin on an older release). Registering unconditionally
		// would advertise two tools that can never succeed.
		$present = self::plugin_groups();

		if ( in_array( 'abilities', $present, true ) ) {
			$defaults[] = new Abilities_Discover_Tool( $this->settings );
			$defaults[] = new Abilities_Run_Tool( $this->settings );
		}

		/**
		 * Filter the registered MCP tools.
		 *
		 * Add premium/third-party tools here (each an instance implementing
		 * Tool_Interface). Return the modified array. The paid version adds
		 * its plans' tools at priority 5, so a filter at the default priority
		 * sees them too; whatever is added, a tool the site's plan does not
		 * include is never listed or run (see Licensing\Plans).
		 *
		 * @param Tool_Interface[] $tools    Default tools.
		 * @param Tool_Registry    $registry The registry.
		 */
		$tools = apply_filters( 'gripmcp/tools', $defaults, $this );

		foreach ( $tools as $tool ) {
			if ( $tool instanceof Tool_Interface ) {
				$this->register( $tool );
			}
		}
	}

	/**
	 * Register a single tool.
	 *
	 * @param Tool_Interface $tool Tool.
	 */
	public function register( Tool_Interface $tool ): void {
		$this->tools[ $tool->get_name() ] = $tool;
	}

	/**
	 * Retrieve a tool by name, respecting enablement rules.
	 *
	 * @param string $name Tool name.
	 */
	public function get( string $name ): ?Tool_Interface {
		if ( ! isset( $this->tools[ $name ] ) ) {
			return null;
		}

		$tool = $this->tools[ $name ];

		return $this->is_available( $tool ) ? $tool : null;
	}

	/**
	 * Why a tool cannot be used on this site's plan, or null when the plan is
	 * not what stops it (it is included, or no GripMCP plan has it).
	 *
	 * A client keeps the tool list it loaded at connect, so after a downgrade
	 * an assistant can still call a tool the plan no longer has, and a name
	 * from the paid plans can reach the free plugin. Either way the answer
	 * names the plan that includes it, rather than "unknown tool".
	 *
	 * @param string $name Tool name.
	 */
	public function locked( string $name ): ?\WP_Error {
		$needed = Plans::tool_plan( $name );

		if ( Plans::allows( $needed ) ) {
			return null;
		}

		$title = isset( $this->tools[ $name ] ) ? $this->tools[ $name ]->get_title() : $name;

		return new \WP_Error( 'gripmcp_plan_required', Plans::locked_message( $title, $needed ), array( 'plan' => $needed ) );
	}

	/**
	 * Names of the tools this connection can use now that a plan below the
	 * site's current one did not include: what an upgrade added to it.
	 *
	 * @param Request_Context $context Context.
	 * @param string          $plan    The plan the client's tool list was loaded under.
	 * @return array<int, string>
	 */
	public function names_beyond( Request_Context $context, string $plan ): array {
		$names = array();

		foreach ( $this->tools as $tool ) {
			if ( Plans::includes( $plan, Plans::tool_plan( $tool->get_name() ) ) || ! $this->is_available( $tool ) ) {
				continue;
			}

			$access = $tool instanceof Abstract_Tool
				? $tool->check_access( $context )
				: $tool->check_permission( $context );

			if ( ! is_wp_error( $access ) ) {
				$names[] = $tool->get_name();
			}
		}

		sort( $names );

		return $names;
	}

	/**
	 * All registered tools (unfiltered by availability).
	 *
	 * @return array<string, Tool_Interface>
	 */
	public function all(): array {
		return $this->tools;
	}

	/**
	 * The tool groups that exist only while a plugin (or a WordPress release)
	 * provides what they work on. Their tools are registered on that
	 * condition, so a client that connected before it held keeps a tool list
	 * without them (see Tool_List_Watch).
	 *
	 * @return array<int, string> Group ids present on this request.
	 */
	public static function plugin_groups(): array {
		$present = array();

		if ( function_exists( 'wp_get_abilities' ) && function_exists( 'wp_get_ability' ) ) {
			$present[] = 'abilities';
		}

		if ( Elementor_Support::active() ) {
			$present[] = 'elementor';
		}

		if ( Builder_Detector::any_active() ) {
			$present[] = 'builders';
		}

		if ( class_exists( 'WooCommerce' ) ) {
			$present[] = 'woocommerce';
		}

		return $present;
	}

	/**
	 * Names of the tools in some groups that tools/list would give this
	 * connection.
	 *
	 * @param Request_Context    $context Context.
	 * @param array<int, string> $groups  Group ids.
	 * @return array<string, array<int, string>> Tool names, keyed by group.
	 */
	public function listed_names( Request_Context $context, array $groups ): array {
		$names = array();

		foreach ( $this->tools as $tool ) {
			if ( ! in_array( $tool->get_group(), $groups, true ) || ! $this->is_available( $tool ) ) {
				continue;
			}

			$access = $tool instanceof Abstract_Tool
				? $tool->check_access( $context )
				: $tool->check_permission( $context );

			if ( ! is_wp_error( $access ) ) {
				$names[ $tool->get_group() ][] = $tool->get_name();
			}
		}

		return $names;
	}

	/**
	 * Build the MCP `tools/list` payload, limited to tools the current user
	 * can actually use and that are enabled.
	 *
	 * @param Request_Context $context Context.
	 * @return array<int, array<string, mixed>>
	 */
	public function to_list_array( Request_Context $context ): array {
		$available = array();

		foreach ( $this->tools as $tool ) {
			if ( ! $this->is_available( $tool ) ) {
				continue;
			}

			// Hide tools the user cannot run, so the AI is not tempted to try.
			// Settings switches are deliberately not consulted here (see
			// Abstract_Tool::check_settings): the client caches this list from
			// connect, so a switch turned on later must find its tools already
			// listed. Tools outside Abstract_Tool fall back to the full check.
			$access = $tool instanceof Abstract_Tool
				? $tool->check_access( $context )
				: $tool->check_permission( $context );
			if ( is_wp_error( $access ) ) {
				continue;
			}

			// The progress-card tools only for a client that declared it can
			// show the card (MCP Apps); anywhere else they would cost tokens
			// and show nothing.
			if ( Task_Store::GROUP === $tool->get_group() && ! Ui_Widgets::cards_for( $context ) ) {
				continue;
			}

			// The upload panel's own status check, likewise only where a panel
			// can run.
			if ( $tool instanceof Media_Upload_Status_Tool && ! Ui_Widgets::panels_for( $context ) ) {
				continue;
			}

			$available[] = $tool;
		}

		// Present tools in a stable, grouped order (group, then name) rather than
		// registration order. A predictable, clustered list is much easier for an
		// assistant — and a human reading the connector — to navigate than 50+
		// tools in an arbitrary sequence.
		usort(
			$available,
			static function ( $a, $b ): int {
				return ( $a->get_group() . '/' . $a->get_name() ) <=> ( $b->get_group() . '/' . $b->get_name() );
			}
		);

		$widgets_on = Ui_Widgets::any_enabled();

		$list = array();
		foreach ( $available as $tool ) {
			$entry = array(
				'name'        => $tool->get_name(),
				'title'       => $tool->get_title(),
				'description' => $tool->get_description(),
				'inputSchema' => self::json_schema_objects( $tool->get_input_schema() ),
				'annotations' => $tool->get_annotations(),
			);

			// Host-specific descriptor metadata (the Apps SDK widget binding).
			// Only sent while widgets are on: strict clients can reject a tool
			// list carrying unexpected fields, which fails the whole connect.
			if ( $widgets_on && method_exists( $tool, 'get_meta' ) ) {
				$meta = $tool->get_meta();
				if ( ! empty( $meta ) ) {
					$entry['_meta'] = $meta;
				}
			}

			$list[] = $entry;
		}

		return $list;
	}

	/**
	 * Make sure every "properties" map in a schema encodes as a JSON object.
	 *
	 * PHP encodes an empty array() as [], not {}. A schema with
	 * "properties": [] is invalid, and a strict client rejects the entire
	 * tools/list over it rather than the one tool: Claude shows the tools
	 * for a moment, fails to reload them, and drops the lot. Tools are meant
	 * to write (object) array() for an empty map; this is the net for when one
	 * does not, so a single schema slip cannot take every tool down with it.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @return array<string, mixed>
	 */
	private static function json_schema_objects( array $schema ): array {
		foreach ( array( 'properties', 'patternProperties', 'definitions', '$defs' ) as $map ) {
			if ( ! array_key_exists( $map, $schema ) ) {
				continue;
			}

			if ( is_array( $schema[ $map ] ) ) {
				if ( empty( $schema[ $map ] ) ) {
					$schema[ $map ] = (object) array();
					continue;
				}

				foreach ( $schema[ $map ] as $key => $sub ) {
					if ( is_array( $sub ) ) {
						$schema[ $map ][ $key ] = self::json_schema_objects( $sub );
					}
				}
			}
		}

		foreach ( array( 'items', 'additionalProperties', 'not' ) as $child ) {
			if ( isset( $schema[ $child ] ) && is_array( $schema[ $child ] ) && ! empty( $schema[ $child ] ) && array_keys( $schema[ $child ] ) !== range( 0, count( $schema[ $child ] ) - 1 ) ) {
				$schema[ $child ] = self::json_schema_objects( $schema[ $child ] );
			}
		}

		foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $list ) {
			if ( isset( $schema[ $list ] ) && is_array( $schema[ $list ] ) ) {
				foreach ( $schema[ $list ] as $i => $sub ) {
					if ( is_array( $sub ) ) {
						$schema[ $list ][ $i ] = self::json_schema_objects( $sub );
					}
				}
			}
		}

		return $schema;
	}

	/**
	 * Whether a tool is currently exposed (plan, group enabled + destructive
	 * policy).
	 *
	 * @param Tool_Interface $tool Tool.
	 */
	private function is_available( Tool_Interface $tool ): bool {
		// A tool the site's plan does not include is never offered or run,
		// whoever registered it. Checked first, so no switch can bring it back.
		if ( ! Plans::tool_allowed( $tool->get_name() ) ) {
			return false;
		}

		// The approval tools are infrastructure for the approval gate rather
		// than a feature group, so they follow the gate's own switch and ignore
		// the group toggles. Checked first on purpose: a site upgrading from a
		// release that predates this group has a stored enabled_groups list
		// without it, and going through is_group_enabled would leave the gate
		// on with no way to complete an approved call.
		if ( Approval_Gate::GROUP === $tool->get_group() ) {
			return Approval_Gate::enabled();
		}

		// The progress-card tools are the same kind of infrastructure: they
		// follow the card switch, not a group toggle, so an upgrade from a
		// release without the group never strands an open card.
		if ( Task_Store::GROUP === $tool->get_group() ) {
			return Ui_Widgets::cards_enabled();
		}

		if ( ! $this->settings->is_group_enabled( $tool->get_group() ) ) {
			return false;
		}

		// The in-chat upload flow (start / check / finalize, and the panel's
		// status check) is one feature behind one switch. When it is off, hide
		// them all so an assistant does not start a flow the site has disabled.
		if ( ! Ui_Widgets::enabled()
			&& ( $tool instanceof Media_Request_Upload_Tool
				|| $tool instanceof Media_Check_Upload_Tool
				|| $tool instanceof Media_Finalize_Upload_Tool
				|| $tool instanceof Media_Upload_Status_Tool )
		) {
			return false;
		}

		return true;
	}

	/**
	 * Check runtime policy for a tool that is otherwise available.
	 *
	 * Destructive tools remain visible in tools/list even when disabled, so an
	 * assistant knows the capability exists and can explain how to enable it,
	 * rather than silently appearing incapable. The policy is enforced here, at
	 * call time, which also means toggling the setting takes effect immediately
	 * without reconnecting the client. The other feature switches (file editing,
	 * package management) follow the same rule via Abstract_Tool::check_settings.
	 *
	 * Decided for this exact call, so a search-replace dry run is not blocked
	 * and a REST DELETE or CLI delete is.
	 *
	 * @param Tool_Interface       $tool      Tool.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @return true|\WP_Error
	 */
	public function check_policy( Tool_Interface $tool, array $arguments ) {
		if ( Approval_Gate::is_destructive_call( $tool, $arguments ) && ! $this->settings->allow_destructive() ) {
			// With approvals on, a destructive call is not refused outright —
			// it is put to the site owner instead. Approval is the stricter
			// control of the two (a person sees the exact call before it runs),
			// so it supersedes the blanket switch rather than stacking with it.
			// The gate itself runs later, in the server's call path.
			if ( Approval_Gate::enabled() ) {
				return true;
			}

			$own = method_exists( $tool, 'destructive_refusal' ) ? (string) $tool->destructive_refusal( $arguments ) : '';

			return new \WP_Error(
				'gripmcp_destructive_disabled',
				'' !== $own ? $own : sprintf(
					/* translators: %s: tool title. */
					__( 'This "%s" call is a destructive operation, and those are currently disabled. An administrator can set "Destructive actions" to "Ask me first" or "Allow" under GripMCP → Permissions, then retry — no reconnection needed.', 'gripmcp' ),
					$tool->get_title()
				)
			);
		}

		return true;
	}
}
