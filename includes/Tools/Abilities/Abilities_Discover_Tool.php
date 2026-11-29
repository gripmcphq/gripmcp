<?php
/**
 * Tool: wp_abilities_discover — list what installed plugins can do.
 *
 * Reads the WordPress Abilities API registry and reports each ability with its
 * input schema and risk annotations, so an assistant can find a capability and
 * then call it with wp_abilities_run.
 *
 * Abilities the caller cannot currently run are still listed, with the reason
 * why. Hiding them would make the site look incapable when the real answer is
 * "this needs a capability you do not have" or "turn on destructive tools" —
 * the same reasoning that keeps destructive tools visible in tools/list.
 * Abilities outside what this site's plan runs (Ability_Access) are left
 * out and only counted, since no setting or capability would let them run.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

use GripMCP\Approvals\Approval_Gate;
use GripMCP\Licensing\Plans;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Abilities_Discover_Tool extends Abstract_Abilities_Tool {

	/**
	 * Ceiling on the encoded payload, matching the other discovery-style tools.
	 */
	private const MAX_BYTES = 200000;

	public function get_name(): string {
		return 'wp_abilities_discover';
	}

	public function get_title(): string {
		return __( 'Discover plugin abilities', 'gripmcp' );
	}

	public function get_description(): string {
		if ( ! Ability_Access::all_open() ) {
			return __( 'List the read-only abilities that installed plugins publish through the WordPress Abilities API — a standard way for a plugin to publish what it can do, with a schema for each action. Use this to look things up that have no dedicated GripMCP tool (orders, products, form entries, bookings), then run one with wp_abilities_run. Only abilities their plugin marks read-only and opens to MCP or REST clients are listed; "not_listed" counts the others, which are used on the plugin\'s own screens in wp-admin. Returns each ability\'s name, description, input schema, and whether you can currently run it ("runnable": null when that depends on the input, such as which item it acts on). Read-only. Requires WordPress 6.9 or later; on older sites it reports that the API is unavailable.', 'gripmcp' );
		}

		return __( 'List the abilities that installed plugins have registered with the WordPress Abilities API — a standard way for a plugin to publish what it can do, with a schema for each action. Use this to find plugin functionality that has no dedicated GripMCP tool (forms, SEO, membership, booking plugins), then run one with wp_abilities_run. Returns each ability\'s name, description, input schema, and whether you can currently run it ("runnable": null when that depends on the input, such as which item it acts on; such an ability says so when called). Read-only. Requires WordPress 6.9 or later; on older sites it reports that the API is unavailable.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'search'          => array(
					'type'        => 'string',
					'description' => __( 'Keyword filter matched against the ability name, label, and description.', 'gripmcp' ),
				),
				'category'        => array(
					'type'        => 'string',
					'description' => __( 'Only return abilities in this category slug.', 'gripmcp' ),
				),
				'include_schemas' => array(
					'type'        => 'boolean',
					'description' => __( 'Include each ability\'s full input schema. True by default; set false for a shorter overview when there are many abilities.', 'gripmcp' ),
					'default'     => true,
				),
			),
		);
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$available = $this->abilities_available();
		if ( is_wp_error( $available ) ) {
			return $this->fail( $available->get_error_message() );
		}

		$search   = isset( $arguments['search'] ) ? trim( (string) $arguments['search'] ) : '';
		$category = isset( $arguments['category'] ) ? trim( (string) $arguments['category'] ) : '';
		$schemas  = ! isset( $arguments['include_schemas'] ) || (bool) $arguments['include_schemas'];

		$abilities = $this->collect_abilities();

		if ( empty( $abilities ) && $this->not_listed > 0 ) {
			return $this->data(
				array(
					'abilities'  => array(),
					'count'      => 0,
					'not_listed' => $this->not_listed,
					'note'       => Ability_Access::hidden_note( $this->not_listed ),
				),
				__( 'No ability on this site is one GripMCP lists here.', 'gripmcp' )
			);
		}

		if ( empty( $abilities ) ) {
			return $this->data(
				array(
					'abilities' => array(),
					'count'     => 0,
					'note'      => Plans::tool_allowed( 'wp_rest_request' )
						? __( 'No plugin on this site has registered any abilities. Plugin functionality may still be reachable with wp_rest_request.', 'gripmcp' )
						: __( 'No plugin on this site has registered any abilities.', 'gripmcp' ),
				),
				__( 'No abilities are registered on this site.', 'gripmcp' )
			);
		}

		// Registered counts the ones left out on this plan too (not_listed).
		$total   = count( $abilities ) + $this->not_listed;
		$entries = array();

		foreach ( $abilities as $name => $ability ) {
			$ability_category = $this->read_string( $ability, 'get_category' );

			if ( '' !== $category && strtolower( $ability_category ) !== strtolower( $category ) ) {
				continue;
			}

			$label       = $this->read_string( $ability, 'get_label' );
			$description = $this->read_string( $ability, 'get_description' );

			if ( '' !== $search && ! $this->matches( $search, array( $name, $label, $description ) ) ) {
				continue;
			}

			$annotations = $this->annotations_for( $ability );
			$permission  = $this->runnable_state( $ability, $annotations );

			$entry = array(
				'name'        => $name,
				'label'       => $label,
				'description' => $description,
				'category'    => $ability_category,
				'readonly'    => $annotations['readonly'],
				'destructive' => $annotations['destructive'],
				'idempotent'  => $annotations['idempotent'],
				'runnable'    => $permission['runnable'],
			);

			if ( $annotations['destructive'] && Approval_Gate::enabled() ) {
				$entry['needs_approval'] = true;
			}

			// Destructive only because its plugin does not say: so the
			// assistant can tell the person why it is asked about.
			if ( ! empty( $annotations['destructive_assumed'] ) ) {
				$entry['destructive_assumed'] = true;
			}

			if ( '' !== $annotations['instructions'] ) {
				$entry['instructions'] = $annotations['instructions'];
			}

			if ( '' !== $permission['reason'] ) {
				$entry['reason'] = $permission['reason'];
			}

			if ( $schemas ) {
				$entry['input_schema'] = $this->input_schema_for( $ability );
			}

			$entries[] = $entry;
		}

		$payload = array(
			'abilities'  => $entries,
			'count'      => count( $entries ),
			'registered' => $total,
		);

		// Left out on this plan (Ability_Access): said once, so the assistant
		// can tell the person where those are used.
		if ( $this->not_listed > 0 ) {
			$payload['not_listed']        = $this->not_listed;
			$payload['not_listed_reason'] = Ability_Access::hidden_note( $this->not_listed );
		}

		// Sites with many abilities can exceed what is useful in a chat context.
		// Drop the schemas rather than truncating the list, so the assistant keeps
		// a complete inventory and can re-query for the one it wants.
		$encoded = wp_json_encode( $payload );

		if ( $schemas && is_string( $encoded ) && strlen( $encoded ) > self::MAX_BYTES ) {
			foreach ( array_keys( $payload['abilities'] ) as $index ) {
				unset( $payload['abilities'][ $index ]['input_schema'] );
			}

			$payload['abilities'] = array_values( $payload['abilities'] );
			$payload['note']      = __( 'Input schemas were omitted because the full list was too large. Call again with a search term to get the schema for a specific ability.', 'gripmcp' );
		}

		return $this->data(
			$payload,
			sprintf(
				/* translators: 1: number of abilities matched, 2: number registered. */
				_n( '%1$d of %2$d registered ability matched.', '%1$d of %2$d registered abilities matched.', $total, 'gripmcp' ),
				count( $entries ),
				$total
			)
		);
	}

	/**
	 * Case-insensitive keyword match across several haystacks.
	 *
	 * @param string   $needle    Search term.
	 * @param string[] $haystacks Values to search.
	 */
	private function matches( string $needle, array $haystacks ): bool {
		$needle = strtolower( $needle );

		foreach ( $haystacks as $haystack ) {
			if ( '' !== (string) $haystack && false !== strpos( strtolower( (string) $haystack ), $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the caller could run this ability right now, and why not.
	 *
	 * The destructive policy is evaluated first because it is this plugin's own
	 * gate and needs no third-party code to decide.
	 *
	 * @param object               $ability     Ability object.
	 * @param array<string, mixed> $annotations Normalised annotations.
	 * @return array<string, mixed>
	 */
	private function runnable_state( $ability, array $annotations ): array {
		$policy = $this->check_destructive_policy( $annotations );

		if ( is_wp_error( $policy ) ) {
			return array(
				'runnable' => false,
				'reason'   => $policy->get_error_message(),
			);
		}

		if ( ! method_exists( $ability, 'check_permissions' ) ) {
			return array(
				'runnable' => false,
				'reason'   => __( 'This ability does not expose a permission check and will not be run.', 'gripmcp' ),
			);
		}

		// The ability's own callback decides. It runs as the authenticated user,
		// and it is third-party code called here with no input, so a callback that
		// assumes input can throw — that must not abort the whole listing.
		try {
			$allowed = $ability->check_permissions();
		} catch ( \Throwable $e ) {
			return array(
				'runnable' => $this->takes_input( $ability ) ? null : false,
				'reason'   => __( 'This ability\'s permission check could not be evaluated without input. It may still run when called with arguments.', 'gripmcp' ),
			);
		}

		// Many permission checks are about what the input names: WooCommerce
		// asks whether you may edit *this* product. Asked with no input they
		// say no, which is not an answer for any real call, so an ability that
		// takes input is not marked as refused here.
		if ( true !== $allowed && $this->takes_input( $ability ) ) {
			return array(
				'runnable' => null,
				'reason'   => __( 'Decided when it runs: its permission check depends on the input (such as which item it acts on). If your account may not run it, the call says so.', 'gripmcp' ),
			);
		}

		if ( is_wp_error( $allowed ) ) {
			return array(
				'runnable' => false,
				'reason'   => $allowed->get_error_message(),
			);
		}

		if ( true !== $allowed ) {
			return array(
				'runnable' => false,
				'reason'   => __( 'Your WordPress account does not have permission to run this ability.', 'gripmcp' ),
			);
		}

		return array(
			'runnable' => true,
			'reason'   => '',
		);
	}

	/**
	 * An ability's input schema, or an empty object when it takes no input.
	 *
	 * @param object $ability Ability object.
	 * @return array<string, mixed>
	 */
	private function input_schema_for( $ability ): array {
		try {
			if ( ! method_exists( $ability, 'get_input_schema' ) ) {
				return array();
			}

			$schema = $ability->get_input_schema();
		} catch ( \Throwable $e ) {
			return array();
		}

		return is_array( $schema ) ? $schema : array();
	}

	/**
	 * Whether an ability takes input: its schema names properties or
	 * required fields, or offers variants (WooCommerce's product-update is
	 * a oneOf of six object shapes, with no top-level properties).
	 *
	 * @param object $ability Ability object.
	 */
	private function takes_input( $ability ): bool {
		$schema = $this->input_schema_for( $ability );

		foreach ( array( 'properties', 'required', 'oneOf', 'anyOf', 'allOf' ) as $key ) {
			if ( ! empty( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
				return true;
			}
		}

		// A scalar input ("type": "integer", say) is input too.
		return isset( $schema['type'] ) && ! in_array( $schema['type'], array( 'object', 'null' ), true ) && ! is_array( $schema['type'] );
	}
}
