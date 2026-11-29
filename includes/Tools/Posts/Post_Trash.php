<?php
/**
 * Whether a post can go to the trash, for every route that trashes one.
 *
 * The REST API's rule (WP_REST_Posts_Controller::delete_item()): without
 * force, an item is trashed or the request is refused, never deleted for
 * good. wp_delete_post() without force trashes only posts and pages and
 * deletes every other type outright, and wp_trash_post() deletes outright
 * when EMPTY_TRASH_DAYS is 0, so neither is safe to call blind.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Posts;

defined( 'ABSPATH' ) || exit;

final class Post_Trash {

	/**
	 * Types WordPress keeps out of the trash: no screen lists them there,
	 * and the REST API refuses to trash the ones it serves.
	 */
	private const NO_TRASH_TYPES = array(
		'revision',
		'nav_menu_item',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_font_family',
		'wp_font_face',
		'wp_global_styles',
	);

	/**
	 * Why this post can't be moved to the trash, or '' when it can.
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $how  How the caller asks for a permanent delete, e.g. "--force".
	 */
	public static function problem( \WP_Post $post, string $how = '' ): string {
		$how = '' !== $how ? $how : __( 'force set to true', 'gripmcp' );

		if ( 'trash' === $post->post_status ) {
			/* translators: %s: how to ask for a permanent delete, e.g. "--force". */
			return sprintf( __( 'It is already in the trash. To delete it permanently, call this again with %s.', 'gripmcp' ), $how );
		}

		$trash_on = defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS > 0;

		if ( ! $trash_on ) {
			/* translators: %s: how to ask for a permanent delete, e.g. "--force". */
			return sprintf( __( 'The trash is turned off on this site (EMPTY_TRASH_DAYS is 0), so this can only be deleted permanently: call this again with %s.', 'gripmcp' ), $how );
		}

		if ( 'attachment' === $post->post_type && ! ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH ) ) {
			return __( 'WordPress has no trash for media on this site, so a media file can only be deleted permanently: use wp_media_delete.', 'gripmcp' );
		}

		if ( in_array( $post->post_type, self::NO_TRASH_TYPES, true ) ) {
			/* translators: %s: how to ask for a permanent delete, e.g. "--force". */
			return sprintf( __( 'WordPress has no trash for this kind of item, so it can only be deleted permanently: call this again with %s.', 'gripmcp' ), $how );
		}

		return '';
	}
}
