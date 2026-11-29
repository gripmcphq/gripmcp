<?php
/**
 * The ability a wp_abilities_run call runs in the end.
 *
 * mcp-adapter/execute-ability runs another ability, named in its input.
 * Judged by the wrapper alone, every such call reads "Run the ability
 * 'Execute Ability'" on the approval page, is held or refused by the
 * wrapper's own annotations, and gets past the denylist for the ability it
 * carries. This unwraps the call, so the approval text, the destructive
 * policy and the denylist all act on the ability that does the work.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

defined( 'ABSPATH' ) || exit;

final class Ability_Call {

	/**
	 * How many wrappers deep a call is unwrapped. A wrapper still left after
	 * that is refused (see problem()): the wrapper itself would run the rest,
	 * past every check made on the name GripMCP stopped at.
	 */
	private const MAX_DEPTH = 3;

	/**
	 * Abilities that only run another ability, each with the input keys that
	 * name that ability and carry its input. Keyed by name in lower case.
	 *
	 * @return array<string, array{name:string, input:string}>
	 */
	public static function wrappers(): array {
		$wrappers = array(
			'mcp-adapter/execute-ability' => array(
				'name'  => 'ability_name',
				'input' => 'parameters',
			),
		);

		/**
		 * Filter the abilities GripMCP treats as running another ability.
		 * Use it to add a wrapper another plugin registers; the ones listed
		 * here always stay, with their own keys.
		 *
		 * Each entry maps the wrapper's name to the keys of its input that
		 * name the ability it runs ("name") and carry that ability's input
		 * ("input"). An entry without them still counts as a wrapper, so a
		 * call through it is refused rather than run unchecked.
		 *
		 * @param array<string, array{name:string, input:string}> $wrappers Wrappers.
		 */
		$filtered = apply_filters( 'gripmcp/ability_wrappers', $wrappers );
		$out      = array();

		foreach ( is_array( $filtered ) ? $filtered : array() as $name => $keys ) {
			$out[ self::key( (string) $name ) ] = (array) $keys;
		}

		// A filter can add a wrapper but not remove or change these: without
		// them, every check would be made on the wrapper, not the ability it
		// runs.
		foreach ( $wrappers as $name => $keys ) {
			$out[ self::key( $name ) ] = $keys;
		}

		return $out;
	}

	/**
	 * An ability name as names are compared: trimmed, in lower case.
	 * WordPress registers abilities in lower case only.
	 *
	 * @param string $name Ability name.
	 */
	public static function key( string $name ): string {
		return strtolower( trim( $name ) );
	}

	/**
	 * The ability a call runs in the end, the input it gets, the wrappers it
	 * went through (outermost first), and why unwrapping stopped short of an
	 * ability that is not a wrapper: "unnamed" when a wrapper names no
	 * ability, "depth" when wrappers go deeper than MAX_DEPTH, '' when it
	 * did not.
	 *
	 * @param string $name  Ability name as called.
	 * @param mixed  $input Its input.
	 * @return array{name:string, input:array<string, mixed>, via:array<int, string>, stop:string}
	 */
	public static function resolve( string $name, $input ): array {
		$name     = trim( $name );
		$input    = self::plain( $input );
		$via      = array();
		$wrappers = self::wrappers();
		$stop     = '';

		while ( isset( $wrappers[ self::key( $name ) ] ) ) {
			if ( count( $via ) >= self::MAX_DEPTH ) {
				$stop = 'depth';
				break;
			}

			$keys      = $wrappers[ self::key( $name ) ];
			$name_key  = (string) ( $keys['name'] ?? '' );
			$input_key = (string) ( $keys['input'] ?? '' );
			$inner     = '' !== $name_key ? ( $input[ $name_key ] ?? null ) : null;

			if ( ! is_string( $inner ) || '' === trim( $inner ) ) {
				$stop = 'unnamed';
				break;
			}

			$via[] = $name;
			$name  = trim( $inner );
			$input = '' !== $input_key ? self::plain( $input[ $input_key ] ?? array() ) : array();
		}

		return array(
			'name'  => $name,
			'input' => $input,
			'via'   => $via,
			'stop'  => $stop,
		);
	}

	/**
	 * Why a call that goes through a wrapper is refused, or '' when it is
	 * not. Every check (the code-snippet lock, the site's denylist, the
	 * destructive rule, the approval text) is made on the ability the call
	 * resolves to, so it is refused when that is not one ability GripMCP
	 * knows: a wrapper that names none, wrappers deeper than it unwraps,
	 * or a name no ability is registered under. The wrapper would otherwise
	 * run whatever it was given, past those checks.
	 *
	 * @param array{name:string, input:array<string, mixed>, via:array<int, string>, stop?:string} $call What resolve() returned.
	 */
	public static function problem( array $call ): string {
		$stop = (string) ( $call['stop'] ?? '' );

		if ( 'depth' === $stop ) {
			return sprintf(
				/* translators: %d: how many abilities deep GripMCP looks. */
				__( 'Not run: this call puts one ability inside another more than %d deep, so GripMCP cannot tell which ability would run in the end, and its checks could not be made on it. Run the ability itself with wp_abilities_run, by the name wp_abilities_discover lists.', 'gripmcp' ),
				self::MAX_DEPTH
			);
		}

		if ( 'unnamed' === $stop ) {
			return sprintf(
				/* translators: %s: ability name, e.g. "mcp-adapter/execute-ability". */
				__( 'Not run: "%s" runs another ability, named in its input, and this call names none. Run the ability itself with wp_abilities_run, by the name wp_abilities_discover lists.', 'gripmcp' ),
				$call['name']
			);
		}

		if ( ! empty( $call['via'] ) && null === self::ability( $call['name'] ) ) {
			return sprintf(
				/* translators: %s: ability name. */
				__( 'Not run: no ability named "%s" is registered on this site. Call wp_abilities_discover to see what is available.', 'gripmcp' ),
				$call['name']
			);
		}

		return '';
	}

	/**
	 * A registered ability by name, or null. Asked of the registry first, so
	 * an unknown name does not make WordPress log "Ability not found".
	 *
	 * @param string $name Ability name.
	 * @return object|null
	 */
	public static function ability( string $name ) {
		$name = trim( $name );

		if ( '' === $name || ! function_exists( 'wp_get_ability' ) ) {
			return null;
		}

		try {
			if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( $name ) ) {
				return null;
			}

			$ability = wp_get_ability( $name );
		} catch ( \Throwable $e ) {
			return null;
		}

		return is_object( $ability ) ? $ability : null;
	}

	/**
	 * The dedicated tool call an ability call amounts to, when GripMCP has
	 * one that describes and checks it better, or null.
	 *
	 * Only a permanent WooCommerce product delete is mapped: forced, by id,
	 * of a post that is a product. That is the one where the approval must
	 * say plainly what goes, and saying "permanently delete" cannot
	 * understate it. Any other call is described from its own name and input.
	 *
	 * @param string               $name  Ability name, unwrapped.
	 * @param array<string, mixed> $input Its input.
	 * @return array{0:string, 1:array<string, mixed>}|null
	 */
	public static function equivalent( string $name, array $input ): ?array {
		if ( 1 !== preg_match( '#^woocommerce/products?[-_]delete$#', $name ) ) {
			return null;
		}

		if ( ! isset( $input['id'] ) || ! is_scalar( $input['id'] ) || 1 !== preg_match( '/^\d+$/', (string) $input['id'] ) ) {
			return null;
		}

		if ( ! array_key_exists( 'force', $input ) || ! is_scalar( $input['force'] ) || ! rest_sanitize_boolean( $input['force'] ) ) {
			return null;
		}

		$id = (int) $input['id'];

		if ( ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			return null;
		}

		return array(
			'wc_products_delete',
			array(
				'id'    => $id,
				'force' => true,
			),
		);
	}

	/**
	 * Input may hold nested objects; read it as plain arrays.
	 *
	 * @param mixed $value Value.
	 * @return array<string, mixed>
	 */
	private static function plain( $value ): array {
		$decoded = json_decode( (string) wp_json_encode( $value ), true );

		return is_array( $decoded ) ? $decoded : array();
	}
}
