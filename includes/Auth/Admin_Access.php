<?php
/**
 * Admin-level access: which accounts have it, and which account changes
 * give it, take it away, or let someone else take an account that has it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * An assistant that reads a web page, an email or a comment can be talked
 * into acting on it. Creating an administrator for an attacker, or pointing
 * an administrator's email at the attacker's address (a password reset then
 * hands over the account), takes one call and deletes nothing, so the
 * "Destructive actions" setting never saw it. These changes now follow that
 * setting too: held for approval on "Ask me first", refused on "Off".
 *
 * Only the changes that cross that line count. Creating an editor, author,
 * contributor, subscriber or customer, or fixing an ordinary user's email,
 * is routine and is never held.
 */
final class Admin_Access {

	/**
	 * Capabilities that let an account take over the site or its takings:
	 * change its settings, manage its users, install or change code, or run
	 * the shop (a shop manager can change where payments go). Editors,
	 * authors, contributors, subscribers and customers have none of them.
	 */
	public const CAPABILITIES = array(
		'manage_options',
		'promote_users',
		'create_users',
		'edit_users',
		'delete_users',
		'remove_users',
		'activate_plugins',
		'install_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_plugins',
		'install_themes',
		'update_themes',
		'delete_themes',
		'edit_themes',
		'edit_files',
		'update_core',
		'unfiltered_upload',
		'manage_network',
		'manage_network_users',
		'manage_network_options',
		'manage_sites',
		'manage_woocommerce',
	);

	/**
	 * Whether a role carries admin-level access. An unknown role does not.
	 *
	 * @param string $role Role slug.
	 */
	public static function role_has( string $role ): bool {
		$object = get_role( sanitize_key( $role ) );

		if ( ! $object ) {
			return false;
		}

		foreach ( self::CAPABILITIES as $capability ) {
			if ( ! empty( $object->capabilities[ $capability ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a user has admin-level access now, through a role, a
	 * capability of their own, or being a network's super admin.
	 *
	 * @param int $user_id User id.
	 */
	public static function user_has( int $user_id ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		if ( is_multisite() && is_super_admin( $user_id ) ) {
			return true;
		}

		foreach ( self::CAPABILITIES as $capability ) {
			if ( user_can( $user, $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What an account change does to admin-level access, or null when it
	 * leaves it alone.
	 *
	 * Takes the arguments as wp_users_save names them; WP-CLI and REST
	 * calls are read into the same shape. "roles" may stand in for "role".
	 * A new account given no role gets the site's default role, as
	 * wp_insert_user() gives it.
	 *
	 * @param array<string, mixed> $arguments id (0 or absent to create), username, role or roles, email, password.
	 * @return array{user_id:int, username:string, before:array<int, string>, after:array<int, string>|null, grants:bool, removes:bool, email:string, password:bool}|null
	 *         before: the roles it has now; after: the roles it is given, or
	 *         null when they do not change; email: the new address, or '' when
	 *         it does not change on an account with admin-level access;
	 *         password: whether such an account's password is set.
	 */
	public static function of_arguments( array $arguments ): ?array {
		$user_id = isset( $arguments['id'] ) && is_numeric( $arguments['id'] ) ? (int) $arguments['id'] : 0;
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( $user_id > 0 && ! $user instanceof \WP_User ) {
			return null;
		}

		$before = $user instanceof \WP_User ? array_values( array_map( 'strval', (array) $user->roles ) ) : array();
		$after  = self::roles_in( $arguments );

		if ( null === $after && 0 === $user_id ) {
			$after = array( sanitize_key( (string) get_option( 'default_role', 'subscriber' ) ) );
		}

		if ( null !== $after && 0 !== $user_id && self::same( $before, $after ) ) {
			$after = null;
		}

		$grants  = false;
		$removes = false;

		if ( null !== $after ) {
			foreach ( $after as $role ) {
				$grants = $grants || ( ! in_array( $role, $before, true ) && self::role_has( $role ) );
			}
			foreach ( $before as $role ) {
				$removes = $removes || ( ! in_array( $role, $after, true ) && self::role_has( $role ) );
			}
		}

		// The email and password of an account that has admin-level access:
		// whoever controls either can sign in as it.
		$privileged = $user_id > 0 && self::user_has( $user_id );
		$email      = '';
		$password   = false;

		if ( $privileged && $user instanceof \WP_User ) {
			$sent = isset( $arguments['email'] ) && is_string( $arguments['email'] ) ? trim( $arguments['email'] ) : '';

			if ( '' !== $sent && strtolower( $sent ) !== strtolower( (string) $user->user_email ) ) {
				$email = $sent;
			}

			$password = isset( $arguments['password'] ) && ( true === $arguments['password'] || ( is_string( $arguments['password'] ) && '' !== $arguments['password'] ) );
		}

		if ( ! $grants && ! $removes && '' === $email && ! $password ) {
			return null;
		}

		return array(
			'user_id'  => $user_id,
			'username' => isset( $arguments['username'] ) && is_string( $arguments['username'] ) ? $arguments['username'] : '',
			'before'   => $before,
			'after'    => $after,
			'grants'   => $grants,
			'removes'  => $removes,
			'email'    => $email,
			'password' => $password,
		);
	}

	/**
	 * An account's roles and email as a fingerprint, taken when a change to
	 * it is held and again when it is approved: if either changed in
	 * between, the approval no longer describes what would happen. The
	 * password hash is left out, since WordPress rehashes it at sign-in.
	 *
	 * @param int $user_id User id.
	 */
	public static function account_state( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( ! $user instanceof \WP_User ) {
			return '';
		}

		$roles = array_values( array_map( 'strval', (array) $user->roles ) );
		sort( $roles );

		return md5( $user_id . '|' . implode( ',', $roles ) . '|' . strtolower( (string) $user->user_email ) );
	}

	/**
	 * The capability someone needs to approve a held account change: what
	 * WordPress asks for the same change in wp-admin.
	 *
	 * @param array<string, mixed> $change From of_arguments().
	 */
	public static function approval_capability( array $change ): string {
		if ( 0 === (int) $change['user_id'] ) {
			return 'create_users';
		}

		return null !== $change['after'] ? 'promote_users' : 'edit_users';
	}

	/**
	 * Role names as WordPress shows them ("Administrator, Shop manager").
	 *
	 * @param array<int, string> $roles Role slugs.
	 */
	public static function role_names( array $roles ): string {
		$names = wp_roles()->get_names();
		$shown = array();

		foreach ( $roles as $role ) {
			$shown[] = isset( $names[ $role ] ) ? translate_user_role( (string) $names[ $role ] ) : (string) $role;
		}

		return implode( ', ', $shown );
	}

	/**
	 * The refusal while "Destructive actions" is off and approvals are not
	 * asked for, the same from every tool and route.
	 */
	public static function off_message(): string {
		return __( 'This changes who has admin-level access to the site: it creates an account with an administrator\'s or shop manager\'s access, changes such a role, or changes the email address or password of an account that has one. Changes like this follow the "Destructive actions" setting, which is off on this site. An administrator can set it to "Ask me first" to approve each one, or to "Allow", under GripMCP → Permissions, then retry — no reconnection needed.', 'gripmcp' );
	}

	/**
	 * The roles a change gives the account, or null when it sets none.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, string>|null
	 */
	private static function roles_in( array $arguments ): ?array {
		if ( isset( $arguments['roles'] ) ) {
			$roles = is_array( $arguments['roles'] ) ? $arguments['roles'] : wp_parse_list( (string) $arguments['roles'] );
		} elseif ( isset( $arguments['role'] ) && is_string( $arguments['role'] ) && '' !== trim( $arguments['role'] ) ) {
			$roles = array( $arguments['role'] );
		} else {
			return null;
		}

		$roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', array_filter( $roles, 'is_scalar' ) ) ) ) ) );

		// An empty list sets nothing: core's REST API ignores "roles": [].
		return empty( $roles ) ? null : $roles;
	}

	/**
	 * Whether two role lists hold the same roles, in any order.
	 *
	 * @param array<int, string> $a Roles.
	 * @param array<int, string> $b Roles.
	 */
	private static function same( array $a, array $b ): bool {
		sort( $a );
		sort( $b );

		return $a === $b;
	}
}
