<?php
/**
 * What the rest of the plugin needs to know about Elementor: whether it is
 * running, whether a post is one of its pages, and how to drop the copies of
 * a page it renders from.
 *
 * Elementor keeps three derived copies of a page besides the page cache, and
 * an edit shows only once every one of them is gone:
 *
 * - `_elementor_css`, plus a CSS file per post in uploads/elementor/css;
 * - `_elementor_element_cache`, the rendered HTML of each widget, kept for
 *   up to a day (Elementor 3.22 and later);
 * - `_elementor_page_assets`, the scripts and styles the page's widgets need.
 *
 * Elementor rebuilds all three on the next visit once they are deleted.
 *
 * It also keeps GripMCP's own records on an Elementor page (the restore
 * point, and a fingerprint of what GripMCP last saved), because the approval
 * layer reads them before any tool runs. They are read and written with
 * get_metadata()/update_metadata(), which, unlike the post-meta wrappers, do
 * not redirect a revision id to its parent.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Elementor;

use GripMCP\Licensing\Plans;
use GripMCP\Support\Page_Cache;
use GripMCP\Tools\Posts\Custom_Css;
use GripMCP\Tools\Posts\Post_Presenter;

defined( 'ABSPATH' ) || exit;

final class Elementor_Support {

	public const DATA_KEY          = '_elementor_data';
	public const MODE_KEY          = '_elementor_edit_mode';
	public const TYPE_KEY          = '_elementor_template_type';
	public const PAGE_SETTINGS_KEY = '_elementor_page_settings';
	public const CSS_KEY           = '_elementor_css';
	public const ELEMENT_CACHE_KEY = '_elementor_element_cache';
	public const PAGE_ASSETS_KEY   = '_elementor_page_assets';

	/**
	 * GripMCP's restore point: the document as it was before the last change
	 * GripMCP made, and when that change was made. After a change to the
	 * page settings it holds the document as it was then, which a restore
	 * leaves alone (see BACKUP_SETTINGS_KEY).
	 */
	public const BACKUP_KEY      = '_gripmcp_elementor_backup';
	public const BACKUP_TIME_KEY = '_gripmcp_elementor_backup_time';

	/**
	 * When the last change GripMCP made was to the page settings
	 * (wp_elementor_page_settings): only the settings it changed, each with
	 * its value before ("previous", null when it was not set) and as stored
	 * after ("written"). "template" is one of them when the page template
	 * changed. A restore puts back just those, and the layout and every other
	 * setting stay as they are. Absent after a change to the layout.
	 */
	public const BACKUP_SETTINGS_KEY = '_gripmcp_elementor_backup_settings';

	/**
	 * Fingerprint and time of the document GripMCP last saved. A page whose
	 * document no longer matches it was changed by someone else since, and
	 * putting the restore point back would throw that work away. After a
	 * page-settings change the settings it stored are compared instead (see
	 * BACKUP_SETTINGS_KEY), and only the time is read from here.
	 */
	public const WRITTEN_KEY = '_gripmcp_elementor_written';

	/**
	 * Elementor's template post type. Its posts (headers, footers, saved
	 * sections, the site kit) are rendered inside other pages, so a change to
	 * one is stale on every page that shows it, not just its own.
	 */
	public const LIBRARY_TYPE = 'elementor_library';

	/**
	 * Elementor Pro's own post types: custom fonts, custom icons and custom
	 * code. Each keeps its files or its settings outside the post, so one
	 * created as a plain post does nothing, or nothing the person can manage.
	 */
	public const PRO_TYPES = array( 'elementor_font', 'elementor_icons', 'elementor_snippet' );

	/**
	 * The post holding Elementor's Site Settings (global colours, fonts,
	 * layout), and the roles its Role Manager keeps out of the editor.
	 */
	public const KIT_OPTION   = 'elementor_active_kit';
	public const ROLES_OPTION = 'elementor_exclude_user_roles';

	/**
	 * The kit's lists of global colours and fonts, each with what one of
	 * its items is. Elements link to an item by its _id.
	 */
	private const GLOBAL_LISTS = array(
		'system_colors'     => 'colour',
		'custom_colors'     => 'colour',
		'system_typography' => 'font',
		'custom_typography' => 'font',
	);

	private const MAX_DEPTH = 12;

	/**
	 * Deepest nesting checked when a document written from outside the
	 * Elementor tools is validated. Deeper than any real page, so a broken
	 * element cannot hide below the check.
	 */
	private const VALIDATE_DEPTH = 40;

	/**
	 * Longest piece of an element's text quoted in its label.
	 */
	private const LABEL_TEXT = 40;

	/**
	 * Whether Elementor is running on this request.
	 */
	public static function active(): bool {
		return class_exists( '\Elementor\Plugin' ) || did_action( 'elementor/loaded' );
	}

	/**
	 * Whether visitors see Elementor's version of this post rather than its
	 * body. With Elementor switched off the theme renders the body again, so
	 * the answer is no.
	 *
	 * @param int $post_id Post id.
	 */
	public static function builds( int $post_id ): bool {
		return self::active() && 'builder' === (string) get_post_meta( $post_id, self::MODE_KEY, true );
	}

	/**
	 * Why an Elementor page's body cannot be edited, and what to use instead.
	 * Also covers an assistant that has no Elementor tools because Elementor
	 * was switched on after it connected.
	 *
	 * @param int $post_id Post id.
	 */
	public static function body_note( int $post_id ): string {
		if ( ! self::tools_in_plan() ) {
			return sprintf(
				/* translators: 1: post id, 2: which plan adds the Elementor tools, followed by a space, or nothing, 3: how to change the layout on this plan. */
				__( 'Post %1$d is built with Elementor, so its body is not what visitors see: Elementor renders the page from its own data and overwrites the body with a plain-text copy each time the page is saved. %2$s%3$s', 'gripmcp' ),
				$post_id,
				self::plan_note(),
				self::meta_route()
			);
		}

		return sprintf(
			/* translators: %d: post id. */
			__( 'Post %d is built with Elementor, so its body is not what visitors see: Elementor renders the page from its own data and overwrites the body with a plain-text copy each time the page is saved. Use wp_elementor_get to find the element and wp_elementor_update_widget to change it. If those tools are not available to you, Elementor was switched on after GripMCP was connected, or the Elementor tools are off in GripMCP settings: ask the person to reconnect GripMCP in their AI app, or to turn the Elementor tools on.', 'gripmcp' ),
			$post_id
		);
	}

	/**
	 * Why an image cannot be put in an Elementor page's body, and how to
	 * place it instead.
	 *
	 * @param int $post_id Post id.
	 */
	public static function image_note( int $post_id ): string {
		if ( ! self::tools_in_plan() ) {
			return sprintf(
				/* translators: 1: post id, 2: which plan adds the Elementor tools, followed by a space, or nothing, 3: how to change the layout on this plan. */
				__( 'Post %1$d is built with Elementor, so an image put in its body would not show: Elementor renders the page from its own data. Place it as an Image widget, whose "image" setting takes the media id and URL. %2$s%3$s', 'gripmcp' ),
				$post_id,
				self::plan_note(),
				self::meta_route()
			);
		}

		return sprintf(
			/* translators: %d: post id. */
			__( 'Post %d is built with Elementor, so an image put in its body would not show: Elementor renders the page from its own data. To place the image, add an Image widget with wp_elementor_add_element (its "image" setting takes the media id and URL); to change an image already on the page, use wp_elementor_update_widget on that Image widget. wp_elementor_get finds where things are. If those tools are not available to you, ask the person to reconnect GripMCP in their AI app, or to turn the Elementor tools on.', 'gripmcp' ),
			$post_id
		);
	}

	/**
	 * Whether this site's plan has the Elementor tools. On a plan without
	 * them (Explorer) the notes say so and point to the meta tools, which
	 * still read and write a layout whole, rather than to tools the
	 * assistant cannot call.
	 */
	public static function tools_in_plan(): bool {
		return Plans::tool_allowed( 'wp_elementor_update_widget' );
	}

	/**
	 * Which plan adds the Elementor tools, for a site whose plan has none,
	 * followed by a space; '' in the plugin from WordPress.org.
	 */
	public static function plan_note(): string {
		return Plans::adds_note( 'wp_elementor_update_widget' );
	}

	/**
	 * How a layout is changed on a plan without the Elementor tools.
	 */
	public static function meta_route(): string {
		return sprintf(
			/* translators: %s: meta key, _elementor_data. */
			__( 'On this plan the layout is the %s field: read it with wp_meta_get (a long layout comes in parts: put them together), make the change in it, and send the whole list back with wp_meta_set, which checks it first and keeps the previous layout. The person can also edit the page in Elementor.', 'gripmcp' ),
			self::DATA_KEY
		);
	}

	/**
	 * What puts back a layout that a meta write replaced or removed: the
	 * tool for the result's restore_with, and a sentence for its summary.
	 * Without the Elementor tools, it is the meta tools: the kept layout is
	 * read by name and written back.
	 *
	 * @return array{tool:string, note:string}
	 */
	public static function restore_hint(): array {
		if ( self::tools_in_plan() ) {
			return array(
				'tool' => 'wp_elementor_restore',
				'note' => __( 'The previous Elementor layout was kept: wp_elementor_restore puts it back.', 'gripmcp' ),
			);
		}

		return array(
			'tool' => 'wp_meta_set',
			'note' => sprintf(
				/* translators: 1: meta key holding the kept layout, 2: meta key, _elementor_data. */
				__( 'The previous Elementor layout was kept in %1$s: to put it back, read that field with wp_meta_get (every part, when it is long) and write its whole value to %2$s with wp_meta_set.', 'gripmcp' ),
				self::BACKUP_KEY,
				self::DATA_KEY
			),
		);
	}

	/**
	 * What puts back Elementor settings that a meta write took away: the
	 * tool for the result's restore_with, and a sentence for its summary.
	 * wp_elementor_restore puts back a page's settings where the plan has
	 * it; it never covers the kit, and without it the kept settings are
	 * read and written back with the meta tools.
	 *
	 * @param int $post_id Post id.
	 * @return array{tool:string, note:string}
	 */
	public static function settings_restore_hint( int $post_id ): array {
		if ( self::tools_in_plan() && ! self::is_kit( $post_id ) ) {
			return array(
				'tool' => 'wp_elementor_restore',
				'note' => __( 'The settings it had were kept: wp_elementor_restore puts them back.', 'gripmcp' ),
			);
		}

		return array(
			'tool' => 'wp_meta_set',
			'note' => sprintf(
				/* translators: 1: meta key holding the kept settings, 2: meta key, _elementor_page_settings. */
				__( 'The settings it had were kept in %1$s, under "previous" (null: not set): to put them back, read that field with wp_meta_get, then write %2$s with wp_meta_set holding the settings it has now with those put back.', 'gripmcp' ),
				self::BACKUP_SETTINGS_KEY,
				self::PAGE_SETTINGS_KEY
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* The stored document                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * A post's Elementor document, or null when it has none or it does not
	 * parse.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, mixed>|null
	 */
	public static function document( int $post_id ): ?array {
		$raw = get_metadata( 'post', $post_id, self::DATA_KEY, true );

		// Elementor before 2.0 stored an array rather than a JSON string.
		if ( is_array( $raw ) ) {
			return $raw;
		}

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		$decoded = json_decode( $raw, true );

		// A document that arrived through an SQL-level import or a migration
		// plugin can still carry slashes that Elementor's own save would have
		// consumed.
		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( wp_unslash( $raw ), true );
		}

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * A fingerprint of a document, for telling whether two are the same.
	 *
	 * @param array<int|string, mixed> $document Document.
	 */
	public static function fingerprint( array $document ): string {
		$encoded = wp_json_encode( $document );

		return is_string( $encoded ) ? md5( $encoded ) : '';
	}

	/**
	 * Elementor's document object for a post, or null when its API is not
	 * there or the post is not one of its documents.
	 *
	 * @param int $post_id Post id.
	 */
	public static function document_object( int $post_id ): ?object {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return null;
		}

		try {
			$plugin = \Elementor\Plugin::$instance;

			if ( ! is_object( $plugin ) || ! isset( $plugin->documents ) || ! is_object( $plugin->documents ) || ! method_exists( $plugin->documents, 'get' ) ) {
				return null;
			}

			$document = $plugin->documents->get( $post_id, false );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}

		return is_object( $document ) ? $document : null;
	}

	/* ------------------------------------------------------------------ */
	/* GripMCP's records on a page                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The restore point, or null when there is none.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, mixed>|null
	 */
	public static function backup( int $post_id ): ?array {
		$backup = get_metadata( 'post', $post_id, self::BACKUP_KEY, true );

		return is_array( $backup ) && ! empty( $backup ) ? $backup : null;
	}

	/**
	 * When the restore point was taken (unix time), or 0.
	 *
	 * @param int $post_id Post id.
	 */
	public static function backup_time( int $post_id ): int {
		return (int) get_metadata( 'post', $post_id, self::BACKUP_TIME_KEY, true );
	}

	/**
	 * Keep a document as the restore point, with the page settings a
	 * settings change replaced, or none: the last change was to the layout.
	 *
	 * Slashed because update_metadata() unslashes, and a document with an
	 * escape sequence in it would otherwise lose its backslashes.
	 *
	 * @param int                                                                   $post_id  Post id.
	 * @param array<int, mixed>                                                     $document Document.
	 * @param array{previous:array<string,mixed>, written:array<string,mixed>}|null $settings The settings a settings change replaced (see BACKUP_SETTINGS_KEY); null when the change was to the layout.
	 */
	public static function store_backup( int $post_id, array $document, ?array $settings = null ): void {
		update_metadata( 'post', $post_id, self::BACKUP_KEY, wp_slash( $document ) );
		update_metadata( 'post', $post_id, self::BACKUP_TIME_KEY, time() );

		if ( null !== $settings ) {
			self::keep_settings_point( $post_id, $settings );
		} elseif ( metadata_exists( 'post', $post_id, self::BACKUP_SETTINGS_KEY ) ) {
			// Read from the meta cache, so a page that never had one costs no query.
			delete_metadata( 'post', $post_id, self::BACKUP_SETTINGS_KEY );
		}
	}

	/**
	 * Replace the settings part of the restore point and nothing else: the
	 * time it was taken stands. A restore uses this to record what it stored.
	 *
	 * @param int                                                              $post_id Post id.
	 * @param array{previous:array<string,mixed>, written:array<string,mixed>} $point   The settings restore point.
	 */
	public static function keep_settings_point( int $post_id, array $point ): void {
		update_metadata( 'post', $post_id, self::BACKUP_SETTINGS_KEY, wp_slash( $point ) );
	}

	/**
	 * The page settings the restore point puts back, or null when the last
	 * change was to the layout.
	 *
	 * @param int $post_id Post id.
	 * @return array{previous:array<string,mixed>, written:array<string,mixed>}|null
	 */
	public static function backup_settings( int $post_id ): ?array {
		$kept = get_metadata( 'post', $post_id, self::BACKUP_SETTINGS_KEY, true );

		if ( ! is_array( $kept ) || empty( $kept['previous'] ) || ! is_array( $kept['previous'] ) ) {
			return null;
		}

		return array(
			'previous' => $kept['previous'],
			'written'  => isset( $kept['written'] ) && is_array( $kept['written'] ) ? $kept['written'] : array(),
		);
	}

	/**
	 * The page template in use, "default" when none is set.
	 *
	 * @param int $post_id Post id.
	 */
	public static function page_template( int $post_id ): string {
		$template = (string) get_metadata( 'post', $post_id, '_wp_page_template', true );

		return '' === $template ? 'default' : $template;
	}

	/**
	 * Some of a page's settings as stored now, by name: null for one that is
	 * not set, and "template" for the page template.
	 *
	 * @param int                    $post_id Post id.
	 * @param array<int, string|int> $keys    Setting names.
	 * @return array<string, mixed>
	 */
	public static function settings_values( int $post_id, array $keys ): array {
		$settings = self::page_settings( $post_id );
		$out      = array();

		foreach ( $keys as $key ) {
			$key         = (string) $key;
			$out[ $key ] = 'template' === $key ? self::page_template( $post_id ) : ( $settings[ $key ] ?? null );
		}

		return $out;
	}

	/**
	 * Whether two setting values are the same, whatever the order of an
	 * object's keys: Elementor's editor saves them in the order of its panel,
	 * GripMCP in the order they were sent. The order of a list's items still
	 * counts. A setting not set and one set to "" are the same, since the
	 * editor leaves out a value that is its control's default (a switcher
	 * that is off, an empty choice).
	 *
	 * @param mixed $a One value.
	 * @param mixed $b The other.
	 */
	public static function same_value( $a, $b ): bool {
		return self::comparable( $a ) === self::comparable( $b );
	}

	/**
	 * A setting value as text that is the same for values same_value() takes
	 * as equal.
	 *
	 * @param mixed $value Value.
	 */
	public static function comparable( $value ): string {
		$encoded = wp_json_encode( self::key_sorted( null === $value ? '' : $value ) );

		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * A value with every object's keys sorted; a list keeps its order.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Current depth.
	 * @return mixed
	 */
	private static function key_sorted( $value, int $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > self::VALIDATE_DEPTH ) {
			return $value;
		}

		// An empty array counts as a list. This test also works on PHP 7.4.
		if ( array_values( $value ) !== $value ) {
			ksort( $value );
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::key_sorted( $item, $depth + 1 );
		}

		return $value;
	}

	/**
	 * The settings of a settings restore point that something other than
	 * GripMCP changed after GripMCP stored them: putting those back would
	 * replace that change. A setting already put back to the value the
	 * restore gives it (the editor switched it back by hand) does not count:
	 * restoring it loses nothing.
	 *
	 * @param int                                                              $post_id Post id.
	 * @param array{previous:array<string,mixed>, written:array<string,mixed>} $point   The settings restore point.
	 * @return array<int, string>
	 */
	public static function settings_changed( int $post_id, array $point ): array {
		$written  = isset( $point['written'] ) && is_array( $point['written'] ) ? $point['written'] : array();
		$previous = isset( $point['previous'] ) && is_array( $point['previous'] ) ? $point['previous'] : array();
		$now      = self::settings_values( $post_id, array_keys( $written ) );
		$out      = array();

		foreach ( $written as $key => $value ) {
			$current = $now[ (string) $key ] ?? null;

			if ( ! self::same_value( $value, $current ) && ! self::same_value( $previous[ $key ] ?? null, $current ) ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * Whether the settings a settings restore point puts back already have
	 * the values it would give them, so restoring would change nothing.
	 *
	 * @param int                                                              $post_id Post id.
	 * @param array{previous:array<string,mixed>, written:array<string,mixed>} $point   The settings restore point.
	 */
	public static function settings_restored( int $post_id, array $point ): bool {
		$now = self::settings_values( $post_id, array_keys( $point['previous'] ) );

		foreach ( $point['previous'] as $key => $value ) {
			if ( ! self::same_value( $value, $now[ (string) $key ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Record what GripMCP has just saved.
	 *
	 * @param int               $post_id  Post id.
	 * @param array<int, mixed> $document The document as stored.
	 */
	public static function mark_written( int $post_id, array $document ): void {
		update_metadata(
			'post',
			$post_id,
			self::WRITTEN_KEY,
			array(
				'hash' => self::fingerprint( $document ),
				'time' => time(),
			)
		);
	}

	/**
	 * When GripMCP last saved the page (unix time), or 0.
	 *
	 * @param int $post_id Post id.
	 */
	public static function written_time( int $post_id ): int {
		$written = get_metadata( 'post', $post_id, self::WRITTEN_KEY, true );

		return is_array( $written ) && isset( $written['time'] ) ? (int) $written['time'] : 0;
	}

	/**
	 * Whether something other than GripMCP (the Elementor editor, an import,
	 * another tool) changed what a restore would put back, after GripMCP
	 * last saved it. After a page-settings change that is only the settings
	 * the change touched: the layout and the other settings are not put
	 * back, so changes to them lose nothing. Otherwise it is the layout.
	 * A restore point with no record of GripMCP's save (one kept by an
	 * earlier build, which kept none) cannot be told apart from a page changed
	 * since, so it counts as changed: restoring it needs force, which is
	 * held. False for an unreadable page, or no restore point at all.
	 *
	 * @param int $post_id Post id.
	 */
	public static function changed_since_write( int $post_id ): bool {
		$point = self::backup_settings( $post_id );

		if ( null !== $point ) {
			return ! empty( self::settings_changed( $post_id, $point ) );
		}

		$written = get_metadata( 'post', $post_id, self::WRITTEN_KEY, true );

		if ( ! is_array( $written ) || empty( $written['hash'] ) ) {
			return null !== self::backup( $post_id );
		}

		$current = self::document( $post_id );

		return null !== $current && self::fingerprint( $current ) !== (string) $written['hash'];
	}

	/**
	 * Who saved the page most recently after a given time, from its
	 * revisions, or '' when that is not known.
	 *
	 * @param int $post_id Post id.
	 * @param int $since   Unix time.
	 */
	public static function last_editor( int $post_id, int $since ): string {
		$revisions = wp_get_post_revisions(
			$post_id,
			array(
				'posts_per_page' => 5,
				'check_enabled'  => false,
			)
		);

		foreach ( $revisions as $revision ) {
			if ( wp_is_post_autosave( $revision ) ) {
				continue;
			}

			if ( (int) strtotime( Post_Presenter::date_gmt( $revision ) . ' UTC' ) <= $since ) {
				return '';
			}

			$user = get_userdata( (int) $revision->post_author );

			return $user instanceof \WP_User ? (string) $user->display_name : '';
		}

		return '';
	}

	/**
	 * The meta keys a call deletes that hold an Elementor page's layout
	 * (its document, or the flag that has Elementor render it), or none.
	 * Without either, visitors get only the plain-text copy in the body.
	 *
	 * @param int                $post_id Post id.
	 * @param array<int, string> $deleted Meta keys the call deletes.
	 * @return array<int, string>
	 */
	public static function layout_keys( int $post_id, array $deleted ): array {
		if ( ! self::builds( $post_id ) ) {
			return array();
		}

		return array_values( array_intersect( array( self::DATA_KEY, self::MODE_KEY ), array_map( 'strval', $deleted ) ) );
	}

	/**
	 * The layout meta keys a write of these values takes away from an
	 * Elementor page, or none. Deleting a key is not the only way: an empty
	 * document, one that leaves out elements the page has now, or an edit
	 * mode other than "builder" each take content off the page. So each
	 * counts as a removal, held like removing an element. A document that
	 * would break the page is not counted: it is refused outright (see
	 * meta_refusal()).
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $meta    Meta key => value being written; null deletes.
	 * @return array<int, string>
	 */
	public static function layout_removals( int $post_id, array $meta ): array {
		if ( ! self::builds( $post_id ) ) {
			return array();
		}

		$out = array();

		if ( array_key_exists( self::DATA_KEY, $meta ) && self::removed_elements( $post_id, $meta[ self::DATA_KEY ] )['count'] > 0 ) {
			$out[] = self::DATA_KEY;
		}

		if ( array_key_exists( self::MODE_KEY, $meta ) && ( ! is_scalar( $meta[ self::MODE_KEY ] ) || 'builder' !== (string) $meta[ self::MODE_KEY ] ) ) {
			$out[] = self::MODE_KEY;
		}

		return $out;
	}

	/**
	 * The Elementor settings a write of `_elementor_page_settings` takes away
	 * from a post: the settings it has now that the new value leaves out or
	 * empties (deleting the field takes them all), and on the active kit,
	 * where the site's Site Settings are kept, also each global colour and
	 * font it removes, by name. Elementor uses the settings of a page it
	 * builds, and the kit's on every page it builds, so a page counts while
	 * Elementor builds it and the active kit always does (its settings come
	 * back into use when Elementor runs again). None when nothing is taken
	 * away, or for a value meta_refusal() refuses.
	 *
	 * @param int   $post_id Post id, not a revision.
	 * @param mixed $value   The settings written; null deletes the field.
	 * @return array{settings:array<int,string>, globals:array<int,string>, kit:bool}
	 */
	public static function settings_removal( int $post_id, $value ): array {
		$none = array(
			'settings' => array(),
			'globals'  => array(),
			'kit'      => false,
		);
		$kit  = self::is_kit( $post_id );

		if ( $post_id <= 0 || ( ! $kit && ! self::builds( $post_id ) ) ) {
			return $none;
		}

		$current = self::page_settings( $post_id );

		if ( empty( $current ) ) {
			return $none;
		}

		if ( is_object( $value ) ) {
			$value = json_decode( (string) wp_json_encode( $value ), true );
		}

		// Text or a list is refused before it is written (meta_refusal()).
		if ( null !== $value && ( ! is_array( $value ) || ( array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) ) {
			return $none;
		}

		$new      = is_array( $value ) ? $value : array();
		$settings = array();

		foreach ( $current as $key => $old ) {
			if ( ! self::is_empty_setting( $old ) && ( ! array_key_exists( $key, $new ) || self::is_empty_setting( $new[ $key ] ) ) ) {
				$settings[] = (string) $key;
			}
		}

		$globals = array();

		if ( $kit ) {
			foreach ( self::GLOBAL_LISTS as $key => $kind ) {
				$kept = array();

				foreach ( is_array( $new[ $key ] ?? null ) ? $new[ $key ] : array() as $item ) {
					if ( is_array( $item ) && isset( $item['_id'] ) && is_scalar( $item['_id'] ) ) {
						$kept[ (string) $item['_id'] ] = true;
					}
				}

				foreach ( is_array( $current[ $key ] ?? null ) ? $current[ $key ] : array() as $item ) {
					if ( is_array( $item ) && isset( $item['_id'] ) && is_scalar( $item['_id'] ) && ! isset( $kept[ (string) $item['_id'] ] ) ) {
						$title     = isset( $item['title'] ) && is_scalar( $item['title'] ) && '' !== trim( (string) $item['title'] ) ? (string) $item['title'] : (string) $item['_id'];
						$globals[] = 'colour' === $kind
							/* translators: %s: name of a global colour, e.g. "Primary". */
							? sprintf( __( 'the global colour "%s"', 'gripmcp' ), $title )
							/* translators: %s: name of a global font, e.g. "Primary". */
							: sprintf( __( 'the global font "%s"', 'gripmcp' ), $title );
					}
				}
			}
		}

		return array(
			'settings' => $settings,
			'globals'  => $globals,
			'kit'      => $kit && ( ! empty( $settings ) || ! empty( $globals ) ),
		);
	}

	/**
	 * Whether a setting holds nothing: Elementor leaves out a value that is
	 * its control's default, so null, "" and an empty list all mean unset.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_empty_setting( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}

	/**
	 * A fingerprint of a post's Elementor settings, for telling whether they
	 * changed while a removal of them waited for approval.
	 *
	 * @param int $post_id Post id.
	 */
	public static function settings_state( int $post_id ): string {
		return md5( self::comparable( self::page_settings( $post_id ) ) );
	}

	/**
	 * After the meta tools took Elementor settings away, keep them as the
	 * post's restore point, the way wp_elementor_page_settings keeps the
	 * settings it changes: each setting the write changed, as it was and as
	 * it is stored now (see BACKUP_SETTINGS_KEY). That write is the newest
	 * change, so it replaces a restore point kept before. Nothing is kept
	 * when the settings did not change.
	 *
	 * @param int                  $post_id Post id, not a revision.
	 * @param array<string, mixed> $before  The settings before the write.
	 * @return bool Whether a restore point was kept.
	 */
	public static function keep_settings_restore_point( int $post_id, array $before ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		$after = self::page_settings( $post_id );
		$point = array(
			'previous' => array(),
			'written'  => array(),
		);

		foreach ( array_unique( array_map( 'strval', array_merge( array_keys( $before ), array_keys( $after ) ) ) ) as $key ) {
			$old = $before[ $key ] ?? null;
			$now = $after[ $key ] ?? null;

			// A setting stored empty and then taken away counts too, so the
			// settings are put back exactly as they were.
			if ( array_key_exists( $key, $before ) !== array_key_exists( $key, $after ) || ! self::same_value( $old, $now ) ) {
				$point['previous'][ $key ] = $old;
				$point['written'][ $key ]  = $now;
			}
		}

		if ( empty( $point['previous'] ) ) {
			return false;
		}

		$layout = self::document( $post_id ) ?? array();
		self::store_backup( $post_id, $layout, $point );
		self::mark_written( $post_id, $layout );

		return true;
	}

	/**
	 * The elements a page has now that writing a value as its document would
	 * take away: the outermost of them (as elements and as labels), and how
	 * many in all. None when the value would break the page, since that
	 * write is refused.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $value   Value being written as the document; null or '' deletes it.
	 * @return array{elements:array<int,array<string,mixed>>, labels:array<int,string>, count:int, empties:bool}
	 */
	public static function removed_elements( int $post_id, $value ): array {
		$out     = array(
			'elements' => array(),
			'labels'   => array(),
			'count'    => 0,
			'empties'  => false,
		);
		$current = self::document( $post_id );

		if ( null === $current || empty( $current ) || null !== self::document_problem( $value ) ) {
			return $out;
		}

		$new  = self::parse( $value ) ?? array();
		$kept = array();
		self::ids_in( $new, $kept );

		self::gone( $current, array_flip( $kept ), $out, false );

		$out['empties'] = $out['count'] > 0 && empty( $new );

		return $out;
	}

	/**
	 * Gather the elements whose ids are missing from a set of kept ids.
	 *
	 * @param array<int, mixed>    $elements Element list.
	 * @param array<string, int>   $kept     Ids kept, as keys.
	 * @param array<string, mixed> $out      Result, by reference (see removed_elements()).
	 * @param bool                 $inside   Whether an ancestor is already missing.
	 * @param int                  $depth    Current depth.
	 */
	private static function gone( array $elements, array $kept, array &$out, bool $inside, int $depth = 0 ): void {
		if ( $depth > self::VALIDATE_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['id'] ) || ! is_scalar( $element['id'] ) ) {
				continue;
			}

			$missing = ! isset( $kept[ (string) $element['id'] ] );

			if ( $missing ) {
				++$out['count'];

				if ( ! $inside ) {
					$out['elements'][] = $element;
					$out['labels'][]   = self::label( $element );
				}
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::gone( $element['elements'], $kept, $out, $inside || $missing, $depth + 1 );
			}
		}
	}

	/**
	 * Every element id in a document.
	 *
	 * @param array<int|string, mixed> $elements Element list.
	 * @param array<int, string>       $ids      Accumulated ids, by reference.
	 * @param int                      $depth    Current depth.
	 */
	private static function ids_in( array $elements, array &$ids, int $depth = 0 ): void {
		if ( $depth > self::VALIDATE_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( isset( $element['id'] ) && is_scalar( $element['id'] ) ) {
				$ids[] = (string) $element['id'];
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::ids_in( $element['elements'], $ids, $depth + 1 );
			}
		}
	}

	/**
	 * A value about to be written as `_elementor_data`, read as Elementor
	 * will read it: one json_decode(), no unslashing. Null for a value that
	 * deletes the document (null, '') or that Elementor could not read.
	 *
	 * @param mixed $value Value.
	 * @return array<int|string, mixed>|null
	 */
	public static function parse( $value ): ?array {
		if ( is_object( $value ) ) {
			$value = json_decode( (string) wp_json_encode( $value ), true );
		}

		if ( is_array( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		$decoded = json_decode( $value, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * What is wrong with a value written as `_elementor_data`, or null when
	 * Elementor can render it (an empty list included) or the value deletes
	 * the document.
	 *
	 * Elementor takes every element to be an object with a string elType,
	 * and every widget to have a widgetType. Anything else is a fatal error
	 * on the page, for every visitor.
	 *
	 * @param mixed $value Value.
	 */
	public static function document_problem( $value ): ?string {
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return null;
		}

		$document = self::parse( $value );

		if ( null === $document ) {
			return __( 'it is not valid JSON', 'gripmcp' );
		}

		return self::elements_problem( $document, '', 0 );
	}

	/**
	 * What is wrong with an element list, or null.
	 *
	 * @param array<int|string, mixed> $elements Element list.
	 * @param string                   $where    Position of the list's holder, '' at the top.
	 * @param int                      $depth    Current depth.
	 */
	private static function elements_problem( array $elements, string $where, int $depth ): ?string {
		if ( $depth > self::VALIDATE_DEPTH ) {
			return null;
		}

		if ( array() !== $elements && array_keys( $elements ) !== range( 0, count( $elements ) - 1 ) ) {
			return '' === $where
				? __( 'the document is an object rather than a list of elements', 'gripmcp' )
				/* translators: %s: element position, e.g. "element [0][2]". */
				: sprintf( __( 'the "elements" of %s are an object rather than a list', 'gripmcp' ), $where );
		}

		foreach ( $elements as $index => $element ) {
			$at = '' === $where
				/* translators: %d: position in the list, from 0. */
				? sprintf( __( 'element [%d]', 'gripmcp' ), $index )
				: $where . '[' . $index . ']';

			if ( ! is_array( $element ) || ( array() !== $element && array_keys( $element ) === range( 0, count( $element ) - 1 ) ) ) {
				/* translators: %s: element position, e.g. "element [0][2]". */
				return sprintf( __( '%s is not an element object', 'gripmcp' ), $at );
			}

			if ( ! isset( $element['id'] ) || ! is_scalar( $element['id'] ) || '' === trim( (string) $element['id'] ) ) {
				/* translators: %s: element position, e.g. "element [0][2]". */
				return sprintf( __( '%s has no "id"', 'gripmcp' ), $at );
			}

			if ( ! isset( $element['elType'] ) || ! is_string( $element['elType'] ) || '' === trim( $element['elType'] ) ) {
				/* translators: %s: element position, e.g. "element [0][2]". */
				return sprintf( __( '%s has no "elType"', 'gripmcp' ), $at );
			}

			if ( 'widget' === $element['elType'] && ( ! isset( $element['widgetType'] ) || ! is_string( $element['widgetType'] ) || '' === trim( $element['widgetType'] ) ) ) {
				/* translators: %s: element position, e.g. "element [0][2]". */
				return sprintf( __( '%s is a widget with no "widgetType"', 'gripmcp' ), $at );
			}

			if ( isset( $element['settings'] ) && ( ! is_array( $element['settings'] ) || ( array() !== $element['settings'] && array_keys( $element['settings'] ) === range( 0, count( $element['settings'] ) - 1 ) ) ) ) {
				/* translators: %s: element position, e.g. "element [0][2]". */
				return sprintf( __( 'the "settings" of %s are not an object', 'gripmcp' ), $at );
			}

			if ( isset( $element['elements'] ) ) {
				if ( ! is_array( $element['elements'] ) ) {
					/* translators: %s: element position, e.g. "element [0][2]". */
					return sprintf( __( 'the "elements" of %s are not a list', 'gripmcp' ), $at );
				}

				$problem = self::elements_problem( $element['elements'], $at, $depth + 1 );

				if ( null !== $problem ) {
					return $problem;
				}
			}
		}

		return null;
	}

	/**
	 * The refusal for a write of Elementor's meta that would break the page
	 * for every visitor, or null when the values are fine.
	 *
	 * `_elementor_data` must be a list of well-formed elements, and
	 * `_elementor_page_settings` a settings object: Elementor reads either in
	 * any other shape with a fatal error (a page-settings value of "{}", a
	 * string, is one). So does a well-formed one holding a value in a shape
	 * its control does not take, such as a list as a heading's tag (see
	 * Elementor_Values). The meta tools and the REST API write them as
	 * given, so they are checked here first. Values the page already has are
	 * not checked again, so a page that renders is never refused for them.
	 *
	 * @param array<string, mixed> $meta    Meta key => value being written; null deletes.
	 * @param int                  $post_id The post written to, or 0 for a new one.
	 */
	public static function meta_refusal( array $meta, int $post_id = 0 ): ?string {
		$guidance = self::tools_in_plan()
			? __( 'Change Elementor pages with the wp_elementor_* tools (wp_elementor_update_widget, wp_elementor_add_element, wp_elementor_page_settings and the others), which check what they save and keep a restore point.', 'gripmcp' )
			: __( 'Read the field\'s current value with wp_meta_get (every part, when it is long), make the change in it, and send the whole value back.', 'gripmcp' );

		if ( array_key_exists( self::DATA_KEY, $meta ) ) {
			$problem = self::document_problem( $meta[ self::DATA_KEY ] );

			if ( null !== $problem ) {
				return sprintf(
					/* translators: 1: what is wrong, e.g. 'element [0] has no "elType"', 2: advice on the right tools. */
					__( 'Nothing was written: this _elementor_data would break the page for every visitor, because %1$s. Every element needs an "id" and an "elType", a widget also needs a "widgetType", and "settings" and "elements" must be an object and a list. %2$s', 'gripmcp' ),
					$problem,
					$guidance
				);
			}

			$document = self::parse( $meta[ self::DATA_KEY ] );
			$wrong    = null === $document ? null : Elementor_Values::document_problem( $document, $post_id > 0 ? self::document( $post_id ) : null );

			if ( null !== $wrong ) {
				return sprintf(
					/* translators: 1: where the value is and what is wrong with it, 2: advice on the right tools. */
					__( 'Nothing was written: this _elementor_data has a value in a form Elementor cannot use, which breaks the page or does nothing: %1$s. %2$s', 'gripmcp' ),
					$wrong,
					$guidance
				);
			}
		}

		if ( array_key_exists( self::PAGE_SETTINGS_KEY, $meta ) ) {
			$settings = $meta[ self::PAGE_SETTINGS_KEY ];

			if ( is_object( $settings ) ) {
				$settings = json_decode( (string) wp_json_encode( $settings ), true );
			}

			$listed = is_array( $settings ) && array() !== $settings && array_keys( $settings ) === range( 0, count( $settings ) - 1 );

			if ( null !== $settings && ( ! is_array( $settings ) || $listed ) ) {
				return sprintf(
					/* translators: %s: advice on the right tools. */
					__( 'Nothing was written: _elementor_page_settings must be a settings object such as {"hide_title": "yes"}. Elementor fails on the page when it is text (even "{}") or a list. %s', 'gripmcp' ),
					$guidance
				);
			}

			$controls = is_array( $settings ) && $post_id > 0 ? Elementor_Values::document_controls( $post_id ) : null;
			$known    = $post_id > 0 ? self::page_settings( $post_id ) : array();

			// A setting written back as the restore point kept it was the
			// post's own until a meta write took it away, so it is not
			// checked again either: putting it back must not be refused.
			$kept = $post_id > 0 && is_array( $settings ) ? self::backup_settings( $post_id ) : null;
			foreach ( null === $kept ? array() : $kept['previous'] as $key => $old ) {
				if ( null !== $old && array_key_exists( $key, $settings ) && self::same_value( $settings[ $key ], $old ) ) {
					$known[ $key ] = $settings[ $key ];
				}
			}

			$wrong = null === $controls ? array() : Elementor_Values::problems( $controls, $settings, $known );

			if ( ! empty( $wrong ) ) {
				return sprintf(
					/* translators: 1: what is wrong with the values, 2: advice on the right tools. */
					__( 'Nothing was written: these _elementor_page_settings values are in a form Elementor cannot use, which breaks the page or does nothing: %1$s. %2$s', 'gripmcp' ),
					Elementor_Values::listing( $wrong ),
					$guidance
				);
			}
		}

		// Elementor's custom CSS (an element's or the page's custom_css; on the
		// kit, the whole site's) is CSS printed on the site. While the tools
		// may not change such CSS (Custom_Css::writable()), a write that
		// changes any of it is refused; the rest of a layout still saves.
		if ( ! Custom_Css::writable() ) {
			if ( array_key_exists( self::DATA_KEY, $meta ) && self::custom_css( self::parse( $meta[ self::DATA_KEY ] ) ) !== self::custom_css( $post_id > 0 ? self::document( $post_id ) : null ) ) {
				return Custom_Css::read_only();
			}

			if ( array_key_exists( self::PAGE_SETTINGS_KEY, $meta ) ) {
				$settings = $meta[ self::PAGE_SETTINGS_KEY ];
				$settings = is_object( $settings ) ? json_decode( (string) wp_json_encode( $settings ), true ) : $settings;

				if ( self::custom_css( $settings ) !== self::custom_css( $post_id > 0 ? self::page_settings( $post_id ) : array() ) ) {
					return Custom_Css::read_only();
				}
			}
		}

		return null;
	}

	/**
	 * Every custom_css value in a layout or a settings object, by where it
	 * sits, sorted, so two of them compare.
	 *
	 * An element's CSS is placed by the element's id rather than its position,
	 * since Elementor applies it to that element wherever it sits. A layout
	 * whose elements only moved (a section added above, a restored revision)
	 * therefore compares equal. A repeated id gets a numbered place, so no
	 * value can hide behind another.
	 *
	 * @param mixed  $data A layout, settings object, or null.
	 * @param string $path Where it sits, for the recursion.
	 * @return array<string, mixed>
	 */
	private static function custom_css( $data, string $path = '' ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}

		if ( isset( $data['elType'], $data['id'] ) && is_scalar( $data['id'] ) && '' !== (string) $data['id'] ) {
			$path = '#' . $data['id'];
		}

		$found = array();
		foreach ( $data as $key => $value ) {
			$at = '' === $path ? (string) $key : $path . '.' . $key;
			if ( 'custom_css' === $key ) {
				// An empty value is no CSS, as Elementor prints none for it.
				if ( '' !== trim( (string) ( is_scalar( $value ) ? $value : wp_json_encode( $value ) ) ) ) {
					$found[ $at ] = $value;
				}
			} elseif ( is_array( $value ) ) {
				foreach ( self::custom_css( $value, $at ) as $where => $css ) {
					$place = (string) $where;
					for ( $n = 2; array_key_exists( $place, $found ); $n++ ) {
						$place = $where . '~' . $n;
					}
					$found[ $place ] = $css;
				}
			}
		}
		ksort( $found );

		return $found;
	}

	/**
	 * Whether restoring a revision would change the custom CSS in a post's
	 * layout or Elementor settings (on the kit, the whole site's).
	 *
	 * When WordPress restores a revision, Elementor copies onto the post every
	 * one of its fields that the revision holds, then rebuilds the page's
	 * CSS. It copies none when the revision was not built with Elementor, and
	 * a field the revision lacks stays as the post has it. So the custom CSS
	 * the post would hold afterwards is compared with what it holds now, as
	 * meta_refusal() compares a write.
	 *
	 * @param int $post_id     The post being restored.
	 * @param int $revision_id The revision.
	 */
	public static function restore_changes_css( int $post_id, int $revision_id ): bool {
		if ( ! self::active() || ! (bool) get_metadata( 'post', $revision_id, self::MODE_KEY, true ) ) {
			return false;
		}

		if ( metadata_exists( 'post', $revision_id, self::DATA_KEY ) && self::custom_css( self::document( $revision_id ) ) !== self::custom_css( self::document( $post_id ) ) ) {
			return true;
		}

		return metadata_exists( 'post', $revision_id, self::PAGE_SETTINGS_KEY ) && self::custom_css( self::page_settings( $revision_id ) ) !== self::custom_css( self::page_settings( $post_id ) );
	}

	/**
	 * After `_elementor_data` was written from outside the Elementor tools
	 * (the meta tools, the REST API), keep the document it had as the
	 * restore point, as those tools do, so wp_elementor_restore can put it
	 * back. That write is the newest change, so a restore point left by a
	 * page-settings change gives way to it. Nothing is kept when the
	 * document did not change.
	 *
	 * @param int                    $post_id Post id.
	 * @param array<int, mixed>|null $before  Document before the write.
	 * @return bool Whether a restore point was kept.
	 */
	public static function keep_restore_point( int $post_id, ?array $before ): bool {
		if ( ! self::active() || null === $before || empty( $before ) ) {
			return false;
		}

		wp_cache_delete( $post_id, 'post_meta' );
		$after = self::document( $post_id ) ?? array();

		if ( self::fingerprint( $after ) === self::fingerprint( $before ) ) {
			return false;
		}

		self::store_backup( $post_id, $before );
		self::mark_written( $post_id, $after );

		return true;
	}

	/**
	 * A fingerprint of a page's layout and of whether Elementor renders it,
	 * for telling whether it changed while a call waited for approval.
	 *
	 * @param int $post_id Post id.
	 */
	public static function layout_state( int $post_id ): string {
		$document = self::document( $post_id );

		return md5( ( null === $document ? '' : self::fingerprint( $document ) ) . '|' . (string) get_post_meta( $post_id, self::MODE_KEY, true ) );
	}

	/* ------------------------------------------------------------------ */
	/* Who may change a page                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Why Elementor would not let the current user edit a post, or null when
	 * it would. Asked of Elementor itself, so its Role Manager, the post types
	 * enabled in its settings and its own exceptions (the posts page, the
	 * trash) all apply, whichever way GripMCP then writes the page.
	 *
	 * @param int $post_id Post id.
	 */
	public static function edit_refusal( int $post_id ): ?\WP_Error {
		if ( ! self::active() ) {
			return null;
		}

		$document = self::document_object( $post_id );

		if ( null !== $document && method_exists( $document, 'is_editable_by_current_user' ) ) {
			try {
				$editable = (bool) $document->is_editable_by_current_user();
			} catch ( \Throwable $e ) {
				unset( $e );
				$editable = ! self::role_excluded();
			}
		} else {
			$editable = ! self::role_excluded();
		}

		if ( $editable ) {
			return null;
		}

		return new \WP_Error(
			'gripmcp_elementor_refused',
			sprintf(
				/* translators: %d: post id. */
				__( 'Elementor does not let this account edit post %d, so nothing was changed. Elementor\'s Role Manager may keep this role out of the editor, the post type may not be enabled in Elementor\'s settings, or the page is the posts page or in the trash.', 'gripmcp' ),
				$post_id
			)
		);
	}

	/**
	 * Whether Elementor's Role Manager keeps the current user out of the
	 * editor.
	 */
	public static function role_excluded(): bool {
		$excluded = get_option( self::ROLES_OPTION, array() );

		if ( ! is_array( $excluded ) || empty( $excluded ) ) {
			return false;
		}

		$user = wp_get_current_user();

		return ! empty( array_intersect( (array) $user->roles, array_map( 'strval', $excluded ) ) );
	}

	/**
	 * The id of another user who has the post open in an editor right now,
	 * or 0. Elementor's editor holds WordPress's post lock while it is open.
	 *
	 * @param int $post_id Post id.
	 */
	public static function lock_holder( int $post_id ): int {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		$user = wp_check_post_lock( $post_id );

		return $user ? (int) $user : 0;
	}

	/**
	 * Whether a page-builder call saves with ignore_edit_lock while another
	 * person has the page open. Whichever of the two saves last overwrites
	 * the other's work, so such a call follows the destructive-actions
	 * setting (held on "Ask me first") as the builder and Elementor tools
	 * declare it.
	 *
	 * @param array<string, mixed> $arguments Tool arguments (post_id, ignore_edit_lock).
	 */
	public static function overrides_lock( array $arguments ): bool {
		$post_id = (int) ( $arguments['post_id'] ?? 0 );

		return ! empty( $arguments['ignore_edit_lock'] ) && $post_id > 0 && 0 !== self::lock_holder( $post_id );
	}

	/**
	 * What "Destructive actions: Off" says about such a save.
	 */
	public static function lock_override_off_message(): string {
		return __( 'Another person has this page open in the editor, and saving over their open editor counts as a destructive action, which this site has switched off. Ask them to save and close the page (the lock clears about two minutes after they leave), then try again without ignore_edit_lock.', 'gripmcp' );
	}

	/**
	 * Whether the current user has the post open in an editor right now,
	 * which wp_check_post_lock() does not report. Their next save there
	 * writes back the version they loaded, over any change made meanwhile.
	 *
	 * @param int $post_id Post id.
	 */
	public static function open_by_current_user( int $post_id ): bool {
		$lock = explode( ':', (string) get_metadata( 'post', $post_id, '_edit_lock', true ) );

		if ( 2 !== count( $lock ) ) {
			return false;
		}

		/** This filter is documented in wp-admin/includes/post.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, applied as core does.

		return (int) $lock[1] === get_current_user_id() && (int) $lock[0] > time() - $window;
	}

	/**
	 * An autosave newer than the saved page, which the Elementor editor
	 * offers to restore the next time someone opens the page, or null.
	 *
	 * @param int $post_id Post id.
	 */
	public static function newer_autosave( int $post_id ): ?\WP_Post {
		$post     = get_post( $post_id );
		$autosave = wp_get_post_autosave( $post_id );

		if ( ! $post instanceof \WP_Post || ! $autosave instanceof \WP_Post ) {
			return null;
		}

		// A draft not updated since it was made has no GMT time, which would
		// make any autosave look newer.
		return strtotime( Post_Presenter::modified_gmt( $autosave ) . ' UTC' ) > strtotime( Post_Presenter::modified_gmt( $post ) . ' UTC' ) ? $autosave : null;
	}

	/* ------------------------------------------------------------------ */
	/* Elements                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * The element with an id, anywhere in a document, or null.
	 *
	 * @param array<int, mixed> $elements Element list.
	 * @param string            $id       Element id.
	 * @param int               $depth    Current depth.
	 * @return array<string, mixed>|null
	 */
	public static function find( array $elements, string $id, int $depth = 0 ): ?array {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( isset( $element['id'] ) && (string) $element['id'] === $id ) {
				return $element;
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$found = self::find( $element['elements'], $id, $depth + 1 );

				if ( null !== $found ) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * How many elements sit inside an element, at any depth.
	 *
	 * @param array<string, mixed> $element Element.
	 * @param int                  $depth   Current depth.
	 */
	public static function count_inside( array $element, int $depth = 0 ): int {
		if ( $depth > self::MAX_DEPTH || ! isset( $element['elements'] ) || ! is_array( $element['elements'] ) ) {
			return 0;
		}

		$count = 0;

		foreach ( $element['elements'] as $child ) {
			if ( is_array( $child ) ) {
				$count += 1 + self::count_inside( $child, $depth + 1 );
			}
		}

		return $count;
	}

	/**
	 * A label a person recognises an element by: its type as Elementor names
	 * it, the start of its text, and its id — `Heading "Welcome" (#a1b2c3d)`.
	 *
	 * @param array<string, mixed> $element Element.
	 */
	public static function label( array $element ): string {
		$id   = isset( $element['id'] ) ? (string) $element['id'] : '?';
		$name = self::type_name( $element );
		$text = self::snippet( isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array() );

		if ( '' === $text ) {
			/* translators: 1: element type, e.g. "Container", 2: element id. */
			return sprintf( __( '%1$s #%2$s', 'gripmcp' ), $name, $id );
		}

		/* translators: 1: element type, e.g. "Heading", 2: the start of its text, 3: element id. */
		return sprintf( __( '%1$s "%2$s" (#%3$s)', 'gripmcp' ), $name, $text, $id );
	}

	/**
	 * The name Elementor shows for an element's type, e.g. "Heading".
	 *
	 * @param array<string, mixed> $element Element.
	 */
	private static function type_name( array $element ): string {
		$widget = isset( $element['widgetType'] ) ? (string) $element['widgetType'] : '';
		$type   = isset( $element['elType'] ) ? (string) $element['elType'] : '';
		$key    = '' !== $widget ? $widget : $type;

		if ( '' === $key ) {
			return __( 'Element', 'gripmcp' );
		}

		try {
			if ( class_exists( '\Elementor\Plugin' ) ) {
				$plugin   = \Elementor\Plugin::$instance;
				$instance = null;

				if ( '' !== $widget && isset( $plugin->widgets_manager ) && method_exists( $plugin->widgets_manager, 'get_widget_types' ) ) {
					$instance = $plugin->widgets_manager->get_widget_types( $widget );
				} elseif ( isset( $plugin->elements_manager ) && method_exists( $plugin->elements_manager, 'get_element_types' ) ) {
					$instance = $plugin->elements_manager->get_element_types( $type );
				}

				if ( is_object( $instance ) && method_exists( $instance, 'get_title' ) ) {
					$title = trim( wp_strip_all_tags( (string) $instance->get_title() ) );

					if ( '' !== $title ) {
						return $title;
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return ucfirst( str_replace( array( '-', '_' ), ' ', $key ) );
	}

	/**
	 * The start of an element's visible text, or ''.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function snippet( array $settings ): string {
		foreach ( array( 'title', 'text', 'editor', 'heading', 'paragraph', 'title_text', 'description_text', 'html' ) as $key ) {
			if ( ! isset( $settings[ $key ] ) ) {
				continue;
			}

			$value = $settings[ $key ];

			// Elementor 4 elements wrap values: {"$$type": "string", "value": "…"}.
			if ( is_array( $value ) && isset( $value['value'] ) && is_string( $value['value'] ) ) {
				$value = $value['value'];
			}

			if ( ! is_string( $value ) ) {
				continue;
			}

			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );

			if ( '' === $text ) {
				continue;
			}

			if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::LABEL_TEXT ) {
				return rtrim( mb_substr( $text, 0, self::LABEL_TEXT - 1 ) ) . '…';
			}

			return strlen( $text ) > self::LABEL_TEXT ? rtrim( substr( $text, 0, self::LABEL_TEXT - 1 ) ) . '…' : $text;
		}

		return '';
	}

	/**
	 * The text a visitor reads on a page, in order, from its document: the
	 * headings, paragraphs, button labels and list items of every widget.
	 * Elementor's plain-text copy in the post body can be out of date, this
	 * cannot.
	 *
	 * @param array<int, mixed> $elements Element list.
	 */
	public static function visible_text( array $elements ): string {
		$parts = array();
		self::collect_text( $elements, $parts );

		return trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) ) );
	}

	/**
	 * Gather the text settings of every element.
	 *
	 * @param array<int, mixed>  $elements Element list.
	 * @param array<int, string> $parts    Text found, by reference.
	 * @param int                $depth    Current depth.
	 */
	private static function collect_text( array $elements, array &$parts, int $depth = 0 ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
				self::text_in_settings( $element['settings'], $parts );
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::collect_text( $element['elements'], $parts, $depth + 1 );
			}
		}
	}

	/**
	 * The text in one settings bag, including list items. A setting counts
	 * as text by its name (title, text, editor, description…); styling,
	 * links and ids do not.
	 *
	 * @param array<string|int, mixed> $settings Settings or one list item.
	 * @param array<int, string>       $parts    Text found, by reference.
	 * @param int                      $depth    Current depth.
	 */
	private static function text_in_settings( array $settings, array &$parts, int $depth = 0 ): void {
		if ( $depth > 3 ) {
			return;
		}

		foreach ( $settings as $key => $value ) {
			$key = (string) $key;

			if ( '' === $key || '_' === $key[0] ) {
				continue;
			}

			// A list of items (icon list, tabs, social icons).
			if ( is_array( $value ) && array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
				foreach ( $value as $item ) {
					if ( is_array( $item ) ) {
						self::text_in_settings( $item, $parts, $depth + 1 );
					}
				}
				continue;
			}

			// The name must end in the word: title_color and text_align are styling.
			if ( ! preg_match( '/(^|_)(title|text|editor|content|description|heading|caption|label|paragraph|name|prefix|suffix)$/', $key ) ) {
				continue;
			}

			// Elementor 4 elements wrap values: {"$$type": "string", "value": "…"}.
			if ( is_array( $value ) && isset( $value['value'] ) ) {
				$value = $value['value'];

				if ( is_array( $value ) && isset( $value['content'] ) ) {
					$value = $value['content'];
				}
			}

			if ( ! is_string( $value ) ) {
				continue;
			}

			$text = trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' ) );

			if ( '' !== $text ) {
				$parts[] = $text;
			}
		}
	}

	/**
	 * What differs between two documents, by element: present only in `to`
	 * (added), only in `from` (removed), or in both with different settings
	 * or children (changed). Each list holds element labels.
	 *
	 * An element counts as changed when its own settings changed, or when
	 * the children it has in both versions moved in, out or around. An
	 * element added inside it or removed from it is listed as added or
	 * removed, not as a change to its holder too.
	 *
	 * @param array<int, mixed> $from Document before.
	 * @param array<int, mixed> $to   Document after.
	 * @return array{added:array<int,string>, removed:array<int,string>, changed:array<int,string>}
	 */
	public static function diff( array $from, array $to ): array {
		$before = array();
		$after  = array();
		self::index( $from, $before );
		self::index( $to, $after );

		$diff = array(
			'added'   => array(),
			'removed' => array(),
			'changed' => array(),
		);

		foreach ( $after as $id => $entry ) {
			if ( ! isset( $before[ $id ] ) ) {
				$diff['added'][] = $entry['label'];
				continue;
			}

			// Only the children found in both versions say whether this
			// element's own contents were rearranged.
			$had = array_values( array_intersect( $before[ $id ]['children'], array_keys( $after ) ) );
			$has = array_values( array_intersect( $entry['children'], array_keys( $before ) ) );

			if ( $before[ $id ]['hash'] !== $entry['hash'] || $had !== $has ) {
				$diff['changed'][] = $entry['label'];
			}
		}

		foreach ( $before as $id => $entry ) {
			if ( ! isset( $after[ $id ] ) ) {
				$diff['removed'][] = $entry['label'];
			}
		}

		return $diff;
	}

	/**
	 * Each element's label, a fingerprint of its own settings, and the ids
	 * of its children in order, keyed by id.
	 *
	 * @param array<int, mixed>                                                          $elements Element list.
	 * @param array<string, array{label:string, hash:string, children:array<int,string>}> $out      Accumulated entries, by reference.
	 * @param int                                                                        $depth    Current depth.
	 */
	private static function index( array $elements, array &$out, int $depth = 0 ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['id'] ) || ! is_scalar( $element['id'] ) ) {
				continue;
			}

			$own      = $element;
			$children = isset( $element['elements'] ) && is_array( $element['elements'] ) ? $element['elements'] : array();
			$ids      = array();
			unset( $own['elements'] );

			foreach ( $children as $child ) {
				if ( is_array( $child ) && isset( $child['id'] ) && is_scalar( $child['id'] ) ) {
					$ids[] = (string) $child['id'];
				}
			}

			$out[ (string) $element['id'] ] = array(
				'label'    => self::label( $element ),
				'hash'     => self::fingerprint( $own ),
				'children' => $ids,
			);

			self::index( $children, $out, $depth + 1 );
		}
	}

	/**
	 * A short account of how one version of a layout differs from the one
	 * before it, e.g. 'Heading "Welcome" (#a1b2c3d) changed; Container
	 * #0a6db31 added', or '' when nothing differs.
	 *
	 * @param array<int, mixed> $from  Earlier version.
	 * @param array<int, mixed> $to    Later version.
	 * @param int               $limit Most elements named.
	 */
	public static function change_summary( array $from, array $to, int $limit = 4 ): string {
		$diff  = self::diff( $from, $to );
		$parts = array();
		$kinds = array(
			/* translators: %s: element label. */
			'changed' => __( '%s changed', 'gripmcp' ),
			/* translators: %s: element label. */
			'added'   => __( '%s added', 'gripmcp' ),
			/* translators: %s: element label. */
			'removed' => __( '%s removed', 'gripmcp' ),
		);
		$total = 0;

		foreach ( $kinds as $kind => $pattern ) {
			foreach ( $diff[ $kind ] as $label ) {
				++$total;

				if ( count( $parts ) < $limit ) {
					$parts[] = sprintf( $pattern, $label );
				}
			}
		}

		if ( $total > count( $parts ) ) {
			/* translators: %d: number of further changes. */
			$parts[] = sprintf( _n( '%d more change', '%d more changes', $total - count( $parts ), 'gripmcp' ), $total - count( $parts ) );
		}

		return implode( '; ', $parts );
	}

	/* ------------------------------------------------------------------ */
	/* Site Settings (the kit)                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * The id of the post holding Elementor's Site Settings, or 0.
	 */
	public static function kit_id(): int {
		$id = (int) get_option( self::KIT_OPTION );

		return $id > 0 && get_post( $id ) instanceof \WP_Post ? $id : 0;
	}

	/**
	 * Whether a post is the active Site Settings kit.
	 *
	 * @param int $post_id Post id.
	 */
	public static function is_kit( int $post_id ): bool {
		return $post_id > 0 && (int) get_option( self::KIT_OPTION ) === $post_id;
	}

	/**
	 * A post's Elementor settings (page settings, or the kit's Site
	 * Settings) as stored.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>
	 */
	public static function page_settings( int $post_id ): array {
		$settings = get_metadata( 'post', $post_id, self::PAGE_SETTINGS_KEY, true );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * The kit's Site Settings as Elementor uses them: what is stored, with
	 * Elementor's own four system colours and fonts (Primary, Secondary,
	 * Text, Accent) where none were ever saved. A kit nobody has saved in
	 * Site Settings stores none, yet Elementor shows its defaults, and links
	 * to "primary" work.
	 *
	 * @param int $kit Kit post id.
	 * @return array<string, mixed>
	 */
	public static function kit_settings( int $kit ): array {
		$settings = self::page_settings( $kit );
		$controls = null;

		foreach ( array( 'system_colors', 'system_typography' ) as $key ) {
			if ( isset( $settings[ $key ] ) ) {
				continue;
			}

			if ( null === $controls ) {
				$controls = Elementor_Values::document_controls( $kit ) ?? array();
			}

			$items = array();

			foreach ( (array) ( $controls[ $key ]['default'] ?? array() ) as $item ) {
				if ( is_array( $item ) && isset( $item['_id'] ) && is_scalar( $item['_id'] ) && '' !== (string) $item['_id'] ) {
					$items[] = $item;
				}
			}

			if ( ! empty( $items ) ) {
				$settings[ $key ] = $items;
			}
		}

		return $settings;
	}

	/**
	 * The name of a global colour or font, or ''.
	 *
	 * @param string $kind 'colors' or 'typography'.
	 * @param string $id   Global id.
	 */
	public static function global_title( string $kind, string $id ): string {
		$item = self::global_item( $kind, $id );

		return null !== $item && isset( $item['title'] ) ? (string) $item['title'] : '';
	}

	/**
	 * A global colour or font as the kit stores it, or null.
	 *
	 * @param string $kind 'colors' or 'typography'.
	 * @param string $id   Global id.
	 * @return array<string, mixed>|null
	 */
	public static function global_item( string $kind, string $id ): ?array {
		$kit = self::kit_id();

		if ( 0 === $kit ) {
			return null;
		}

		$settings = self::kit_settings( $kit );

		foreach ( array( 'system_' . $kind, 'custom_' . $kind ) as $key ) {
			if ( ! isset( $settings[ $key ] ) || ! is_array( $settings[ $key ] ) ) {
				continue;
			}

			foreach ( $settings[ $key ] as $item ) {
				if ( is_array( $item ) && isset( $item['_id'] ) && (string) $item['_id'] === $id ) {
					return $item;
				}
			}
		}

		return null;
	}

	/**
	 * The text by which stored Elementor data links to a global colour or
	 * font. It ends at the closing quote so "abc" does not match "abcd".
	 *
	 * @param string $kind 'colors' or 'typography'.
	 * @param string $id   Global id.
	 */
	public static function global_needle( string $kind, string $id ): string {
		return $kind . '?id=' . $id . '"';
	}

	/**
	 * Posts whose Elementor document or Elementor settings contain any of
	 * some strings. Revisions are left out.
	 *
	 * @param array<int, string> $needles Strings to look for.
	 * @param int                $limit   Most rows to return.
	 * @return array<int, object> Rows with ID, post_title, post_status.
	 */
	public static function documents_containing( array $needles, int $limit ): array {
		global $wpdb;

		$needles = array_values( array_filter( array_map( 'strval', $needles ), 'strlen' ) );

		if ( empty( $needles ) ) {
			return array();
		}

		$likes = array();
		$args  = array( self::DATA_KEY, self::PAGE_SETTINGS_KEY );

		foreach ( $needles as $needle ) {
			$likes[] = 'm.meta_value LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
		}

		$args[] = $limit;

		$sql = "SELECT DISTINCT p.ID, p.post_title, p.post_status FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN ( %s, %s ) AND p.post_type <> 'revision' AND p.post_status IN ( 'publish', 'private', 'future', 'draft' ) AND ( " . implode( ' OR ', $likes ) . ' ) LIMIT %d';

		// One ignore for the line, because a line's own ignore replaces any
		// disable around it: $sql is fixed text plus a fixed number of
		// "m.meta_value LIKE %s" placeholders, and every value goes through
		// prepare(). Searching inside meta values has no cached API.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );

		return is_array( $rows ) ? $rows : array();
	}

	/* ------------------------------------------------------------------ */
	/* Caches                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Drop Elementor's derived copies of one post, then its cached pages.
	 *
	 * A template is shown inside other pages, so for one of those every
	 * page's widget cache goes and the whole page cache is purged. The kit's
	 * global colours and fonts are in every page's styles, so a change there
	 * clears Elementor's files for the whole site.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, string> What was refreshed, for the caller's report.
	 */
	public static function refresh_post( int $post_id ): array {
		$done = array();

		delete_post_meta( $post_id, self::CSS_KEY );
		delete_post_meta( $post_id, self::ELEMENT_CACHE_KEY );
		delete_post_meta( $post_id, self::PAGE_ASSETS_KEY );
		$done[] = 'elementor_page_cache';

		try {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				$css = \Elementor\Core\Files\CSS\Post::create( $post_id );

				if ( is_object( $css ) && method_exists( $css, 'delete' ) ) {
					$css->delete();
					$done[] = 'elementor_css';
				}
			}
		} catch ( \Throwable $e ) {
			// Stale styling is fixed by any later cache clear; it must not turn
			// a saved edit into a failed tool call.
			unset( $e );
		}

		clean_post_cache( $post_id );

		if ( self::is_kit( $post_id ) ) {
			$done = array_merge( $done, self::clear_all() );
		}

		if ( self::LIBRARY_TYPE === get_post_type( $post_id ) ) {
			delete_post_meta_by_key( self::ELEMENT_CACHE_KEY );
			$done[]  = 'elementor_widget_cache_all_pages';
			$engines = Page_Cache::purge_all();
		} else {
			$engines = Page_Cache::purge_post( $post_id );
		}

		foreach ( $engines as $engine ) {
			$done[] = 'page_cache:' . $engine;
		}

		return array_values( array_unique( $done ) );
	}

	/**
	 * Drop every page's derived copies and purge the whole page cache, for
	 * changes that show on every page (Site Settings, global styles).
	 *
	 * @return array<int, string> What was refreshed.
	 */
	public static function refresh_site(): array {
		$done = self::clear_all();

		foreach ( Page_Cache::purge_all() as $engine ) {
			$done[] = 'page_cache:' . $engine;
		}

		return $done;
	}

	/**
	 * Refresh what a write to some of a post's meta keys made stale. Only
	 * Elementor's own keys matter; anything else is left to the caller.
	 *
	 * Writing `_elementor_data` or `_elementor_page_settings` directly (the
	 * meta tools, the REST API) changes what Elementor renders from, but not
	 * the copies it serves, so without this visitors keep the old page.
	 *
	 * @param int                $post_id Post id.
	 * @param array<int, string> $keys    Meta keys written.
	 * @return array<int, string> What was refreshed; empty when nothing was.
	 */
	public static function after_meta_write( int $post_id, array $keys ): array {
		if ( $post_id <= 0 || ! self::active() ) {
			return array();
		}

		foreach ( $keys as $key ) {
			if ( 0 === strpos( (string) $key, '_elementor_' ) ) {
				return self::refresh_post( $post_id );
			}
		}

		return array();
	}

	/**
	 * Refresh what a successful REST write made stale: Elementor's own Site
	 * Settings routes (global colours and fonts, kit settings), and core
	 * routes that set a post's Elementor meta.
	 *
	 * @param string               $path   Route path, without a query string.
	 * @param array<string, mixed> $params Request parameters.
	 * @param mixed                $data   Response data.
	 * @return array<int, string> What was refreshed; empty when nothing was.
	 */
	public static function after_rest_write( string $path, array $params, $data ): array {
		if ( ! self::active() ) {
			return array();
		}

		if ( preg_match( '#^/elementor(?:-pro)?/v\d+/(?:globals|kit|settings)#', $path ) ) {
			return self::refresh_site();
		}

		$meta = $params['meta'] ?? null;

		if ( is_object( $meta ) ) {
			$meta = get_object_vars( $meta );
		}

		if ( ! is_array( $meta ) || empty( $meta ) ) {
			return array();
		}

		$id = 0;

		if ( preg_match( '#^/wp/v2/[^/]+/(\d+)(?:/|$)#', $path, $match ) ) {
			$id = (int) $match[1];
		} elseif ( is_array( $data ) && isset( $data['id'] ) ) {
			$id = (int) $data['id'];
		}

		return self::after_meta_write( $id, array_map( 'strval', array_keys( $meta ) ) );
	}

	/**
	 * Drop every page's derived copies, as Elementor's own "Clear Files &
	 * Data" tool does. The page cache is left to the caller.
	 *
	 * @return array<int, string> What was cleared; empty when Elementor is off.
	 */
	public static function clear_all(): array {
		if ( ! self::active() ) {
			return array();
		}

		$done = array();

		try {
			$plugin = \Elementor\Plugin::$instance;

			if ( isset( $plugin->files_manager ) && is_object( $plugin->files_manager ) && method_exists( $plugin->files_manager, 'clear_cache' ) ) {
				$plugin->files_manager->clear_cache();
				$done[] = 'elementor_css';
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		// Older releases of clear_cache() leave these, and they hold rendered
		// copies of every page.
		delete_post_meta_by_key( self::ELEMENT_CACHE_KEY );
		delete_post_meta_by_key( self::PAGE_ASSETS_KEY );
		$done[] = 'elementor_widget_cache';

		return $done;
	}
}
