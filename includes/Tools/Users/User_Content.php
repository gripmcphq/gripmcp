<?php
/**
 * What a user owns, what deleting them does to it, and the question to ask
 * before anyone decides.
 *
 * WordPress never deletes a user who owns content without asking what should
 * happen to it: wp-admin makes the person pick "Delete all content" or
 * "Attribute all content to", and the REST API refuses a delete without
 * "reassign". GripMCP asks the same question, through the assistant, before a
 * user delete is held for approval or run, on every route that can do it: the
 * dedicated tool, WP-CLI and the REST API. "Delete this user" alone is not an
 * answer to it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Users;

use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

final class User_Content {

	/**
	 * Most users suggested as the one to receive the content.
	 */
	private const CANDIDATE_LIMIT = 8;

	/**
	 * How many items a user owns: anything with them as author, except
	 * revisions, menu items, autosaves and other internal records.
	 *
	 * @param int $id User id.
	 */
	public static function owned( int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND post_type NOT IN ( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache' ) AND post_status <> 'auto-draft'",
				$id
			)
		);
	}

	/**
	 * What wp_delete_user() without a reassign does to a user's content: how
	 * many items go to the trash and how many are deleted for good. It calls
	 * wp_delete_post() without force on every item of the post types that are
	 * deleted with their author, so the trash rule is wp_delete_post()'s:
	 * posts and pages go to the trash, media and other types are deleted.
	 *
	 * @param int $id User id.
	 * @return array{0:int, 1:int} Trashed, deleted.
	 */
	public static function fate( int $id ): array {
		global $wpdb;

		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( $type->delete_with_user || ( null === $type->delete_with_user && post_type_supports( $type->name, 'author' ) ) ) {
				$types[] = $type->name;
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as wp_delete_user() applies it.
		$types = array_values( array_diff( (array) apply_filters( 'post_types_to_delete_with_user', $types, $id ), array( 'revision' ) ) );

		if ( empty( $types ) ) {
			return array( 0, 0 );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list is placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_type, post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_author = %d AND post_status <> 'auto-draft' AND post_type IN ( {$placeholders} ) GROUP BY post_type, post_status", array_merge( array( $id ), $types ) ) );

		$trashed = 0;
		$deleted = 0;
		foreach ( (array) $rows as $row ) {
			if ( self::trashes( (string) $row->post_type, (string) $row->post_status ) ) {
				$trashed += (int) $row->n;
			} else {
				$deleted += (int) $row->n;
			}
		}

		return array( $trashed, $deleted );
	}

	/**
	 * Refuse a user delete that does not say what happens to the content the
	 * user owns, and one that says it in a way that cannot work.
	 *
	 * Called before a delete is held for approval, so the person is asked the
	 * question first and the approval page then shows the answer they gave.
	 *
	 * @param int             $id             User being deleted.
	 * @param int             $reassign       User to receive the content, or 0.
	 * @param bool            $delete_content Whether the person chose to delete the content.
	 * @param string          $route          tool|cli|rest: how the call is made, for the wording of the answer.
	 * @param Request_Context $context        Requesting connection.
	 * @return true|\WP_Error
	 */
	public static function require_choice( int $id, int $reassign, bool $delete_content, string $route, Request_Context $context ) {
		if ( $reassign > 0 && $delete_content ) {
			return new \WP_Error(
				'gripmcp_invalid_argument',
				__( 'Choose one: give the user\'s content to another user, or delete it. Both were asked for, so nothing was done.', 'gripmcp' )
			);
		}

		if ( $reassign > 0 ) {
			if ( $reassign === $id ) {
				return new \WP_Error( 'gripmcp_invalid_argument', __( 'Content cannot be given to the user being deleted. Choose a different user to receive it.', 'gripmcp' ) );
			}
			// wp_delete_user() does not check this itself: content given to a
			// user who does not exist would be left with no author at all.
			if ( ! get_userdata( $reassign ) instanceof \WP_User ) {
				return new \WP_Error( 'gripmcp_invalid_argument', __( 'The user chosen to receive the content does not exist. Choose an existing user.', 'gripmcp' ) );
			}
			return true;
		}

		if ( $delete_content ) {
			return true;
		}

		$owned = self::owned( $id );
		if ( 0 === $owned ) {
			return true;
		}

		return new \WP_Error( 'gripmcp_content_choice', self::question( $id, $owned, $route, $context ) );
	}

	/**
	 * The question for the assistant to put to the person, with the two
	 * answers, what each one does, and how to send it.
	 *
	 * @param int             $id      User being deleted.
	 * @param int             $owned   Items they own.
	 * @param string          $route   tool|cli|rest.
	 * @param Request_Context $context Requesting connection.
	 */
	private static function question( int $id, int $owned, string $route, Request_Context $context ): string {
		list( $trashed, $deleted ) = self::fate( $id );

		$lines = array(
			sprintf(
				/* translators: 1: user name and id, e.g. '"Ann" (#5)', 2: number of items. */
				_n( 'The user %1$s owns %2$d item (a post, page, media file or similar). Like WordPress itself, GripMCP does not delete a user who owns content without asking what should happen to it. Nothing has been changed. Ask the person which they want:', 'The user %1$s owns %2$d items (posts, pages, media files and similar). Like WordPress itself, GripMCP does not delete a user who owns content without asking what should happen to it. Nothing has been changed. Ask the person which they want:', $owned, 'gripmcp' ),
				self::name( $id ),
				$owned
			),
		);

		// Option 1: attribute all content to another user.
		$attribute = __( '1. Attribute all content to another user. Nothing is lost; it all moves to them as it is.', 'gripmcp' );
		$names     = self::candidates( $id, $context );
		if ( '' !== $names ) {
			/* translators: %s: list of users, e.g. '"Ann" (#1, Administrator), "Bo" (#3, Editor)'. */
			$attribute .= ' ' . sprintf( __( 'Users who could receive it: %s.', 'gripmcp' ), $names );
		}
		$attribute .= ' ' . self::how( $route, 'reassign' );
		$lines[]    = $attribute;

		// Option 2: delete all content, saying exactly what that means.
		$parts = array();
		if ( $trashed > 0 ) {
			/* translators: %d: number of posts and pages. */
			$parts[] = sprintf( _n( '%d post or page goes to the trash, leaving the site', '%d posts and pages go to the trash, leaving the site', $trashed, 'gripmcp' ), $trashed );
		}
		if ( $deleted > 0 ) {
			/* translators: %d: number of items. */
			$parts[] = sprintf( _n( '%d item (such as an uploaded image) is deleted permanently', '%d items (such as uploaded images) are deleted permanently', $deleted, 'gripmcp' ), $deleted );
		}
		$delete = __( '2. Delete all content.', 'gripmcp' );
		if ( ! empty( $parts ) ) {
			/* translators: %s: what happens, e.g. "3 posts and pages go to the trash, leaving the site". */
			$delete .= ' ' . sprintf( __( 'What that means here: %s.', 'gripmcp' ), implode( '; ', $parts ) );
		}
		$delete .= ' ' . self::how( $route, 'delete' );
		$lines[] = $delete;

		$lines[] = __( 'Only delete the content if the person chooses that. If they are unsure, attributing it to another user is the safe choice.', 'gripmcp' );

		return implode( "\n", $lines );
	}

	/**
	 * How to send each answer on the route the call came by.
	 *
	 * @param string $route  tool|cli|rest.
	 * @param string $answer reassign|delete.
	 */
	private static function how( string $route, string $answer ): string {
		if ( 'cli' === $route ) {
			return 'reassign' === $answer
				? __( 'To do this, run the command again with --reassign=<user ID>.', 'gripmcp' )
				: __( 'To do this, run the command again with --delete-content.', 'gripmcp' );
		}

		if ( 'rest' === $route ) {
			return 'reassign' === $answer
				? __( 'To do this, send the request again with "reassign" set to their user ID and "force": true.', 'gripmcp' )
				: __( 'To do this, send the request again with "reassign": false and "force": true.', 'gripmcp' );
		}

		return 'reassign' === $answer
			? __( 'To do this, call wp_users_delete again with reassign_to set to their user ID.', 'gripmcp' )
			: __( 'To do this, call wp_users_delete again with delete_content set to true.', 'gripmcp' );
	}

	/**
	 * Users who could take over the content: people who can write posts,
	 * other than the one being deleted. Only listed to a connection that may
	 * list users.
	 *
	 * @param int             $exclude User being deleted.
	 * @param Request_Context $context Requesting connection.
	 */
	public static function candidates( int $exclude, Request_Context $context ): string {
		if ( ! $context->user_can( 'list_users' ) ) {
			return '';
		}

		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'exclude'    => array( $exclude ),
				'number'     => self::CANDIDATE_LIMIT,
				'orderby'    => 'ID',
			)
		);

		$roles = wp_roles()->role_names;
		$names = array();
		foreach ( $users as $user ) {
			$role    = (string) ( $user->roles[0] ?? '' );
			$names[] = self::name( (int) $user->ID, isset( $roles[ $role ] ) ? translate_user_role( $roles[ $role ] ) : $role );
		}

		return implode( ', ', $names );
	}

	/**
	 * '"Display name" (#5)', or with a role '"Display name" (#5, Editor)'. The
	 * login stands in when the display name is empty.
	 *
	 * @param int    $id   User id.
	 * @param string $role Role label, or ''.
	 */
	public static function name( int $id, string $role = '' ): string {
		$user = get_userdata( $id );
		$name = '';

		if ( $user instanceof \WP_User ) {
			$name = trim( (string) $user->display_name );
			if ( '' === $name ) {
				$name = (string) $user->user_login;
			}
		}

		if ( '' === $name ) {
			$name = '#' . $id;
		}

		if ( '' !== $role ) {
			/* translators: 1: user name, 2: user id, 3: role, e.g. "Editor". */
			return sprintf( __( '"%1$s" (#%2$d, %3$s)', 'gripmcp' ), $name, $id, $role );
		}

		/* translators: 1: user name, 2: user id. */
		return sprintf( __( '"%1$s" (#%2$d)', 'gripmcp' ), $name, $id );
	}

	/**
	 * Whether wp_delete_post() without force would trash rather than delete.
	 * Mirrors wp_delete_post() and wp_delete_attachment().
	 *
	 * @param string $type   Post type.
	 * @param string $status Post status.
	 */
	private static function trashes( string $type, string $status ): bool {
		if ( 'trash' === $status ) {
			return false;
		}

		if ( 'attachment' === $type ) {
			return defined( 'MEDIA_TRASH' ) && MEDIA_TRASH;
		}

		return in_array( $type, array( 'post', 'page' ), true ) && defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS;
	}
}
