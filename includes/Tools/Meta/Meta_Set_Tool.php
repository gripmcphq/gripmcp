<?php
/**
 * Tool: wp_meta_set — write custom fields on a post.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Meta;

use GripMCP\Support\Added_Code;
use GripMCP\Support\Option_Names;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Post_Access;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Meta_Set_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_meta_set';
	}

	public function get_title(): string {
		return __( 'Set post meta', 'gripmcp' );
	}

	public function get_description(): string {
		return ( Elementor_Support::tools_in_plan()
			? __( 'Create or update custom fields (post meta) on a post. Pass null as a value to delete that field. Useful for SEO titles, descriptions, and plugin settings stored per post. Every field is checked first: if any of them cannot be written (WordPress manages it, or this account may not edit it), nothing is written and the reason is given for each. On an Elementor page change the layout with the wp_elementor_* tools rather than through _elementor_data here: a document that would break the page is refused, one that takes elements off the page or switches its layout off counts as a removal (it follows the site\'s destructive-actions setting and may need approval), and every change to _elementor_data keeps a restore point for wp_elementor_restore. Taking Elementor settings away (_elementor_page_settings set to null or sent without settings it has, or Site Settings on the active kit) counts as a removal too, and keeps the settings it had.', 'gripmcp' )
			: __( 'Create or update custom fields (post meta) on a post. Pass null as a value to delete that field. Useful for SEO titles, descriptions, and plugin settings stored per post. Every field is checked first: if any of them cannot be written (WordPress manages it, or this account may not edit it), nothing is written and the reason is given for each. On an Elementor page the layout is the _elementor_data field, a list of elements: read it with wp_meta_get (a long layout comes in parts: put them together), make the change in it, and send the whole list back. A long value sent back as "[long value: read it by name]" keeps its stored value; a single part of one is refused. A document that would break the page is refused, one that takes elements off the page or switches its layout off counts as a removal (it follows the site\'s destructive-actions setting and may need approval), and every change to _elementor_data keeps the previous layout in _gripmcp_elementor_backup, which wp_meta_get reads and this tool can write back. Taking Elementor settings away (_elementor_page_settings set to null or sent without settings it has, or Site Settings on the active kit) counts as a removal too, and keeps the settings it had.', 'gripmcp' ) )
			. Added_Code::description_note();
	}

	public function get_group(): string {
		return 'meta';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id', 'meta' ),
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'meta'    => array(
					'type'        => 'object',
					'description' => __( 'Map of meta key to value, e.g. {"_yoast_wpseo_title": "My title"}.', 'gripmcp' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	/**
	 * A meta value ready to hand to update_post_meta() or add_post_meta().
	 *
	 * Those functions unslash what they receive, so the value is slashed here;
	 * without that, C:\Users is stored as C:Users and escaped JSON (SEO and
	 * custom-field plugins) is corrupted. Otherwise values are stored as given,
	 * as WordPress's own custom-fields box does — cleaning them as plain text
	 * would strip "%20" from URLs and markup plugins store on purpose. Accounts
	 * without unfiltered_html have markup filtered, as they would in a post.
	 *
	 * @param mixed           $value   Value from the tool call.
	 * @param Request_Context $context Context.
	 * @return mixed Slashed value.
	 */
	public static function prepare_value( $value, Request_Context $context ) {
		// Nested objects arrive as stdClass; store them as arrays, which is how
		// WordPress and plugins read structured meta back.
		if ( ! is_scalar( $value ) && null !== $value ) {
			$encoded = wp_json_encode( $value );
			$decoded = is_string( $encoded ) ? json_decode( $encoded, true ) : null;
			$value   = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! $context->user_can( 'unfiltered_html' ) ) {
			$value = map_deep(
				$value,
				static function ( $item ) {
					return ( is_string( $item ) && false !== strpos( $item, '<' ) ) ? wp_kses_post( $item ) : $item;
				}
			);
		}

		return wp_slash( $value );
	}

	/**
	 * An Elementor document ready to store: filtered as prepare_value() does
	 * each string in it, then saved as JSON, the form Elementor itself
	 * saves and reads. Filtering the JSON text instead would let markup
	 * filtering mangle the escaped quotes inside it.
	 *
	 * @param mixed           $value   Document, as JSON text or as a list.
	 * @param Request_Context $context Context.
	 * @return mixed Slashed value.
	 */
	private static function prepare_document( $value, Request_Context $context ) {
		$document = Elementor_Support::parse( $value );

		if ( null === $document ) {
			return self::prepare_value( $value, $context );
		}

		if ( ! $context->user_can( 'unfiltered_html' ) ) {
			$document = map_deep(
				$document,
				static function ( $item ) {
					return ( is_string( $item ) && false !== strpos( $item, '<' ) ) ? wp_kses_post( $item ) : $item;
				}
			);
		}

		$encoded = wp_json_encode( $document );

		return is_string( $encoded ) ? wp_slash( $encoded ) : self::prepare_value( $value, $context );
	}

	/**
	 * The value update_post_meta() would store for a prepared value: the
	 * value unslashed, then cleaned by any sanitize callback a plugin
	 * registered for the key, as update_metadata() does.
	 *
	 * @param int    $post_id Post the meta belongs to (not a revision).
	 * @param string $key     Meta key.
	 * @param mixed  $stored  Prepared (slashed) value.
	 * @return mixed
	 */
	private static function expected( int $post_id, string $key, $stored ) {
		return sanitize_meta( $key, wp_unslash( $stored ), 'post', get_object_subtype( 'post', $post_id ) );
	}

	/**
	 * Whether every row of a key holds a value, compared as stored.
	 *
	 * @param array<int, mixed> $rows     The key's rows, from get_post_meta().
	 * @param mixed             $expected Value.
	 */
	private static function holds( array $rows, $expected ): bool {
		if ( empty( $rows ) ) {
			return false;
		}

		$want = maybe_serialize( self::as_read( $expected ) );

		foreach ( $rows as $row ) {
			if ( maybe_serialize( $row ) !== $want ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A value as WordPress reads it back once stored: false as "", true as
	 * "1" and numbers as text. Strings and lists come back as they went in.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function as_read( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return $value;
	}

	/**
	 * Why a custom field cannot be written on a post, or '' when it can.
	 * Shared with wp_meta_delete, so both explain a refusal the same way.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 */
	public static function blocked_reason( int $post_id, string $key ): string {
		if ( '' === $key ) {
			return __( 'a field with an empty name', 'gripmcp' );
		}

		// _wp_font_face_file names the files WordPress deletes with a font
		// face, with no check that they are font files: it is never written
		// by hand, whatever the account. Compared as MySQL compares keys, as
		// far as PHP can; a font face's fields are refused whole as well
		// (Post_Access).
		if ( in_array( Option_Names::folded( $key ), array( '_edit_lock', '_edit_last', '_wp_font_face_file' ), true ) ) {
			/* translators: %s: meta key. */
			return sprintf( __( '"%s" (WordPress manages it)', 'gripmcp' ), $key );
		}

		// The meta functions find a field's rows with a query, and the
		// database matches "＿elementor_data" (a full-width "_") to
		// _elementor_data, while WordPress's protected-field check and the
		// builder checks here read the key as sent. A key that is a protected
		// field's name only once spelled plainly is refused.
		$plain = Option_Names::plain( $key );
		if ( $plain !== trim( $key ) && is_protected_meta( $plain, 'post' ) && ! is_protected_meta( $key, 'post' ) ) {
			/* translators: 1: meta key sent, 2: the protected field's name. */
			return sprintf( __( '"%1$s" (the database reads it as "%2$s", a protected field, which is written only under its exact name)', 'gripmcp' ), $key, $plain );
		}

		// Nor is a field written under another spelling of a name the post
		// already has ("Price" for "price"): the write would land on that
		// field too, and every check here reads the name as sent.
		$target = (int) wp_is_post_revision( $post_id );
		$stored = Option_Names::stored_meta_keys( $target > 0 ? $target : $post_id, $key );
		$others = array_values( array_diff( $stored, array( $key ) ) );
		if ( ! empty( $others ) ) {
			return count( $others ) < count( $stored )
				/* translators: 1: meta key sent, 2: list of the post's other field names. */
				? sprintf( __( '"%1$s" (this post also has %2$s, which the database reads as the same name, so the change would reach those fields too)', 'gripmcp' ), $key, wp_sprintf( '%l', self::quoted( $others ) ) )
				/* translators: 1: meta key sent, 2: the field's stored name. */
				: sprintf( __( '"%1$s" (the database reads it as this post\'s "%2$s": send that exact name)', 'gripmcp' ), $key, $others[0] );
		}

		// The database column holds 255 characters. A longer name is refused
		// or cut short there, so the field would never be where it was asked.
		if ( mb_strlen( $key ) > 255 ) {
			/* translators: %s: start of the meta key. */
			return sprintf( __( '"%s…" (a field name longer than 255 characters, which WordPress cannot store)', 'gripmcp' ), mb_substr( $key, 0, 40 ) );
		}

		// Respects register_meta auth callbacks and protected-meta filters.
		if ( current_user_can( 'edit_post_meta', $post_id, $key ) ) {
			return '';
		}

		return is_protected_meta( $key, 'post' )
			/* translators: %s: meta key. */
			? sprintf( __( '"%s" (a protected field that no plugin lets this account edit)', 'gripmcp' ), $key )
			/* translators: %s: meta key. */
			: sprintf( __( '"%s" (this account may not edit it)', 'gripmcp' ), $key );
	}

	/**
	 * Names in quotation marks, for a list in a message.
	 *
	 * @param array<int, string> $names Names.
	 * @return array<int, string>
	 */
	private static function quoted( array $names ): array {
		return array_map(
			static function ( string $name ): string {
				return '"' . $name . '"';
			},
			$names
		);
	}

	/**
	 * The fields of a call, as a plain map, without the long values sent
	 * back as wp_meta_get's placeholder: those stay as stored, so nothing
	 * checks or writes them (long_kept() names them).
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<string, mixed>
	 */
	public static function meta_of( array $arguments ): array {
		$kept = self::long_kept( $arguments );

		return empty( $kept ) ? self::sent( $arguments ) : array_diff_key( self::sent( $arguments ), array_flip( $kept ) );
	}

	/**
	 * Every field the call sent, as a plain map.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<string, mixed>
	 */
	private static function sent( array $arguments ): array {
		$meta = $arguments['meta'] ?? array();

		return is_object( $meta ) ? get_object_vars( $meta ) : (array) $meta;
	}

	/**
	 * The fields sent back as wp_meta_get's placeholder for a long value
	 * that the post has: each keeps its stored value. One sent where the
	 * post has no long value is left in meta_of(), and refused there.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, string>
	 */
	public static function long_kept( array $arguments ): array {
		$owner = self::owner( (int) ( $arguments['post_id'] ?? 0 ) );
		$kept  = array();

		foreach ( self::sent( $arguments ) as $key => $value ) {
			if ( Long_Values::PLACEHOLDER !== $value || $owner <= 0 ) {
				continue;
			}

			// A long list stands behind the placeholder too (I370).
			foreach ( (array) get_post_meta( $owner, (string) $key, false ) as $row ) {
				if ( Long_Values::is_long( $row, Long_Values::LIST_BYTES ) || Long_Values::is_long_list( $row, Long_Values::LIST_BYTES ) ) {
					$kept[] = (string) $key;
					break;
				}
			}
		}

		return $kept;
	}

	/**
	 * Why a call cannot run, or null. Checked for every field before any is
	 * written, so a call either does all it asked or nothing: a list of
	 * fields that were quietly skipped is easy to miss.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @param Request_Context      $context   Context.
	 */
	private static function problem( array $arguments, Request_Context $context ): ?string {
		$post_id = (int) ( $arguments['post_id'] ?? 0 );

		if ( ! get_post( $post_id ) ) {
			return __( 'No post found with that ID.', 'gripmcp' );
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return __( 'You do not have permission to edit that post.', 'gripmcp' );
		}

		// A revision's meta is written to its post, so that is the post whose
		// rules count (and whose values count as already there, below).
		$target = (int) wp_is_post_revision( $post_id );
		$target = $target > 0 ? $target : $post_id;

		// WooCommerce orders are never changed as plain posts.
		$owner  = get_post( $target );
		$change = $owner instanceof \WP_Post ? Post_Access::change_error( $owner, Post_Access::CHANGE_META ) : '';
		if ( '' !== $change ) {
			return $change;
		}

		$meta = self::meta_of( $arguments );

		if ( empty( $meta ) ) {
			// Only long values sent back unchanged: nothing to write.
			return empty( self::long_kept( $arguments ) ) ? __( 'No meta fields were provided.', 'gripmcp' ) : null;
		}

		$blocked = array();

		foreach ( $meta as $key => $value ) {
			$reason = self::blocked_reason( $post_id, (string) $key );

			// wp_meta_get shows a field named as a secret as the placeholder.
			// Sent back, it keeps the stored value; with nothing stored, it
			// would store the placeholder as the secret.
			if ( '' === $reason && self::keeps_secret( (string) $key, $value ) && ! metadata_exists( 'post', $target, (string) $key ) ) {
				/* translators: %s: meta key. */
				$reason = sprintf( __( '"%s" (it is "[redacted]", which stands for a secret, and none is stored: send the real value)', 'gripmcp' ), (string) $key );
			}

			if ( '' === $reason ) {
				$reason = self::long_reason( $target, (string) $key, $value );
			}

			if ( '' !== $reason ) {
				$blocked[] = $reason;
			}
		}

		if ( ! empty( $blocked ) ) {
			return sprintf(
				/* translators: %s: list of fields with the reason for each. */
				__( 'Nothing was written, because these fields cannot be written: %s. Send the call again without them.', 'gripmcp' ),
				wp_sprintf( '%l', $blocked )
			);
		}

		$refusal = Elementor_Support::meta_refusal( $meta, $target );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// Code already in a field (an Elementor HTML widget's script) stays;
		// code the change adds is left to the person, unless the plan adds
		// code with approval.
		$code = Added_Code::refusal( self::added_code( $arguments ) );
		if ( '' !== $code ) {
			return $code;
		}

		// A page keeps one restore point, for its last change: a call that
		// changes the layout and also takes settings away would keep only
		// one of the two, and the other could not be put back.
		if ( self::changes_layout( $target, $meta ) && array_key_exists( Elementor_Support::PAGE_SETTINGS_KEY, $meta ) && self::takes_settings( Elementor_Support::settings_removal( $target, $meta[ Elementor_Support::PAGE_SETTINGS_KEY ] ) ) ) {
			return __( 'Nothing was written: this call changes the Elementor layout (_elementor_data) and also takes Elementor settings away (_elementor_page_settings). Send them as two calls, so each change keeps its own restore point.', 'gripmcp' );
		}

		return null;
	}

	/**
	 * Whether a call's _elementor_data differs from the layout the post has.
	 *
	 * @param int                  $post_id Post the meta lands on.
	 * @param array<string, mixed> $meta    Fields sent.
	 */
	private static function changes_layout( int $post_id, array $meta ): bool {
		if ( ! array_key_exists( Elementor_Support::DATA_KEY, $meta ) ) {
			return false;
		}

		$now = Elementor_Support::document( $post_id ) ?? array();
		$new = Elementor_Support::parse( $meta[ Elementor_Support::DATA_KEY ] ) ?? array();

		return Elementor_Support::fingerprint( $new ) !== Elementor_Support::fingerprint( $now );
	}

	/**
	 * Whether a field sent is a secret wp_meta_get showed as the placeholder,
	 * which means "keep the stored value".
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Value sent.
	 */
	public static function keeps_secret( string $key, $value ): bool {
		return Secret_Values::PLACEHOLDER === $value && Secret_Values::is_secret_key( $key );
	}

	/**
	 * Whether a value is one wp_meta_get lists as the long-value placeholder:
	 * text, or a list measured as JSON, over Long_Values::LIST_BYTES.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_long_value( $value ): bool {
		return Long_Values::is_long( $value, Long_Values::LIST_BYTES ) || Long_Values::is_long_list( $value, Long_Values::LIST_BYTES );
	}

	/**
	 * Why a field sent cannot stand for a long value, or ''. wp_meta_get
	 * shows a long value as the placeholder, and a long field asked for
	 * alone in parts: written back, either would replace the whole value.
	 *
	 * @param int    $post_id Post the meta lands on.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value sent.
	 */
	private static function long_reason( int $post_id, string $key, $value ): string {
		// A placeholder long_kept() did not take: the post has no long value
		// here to keep.
		if ( Long_Values::PLACEHOLDER === $value ) {
			return sprintf(
				/* translators: 1: meta key, 2: the placeholder. */
				__( '"%1$s" (it is "%2$s", which stands for a long value the post does not have there: send the real value)', 'gripmcp' ),
				$key,
				Long_Values::PLACEHOLDER
			);
		}

		if ( Long_Values::nested( $value ) ) {
			return sprintf(
				/* translators: 1: meta key, 2: the placeholder. */
				__( '"%1$s" (it holds "%2$s" inside it, which would be stored as text: a long value is kept only when the placeholder is the whole value sent)', 'gripmcp' ),
				$key,
				Long_Values::PLACEHOLDER
			);
		}

		if ( ! is_string( $value ) ) {
			return '';
		}

		$rows = (array) get_post_meta( $post_id, $key, false );
		$part = 1 === count( $rows ) && is_string( $rows[0] ) ? Long_Values::part_number( $value, $rows[0] ) : null;

		return null === $part
			? ''
			: sprintf(
				/* translators: 1: meta key, 2: part number, 3: number of parts, 4: bytes sent, 5: bytes stored. */
				__( '"%1$s" (the value sent is part %2$d of the %3$d parts wp_meta_get gives for it, %4$d of its %5$d bytes: put every part together and send the whole value)', 'gripmcp' ),
				$key,
				$part[0],
				$part[1],
				strlen( $value ),
				strlen( $rows[0] )
			);
	}

	/**
	 * Refuse up front what run() would refuse, so a call is never held for
	 * approval only to fail once approved.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 * @return true|\WP_Error
	 */
	public function preflight( array $arguments, Request_Context $context ) {
		$problem = self::problem( $arguments, $context );

		return null === $problem ? true : new \WP_Error( 'gripmcp_invalid_argument', $problem );
	}

	/**
	 * Taking away the meta that holds an Elementor page's layout (a null, a
	 * document without some of its elements, or switching the edit mode off)
	 * takes content off the page, and taking away its Elementor settings (or
	 * the kit's Site Settings) takes their styles off it, so that call is
	 * destructive.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function is_destructive_call( array $arguments ): bool {
		return ! empty( self::layout_removals( $arguments ) )
			|| self::takes_settings( self::settings_removal( $arguments ) )
			|| ( Added_Code::allowed() && ! empty( self::added_code( $arguments ) ) );
	}

	/**
	 * What "Destructive actions: Off" says about a call held because it adds
	 * code; '' (the general wording) for any other.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function destructive_refusal( array $arguments ): string {
		$added = self::added_code( $arguments );

		return empty( $added ) ? parent::destructive_refusal( $arguments ) : Added_Code::off_message( $added );
	}

	/**
	 * The code this call would add (Support\Added_Code): each field sent,
	 * compared with the values the post has under that key now.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, array{label:string, code:string}>
	 */
	public static function added_code( array $arguments ): array {
		$owner = self::owner( (int) ( $arguments['post_id'] ?? 0 ) );
		$added = array();

		foreach ( self::meta_of( $arguments ) as $key => $value ) {
			$before = $owner > 0 ? get_post_meta( $owner, (string) $key, false ) : array();
			$added  = array_merge( $added, Added_Code::added( $before, $value ) );
		}

		return $added;
	}

	/**
	 * The post a call's meta lands on: WordPress writes a revision's meta to
	 * its post, so every check reads that post too.
	 *
	 * @param int $post_id Post id as given.
	 */
	public static function owner( int $post_id ): int {
		$parent = $post_id > 0 ? (int) wp_is_post_revision( $post_id ) : 0;

		return $parent > 0 ? $parent : $post_id;
	}

	/**
	 * The Elementor layout keys a call takes away, or none.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, string>
	 */
	public static function layout_removals( array $arguments ): array {
		return Elementor_Support::layout_removals( self::owner( (int) ( $arguments['post_id'] ?? 0 ) ), self::meta_of( $arguments ) );
	}

	/**
	 * The Elementor settings a call takes away (see
	 * Elementor_Support::settings_removal()), or none.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{settings:array<int,string>, globals:array<int,string>, kit:bool}
	 */
	public static function settings_removal( array $arguments ): array {
		$meta = self::meta_of( $arguments );

		if ( ! array_key_exists( Elementor_Support::PAGE_SETTINGS_KEY, $meta ) ) {
			return array(
				'settings' => array(),
				'globals'  => array(),
				'kit'      => false,
			);
		}

		return Elementor_Support::settings_removal( self::owner( (int) ( $arguments['post_id'] ?? 0 ) ), $meta[ Elementor_Support::PAGE_SETTINGS_KEY ] );
	}

	/**
	 * Whether a settings removal takes anything away.
	 *
	 * @param array{settings:array<int,string>, globals:array<int,string>, kit:bool} $removal What settings_removal() found.
	 */
	public static function takes_settings( array $removal ): bool {
		return ! empty( $removal['settings'] ) || ! empty( $removal['globals'] );
	}

	/**
	 * The page's layout and Elementor settings as they were when a removal
	 * was held, so an approval given after either changed does not take away
	 * something nobody saw.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function approval_state( array $arguments ): string {
		$owner = self::owner( (int) ( $arguments['post_id'] ?? 0 ) );
		$state = empty( self::layout_removals( $arguments ) ) ? '' : Elementor_Support::layout_state( $owner );

		if ( self::takes_settings( self::settings_removal( $arguments ) ) ) {
			$state .= '|settings:' . Elementor_Support::settings_state( $owner );
		}

		return $state;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$problem = self::problem( $arguments, $context );

		if ( null !== $problem ) {
			return $this->fail( $problem );
		}

		$post_id   = (int) $arguments['post_id'];
		$meta      = self::meta_of( $arguments );
		$long_kept = self::long_kept( $arguments );

		// WordPress writes a revision's meta to its post; so does this.
		$target = self::owner( $post_id );
		$before = array_key_exists( Elementor_Support::DATA_KEY, $meta ) ? Elementor_Support::document( $target ) : null;

		// Elementor settings taken away are kept as the restore point.
		$settings_before = self::takes_settings( self::settings_removal( $arguments ) ) ? Elementor_Support::page_settings( $target ) : null;

		$updated  = array();
		$deleted  = array();
		$not_set  = array();
		$failed   = array();
		$adjusted = array();
		$kept     = array();

		foreach ( $meta as $key => $value ) {
			$key = (string) $key;

			// The meta functions unslash the key they are given, so it is
			// slashed here, as core's REST meta fields do: "\_edit_lock" is then
			// stored as sent, the key every check above read, and never as
			// _edit_lock.
			$slashed = wp_slash( $key );

			if ( null === $value ) {
				if ( delete_post_meta( $post_id, $slashed ) ) {
					$deleted[] = $key;
				} else {
					$not_set[] = $key;
				}
				continue;
			}

			// The placeholder for a secret: the stored value stays as it is.
			if ( self::keeps_secret( $key, $value ) ) {
				$kept[] = $key;
				continue;
			}

			$document = Elementor_Support::DATA_KEY === $key ? Elementor_Support::parse( $value ) : null;
			$stored   = null !== $document ? self::prepare_document( $value, $context ) : self::prepare_value( $value, $context );

			$written = update_post_meta( $post_id, $slashed, $stored );
			$saved   = (array) get_post_meta( $target, $key, false );

			// update_post_meta() answers false both when the value was there
			// already and when nothing could be stored (a database error, a
			// plugin refusing it), so what is stored now tells them apart.
			if ( false === $written && ! self::holds( $saved, self::expected( $target, $key, $stored ) ) ) {
				$failed[] = $key;
				continue;
			}

			// A whole page layout would crowd the result out; the caller has it.
			if ( null !== $document ) {
				$updated[ $key ] = sprintf(
					/* translators: %d: number of top-level elements. */
					_n( '[Elementor layout: %d top-level element]', '[Elementor layout: %d top-level elements]', count( $document ), 'gripmcp' ),
					count( $document )
				);
				continue;
			}

			// What is stored, not what was sent: false is stored as "", true as
			// "1", and markup or a plugin's own cleaning can change text.
			$now             = empty( $saved ) ? wp_unslash( $stored ) : reset( $saved );
			$updated[ $key ] = $now;

			if ( is_scalar( $value ) && is_scalar( $now ) && (string) self::as_read( $value ) !== (string) $now ) {
				$adjusted[ $key ] = array(
					'sent'  => $value,
					'saved' => $now,
				);
			}
		}

		if ( empty( $updated ) && empty( $deleted ) && ! empty( $failed ) ) {
			return $this->fail(
				sprintf(
					/* translators: %s: comma-separated meta keys. */
					__( 'Nothing was stored: WordPress did not save %s (a database error, or a plugin refused the value). The post is unchanged.', 'gripmcp' ),
					implode( ', ', $failed )
				)
			);
		}

		$payload = array(
			'post_id' => $post_id,
			'updated' => (object) $updated,
			'deleted' => $deleted,
		);

		if ( ! empty( $not_set ) ) {
			$payload['not_set'] = $not_set;
		}

		if ( ! empty( $failed ) ) {
			$payload['not_stored'] = $failed;
		}

		if ( ! empty( $adjusted ) ) {
			$payload['adjusted'] = $adjusted;
		}

		if ( ! empty( $kept ) ) {
			$payload['secret_kept'] = $kept;
		}

		if ( ! empty( $long_kept ) ) {
			$payload['long_kept'] = $long_kept;
		}

		// A field named as a secret is shown as wp_meta_get shows it.
		foreach ( array_keys( $updated ) as $key ) {
			if ( Secret_Values::is_secret_key( (string) $key ) && is_scalar( $updated[ $key ] ) && ! is_bool( $updated[ $key ] ) && '' !== (string) $updated[ $key ] ) {
				$updated[ $key ] = Secret_Values::PLACEHOLDER;
				unset( $adjusted[ $key ], $payload['adjusted'][ $key ] );
			}
		}

		// A long value comes back as wp_meta_get lists it (I371): the caller
		// has just sent it, and the whole value (twice, when WordPress changed
		// it) would crowd the result out. Its size is under "long", and the
		// placeholder sent back keeps it.
		$long = array();
		foreach ( $updated as $key => $now ) {
			if ( self::is_long_value( $now ) ) {
				$long[ $key ]    = Long_Values::size( $now );
				$updated[ $key ] = Long_Values::PLACEHOLDER;
			}
		}

		foreach ( $adjusted as $key => $pair ) {
			if ( ! isset( $payload['adjusted'][ $key ] ) || ( ! self::is_long_value( $pair['sent'] ) && ! self::is_long_value( $pair['saved'] ) ) ) {
				continue;
			}

			$payload['adjusted'][ $key ] = array(
				'sent'        => self::is_long_value( $pair['sent'] ) ? Long_Values::PLACEHOLDER : $pair['sent'],
				'saved'       => self::is_long_value( $pair['saved'] ) ? Long_Values::PLACEHOLDER : $pair['saved'],
				'sent_bytes'  => Long_Values::size( $pair['sent'] ),
				'saved_bytes' => Long_Values::size( $pair['saved'] ),
			);
		}

		if ( ! empty( $long ) ) {
			$payload['long'] = $long;
		}

		$payload['updated'] = (object) $updated;

		if ( empty( $payload['adjusted'] ) ) {
			unset( $payload['adjusted'] );
		}

		$summary = sprintf(
			/* translators: 1: updated count, 2: deleted count. */
			__( 'Updated %1$d and removed %2$d meta fields.', 'gripmcp' ),
			count( $updated ),
			count( $deleted )
		);

		if ( ! empty( $failed ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: comma-separated meta keys. */
				__( 'WordPress did not save %s (a database error, or a plugin refused the value), so those fields are unchanged.', 'gripmcp' ),
				implode( ', ', $failed )
			);
		}

		if ( ! empty( $adjusted ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: comma-separated meta keys. */
				__( 'WordPress stored a different value than the one sent for %s; "updated" shows what is stored.', 'gripmcp' ),
				implode( ', ', array_keys( $adjusted ) )
			);
		}

		if ( ! empty( $long ) ) {
			$summary .= ' ' . sprintf(
				/* translators: 1: the placeholder, 2: comma-separated meta keys. */
				__( 'Long values are stored whole and shown here as "%1$s", with their size under "long": %2$s. To read one as stored, name it in wp_meta_get; sent back unchanged, the placeholder keeps the stored value.', 'gripmcp' ),
				Long_Values::PLACEHOLDER,
				implode( ', ', array_keys( $long ) )
			);
		}

		if ( ! empty( $not_set ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: comma-separated meta keys. */
				__( 'Nothing to remove for %s: not set on this post.', 'gripmcp' ),
				implode( ', ', $not_set )
			);
		}

		if ( ! empty( $kept ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: comma-separated meta keys. */
				__( 'Kept the stored secret for %s, sent back as "[redacted]".', 'gripmcp' ),
				implode( ', ', $kept )
			);
		}

		if ( ! empty( $long_kept ) ) {
			$summary .= ' ' . sprintf(
				/* translators: 1: comma-separated meta keys, 2: the placeholder. */
				__( 'Kept the stored value of %1$s, sent back as "%2$s".', 'gripmcp' ),
				implode( ', ', $long_kept ),
				Long_Values::PLACEHOLDER
			);
		}

		// The layout it had is kept, as the Elementor tools keep theirs.
		if ( array_key_exists( Elementor_Support::DATA_KEY, $meta ) && Elementor_Support::keep_restore_point( $target, $before ) ) {
			$hint                    = Elementor_Support::restore_hint();
			$payload['restore_with'] = $hint['tool'];
			$summary                .= ' ' . $hint['note'];
		}

		// So are the Elementor settings it took away (never both: problem()
		// refuses a call that would need two restore points).
		if ( null !== $settings_before && Elementor_Support::keep_settings_restore_point( $target, $settings_before ) ) {
			$hint                    = Elementor_Support::settings_restore_hint( $target );
			$payload['restore_with'] = $hint['tool'];
			$summary                .= ' ' . $hint['note'];
		}

		// Elementor renders from its own meta but serves copies made from it,
		// which a direct meta write leaves stale.
		$refreshed = Elementor_Support::after_meta_write( $target, array_merge( array_map( 'strval', array_keys( $updated ) ), $deleted ) );
		if ( ! empty( $refreshed ) ) {
			$payload['refreshed'] = $refreshed;
			$summary             .= ' ' . __( 'Elementor\'s copies of the page and the page cache were refreshed, so visitors see the change now.', 'gripmcp' );
		}

		return $this->data( $payload, $summary );
	}
}
