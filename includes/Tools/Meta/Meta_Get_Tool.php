<?php
/**
 * Tool: wp_meta_get — read custom fields on a post.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Meta;

use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Meta_Get_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_meta_get';
	}

	public function get_title(): string {
		return __( 'Get post meta', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Read custom fields (post meta) for a post, including fields set by SEO and page-builder plugins. Omit "keys" to list every field except underscore-prefixed internal ones (add include_protected for those); keys named in "keys" are returned either way, and any the post does not have are listed under not_set. A field named as a secret (an API key, a password, a token) is shown as "[redacted]"; sent back unchanged with wp_meta_set, it keeps its stored value. A listed value over 4,096 bytes (text, or a list measured as JSON) is shown as "[long value: read it by name]", which also keeps the stored value when sent back; name the field in "keys" to read it. Text over 20,000 bytes comes in parts (name it alone, then follow next_offset); a list comes back whole. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'meta';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id' ),
			'properties'           => array(
				'post_id'          => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'keys'             => array(
					'type'        => 'array',
					'description' => __( 'Specific meta keys to read.', 'gripmcp' ),
					'items'       => array( 'type' => 'string' ),
				),
				'include_protected' => array(
					'type'        => 'boolean',
					'description' => __( 'When listing every field, include underscore-prefixed internal ones too. Not needed for keys named in "keys".', 'gripmcp' ),
					'default'     => false,
				),
				'offset'           => array(
					'type'        => 'integer',
					'description' => __( 'With exactly one key in "keys": the byte a long value\'s part starts at. Use next_offset from the previous part.', 'gripmcp' ),
					'minimum'     => 0,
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

		if ( ! get_post( $post_id ) ) {
			return $this->fail( __( 'No post found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return $this->fail( __( 'You do not have permission to view that post.', 'gripmcp' ) );
		}

		$include_protected = ! empty( $arguments['include_protected'] );
		$all               = get_post_meta( $post_id );
		$requested         = ! empty( $arguments['keys'] ) && is_array( $arguments['keys'] )
			? array_map( 'strval', $arguments['keys'] )
			: null;

		// Parts are read one field at a time.
		$single = null !== $requested && 1 === count( array_unique( $requested ) );
		$offset = isset( $arguments['offset'] ) ? (int) $arguments['offset'] : null;
		if ( null !== $offset && ! $single ) {
			return $this->fail( __( '"offset" reads a long value in parts: send it with exactly one key in "keys".', 'gripmcp' ) );
		}

		// A listing keeps long values out; a field asked for comes back whole
		// up to the size of one part.
		$limit = null === $requested ? Long_Values::LIST_BYTES : Long_Values::PART_BYTES;

		$out    = array();
		$hidden = array();
		$long   = array();
		$part   = null;
		foreach ( (array) $all as $key => $values ) {
			$key = (string) $key;

			if ( null !== $requested && ! in_array( $key, $requested, true ) ) {
				continue;
			}

			// Protected (underscore) keys are internal and only clutter a full
			// listing; is_protected_meta also respects plugin filters. A key
			// asked for by name is returned whatever it is.
			if ( null === $requested && ! $include_protected && is_protected_meta( $key, 'post' ) ) {
				continue;
			}

			$decoded = array_map( 'maybe_unserialize', (array) $values );

			// A field whose own name marks it as a secret ("api_key",
			// "webhook_secret") is shown as the placeholder; wp_meta_set keeps
			// the stored value when it comes back. Fields that hold a layout or
			// other structure are shown as they are.
			if ( Secret_Values::is_secret_key( $key ) ) {
				foreach ( $decoded as $i => $value ) {
					if ( ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) && '' !== (string) $value ) {
						$decoded[ $i ] = Secret_Values::PLACEHOLDER;
						$hidden[]      = $key;
					}
				}
			}

			// A long value is never shown cut short, which written back would
			// replace the real one: the placeholder stands in for it, and a
			// field asked for alone comes with the part asked for.
			foreach ( $decoded as $i => $value ) {
				// A long list or object (GripMCP's own Elementor restore point
				// is one on every page it edited) is kept out of a listing the
				// same way; named, it comes back whole, as it always has.
				if ( null === $requested && Long_Values::is_long_list( $value, $limit ) ) {
					$long[ $key ][] = Long_Values::size( $value );
					$decoded[ $i ]  = Long_Values::PLACEHOLDER;
					continue;
				}

				if ( ! Long_Values::is_long( $value, $limit ) ) {
					continue;
				}

				if ( $single && 1 === count( $decoded ) ) {
					$part = self::part_of( $key, (string) $value, $offset ?? 0 );
					if ( is_string( $part ) ) {
						return $this->fail( $part );
					}
				}

				$long[ $key ][] = strlen( (string) $value );
				$decoded[ $i ]  = Long_Values::PLACEHOLDER;
			}

			$out[ $key ] = count( $decoded ) === 1 ? $decoded[0] : $decoded;
		}

		$payload = array(
			'post_id' => $post_id,
			// An object even when empty: an empty PHP array would be sent as [].
			'meta'    => (object) $out,
			'count'   => count( $out ),
		);

		if ( null !== $requested ) {
			$missing = array_values( array_diff( $requested, array_map( 'strval', array_keys( $out ) ) ) );

			if ( ! empty( $missing ) ) {
				$payload['not_set'] = $missing;
			}
		}

		$summary = sprintf(
			/* translators: 1: count, 2: post id. */
			__( '%1$d meta fields on post #%2$d.', 'gripmcp' ),
			count( $out ),
			$post_id
		);

		if ( ! empty( $hidden ) ) {
			$payload['redacted'] = array_values( array_unique( $hidden ) );
			$summary            .= ' ' . sprintf(
				/* translators: %s: comma-separated meta keys. */
				__( 'Secrets are shown as "[redacted]" and never leave the site: %s. Sent back unchanged with wp_meta_set, each keeps its stored value.', 'gripmcp' ),
				implode( ', ', $payload['redacted'] )
			);
		}

		if ( null !== $part ) {
			$payload['part'] = $part;
			$summary        .= ' ' . self::part_sentence( $part );
		} elseif ( ! empty( $long ) ) {
			// Byte counts, one per long row (one for most fields).
			$payload['long'] = array_map(
				static function ( array $sizes ) {
					return 1 === count( $sizes ) ? $sizes[0] : $sizes;
				},
				$long
			);
			$summary        .= ' ' . sprintf(
				/* translators: 1: the placeholder, 2: comma-separated meta keys. */
				__( 'Long values are shown as "%1$s": %2$s. Sent back unchanged with wp_meta_set, each keeps its stored value. To read one, name it in "keys"; text over 20,000 bytes comes in parts when it is named alone, and a list comes back whole.', 'gripmcp' ),
				Long_Values::PLACEHOLDER,
				implode( ', ', array_keys( $long ) )
			);

			if ( $single ) {
				$summary .= ' ' . __( 'This field holds several values, and a long one among them is not read in parts.', 'gripmcp' );
			}
		}

		return $this->data( $payload, $summary );
	}

	/**
	 * The part of a long value that starts at $offset, or why there is none.
	 *
	 * @param string $key    Meta key.
	 * @param string $value  Value.
	 * @param int    $offset Byte offset asked for.
	 * @return array<string, mixed>|string
	 */
	private static function part_of( string $key, string $value, int $offset ) {
		$total = strlen( $value );
		$start = Long_Values::align( $value, $offset );

		if ( $start >= $total ) {
			return sprintf(
				/* translators: 1: offset asked for, 2: meta key, 3: its length in bytes. */
				__( 'offset %1$d is past the end: "%2$s" is %3$d bytes long.', 'gripmcp' ),
				$offset,
				$key,
				$total
			);
		}

		$text = Long_Values::part( $value, $start );
		$part = array(
			'key'         => $key,
			'offset'      => $start,
			'bytes'       => strlen( $text ),
			'total_bytes' => $total,
			'text'        => $text,
		);

		if ( $start + strlen( $text ) < $total ) {
			$part['next_offset'] = $start + strlen( $text );
		}

		return $part;
	}

	/**
	 * The summary's sentence for a part.
	 *
	 * @param array<string, mixed> $part From part_of().
	 */
	private static function part_sentence( array $part ): string {
		$text = sprintf(
			/* translators: 1: meta key, 2: first byte, 3: last byte, 4: length in bytes. */
			__( '"%1$s" is long, so its value is in "part" (bytes %2$d to %3$d of %4$d), not in "meta".', 'gripmcp' ),
			(string) $part['key'],
			(int) $part['offset'] + 1,
			(int) $part['offset'] + (int) $part['bytes'],
			(int) $part['total_bytes']
		);

		return $text . ' ' . ( isset( $part['next_offset'] )
			? sprintf(
				/* translators: %d: byte offset of the next part. */
				__( 'Read on with offset %d. Put every part together, in order, before sending the value back: one part alone would replace the whole value.', 'gripmcp' ),
				(int) $part['next_offset']
			)
			: __( 'This is the last part.', 'gripmcp' ) );
	}
}
