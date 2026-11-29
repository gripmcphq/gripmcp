<?php
/**
 * Tool: wp_meta_delete — remove a post meta key, or one specific value of it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Meta;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Post_Access;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Meta_Delete_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_meta_delete';
	}

	public function get_title(): string {
		return __( 'Delete post meta', 'gripmcp' );
	}

	public function get_description(): string {
		return Elementor_Support::tools_in_plan()
			? __( 'Remove a post meta key. Omit "value" to remove every row of the key; pass "value" to remove only the rows holding exactly that value (an empty string matches only empty rows), leaving the other values of a multi-value key intact. Use wp_meta_get first to see the current rows. On an Elementor page, removing _elementor_data takes the layout off the page (it is kept as a restore point for wp_elementor_restore), removing _elementor_edit_mode switches the layout off until it is set back to "builder", and removing _elementor_page_settings takes away the page\'s Elementor settings, or on the active kit the site\'s Site Settings (they are kept as a restore point); each counts as a removal, so it follows the site\'s destructive-actions setting and may need approval.', 'gripmcp' )
			: __( 'Remove a post meta key. Omit "value" to remove every row of the key; pass "value" to remove only the rows holding exactly that value (an empty string matches only empty rows), leaving the other values of a multi-value key intact. Use wp_meta_get first to see the current rows. On an Elementor page, removing _elementor_data takes the layout off the page (it is kept in _gripmcp_elementor_backup, which wp_meta_set can write back to _elementor_data), removing _elementor_edit_mode switches the layout off until it is set back to "builder", and removing _elementor_page_settings takes away the page\'s Elementor settings, or on the active kit the site\'s Site Settings (they are kept in _gripmcp_elementor_backup_settings); each counts as a removal, so it follows the site\'s destructive-actions setting and may need approval.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'meta';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id', 'key' ),
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'key'     => array(
					'type'        => 'string',
					'description' => __( 'Meta key to remove.', 'gripmcp' ),
					'minLength'   => 1,
				),
				'value'   => array(
					'description' => __( 'Optional. Remove only the row whose value matches this. Omit to remove all rows of the key.', 'gripmcp' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	/**
	 * Deleting the meta that holds an Elementor page's layout takes the
	 * whole page down to its plain-text copy, and deleting its Elementor
	 * settings (on the active kit, the whole site's Site Settings) takes
	 * their styles away, so that call is destructive. Judged on the post
	 * the meta is removed from, a revision's post.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function is_destructive_call( array $arguments ): bool {
		$owner = self::target( (int) ( $arguments['post_id'] ?? 0 ) );

		return ! empty( Elementor_Support::layout_keys( $owner, array( (string) ( $arguments['key'] ?? '' ) ) ) )
			|| Meta_Set_Tool::takes_settings( self::settings_removal( $arguments ) );
	}

	/**
	 * The Elementor settings a call takes away: all of them, when it removes
	 * _elementor_page_settings. A value given can only match a row holding
	 * that text, and the settings are stored as an array, so it removes none.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{settings:array<int,string>, globals:array<int,string>, kit:bool}
	 */
	public static function settings_removal( array $arguments ): array {
		if ( Elementor_Support::PAGE_SETTINGS_KEY !== (string) ( $arguments['key'] ?? '' ) || array_key_exists( 'value', $arguments ) ) {
			return array(
				'settings' => array(),
				'globals'  => array(),
				'kit'      => false,
			);
		}

		return Elementor_Support::settings_removal( self::target( (int) ( $arguments['post_id'] ?? 0 ) ), null );
	}

	/**
	 * The page's layout and Elementor settings as they were when a removal
	 * was held, so an approval given after either changed does not take away
	 * something nobody saw.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function approval_state( array $arguments ): string {
		if ( ! $this->is_destructive_call( $arguments ) ) {
			return '';
		}

		$owner = self::target( (int) ( $arguments['post_id'] ?? 0 ) );

		return Meta_Set_Tool::takes_settings( self::settings_removal( $arguments ) )
			? Elementor_Support::layout_state( $owner ) . '|settings:' . Elementor_Support::settings_state( $owner )
			: Elementor_Support::layout_state( $owner );
	}

	/**
	 * Why a call cannot run, or null.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @param Request_Context      $context   Context.
	 */
	private static function problem( array $arguments, Request_Context $context ): ?string {
		$post_id = (int) ( $arguments['post_id'] ?? 0 );
		$key     = (string) ( $arguments['key'] ?? '' );

		if ( ! get_post( $post_id ) ) {
			return __( 'No post found with that ID.', 'gripmcp' );
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return __( 'You do not have permission to edit that post.', 'gripmcp' );
		}

		// WooCommerce orders are never changed as plain posts.
		$owner  = get_post( self::target( $post_id ) );
		$change = $owner instanceof \WP_Post ? Post_Access::change_error( $owner, Post_Access::CHANGE_META ) : '';
		if ( '' !== $change ) {
			return $change;
		}

		$reason = Meta_Set_Tool::blocked_reason( $post_id, $key );

		if ( '' !== $reason ) {
			return sprintf(
				/* translators: %s: the field and why, e.g. '"_edit_lock" (WordPress manages it)'. */
				__( 'Nothing was removed: %s cannot be written.', 'gripmcp' ),
				$reason
			);
		}

		// Removing one of Elementor's fields is checked as wp_meta_set checks
		// writing null to it: where the plan does not change the CSS printed
		// on the site, removing Elementor custom CSS with it is refused.
		return Elementor_Support::meta_refusal( array( $key => null ), self::target( $post_id ) );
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

		if ( null !== $problem ) {
			return new \WP_Error( 'gripmcp_invalid_argument', $problem );
		}

		$target = self::target( (int) $arguments['post_id'] );
		$key    = (string) $arguments['key'];

		if ( array_key_exists( 'value', $arguments ) ) {
			$value_problem = self::value_problem( $arguments['value'] );

			if ( null !== $value_problem ) {
				return new \WP_Error( 'gripmcp_invalid_argument', $value_problem );
			}

			if ( empty( self::matching_rows( $target, $key, $arguments['value'] ) ) ) {
				return new \WP_Error( 'gripmcp_invalid_argument', self::no_match() );
			}

			return true;
		}

		if ( empty( get_post_meta( $target, $key, false ) ) ) {
			return new \WP_Error(
				'gripmcp_invalid_argument',
				sprintf(
					/* translators: %s: key. */
					__( 'The key "%s" has no values on this post.', 'gripmcp' ),
					$key
				)
			);
		}

		return true;
	}

	/**
	 * The post whose meta a call changes: WordPress keeps a revision's
	 * custom fields on its post, and delete_post_meta() removes them there.
	 *
	 * @param int $post_id Post id as given.
	 */
	private static function target( int $post_id ): int {
		$parent = (int) wp_is_post_revision( $post_id );

		return $parent > 0 ? $parent : $post_id;
	}

	/**
	 * Why a "value" cannot be matched, or null when it can.
	 *
	 * @param mixed $value Value as sent.
	 */
	private static function value_problem( $value ): ?string {
		if ( null === $value ) {
			return __( '"value" is null. To remove every row of the key, leave "value" out; to remove one row, give the value it holds. Nothing was removed.', 'gripmcp' );
		}

		if ( ! is_scalar( $value ) ) {
			return __( 'The value must be a string, number, or boolean.', 'gripmcp' );
		}

		return null;
	}

	/**
	 * The ids of a post's rows of a key that hold a value, compared exactly
	 * as stored. delete_post_meta() is not used to find them: given "",
	 * false or null it removes every row of the key, and its database
	 * comparison ignores case and trailing spaces.
	 *
	 * @param int    $post_id Post the meta belongs to (not a revision).
	 * @param string $key     Meta key.
	 * @param mixed  $value   Scalar value, as sent.
	 * @return array<int, int>
	 */
	private static function matching_rows( int $post_id, string $key, $value ): array {
		global $wpdb;

		// As WordPress stores a scalar: false as "", true as "1", numbers as
		// text, and a string that looks serialized serialized once more.
		$needle = maybe_serialize( is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removing one value needs the ids of its rows, which no API returns.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $post_id, $key ) );

		$ids = array();
		foreach ( (array) $rows as $row ) {
			if ( (string) $row->meta_key === $key && (string) $row->meta_value === $needle ) {
				$ids[] = (int) $row->meta_id;
			}
		}

		return $ids;
	}

	/**
	 * The answer when no row holds the value asked for.
	 */
	private static function no_match(): string {
		return __( 'No matching value was found to delete. Read the current rows with wp_meta_get first.', 'gripmcp' );
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$problem = self::problem( $arguments, $context );

		if ( null !== $problem ) {
			return $this->fail( $problem );
		}

		$post_id = (int) $arguments['post_id'];
		$key     = (string) $arguments['key'];

		// WordPress removes a revision's meta from its post; so does this.
		$target = self::target( $post_id );
		$before = Elementor_Support::DATA_KEY === $key ? Elementor_Support::document( $target ) : null;

		// Elementor settings taken away are kept as the restore point.
		$settings_before = Meta_Set_Tool::takes_settings( self::settings_removal( $arguments ) ) ? Elementor_Support::page_settings( $target ) : null;

		$has_value = array_key_exists( 'value', $arguments );

		if ( $has_value ) {
			$value         = $arguments['value'];
			$value_problem = self::value_problem( $value );

			if ( null !== $value_problem ) {
				return $this->fail( $value_problem );
			}

			// Only the rows holding the value, by id: delete_post_meta() would
			// take every row of the key for "" or false.
			$removed = 0;
			foreach ( self::matching_rows( $target, $key, $value ) as $meta_id ) {
				if ( delete_metadata_by_mid( 'post', $meta_id ) ) {
					++$removed;
				}
			}

			if ( 0 === $removed ) {
				return $this->fail( self::no_match() );
			}

			$remaining = count( (array) get_post_meta( $target, $key, false ) );
			$payload   = array(
				'post_id'      => $post_id,
				'key'          => $key,
				'removed'      => $value,
				'rows_removed' => $removed,
				'row_count'    => $remaining,
			);
			$summary   = 1 === $removed
				? sprintf(
					/* translators: 1: key, 2: rows remaining. */
					__( 'Removed one value from "%1$s"; %2$d rows remain.', 'gripmcp' ),
					$key,
					$remaining
				)
				: sprintf(
					/* translators: 1: number of rows removed, 2: key, 3: rows remaining. */
					__( 'Removed %1$d rows holding that value from "%2$s"; %3$d rows remain.', 'gripmcp' ),
					$removed,
					$key,
					$remaining
				);

			if ( Elementor_Support::keep_restore_point( $target, $before ) ) {
				$hint                    = Elementor_Support::restore_hint();
				$payload['restore_with'] = $hint['tool'];
				$summary                .= ' ' . $hint['note'];
			}

			// Elementor serves copies of its own meta, which this leaves stale.
			Elementor_Support::after_meta_write( $target, array( $key ) );

			return $this->data( $payload, $summary );
		}

		$existing = get_post_meta( $target, $key, false );
		$count    = count( (array) $existing );

		if ( 0 === $count ) {
			return $this->fail(
				sprintf(
					/* translators: %s: key. */
					__( 'The key "%s" has no values on this post.', 'gripmcp' ),
					$key
				)
			);
		}

		// Slashed because delete_post_meta() unslashes it: the rows removed
		// are those of the key checked and counted above.
		delete_post_meta( $post_id, wp_slash( $key ) );

		$payload = array(
			'post_id'      => $post_id,
			'key'          => $key,
			'rows_removed' => $count,
		);
		$summary = sprintf(
			/* translators: 1: rows removed, 2: key. */
			__( 'Removed all %1$d rows of "%2$s".', 'gripmcp' ),
			$count,
			$key
		);

		if ( Elementor_Support::keep_restore_point( $target, $before ) ) {
			$hint                    = Elementor_Support::restore_hint();
			$payload['restore_with'] = $hint['tool'];
			$summary                .= ' ' . $hint['note'];
		}

		if ( null !== $settings_before && Elementor_Support::keep_settings_restore_point( $target, $settings_before ) ) {
			$hint                    = Elementor_Support::settings_restore_hint( $target );
			$payload['restore_with'] = $hint['tool'];
			$summary                .= ' ' . $hint['note'];
		}

		Elementor_Support::after_meta_write( $target, array( $key ) );

		return $this->data( $payload, $summary );
	}
}
