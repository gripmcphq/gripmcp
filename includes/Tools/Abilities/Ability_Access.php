<?php
/**
 * Which plugin abilities GripMCP lists and runs on this site's plan.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

use GripMCP\Premium\Paid_Writes;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin from WordPress.org lists and runs another plugin's ability only
 * when that plugin both opened it to outside clients and declared it
 * read-only. So it looks things up through abilities (orders, products,
 * site details) but never changes anything through them: an ability that
 * changes something, or says nothing about itself, is left to the plugin's
 * own screens in wp-admin. That also keeps out an ability that would store
 * code (a snippet, a script, CSS), whatever plugin it comes from.
 *
 * "Opened" follows WordPress's MCP Adapter, which runs an ability only when
 * its plugin set meta.mcp.public, or else meta.public to true (an explicit
 * mcp.public false wins); an ability WordPress's own REST API serves
 * (meta.show_in_rest) counts too, since a signed-in user can already run it
 * there. WordPress checks that public and show_in_rest are true or false,
 * but never looks at mcp, so only a real true opens it here: the adapter
 * reads the text "false" as true, and this fails closed instead. "Read-only" is what the plugin declared at registration, and a
 * destructive flag it declared there also counts: the
 * gripmcp/ability_annotations filter can close an ability but never
 * reopen one.
 *
 * The paid version's plans from Creator up run any ability, as before
 * (Paid_Writes::abilities()); every ability still makes its own permission
 * check, and one that may change data follows the destructive setting.
 * No filter here turns the rule off.
 */
final class Ability_Access {

	/**
	 * Whether this site's plan lists and runs every ability, not only the
	 * opened, read-only ones. Only the paid version can say yes; the plugin
	 * from WordPress.org never does.
	 */
	public static function all_open(): bool {
		return class_exists( Paid_Writes::class ) && Paid_Writes::abilities();
	}

	/**
	 * Whether GripMCP lists and runs this ability on this site's plan.
	 *
	 * @param object $ability Ability object.
	 */
	public static function allowed( $ability ): bool {
		return self::all_open() || ( self::opened( $ability ) && self::read_only( $ability ) );
	}

	/**
	 * Whether the ability's plugin opened it to outside clients: MCP (the
	 * MCP Adapter's rule) or WordPress's REST API.
	 *
	 * @param object $ability Ability object.
	 */
	public static function opened( $ability ): bool {
		try {
			$meta = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? $ability->get_meta() : array();
		} catch ( \Throwable $e ) {
			return false;
		}

		if ( ! is_array( $meta ) ) {
			return false;
		}

		$mcp = $meta['mcp'] ?? array();

		// The adapter refuses a malformed mcp entry outright.
		if ( ! is_array( $mcp ) ) {
			return false;
		}

		// Said for MCP: that answer stands, and only a real true opens it
		// ("false", 0 or "no" keep it closed).
		if ( isset( $mcp['public'] ) ) {
			return true === $mcp['public'];
		}

		return true === ( $meta['public'] ?? null ) || ! empty( $meta['show_in_rest'] );
	}

	/**
	 * Whether the ability is read-only: its plugin declared it so and did
	 * not also declare it destructive, and no filter says otherwise. The
	 * plugin's own two flags are read before any filter, so a filter can
	 * only close the ability.
	 *
	 * @param object $ability Ability object.
	 */
	public static function read_only( $ability ): bool {
		if ( ! Ability_Annotations::declares_read_only( $ability ) || Ability_Annotations::declares_destructive( $ability ) ) {
			return false;
		}

		$annotations = Ability_Annotations::of( $ability );

		return $annotations['readonly'] && ! $annotations['destructive'];
	}

	/**
	 * Why an ability is not listed or run on this plan. The paid version
	 * adds the plan that runs it; the plugin from WordPress.org names none.
	 *
	 * @param string $name Ability name.
	 */
	public static function refusal( string $name ): string {
		$text = sprintf(
			/* translators: %s: ability name. */
			__( 'Not run: GripMCP runs only the abilities a plugin marks read-only and opens to MCP or REST clients, and "%s" is not one of them. Abilities that change something are used on the plugin\'s own screens in wp-admin. Nothing was changed.', 'gripmcp' ),
			$name
		);

		$note = class_exists( Paid_Writes::class ) ? Paid_Writes::abilities_plan_note() : '';

		return '' === $note ? $text : $text . ' ' . $note;
	}

	/**
	 * What wp_abilities_discover says about the abilities it left out.
	 *
	 * @param int $count How many.
	 */
	public static function hidden_note( int $count ): string {
		$text = sprintf(
			/* translators: %d: number of abilities not listed. */
			_n(
				'%d more ability is registered but not listed: GripMCP lists and runs only the abilities a plugin marks read-only and opens to MCP or REST clients. Abilities that change something are used on the plugin\'s own screens in wp-admin.',
				'%d more abilities are registered but not listed: GripMCP lists and runs only the abilities a plugin marks read-only and opens to MCP or REST clients. Abilities that change something are used on the plugin\'s own screens in wp-admin.',
				$count,
				'gripmcp'
			),
			$count
		);

		$note = class_exists( Paid_Writes::class ) ? Paid_Writes::abilities_plan_note() : '';

		return '' === $note ? $text : $text . ' ' . $note;
	}
}
