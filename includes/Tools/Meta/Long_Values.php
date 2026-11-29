<?php
/**
 * Long custom-field values: how wp_meta_get shows and splits them, and how
 * wp_meta_set and wp_meta_add recognise what it showed.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * A long value never comes back cut short as if it were the value: written
 * back, a cut copy would replace the real one. A listing shows the
 * placeholder instead, which wp_meta_set reads as "keep the stored value",
 * as it reads "[redacted]" for a secret. A field asked for by name comes
 * back whole up to PART_BYTES, and beyond that in parts beside the
 * placeholder, each ending between two UTF-8 characters.
 */
final class Long_Values {

	/**
	 * What a listing shows for a long value; sent back unchanged with
	 * wp_meta_set, the stored value stays.
	 */
	public const PLACEHOLDER = '[long value: read it by name]';

	/**
	 * Strings longer than this are shown as the placeholder when every
	 * field is listed.
	 */
	public const LIST_BYTES = 4096;

	/**
	 * A field asked for by name comes back whole up to this many bytes, and
	 * in parts of at most this size beyond it, as wp_files_read sends files.
	 */
	public const PART_BYTES = 20000;

	/**
	 * Whether a value is a string longer than a limit.
	 *
	 * @param mixed $value Value.
	 * @param int   $limit Bytes.
	 */
	public static function is_long( $value, int $limit ): bool {
		return is_string( $value ) && strlen( $value ) > $limit;
	}

	/**
	 * Whether a value is a list or object (a plugin's structured field,
	 * GripMCP's own Elementor restore point) whose JSON is longer than a
	 * limit. A listing shows one as the placeholder too; named, it comes
	 * back whole.
	 *
	 * @param mixed $value Value.
	 * @param int   $limit Bytes.
	 */
	public static function is_long_list( $value, int $limit ): bool {
		return ( is_array( $value ) || is_object( $value ) ) && self::size( $value ) > $limit;
	}

	/**
	 * A value's size in bytes: a string's length, anything else's as JSON.
	 *
	 * @param mixed $value Value.
	 */
	public static function size( $value ): int {
		if ( is_string( $value ) ) {
			return strlen( $value );
		}

		$json = wp_json_encode( $value );

		return is_string( $json ) ? strlen( $json ) : 0;
	}

	/**
	 * A byte offset moved forward to the start of a UTF-8 character (at
	 * most three bytes: no character has more continuation bytes).
	 *
	 * @param string $value  Value.
	 * @param int    $offset Byte offset.
	 */
	public static function align( string $value, int $offset ): int {
		$length = strlen( $value );
		$offset = max( 0, $offset );

		for ( $i = 0; $i < 3 && $offset < $length && 0x80 === ( ord( $value[ $offset ] ) & 0xC0 ); $i++ ) {
			++$offset;
		}

		return $offset;
	}

	/**
	 * The part of a value that starts at $offset: at most PART_BYTES, ending
	 * before a character that would not fit whole. '' past the end.
	 *
	 * @param string $value  Value.
	 * @param int    $offset Byte offset, at a character start.
	 */
	public static function part( string $value, int $offset ): string {
		$length = strlen( $value );

		if ( $offset < 0 || $offset >= $length ) {
			return '';
		}

		$end = min( $length, $offset + self::PART_BYTES );

		if ( $end < $length ) {
			$cut = $end;
			for ( $i = 0; $i < 3 && $cut > $offset && 0x80 === ( ord( $value[ $cut ] ) & 0xC0 ); $i++ ) {
				--$cut;
			}
			// Bytes that are no UTF-8 at all are cut where the limit falls.
			if ( $cut > $offset && 0x80 !== ( ord( $value[ $cut ] ) & 0xC0 ) ) {
				$end = $cut;
			}
		}

		return (string) substr( $value, $offset, $end - $offset );
	}

	/**
	 * Where each part of a value starts and how long it is, in order.
	 *
	 * @param string $value Value.
	 * @return array<int, array{0:int, 1:int}> Offset and length of each part.
	 */
	public static function parts( string $value ): array {
		$parts  = array();
		$offset = 0;
		$length = strlen( $value );

		while ( $offset < $length ) {
			$size = strlen( self::part( $value, $offset ) );
			if ( 0 === $size ) {
				break;
			}
			$parts[] = array( $offset, $size );
			$offset += $size;
		}

		return $parts;
	}

	/**
	 * Which part of a stored value a value sent is, as wp_meta_get split it:
	 * array( number, count ), or null when it is no single part. A value
	 * short enough to come back whole is never split, so it has no parts.
	 *
	 * @param string $sent   Value sent.
	 * @param string $stored Value stored.
	 * @return array{0:int, 1:int}|null
	 */
	public static function part_number( string $sent, string $stored ): ?array {
		$size = strlen( $sent );

		if ( 0 === $size || $size > self::PART_BYTES || strlen( $stored ) <= self::PART_BYTES ) {
			return null;
		}

		$parts = self::parts( $stored );

		foreach ( $parts as $index => $part ) {
			if ( $part[1] === $size && substr( $stored, $part[0], $part[1] ) === $sent ) {
				return array( $index + 1, count( $parts ) );
			}
		}

		return null;
	}

	/**
	 * Whether the placeholder sits somewhere inside a list or object, where
	 * it would be stored as text: it keeps a value only when it is the
	 * whole value sent.
	 *
	 * @param mixed $value Value sent.
	 */
	public static function nested( $value ): bool {
		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return false;
		}

		foreach ( (array) $value as $item ) {
			if ( self::PLACEHOLDER === $item || self::nested( $item ) ) {
				return true;
			}
		}

		return false;
	}
}
