<?php
/**
 * What a held call will do, in words a person can check before approving it.
 *
 * The approval page, the chat panel and the status pages used to name the
 * tool ("Run WP-CLI command", "Call WordPress REST API"), which says how a
 * change is made, not what it changes. This names the item and what happens to
 * it — "Permanently delete the page "About" (#12)" — and reads the same
 * whichever route the call takes: a dedicated tool, WP-CLI or the REST API.
 * The route is kept as a separate, secondary line.
 *
 * Worked out once, when the call is held, and stored with the request: once
 * the item is deleted its name can no longer be looked up for the result
 * page. The past-tense sentence is written then too. A held call either runs
 * as stored or fails, so what it did when it succeeds is known in advance.
 *
 * Best-effort, like the impact check: anything this cannot describe falls back
 * to the tool's title with its main arguments, never to nothing.
 *
 * The paid plans' tools are described by the paid version, through the
 * gripmcp/paid_action_* filters; the public helpers below are there for it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Approvals;

use GripMCP\Auth\Admin_Access;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Abilities\Ability_Annotations;
use GripMCP\Tools\Abilities\Ability_Call;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Meta\Meta_Delete_Tool;
use GripMCP\Tools\Meta\Meta_Set_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Users\User_Content;

defined( 'ABSPATH' ) || exit;

final class Action_Summary {

	/**
	 * Whether the person can take the change back afterwards: the trash, a
	 * file backup, or switching a plugin back. Pages word their warning by it,
	 * so a move to the trash is not presented like a permanent delete.
	 */
	public const UNDO_YES     = 'yes';
	public const UNDO_NO      = 'no';
	public const UNDO_UNKNOWN = '';

	/**
	 * Longest name or value quoted inside a sentence.
	 */
	private const MAX_QUOTE = 80;

	/**
	 * How many requests of a batch, or names in a list, are spelled out
	 * before "and N more".
	 */
	public const LIST_LIMIT = 5;

	/**
	 * Describe one held call.
	 *
	 * @param string               $tool_name Tool name.
	 * @param string               $title     Tool title, for the fallback.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @return array{text:string, done:string, via:string, undo:string} text:
	 *         what will be done, as an instruction with no closing full stop.
	 *         done: what was done, as full sentences. via: how it is sent, for
	 *         WP-CLI and REST calls ('' otherwise). undo: one of the UNDO_*
	 *         constants.
	 */
	public static function describe( string $tool_name, string $title, array $arguments ): array {
		try {
			$sentences = self::sentences( $tool_name, $arguments );
		} catch ( \Throwable $e ) {
			$sentences = null;
		}

		$via = '';
		if ( null === $sentences ) {
			$sentences = self::fallback( $tool_name, $title, $arguments );
		} else {
			$via = self::via( $tool_name, $arguments );
		}

		$action = array(
			'text' => $sentences[0],
			'done' => $sentences[1],
			'via'  => $via,
			'undo' => $sentences[2],
		);

		/**
		 * Filter how a held call is described to the person deciding on it.
		 *
		 * Use it to describe a tool your plugin adds through gripmcp/tools,
		 * which otherwise reads as its title and arguments. "text" is what
		 * will be done, as an instruction ("Delete the form "Contact" (#4)");
		 * "done" is what was done ("Deleted the form "Contact" (#4).").
		 *
		 * "undo" is "yes" when the person can take the change back afterwards,
		 * "no" when they cannot, and "" when that is not known.
		 *
		 * @param array{text:string, done:string, via:string, undo:string} $action    The description.
		 * @param string                                                   $tool_name Tool name.
		 * @param array<string, mixed>                                     $arguments The call's validated arguments.
		 */
		$filtered = apply_filters( 'gripmcp/approval_action', $action, $tool_name, $arguments );

		if ( is_array( $filtered ) && ! empty( $filtered['text'] ) ) {
			$undo   = (string) ( $filtered['undo'] ?? $action['undo'] );
			$action = array(
				'text' => rtrim( (string) $filtered['text'], ". \t\n" ),
				'done' => (string) ( $filtered['done'] ?? $action['done'] ),
				'via'  => (string) ( $filtered['via'] ?? $action['via'] ),
				'undo' => in_array( $undo, array( self::UNDO_YES, self::UNDO_NO ), true ) ? $undo : self::UNDO_UNKNOWN,
			);
		}

		return $action;
	}

	/**
	 * Whether a stored request can be undone (an UNDO_* constant).
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	public static function undo_of( array $request ): string {
		$undo = (string) ( $request['action']['undo'] ?? self::UNDO_UNKNOWN );

		return in_array( $undo, array( self::UNDO_YES, self::UNDO_NO ), true ) ? $undo : self::UNDO_UNKNOWN;
	}

	/**
	 * What a stored request will do. Requests held before descriptions were
	 * stored fall back to the tool title.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	public static function text_of( array $request ): string {
		if ( ! empty( $request['action']['text'] ) ) {
			return (string) $request['action']['text'];
		}

		return self::legacy_title( $request );
	}

	/**
	 * What a stored request did, once it ran successfully.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	public static function done_of( array $request ): string {
		if ( ! empty( $request['action']['done'] ) ) {
			return (string) $request['action']['done'];
		}

		return sprintf(
			/* translators: %s: tool title. */
			__( 'Ran "%s".', 'gripmcp' ),
			self::legacy_title( $request )
		);
	}

	/**
	 * How a stored request is sent, or ''.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	public static function via_of( array $request ): string {
		return (string) ( $request['action']['via'] ?? '' );
	}

	/**
	 * The tool title of a request stored without a description.
	 *
	 * @param array<string, mixed> $request Stored request.
	 */
	private static function legacy_title( array $request ): string {
		$title = (string) ( $request['title'] ?? '' );

		return '' !== $title ? $title : (string) ( $request['tool'] ?? '' );
	}

	/* ------------------------------------------------------------------ */
	/* Routing                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * The two sentences for a call, or null when this tool is not described.
	 *
	 * @param string               $tool_name Tool name.
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	private static function sentences( string $tool_name, array $arguments ): ?array {
		switch ( $tool_name ) {
			case 'wp_posts_delete':
				// Trashes unless forced; the tool refuses a type with no trash.
				return self::post( (int) ( $arguments['id'] ?? 0 ), ! empty( $arguments['force'] ) );
			case 'wc_products_delete':
				return self::post( (int) ( $arguments['id'] ?? 0 ), ! empty( $arguments['force'] ), 'product' );
			case 'wp_media_delete':
				return self::post( (int) ( $arguments['id'] ?? 0 ), true, 'attachment' );
			case 'wp_users_delete':
				return self::user( (int) ( $arguments['id'] ?? 0 ), (int) ( $arguments['reassign_to'] ?? 0 ) );
			case 'wp_users_save':
				return self::account( $arguments );
			case 'wp_terms_delete':
				return self::term( (int) ( $arguments['id'] ?? 0 ), sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) ) );
			case 'wp_comments_delete':
				return self::comment( (int) ( $arguments['id'] ?? 0 ), true );
			case 'wp_menus_save':
				return self::menu_replace( $arguments );
			case 'wp_meta_delete':
				// A revision's meta is removed from its post: that is the page.
				$owner = Meta_Set_Tool::owner( (int) ( $arguments['post_id'] ?? 0 ) );
				return self::elementor_layout( $owner, array( (string) ( $arguments['key'] ?? '' ) ) )
					?? self::elementor_settings( $owner, Meta_Delete_Tool::settings_removal( $arguments ) );
			case 'wp_meta_set':
				$owner = Meta_Set_Tool::owner( (int) ( $arguments['post_id'] ?? 0 ) );
				return self::elementor_layout( $owner, Meta_Set_Tool::layout_removals( $arguments ), Meta_Set_Tool::meta_of( $arguments ) )
					?? self::elementor_settings( $owner, Meta_Set_Tool::settings_removal( $arguments ) );
			case 'wp_abilities_run':
				return self::ability( (string) ( $arguments['name'] ?? '' ), $arguments['input'] ?? null );
		}

		/**
		 * The sentences for a paid plan's tool (WP-CLI, the REST API, plugins,
		 * themes, files, page builders, refunds), which the paid version
		 * describes. Null when nothing describes the call.
		 *
		 * @param array{0:string, 1:string, 2:string}|null $sentences Null.
		 * @param string                                   $tool_name Tool name.
		 * @param array<string, mixed>                     $arguments Arguments.
		 */
		$paid = apply_filters( 'gripmcp/paid_action_sentences', null, $tool_name, $arguments );

		return is_array( $paid ) && 3 === count( $paid ) ? array_values( array_map( 'strval', $paid ) ) : null;
	}

	/**
	 * How an ability, WP-CLI or REST call is sent, as a secondary line.
	 *
	 * @param string               $tool_name Tool name.
	 * @param array<string, mixed> $arguments Arguments.
	 */
	private static function via( string $tool_name, array $arguments ): string {
		if ( 'wp_abilities_run' === $tool_name ) {
			$called = (string) ( $arguments['name'] ?? '' );
			$call   = Ability_Call::resolve( $called, $arguments['input'] ?? null );
			$mapped = Ability_Call::equivalent( $call['name'], $call['input'] );
			$unsaid = '';

			// Why it is asked about, when that is only because its plugin does
			// not say: judged as the hold is, by the ability doing the work
			// when it is registered here, otherwise by the one called.
			if ( null === $mapped ) {
				$ability = Ability_Call::ability( $call['name'] ) ?? Ability_Call::ability( $called );
				if ( null !== $ability && Ability_Annotations::of( $ability )['destructive_assumed'] ) {
					$unsaid = __( 'Its plugin does not say whether this ability can remove or overwrite anything, so GripMCP asks first.', 'gripmcp' );
				}
			}

			if ( ! empty( $call['via'] ) ) {
				$through = sprintf(
					/* translators: 1: ability name, e.g. "woocommerce/product-delete", 2: the ability that runs it, e.g. "mcp-adapter/execute-ability". */
					__( 'Through the ability %1$s, run by %2$s', 'gripmcp' ),
					self::clip( $call['name'] ),
					self::clip( implode( ' → ', array_reverse( $call['via'] ) ) )
				);

				return '' === $unsaid ? $through : $through . '. ' . $unsaid;
			}

			if ( null !== $mapped ) {
				return sprintf(
					/* translators: %s: ability name, e.g. "woocommerce/product-delete". */
					__( 'Through the ability %s', 'gripmcp' ),
					self::clip( $call['name'] )
				);
			}

			if ( '' !== $unsaid ) {
				return $unsaid;
			}
		}

		/**
		 * How a paid plan's WP-CLI or REST call is sent, which the paid
		 * version describes.
		 *
		 * @param string               $via       ''.
		 * @param string               $tool_name Tool name.
		 * @param array<string, mixed> $arguments Arguments.
		 */
		return (string) apply_filters( 'gripmcp/paid_action_via', '', $tool_name, $arguments );
	}

	/**
	 * Sentences for a call this class has no description for: the literal
	 * command or request, or the tool's title with its main arguments.
	 *
	 * @param string               $tool_name Tool name.
	 * @param string               $title     Tool title.
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{0:string, 1:string, 2:string}
	 */
	private static function fallback( string $tool_name, string $title, array $arguments ): array {
		/**
		 * The literal command or request of a paid plan's WP-CLI or REST
		 * call, which the paid version describes.
		 *
		 * @param array{0:string, 1:string, 2:string}|null $sentences Null.
		 * @param string                                   $tool_name Tool name.
		 * @param array<string, mixed>                     $arguments Arguments.
		 */
		$paid = apply_filters( 'gripmcp/paid_action_fallback', null, $tool_name, $arguments );
		if ( is_array( $paid ) && 3 === count( $paid ) ) {
			return array_values( array_map( 'strval', $paid ) );
		}

		$label  = '' !== $title ? $title : $tool_name;
		$summary = self::argument_summary( $arguments );

		if ( '' === $summary ) {
			return array(
				/* translators: %s: tool title. */
				sprintf( __( 'Run "%s"', 'gripmcp' ), $label ),
				/* translators: %s: tool title. */
				sprintf( __( 'Ran "%s".', 'gripmcp' ), $label ),
				self::UNDO_UNKNOWN,
			);
		}

		return array(
			/* translators: 1: tool title, 2: arguments, e.g. "id: 5, force: true". */
			sprintf( __( 'Run "%1$s" with %2$s', 'gripmcp' ), $label, $summary ),
			/* translators: 1: tool title, 2: arguments, e.g. "id: 5, force: true". */
			sprintf( __( 'Ran "%1$s" with %2$s.', 'gripmcp' ), $label, $summary ),
			self::UNDO_UNKNOWN,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Content                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * A post of any type, a page, a product or a media item.
	 *
	 * Every route trashes an item unless forced: WP-CLI without --force,
	 * WooCommerce, wp_posts_delete and the REST API. Where WordPress has no
	 * trash for an item, the REST API and wp_posts_delete refuse it in their
	 * preflight, so a delete described here as trashing does trash.
	 *
	 * @param int    $id    Post id.
	 * @param bool   $force Skip the trash.
	 * @param string $type  Post type to name when the post is not found.
	 * @return array{0:string, 1:string, 2:string}
	 */
	public static function post( int $id, bool $force, string $type = 'post' ): array {
		$post = $id > 0 ? get_post( $id ) : null;

		if ( $post instanceof \WP_Post ) {
			$ref   = self::ref( self::post_noun( $post ), self::post_name( $post ), $id );
			$trash = ! $force;
			$media = 'attachment' === $post->post_type;
		} else {
			$ref   = self::ref( 'attachment' === $type ? __( 'media file', 'gripmcp' ) : self::type_noun( $type ), '', $id );
			$trash = ! $force;
			$media = 'attachment' === $type;
		}

		if ( $trash ) {
			return array(
				/* translators: %s: the item, e.g. 'the page "About" (#12)'. */
				sprintf( __( 'Move %s to the trash', 'gripmcp' ), $ref ),
				/* translators: %s: the item, e.g. 'the page "About" (#12)'. */
				sprintf( __( 'Moved %s to the trash. It can be restored from there.', 'gripmcp' ), $ref ),
				self::UNDO_YES,
			);
		}

		if ( $media ) {
			return array(
				/* translators: %s: the item, e.g. 'the image "Logo" (#40)'. */
				sprintf( __( 'Permanently delete %s and its file', 'gripmcp' ), $ref ),
				/* translators: %s: the item, e.g. 'the image "Logo" (#40)'. */
				sprintf( __( 'Permanently deleted %s and its file.', 'gripmcp' ), $ref ),
				self::UNDO_NO,
			);
		}

		return array(
			/* translators: %s: the item, e.g. 'the page "About" (#12)'. */
			sprintf( __( 'Permanently delete %s', 'gripmcp' ), $ref ),
			/* translators: %s: the item, e.g. 'the page "About" (#12)'. */
			sprintf( __( 'Permanently deleted %s.', 'gripmcp' ), $ref ),
			self::UNDO_NO,
		);
	}

	/**
	 * What to call a post: "page", "image", "synced pattern", "product".
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function post_noun( \WP_Post $post ): string {
		if ( 'attachment' === $post->post_type ) {
			$mime = (string) $post->post_mime_type;

			if ( 0 === strpos( $mime, 'image/' ) ) {
				return __( 'image', 'gripmcp' );
			}
			if ( 0 === strpos( $mime, 'video/' ) ) {
				return __( 'video', 'gripmcp' );
			}
			if ( 0 === strpos( $mime, 'audio/' ) ) {
				return __( 'audio file', 'gripmcp' );
			}

			return __( 'media file', 'gripmcp' );
		}

		if ( 'wp_block' === $post->post_type ) {
			return 'unsynced' === get_post_meta( $post->ID, 'wp_pattern_sync_status', true )
				? __( 'pattern', 'gripmcp' )
				: __( 'synced pattern', 'gripmcp' );
		}

		return self::type_noun( $post->post_type );
	}

	/**
	 * What to call an item of a post type.
	 *
	 * @param string $type Post type.
	 */
	private static function type_noun( string $type ): string {
		$known = array(
			'post'    => __( 'post', 'gripmcp' ),
			'page'    => __( 'page', 'gripmcp' ),
			'product' => __( 'product', 'gripmcp' ),
		);

		if ( isset( $known[ $type ] ) ) {
			return $known[ $type ];
		}

		$object = get_post_type_object( $type );

		return $object && ! empty( $object->labels->singular_name )
			? self::lower( (string) $object->labels->singular_name )
			: $type;
	}

	/**
	 * A post's name: its title, or for media without one, its file name.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function post_name( \WP_Post $post ): string {
		$title = trim( (string) $post->post_title );

		if ( '' === $title && 'attachment' === $post->post_type ) {
			$title = wp_basename( (string) get_post_meta( $post->ID, '_wp_attached_file', true ) );
		}

		return $title;
	}

	/**
	 * A comment.
	 *
	 * @param int  $id    Comment id.
	 * @param bool $force Skip the trash.
	 * @return array{0:string, 1:string, 2:string}
	 */
	public static function comment( int $id, bool $force ): array {
		$comment = $id > 0 ? get_comment( $id ) : null;

		if ( $comment instanceof \WP_Comment ) {
			$author = trim( (string) $comment->comment_author );
			$post   = get_post( (int) $comment->comment_post_ID );
			$on     = $post instanceof \WP_Post ? trim( (string) $post->post_title ) : '';

			if ( '' !== $author && '' !== $on ) {
				/* translators: 1: comment author, 2: post title, 3: comment id. */
				$ref = sprintf( __( 'the comment by "%1$s" on "%2$s" (#%3$d)', 'gripmcp' ), self::clip( $author ), self::clip( $on ), $id );
			} elseif ( '' !== $on ) {
				/* translators: 1: post title, 2: comment id. */
				$ref = sprintf( __( 'the comment on "%1$s" (#%2$d)', 'gripmcp' ), self::clip( $on ), $id );
			} else {
				$ref = self::ref( __( 'comment', 'gripmcp' ), '', $id );
			}
		} else {
			$ref = self::ref( __( 'comment', 'gripmcp' ), '', $id );
		}

		if ( ! $force ) {
			return array(
				/* translators: %s: the comment, e.g. 'the comment by "Ann" on "Hello" (#3)'. */
				sprintf( __( 'Move %s to the trash', 'gripmcp' ), $ref ),
				/* translators: %s: the comment, e.g. 'the comment by "Ann" on "Hello" (#3)'. */
				sprintf( __( 'Moved %s to the trash. It can be restored from there.', 'gripmcp' ), $ref ),
				self::UNDO_YES,
			);
		}

		return array(
			/* translators: %s: the comment, e.g. 'the comment by "Ann" on "Hello" (#3)'. */
			sprintf( __( 'Permanently delete %s', 'gripmcp' ), $ref ),
			/* translators: %s: the comment, e.g. 'the comment by "Ann" on "Hello" (#3)'. */
			sprintf( __( 'Permanently deleted %s.', 'gripmcp' ), $ref ),
			self::UNDO_NO,
		);
	}

	/**
	 * A category, tag or other term.
	 *
	 * @param int    $id       Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return array{0:string, 1:string, 2:string}
	 */
	public static function term( int $id, string $taxonomy ): array {
		// A menu is a term too, but it has no archive and its items are
		// not labelled with it: they belong to it and go with it.
		if ( 'nav_menu' === $taxonomy ) {
			return self::nav_menu( $id );
		}

		$term = $id > 0 ? get_term( $id, $taxonomy ) : null;
		$noun = self::taxonomy_noun( $taxonomy );

		if ( ! $term instanceof \WP_Term ) {
			$ref = self::ref( $noun, '', $id );

			return array(
				/* translators: %s: the term, e.g. 'the category "News" (#4)'. */
				sprintf( __( 'Delete %s', 'gripmcp' ), $ref ),
				/* translators: %s: the term, e.g. 'the category "News" (#4)'. */
				sprintf( __( 'Deleted %s.', 'gripmcp' ), $ref ),
				self::UNDO_NO,
			);
		}

		$ref   = self::ref( $noun, (string) $term->name, $id );
		$count = (int) $term->count;

		if ( $count > 0 ) {
			return array(
				/* translators: 1: the term, e.g. 'the category "News" (#4)', 2: number of items. */
				sprintf( _n( 'Delete %1$s and remove it from the %2$d item it is assigned to', 'Delete %1$s and remove it from the %2$d items it is assigned to', $count, 'gripmcp' ), $ref, $count ),
				/* translators: 1: the term, e.g. 'the category "News" (#4)', 2: number of items. */
				sprintf( _n( 'Deleted %1$s and removed it from the %2$d item it was assigned to.', 'Deleted %1$s and removed it from the %2$d items it was assigned to.', $count, 'gripmcp' ), $ref, $count ),
				self::UNDO_NO,
			);
		}

		return array(
			/* translators: %s: the term, e.g. 'the category "News" (#4)'. */
			sprintf( __( 'Delete %s', 'gripmcp' ), $ref ),
			/* translators: %s: the term, e.g. 'the category "News" (#4)'. */
			sprintf( __( 'Deleted %s.', 'gripmcp' ), $ref ),
			self::UNDO_NO,
		);
	}

	/**
	 * A navigation menu, deleted with the items in it.
	 *
	 * @param int $id Menu (term) id.
	 * @return array{0:string, 1:string, 2:string}
	 */
	private static function nav_menu( int $id ): array {
		$menu  = $id > 0 ? wp_get_nav_menu_object( $id ) : false;
		$ref   = self::ref( __( 'navigation menu', 'gripmcp' ), $menu instanceof \WP_Term ? (string) $menu->name : '', $id );
		$count = $menu instanceof \WP_Term ? max( (int) $menu->count, Impact_Check::term_items( (int) $menu->term_taxonomy_id ) ) : 0;

		if ( $count > 0 ) {
			return array(
				/* translators: 1: the menu, e.g. 'the navigation menu "Main" (#4)', 2: number of items. */
				sprintf( _n( 'Delete %1$s and the %2$d item in it', 'Delete %1$s and the %2$d items in it', $count, 'gripmcp' ), $ref, $count ),
				/* translators: 1: the menu, e.g. 'the navigation menu "Main" (#4)', 2: number of items. */
				sprintf( _n( 'Deleted %1$s and the %2$d item in it.', 'Deleted %1$s and the %2$d items in it.', $count, 'gripmcp' ), $ref, $count ),
				self::UNDO_NO,
			);
		}

		return array(
			/* translators: %s: the menu, e.g. 'the navigation menu "Main" (#4)'. */
			sprintf( __( 'Delete %s', 'gripmcp' ), $ref ),
			/* translators: %s: the menu, e.g. 'the navigation menu "Main" (#4)'. */
			sprintf( __( 'Deleted %s.', 'gripmcp' ), $ref ),
			self::UNDO_NO,
		);
	}

	/**
	 * What to call a term of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private static function taxonomy_noun( string $taxonomy ): string {
		$known = array(
			'category'    => __( 'category', 'gripmcp' ),
			'post_tag'    => __( 'tag', 'gripmcp' ),
			'product_cat' => __( 'product category', 'gripmcp' ),
			'product_tag' => __( 'product tag', 'gripmcp' ),
		);

		if ( isset( $known[ $taxonomy ] ) ) {
			return $known[ $taxonomy ];
		}

		$object = get_taxonomy( $taxonomy );

		return $object && ! empty( $object->labels->singular_name )
			? self::lower( (string) $object->labels->singular_name )
			: $taxonomy;
	}

	/* ------------------------------------------------------------------ */
	/* Users                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * A user, and what happens to what they wrote.
	 *
	 * @param int $id       User id.
	 * @param int $reassign User to receive their content, or 0.
	 * @return array{0:string, 1:string, 2:string}
	 */
	public static function user( int $id, int $reassign ): array {
		$who = self::user_ref( $id );

		if ( $reassign > 0 ) {
			$owned = User_Content::owned( $id );
			$to    = self::user_ref( $reassign );

			if ( $owned > 0 ) {
				return array(
					/* translators: 1: the user being deleted, 2: number of items, 3: the user receiving them. */
					sprintf( _n( 'Delete %1$s and give the %2$d item they own to %3$s', 'Delete %1$s and give the %2$d items they own to %3$s', $owned, 'gripmcp' ), $who, $owned, $to ),
					/* translators: 1: the user deleted, 2: number of items, 3: the user who received them. */
					sprintf( _n( 'Deleted %1$s. The %2$d item they owned now belongs to %3$s.', 'Deleted %1$s. The %2$d items they owned now belong to %3$s.', $owned, 'gripmcp' ), $who, $owned, $to ),
					self::UNDO_NO,
				);
			}
		} else {
			list( $trashed, $deleted ) = User_Content::fate( $id );

			$parts = array();
			if ( $trashed > 0 ) {
				/* translators: %d: number of posts and pages. */
				$parts[] = sprintf( _n( '%d post or page moved to the trash', '%d posts and pages moved to the trash', $trashed, 'gripmcp' ), $trashed );
			}
			if ( $deleted > 0 ) {
				/* translators: %d: number of items. */
				$parts[] = sprintf( _n( '%d item deleted permanently', '%d items deleted permanently', $deleted, 'gripmcp' ), $deleted );
			}

			if ( ! empty( $parts ) ) {
				$list = implode( ', ', $parts );

				return array(
					/* translators: 1: the user, 2: what happens to their content, e.g. "2 posts and pages moved to the trash". */
					sprintf( __( 'Delete %1$s and the content they own (%2$s)', 'gripmcp' ), $who, $list ),
					/* translators: 1: the user, 2: what happened to their content, e.g. "2 posts and pages moved to the trash". */
					sprintf( __( 'Deleted %1$s and the content they owned (%2$s).', 'gripmcp' ), $who, $list ),
					self::UNDO_NO,
				);
			}
		}

		return array(
			/* translators: %s: the user, e.g. 'the user "Ann" (#5)'. */
			sprintf( __( 'Delete %s', 'gripmcp' ), $who ),
			/* translators: %s: the user, e.g. 'the user "Ann" (#5)'. */
			sprintf( __( 'Deleted %s.', 'gripmcp' ), $who ),
			self::UNDO_NO,
		);
	}

	/**
	 * A change to admin-level access (see Admin_Access): an account made with
	 * such a role, a role given or taken away, or the email or password of
	 * an account that has one. Null when the change leaves that access
	 * alone, so it is described like any other call. The password itself is
	 * never quoted.
	 *
	 * @param array<string, mixed> $arguments As wp_users_save takes them.
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	public static function account( array $arguments ): ?array {
		$change = Admin_Access::of_arguments( $arguments );

		if ( null === $change ) {
			return null;
		}

		$texts = array();
		$dones = array();

		if ( 0 === $change['user_id'] ) {
			$login = self::clip( sanitize_user( $change['username'] ) );
			$roles = Admin_Access::role_names( (array) $change['after'] );

			/* translators: 1: username, 2: role names, e.g. "Administrator". */
			$texts[] = sprintf( __( 'Create the user "%1$s" with the role %2$s', 'gripmcp' ), $login, $roles );
			/* translators: 1: username, 2: role names, e.g. "Administrator". */
			$dones[] = sprintf( __( 'Created the user "%1$s" with the role %2$s.', 'gripmcp' ), $login, $roles );
		} else {
			$who  = self::user_ref( $change['user_id'] );
			$held = Admin_Access::role_names( $change['before'] );

			if ( null !== $change['after'] ) {
				$from = '' !== $held ? $held : __( 'no role', 'gripmcp' );
				$to   = Admin_Access::role_names( $change['after'] );

				/* translators: 1: the user, e.g. 'the user "Ann" (#5)', 2: roles now, 3: roles given. */
				$texts[] = sprintf( __( 'Change the role of %1$s from %2$s to %3$s', 'gripmcp' ), $who, $from, $to );
				/* translators: 1: the user, e.g. 'the user "Ann" (#5)', 2: roles before, 3: roles given. */
				$dones[] = sprintf( __( 'Changed the role of %1$s from %2$s to %3$s.', 'gripmcp' ), $who, $from, $to );
			}

			if ( '' !== $change['email'] ) {
				$email = self::clip( sanitize_email( $change['email'] ) );

				if ( '' !== $held ) {
					/* translators: 1: the user, 2: their role names, 3: new email address. */
					$texts[] = sprintf( __( 'Change the email address of %1$s, whose role is %2$s, to %3$s', 'gripmcp' ), $who, $held, $email );
				} else {
					/* translators: 1: the user, 2: new email address. */
					$texts[] = sprintf( __( 'Change the email address of %1$s, who has admin-level access, to %2$s', 'gripmcp' ), $who, $email );
				}
				/* translators: 1: the user, 2: new email address. */
				$dones[] = sprintf( __( 'Changed the email address of %1$s to %2$s.', 'gripmcp' ), $who, $email );
			}

			if ( $change['password'] ) {
				if ( '' !== $held ) {
					/* translators: 1: the user, 2: their role names. */
					$texts[] = sprintf( __( 'Set a new password for %1$s, whose role is %2$s', 'gripmcp' ), $who, $held );
				} else {
					/* translators: %s: the user. */
					$texts[] = sprintf( __( 'Set a new password for %s, who has admin-level access', 'gripmcp' ), $who );
				}
				/* translators: %s: the user. */
				$dones[] = sprintf( __( 'Set a new password for %s.', 'gripmcp' ), $who );
			}
		}

		// Whether the change can be taken back is not known: a role or an
		// address can be set back, but not what the account did meanwhile.
		return array( implode( '. ', $texts ), implode( ' ', $dones ), self::UNDO_UNKNOWN );
	}

	/**
	 * 'the user "Name" (#5)': the display name, else the login.
	 *
	 * @param int $id User id.
	 */
	private static function user_ref( int $id ): string {
		$user = $id > 0 ? get_userdata( $id ) : false;
		$name = '';

		if ( $user instanceof \WP_User ) {
			$name = trim( (string) $user->display_name );
			if ( '' === $name ) {
				$name = (string) $user->user_login;
			}
		}

		return self::ref( __( 'user', 'gripmcp' ), $name, $id );
	}

	/* ------------------------------------------------------------------ */
	/* Other held tools                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * A menu save that replaces the menu's items. Any other save is only held
	 * when a site asks for it, and is described by the fallback.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	private static function menu_replace( array $arguments ): ?array {
		if ( empty( $arguments['replace_items'] ) ) {
			return null;
		}

		$name  = sanitize_text_field( (string) ( $arguments['name'] ?? '' ) );
		$menu  = '' === $name ? false : wp_get_nav_menu_object( wp_slash( $name ) );
		$items = $menu instanceof \WP_Term ? wp_get_nav_menu_items( $menu->term_id ) : array();
		$old   = is_array( $items ) ? count( $items ) : 0;
		$new   = isset( $arguments['items'] ) && is_array( $arguments['items'] ) ? count( $arguments['items'] ) : 0;

		return array(
			/* translators: 1: number of items removed, e.g. "5 items", 2: menu name, 3: number of items added. */
			sprintf( __( 'Remove all %1$s from the menu "%2$s" and add %3$s in their place', 'gripmcp' ), self::items( $old ), self::clip( $name ), self::items( $new ) ),
			/* translators: 1: number of items removed, e.g. "5 items", 2: menu name, 3: number of items added. */
			sprintf( __( 'Removed all %1$s from the menu "%2$s" and added %3$s in their place.', 'gripmcp' ), self::items( $old ), self::clip( $name ), self::items( $new ) ),
			self::UNDO_NO,
		);
	}

	/**
	 * "the page "Home" (#13)", or "the page #13" when it cannot be read.
	 *
	 * @param int $post_id Post id.
	 */
	public static function page_ref( int $post_id ): string {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return self::ref( __( 'page', 'gripmcp' ), '', $post_id );
		}

		return self::ref( self::post_noun( $post ), self::post_name( $post ), $post_id );
	}

	/**
	 * Taking an Elementor page's layout away, or part of it: the custom
	 * field that holds it deleted or emptied, a new layout that leaves out
	 * elements the page has now, or Elementor switched off for the page.
	 * Any other custom-field change is only held when a site asks for it,
	 * and is described by the fallback.
	 *
	 * Every one of these can be taken back: the meta tools and the REST tool
	 * keep the layout as a restore point when they change it, and switching
	 * Elementor off leaves the layout stored.
	 *
	 * @param int                  $post_id Page id.
	 * @param array<int, string>   $keys    Layout keys the call takes away or deletes.
	 * @param array<string, mixed> $meta    The values a write sends; empty for a delete.
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	public static function elementor_layout( int $post_id, array $keys, array $meta = array() ): ?array {
		$keys = Elementor_Support::layout_keys( $post_id, $keys );

		if ( empty( $keys ) ) {
			return null;
		}

		$page = self::page_ref( $post_id );

		// How the kept layout is put back on this site's plan: with the
		// Elementor tools where the plan has them, otherwise with the meta
		// tools.
		$restore = Elementor_Support::restore_hint()['note'];

		// Only the switch: the layout itself stays stored.
		if ( ! in_array( Elementor_Support::DATA_KEY, $keys, true ) ) {
			return array(
				/* translators: %s: page. */
				sprintf( __( 'Switch off the Elementor layout of %s, so visitors see only a plain-text copy of its content', 'gripmcp' ), $page ),
				/* translators: %s: page. */
				sprintf( __( 'Switched off the Elementor layout of %s. The layout itself is kept: setting _elementor_edit_mode back to "builder" switches it on again.', 'gripmcp' ), $page ),
				self::UNDO_YES,
			);
		}

		if ( in_array( Elementor_Support::MODE_KEY, $keys, true ) ) {
			return array(
				/* translators: %s: page. */
				sprintf( __( 'Remove the Elementor layout of %s and switch Elementor off for it, leaving only a plain-text copy of its content', 'gripmcp' ), $page ),
				/* translators: 1: page, 2: how the kept layout is put back on this site's plan */
				sprintf( __( 'Removed the Elementor layout of %1$s and switched Elementor off for it. To switch it on again, set _elementor_edit_mode back to "builder". %2$s', 'gripmcp' ), $page, $restore ),
				self::UNDO_YES,
			);
		}

		$removed = Elementor_Support::removed_elements( $post_id, array_key_exists( Elementor_Support::DATA_KEY, $meta ) ? $meta[ Elementor_Support::DATA_KEY ] : null );

		if ( $removed['count'] > 0 && ! $removed['empties'] ) {
			$count = $removed['count'];

			return array(
				/* translators: 1: page, 2: number of elements, 3: list of elements. */
				sprintf( _n( 'Replace the Elementor layout of %1$s with one that leaves out %2$d element: %3$s', 'Replace the Elementor layout of %1$s with one that leaves out %2$d elements: %3$s', $count, 'gripmcp' ), $page, $count, self::label_list( $removed['labels'] ) ),
				/* translators: 1: page, 2: number of elements, 3: how the kept layout is put back on this site's plan */
				sprintf( _n( 'Replaced the Elementor layout of %1$s, leaving out %2$d element. %3$s', 'Replaced the Elementor layout of %1$s, leaving out %2$d elements. %3$s', $count, 'gripmcp' ), $page, $count, $restore ),
				self::UNDO_YES,
			);
		}

		return array(
			/* translators: %s: page. */
			sprintf( __( 'Remove the Elementor layout of %s, leaving only a plain-text copy of its content', 'gripmcp' ), $page ),
			/* translators: 1: page, 2: how the kept layout is put back on this site's plan */
			sprintf( __( 'Removed the Elementor layout of %1$s. %2$s', 'gripmcp' ), $page, $restore ),
			self::UNDO_YES,
		);
	}

	/**
	 * Taking Elementor settings away through the meta tools: a page's own
	 * settings, or on the active kit the site's Site Settings, with the
	 * global colours and fonts it removes named. The settings it had are
	 * kept as a restore point, so it can be taken back.
	 *
	 * @param int                                                                    $post_id Post id, not a revision.
	 * @param array{settings:array<int,string>, globals:array<int,string>, kit:bool} $removal What is taken away.
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	public static function elementor_settings( int $post_id, array $removal ): ?array {
		if ( ! Meta_Set_Tool::takes_settings( $removal ) ) {
			return null;
		}

		$page    = self::page_ref( $post_id );
		$restore = Elementor_Support::settings_restore_hint( $post_id )['note'];
		$names   = array_values(
			array_diff(
				array_map( 'strval', (array) ( $removal['settings'] ?? array() ) ),
				array( 'system_colors', 'custom_colors', 'system_typography', 'custom_typography' )
			)
		);

		if ( ! empty( $removal['kit'] ) ) {
			$what = self::label_list(
				array_merge(
					array_map( 'strval', (array) ( $removal['globals'] ?? array() ) ),
					array_map(
						static function ( string $name ): string {
							return '"' . self::clip( $name ) . '"';
						},
						$names
					)
				)
			);

			return array(
				/* translators: 1: what is taken away, e.g. 'the global colour "Primary" and "custom_css"', 2: the kit post. */
				sprintf( __( 'Take %1$s away from Elementor\'s Site Settings, kept in %2$s', 'gripmcp' ), $what, $page ),
				/* translators: 1: what was taken away, 2: the kit post, 3: how the kept settings are put back. */
				sprintf( __( 'Took %1$s away from Elementor\'s Site Settings, kept in %2$s. %3$s', 'gripmcp' ), $what, $page, $restore ),
				self::UNDO_YES,
			);
		}

		if ( empty( $names ) ) {
			return null;
		}

		return array(
			/* translators: 1: page, 2: list of setting names. */
			sprintf( __( 'Take these Elementor page settings away from %1$s: %2$s', 'gripmcp' ), $page, self::name_list( $names ) ),
			/* translators: 1: page, 2: list of setting names, 3: how the kept settings are put back. */
			sprintf( __( 'Took these Elementor page settings away from %1$s: %2$s. %3$s', 'gripmcp' ), $page, self::name_list( $names ), $restore ),
			self::UNDO_YES,
		);
	}

	/**
	 * A plugin ability: the one that does the work, when the call wraps it
	 * (mcp-adapter/execute-ability), by its label when it has one, with the
	 * item it acts on and the rest of its input. A permanent WooCommerce
	 * product delete is described as wc_products_delete describes it.
	 *
	 * @param string $name  Ability name, as called.
	 * @param mixed  $input Its input.
	 * @return array{0:string, 1:string, 2:string}
	 */
	private static function ability( string $name, $input ): array {
		$call  = Ability_Call::resolve( $name, $input );
		$name  = $call['name'];
		$input = $call['input'];

		$mapped = Ability_Call::equivalent( $name, $input );
		if ( null !== $mapped ) {
			$sentences = self::sentences( $mapped[0], $mapped[1] );
			if ( null !== $sentences ) {
				return $sentences;
			}
		}

		$label = '';
		$ability = Ability_Call::ability( $name );
		if ( null !== $ability && method_exists( $ability, 'get_label' ) ) {
			$label = trim( (string) $ability->get_label() );
		}

		$what = '' === $label
			/* translators: %s: ability name, e.g. "forms/delete". */
			? sprintf( __( 'the ability "%s"', 'gripmcp' ), self::clip( $name ) )
			/* translators: 1: ability label, 2: ability name, e.g. "forms/delete". */
			: sprintf( __( 'the ability "%1$s" (%2$s)', 'gripmcp' ), self::clip( $label ), self::clip( $name ) );

		$target = self::ability_target( $name, $input );
		$rest   = self::ability_input( null !== $target ? array_diff_key( $input, array( $target['key'] => true ) ) : $input );
		$undo   = self::ability_undo( $name, $input );

		if ( null !== $target && '' !== $rest ) {
			return array(
				/* translators: 1: the ability, 2: the item it acts on, e.g. 'the product "Mug" (#4)', 3: its other input, e.g. "force: true". */
				sprintf( __( 'Run %1$s on %2$s, with %3$s', 'gripmcp' ), $what, $target['ref'], $rest ),
				/* translators: 1: the ability, 2: the item it acted on, 3: its other input. */
				sprintf( __( 'Ran %1$s on %2$s, with %3$s.', 'gripmcp' ), $what, $target['ref'], $rest ),
				$undo,
			);
		}

		if ( null !== $target ) {
			return array(
				/* translators: 1: the ability, 2: the item it acts on, e.g. 'the product "Mug" (#4)'. */
				sprintf( __( 'Run %1$s on %2$s', 'gripmcp' ), $what, $target['ref'] ),
				/* translators: 1: the ability, 2: the item it acted on. */
				sprintf( __( 'Ran %1$s on %2$s.', 'gripmcp' ), $what, $target['ref'] ),
				$undo,
			);
		}

		if ( '' !== $rest ) {
			return array(
				/* translators: 1: the ability, 2: its input, e.g. "id: 4, force: true". */
				sprintf( __( 'Run %1$s with %2$s', 'gripmcp' ), $what, $rest ),
				/* translators: 1: the ability, 2: its input. */
				sprintf( __( 'Ran %1$s with %2$s.', 'gripmcp' ), $what, $rest ),
				$undo,
			);
		}

		return array(
			/* translators: %s: the ability, e.g. 'the ability "Delete form" (forms/delete)'. */
			sprintf( __( 'Run %s', 'gripmcp' ), $what ),
			/* translators: %s: the ability. */
			sprintf( __( 'Ran %s.', 'gripmcp' ), $what ),
			$undo,
		);
	}

	/**
	 * The post, page or product an ability call acts on, when its input names
	 * one by id and its name says what kind of item that is: "product_id",
	 * "post_id" or "page_id", or "id" for an ability whose name ends in
	 * products-get/-update/-delete (or posts-, pages-). Named only for someone
	 * who may read it. Null otherwise: an "id" may be an order, a user or a
	 * review, and naming the wrong item would mislead the person deciding.
	 *
	 * @param string               $name  Ability name.
	 * @param array<string, mixed> $input Its input.
	 * @return array{key:string, ref:string}|null
	 */
	private static function ability_target( string $name, array $input ): ?array {
		$last = strtolower( (string) substr( (string) strrchr( '/' . $name, '/' ), 1 ) );

		$keys = array(
			'product_id' => array( 'product', 'product_variation' ),
			'post_id'    => array(),
			'page_id'    => array( 'page' ),
		);
		if ( 1 === preg_match( '/^products?[-_](get|update|delete|duplicate)$/', $last ) ) {
			$keys['id'] = array( 'product', 'product_variation' );
		} elseif ( 1 === preg_match( '/^(posts?|pages?)[-_](get|update|delete|duplicate)$/', $last, $match ) ) {
			$keys['id'] = 0 === strpos( $match[1], 'page' ) ? array( 'page' ) : array();
		}

		foreach ( $keys as $key => $types ) {
			if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) || 1 !== preg_match( '/^\d+$/', (string) $input[ $key ] ) ) {
				continue;
			}

			$id   = (int) $input[ $key ];
			$post = $id > 0 ? get_post( $id ) : null;

			if ( ! $post instanceof \WP_Post || ( ! empty( $types ) && ! in_array( $post->post_type, $types, true ) ) ) {
				continue;
			}

			$ref = current_user_can( 'read_post', $id )
				? self::ref( self::post_noun( $post ), self::post_name( $post ), $id )
				: self::ref( self::post_noun( $post ), '', $id );

			return array(
				'key' => $key,
				'ref' => $ref,
			);
		}

		return null;
	}

	/**
	 * An ability's input as "name: Mug, regular_price: 9", the first four
	 * plain values, then how many more fields there are.
	 *
	 * @param array<string, mixed> $input Input.
	 */
	private static function ability_input( array $input ): string {
		$parts = array();
		$more  = 0;

		foreach ( $input as $key => $value ) {
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			} elseif ( null === $value ) {
				$value = 'null';
			}

			if ( ! is_scalar( $value ) || count( $parts ) >= 4 ) {
				++$more;
				continue;
			}

			$parts[] = $key . ': ' . self::clip( (string) $value, 40 );
		}

		if ( $more > 0 ) {
			/* translators: %d: number of further fields. */
			$parts[] = sprintf( _n( '%d more field', '%d more fields', $more, 'gripmcp' ), $more );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Whether an ability call can be taken back: a delete asked to skip the
	 * trash ("force": true) cannot. Anything else is not known.
	 *
	 * @param string               $name  Ability name.
	 * @param array<string, mixed> $input Its input.
	 */
	private static function ability_undo( string $name, array $input ): string {
		$last = strtolower( (string) substr( (string) strrchr( '/' . $name, '/' ), 1 ) );

		if ( 1 === preg_match( '/(^|[-_])delete$/', $last ) && isset( $input['force'] ) && is_scalar( $input['force'] ) && rest_sanitize_boolean( $input['force'] ) ) {
			return self::UNDO_NO;
		}

		return self::UNDO_UNKNOWN;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * 'the page "About" (#12)', or 'the page #12' without a name.
	 *
	 * @param string $noun What the item is, e.g. "page".
	 * @param string $name Its name, or ''.
	 * @param int    $id   Its id.
	 */
	private static function ref( string $noun, string $name, int $id ): string {
		// WordPress stores names HTML-escaped ("O'Brien &amp; Co"); they are
		// given as a person reads them, as the tools' own results give them.
		$name = self::clip( Post_Presenter::decoded( $name ) );

		if ( '' === $name ) {
			/* translators: 1: kind of item, e.g. "page", 2: its id. */
			return sprintf( __( 'the %1$s #%2$d', 'gripmcp' ), $noun, $id );
		}

		/* translators: 1: kind of item, e.g. "page", 2: its name, 3: its id. */
		return sprintf( __( 'the %1$s "%2$s" (#%3$d)', 'gripmcp' ), $noun, $name, $id );
	}

	/**
	 * "1 item", "5 items".
	 *
	 * @param int $count Count.
	 */
	private static function items( int $count ): string {
		/* translators: %d: number of items. */
		return sprintf( _n( '%d item', '%d items', $count, 'gripmcp' ), $count );
	}

	/**
	 * The first few names, quoted, then "and N more".
	 *
	 * @param array<int, string> $names Names.
	 */
	public static function name_list( array $names ): string {
		$shown = array_map(
			static function ( $name ): string {
				return '"' . self::clip( (string) $name ) . '"';
			},
			array_slice( $names, 0, self::LIST_LIMIT )
		);

		return self::joined( $shown, count( $names ) - count( $shown ) );
	}

	/**
	 * The first few labels that already say what they are (Elementor's
	 * `Heading "Welcome" (#a1b2c3d)`, 'the global colour "Ink"'), so not
	 * quoted again, then "and N more".
	 *
	 * @param array<int, string> $labels Labels.
	 */
	public static function label_list( array $labels ): string {
		$shown = array_map(
			static function ( $label ): string {
				return self::clip( (string) $label, 2 * self::MAX_QUOTE );
			},
			array_slice( $labels, 0, self::LIST_LIMIT )
		);

		return self::joined( $shown, count( $labels ) - count( $shown ) );
	}

	/**
	 * Items joined as a sentence lists them, "a, b, and c", with any not
	 * shown counted at the end.
	 *
	 * @param array<int, string> $items Items shown.
	 * @param int                $more  Items not shown.
	 */
	public static function joined( array $items, int $more ): string {
		if ( $more > 0 ) {
			/* translators: %d: number of further items. */
			$items[] = sprintf( __( '%d more', 'gripmcp' ), $more );
		}

		return wp_sprintf( '%l', $items );
	}

	/**
	 * Up to three scalar arguments as "id: 5, force: true".
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 */
	private static function argument_summary( array $arguments ): string {
		$parts = array();

		foreach ( $arguments as $key => $value ) {
			// A password, key or token is never quoted.
			if ( Secret_Values::is_secret_key( (string) $key ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$parts[] = $key . ': ' . self::clip( Secret_Values::redact_command( (string) $value ), 40 );

			if ( count( $parts ) >= 3 ) {
				break;
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * A post type or taxonomy label lowered for use mid-sentence in English
	 * ("Product Variation" to "product variation"). Acronyms keep their
	 * capitals, and other languages keep the label as translated, since some
	 * capitalise nouns.
	 *
	 * @param string $label Label.
	 */
	private static function lower( string $label ): string {
		if ( 0 !== strpos( determine_locale(), 'en' ) ) {
			return $label;
		}

		$lowered = preg_replace_callback(
			'/\b[A-Z][a-z]+\b/',
			static function ( array $word ): string {
				return strtolower( $word[0] );
			},
			$label
		);

		return is_string( $lowered ) ? $lowered : $label;
	}

	/**
	 * One line of text, cut to a readable length. Not escaped: every caller's
	 * output is escaped where it is printed.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Longest length kept.
	 */
	public static function clip( string $text, int $limit = self::MAX_QUOTE ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		// Multibyte-safe: esc_html() blanks a string with a half-cut UTF-8 character.
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $text ) > $limit ) {
				$text = mb_substr( $text, 0, $limit - 3 ) . '...';
			}
		} elseif ( strlen( $text ) > $limit ) {
			$text = wp_html_excerpt( $text, $limit - 3, '...' );
		}

		return $text;
	}

	/**
	 * Arguments may hold nested objects; read them as plain arrays.
	 *
	 * @param mixed $value Value.
	 * @return array<string, mixed>
	 */
	public static function plain( $value ): array {
		$decoded = json_decode( (string) wp_json_encode( $value ), true );

		return is_array( $decoded ) ? $decoded : array();
	}
}
