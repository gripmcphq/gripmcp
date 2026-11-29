<?php
/**
 * Admin UI controller.
 *
 * Registers the settings screen, enqueues assets, and processes settings and
 * token form submissions (all nonce- and capability-guarded).
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Admin;

use GripMCP\Approvals\Approval_Gate;
use GripMCP\Approvals\Approval_Request;
use GripMCP\Auth\Token_Repository;
use GripMCP\Licensing\Plans;
use GripMCP\OAuth\Event_Log;
use GripMCP\Premium\Paid_Debug_Logging;
use GripMCP\OAuth\OAuth_Server;
use GripMCP\Settings;
use GripMCP\Support\Logger;
use GripMCP\Transport\Approval_Endpoint;
use GripMCP\Transport\Header_Check;
use GripMCP\Transport\Page_Assets;
use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const MENU_SLUG = 'gripmcp';
	private const CAPABILITY = 'manage_options';

	/**
	 * Switches the settings screen shows only some of the time: Require HTTPS
	 * where the site is not served over HTTPS, and the ones most sites never
	 * need, which stay on screen only while a site has them off. Each posts a
	 * marker when it is shown; one that was not shown keeps its stored value
	 * rather than reading as unticked. The paid version adds its own
	 * (conditional_switches()).
	 */
	private const CONDITIONAL_SWITCHES = array( 'require_https', 'oauth_allow_dcr', 'enable_progress_cards' );

	/**
	 * The three choices for destructive actions, as the two settings the rest
	 * of the plugin reads: allow_destructive, then require_approval. Approval
	 * supersedes allow_destructive wherever either is read, so "Ask me first"
	 * stores it as off.
	 */
	private const DESTRUCTIVE_MODES = array(
		'off'   => array( false, false ),
		'ask'   => array( false, true ),
		'allow' => array( true, false ),
	);

	/**
	 * Per-user transient holding what a form handler wants the next screen to
	 * say ("Settings saved.", "Token revoked." …), read once by render_page().
	 */
	private const NOTICE_KEY = 'gripmcp_admin_notice_';

	private Settings $settings;
	private Token_Repository $tokens;
	private Logger $logger;
	private OAuth_Server $oauth;

	/**
	 * The held calls the signed-in user can decide, once read for this
	 * request (the menu count and the screen share one read).
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $waiting = null;

	/**
	 * The tab the submitted form was on, read with the form's other fields,
	 * so redirect() opens the screen on it again.
	 */
	private string $tab = '';

	public function __construct( Settings $settings, Token_Repository $tokens, Logger $logger, OAuth_Server $oauth ) {
		$this->settings = $settings;
		$this->tokens   = $tokens;
		$this->logger   = $logger;
		$this->oauth    = $oauth;
	}

	/**
	 * Attach admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		// Last, so every submenu (Freemius adds its own late) is in place and
		// none of them copies the count into its own label.
		add_action( 'admin_menu', array( $this, 'add_waiting_count' ), PHP_INT_MAX );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_gripmcp_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_gripmcp_create_token', array( $this, 'handle_create_token' ) );
		add_action( 'admin_post_gripmcp_revoke_token', array( $this, 'handle_revoke_token' ) );
		add_action( 'admin_post_gripmcp_revoke_oauth', array( $this, 'handle_revoke_oauth' ) );
		add_action( 'admin_post_gripmcp_revoke_all_oauth', array( $this, 'handle_revoke_all_oauth' ) );
		add_action( 'admin_post_gripmcp_clear_oauth_log', array( $this, 'handle_clear_oauth_log' ) );
		add_action( 'admin_post_gripmcp_toggle_endpoint', array( $this, 'handle_toggle_endpoint' ) );
		add_filter( 'plugin_action_links_' . GRIPMCP_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Register the top-level menu.
	 */
	public function add_menu(): void {
		add_menu_page(
			__( 'GripMCP', 'gripmcp' ),
			__( 'GripMCP', 'gripmcp' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			$this->menu_icon(),
			80
		);

		// The first submenu item, named here rather than copied from the menu
		// title, so it never carries the count of waiting approvals.
		add_submenu_page( self::MENU_SLUG, __( 'GripMCP', 'gripmcp' ), __( 'GripMCP', 'gripmcp' ), self::CAPABILITY, self::MENU_SLUG );
	}

	/**
	 * Show how many held calls wait for this person on the GripMCP menu, the
	 * way WordPress counts comments waiting for moderation. The count goes on
	 * after the menu is registered: in the registered title it would change
	 * the hook names of every page under the menu.
	 */
	public function add_waiting_count(): void {
		global $menu;

		if ( ! current_user_can( self::CAPABILITY ) || ! is_array( $menu ) ) {
			return;
		}

		$count = count( $this->waiting_approvals() );

		if ( 0 === $count ) {
			return;
		}

		foreach ( $menu as $position => $item ) {
			if ( isset( $item[2] ) && self::MENU_SLUG === $item[2] ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- adds the count bubble to this plugin's own menu item, as core does for comments.
				$menu[ $position ][0] .= sprintf(
					' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>',
					$count,
					esc_html(
						sprintf(
							/* translators: %d: number of actions waiting for approval. */
							_n( '%d action waiting for approval', '%d actions waiting for approval', $count, 'gripmcp' ),
							$count
						)
					)
				);
				break;
			}
		}
	}

	/**
	 * Held calls the signed-in user can decide, newest first: the ones the
	 * approval page would let them approve or decline. None while the site
	 * is not holding calls (endpoint or approvals off), since every review
	 * link would then only say so.
	 *
	 * @return array<int, array<string, mixed>> Each entry carries its `id`.
	 */
	private function waiting_approvals(): array {
		if ( null !== $this->waiting ) {
			return $this->waiting;
		}

		$this->waiting = array();

		if ( ! $this->approvals_open() ) {
			return $this->waiting;
		}

		foreach ( Approval_Request::pending() as $request ) {
			if ( Approval_Request::seconds_left( $request ) > 0 && Approval_Endpoint::may_decide( $request ) ) {
				$this->waiting[] = $request;
			}
		}

		return $this->waiting;
	}

	/**
	 * Whether the site holds destructive calls for approval: the endpoint is
	 * on and destructive actions are set to "Ask me first".
	 */
	private function approvals_open(): bool {
		return $this->settings->is_enabled() && Approval_Gate::enabled();
	}

	/**
	 * The GripMCP screen's address, opening on a given tab.
	 *
	 * @param string $tab Tab to open, such as "approvals", or '' for the one
	 *                    the browser last showed.
	 */
	public static function screen_url( string $tab = '' ): string {
		$args = array( 'page' => self::MENU_SLUG );

		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The admin-menu icon: the brand mark as a base64 SVG data URI (the format
	 * WordPress sizes and state-styles correctly in the sidebar). Uses the
	 * menu-specific glyph — the mark alone, white on a transparent ground — so it
	 * reads on the dark admin sidebar; the full colored badge would flatten to a
	 * solid square at 20px. Falls back to a core dashicon if the bundled asset is
	 * unreadable, so the menu never breaks.
	 */
	private function menu_icon(): string {
		$svg = GRIPMCP_DIR . 'assets/img/gripmcp-menu.svg';

		if ( is_readable( $svg ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local bundled asset, not remote.
			$markup = file_get_contents( $svg );
			if ( false !== $markup && '' !== $markup ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required data-URI encoding for the menu icon.
				return 'data:image/svg+xml;base64,' . base64_encode( $markup );
			}
		}

		return 'dashicons-rest-api';
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param array<int, string> $links Existing links.
	 * @return array<int, string>
	 */
	public function action_links( array $links ): array {
		$url    = self::screen_url();
		$custom = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'gripmcp' ) . '</a>';
		array_unshift( $links, $custom );
		return $links;
	}

	/**
	 * Enqueue admin assets on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style( 'gripmcp-admin', GRIPMCP_URL . 'assets/css/admin.css', array(), Page_Assets::version( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'gripmcp-admin', GRIPMCP_URL . 'assets/js/admin.js', array(), Page_Assets::version( 'assets/js/admin.js' ), true );
	}

	/**
	 * Render the settings screen.
	 */
	public function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gripmcp' ) );
		}

		// Data for the view.
		$settings      = $this->settings->all();
		$tokens        = $this->tokens->all();
		$logs          = $this->logger->recent( 25 );
		$connections   = $this->oauth->storage()->list_connections();
		$endpoint      = Short_Endpoint::url();
		$short_url     = Short_Endpoint::is_enabled() ? home_url( '/' . Short_Endpoint::path() ) : '';
		// True only when the short URL is the one being advertised above.
		$short_active  = Short_Endpoint::is_available();
		// The short path is wanted but plain permalinks stop WordPress ever
		// seeing it — worth saying so rather than silently showing a long URL.
		$short_blocked = Short_Endpoint::is_enabled() && ! $short_active;
		$oauth_log     = Event_Log::read( 60 );
		$new_token     = get_transient( 'gripmcp_new_token_' . get_current_user_id() );
		if ( $new_token ) {
			delete_transient( 'gripmcp_new_token_' . get_current_user_id() );
		}
		// What the form just sent here wants said, shown once.
		$notice = get_transient( self::NOTICE_KEY . get_current_user_id() );
		$notice = is_array( $notice ) ? $notice : array();
		if ( ! empty( $notice ) ) {
			delete_transient( self::NOTICE_KEY . get_current_user_id() );
		}
		// The Approvals tab, and the requests waiting on it for this person.
		$approvals_open = $this->approvals_open();
		$approvals      = $this->waiting_approvals();
		// The report gathers from all over the site. compose() keeps each part's
		// failure to that part; this catch is the last resort, so the settings
		// screen always loads and the email still says what went wrong,
		// without the server's folder names.
		$header_state = Support_Report::HEADER_UNTESTED;
		try {
			$header_state = Support_Report::header_state( $oauth_log );
			$support      = ( new Support_Report( $this->settings, $header_state, $this->oauth->storage() ) )
				->compose( $logs, $oauth_log, $connections, $tokens );
		} catch ( \Throwable $e ) {
			$support = array(
				'blockers' => array(),
				'subject'  => Support_Report::subject(),
				'body'     => Support_Report::frame( 'GripMCP ' . GRIPMCP_VERSION . ' could not build its report: ' . Support_Report::failure( $e ) . "\n" ),
			);
		}
		$support_blockers = $support['blockers'];
		$support_subject  = $support['subject'];
		$support_message  = $support['body'];
		$header_stripped  = Support_Report::header_is_stripped( $header_state );
		// The page's script tests the header from the browser once the page
		// has loaded, so nothing here waits on a request.
		$header_test = Header_Check::browser_test();

		require GRIPMCP_DIR . 'includes/Admin/views/settings-page.php';
	}

	/**
	 * The switches the settings screen shows only some of the time: this
	 * plugin's, and the paid version's own on-by-default settings
	 * (Premium\Paid_Debug_Logging::SETTINGS).
	 *
	 * @return array<int, string>
	 */
	private static function conditional_switches(): array {
		$paid = class_exists( Paid_Debug_Logging::class ) ? array_keys( Paid_Debug_Logging::SETTINGS ) : array();

		return array_values( array_unique( array_merge( self::CONDITIONAL_SWITCHES, $paid ) ) );
	}

	/**
	 * Persist settings.
	 */
	public function handle_save_settings(): void {
		$fields = array(
			'enabled_groups'    => 'keys',
			'rendered_groups'   => 'keys',
			'logging_enabled'   => 'bool',
			'oauth_enabled'     => 'bool',
			'rendered_roles'    => 'bool',
			'allowed_roles'     => 'keys',
			'rendered_switches' => 'keys',
			'destructive_mode'  => 'key',
		);
		$conditional = self::conditional_switches();

		foreach ( array_merge( array_keys( Plans::SWITCH_PLANS ), $conditional ) as $key ) {
			$fields[ $key ] = 'bool';
		}

		$in = $this->verified_post( 'gripmcp_save_settings', $fields );

		$groups = $in['enabled_groups'] ?? array();

		// The screen only renders controls for the groups it knows about. Any
		// other group that is currently on — one a premium add-on registered,
		// say — had no checkbox to submit, so carry it across untouched rather
		// than silently switching it off.
		$rendered = $in['rendered_groups'] ?? array();

		if ( ! empty( $rendered ) ) {
			$current  = (array) $this->settings->get( 'enabled_groups', array() );
			$untouched = array_diff( $current, $rendered );
			$groups    = array_values( array_unique( array_merge( $groups, $untouched ) ) );
		}

		// Only what the screen shows is written. The request ceiling is no
		// longer on it, so a value a site chose before is left as it is, and
		// so is any conditional switch that was not on screen this time.
		// The endpoint switch is not here: it saves on its own, through
		// handle_toggle_endpoint().
		$values = array(
			'logging_enabled' => ! empty( $in['logging_enabled'] ),
			'oauth_enabled'   => ! empty( $in['oauth_enabled'] ),
			'enabled_groups'  => $groups,
		);

		// A switch for a plan this site is not on is shown as that plan, not
		// as a switch, so it is left as it was: it comes back as it was set
		// after an upgrade.
		foreach ( Plans::SWITCH_PLANS as $key => $needed ) {
			if ( Plans::allows( $needed ) ) {
				$values[ $key ] = ! empty( $in[ $key ] );
			}
		}

		// Who can connect: only roles that exist, never administrator (which
		// always can), and only when the screen showed the choice.
		if ( ! empty( $in['rendered_roles'] ) ) {
			$roles = $in['allowed_roles'] ?? array();

			$values['allowed_roles'] = array_values(
				array_diff( array_intersect( $roles, array_keys( wp_roles()->get_names() ) ), array( 'administrator' ) )
			);
		}

		$shown = $in['rendered_switches'] ?? array();

		foreach ( $conditional as $key ) {
			if ( in_array( $key, $shown, true ) ) {
				$values[ $key ] = ! empty( $in[ $key ] );
			}
		}

		// A missing or unknown choice leaves both settings as they are.
		$mode = $in['destructive_mode'] ?? '';

		if ( array_key_exists( $mode, self::DESTRUCTIVE_MODES ) ) {
			$values['allow_destructive'] = self::DESTRUCTIVE_MODES[ $mode ][0];
			$values['require_approval']  = self::DESTRUCTIVE_MODES[ $mode ][1];
		}

		$this->settings->update( $values );

		/**
		 * Fires after the settings screen is saved.
		 *
		 * @param array<string, mixed> $settings The settings now in force.
		 */
		do_action( 'gripmcp/settings_saved', $this->settings->all() );

		// Saving with every group unticked leaves a live endpoint that
		// advertises nothing. That is a legitimate thing to want, but from the
		// client side it is indistinguishable from a broken plugin — the
		// connector authenticates, reports success, and lists no tools — so it
		// is worth saying out loud rather than letting the person find out
		// through an assistant that has mysteriously gone useless.
		$redirect = array( 'updated' => '1' );
		if ( empty( $groups ) ) {
			$redirect['groups_empty'] = '1';
		}

		$this->redirect( $redirect );
	}

	/**
	 * Turn the endpoint on or off: the switch at the top of the screen. It
	 * has a form of its own, so a change elsewhere on the screen that has not
	 * been saved is never saved with it.
	 */
	public function handle_toggle_endpoint(): void {
		$in = $this->verified_post( 'gripmcp_toggle_endpoint', array( 'enabled' => 'bool' ) );

		$this->settings->update( array( 'enabled' => ! empty( $in['enabled'] ) ) );

		/** This action is documented in includes/Admin/Admin.php */
		do_action( 'gripmcp/settings_saved', $this->settings->all() );

		$this->redirect( array( 'updated' => '1' ) );
	}

	/**
	 * Create a token for the chosen user.
	 */
	public function handle_create_token(): void {
		$in = $this->verified_post(
			'gripmcp_create_token',
			array(
				'token_label' => 'text',
				'token_user'  => 'int',
				'token_ttl'   => 'key',
			)
		);

		$label   = $in['token_label'] ?? '';
		$user_id = $in['token_user'] ?? get_current_user_id();

		$target = get_userdata( $user_id );
		if ( ! $target ) {
			$this->redirect( array( 'token_error' => '1' ) );
		}

		// A token acts as the target user, so it needs the rule WordPress
		// applies to that user's Application Passwords and WooCommerce to its
		// API keys: you may edit that user. Whoever may edit a user can already
		// set their password, so a token gives nothing more. It also keeps a
		// site admin from minting one for a network super admin. (Comparing
		// capability lists refused every user: WordPress lists role names
		// among them, and an administrator does not "have" "subscriber".)
		if ( $user_id !== get_current_user_id() && ! current_user_can( 'edit_user', $user_id ) ) {
			$this->redirect( array( 'token_error' => '1' ) );
		}

		// A token for an account that may not connect would be refused on
		// every request; say so now instead.
		if ( ! $this->settings->user_may_connect( $target ) ) {
			$this->redirect( array( 'token_error' => 'role' ) );
		}

		// Expiry: 90 days unless another lifetime, or "never", is chosen.
		$ttl_map = array(
			'never' => 0,
			'30'    => 30 * DAY_IN_SECONDS,
			'90'    => 90 * DAY_IN_SECONDS,
			'365'   => 365 * DAY_IN_SECONDS,
		);
		$ttl_key = $in['token_ttl'] ?? '90';
		$ttl     = $ttl_map[ $ttl_key ] ?? 90 * DAY_IN_SECONDS;

		$created = $this->tokens->create( $user_id, $label ?: __( 'MCP token', 'gripmcp' ), $ttl );

		// Show the plaintext token exactly once, via a short-lived transient.
		set_transient( 'gripmcp_new_token_' . get_current_user_id(), $created['token'], 60 );

		$this->redirect( array( 'token_created' => '1' ) );
	}

	/**
	 * Revoke a token.
	 */
	public function handle_revoke_token(): void {
		$in = $this->verified_post( 'gripmcp_revoke_token', array( 'token_id' => 'text' ) );

		$id = $in['token_id'] ?? '';
		if ( '' !== $id ) {
			$this->tokens->revoke( $id );
		}

		$this->redirect( array( 'token_revoked' => '1' ) );
	}

	/**
	 * Revoke every token held by one OAuth client (optionally for one user).
	 */
	public function handle_revoke_oauth(): void {
		$in = $this->verified_post(
			'gripmcp_revoke_oauth',
			array(
				'client_id' => 'text',
				'user_id'   => 'int',
			)
		);

		$client_id = $in['client_id'] ?? '';
		$user_id   = $in['user_id'] ?? 0;

		$revoked = 0;
		if ( '' !== $client_id ) {
			$revoked = $this->oauth->storage()->revoke_client( $client_id, $user_id );
		}

		$this->redirect( array( 'oauth_revoked' => (string) $revoked ) );
	}

	/**
	 * Revoke every OAuth token issued by this site.
	 */
	public function handle_revoke_all_oauth(): void {
		$this->verified_post( 'gripmcp_revoke_all_oauth', array() );

		$revoked = $this->oauth->storage()->revoke_all();

		$this->redirect( array( 'oauth_revoked' => (string) $revoked ) );
	}

	/**
	 * Empty the OAuth event log.
	 */
	public function handle_clear_oauth_log(): void {
		$this->verified_post( 'gripmcp_clear_oauth_log', array() );
		Event_Log::clear();
		$this->redirect( array( 'oauth_log_cleared' => '1' ) );
	}

	/**
	 * Check the capability and the form's nonce, or die; then read the
	 * posted fields the handler uses, each sanitized by its kind. Nothing
	 * else in $_POST is read.
	 *
	 * @param string                $action Nonce action.
	 * @param array<string, string> $fields Field name => kind: 'text', 'key',
	 *                                      'int', 'bool', or 'keys' (a list of keys).
	 * @return array<string, mixed> The fields that were sent.
	 */
	private function verified_post( string $action, array $fields ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'gripmcp' ) );
		}
		check_admin_referer( $action );

		// The tab the form was sent from (admin.js adds it to every form),
		// so the screen opens on it again, as on the switch at the top.
		$tab       = isset( $_POST['gripmcp_tab'] ) ? sanitize_key( wp_unslash( $_POST['gripmcp_tab'] ) ) : '';
		$this->tab = 1 === preg_match( '/^[a-z]{1,20}$/', $tab ) ? $tab : '';

		$in = array();
		foreach ( $fields as $key => $kind ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				continue;
			}

			switch ( $kind ) {
				case 'bool':
					$in[ $key ] = ! empty( $_POST[ $key ] );
					break;
				case 'int':
					$in[ $key ] = is_array( $_POST[ $key ] ) ? 0 : (int) $_POST[ $key ];
					break;
				case 'key':
					$in[ $key ] = is_array( $_POST[ $key ] ) ? '' : sanitize_key( wp_unslash( $_POST[ $key ] ) );
					break;
				case 'keys':
					$in[ $key ] = is_array( $_POST[ $key ] ) ? array_map( 'sanitize_key', wp_unslash( $_POST[ $key ] ) ) : array();
					break;
				default:
					$in[ $key ] = is_array( $_POST[ $key ] ) ? '' : sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		return $in;
	}

	/**
	 * Redirect back to the settings screen, on the tab the form was sent
	 * from. What the screen should say goes in a per-user transient, read
	 * once by render_page(), rather than in the address.
	 *
	 * @param array<string, string> $notice What happened, e.g. 'updated' => '1'.
	 */
	private function redirect( array $notice ): void {
		if ( ! empty( $notice ) ) {
			set_transient( self::NOTICE_KEY . get_current_user_id(), $notice, 60 );
		}

		$args = array( 'page' => self::MENU_SLUG );
		if ( '' !== $this->tab ) {
			$args['tab'] = $this->tab;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
