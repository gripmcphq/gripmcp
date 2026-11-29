<?php
/**
 * Tool: wp_options_get — read site settings.
 *
 * A denylist protects credentials, security keys, and anything that could break
 * site access (site URL changes are the classic way to lock yourself out).
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Options;

use GripMCP\Licensing\Plans;
use GripMCP\Support\Option_Names;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Options_Get_Tool extends Abstract_Tool {

	/**
	 * Options that are never exposed or writable.
	 */
	public const PROTECTED_OPTIONS = array(
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'default_role',
		'auth_key',
		'auth_salt',
		'secure_auth_key',
		'secure_auth_salt',
		'logged_in_key',
		'logged_in_salt',
		'nonce_key',
		'nonce_salt',
		'gripmcp_settings',
		'gripmcp_tokens',
		'gripmcp_tokens_used',
		// The pending-approval index. Editing it through the options tool would
		// let an assistant tamper with the record of what it asked to do.
		'gripmcp_approvals_index',
		// The paid version's temporary logging state, written only by its own
		// tool under the owner's setting, and the recorded crashes.
		'gripmcp_debug_logging',
		'gripmcp_crashes',
		'active_plugins',
		// The confirmation code of a pending admin email change, which
		// WordPress emails to the new address and never shows.
		'adminhash',
	);

	/**
	 * Commonly useful settings, offered as a starting point.
	 */
	private const COMMON_OPTIONS = array(
		'blogname',
		'blogdescription',
		'posts_per_page',
		'date_format',
		'time_format',
		'start_of_week',
		'timezone_string',
		'permalink_structure',
		'default_category',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'blog_public',
		'comment_registration',
		'default_comment_status',
		'thumbnail_size_w',
		'thumbnail_size_h',
	);

	public function get_name(): string {
		return 'wp_options_get';
	}

	public function get_title(): string {
		return __( 'Get site options', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Read WordPress settings such as site title, tagline, posts per page, date format, permalink structure, and homepage configuration. Omit "names" to get a set of common settings. Security keys and credentials are never returned: a setting whose name holds "key", "salt", "secret", "password", "token" or "license" is refused, and a setting named with another password word ("mailserver_pass", "smtp_pwd"), or a password, API key or other secret inside a plugin\'s settings, is shown as "[redacted]". Read-only.', 'gripmcp' ) . self::change_note();
	}

	public function get_group(): string {
		return 'options';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'names' => array(
					'type'        => 'array',
					'description' => __( 'Specific option names to read. Defaults to a set of common settings.', 'gripmcp' ),
					'items'       => array( 'type' => 'string' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'manage_options';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$names = ! empty( $arguments['names'] ) && is_array( $arguments['names'] )
			? array_map( 'strval', $arguments['names'] )
			: self::COMMON_OPTIONS;

		$values  = array();
		$blocked = array();
		$hidden  = array();
		$inexact = array();

		foreach ( $names as $name ) {
			$name = trim( $name );
			if ( '' === $name ) {
				continue;
			}

			// Checked on the name and on the stored row the database matches
			// it to, which is read only by its exact name.
			$check = self::name_problem( $name, false );
			if ( 'protected' === $check['problem'] ) {
				$blocked[] = $name;
				continue;
			}
			if ( 'inexact' === $check['problem'] ) {
				$inexact[ $name ] = $check['stored'];
				continue;
			}

			$value = get_option( $name, null );

			// Skip very large serialized blobs; they blow up the response.
			if ( is_string( $value ) && strlen( $value ) > 8192 ) {
				$values[ $name ] = sprintf(
					/* translators: %d: size in bytes. */
					__( '(omitted: %d bytes)', 'gripmcp' ),
					strlen( $value )
				);
				continue;
			}

			// WordPress stores the site title and tagline HTML-escaped
			// ("&#039;" for an apostrophe); they are given as a person reads
			// them, and the paid settings tool stores them the same way again.
			if ( is_string( $value ) && in_array( $name, array( 'blogname', 'blogdescription' ), true ) ) {
				$value = Post_Presenter::decoded( $value );
			}

			// A plugin's credentials inside its settings (a gateway's secret
			// key, an SMTP password) never leave the site, and neither does a
			// setting whose own name is a password's ("mailserver_pass").
			$values[ $name ] = Secret_Values::redact_setting( $name, $value, $hidden );
		}

		$payload = array( 'options' => $values );
		if ( ! empty( $blocked ) ) {
			$payload['protected'] = $blocked;
		}

		$summary = sprintf(
			/* translators: %d: option count. */
			__( 'Returned %d options.', 'gripmcp' ),
			count( $values )
		);

		if ( ! empty( $hidden ) ) {
			$payload['redacted'] = $hidden;
			$summary            .= ' ' . sprintf(
				self::can_change()
					/* translators: %s: setting paths, e.g. "wp_mail_smtp.smtp.pass". */
					? __( 'Secrets are shown as "[redacted]" and never leave the site: %s. To change other parts of one of these settings, send it back with "[redacted]" left in place, and the stored secret is kept.', 'gripmcp' )
					/* translators: %s: setting paths, e.g. "wp_mail_smtp.smtp.pass". */
					: __( 'Secrets are shown as "[redacted]" and never leave the site: %s.', 'gripmcp' ),
				implode( ', ', array_slice( $hidden, 0, 20 ) )
			);
		}

		if ( ! empty( $inexact ) ) {
			$payload['not_exact'] = $inexact;
			$summary             .= ' ' . self::inexact_note( $inexact, false );
		}

		return $this->data( $payload, $summary );
	}

	/**
	 * Whether this plan has the tool that changes settings (wp_options_set,
	 * Creator and up). The plugin from WordPress.org reads settings only.
	 */
	private static function can_change(): bool {
		return Plans::tool_allowed( 'wp_options_set' );
	}

	/**
	 * What the description adds about changing a setting, with a leading
	 * space.
	 */
	private static function change_note(): string {
		return ' ' . ( self::can_change()
			? __( 'Send a setting back with "[redacted]" left in place and the stored secret is kept.', 'gripmcp' )
			: __( 'GripMCP does not change site settings here: to change one, tell the person which screen under Settings in wp-admin holds it.', 'gripmcp' ) );
	}

	/**
	 * Why names that reach a setting spelled differently were left alone,
	 * for wp_options_get and wp_options_set.
	 *
	 * @param array<string, string> $inexact Name sent => stored name.
	 * @param bool                  $write   Whether the call changes settings.
	 */
	public static function inexact_note( array $inexact, bool $write ): string {
		$pairs = array();
		foreach ( $inexact as $sent => $stored ) {
			$pairs[] = sprintf(
				/* translators: 1: name sent, 2: name of the stored setting. */
				__( '"%1$s" is "%2$s"', 'gripmcp' ),
				$sent,
				$stored
			);
		}

		return sprintf(
			$write
				/* translators: %s: names sent, each with the stored setting's name, e.g. '"Blogname" is "blogname"'. */
				? __( 'Not changed: no setting has exactly the name sent, and the database matches each such name to a setting spelled differently (%s). Send it again with the exact name.', 'gripmcp' )
				/* translators: %s: names sent, each with the stored setting's name, e.g. '"Blogname" is "blogname"'. */
				: __( 'Not read: no setting has exactly the name asked for, and the database matches each such name to a setting spelled differently (%s). Ask again with the exact name.', 'gripmcp' ),
			implode( '; ', $pairs )
		);
	}

	/**
	 * Whether an option is protected from reading/writing.
	 *
	 * @param string $name Option name.
	 */
	public static function is_protected_option( string $name ): bool {
		// As the database compares names: "défault_role" or "DEFAULT_ROLE"
		// is the default_role row to get_option() and update_option().
		$name = Option_Names::folded( $name );

		if ( in_array( $name, array_map( 'strtolower', self::PROTECTED_OPTIONS ), true ) ) {
			return true;
		}

		// GripMCP's own state (tokens, approvals, task cards, OAuth log, theme
		// drafts, upload sessions) is changed only through its own code paths.
		foreach ( array( 'gripmcp_', '_transient_gripmcp_', '_transient_timeout_gripmcp_' ) as $own ) {
			if ( 0 === strpos( $name, $own ) ) {
				return true;
			}
		}

		// Freemius keeps the licence, the plan GripMCP reads and the install's
		// secret key in fs_accounts, and the rest of its state under fs_, for
		// every plugin on the site that uses it.
		if ( 0 === strpos( $name, 'fs_' ) ) {
			return true;
		}

		// Never expose anything that looks like a credential.
		foreach ( array( 'key', 'salt', 'secret', 'password', 'token', 'api_key', 'license' ) as $needle ) {
			if ( false !== strpos( $name, $needle ) ) {
				return true;
			}
		}

		/**
		 * Filter whether an option is protected from MCP access.
		 *
		 * @param bool   $protected Whether protected.
		 * @param string $name      Option name.
		 */
		return (bool) apply_filters( 'gripmcp/is_protected_option', false, $name );
	}

	/**
	 * Whether an option may be read but never written or deleted. These are
	 * safe to look at but rewriting them bypasses a WordPress control: the
	 * role table (granting a role every capability is a lasting backdoor that
	 * survives token revocation), the cron queue, the active theme, which
	 * has its own tool with its own checks, and where uploads are kept: the
	 * file tools' "uploads" folder is wherever upload_path points, so set to
	 * the site's root it would open wp-config.php to them. WordPress itself
	 * has not shown these two since 3.5 unless a site already set them.
	 * Also the pending admin email change (new_admin_email), which, like
	 * admin_email, the person changes under Settings → General, and on
	 * multisite the pending invitations (new_user_<key>): opening
	 * /newbloguser/<key>/ adds the user an invitation names to the site with
	 * the role it names, so one written here would grant a role without the
	 * approval wp_users_save asks for. Single sites never read those.
	 * And the plugins' uninstall callbacks (uninstall_plugins), which
	 * WordPress calls when a plugin is deleted.
	 *
	 * @param string $name Option name.
	 */
	public static function is_write_protected_option( string $name ): bool {
		if ( self::is_protected_option( $name ) || self::is_role_table( $name ) ) {
			return true;
		}

		$folded = Option_Names::folded( $name );
		$fixed  = array( 'cron', 'template', 'stylesheet', 'db_version', 'initial_db_version', 'upload_path', 'upload_url_path', 'new_admin_email', 'uninstall_plugins' );

		return in_array( $folded, $fixed, true ) || ( is_multisite() && 0 === strpos( $folded, 'new_user_' ) );
	}

	/**
	 * What stops a setting being read, or with $write changed, through the
	 * name given, checked on the name as the database compares it and on
	 * the stored row it reaches: "protected" (never read or changed),
	 * "read_only" (read, never changed), "inexact" (the row the database
	 * matches is named differently, "Blogname" for blogname; used by its
	 * exact name only, so every check sees the name that is written),
	 * "unchecked" (no such setting, and a new one is not created under a
	 * name GripMCP cannot compare as the database does), or "" when nothing
	 * does. "stored" is the stored row's name, or "" when there is none.
	 *
	 * @param string $name  Option name.
	 * @param bool   $write Whether the setting would be changed or deleted.
	 * @return array{problem: string, stored: string}
	 */
	public static function name_problem( string $name, bool $write ): array {
		$name    = trim( $name );
		$problem = self::protection( $name, $write );

		if ( '' !== $problem ) {
			return array(
				'problem' => $problem,
				'stored'  => '',
			);
		}

		$stored = Option_Names::stored_option( $name );

		if ( '' === $stored ) {
			$problem = $write && ! Option_Names::checkable( $name ) ? 'unchecked' : '';
		} elseif ( $stored !== $name ) {
			$problem = self::protection( $stored, $write );
			$problem = '' === $problem ? 'inexact' : $problem;
		}

		return array(
			'problem' => $problem,
			'stored'  => $stored,
		);
	}

	/**
	 * "protected", "read_only" (with $write) or "" for a name.
	 *
	 * @param string $name  Option name.
	 * @param bool   $write Whether the setting would be changed or deleted.
	 */
	private static function protection( string $name, bool $write ): string {
		if ( self::is_protected_option( $name ) ) {
			return 'protected';
		}

		return $write && self::is_write_protected_option( $name ) ? 'read_only' : '';
	}

	/**
	 * Whether an option is a role table ({prefix}user_roles, for any blog on
	 * multisite), which maps every role to its capabilities.
	 *
	 * @param string $name Option name.
	 */
	public static function is_role_table( string $name ): bool {
		global $wpdb;

		$name = Option_Names::folded( $name );

		return 0 === strpos( $name, Option_Names::folded( $wpdb->base_prefix ) ) && '_user_roles' === substr( $name, -11 );
	}
}
