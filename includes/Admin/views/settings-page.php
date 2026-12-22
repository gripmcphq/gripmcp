<?php
/**
 * Settings screen template.
 *
 * @var array  $settings  Current settings.
 * @var array  $tokens    Token metadata rows.
 * @var array  $logs      Recent log rows.
 * @var string $endpoint      MCP endpoint URL to advertise.
 * @var bool   $short_blocked Short URL wanted but unreachable (plain permalinks).
 * @var string $short_url     The short URL, whether or not it is reachable.
 * @var string $new_token Freshly created plaintext token (once) or false.
 * @var array  $connections Applications connected via OAuth.
 * @var array  $oauth_log   Recent OAuth event-log rows.
 * @var array  $support_blockers Settings or server faults that stop apps, keyed (Support_Report::blockers()).
 * @var string $support_subject  The support email's subject, before the description is added.
 * @var string $support_message  The support email around Support_Report::DESCRIPTION_SLOT, report included.
 * @var bool   $header_stripped  Apps' Authorization header does not reach WordPress.
 * @var string $header_state     One of the Support_Report::HEADER_* states.
 * @var array  $header_test      The browser's header test (Header_Check::browser_test()).
 * @var array  $approvals        Held calls the signed-in user can decide, newest first.
 * @var bool   $approvals_open   The site holds calls for approval, so the Approvals tab is shown.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// This template is included from Admin::render_page(), so every variable in it
// is local to that method rather than global.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

/*
 * Tool groups are split in two.
 *
 * The everyday groups are on by default and folded away behind a disclosure:
 * a site owner should not have to reason about a page of checkboxes to
 * connect an assistant, and deleting with any of them still follows the rule
 * further down. They remain individually switchable for anyone who wants
 * that.
 *
 * WooCommerce is surfaced on the main screen when the store is there, because
 * turning it on reaches a different system: orders, refunds and customers.
 */
// The site's plan. Each plan's tools are listed in Licensing\Plans.
$gripmcp_plan = \GripMCP\Licensing\Plans::current();

$core_groups = array(
	'site'      => array( __( 'Site', 'gripmcp' ), __( 'site info and content types', 'gripmcp' ) ),
	'content'   => array( __( 'Content', 'gripmcp' ), __( 'posts, pages, CRUD', 'gripmcp' ) ),
	'media'     => array( __( 'Media', 'gripmcp' ), __( 'browse, upload, insert, delete', 'gripmcp' ) ),
	'taxonomy'  => array( __( 'Taxonomy', 'gripmcp' ), __( 'categories, tags, assign terms', 'gripmcp' ) ),
	'comments'  => array( __( 'Comments', 'gripmcp' ), __( 'list, moderate, delete', 'gripmcp' ) ),
	'meta'      => array( __( 'Meta', 'gripmcp' ), __( 'post custom fields', 'gripmcp' ) ),
	'revisions' => array( __( 'Revisions', 'gripmcp' ), __( 'list and restore revisions', 'gripmcp' ) ),
	'menus'     => array( __( 'Menus', 'gripmcp' ), __( 'navigation menus', 'gripmcp' ) ),
	'users'     => array( __( 'Users', 'gripmcp' ), __( 'list users', 'gripmcp' ) ),
	'options'   => array( __( 'Options', 'gripmcp' ), __( 'read site settings', 'gripmcp' ) ),
	'health'    => array( __( 'Health', 'gripmcp' ), __( 'diagnostics, the debug log, cron, cache', 'gripmcp' ) ),
	'abilities' => array( __( 'Abilities', 'gripmcp' ), __( 'read-only actions plugins publish (WP 6.9+)', 'gripmcp' ) ),
);

/**
 * Filter the tool groups the screen lists: each group's name and a line on
 * what it holds, by group id, in the order shown. The paid version adds its
 * own groups and describes them for the site's plan.
 *
 * @param array<string, array{0:string, 1:string}> $core_groups Groups.
 * @param string                                   $plan        The site's plan.
 */
$core_groups = (array) apply_filters( 'gripmcp/settings_groups', $core_groups, $gripmcp_plan );

$enabled_groups = (array) ( $settings['enabled_groups'] ?? array() );
$present_groups = \GripMCP\Tools\Tool_Registry::plugin_groups();
$woo_active     = in_array( 'woocommerce', $present_groups, true );

$gripmcp_next_plan = \GripMCP\Licensing\Plans::next( $gripmcp_plan );
$upgrade_url       = \GripMCP\Licensing\Plans::upgrade_url();
$gripmcp_upgrade_external = 0 !== strpos( $upgrade_url, admin_url() );

// A plan's name as a link to the plans, for whatever this site's plan does
// not include.
$gripmcp_plan_chip = static function ( string $needed ) use ( $upgrade_url, $gripmcp_upgrade_external ): void {
	echo '<a class="gripmcp-chip gripmcp-chip-plan" href="' . esc_url( $upgrade_url ) . '"' . ( $gripmcp_upgrade_external ? ' target="_blank" rel="noopener noreferrer"' : '' ) . '>'
		. esc_html(
			sprintf(
				/* translators: %s: plan name, e.g. "Operator". */
				__( 'With %s', 'gripmcp' ),
				\GripMCP\Licensing\Plans::label( $needed )
			)
		)
		. '</a>';
};

// A group for a plugin the site does not run has no tools, so a checkbox for
// it would switch nothing. It is left off the screen, and because it is then
// not in $rendered_groups, saving carries its state over untouched: the tools
// arrive as they were set once the plugin is active.
$absent_labels = array();
foreach ( array_diff( \GripMCP\Tools\Tool_Registry::PLUGIN_GROUPS, $present_groups ) as $gripmcp_absent ) {
	if ( isset( $core_groups[ $gripmcp_absent ] ) ) {
		$absent_labels[] = $core_groups[ $gripmcp_absent ][0];
		unset( $core_groups[ $gripmcp_absent ] );
	} elseif ( 'woocommerce' === $gripmcp_absent && \GripMCP\Licensing\Plans::is_paid_version() ) {
		// The plugin from WordPress.org has no WooCommerce tools to list.
		$absent_labels[] = __( 'WooCommerce', 'gripmcp' );
	}
}

// A group whose tools come with a higher plan has no tools here either, so it
// shows the plan it comes with instead of a checkbox. Being left out of
// $rendered_groups, it keeps the state it had, and an upgrade brings it back
// as it was set.
$locked_groups = array();
foreach ( $core_groups as $gripmcp_slug => $gripmcp_group ) {
	$gripmcp_needed = \GripMCP\Licensing\Plans::group_plan( $gripmcp_slug );

	if ( ! \GripMCP\Licensing\Plans::includes( $gripmcp_plan, $gripmcp_needed ) ) {
		$locked_groups[ $gripmcp_slug ] = array( $gripmcp_group[0], $gripmcp_group[1], $gripmcp_needed );
		unset( $core_groups[ $gripmcp_slug ] );
	}
}
$woo_locked = $woo_active && ! \GripMCP\Licensing\Plans::includes( $gripmcp_plan, \GripMCP\Licensing\Plans::group_plan( 'woocommerce' ) );

$core_on     = count( array_intersect( array_keys( $core_groups ), $enabled_groups ) );
$core_total  = count( $core_groups );

// Named on the closed banner, so what is off is visible without opening it.
$core_off_labels = array();
foreach ( $core_groups as $gripmcp_slug => $gripmcp_group ) {
	if ( ! in_array( $gripmcp_slug, $enabled_groups, true ) ) {
		$core_off_labels[] = $gripmcp_group[0];
	}
}

// Every group this screen renders a control for. Posted alongside the choices
// so the save handler can leave groups it never showed — a premium add-on
// registering its own id, say — exactly as it found them.
$rendered_groups = array_keys( $core_groups );
if ( $woo_active && ! $woo_locked ) {
	$rendered_groups[] = 'woocommerce';
}

// Destructive actions are one three-way choice. Approval supersedes the
// blanket switch wherever the two are read, so it decides first.
if ( ! empty( $settings['require_approval'] ) ) {
	$destructive_mode = 'ask';
} elseif ( ! empty( $settings['allow_destructive'] ) ) {
	$destructive_mode = 'allow';
} else {
	$destructive_mode = 'off';
}

// Label, the line shown when it is selected, and that line's icon.
$destructive_choices = array(
	'off'   => array( __( 'Off', 'gripmcp' ), __( 'The assistant cannot run them.', 'gripmcp' ), 'dashicons-dismiss' ),
	'ask'   => array( __( 'Ask me first', 'gripmcp' ), __( 'Each one waits for your approval here in WordPress, on the Approvals tab. You see the exact action before it runs, and the assistant cannot approve it for you.', 'gripmcp' ), 'dashicons-shield' ),
	'allow' => array( __( 'Allow', 'gripmcp' ), __( 'They run straight away, without asking.', 'gripmcp' ), 'dashicons-controls-play' ),
);

// Roles that can be allowed to connect. Administrators always can, so they
// get no checkbox.
$connect_roles = wp_roles()->get_names();
$admin_role    = $connect_roles['administrator'] ?? 'Administrator';
unset( $connect_roles['administrator'] );
$allowed_roles = $this->settings->allowed_roles();

// Advanced switches for a plan this site is not on show the plan instead, and
// the save handler leaves their stored value alone, so they do not count here.
$advanced_open = array();
foreach ( \GripMCP\Licensing\Plans::SWITCH_PLANS as $gripmcp_switch_key => $gripmcp_needed ) {
	$advanced_open[ $gripmcp_switch_key ] = \GripMCP\Licensing\Plans::includes( $gripmcp_plan, $gripmcp_needed );
}

$advanced_on = ( $advanced_open['allow_file_writes'] && ! empty( $settings['allow_file_writes'] ) )
	|| ( $advanced_open['allow_package_management'] && ! empty( $settings['allow_package_management'] ) )
	|| ( $advanced_open['allow_rest_writes'] && ! empty( $settings['allow_rest_writes'] ) );

// Whether this site's plan has any of those switches. Without one, the
// screen names them only as what the paid plans add: it offers no switch
// for them and speaks of no rules for them.
$advanced_any = in_array( true, $advanced_open, true );

// Whether the rules card and the card under it hold no switch at all, as on
// Explorer: then their rows keep no switch's place, which would only leave a
// blank column down the left.
$rules_switchless = ! $advanced_any && ! ( $woo_active && ! $woo_locked );

// What the screen says about the rules for the assistant, and the card of
// switches under them. This plugin has no such switches, so the card is left
// out; the paid version fills it in for the site's plan. Each row of that card
// is an id, a setting, the switch's title and description, then the title and
// the line naming what the plan with it adds.
$gripmcp_text = array(
	'rules'          => __( 'Deleting things has its own rule below.', 'gripmcp' ),
	'groups_rules'   => __( 'Inside the groups that are on, deleting still follows the rule below.', 'gripmcp' ),
	'destructive'    => __( 'Deleting content, media, comments, categories or tags, replacing a menu\'s items, and removing an Elementor page\'s layout or settings.', 'gripmcp' ),
	'advanced_title' => '',
	'advanced_text'  => '',
	'advanced_rows'  => array(),
	'advanced_note'  => '',
);

/**
 * Filter what the settings screen says about the rules for the assistant
 * and the card of switches under them, as above.
 *
 * @param array<string, mixed> $text          Texts, and that card's rows.
 * @param array<string, bool>  $advanced_open Each switch's setting, and whether this site's plan has it.
 */
$gripmcp_text = (array) apply_filters( 'gripmcp/settings_screen_text', $gripmcp_text, $advanced_open );

/*
 * Switches most sites never need are kept out of the way. Each shows in its
 * place while this site has it off, so a choice made before stays visible and
 * can be undone; once it is back on, it moves to More settings. Require HTTPS also shows wherever the
 * site is not served over HTTPS, the one place it changes anything. A shown
 * switch posts a rendered_switches[] marker, and the save handler writes only
 * the ones that were shown.
 */
$show_https_switch = ! is_ssl() || empty( $settings['require_https'] );
$show_dcr_switch   = empty( $settings['oauth_allow_dcr'] );
$show_cards_switch = empty( $settings['enable_progress_cards'] );

/**
 * Filter the on-by-default switches that come with the site's plan, each as
 * setting => array( element id, icon, title, its line in More settings, its
 * line while it is off ). The paid version adds its own; the plugin from
 * WordPress.org has none.
 *
 * @param array<string, array<int, string>> $plan_switches Switches.
 */
$plan_switches = array();
foreach ( (array) apply_filters( 'gripmcp/plan_switches', array() ) as $gripmcp_key => $gripmcp_switch ) {
	if ( is_string( $gripmcp_key ) && is_array( $gripmcp_switch ) && 5 === count( $gripmcp_switch ) ) {
		$plan_switches[ $gripmcp_key ] = array_values( array_map( 'strval', $gripmcp_switch ) );
	}
}

// Once on, the registration switch and the plan's switches move into a closed
// "More settings" section at the end of the Permissions tab rather than
// leaving the screen, so an owner can still turn them off (new app
// registrations above all) without code. Each switch is shown in exactly one place, with its
// marker. Progress cards have no switch once on: they go only to apps that
// declare they can show them, so they cost nothing elsewhere, and the
// gripmcp/progress_cards filter turns them off. A site that turned them off
// keeps the switch above until it turns them back on.
$more_switches = array();
if ( ! $show_dcr_switch ) {
	$more_switches['oauth_allow_dcr'] = array( 'dashicons-admin-network', __( 'Let new apps register', 'gripmcp' ), __( 'One-click connect needs this: each app registers here before it asks you to approve it, and again whenever it reconnects. Turn it off to stop new apps connecting; apps connected now keep working until they next reconnect.', 'gripmcp' ) );
}
foreach ( $plan_switches as $gripmcp_key => $gripmcp_switch ) {
	if ( ! empty( $settings[ $gripmcp_key ] ) ) {
		$more_switches[ $gripmcp_key ] = array( $gripmcp_switch[1], $gripmcp_switch[2], $gripmcp_switch[3] );
	}
}
$off_switches = array_diff_key( $plan_switches, $more_switches );

// Connections an app replaced by connecting again are listed under Access,
// since their tokens still work until they expire, but they are not apps that
// are connected now.
$connections_count = count(
	array_filter(
		(array) $connections,
		static function ( $connection ): bool {
			return empty( $connection['replaced_at'] );
		}
	)
);

// Token times are stored in UTC; show them in the site's own date format.
$gripmcp_when = static function ( string $utc ): string {
	$time = '' === $utc ? false : strtotime( $utc . ' UTC' );

	return false === $time ? $utc : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
};
$endpoint_live     = ! empty( $settings['enabled'] );

// With no group enabled the endpoint still authenticates and still answers —
// it simply advertises an empty tool list. A connector shows that as a healthy
// connection with nothing in it, which reads as a broken plugin rather than as
// a setting on this screen, so the state is called out wherever it is visible.
$no_groups_on = empty( $enabled_groups );
?>
<div class="wrap gripmcp-wrap">
	<h1 class="screen-reader-text"><?php esc_html_e( 'GripMCP', 'gripmcp' ); ?></h1>

	<div class="gripmcp-header">
		<div class="gripmcp-header-rail"></div>
		<div class="gripmcp-header-body">
			<img class="gripmcp-header-mark" src="<?php echo esc_url( GRIPMCP_URL . 'assets/img/gripmcp-icon.svg' ); ?>" alt="" width="34" height="34" />
			<div>
				<p class="gripmcp-header-name">
					<?php esc_html_e( 'GripMCP', 'gripmcp' ); ?>
					<a class="gripmcp-chip gripmcp-plan-chip gripmcp-tab-link" href="#gripmcp-plan" data-tab="gripmcp-tab-setup"><?php echo esc_html( \GripMCP\Licensing\Plans::label( $gripmcp_plan ) ); ?></a>
				</p>
				<p class="gripmcp-header-tag"><?php esc_html_e( 'WordPress, connected to your assistant', 'gripmcp' ); ?></p>
			</div>
			<span class="gripmcp-header-spacer"></span>
			<div class="gripmcp-header-state">
				<?php
				// "Endpoint live" on its own is true but misleading when nothing
				// is exposed, and this is the one line that is on screen whichever
				// tab the person is looking at.
				if ( ! $endpoint_live ) {
					$gripmcp_state = __( 'Endpoint off', 'gripmcp' );
				} elseif ( $no_groups_on ) {
					$gripmcp_state = __( 'Live — no tools', 'gripmcp' );
				} else {
					$gripmcp_state = __( 'Endpoint live', 'gripmcp' );
				}
				?>
				<strong id="gripmcp-master-state"><?php echo esc_html( $gripmcp_state ); ?></strong>
				<span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of connected applications. */
							_n( '%d app connected', '%d apps connected', $connections_count, 'gripmcp' ),
							$connections_count
						)
					);
					?>
				</span>
			</div>
			<input
				type="checkbox"
				class="gripmcp-switch"
				id="gripmcp-master"
				form="gripmcp-endpoint-form"
				name="enabled"
				value="1"
				aria-label="<?php esc_attr_e( 'Endpoint on or off. Saves as soon as you change it.', 'gripmcp' ); ?>"
				title="<?php esc_attr_e( 'Saves as soon as you change it', 'gripmcp' ); ?>"
				data-turning-on="<?php esc_attr_e( 'Turning on…', 'gripmcp' ); ?>"
				data-turning-off="<?php esc_attr_e( 'Turning off…', 'gripmcp' ); ?>"
				data-unsaved-confirm="<?php esc_attr_e( 'You have changes on this screen that are not saved. Turning the endpoint on or off reloads the page, and those changes will be lost. Continue?', 'gripmcp' ); ?>"
				<?php checked( $endpoint_live ); ?>
			/>
		</div>
	</div>

	<?php
	// The endpoint switch saves on its own, so it has its own form: posting the
	// settings form would save every unsaved change on the screen with it.
	?>
	<?php
	// The Authorization header test, run by the script after the page has
	// loaded. When its answer changes whether the header warnings apply, the
	// page reloads once so they, the report and the email all agree.
	?>
	<?php if ( $header_test['run'] ) : ?>
		<span
			id="gripmcp-header-test"
			hidden
			data-url="<?php echo esc_url( $header_test['url'] ); ?>"
			data-id="<?php echo esc_attr( $header_test['id'] ); ?>"
			data-header="<?php echo esc_attr( $header_test['header'] ); ?>"
			data-stripped="<?php echo $header_stripped ? '1' : '0'; ?>"
		></span>
	<?php endif; ?>

	<form id="gripmcp-endpoint-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'gripmcp_toggle_endpoint' ); ?>
		<input type="hidden" name="action" value="gripmcp_toggle_endpoint" />
		<noscript><p><button type="submit" class="button"><?php esc_html_e( 'Save endpoint switch', 'gripmcp' ); ?></button></p></noscript>
	</form>

	<?php if ( isset( $notice['updated'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'gripmcp' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $notice['groups_empty'] ) ) : ?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'Every tool group is now switched off.', 'gripmcp' ); ?></strong>
				<?php esc_html_e( 'Assistants can still connect, but they will see no tools at all. Turn on the groups you want under Permissions → Choose tool groups, then reconnect the assistant.', 'gripmcp' ); ?>
			</p>
		</div>
	<?php endif; ?>
	<?php if ( isset( $notice['token_revoked'] ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Token revoked.', 'gripmcp' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $notice['token_error'] ) && 'role' === $notice['token_error'] ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The token could not be created: that user\'s role is not allowed to connect. Allow the role under Permissions → Who can connect first.', 'gripmcp' ); ?></p></div>
	<?php elseif ( isset( $notice['token_error'] ) ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The token could not be created. You can only create tokens for yourself or for a user you are allowed to edit.', 'gripmcp' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $notice['oauth_revoked'] ) ) : ?>
		<div class="notice notice-success is-dismissible">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of tokens revoked. */
						__( 'Access revoked. %d tokens invalidated.', 'gripmcp' ),
						(int) $notice['oauth_revoked']
					)
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php
	/*
	 * Held calls waiting for this person are listed on the Approvals tab.
	 * Above the tabs there is only this one line, whatever their number, so
	 * nothing else on the screen is pushed down or hidden; its button opens
	 * that tab. The script hides it while the Approvals tab is open.
	 */
	?>
	<?php if ( ! empty( $approvals ) ) : ?>
		<div class="gripmcp-approvals-notice" id="gripmcp-approvals-notice">
			<span class="gripmcp-approvals-mark" aria-hidden="true"><span class="dashicons dashicons-shield"></span></span>
			<p class="gripmcp-approvals-notice-text">
				<strong>
					<?php
					echo esc_html( \GripMCP\Transport\Approval_Endpoint::waiting_notice( count( $approvals ) ) );
					?>
				</strong>
				<span><?php esc_html_e( 'Nothing changes on the site until someone approves.', 'gripmcp' ); ?></span>
			</p>
			<a href="#gripmcp-panel-approvals" class="gripmcp-button-brand gripmcp-tab-link gripmcp-approvals-notice-button" data-tab="gripmcp-tab-approvals">
				<?php esc_html_e( 'Review', 'gripmcp' ); ?>
				<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
			</a>
		</div>
	<?php endif; ?>

	<div class="gripmcp-tabs" role="tablist" aria-label="<?php esc_attr_e( 'GripMCP sections', 'gripmcp' ); ?>">
		<button type="button" class="gripmcp-tab" role="tab" id="gripmcp-tab-setup" aria-controls="gripmcp-panel-setup" aria-selected="true"><?php esc_html_e( 'Setup', 'gripmcp' ); ?></button>
		<button type="button" class="gripmcp-tab" role="tab" id="gripmcp-tab-permissions" aria-controls="gripmcp-panel-permissions" aria-selected="false"><?php esc_html_e( 'Permissions', 'gripmcp' ); ?></button>
		<button type="button" class="gripmcp-tab" role="tab" id="gripmcp-tab-access" aria-controls="gripmcp-panel-access" aria-selected="false"><?php esc_html_e( 'Access', 'gripmcp' ); ?></button>
		<button type="button" class="gripmcp-tab" role="tab" id="gripmcp-tab-activity" aria-controls="gripmcp-panel-activity" aria-selected="false"><?php esc_html_e( 'Activity', 'gripmcp' ); ?></button>
		<?php if ( $approvals_open ) : ?>
			<button type="button" class="gripmcp-tab gripmcp-tab-with-count" role="tab" id="gripmcp-tab-approvals" aria-controls="gripmcp-panel-approvals" aria-selected="false">
				<?php esc_html_e( 'Approvals', 'gripmcp' ); ?>
				<?php if ( ! empty( $approvals ) ) : ?>
					<span class="gripmcp-tab-count">
						<span aria-hidden="true"><?php echo esc_html( number_format_i18n( count( $approvals ) ) ); ?></span>
						<span class="screen-reader-text">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of actions waiting for approval. */
									_n( '%d waiting', '%d waiting', count( $approvals ), 'gripmcp' ),
									count( $approvals )
								)
							);
							?>
						</span>
					</span>
				<?php endif; ?>
			</button>
		<?php endif; ?>
	</div>

	<form id="gripmcp-settings-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'gripmcp_save_settings' ); ?>
		<input type="hidden" name="action" value="gripmcp_save_settings" />
		<?php foreach ( $rendered_groups as $gripmcp_rendered_group ) : ?>
			<input type="hidden" name="rendered_groups[]" value="<?php echo esc_attr( $gripmcp_rendered_group ); ?>" />
		<?php endforeach; ?>

		<!-- ------------------------------------------------------- Setup -->
		<div class="gripmcp-panel" id="gripmcp-panel-setup" role="tabpanel" aria-labelledby="gripmcp-tab-setup">

			<div class="gripmcp-card gripmcp-card-pad">
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'Endpoint', 'gripmcp' ); ?></p>
				<p class="gripmcp-sub gripmcp-endpoint-lede"><?php esc_html_e( 'Paste this address into your assistant to connect it to this site.', 'gripmcp' ); ?></p>
				<?php
				// The URL is plain selectable text and the button next to it does
				// the copying. Making the URL itself the button, as this did
				// before, meant a click that was meant to select text copied
				// instead — and the icon on the right, which is what people
				// actually aimed at, did nothing at all.
				?>
				<div class="gripmcp-endpoint">
					<code class="gripmcp-endpoint-url" id="gripmcp-endpoint-url"><?php echo esc_html( $endpoint ); ?></code>
					<button
						type="button"
						class="gripmcp-copy-button"
						data-copy-target="gripmcp-endpoint-url"
						data-copied-label="<?php esc_attr_e( 'Copied', 'gripmcp' ); ?>"
						data-failed-label="<?php esc_attr_e( 'Press Ctrl+C', 'gripmcp' ); ?>"
					>
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
						<span class="gripmcp-copy-button-label"><?php esc_html_e( 'Copy', 'gripmcp' ); ?></span>
					</button>
				</div>
				<?php // Sighted users get the label swap on the button; this announces it. ?>
				<p class="gripmcp-copy-status screen-reader-text" role="status" aria-live="polite"></p>
				<?php if ( $short_blocked ) : ?>
					<p class="gripmcp-inline-warning" style="margin-top:10px">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<?php
							printf(
								/* translators: 1: short endpoint URL, 2: Settings > Permalinks screen URL. */
								esc_html__( 'The shorter address %1$s needs pretty permalinks, which are switched off on this site. Turn them on under Settings → Permalinks (%2$s) and this screen will show the short URL instead.', 'gripmcp' ),
								'<code>' . esc_html( $short_url ) . '</code>',
								'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'open', 'gripmcp' ) . '</a>'
							);
							?>
						</span>
					</p>
				<?php endif; ?>
				<?php if ( ! is_ssl() ) : ?>
					<p class="gripmcp-inline-warning" style="margin-top:10px">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php if ( ! empty( $settings['require_https'] ) ) : ?>
							<span><?php esc_html_e( 'This site is not served over HTTPS, and Require HTTPS (below) is on, so the endpoint refuses connections that arrive over plain HTTP. Set up HTTPS before connecting real assistants. Turn Require HTTPS off only on a test site: tokens sent over plain HTTP can be intercepted.', 'gripmcp' ); ?></span>
						<?php else : ?>
							<span><?php esc_html_e( 'This site is not served over HTTPS. Tokens sent over plain HTTP can be intercepted. Enable HTTPS before connecting real assistants.', 'gripmcp' ); ?></span>
						<?php endif; ?>
					</p>
				<?php else : ?>
					<p class="gripmcp-sub">
						<span class="dashicons dashicons-lock gripmcp-row-icon" aria-hidden="true"></span>
						<?php esc_html_e( 'Served over HTTPS.', 'gripmcp' ); ?>
					</p>
				<?php endif; ?>
				<?php
				// The fix is on the Activity tab, but the problem stops every app,
				// so it is pointed to from here, where people connect.
				?>
				<?php if ( $header_stripped ) : ?>
					<p class="gripmcp-inline-warning" style="margin:10px 0 0">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<?php
							if ( \GripMCP\Admin\Support_Report::HEADER_STRIPPED === $header_state ) {
								esc_html_e( 'Your server removes the Authorization header before WordPress sees it, so apps are refused however good their token.', 'gripmcp' );
							} else {
								esc_html_e( 'Your server probably removes the Authorization header: an app was given a token, but its requests arrive without it.', 'gripmcp' );
							}
							?>
							<a href="#gripmcp-panel-activity" class="gripmcp-tab-link" data-tab="gripmcp-tab-activity"><?php esc_html_e( 'See the fix on the Activity tab', 'gripmcp' ); ?></a>
						</span>
					</p>
				<?php endif; ?>
				<?php if ( $no_groups_on ) : ?>
					<p class="gripmcp-inline-warning" style="margin:10px 0 0">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<?php esc_html_e( 'Every tool group is off, so a connected assistant will find nothing it can do. Switch on the groups you want under Permissions → Choose tool groups, then reconnect the assistant.', 'gripmcp' ); ?>
						</span>
					</p>
				<?php endif; ?>
			</div>

			<div class="gripmcp-card">
				<div class="gripmcp-row">
					<input type="checkbox" class="gripmcp-switch" id="gripmcp-oauth" name="oauth_enabled" value="1" <?php checked( ! empty( $settings['oauth_enabled'] ) ); ?> />
					<div class="gripmcp-row-body">
						<label class="gripmcp-row-title" for="gripmcp-oauth"><?php esc_html_e( 'One-click connect (OAuth)', 'gripmcp' ); ?></label>
						<p class="gripmcp-sub"><?php esc_html_e( 'The easy way to connect: in Claude, choose Add custom connector and paste the address above, then sign in to WordPress and click Approve. No token to copy. The assistant can do only what your account can do. Turn this off to allow connections with an access token only.', 'gripmcp' ); ?></p>
						<?php if ( isset( $support_blockers['no_sign_in'] ) ) : ?>
							<p class="gripmcp-inline-warning" style="margin:10px 0 0">
								<span class="dashicons dashicons-warning" aria-hidden="true"></span>
								<span>
									<?php
									printf(
										/* translators: %s: link to the Access tab, "create a token on the Access tab". */
										esc_html__( 'This is off and there are no access tokens, so no app can sign in. Turn it on, or %s.', 'gripmcp' ),
										'<a href="#gripmcp-panel-access" class="gripmcp-tab-link" data-tab="gripmcp-tab-access">' . esc_html__( 'create a token on the Access tab', 'gripmcp' ) . '</a>'
									);
									?>
								</span>
							</p>
						<?php endif; ?>
						<?php if ( isset( $support_blockers['subfolder'] ) ) : ?>
							<p class="gripmcp-inline-warning" style="margin:10px 0 0">
								<span class="dashicons dashicons-warning" aria-hidden="true"></span>
								<span>
									<?php
									printf(
										/* translators: 1: the folder WordPress is installed in, such as /blog/; 2: link to the Access tab, "create one on the Access tab". */
										esc_html__( 'WordPress is installed in a subfolder (%1$s), and one-click connect needs the site at the root of its domain, so apps cannot connect this way. Connect with an access token instead: %2$s.', 'gripmcp' ),
										'<code>' . esc_html( '/' . \GripMCP\Admin\Support_Report::subfolder() . '/' ) . '</code>',
										'<a href="#gripmcp-panel-access" class="gripmcp-tab-link" data-tab="gripmcp-tab-access">' . esc_html__( 'create one on the Access tab', 'gripmcp' ) . '</a>'
									);
									?>
								</span>
							</p>
						<?php endif; ?>
					</div>
				</div>
				<?php if ( $show_dcr_switch ) : ?>
					<div class="gripmcp-row">
						<input type="hidden" name="rendered_switches[]" value="oauth_allow_dcr" />
						<input type="checkbox" class="gripmcp-switch" id="gripmcp-dcr" name="oauth_allow_dcr" value="1" <?php checked( ! empty( $settings['oauth_allow_dcr'] ) ); ?> />
						<div class="gripmcp-row-body">
							<label class="gripmcp-row-title" for="gripmcp-dcr"><?php esc_html_e( 'Let new apps register', 'gripmcp' ); ?></label>
							<p class="gripmcp-sub"><?php esc_html_e( 'One-click connect needs this: each app registers here before it asks you to approve it, and again whenever it reconnects. It is off on this site, so apps that are not connected now cannot connect. Once it is on, it moves to More settings on the Permissions tab.', 'gripmcp' ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( $show_https_switch ) : ?>
					<div class="gripmcp-row">
						<input type="hidden" name="rendered_switches[]" value="require_https" />
						<input type="checkbox" class="gripmcp-switch" id="gripmcp-https" name="require_https" value="1" <?php checked( ! empty( $settings['require_https'] ) ); ?> />
						<div class="gripmcp-row-body">
							<label class="gripmcp-row-title" for="gripmcp-https"><?php esc_html_e( 'Require HTTPS', 'gripmcp' ); ?></label>
							<?php if ( is_ssl() ) : ?>
								<p class="gripmcp-sub"><?php esc_html_e( 'Recommended. Refuses connections over plain HTTP. It is off on this site; once it is on, this switch is no longer shown, since the site uses HTTPS.', 'gripmcp' ); ?></p>
							<?php else : ?>
								<p class="gripmcp-sub"><?php esc_html_e( 'Refuses connections over plain HTTP, except from this server itself. While it is on, assistants cannot connect until the site uses HTTPS. Turn it off only on a test site.', 'gripmcp' ); ?></p>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<div class="gripmcp-actions">
				<p class="gripmcp-sub gripmcp-save-note" data-dirty-label="<?php esc_attr_e( 'You have unsaved changes.', 'gripmcp' ); ?>"><?php esc_html_e( 'Saved changes apply to every connected assistant right away.', 'gripmcp' ); ?></p>
				<button type="submit" class="gripmcp-button-brand"><?php esc_html_e( 'Save changes', 'gripmcp' ); ?></button>
			</div>

			<div class="gripmcp-card gripmcp-card-pad">
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'Connect with an access token', 'gripmcp' ); ?></p>
				<p class="gripmcp-sub" style="margin-bottom:10px">
					<?php esc_html_e( 'Only for apps you set up with a command or a config file, such as Claude Code. Claude on the web, desktop and phone uses one-click connect above and needs no token.', 'gripmcp' ); ?>
					<a href="#gripmcp-panel-access" class="gripmcp-tab-link" data-tab="gripmcp-tab-access"><?php esc_html_e( 'Create a token on the Access tab', 'gripmcp' ); ?></a>,
					<?php esc_html_e( 'then put it in place of YOUR_TOKEN:', 'gripmcp' ); ?>
				</p>
				<p class="gripmcp-sub" style="margin:0 0 4px"><strong><?php esc_html_e( 'Claude Code', 'gripmcp' ); ?></strong></p>
<pre class="gripmcp-pre gripmcp-pre-wrap">claude mcp add --transport http wordpress <?php echo esc_html( $endpoint ); ?> --header "Authorization: Bearer YOUR_TOKEN"</pre>
				<p class="gripmcp-sub" style="margin:10px 0 4px"><strong><?php esc_html_e( 'Apps with an mcpServers config file', 'gripmcp' ); ?></strong></p>
<pre class="gripmcp-pre">{
  "mcpServers": {
    "wordpress": {
      "type": "http",
      "url": "<?php echo esc_html( $endpoint ); ?>",
      "headers": {
        "Authorization": "Bearer YOUR_TOKEN"
      }
    }
  }
}</pre>
				<p class="gripmcp-sub"><?php esc_html_e( 'A WordPress username with an Application Password works too, as HTTP Basic auth.', 'gripmcp' ); ?></p>
			</div>

			<?php
			// The plan, what the next one adds, and where to upgrade. Only
			// links here: this card is inside the settings form.
			$gripmcp_paid         = \GripMCP\Licensing\Plans::EXPLORER !== $gripmcp_plan;
			$gripmcp_account_url  = \GripMCP\Licensing\Plans::account_url();
			$gripmcp_unknown_plan = class_exists( \GripMCP\Premium\License::class ) ? \GripMCP\Premium\License::unknown_plan() : '';
			$gripmcp_trial        = class_exists( \GripMCP\Premium\License::class ) && \GripMCP\Premium\License::on_trial();
			?>
			<div class="gripmcp-card gripmcp-card-pad gripmcp-plan-card" id="gripmcp-plan">
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'Your plan', 'gripmcp' ); ?></p>
				<div class="gripmcp-plan-head">
					<span class="gripmcp-plan-name">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plan name, e.g. "Explorer". */
								__( 'GripMCP %s', 'gripmcp' ),
								\GripMCP\Licensing\Plans::label( $gripmcp_plan )
							)
						);
						?>
					</span>
					<?php
					if ( $gripmcp_trial ) {
						$gripmcp_plan_state = __( 'Trial', 'gripmcp' );
					} elseif ( $gripmcp_paid ) {
						$gripmcp_plan_state = __( 'Licence active', 'gripmcp' );
					} else {
						$gripmcp_plan_state = __( 'Free', 'gripmcp' );
					}
					?>
					<span class="gripmcp-chip<?php echo $gripmcp_paid ? ' gripmcp-chip-ok' : ''; ?>"><?php echo esc_html( $gripmcp_plan_state ); ?></span>
				</div>
				<p class="gripmcp-sub" style="margin:6px 0 0">
					<?php
					$gripmcp_log_days = \GripMCP\Support\Logger::retention_days();
					echo esc_html(
						$gripmcp_paid
							? sprintf(
								/* translators: %d: number of days. */
								_n( 'Everything in the plans up to this one, unlimited access tokens, and an activity log kept for %d day.', 'Everything in the plans up to this one, unlimited access tokens, and an activity log kept for %d days.', $gripmcp_log_days, 'gripmcp' ),
								$gripmcp_log_days
							)
							: sprintf(
								/* translators: %d: number of days. */
								_n( 'The free plan. The activity log is kept for %d day.', 'The free plan. The activity log is kept for %d days.', $gripmcp_log_days, 'gripmcp' ),
								$gripmcp_log_days
							)
					);
					?>
				</p>
				<?php if ( ! $gripmcp_paid ) : ?>
					<ul class="gripmcp-plan-list">
						<?php foreach ( \GripMCP\Licensing\Plans::highlights( \GripMCP\Licensing\Plans::EXPLORER ) as $gripmcp_line ) : ?>
							<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php echo esc_html( $gripmcp_line ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php if ( '' !== $gripmcp_unknown_plan ) : ?>
					<p class="gripmcp-inline-warning" style="margin:10px 0 0">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: the plan's name in Freemius. */
									__( 'This site\'s licence is active, but its plan is named "%s" in Freemius, which is not one of GripMCP\'s plans, so the site has the Explorer tools only. The plan names in Freemius must be creator, operator and fleet.', 'gripmcp' ),
									$gripmcp_unknown_plan
								)
							);
							?>
						</span>
					</p>
				<?php elseif ( '' !== \GripMCP\Admin\Freemius_Screens::free_copy_licence() ) : ?>
					<?php \GripMCP\Admin\Freemius_Screens::free_copy_notice( \GripMCP\Admin\Freemius_Screens::free_copy_licence(), false ); ?>
				<?php elseif ( \GripMCP\Licensing\Plans::is_paid_version() && ! function_exists( 'gripmcp_fs' ) ) : ?>
					<p class="gripmcp-inline-warning" style="margin:10px 0 0">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span><?php esc_html_e( 'This copy of GripMCP has the paid tools but not the Freemius SDK that reads its licence (vendor/freemius), so it runs as Explorer. Download it again from your GripMCP account.', 'gripmcp' ); ?></span>
					</p>
				<?php endif; ?>

				<?php $gripmcp_next_lines = null === $gripmcp_next_plan ? array() : \GripMCP\Licensing\Plans::highlights( $gripmcp_next_plan ); ?>
				<?php if ( null !== $gripmcp_next_plan && empty( $gripmcp_next_lines ) ) : ?>
					<?php // The plugin from WordPress.org names no paid tools: one line, and the plans are compared on the Upgrade page. ?>
					<p class="gripmcp-sub" style="margin:14px 0 4px"><?php esc_html_e( 'GripMCP\'s paid plans add more tools for developers, agencies and stores.', 'gripmcp' ); ?></p>
				<?php elseif ( null !== $gripmcp_next_plan ) : ?>
					<p class="gripmcp-row-title" style="margin:14px 0 4px">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plan name, e.g. "Creator". */
								__( '%s adds', 'gripmcp' ),
								\GripMCP\Licensing\Plans::label( $gripmcp_next_plan )
							)
						);
						?>
					</p>
					<ul class="gripmcp-plan-list">
						<?php foreach ( $gripmcp_next_lines as $gripmcp_line ) : ?>
							<li><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php echo esc_html( $gripmcp_line ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<p class="gripmcp-plan-actions">
					<?php if ( null !== $gripmcp_next_plan ) : ?>
						<a class="gripmcp-button-brand" href="<?php echo esc_url( $upgrade_url ); ?>"<?php echo $gripmcp_upgrade_external ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php esc_html_e( 'Compare plans and upgrade', 'gripmcp' ); ?></a>
					<?php endif; ?>
					<?php if ( $gripmcp_paid && '' !== $gripmcp_account_url ) : ?>
						<a class="gripmcp-button-quiet" href="<?php echo esc_url( $gripmcp_account_url ); ?>"><?php esc_html_e( 'Licence and billing', 'gripmcp' ); ?></a>
					<?php endif; ?>
				</p>
				<?php if ( $gripmcp_paid || \GripMCP\Licensing\Plans::is_paid_version() ) : ?>
					<p class="gripmcp-sub" style="margin:8px 0 0"><?php esc_html_e( 'After the plan changes, reconnect GripMCP in your AI apps so they load the tools it adds.', 'gripmcp' ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<!-- ------------------------------------------------- Permissions -->
		<div class="gripmcp-panel" id="gripmcp-panel-permissions" role="tabpanel" aria-labelledby="gripmcp-tab-permissions" hidden>

			<div class="gripmcp-banner">
				<span class="dashicons dashicons-shield" aria-hidden="true"></span>
				<div class="gripmcp-row-body">
					<span class="gripmcp-row-title"><?php esc_html_e( 'What the assistant can work on', 'gripmcp' ); ?></span>
					<?php if ( $no_groups_on ) : ?>
						<p class="gripmcp-sub"><strong><?php esc_html_e( 'Nothing is switched on, so a connected assistant can do nothing.', 'gripmcp' ); ?></strong> <?php esc_html_e( 'Click Choose tool groups and switch on the ones you want.', 'gripmcp' ); ?></p>
					<?php else : ?>
						<p class="gripmcp-sub">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: number of tool groups switched on, 2: total tool groups. */
									_n( '%1$d of %2$d tool group is on.', '%1$d of %2$d tool groups are on.', $core_on, 'gripmcp' ),
									$core_on,
									$core_total
								)
								. ' ' . __( 'A tool group is one area of your site, such as posts, media or comments.', 'gripmcp' )
								. ' ' . (string) ( $gripmcp_text['rules'] ?? '' )
							);
							?>
						</p>
						<?php if ( ! empty( $core_off_labels ) ) : ?>
							<p class="gripmcp-off-groups">
								<span class="gripmcp-off-groups-label"><?php esc_html_e( 'Off:', 'gripmcp' ); ?></span>
								<?php foreach ( $core_off_labels as $gripmcp_off_label ) : ?>
									<span class="gripmcp-chip gripmcp-chip-muted"><?php echo esc_html( $gripmcp_off_label ); ?></span>
								<?php endforeach; ?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
				<button
					type="button"
					class="gripmcp-toggle-button"
					id="gripmcp-groups-toggle"
					aria-expanded="false"
					aria-controls="gripmcp-groups"
					data-open-label="<?php esc_attr_e( 'Hide tool groups', 'gripmcp' ); ?>"
					data-closed-label="<?php esc_attr_e( 'Choose tool groups', 'gripmcp' ); ?>"
				>
					<span class="gripmcp-toggle-label"><?php esc_html_e( 'Choose tool groups', 'gripmcp' ); ?></span>
					<span class="dashicons dashicons-arrow-down-alt2 gripmcp-disclosure-icon" aria-hidden="true"></span>
				</button>
			</div>

			<div class="gripmcp-card gripmcp-card-pad" id="gripmcp-groups" hidden>
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'Tool groups', 'gripmcp' ); ?></p>
				<?php
				// Spelled out because it is genuinely easy to read these as a way
				// of tidying this screen. They are not: they decide what a
				// connected assistant can see at all.
				?>
				<p class="gripmcp-sub" style="margin:0 0 12px"><?php echo esc_html( __( 'Untick a group to hide it from the assistant completely: it will not see those tools or be able to use them. This changes what the assistant can do, not just this screen.', 'gripmcp' ) . ' ' . (string) ( $gripmcp_text['groups_rules'] ?? '' ) ); ?></p>
				<div class="gripmcp-groups-grid">
					<?php foreach ( $core_groups as $slug => $group ) : ?>
						<label>
							<input type="checkbox" name="enabled_groups[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $enabled_groups, true ) ); ?> />
							<span><strong><?php echo esc_html( $group[0] ); ?></strong> — <?php echo esc_html( $group[1] ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php if ( ! empty( $locked_groups ) ) : ?>
					<?php
					// What a higher plan adds, each with the plan it comes with: a
					// list, not a row of disabled checkboxes, since none of these
					// is something this site can switch on.
					?>
					<p class="gripmcp-sub" style="margin:14px 0 8px"><?php echo esc_html( \GripMCP\Licensing\Plans::EXPLORER === $gripmcp_plan ? __( 'GripMCP\'s paid plans add:', 'gripmcp' ) : __( 'Higher plans add:', 'gripmcp' ) ); ?></p>
					<div class="gripmcp-groups-grid gripmcp-groups-paid">
						<?php foreach ( $locked_groups as $gripmcp_locked ) : ?>
							<span class="gripmcp-paid-group">
								<span class="gripmcp-paid-group-text"><strong><?php echo esc_html( $gripmcp_locked[0] ); ?></strong> — <?php echo esc_html( $gripmcp_locked[1] ); ?></span>
								<?php $gripmcp_plan_chip( $gripmcp_locked[2] ); ?>
							</span>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $absent_labels ) ) : ?>
					<p class="gripmcp-sub" style="margin:0 0 4px">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: list of tool groups, e.g. "Elementor, Page builders, and Abilities". */
								__( 'Not listed: %s, which this site does not have. Each appears here once it does.', 'gripmcp' ),
								wp_sprintf( '%l', $absent_labels )
							)
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<p class="gripmcp-section-label"><?php esc_html_e( 'Rules for the assistant', 'gripmcp' ); ?></p>

			<div class="gripmcp-card<?php echo $rules_switchless ? ' gripmcp-no-switches' : ''; ?>">
				<?php if ( $woo_active && $woo_locked ) : ?>
					<div class="gripmcp-row">
						<span class="gripmcp-switch-gap" aria-hidden="true"></span>
						<div class="gripmcp-row-body">
							<span class="gripmcp-row-title">
								<span class="dashicons dashicons-cart gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'WooCommerce', 'gripmcp' ); ?>
								<?php $gripmcp_plan_chip( \GripMCP\Licensing\Plans::group_plan( 'woocommerce' ) ); ?>
							</span>
							<p class="gripmcp-sub"><?php esc_html_e( 'Orders, products, customers, coupons and sales reports.', 'gripmcp' ); ?></p>
						</div>
					</div>
				<?php elseif ( $woo_active ) : ?>
					<div class="gripmcp-row">
						<input type="checkbox" class="gripmcp-switch" id="gripmcp-group-woo" name="enabled_groups[]" value="woocommerce" <?php checked( in_array( 'woocommerce', $enabled_groups, true ) ); ?> />
						<div class="gripmcp-row-body">
							<label class="gripmcp-row-title" for="gripmcp-group-woo">
								<span class="dashicons dashicons-cart gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'WooCommerce', 'gripmcp' ); ?>
							</label>
							<p class="gripmcp-sub"><?php esc_html_e( 'Orders, products, customers, coupons and sales reports.', 'gripmcp' ); ?></p>
						</div>
						<span class="gripmcp-chip"><?php esc_html_e( 'Detected', 'gripmcp' ); ?></span>
					</div>
				<?php endif; ?>

				<div class="gripmcp-row" role="radiogroup" aria-labelledby="gripmcp-destructive-title">
					<span class="gripmcp-switch-gap" aria-hidden="true"></span>
					<div class="gripmcp-row-body">
						<span class="gripmcp-row-title" id="gripmcp-destructive-title">
							<span class="dashicons dashicons-trash gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'Destructive actions', 'gripmcp' ); ?>
						</span>
						<p class="gripmcp-sub"><?php echo esc_html( (string) ( $gripmcp_text['destructive'] ?? '' ) ); ?></p>
						<?php
						// A segmented control: three short labels side by side, and
						// one line under them that explains the selected one.
						?>
						<div class="gripmcp-choice">
							<div class="gripmcp-segmented">
								<?php foreach ( $destructive_choices as $gripmcp_mode => $gripmcp_choice ) : ?>
									<label class="gripmcp-segment">
										<input type="radio" name="destructive_mode" value="<?php echo esc_attr( $gripmcp_mode ); ?>" aria-describedby="gripmcp-destructive-help-<?php echo esc_attr( $gripmcp_mode ); ?>" <?php checked( $destructive_mode, $gripmcp_mode ); ?> />
										<span><?php echo esc_html( $gripmcp_choice[0] ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
							<?php foreach ( $destructive_choices as $gripmcp_mode => $gripmcp_choice ) : ?>
								<p class="gripmcp-choice-help" id="gripmcp-destructive-help-<?php echo esc_attr( $gripmcp_mode ); ?>" data-mode="<?php echo esc_attr( $gripmcp_mode ); ?>">
									<span class="dashicons <?php echo esc_attr( $gripmcp_choice[2] ); ?>" aria-hidden="true"></span>
									<span><?php echo esc_html( $gripmcp_choice[1] ); ?></span>
								</p>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

				<div class="gripmcp-row">
					<span class="gripmcp-switch-gap" aria-hidden="true"></span>
					<div class="gripmcp-row-body">
						<span class="gripmcp-row-title" id="gripmcp-roles-title">
							<span class="dashicons dashicons-groups gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'Who can connect', 'gripmcp' ); ?>
						</span>
						<p class="gripmcp-sub"><?php esc_html_e( 'Choose which roles can connect an app. Each account can still only do what its role allows.', 'gripmcp' ); ?></p>
						<div class="gripmcp-roles" role="group" aria-labelledby="gripmcp-roles-title">
							<?php // Administrators always can, so this one is shown, not offered: nothing is sent for it. ?>
							<span class="gripmcp-role is-locked">
								<span class="dashicons dashicons-lock" aria-hidden="true"></span>
								<span><?php echo esc_html( translate_user_role( $admin_role ) ); ?></span>
								<span class="gripmcp-role-note"><?php esc_html_e( 'Always', 'gripmcp' ); ?></span>
							</span>
							<?php foreach ( $connect_roles as $gripmcp_role => $gripmcp_role_name ) : ?>
								<label class="gripmcp-role">
									<input type="checkbox" name="allowed_roles[]" value="<?php echo esc_attr( $gripmcp_role ); ?>" <?php checked( in_array( $gripmcp_role, $allowed_roles, true ) ); ?> />
									<span><?php echo esc_html( translate_user_role( $gripmcp_role_name ) ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
						<input type="hidden" name="rendered_roles" value="1" />
					</div>
				</div>
			</div>

			<?php
			// Each switch, or, for a plan this site is not on, what the plan that
			// has it adds, with no switch (see $gripmcp_text). The card is left out
			// when there are none, as in the plugin from WordPress.org.
			$gripmcp_advanced = array_values( (array) ( $gripmcp_text['advanced_rows'] ?? array() ) );
			?>
			<?php if ( ! empty( $gripmcp_advanced ) ) : ?>
			<div class="gripmcp-card<?php echo $rules_switchless ? ' gripmcp-no-switches' : ''; ?>">
				<?php
				// A disclosure, not a switch: opening or closing it never changes
				// the switches inside. The chip says whether any is on while it
				// is closed.
				?>
				<button type="button" class="gripmcp-row gripmcp-row-mid gripmcp-disclosure" id="gripmcp-advanced" aria-expanded="<?php echo $advanced_on ? 'true' : 'false'; ?>" aria-controls="gripmcp-advanced-body">
					<span class="gripmcp-switch-gap" aria-hidden="true"></span>
					<span class="gripmcp-row-body">
						<span class="gripmcp-row-title">
							<span class="dashicons dashicons-admin-generic gripmcp-row-icon" aria-hidden="true"></span><?php echo esc_html( (string) ( $gripmcp_text['advanced_title'] ?? '' ) ); ?>
						</span>
						<span class="gripmcp-sub"><?php echo esc_html( (string) ( $gripmcp_text['advanced_text'] ?? '' ) ); ?></span>
					</span>
					<span class="gripmcp-chip" id="gripmcp-advanced-state" <?php echo $advanced_on ? '' : 'hidden'; ?>><?php esc_html_e( 'On', 'gripmcp' ); ?></span>
					<span class="dashicons dashicons-arrow-down-alt2 gripmcp-disclosure-icon<?php echo $advanced_on ? ' is-open' : ''; ?>" id="gripmcp-advanced-chevron" aria-hidden="true"></span>
				</button>
				<div class="gripmcp-nested" id="gripmcp-advanced-body" <?php echo $advanced_on ? '' : 'hidden'; ?>>
					<?php foreach ( $gripmcp_advanced as $gripmcp_index => $gripmcp_adv ) : ?>
						<div class="gripmcp-row<?php echo 0 === $gripmcp_index ? ' gripmcp-row-flush' : ''; ?>">
							<?php if ( ! empty( $advanced_open[ $gripmcp_adv[1] ] ) ) : ?>
								<input type="checkbox" class="gripmcp-switch" id="<?php echo esc_attr( $gripmcp_adv[0] ); ?>" name="<?php echo esc_attr( $gripmcp_adv[1] ); ?>" value="1" <?php checked( ! empty( $settings[ $gripmcp_adv[1] ] ) ); ?> />
								<div class="gripmcp-row-body">
									<label class="gripmcp-row-title" for="<?php echo esc_attr( $gripmcp_adv[0] ); ?>"><?php echo esc_html( $gripmcp_adv[2] ); ?></label>
									<p class="gripmcp-sub"><?php echo esc_html( $gripmcp_adv[3] ); ?></p>
								</div>
							<?php else : ?>
								<span class="gripmcp-switch-gap" aria-hidden="true"></span>
								<div class="gripmcp-row-body">
									<span class="gripmcp-row-title">
										<?php echo esc_html( $gripmcp_adv[4] ); ?>
										<?php $gripmcp_plan_chip( \GripMCP\Licensing\Plans::feature_plan( $gripmcp_adv[1] ) ); ?>
									</span>
									<p class="gripmcp-sub"><?php echo esc_html( $gripmcp_adv[5] ); ?></p>
								</div>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
					<?php if ( '' !== (string) ( $gripmcp_text['advanced_note'] ?? '' ) ) : ?>
					<p class="gripmcp-inline-warning">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span><?php echo esc_html( (string) $gripmcp_text['advanced_note'] ); ?></span>
					</p>
					<?php endif; ?>
				</div>
			</div>
			<?php endif; ?>

			<?php
			// In-chat uploads have no switch: they are always on (each upload
			// waits for approval in the chat), and the gripmcp/in_chat_uploads
			// filter is how a site turns them off. This card holds only the
			// on-by-default switches a site has turned off.
			?>
			<?php if ( $show_cards_switch || ! empty( $off_switches ) ) : ?>
			<div class="gripmcp-card">
				<?php if ( $show_cards_switch ) : ?>
					<div class="gripmcp-row">
						<input type="hidden" name="rendered_switches[]" value="enable_progress_cards" />
						<input type="checkbox" class="gripmcp-switch" id="gripmcp-cards" name="enable_progress_cards" value="1" <?php checked( ! empty( $settings['enable_progress_cards'] ) ); ?> />
						<div class="gripmcp-row-body">
							<label class="gripmcp-row-title" for="gripmcp-cards">
								<span class="dashicons dashicons-lightbulb gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'Progress cards with tips', 'gripmcp' ); ?>
							</label>
							<p class="gripmcp-sub">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: examples of many-step requests, e.g. "uploading several images, updating many posts, and diagnosing a problem". */
										__( 'For a request that takes several steps, such as %s, assistants that support it show one live card: what you asked, each step as it runs with its result, tips about related things GripMCP can do, and the outcome when it is done. Quick edits never show one. Takes effect when the assistant next connects.', 'gripmcp' ),
										\GripMCP\Protocol\Ui_Widgets::task_examples()
									)
								);
								?>
							</p>
							<p class="gripmcp-sub"><?php esc_html_e( 'Off on this site. Once it is on, it moves to More settings below.', 'gripmcp' ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<?php foreach ( $off_switches as $gripmcp_key => $gripmcp_switch ) : ?>
					<div class="gripmcp-row">
						<input type="hidden" name="rendered_switches[]" value="<?php echo esc_attr( $gripmcp_key ); ?>" />
						<input type="checkbox" class="gripmcp-switch" id="<?php echo esc_attr( $gripmcp_switch[0] ); ?>" name="<?php echo esc_attr( $gripmcp_key ); ?>" value="1" <?php checked( ! empty( $settings[ $gripmcp_key ] ) ); ?> />
						<div class="gripmcp-row-body">
							<label class="gripmcp-row-title" for="<?php echo esc_attr( $gripmcp_switch[0] ); ?>">
								<span class="dashicons <?php echo esc_attr( $gripmcp_switch[1] ); ?> gripmcp-row-icon" aria-hidden="true"></span><?php echo esc_html( $gripmcp_switch[2] ); ?>
							</label>
							<p class="gripmcp-sub"><?php echo esc_html( $gripmcp_switch[4] ); ?></p>
							<p class="gripmcp-sub"><?php esc_html_e( 'Off on this site. Once it is on, it moves to More settings below.', 'gripmcp' ); ?></p>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>

			<?php if ( ! empty( $more_switches ) ) : ?>
				<div class="gripmcp-card">
					<button type="button" class="gripmcp-row gripmcp-row-mid gripmcp-disclosure" id="gripmcp-more" aria-expanded="false" aria-controls="gripmcp-more-body">
						<span class="gripmcp-switch-gap" aria-hidden="true"></span>
						<span class="gripmcp-row-body">
							<span class="gripmcp-row-title">
								<span class="dashicons dashicons-admin-settings gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'More settings', 'gripmcp' ); ?>
							</span>
							<span class="gripmcp-sub"><?php esc_html_e( 'Settings most sites never change. Everything here is on.', 'gripmcp' ); ?></span>
						</span>
						<span class="dashicons dashicons-arrow-down-alt2 gripmcp-disclosure-icon" id="gripmcp-more-chevron" aria-hidden="true"></span>
					</button>
					<div class="gripmcp-nested" id="gripmcp-more-body" hidden>
						<?php $gripmcp_first = true; ?>
						<?php foreach ( $more_switches as $gripmcp_key => $gripmcp_switch ) : ?>
							<div class="gripmcp-row<?php echo $gripmcp_first ? ' gripmcp-row-flush' : ''; ?>">
								<input type="hidden" name="rendered_switches[]" value="<?php echo esc_attr( $gripmcp_key ); ?>" />
								<input type="checkbox" class="gripmcp-switch" id="gripmcp-more-<?php echo esc_attr( $gripmcp_key ); ?>" name="<?php echo esc_attr( $gripmcp_key ); ?>" value="1" <?php checked( ! empty( $settings[ $gripmcp_key ] ) ); ?> />
								<div class="gripmcp-row-body">
									<label class="gripmcp-row-title" for="gripmcp-more-<?php echo esc_attr( $gripmcp_key ); ?>">
										<span class="dashicons <?php echo esc_attr( $gripmcp_switch[0] ); ?> gripmcp-row-icon" aria-hidden="true"></span><?php echo esc_html( $gripmcp_switch[1] ); ?>
									</label>
									<p class="gripmcp-sub"><?php echo esc_html( $gripmcp_switch[2] ); ?></p>
								</div>
							</div>
							<?php $gripmcp_first = false; ?>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endif; ?>

			<div class="gripmcp-actions">
				<p class="gripmcp-sub gripmcp-save-note" data-dirty-label="<?php esc_attr_e( 'You have unsaved changes.', 'gripmcp' ); ?>"><?php esc_html_e( 'Saved changes apply to every connected assistant right away.', 'gripmcp' ); ?></p>
				<button type="submit" class="gripmcp-button-brand"><?php esc_html_e( 'Save changes', 'gripmcp' ); ?></button>
			</div>
		</div>
	</form>
	<?php
	/*
	 * #gripmcp-settings-form above must never contain another <form>. HTML has
	 * no nested forms: a browser drops the inner opening tag but honours its
	 * </form>, which closes the settings form early and strands every control
	 * after it — Save then submits nothing, silently. A card inside the Setup
	 * or Permissions panels that needs its own action must give its button
	 * form="<id>" and put that form out here, after the settings form closes.
	 */
	?>

	<!-- ---------------------------------------------------------- Access -->
	<div class="gripmcp-panel" id="gripmcp-panel-access" role="tabpanel" aria-labelledby="gripmcp-tab-access" hidden>

		<div class="gripmcp-card gripmcp-card-pad">
			<p class="gripmcp-eyebrow"><?php esc_html_e( 'Connected applications', 'gripmcp' ); ?></p>
			<p class="gripmcp-sub" style="margin:0 0 4px"><?php esc_html_e( 'Apps connected with one-click connect. Revoke cuts an app off at once; to come back, it has to sign in and be approved again.', 'gripmcp' ); ?></p>

			<?php if ( empty( $connections ) ) : ?>
				<p class="gripmcp-row gripmcp-sub"><?php esc_html_e( 'No applications are currently connected.', 'gripmcp' ); ?></p>
			<?php else : ?>
				<?php foreach ( $connections as $connection ) : ?>
					<div class="gripmcp-row gripmcp-row-mid">
						<?php
						// mbstring is not guaranteed on every host; substr would cut a
						// multibyte client name mid-character and print a replacement box.
						$gripmcp_initial = function_exists( 'mb_substr' )
							? mb_substr( (string) $connection['client_name'], 0, 1 )
							: substr( (string) $connection['client_name'], 0, 1 );
						?>
						<span class="gripmcp-avatar" aria-hidden="true"><?php echo esc_html( $gripmcp_initial ); ?></span>
						<div class="gripmcp-row-body">
							<span class="gripmcp-row-title"><?php echo esc_html( $connection['client_name'] ); ?></span>
							<p class="gripmcp-sub">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: user login, 2: date first connected, 3: date last active. */
										__( 'Acting as %1$s · connected %2$s · last active %3$s', 'gripmcp' ),
										$connection['user_login'],
										$gripmcp_when( (string) $connection['first_seen'] ),
										$gripmcp_when( (string) $connection['last_seen'] )
									)
								);
								?>
							</p>
							<?php if ( ! empty( $connection['replaced_at'] ) ) : ?>
								<p class="gripmcp-sub">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: date the app connected again. */
											__( 'Not used since this app connected again on %s, so it is most likely the connection that one replaced. Its access lasts until it expires; revoke it to end that now.', 'gripmcp' ),
											$gripmcp_when( (string) $connection['replaced_at'] )
										)
									);
									?>
								</p>
							<?php endif; ?>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke this application\'s access?', 'gripmcp' ) ); ?>');">
							<?php wp_nonce_field( 'gripmcp_revoke_oauth' ); ?>
							<input type="hidden" name="action" value="gripmcp_revoke_oauth" />
							<input type="hidden" name="client_id" value="<?php echo esc_attr( $connection['client_id'] ); ?>" />
							<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $connection['user_id'] ); ?>" />
							<button type="submit" class="gripmcp-button-danger"><?php esc_html_e( 'Revoke', 'gripmcp' ); ?></button>
						</form>
					</div>
				<?php endforeach; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke access for ALL connected applications?', 'gripmcp' ) ); ?>');" style="margin:14px 0 16px">
					<?php wp_nonce_field( 'gripmcp_revoke_all_oauth' ); ?>
					<input type="hidden" name="action" value="gripmcp_revoke_all_oauth" />
					<button type="submit" class="gripmcp-button-quiet"><?php esc_html_e( 'Revoke all connections', 'gripmcp' ); ?></button>
				</form>
			<?php endif; ?>
		</div>

		<div class="gripmcp-card gripmcp-card-pad">
			<p class="gripmcp-eyebrow"><?php esc_html_e( 'Access tokens', 'gripmcp' ); ?></p>
			<p class="gripmcp-sub" style="margin:0 0 12px"><?php esc_html_e( 'For apps you set up with a command or a config file, such as Claude Code. Claude on the web, desktop and phone connects with one-click connect instead and needs no token. A token acts as the account you pick and can do only what that account can do.', 'gripmcp' ); ?></p>

			<?php
			// The new token, shown once, here beside the form that made it, as
			// WordPress shows a new Application Password. Not a .notice:
			// WordPress moves those to the top of the page, above the tabs,
			// where people missed it.
			?>
			<?php if ( ! empty( $new_token ) ) : ?>
				<div class="gripmcp-token-new" id="gripmcp-token-new" tabindex="-1">
					<p class="gripmcp-token-new-title"><strong><?php esc_html_e( 'Copy your new token now — it will not be shown again:', 'gripmcp' ); ?></strong></p>
					<div class="gripmcp-endpoint">
						<code class="gripmcp-endpoint-url" id="gripmcp-new-token"><?php echo esc_html( $new_token ); ?></code>
						<button
							type="button"
							class="gripmcp-copy-button"
							data-copy-target="gripmcp-new-token"
							data-copied-label="<?php esc_attr_e( 'Copied', 'gripmcp' ); ?>"
							data-failed-label="<?php esc_attr_e( 'Press Ctrl+C', 'gripmcp' ); ?>"
						>
							<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
							<span class="gripmcp-copy-button-label"><?php esc_html_e( 'Copy', 'gripmcp' ); ?></span>
						</button>
					</div>
				</div>
			<?php endif; ?>

			<form class="gripmcp-token-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'gripmcp_create_token' ); ?>
				<input type="hidden" name="action" value="gripmcp_create_token" />
				<label class="gripmcp-field gripmcp-field-grow">
					<span><?php esc_html_e( 'Name', 'gripmcp' ); ?></span>
					<input type="text" name="token_label" placeholder="<?php esc_attr_e( 'e.g. Claude Code on my laptop', 'gripmcp' ); ?>" />
				</label>
				<?php
				// Only accounts that may connect: a token for any other would be
				// refused on every request. Administrators, then the roles
				// ticked under Who can connect.
				$gripmcp_token_users = get_users(
					array(
						'capability' => 'manage_options',
						'fields'     => array( 'ID', 'user_login' ),
					)
				);
				if ( ! empty( $allowed_roles ) ) {
					$gripmcp_token_users = array_merge(
						$gripmcp_token_users,
						get_users(
							array(
								'role__in' => $allowed_roles,
								'fields'   => array( 'ID', 'user_login' ),
							)
						)
					);
				}
				$gripmcp_token_choices = array();
				foreach ( $gripmcp_token_users as $gripmcp_token_user ) {
					$gripmcp_token_choices[ (int) $gripmcp_token_user->ID ] = (string) $gripmcp_token_user->user_login;
				}
				if ( ! isset( $gripmcp_token_choices[ get_current_user_id() ] ) ) {
					$gripmcp_token_choices[ get_current_user_id() ] = (string) wp_get_current_user()->user_login;
				}
				asort( $gripmcp_token_choices, SORT_NATURAL | SORT_FLAG_CASE );
				?>
				<label class="gripmcp-field">
					<span><?php esc_html_e( 'Acts as', 'gripmcp' ); ?></span>
					<select name="token_user">
						<?php foreach ( $gripmcp_token_choices as $gripmcp_token_id => $gripmcp_token_login ) : ?>
							<option value="<?php echo esc_attr( (string) $gripmcp_token_id ); ?>" <?php selected( $gripmcp_token_id, get_current_user_id() ); ?>><?php echo esc_html( $gripmcp_token_login ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php
				// 90 days by default, as GitHub and GitLab suggest for personal
				// tokens: a token copied into a config file and forgotten stops
				// working on its own. Never-expiring stays a deliberate choice.
				?>
				<label class="gripmcp-field">
					<span><?php esc_html_e( 'Expires', 'gripmcp' ); ?></span>
					<select name="token_ttl">
						<option value="30"><?php esc_html_e( 'In 30 days', 'gripmcp' ); ?></option>
						<option value="90" selected="selected"><?php esc_html_e( 'In 90 days', 'gripmcp' ); ?></option>
						<option value="365"><?php esc_html_e( 'In 1 year', 'gripmcp' ); ?></option>
						<option value="never"><?php esc_html_e( 'Never', 'gripmcp' ); ?></option>
					</select>
				</label>
				<button type="submit" class="gripmcp-button-brand"><?php esc_html_e( 'Create token', 'gripmcp' ); ?></button>
			</form>
			<p class="gripmcp-sub" style="margin:8px 0 0"><?php esc_html_e( 'Only accounts allowed to connect are listed. To add others, tick their role under Permissions → Who can connect.', 'gripmcp' ); ?></p>

			<?php if ( empty( $tokens ) ) : ?>
				<p class="gripmcp-row gripmcp-sub"><?php esc_html_e( 'No tokens yet.', 'gripmcp' ); ?></p>
			<?php else : ?>
				<?php foreach ( $tokens as $token ) : ?>
					<?php
					$gripmcp_exp = (int) ( $token['expires'] ?? 0 );
					if ( 0 === $gripmcp_exp ) {
						$gripmcp_exp_label = __( 'never expires', 'gripmcp' );
					} elseif ( $gripmcp_exp <= time() ) {
						$gripmcp_exp_label = __( 'expired', 'gripmcp' );
					} else {
						/* translators: %s: expiry date. */
						$gripmcp_exp_label = sprintf( __( 'expires %s', 'gripmcp' ), wp_date( 'Y-m-d', $gripmcp_exp ) );
					}

					$gripmcp_used = $token['last_used']
						/* translators: %s: human-readable time difference. */
						? sprintf( __( 'last used %s ago', 'gripmcp' ), human_time_diff( (int) $token['last_used'], time() ) )
						: __( 'never used', 'gripmcp' );
					?>
					<div class="gripmcp-row gripmcp-row-mid">
						<div class="gripmcp-row-body">
							<span class="gripmcp-row-title"><?php echo esc_html( $token['label'] ); ?></span>
							<p class="gripmcp-sub">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: user name, 2: created date, 3: last-used phrase, 4: expiry phrase. */
										__( '%1$s · created %2$s · %3$s · %4$s', 'gripmcp' ),
										$token['user_name'],
										wp_date( 'Y-m-d', (int) $token['created'] ),
										$gripmcp_used,
										$gripmcp_exp_label
									)
								);
								?>
							</p>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke this token?', 'gripmcp' ) ); ?>');">
							<?php wp_nonce_field( 'gripmcp_revoke_token' ); ?>
							<input type="hidden" name="action" value="gripmcp_revoke_token" />
							<input type="hidden" name="token_id" value="<?php echo esc_attr( $token['id'] ); ?>" />
							<button type="submit" class="gripmcp-button-danger"><?php esc_html_e( 'Revoke', 'gripmcp' ); ?></button>
						</form>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
	</div>

	<!-- -------------------------------------------------------- Activity -->
	<div class="gripmcp-panel" id="gripmcp-panel-activity" role="tabpanel" aria-labelledby="gripmcp-tab-activity" hidden>

		<?php
		/*
		 * Report a problem. GripMCP never tells the owner their site is broken
		 * on a guess: the problems it can prove are shown where their fixes are
		 * (Support_Report::blockers()), and what it noticed in the logs goes in
		 * the report for support only. The card asks what went wrong first,
		 * since that is the best lead support has, then writes the email
		 * around it: their words, then the site report. Nothing is submitted;
		 * the email leaves only when the person pastes it into their own mail.
		 * The free plugin is supported on the WordPress.org forum once
		 * WordPress.org lists it, so there the card writes a forum post
		 * instead, and the person posts it themselves.
		 */
		$gripmcp_support_email = \GripMCP\Admin\Support_Report::support_email();
		$gripmcp_forum         = \GripMCP\Admin\Support_Report::uses_forum();
		// The address and subject sit outside the email, so pasting the body
		// never puts "To:" and "Subject:" lines into the message, and the mail
		// link fills the subject in. The script adds the first words of the
		// description to both.
		$gripmcp_mailto = 'mailto:' . $gripmcp_support_email . '?subject=' . rawurlencode( $support_subject );
		?>
		<div class="gripmcp-card gripmcp-card-pad" id="gripmcp-support">
			<p class="gripmcp-eyebrow"><?php esc_html_e( 'Report a problem', 'gripmcp' ); ?></p>

			<div id="gripmcp-report-start">
				<p class="gripmcp-sub" style="margin:0 0 12px">
					<?php
					if ( $gripmcp_forum ) {
						esc_html_e( 'Something not working? Ask on the GripMCP support forum at WordPress.org. GripMCP writes the post for you, with the details needed to look into it.', 'gripmcp' );
					} else {
						esc_html_e( 'Something not working? Tell GripMCP support what happened, and GripMCP adds the details they need to look into it.', 'gripmcp' );
					}
					?>
				</p>
				<button type="button" class="gripmcp-button-quiet" id="gripmcp-report-open"><?php esc_html_e( 'Report a problem', 'gripmcp' ); ?></button>
			</div>

			<div id="gripmcp-report-describe" hidden>
				<label class="gripmcp-row-title" for="gripmcp-report-description"><?php esc_html_e( 'What were you trying to do, and what happened instead?', 'gripmcp' ); ?></label>
				<p class="gripmcp-sub" style="margin:2px 0 8px"><?php esc_html_e( 'For example: "I asked Claude to change the homepage heading and it said the page could not be found." Any error message you saw helps.', 'gripmcp' ); ?></p>
				<textarea id="gripmcp-report-description" class="gripmcp-report-description" rows="5" aria-describedby="gripmcp-report-need"></textarea>
				<p class="gripmcp-report-need" id="gripmcp-report-need" role="alert" hidden><?php esc_html_e( 'Write a line or two about what happened first.', 'gripmcp' ); ?></p>
				<p class="gripmcp-sub" style="margin:10px 0 14px"><?php esc_html_e( 'GripMCP adds your WordPress and PHP versions, plugins, GripMCP settings, recent failures and error logs. Passwords, tokens, email and IP addresses, phone numbers, server folder names and your content are left out, and you can read all of it before you send it. Nothing is sent from this site.', 'gripmcp' ); ?></p>
				<div class="gripmcp-report-actions">
					<button type="button" class="gripmcp-button-brand" id="gripmcp-report-write"><?php echo esc_html( $gripmcp_forum ? __( 'Write the post', 'gripmcp' ) : __( 'Write the email', 'gripmcp' ) ); ?></button>
					<button type="button" class="gripmcp-button-quiet" id="gripmcp-report-cancel"><?php esc_html_e( 'Cancel', 'gripmcp' ); ?></button>
				</div>
			</div>

			<div id="gripmcp-report-send" hidden>
				<table class="gripmcp-report-head">
					<tbody>
						<?php if ( ! $gripmcp_forum ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'To', 'gripmcp' ); ?></th>
								<td><a class="gripmcp-report-mailto" href="<?php echo esc_url( $gripmcp_mailto ); ?>"><strong><?php echo esc_html( $gripmcp_support_email ); ?></strong></a></td>
							</tr>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php echo esc_html( $gripmcp_forum ? __( 'Title', 'gripmcp' ) : __( 'Subject', 'gripmcp' ) ); ?></th>
							<td>
								<span id="gripmcp-support-subject"><?php echo esc_html( $support_subject ); ?></span>
								<button
									type="button"
									class="gripmcp-copy-button gripmcp-copy-button-solo"
									data-copy-target="gripmcp-support-subject"
									data-copied-label="<?php esc_attr_e( 'Copied', 'gripmcp' ); ?>"
									data-failed-label="<?php esc_attr_e( 'Press Ctrl+C', 'gripmcp' ); ?>"
								>
									<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
									<span class="gripmcp-copy-button-label"><?php echo esc_html( $gripmcp_forum ? __( 'Copy title', 'gripmcp' ) : __( 'Copy subject', 'gripmcp' ) ); ?></span>
								</button>
							</td>
						</tr>
					</tbody>
				</table>

				<div class="gripmcp-report-actions">
					<button
						type="button"
						class="gripmcp-copy-button gripmcp-copy-button-solo gripmcp-copy-button-primary"
						id="gripmcp-report-copy"
						data-copy-target="gripmcp-support-report"
						data-copied-label="<?php esc_attr_e( 'Copied', 'gripmcp' ); ?>"
						data-failed-label="<?php esc_attr_e( 'Press Ctrl+C', 'gripmcp' ); ?>"
					>
						<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
						<span class="gripmcp-copy-button-label"><?php echo esc_html( $gripmcp_forum ? __( 'Copy post', 'gripmcp' ) : __( 'Copy email', 'gripmcp' ) ); ?></span>
					</button>
					<?php if ( $gripmcp_forum ) : ?>
						<a class="gripmcp-copy-button gripmcp-copy-button-solo" href="<?php echo esc_url( \GripMCP\Admin\Support_Report::FORUM_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-external" aria-hidden="true"></span>
							<span class="gripmcp-copy-button-label"><?php esc_html_e( 'Open the forum', 'gripmcp' ); ?></span>
						</a>
						<span class="gripmcp-sub gripmcp-report-to"><?php esc_html_e( 'Then sign in with your WordPress.org account, start a new topic with the title above and paste the post. Forum posts are public, so read the post first and remove anything you would rather keep private.', 'gripmcp' ); ?></span>
					<?php else : ?>
						<button type="button" class="gripmcp-copy-button gripmcp-copy-button-solo" id="gripmcp-report-download">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<span class="gripmcp-copy-button-label"><?php esc_html_e( 'Download as a file', 'gripmcp' ); ?></span>
						</button>
						<span class="gripmcp-sub gripmcp-report-to">
							<?php
							printf(
								/* translators: %s: support email address. */
								esc_html__( 'Then paste it into a new email to %s with the subject above and send it, or attach the downloaded file instead. Screenshots help too.', 'gripmcp' ),
								'<a class="gripmcp-report-mailto" href="' . esc_url( $gripmcp_mailto ) . '"><strong>' . esc_html( $gripmcp_support_email ) . '</strong></a>'
							);
							?>
						</span>
					<?php endif; ?>
				</div>

				<details class="gripmcp-report-details">
					<summary><?php echo esc_html( $gripmcp_forum ? __( 'See the whole post', 'gripmcp' ) : __( 'See the whole email', 'gripmcp' ) ); ?></summary>
					<textarea id="gripmcp-support-report" class="gripmcp-report" rows="14" spellcheck="false" readonly aria-label="<?php echo esc_attr( $gripmcp_forum ? __( 'Forum post', 'gripmcp' ) : __( 'Support email', 'gripmcp' ) ); ?>"></textarea>
				</details>

				<p style="margin:12px 0 0"><button type="button" class="button-link" id="gripmcp-report-back"><?php esc_html_e( 'Change what you wrote', 'gripmcp' ); ?></button></p>
			</div>

			<?php // The email around the description, which the script fills in. ?>
			<textarea
				id="gripmcp-support-template"
				hidden
				aria-hidden="true"
				tabindex="-1"
				data-slot="<?php echo esc_attr( \GripMCP\Admin\Support_Report::DESCRIPTION_SLOT ); ?>"
				data-subject="<?php echo esc_attr( $support_subject ); ?>"
				data-email="<?php echo esc_attr( $gripmcp_support_email ); ?>"
				data-host="<?php echo esc_attr( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>"
			><?php echo esc_textarea( $support_message ); ?></textarea>
			<p class="gripmcp-copy-status screen-reader-text" role="status" aria-live="polite"></p>
		</div>

		<?php
		// Part of the settings form, which closes above: the switch and its
		// button join it through their form attribute, like the endpoint
		// switch in the header.
		?>
		<div class="gripmcp-card">
			<div class="gripmcp-row gripmcp-row-mid">
				<input type="checkbox" class="gripmcp-switch" id="gripmcp-logging" form="gripmcp-settings-form" name="logging_enabled" value="1" <?php checked( ! empty( $settings['logging_enabled'] ) ); ?> />
				<div class="gripmcp-row-body">
					<label class="gripmcp-row-title" for="gripmcp-logging">
						<span class="dashicons dashicons-list-view gripmcp-row-icon" aria-hidden="true"></span><?php esc_html_e( 'Log tool calls', 'gripmcp' ); ?>
					</label>
					<p class="gripmcp-sub"><?php esc_html_e( 'Keeps the audit trail below: every request, who sent it, and whether it worked.', 'gripmcp' ); ?></p>
				</div>
				<button type="submit" form="gripmcp-settings-form" class="gripmcp-button-quiet"><?php esc_html_e( 'Save', 'gripmcp' ); ?></button>
			</div>
		</div>

		<?php
		// Plans with the audit log show only it: its first page is the
		// latest calls, so a second table of them would repeat it.
		$gripmcp_audit_log = \GripMCP\Licensing\Plans::allows( \GripMCP\Licensing\Plans::AUDIT_LOG );
		?>
		<?php if ( ! $gripmcp_audit_log ) : ?>
		<div class="gripmcp-card gripmcp-card-pad">
			<p class="gripmcp-eyebrow"><?php esc_html_e( 'Recent calls', 'gripmcp' ); ?></p>
			<p class="gripmcp-sub" style="margin:0 0 8px">
				<?php
				$gripmcp_log_days = \GripMCP\Support\Logger::retention_days();
				echo esc_html(
					sprintf(
						/* translators: 1: number of days, 2: plan name, e.g. "Explorer". */
						_n( 'The latest calls. Each is kept for %1$d day on %2$s.', 'The latest calls. Each is kept for %1$d days on %2$s.', $gripmcp_log_days, 'gripmcp' ),
						$gripmcp_log_days,
						\GripMCP\Licensing\Plans::label( $gripmcp_plan )
					)
				);

				// After a lapse or a move to a lower plan, the longer history
				// is still stored for a while; say until when.
				$gripmcp_log_grace = \GripMCP\Support\Logger::grace();
				if ( null !== $gripmcp_log_grace && $gripmcp_log_grace['until'] > 0 ) {
					echo ' ' . esc_html(
						sprintf(
							/* translators: 1: number of days, 2: plan name, e.g. "Fleet", 3: a date. */
							_n( 'Calls from the last %1$d day, kept while this site was on %2$s, stay stored until %3$s and show again if it is back on %2$s by then.', 'Calls from the last %1$d days, kept while this site was on %2$s, stay stored until %3$s and show again if it is back on %2$s by then.', $gripmcp_log_grace['days'], 'gripmcp' ),
							$gripmcp_log_grace['days'],
							\GripMCP\Licensing\Plans::label( $gripmcp_log_grace['plan'] ),
							wp_date( (string) get_option( 'date_format' ), $gripmcp_log_grace['until'] )
						)
					);
				}
				?>
			</p>

			<?php if ( empty( $settings['logging_enabled'] ) ) : ?>
				<p class="gripmcp-inline-warning">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Logging is turned off, so failed requests are not recorded. Turn on "Log tool calls" above to see what an assistant tried to do and why it failed.', 'gripmcp' ); ?></span>
				</p>
			<?php else : ?>
				<?php
				$failures = array_filter(
					(array) $logs,
					static function ( $entry ) {
						return in_array( (string) $entry['status'], array( 'error', 'denied' ), true );
					}
				);
				?>
				<?php if ( ! empty( $failures ) ) : ?>
					<p class="gripmcp-inline-warning">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of failed calls. */
									_n(
										'%d recent request did not succeed. The reason is shown in the table below.',
										'%d recent requests did not succeed. The reasons are shown in the table below.',
										count( $failures ),
										'gripmcp'
									),
									count( $failures )
								)
							);
							?>
						</span>
					</p>
				<?php endif; ?>

				<table class="widefat striped gripmcp-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'gripmcp' ); ?></th>
							<th><?php esc_html_e( 'Tool', 'gripmcp' ); ?></th>
							<th><?php esc_html_e( 'User', 'gripmcp' ); ?></th>
							<th><?php esc_html_e( 'Status', 'gripmcp' ); ?></th>
							<th><?php esc_html_e( 'Details', 'gripmcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $logs ) ) : ?>
							<tr><td colspan="5"><?php esc_html_e( 'No activity recorded yet. Requests from connected assistants will appear here.', 'gripmcp' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $logs as $log ) : ?>
								<?php
								$u      = get_userdata( (int) $log['user_id'] );
								$status = (string) $log['status'];
								$failed = in_array( $status, array( 'error', 'denied' ), true );
								?>
								<tr<?php echo $failed ? ' class="gripmcp-row-failed"' : ''; ?>>
									<td><?php echo esc_html( $log['created_at'] ); ?></td>
									<td><code><?php echo esc_html( $log['tool'] ? $log['tool'] : $log['method'] ); ?></code></td>
									<td><?php echo esc_html( $u ? $u->user_login : '—' ); ?></td>
									<td><span class="gripmcp-status gripmcp-status-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( \GripMCP\Support\Log_Details::status_label( $status ) ); ?></span></td>
									<td class="gripmcp-message"><?php echo wp_kses_post( \GripMCP\Support\Log_Details::cell( $log ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php endif; ?>

		<?php if ( $gripmcp_audit_log ) : ?>
			<?php
			/**
			 * Prints the full audit log on the Activity tab. The paid version
			 * hooks it on the plans that include it.
			 *
			 * @param bool $logging Whether "Log tool calls" is on.
			 */
			do_action( 'gripmcp/admin/audit_log', ! empty( $settings['logging_enabled'] ) );
			?>
		<?php else : ?>
			<div class="gripmcp-card gripmcp-card-pad">
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'Audit log', 'gripmcp' ); ?></p>
				<div class="gripmcp-plan-head">
					<p class="gripmcp-sub" style="margin:0">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plan name, e.g. "Operator". */
								__( 'With %s, every call is kept for 90 days, and you can filter the whole history by tool, user, status and date and export it as a CSV file.', 'gripmcp' ),
								\GripMCP\Licensing\Plans::label( \GripMCP\Licensing\Plans::feature_plan( \GripMCP\Licensing\Plans::AUDIT_LOG ) )
							)
						);
						?>
					</p>
					<?php $gripmcp_plan_chip( \GripMCP\Licensing\Plans::feature_plan( \GripMCP\Licensing\Plans::AUDIT_LOG ) ); ?>
				</div>
			</div>
		<?php endif; ?>

		<div class="gripmcp-card gripmcp-card-pad">
			<p class="gripmcp-eyebrow"><?php esc_html_e( 'Connection diagnostics', 'gripmcp' ); ?></p>
			<p class="gripmcp-sub" style="margin:0 0 12px">
				<?php esc_html_e( 'If an app stops connecting, the reason is here. Each sign-in, refused request and expired connection is listed with why it happened, newest first; the Reason column of the newest token_denied or mcp_unauthorized row usually explains it.', 'gripmcp' ); ?>
			</p>

			<?php
			$gripmcp_server_software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
			?>

			<table class="widefat striped gripmcp-table" style="margin-bottom:16px">
				<tbody>
					<tr>
						<td style="width:260px"><strong><?php esc_html_e( 'Server software', 'gripmcp' ); ?></strong></td>
						<td><?php echo esc_html( '' !== $gripmcp_server_software ? $gripmcp_server_software : __( 'unknown', 'gripmcp' ) ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Access token lifetime', 'gripmcp' ); ?></strong></td>
						<td><?php echo esc_html( human_time_diff( 0, \GripMCP\OAuth\Storage::access_ttl() ) ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Refresh token lifetime', 'gripmcp' ); ?></strong></td>
						<td><?php echo esc_html( human_time_diff( 0, \GripMCP\OAuth\Storage::refresh_ttl() ) ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Rotation grace window', 'gripmcp' ); ?></strong></td>
						<td><?php echo esc_html( human_time_diff( 0, \GripMCP\OAuth\Storage::rotation_grace() ) ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Scheduled token cleanup', 'gripmcp' ); ?></strong></td>
						<td>
							<?php
							$gripmcp_gc = wp_next_scheduled( 'gripmcp/oauth_gc' );
							echo $gripmcp_gc
								? esc_html( gmdate( 'Y-m-d H:i:s', (int) $gripmcp_gc ) . ' UTC' )
								: esc_html__( 'not scheduled', 'gripmcp' );
							?>
						</td>
					</tr>
				</tbody>
			</table>

			<?php if ( $header_stripped ) : ?>
				<div class="notice notice-warning inline" style="margin:0 0 16px">
					<p>
						<?php if ( \GripMCP\Admin\Support_Report::HEADER_STRIPPED === $header_state ) : ?>
							<strong><?php esc_html_e( 'Your server is removing the Authorization header.', 'gripmcp' ); ?></strong>
							<?php esc_html_e( 'GripMCP sent this site a test request with the header, and it did not reach WordPress, so apps are refused however good their token. To fix it, add this to the very top of .htaccess:', 'gripmcp' ); ?>
						<?php else : ?>
							<strong><?php esc_html_e( 'Your server is probably removing the Authorization header.', 'gripmcp' ); ?></strong>
							<?php esc_html_e( 'An app was given a token, but its requests reach WordPress without the header, so they are refused. To fix it, add this to the very top of .htaccess:', 'gripmcp' ); ?>
						<?php endif; ?>
					</p>
					<pre style="white-space:pre-wrap;margin:0 0 8px">&lt;IfModule mod_rewrite.c&gt;
RewriteEngine On
RewriteCond %{HTTP:Authorization} ^(.*)
RewriteRule ^(.*) - [E=HTTP_AUTHORIZATION:%1]
&lt;/IfModule&gt;</pre>
				</div>
			<?php endif; ?>

			<table class="widefat striped gripmcp-table">
				<thead>
					<tr>
						<th style="width:150px"><?php esc_html_e( 'Time (UTC)', 'gripmcp' ); ?></th>
						<th style="width:150px"><?php esc_html_e( 'Event', 'gripmcp' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'gripmcp' ); ?></th>
						<th style="width:110px"><?php esc_html_e( 'Grant', 'gripmcp' ); ?></th>
						<th style="width:110px"><?php esc_html_e( 'Token', 'gripmcp' ); ?></th>
						<th style="width:120px"><?php esc_html_e( 'IP', 'gripmcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $oauth_log ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No OAuth activity recorded yet. Reconnect the client and this will fill in.', 'gripmcp' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $oauth_log as $gripmcp_entry ) : ?>
							<tr>
								<td><?php echo esc_html( (string) ( $gripmcp_entry['time'] ?? '' ) ); ?></td>
								<td><code><?php echo esc_html( (string) ( $gripmcp_entry['event'] ?? '' ) ); ?></code></td>
								<td><?php echo esc_html( (string) ( $gripmcp_entry['reason'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( (string) ( $gripmcp_entry['grant'] ?? '' ) ); ?></td>
								<td><code><?php echo esc_html( (string) ( $gripmcp_entry['token'] ?? '' ) ); ?></code></td>
								<td><?php echo esc_html( (string) ( $gripmcp_entry['ip'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( ! empty( $oauth_log ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
					<?php wp_nonce_field( 'gripmcp_clear_oauth_log' ); ?>
					<input type="hidden" name="action" value="gripmcp_clear_oauth_log" />
					<button type="submit" class="gripmcp-button-quiet"><?php esc_html_e( 'Clear diagnostics log', 'gripmcp' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( $approvals_open ) : ?>
	<!-- --------------------------------------------------- Approvals -->
	<?php
	/*
	 * Held calls the person can decide. The assistant gives each one's link
	 * in the chat; this tab is the way back to it when that link is lost, or
	 * when someone other than the person chatting decides. Review opens the
	 * same approval page the link does, with the details and the impact
	 * check in front of the person. Ticked requests can be decided together
	 * from here, except that a high-risk one is only ever approved on its own
	 * page (Approval_Endpoint::settle() holds to that too). The tab exists
	 * while the site holds calls for approval at all.
	 */
	?>
	<div class="gripmcp-panel" id="gripmcp-panel-approvals" role="tabpanel" aria-labelledby="gripmcp-tab-approvals" hidden>
		<?php if ( empty( $approvals ) ) : ?>
			<div class="gripmcp-card gripmcp-card-pad gripmcp-approvals-empty">
				<span class="gripmcp-approvals-empty-mark" aria-hidden="true"><span class="dashicons dashicons-yes-alt"></span></span>
				<div class="gripmcp-row-body">
					<p class="gripmcp-row-title"><?php echo esc_html( \GripMCP\Transport\Approval_Endpoint::waiting_title( 0 ) ); ?></p>
					<p class="gripmcp-sub">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of minutes a request stays open. */
								__( 'When an assistant asks to delete something or make another change that waits for approval, the request appears here until someone approves or declines it, for up to %d minutes.', 'gripmcp' ),
								(int) round( \GripMCP\Approvals\Approval_Request::TTL / 60 )
							)
						);
						?>
					</p>
				</div>
				<a class="gripmcp-button-quiet gripmcp-approvals-refresh" href="<?php echo esc_url( \GripMCP\Admin\Admin::screen_url( 'approvals' ) ); ?>"><?php esc_html_e( 'Check again', 'gripmcp' ); ?></a>
			</div>
		<?php else : ?>
			<?php $gripmcp_waiting = count( $approvals ); ?>
			<section class="gripmcp-approvals" aria-labelledby="gripmcp-approvals-title">
				<div class="gripmcp-approvals-head">
					<span class="gripmcp-approvals-mark" aria-hidden="true"><span class="dashicons dashicons-shield"></span></span>
					<div class="gripmcp-row-body">
						<h2 class="gripmcp-approvals-title" id="gripmcp-approvals-title">
							<?php
							echo esc_html( \GripMCP\Transport\Approval_Endpoint::waiting_title( $gripmcp_waiting ) );
							?>
						</h2>
						<p class="gripmcp-sub" id="gripmcp-approvals-intro">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of minutes a request stays open. */
									__( 'An assistant asked to make these changes, and nothing has changed yet. Each one runs only if it is approved, and is dropped if nobody decides within %d minutes of the request.', 'gripmcp' ),
									(int) round( \GripMCP\Approvals\Approval_Request::TTL / 60 )
								)
							);
							?>
						</p>
					</div>
					<?php // The list is as it was when the page loaded; new requests show after this. ?>
					<a class="gripmcp-button-quiet gripmcp-approvals-refresh" href="<?php echo esc_url( \GripMCP\Admin\Admin::screen_url( 'approvals' ) ); ?>"><?php esc_html_e( 'Check again', 'gripmcp' ); ?></a>
				</div>
				<?php
				// The script sends the ticked requests one at a time and shows each
				// result in its row. Without it the form posts them all at once.
				?>
				<form
					id="gripmcp-approvals-form"
					method="post"
					action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					data-selected="<?php /* translators: %d: number of requests ticked. */ esc_attr_e( '%d selected', 'gripmcp' ); ?>"
					data-progress="<?php /* translators: 1: which request is being handled, 2: how many there are. */ esc_attr_e( 'Working on %1$d of %2$d. Keep this page open.', 'gripmcp' ); ?>"
					data-running="<?php esc_attr_e( 'Running…', 'gripmcp' ); ?>"
					data-confirm="<?php esc_attr_e( 'Approve and run the selected actions? At least one of them cannot be undone from WordPress.', 'gripmcp' ); ?>"
					data-finished="<?php esc_attr_e( 'Finished. Go back to your chat and tell your assistant, and it will pick up the results.', 'gripmcp' ); ?>"
					data-stopped="<?php esc_attr_e( 'Stopped early. The requests without a result were not started.', 'gripmcp' ); ?>"
					data-lost="<?php esc_attr_e( 'No clear answer came back, so this may or may not have run. Look at the site before trying it again.', 'gripmcp' ); ?>"
				>
				<?php wp_nonce_field( \GripMCP\Transport\Approval_Endpoint::ACTION_BULK, '_wpnonce', false ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( \GripMCP\Transport\Approval_Endpoint::ACTION_BULK ); ?>" />
				<div class="gripmcp-approvals-bar">
					<?php // Only the script can tick the others, so it shows this one. ?>
					<label class="gripmcp-approvals-all" id="gripmcp-approvals-all-label" hidden>
						<input type="checkbox" id="gripmcp-approvals-all" autocomplete="off" />
						<span><?php esc_html_e( 'Select all', 'gripmcp' ); ?></span>
					</label>
					<span class="gripmcp-approvals-status" id="gripmcp-approvals-status" role="status" tabindex="-1"></span>
					<button type="submit" class="gripmcp-button-quiet" name="decision" value="deny"><?php esc_html_e( 'Decline selected', 'gripmcp' ); ?></button>
					<button type="submit" class="gripmcp-button-brand" name="decision" value="approve"><?php esc_html_e( 'Approve selected', 'gripmcp' ); ?></button>
					<p class="gripmcp-approvals-high" id="gripmcp-approvals-high" hidden><?php esc_html_e( 'High-risk requests are left out of "Approve selected". Open Review to approve one.', 'gripmcp' ); ?></p>
				</div>
				<ul class="gripmcp-approvals-list">
					<?php foreach ( $approvals as $gripmcp_request ) : ?>
						<?php
						$gripmcp_request_id = (string) $gripmcp_request['id'];
						$gripmcp_impact     = isset( $gripmcp_request['impact'] ) && is_array( $gripmcp_request['impact'] )
							? \GripMCP\Approvals\Impact_Check::display( $gripmcp_request['impact'] )
							: array();
						$gripmcp_level      = (string) ( $gripmcp_impact['level'] ?? '' );
						$gripmcp_undo       = \GripMCP\Approvals\Action_Summary::undo_of( $gripmcp_request );
						$gripmcp_via        = \GripMCP\Approvals\Action_Summary::via_of( $gripmcp_request );
						$gripmcp_left       = \GripMCP\Approvals\Approval_Request::seconds_left( $gripmcp_request );
						$gripmcp_created    = (int) ( $gripmcp_request['created'] ?? 0 );
						$gripmcp_by_id      = (int) ( $gripmcp_request['user_id'] ?? 0 );
						$gripmcp_by         = get_userdata( $gripmcp_by_id );

						if ( $gripmcp_by_id > 0 && get_current_user_id() === $gripmcp_by_id ) {
							$gripmcp_asked = __( 'Asked by you', 'gripmcp' );
						} elseif ( $gripmcp_by instanceof \WP_User ) {
							$gripmcp_asked = sprintf(
								/* translators: %s: the name of the user whose assistant asked. */
								__( 'Asked by %s', 'gripmcp' ),
								'' !== trim( (string) $gripmcp_by->display_name ) ? $gripmcp_by->display_name : $gripmcp_by->user_login
							);
						} else {
							$gripmcp_asked = __( 'Asked by an unknown connection', 'gripmcp' );
						}

						$gripmcp_ago = $gripmcp_created > 0
							? sprintf(
								/* translators: %s: how long ago, e.g. "3 mins". */
								__( '%s ago', 'gripmcp' ),
								human_time_diff( $gripmcp_created, time() )
							)
							: '';

						$gripmcp_expires = sprintf(
							/* translators: %s: time left, e.g. "27 mins". */
							__( 'Expires in %s', 'gripmcp' ),
							human_time_diff( time(), time() + $gripmcp_left )
						);
						?>
						<li class="gripmcp-approval">
							<input
								type="checkbox"
								class="gripmcp-approval-pick"
								name="approval_ids[]"
								value="<?php echo esc_attr( $gripmcp_request_id ); ?>"
								autocomplete="off"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: what the request does, e.g. 'Permanently delete the page "About" (#12)'. */ __( 'Select: %s', 'gripmcp' ), \GripMCP\Approvals\Action_Summary::text_of( $gripmcp_request ) ) ); ?>"
								data-high="<?php echo \GripMCP\Transport\Approval_Endpoint::needs_acknowledgement( $gripmcp_request ) ? '1' : '0'; ?>"
								data-final="<?php echo \GripMCP\Approvals\Action_Summary::UNDO_NO === $gripmcp_undo ? '1' : '0'; ?>"
							/>
							<div class="gripmcp-approval-body">
								<p class="gripmcp-approval-action" id="gripmcp-approval-<?php echo esc_attr( $gripmcp_request_id ); ?>"><?php echo esc_html( \GripMCP\Approvals\Action_Summary::text_of( $gripmcp_request ) ); ?></p>
								<?php if ( '' !== $gripmcp_via ) : ?>
									<p class="gripmcp-approval-via"><?php echo esc_html( $gripmcp_via ); ?></p>
								<?php endif; ?>
								<p class="gripmcp-approval-meta">
									<?php
									// Only what the impact check found worth a look gets a
									// chip; a routine change is not dressed up as a risk.
									?>
									<?php if ( \GripMCP\Approvals\Impact_Check::HIGH === $gripmcp_level ) : ?>
										<span class="gripmcp-chip gripmcp-chip-bad"><?php echo esc_html( $gripmcp_impact['label'] ); ?></span>
									<?php elseif ( \GripMCP\Approvals\Impact_Check::MEDIUM === $gripmcp_level ) : ?>
										<span class="gripmcp-chip gripmcp-chip-warn"><?php echo esc_html( $gripmcp_impact['label'] ); ?></span>
									<?php endif; ?>
									<?php if ( \GripMCP\Approvals\Action_Summary::UNDO_YES === $gripmcp_undo ) : ?>
										<span class="gripmcp-chip gripmcp-chip-ok"><?php esc_html_e( 'Can be undone', 'gripmcp' ); ?></span>
									<?php elseif ( \GripMCP\Approvals\Action_Summary::UNDO_NO === $gripmcp_undo ) : ?>
										<span class="gripmcp-chip gripmcp-chip-muted"><?php esc_html_e( 'Cannot be undone', 'gripmcp' ); ?></span>
									<?php endif; ?>
									<?php
									// One run of text, so a narrow screen wraps it like a
									// sentence; each dot sticks to the fact before it.
									?>
									<span class="gripmcp-approval-facts">
										<span class="gripmcp-approval-fact"><?php echo esc_html( $gripmcp_asked ); ?></span>
										<?php if ( '' !== $gripmcp_ago ) : ?>
											<span class="gripmcp-approval-fact"><?php echo esc_html( $gripmcp_ago ); ?></span>
										<?php endif; ?>
										<span class="gripmcp-approval-fact<?php echo $gripmcp_left < 5 * MINUTE_IN_SECONDS ? ' is-soon' : ''; ?>"><?php echo esc_html( $gripmcp_expires ); ?></span>
									</span>
								</p>
								<p class="gripmcp-approval-result" hidden></p>
							</div>
							<a class="gripmcp-button-quiet gripmcp-approval-review" href="<?php echo esc_url( \GripMCP\Transport\Approval_Endpoint::page_url( $gripmcp_request_id, true ) ); ?>" aria-describedby="gripmcp-approval-<?php echo esc_attr( $gripmcp_request_id ); ?>">
								<?php esc_html_e( 'Review', 'gripmcp' ); ?>
								<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
				</form>
			</section>
		<?php endif; ?>
	</div>
	<?php endif; ?>
</div>
