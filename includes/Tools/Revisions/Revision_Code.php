<?php
/**
 * Whether restoring a revision would change CSS or JavaScript that a page
 * builder prints on the page.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Revisions;

use GripMCP\Support\Code_Snippets;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Custom_Css;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress restores a revision's title, content and excerpt, which the post
 * rules check. Page builders hook the restore and copy their own fields back
 * from the revision as well:
 *
 * - Elementor copies every one of its fields the revision holds, custom CSS
 *   included (Elementor_Support::restore_changes_css()).
 * - Beaver Builder copies the revision's layout and layout settings, whose
 *   "css" and "js" it prints on the page. When the revision has no layout,
 *   it deletes the post's.
 *
 * While the tools may not change CSS printed on the site (Custom_Css) or
 * code (Code_Snippets), a restore that would change any of it is refused
 * before anything is restored.
 */
final class Revision_Code {

	private const BEAVER_DATA_KEY     = '_fl_builder_data';
	private const BEAVER_SETTINGS_KEY = '_fl_builder_data_settings';

	/**
	 * Why restoring the revision is refused, or null when it may go ahead.
	 *
	 * @param int $post_id     The post being restored.
	 * @param int $revision_id The revision.
	 */
	public static function refusal( int $post_id, int $revision_id ): ?string {
		$css = Custom_Css::writable();
		$js  = Code_Snippets::writable();

		if ( ! $css && Elementor_Support::restore_changes_css( $post_id, $revision_id ) ) {
			return Custom_Css::with_plan_note( __( 'Not restored: this revision would change the custom CSS that Elementor prints on the page (in the page settings or an element\'s Custom CSS), and GripMCP does not change CSS printed on the site. Restore it in wp-admin, from the page\'s revisions or Elementor\'s History panel.', 'gripmcp' ) );
		}

		$changed = self::beaver_changes( $post_id, $revision_id );

		if ( ( ! $css && in_array( 'css', $changed, true ) ) || ( ! $js && in_array( 'js', $changed, true ) ) ) {
			return Custom_Css::with_plan_note( __( 'Not restored: this revision would change the custom CSS or JavaScript that Beaver Builder prints on the page (its layout settings), and GripMCP does not change code printed on the site. Restore it in wp-admin, from the page\'s revisions.', 'gripmcp' ) );
		}

		return null;
	}

	/**
	 * Which of Beaver Builder's layout CSS and JavaScript ("css", "js") the
	 * restore would change, by what its own restore does: with a layout in the
	 * revision, the revision's settings replace the post's (without the
	 * JavaScript when the person may not edit everything in Beaver Builder);
	 * without one, the post's layout and settings are deleted.
	 *
	 * @param int $post_id     The post being restored.
	 * @param int $revision_id The revision.
	 * @return array<int, string>
	 */
	private static function beaver_changes( int $post_id, int $revision_id ): array {
		if ( ! class_exists( '\FLBuilderModel' ) ) {
			return array();
		}

		$now = self::beaver_code( $post_id );

		if ( empty( get_metadata( 'post', $revision_id, self::BEAVER_DATA_KEY, true ) ) ) {
			$after = array(
				'css' => '',
				'js'  => '',
			);
		} else {
			$after = self::beaver_code( $revision_id );

			if ( is_callable( array( '\FLBuilderUserAccess', 'current_user_can' ) ) && ! \FLBuilderUserAccess::current_user_can( 'unrestricted_editing' ) ) {
				$after['js'] = $now['js'];
			}
		}

		return array_keys( array_diff_assoc( $after, $now ) );
	}

	/**
	 * The CSS and JavaScript in a post's (or revision's) published Beaver
	 * Builder layout settings.
	 *
	 * @param int $post_id Post or revision id.
	 * @return array{css:string, js:string}
	 */
	private static function beaver_code( int $post_id ): array {
		$settings = get_metadata( 'post', $post_id, self::BEAVER_SETTINGS_KEY, true );
		$settings = is_object( $settings ) ? get_object_vars( $settings ) : ( is_array( $settings ) ? $settings : array() );
		$code     = array();

		foreach ( array( 'css', 'js' ) as $key ) {
			$value        = $settings[ $key ] ?? '';
			$code[ $key ] = is_scalar( $value ) ? trim( (string) $value ) : '';
		}

		return $code;
	}
}
