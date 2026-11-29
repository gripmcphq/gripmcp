<?php
/**
 * Tool: wp_revisions_list — inspect a post's revision history.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Revisions;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Custom_Css;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Revisions_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_revisions_list';
	}

	public function get_title(): string {
		return __( 'List revisions', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List saved revisions of a post, newest first, with author, timestamp and an excerpt of its text (on an Elementor page, the text of the layout that revision restores, and under "changes" which elements it changed, added or removed compared with the revision before it). Pair with wp_revisions_restore to roll back an unwanted content change. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'revisions';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id' ),
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'limit'   => array(
					'type'        => 'integer',
					'description' => __( 'Maximum revisions to return (1-50).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 50,
					'default'     => 20,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$post_id = (int) $arguments['post_id'];

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return $this->fail( __( 'No post found with that ID.', 'gripmcp' ) );
		}

		if ( ! Custom_Css::can_change( $context, $post ) ) {
			return $this->fail( __( 'You do not have permission to view that post.', 'gripmcp' ) );
		}

		$limit = (int) ( $arguments['limit'] ?? 20 );

		// One more than is shown, so the oldest one shown can be compared with
		// the version before it.
		$revisions = array_values(
			(array) wp_get_post_revisions(
				$post_id,
				array( 'numberposts' => $limit + 1 )
			)
		);

		// On an Elementor page the body is a plain-text copy that any write
		// bypassing Elementor's save leaves behind, so each revision is
		// summarised from the layout it would actually bring back.
		$elementor = Elementor_Support::builds( $post_id );
		$layouts   = array();

		if ( $elementor ) {
			foreach ( $revisions as $index => $revision ) {
				$layouts[ $index ] = Elementor_Support::document( (int) $revision->ID );
			}
		}

		$items = array();
		foreach ( array_slice( $revisions, 0, $limit ) as $index => $revision ) {
			$author = get_userdata( (int) $revision->post_author );
			$layout = $layouts[ $index ] ?? null;
			$item   = array(
				'id'             => (int) $revision->ID,
				'date'           => Post_Presenter::modified_gmt( $revision ),
				// A blank display name falls back to the nicename, never the login.
				'author'         => $author ? ( '' !== trim( (string) $author->display_name ) ? $author->display_name : $author->user_nicename ) : null,
				'title'          => Post_Presenter::title( $revision ),
				'excerpt'        => null !== $layout
					? wp_trim_words( Elementor_Support::visible_text( $layout ), 30 )
					: wp_trim_words( html_entity_decode( wp_strip_all_tags( (string) $revision->post_content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 30 ),
				'excerpt_source' => null !== $layout ? 'elementor' : 'post_content',
				'autosave'       => false !== strpos( (string) $revision->post_name, 'autosave' ),
			);

			// The excerpt is the start of the page, which most edits leave
			// alone, so on an Elementor page each revision also says what it
			// changed from the one before it.
			$earlier = $layouts[ $index + 1 ] ?? null;
			if ( null !== $layout && null !== $earlier ) {
				$changes = Elementor_Support::change_summary( $earlier, $layout );
				$item['changes'] = '' !== $changes
					? $changes
					: self::other_changes( $revision, $revisions[ $index + 1 ] ?? null );
			}

			$items[] = $item;
		}

		return $this->data(
			array(
				'post_id'   => $post_id,
				'revisions' => $items,
				'count'     => count( $items ),
			),
			sprintf(
				/* translators: 1: count, 2: post id. */
				_n( '%1$d revision of post #%2$d.', '%1$d revisions of post #%2$d.', count( $items ), 'gripmcp' ),
				count( $items ),
				$post_id
			)
		);
	}

	/**
	 * What an Elementor revision changed when its layout did not: the page
	 * settings (hide title, background…) or the title, or nothing.
	 *
	 * @param \WP_Post      $revision Revision.
	 * @param \WP_Post|null $earlier  The revision before it.
	 */
	private static function other_changes( \WP_Post $revision, ?\WP_Post $earlier ): string {
		if ( ! $earlier instanceof \WP_Post ) {
			return __( 'no change to the layout', 'gripmcp' );
		}

		$now    = Elementor_Support::page_settings( (int) $revision->ID );
		$before = Elementor_Support::page_settings( (int) $earlier->ID );
		$keys   = array();

		foreach ( array_unique( array_merge( array_keys( $now ), array_keys( $before ) ) ) as $key ) {
			if ( ! array_key_exists( $key, $now ) || ! array_key_exists( $key, $before ) || wp_json_encode( $now[ $key ] ) !== wp_json_encode( $before[ $key ] ) ) {
				$keys[] = (string) $key;
			}
		}

		$parts = array();
		if ( ! empty( $keys ) ) {
			$shown = array_slice( $keys, 0, 5 );
			$more  = count( $keys ) - count( $shown );
			$list  = implode( ', ', $shown );
			if ( $more > 0 ) {
				/* translators: %d: number of further settings. */
				$list .= ' ' . sprintf( __( 'and %d more', 'gripmcp' ), $more );
			}
			/* translators: %s: list of page setting names. */
			$parts[] = sprintf( __( 'page settings changed: %s', 'gripmcp' ), $list );
		}
		if ( (string) $revision->post_title !== (string) $earlier->post_title ) {
			$parts[] = __( 'title changed', 'gripmcp' );
		}

		if ( empty( $parts ) ) {
			return __( 'no change to the layout, its page settings or the title', 'gripmcp' );
		}

		/* translators: %s: what changed, e.g. "page settings changed: hide_title". */
		return sprintf( __( 'no change to the layout; %s', 'gripmcp' ), implode( '; ', $parts ) );
	}
}
