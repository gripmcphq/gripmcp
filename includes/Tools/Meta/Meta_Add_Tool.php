<?php
/**
 * Tool: wp_meta_add — append a value to a multi-value post meta key.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Meta;

use GripMCP\Support\Added_Code;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Post_Access;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Meta_Add_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_meta_add';
	}

	public function get_title(): string {
		return __( 'Add post meta', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Append a new row to a post meta key, keeping any existing values. Use this for keys that legitimately hold several values (WordPress calls this multi-value meta). wp_meta_set replaces every row of a key, which would destroy the others; this adds one alongside them. To read the current rows first, use wp_meta_get. To remove one specific row, use wp_meta_delete with a value.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'meta';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id', 'key', 'value' ),
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'key'     => array(
					'type'        => 'string',
					'description' => __( 'Meta key to append to.', 'gripmcp' ),
					'minLength'   => 1,
				),
				'value'   => array(
					'description' => __( 'Value to append. A string, number, or boolean.', 'gripmcp' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	/**
	 * The code this call would add (Support\Added_Code): a new row, so every
	 * piece of code in its value.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, array{label:string, code:string}>
	 */
	public static function added_code( array $arguments ): array {
		$value = $arguments['value'] ?? '';

		return is_scalar( $value ) ? Added_Code::added( '', (string) $value ) : array();
	}

	/**
	 * A value that adds code, on a plan that allows it, is held for approval
	 * like a delete, so the person sees the code first.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function is_destructive_call( array $arguments ): bool {
		return Added_Code::allowed() && ! empty( self::added_code( $arguments ) );
	}

	/**
	 * What "Destructive actions: Off" says about it.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function destructive_refusal( array $arguments ): string {
		return Added_Code::off_message( self::added_code( $arguments ) );
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$post_id = (int) $arguments['post_id'];
		$key     = (string) $arguments['key'];

		if ( ! get_post( $post_id ) ) {
			return $this->fail( __( 'No post found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return $this->fail( __( 'You do not have permission to edit that post.', 'gripmcp' ) );
		}

		// WordPress keeps a revision's custom fields on its post.
		$target = (int) wp_is_post_revision( $post_id );
		$target = $target > 0 ? $target : $post_id;

		// WooCommerce orders are never changed as plain posts.
		$owner  = get_post( $target );
		$change = $owner instanceof \WP_Post ? Post_Access::change_error( $owner, Post_Access::CHANGE_META ) : '';
		if ( '' !== $change ) {
			return $this->fail( $change );
		}

		// The same rules as wp_meta_set, so both explain a refusal the same way.
		$reason = Meta_Set_Tool::blocked_reason( $post_id, $key );

		if ( '' !== $reason ) {
			return $this->fail(
				sprintf(
					/* translators: %s: the field and why, e.g. '"_edit_lock" (WordPress manages it)'. */
					__( 'Nothing was added: %s cannot be written.', 'gripmcp' ),
					$reason
				)
			);
		}

		$value = $arguments['value'];

		// The placeholder stands for a secret that is never shown; added as a
		// row, it would be stored as the secret itself.
		if ( Meta_Set_Tool::keeps_secret( $key, $value ) ) {
			return $this->fail( __( 'Nothing was added: "[redacted]" stands for a secret that is not shown. Send the real value.', 'gripmcp' ) );
		}

		// So does the placeholder for a long value wp_meta_get did not show.
		if ( Long_Values::PLACEHOLDER === $value ) {
			return $this->fail(
				sprintf(
					/* translators: %s: the placeholder. */
					__( 'Nothing was added: "%s" stands for a long value that was not shown. Send the real value.', 'gripmcp' ),
					Long_Values::PLACEHOLDER
				)
			);
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			return $this->fail( __( 'The value must be a string, number, or boolean.', 'gripmcp' ) );
		}

		// Elementor's own fields hold one value each, and break the page in
		// any other shape: checked as wp_meta_set checks them. A second row
		// would never be read.
		if ( in_array( $key, array( Elementor_Support::DATA_KEY, Elementor_Support::MODE_KEY, Elementor_Support::PAGE_SETTINGS_KEY ), true ) ) {
			if ( metadata_exists( 'post', $post_id, $key ) ) {
				return $this->fail(
					sprintf(
						Elementor_Support::tools_in_plan()
							/* translators: %s: meta key. */
							? __( '"%s" holds a single value, and this post has one already, so a second row would never be read. Change it with wp_meta_set, or with the wp_elementor_* tools.', 'gripmcp' )
							/* translators: %s: meta key. */
							: __( '"%s" holds a single value, and this post has one already, so a second row would never be read. Change it with wp_meta_set.', 'gripmcp' ),
						$key
					)
				);
			}

			$refusal = Elementor_Support::meta_refusal( array( $key => $value ), $post_id );
			if ( null !== $refusal ) {
				return $this->fail( $refusal );
			}
		}

		// A new row brings all its code with it, which is left to the person
		// unless the plan adds code with approval.
		$code = Added_Code::refusal( self::added_code( $arguments ) );
		if ( '' !== $code ) {
			return $this->fail( $code );
		}

		$stored = Meta_Set_Tool::prepare_value( $value, $context );

		// unique = false so the value is appended rather than replacing rows.
		// The key is slashed because add_post_meta() unslashes it: a key with
		// a backslash is stored as sent, the key checked above.
		$meta_id = add_post_meta( $post_id, wp_slash( $key ), $stored, false );

		if ( false === $meta_id ) {
			return $this->fail( __( 'The value could not be added: WordPress did not save it (a database error, or a plugin refused the value). The post is unchanged.', 'gripmcp' ) );
		}

		// The row as stored, not as sent: false is stored as "", true as "1".
		$row   = get_metadata_by_mid( 'post', (int) $meta_id );
		$value = $row ? $row->meta_value : wp_unslash( $stored );

		$rows = get_post_meta( $target, $key, false );

		// Elementor serves copies of its own meta, which this leaves stale.
		Elementor_Support::after_meta_write( $target, array( $key ) );

		return $this->data(
			array(
				'post_id'   => $post_id,
				'key'       => $key,
				'added'     => $value,
				'row_count' => count( (array) $rows ),
			),
			sprintf(
				/* translators: 1: key, 2: total rows. */
				__( 'Added a value to "%1$s"; it now has %2$d rows.', 'gripmcp' ),
				$key,
				count( (array) $rows )
			)
		);
	}
}
