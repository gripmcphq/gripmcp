<?php
/**
 * Role assignment guard.
 *
 * Single source of truth for "may this caller hand out this role?". Both
 * Users_Save_Tool and the WP-CLI `user create` path use it, so neither can
 * assign a role the caller is not entitled to grant. Every code path that
 * assigns a role must go through here.
 *
 * The rule is simple and deliberately strict: you may only assign a role whose
 * every granted capability you already hold yourself. That makes horizontal and
 * vertical escalation impossible without weakening the caller's own account
 * first, which requires a capability they by definition do not have. On top
 * of it come WordPress's own checks (promote_user, editable roles), and
 * can_edit_account() keeps an account with access the caller lacks out of
 * reach altogether.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

final class Role_Guard {

	/**
	 * Whether $context may assign $role, optionally to a specific user.
	 *
	 * @param string          $role    Role slug.
	 * @param Request_Context $context Calling context.
	 * @param int             $target  Target user id, or 0 when creating a new user.
	 * @return true|\WP_Error
	 */
	public static function can_assign( string $role, Request_Context $context, int $target = 0 ) {
		$role = sanitize_key( $role );

		if ( '' === $role ) {
			return new \WP_Error(
				'gripmcp_invalid_role',
				__( 'A role must be specified.', 'gripmcp' )
			);
		}

		$role_object = get_role( $role );
		if ( ! $role_object ) {
			return new \WP_Error(
				'gripmcp_invalid_role',
				sprintf(
					/* translators: %s: available roles. */
					__( 'Unknown role. Available roles: %s.', 'gripmcp' ),
					implode( ', ', array_keys( wp_roles()->get_names() ) )
				)
			);
		}

		// Changing your own role is a classic escalation path.
		if ( $target > 0 && $target === $context->user_id() ) {
			return new \WP_Error(
				'gripmcp_forbidden',
				__( 'You cannot change your own role.', 'gripmcp' )
			);
		}

		// WordPress's own two checks, as wp-admin and the REST API make them:
		// changing someone's role takes promote_user for that user, and only
		// the roles WordPress lets this account hand out may be given.
		// WooCommerce narrows the second for shop managers to customers.
		if ( $target > 0 && ! $context->user_can( 'promote_user', $target ) ) {
			return new \WP_Error(
				'gripmcp_forbidden',
				__( 'You do not have permission to change this user\'s role.', 'gripmcp' )
			);
		}

		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		if ( ! array_key_exists( $role, get_editable_roles() ) ) {
			return new \WP_Error(
				'gripmcp_forbidden',
				sprintf(
					/* translators: %s: role. */
					__( 'You cannot assign the "%s" role: WordPress does not let your account give it to anyone.', 'gripmcp' ),
					$role
				)
			);
		}

		// The assigner must already hold every capability the role grants:
		// either now, or through their own roles. The second covers a
		// capability that is switched off for everyone at run time, as
		// "manage_links" is while the Link Manager is off. The role being
		// assigned is switched off in the same way, so nothing is gained.
		$own = $context->user()->allcaps;

		foreach ( array_keys( array_filter( $role_object->capabilities ) ) as $capability ) {
			if ( empty( $own[ $capability ] ) && ! $context->user_can( (string) $capability ) ) {
				return new \WP_Error(
					'gripmcp_forbidden',
					sprintf(
						/* translators: 1: role, 2: capability. */
						__( 'You cannot assign the "%1$s" role because it grants the "%2$s" capability, which you do not have.', 'gripmcp' ),
						$role,
						$capability
					)
				);
			}
		}

		return true;
	}

	/**
	 * Whether $context may change an existing account at all: not one that
	 * has admin-level access the caller lacks. WordPress maps edit_user to
	 * edit_users on a single site, with no rank between accounts, so without
	 * this an account given edit_users could take over an administrator by
	 * changing their email. The rule is the one roles follow above: nothing
	 * is done to an account with access the caller does not hold.
	 *
	 * @param int             $target  Account being changed.
	 * @param Request_Context $context Calling context.
	 * @return true|\WP_Error
	 */
	public static function can_edit_account( int $target, Request_Context $context ) {
		$user = get_userdata( $target );

		if ( ! $user instanceof \WP_User || $target === $context->user_id() ) {
			return true;
		}

		foreach ( Admin_Access::CAPABILITIES as $capability ) {
			if ( user_can( $user, $capability ) && ! $context->user_can( $capability ) ) {
				return new \WP_Error(
					'gripmcp_forbidden',
					sprintf(
						/* translators: %s: capability. */
						__( 'You cannot change this account: it has access you do not have (the "%s" capability).', 'gripmcp' ),
						$capability
					)
				);
			}
		}

		return true;
	}
}
