<?php
/**
 * Tool: wp_capabilities_check — explain what this connection can and cannot do.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Admin\Plugin_Copies;
use GripMCP\Approvals\Approval_Gate;
use GripMCP\Licensing\Plans;
use GripMCP\Packages\Package_Service;
use GripMCP\Settings;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Registry;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

/**
 * When an operation is refused, the cause is usually a GripMCP setting or a
 * WordPress capability. This reports them all at once, so the blocker is
 * obvious instead of being inferred from a failure.
 *
 * It reports what this plugin does itself. The paid version adds its own
 * tools to the report through the gripmcp/capabilities_report filter: their
 * permissions, why any is blocked, and what each plan above the site's adds.
 * The plugin from WordPress.org names none of them.
 */
final class Capabilities_Tool extends Abstract_Tool {

	private Settings $settings;
	private Package_Service $packages;
	private Tool_Registry $registry;

	public function __construct( Settings $settings, Package_Service $packages, Tool_Registry $registry ) {
		$this->settings = $settings;
		$this->packages = $packages;
		$this->registry = $registry;
	}

	public function get_name(): string {
		return 'wp_capabilities_check';
	}

	public function get_title(): string {
		return __( 'Check what is permitted', 'gripmcp' );
	}

	public function get_description(): string {
		$description = __( 'Report which operations this connection is allowed to perform, and for anything blocked, the specific reason (a GripMCP setting, a WordPress capability, or the WordPress version). Run this first whenever an action is refused. Read-only.', 'gripmcp' );

		/**
		 * Filter how wp_capabilities_check describes itself to the assistant.
		 * The paid version names what its report adds.
		 *
		 * @param string $description Description.
		 */
		return (string) apply_filters( 'gripmcp/capabilities_description', $description );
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
		return 'read';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		// Keyed by what each is about, so the paid version can put its own
		// among them; the assistant gets the sentences only.
		$blockers = array();

		// Destructive operations. With approvals on, deletions are not off:
		// each one is held until a person approves it, whatever the
		// destructive switch says.
		$needs_approval      = Approval_Gate::enabled();
		$destructive_allowed = $needs_approval || $this->settings->allow_destructive();
		if ( ! $destructive_allowed ) {
			$blockers['destructive'] = __( 'Deletions are off: set "Destructive actions" to "Ask me first" or "Allow" under GripMCP → Permissions. This takes effect immediately, with no need to reconnect.', 'gripmcp' );
		}

		// Plugin abilities. The tools are hidden entirely when the site has no
		// Abilities API, so without this the absence looks like a bug rather than
		// a WordPress version floor.
		$abilities_api     = function_exists( 'wp_get_abilities' ) && function_exists( 'wp_get_ability' );
		$abilities_allowed = $abilities_api && $this->settings->is_group_enabled( 'abilities' );

		if ( ! $abilities_api && $this->settings->is_group_enabled( 'abilities' ) ) {
			$blockers['abilities_api'] = __( 'The Abilities tools are enabled but this site has no Abilities API, so they are not offered. It ships with WordPress 6.9 and later.', 'gripmcp' );
		}

		// The copy of GripMCP answering, and any other active copy, which
		// does nothing: only the copy WordPress loads first runs.
		$running = Plugin_Copies::running();
		$copy    = array(
			'version' => $running['version'],
			'edition' => $running['edition'],
			'folder'  => 'plugins/' . $running['folder'],
		);
		foreach ( Plugin_Copies::idle() as $idle ) {
			$copy['idle_copies'][] = array(
				'version' => $idle['version'],
				'edition' => $idle['edition'],
				'folder'  => 'plugins/' . $idle['folder'],
			);
		}

		$keep = Plugin_Copies::keep();
		if ( 'paid' === $keep['edition'] && 'paid' !== $running['edition'] ) {
			$blockers['paid_copy_idle'] = sprintf(
				/* translators: 1: folder of the paid copy, 2: folder of the free copy that runs. */
				__( 'The paid version of GripMCP is installed in plugins/%1$s but not running: the free version in plugins/%2$s is active too and runs instead, so the paid plan\'s tools are off. A site administrator can deactivate the free version on the Plugins screen.', 'gripmcp' ),
				$keep['folder'],
				$running['folder']
			);
		}

		// Groups switched on in settings that this plan has tools for.
		$enabled_groups = array();
		foreach ( (array) $this->settings->get( 'enabled_groups', array() ) as $group ) {
			if ( Plans::allows( Plans::group_plan( (string) $group ) ) ) {
				$enabled_groups[] = $group;
			}
		}

		$user = wp_get_current_user();

		$report = array(
			'acting_as'           => array(
				'login' => $user->user_login,
				'roles' => array_values( $user->roles ),
			),
			'gripmcp'             => $copy,
			'plan'                => array(
				'name'       => Plans::label( Plans::current() ),
				'paid_plans' => __( 'GripMCP\'s paid plans, sold separately from this plugin, add more tools. A site administrator can compare them on the GripMCP screen in WordPress.', 'gripmcp' ),
			),
			// Each is true only when this plugin has a tool for it, the site
			// has its group switched on and the account's role allows it, so
			// the assistant never reads a "yes" it cannot act on.
			'permitted'           => array(
				'read_content'          => $this->settings->is_group_enabled( 'content' ) && $context->user_can( 'edit_posts' ),
				'write_content'         => $this->settings->is_group_enabled( 'content' ) && $context->user_can( 'publish_posts' ),
				'delete_content'        => $destructive_allowed && $this->settings->is_group_enabled( 'content' ) && $context->user_can( 'delete_posts' ),
				'deletes_need_approval' => $needs_approval,
				// Changing settings; reading them is read_settings.
				'manage_options'        => $this->settings->is_group_enabled( 'options' ) && Plans::tool_allowed( 'wp_options_set' ) && $context->user_can( 'manage_options' ),
				'read_settings'         => $this->settings->is_group_enabled( 'options' ) && $context->user_can( 'manage_options' ),
				'upload_media'          => $this->settings->is_group_enabled( 'media' ) && $context->user_can( 'upload_files' ),
				'run_abilities'         => $abilities_allowed,
				// Abilities that change something, not only the read-only
				// ones a plugin opened to MCP or REST clients.
				'run_write_abilities'   => $abilities_allowed && \GripMCP\Tools\Abilities\Ability_Access::all_open(),
				// On for the site, unless the app declared extensions and
				// left MCP Apps (panels) out of them when it connected.
				'progress_cards'        => \GripMCP\Protocol\Ui_Widgets::cards_for( $context ),
			),
			'client_shows_panels' => \GripMCP\Protocol\Ui_Widgets::client_supports_ui( $context ),
			// What this connection's app said when it connected: its name
			// and version and the names of what it declared (panels:
			// declared, not_declared or unknown), or not_recorded for an
			// app that has not connected since this was added.
			'client'              => \GripMCP\Protocol\Ui_Widgets::client( $context ) ?? 'not_recorded',
			// Switched on in settings and in this plan.
			'enabled_groups'      => $enabled_groups,
			'blockers'            => $blockers,
		);

		/**
		 * Filter wp_capabilities_check's report. The paid version adds its
		 * tools' permissions, why any of them is blocked, the switched-on
		 * groups its plan has no tools for, and what each plan above the
		 * site's adds.
		 *
		 * @param array<string, mixed> $report   The report; "blockers" is keyed by what each is about.
		 * @param Request_Context      $context  Who is asking.
		 * @param Settings             $settings GripMCP's settings.
		 * @param Package_Service      $packages The plugin's package checks, for the paid version's report.
		 * @param Tool_Registry        $registry The tools this site offers.
		 */
		$filtered = apply_filters( 'gripmcp/capabilities_report', $report, $context, $this->settings, $this->packages, $this->registry );
		$report   = is_array( $filtered ) ? $filtered : $report;

		$report['blockers'] = array_values( array_map( 'strval', (array) ( $report['blockers'] ?? array() ) ) );
		$count              = count( $report['blockers'] );

		return $this->data(
			$report,
			0 === $count
				? __( 'All operations are permitted for this connection.', 'gripmcp' )
				: sprintf(
					/* translators: %d: number of blockers. */
					_n( '%d restriction is in effect.', '%d restrictions are in effect.', $count, 'gripmcp' ),
					$count
				)
		);
	}
}
