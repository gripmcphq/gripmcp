<?php
/**
 * What an ability says about its own risk, read the way GripMCP acts on it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress 6.9 stores null for each annotation a plugin leaves out ("not
 * said"), as does the Abilities API feature plugin from 0.4.0. Only a
 * declared true or false says anything: WordPress documents each as a
 * boolean or null and never converts one.
 *
 * Read as MCP reads tool hints: an ability is destructive unless it declares
 * itself read-only or declares destructive false. A plugin that says nothing
 * stays behind the "Destructive actions" setting instead of running as if it
 * were harmless.
 */
final class Ability_Annotations {

	/**
	 * Each annotation, with the MCP hint name the MCP adapter accepts in its
	 * place, so an ability written for the adapter is read the same.
	 */
	private const HINTS = array(
		'readonly'    => 'readOnlyHint',
		'destructive' => 'destructiveHint',
		'idempotent'  => 'idempotentHint',
	);

	/**
	 * An ability's annotations, as GripMCP's destructive policy reads them.
	 *
	 * @param object $ability Ability object.
	 * @return array{readonly:bool, destructive:bool, idempotent:bool, destructive_assumed:bool, instructions:string}
	 */
	public static function of( $ability ): array {
		$declared = self::declared( $ability );
		$flags    = array();

		foreach ( self::HINTS as $key => $hint ) {
			$flags[ $key ] = self::flag( $declared, $key, $hint );
		}

		/**
		 * Filter what an ability is read as declaring about itself, before
		 * GripMCP decides whether running it is destructive. Each value is
		 * true, false, or null for "not said"; anything else counts as null.
		 * Use it to vouch for an ability its plugin left unannotated, or to
		 * mark one destructive.
		 *
		 * @param array<string, bool|null> $flags   Declared values.
		 * @param string                   $name    Ability name.
		 * @param object                   $ability The ability.
		 */
		$filtered = apply_filters( 'gripmcp/ability_annotations', $flags, self::name( $ability ), $ability );

		if ( is_array( $filtered ) ) {
			foreach ( array_keys( self::HINTS ) as $key ) {
				if ( array_key_exists( $key, $filtered ) ) {
					$flags[ $key ] = is_bool( $filtered[ $key ] ) ? $filtered[ $key ] : null;
				}
			}
		}

		// MCP's rule: destructive unless said otherwise, and an explicit
		// destructive flag is honoured even on a read-only ability, so a
		// contradiction gets the cautious answer.
		return array(
			'readonly'            => true === $flags['readonly'],
			'destructive'         => $flags['destructive'] ?? ( true !== $flags['readonly'] ),
			'idempotent'          => true === $flags['idempotent'],
			'destructive_assumed' => null === $flags['destructive'] && true !== $flags['readonly'],
			'instructions'        => isset( $declared['instructions'] ) && is_string( $declared['instructions'] ) ? $declared['instructions'] : '',
		);
	}

	/**
	 * Whether the ability's plugin itself declared it read-only, before any
	 * filter. Ability_Access needs the plugin's own word for it.
	 *
	 * @param object $ability Ability object.
	 */
	public static function declares_read_only( $ability ): bool {
		return true === self::flag( self::declared( $ability ), 'readonly', self::HINTS['readonly'] );
	}

	/**
	 * Whether the ability's plugin itself declared it destructive, before any
	 * filter. Ability_Access refuses such an ability even when it is also
	 * declared read-only, so no filter can clear the flag to reopen it.
	 *
	 * @param object $ability Ability object.
	 */
	public static function declares_destructive( $ability ): bool {
		return true === self::flag( self::declared( $ability ), 'destructive', self::HINTS['destructive'] );
	}

	/**
	 * The annotations the ability was registered with.
	 *
	 * @param object $ability Ability object.
	 * @return array<string, mixed>
	 */
	private static function declared( $ability ): array {
		try {
			$meta = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? $ability->get_meta() : array();
		} catch ( \Throwable $e ) {
			return array();
		}

		return is_array( $meta ) && isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
	}

	/**
	 * The WordPress key when it is a real boolean, else the MCP hint name
	 * when that is; null when neither says.
	 *
	 * @param array<string, mixed> $declared Declared annotations.
	 * @param string               $key      WordPress key.
	 * @param string               $hint     MCP hint name.
	 */
	private static function flag( array $declared, string $key, string $hint ): ?bool {
		foreach ( array( $key, $hint ) as $name ) {
			if ( isset( $declared[ $name ] ) && is_bool( $declared[ $name ] ) ) {
				return $declared[ $name ];
			}
		}

		return null;
	}

	/**
	 * The ability's name, read defensively.
	 *
	 * @param object $ability Ability object.
	 */
	private static function name( $ability ): string {
		try {
			return is_object( $ability ) && method_exists( $ability, 'get_name' ) ? (string) $ability->get_name() : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
