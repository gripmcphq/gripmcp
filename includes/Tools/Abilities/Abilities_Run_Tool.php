<?php
/**
 * Tool: wp_abilities_run — execute one registered plugin ability.
 *
 * Four gates stand between a request and a third-party callback:
 *
 * 1. The `abilities` tool group must be enabled.
 * 2. The name must not be fenced off by the denylist filter, and without a
 *    plan that runs every ability, the ability must be read-only and opened
 *    to outside clients by its plugin (Ability_Access).
 * 3. The ability's own risk annotations must pass this plugin's destructive
 *    policy. An ability whose plugin does not declare it read-only or not
 *    destructive is treated as destructive (see Ability_Annotations), so it
 *    stays behind the "Destructive actions" setting — or, with approvals on,
 *    is held until a person approves it.
 * 4. The ability's own permission callback must approve, evaluated against the
 *    authenticated WordPress user.
 *
 * Only then is the callback invoked, wrapped against \Throwable so a plugin bug
 * fails this one tool call rather than the whole JSON-RPC response.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

use GripMCP\Support\Code_Snippets;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Abilities_Run_Tool extends Abstract_Abilities_Tool {

	/**
	 * Ceiling on the encoded result, matching the other passthrough tools.
	 */
	private const MAX_BYTES = 200000;

	public function get_name(): string {
		return 'wp_abilities_run';
	}

	public function get_title(): string {
		return __( 'Run a plugin ability', 'gripmcp' );
	}

	public function get_description(): string {
		if ( ! Ability_Access::all_open() ) {
			return __( 'Run one read-only ability that another plugin publishes through the WordPress Abilities API (lookups such as orders, products or site details), passing input that matches the schema from wp_abilities_discover. Always call wp_abilities_discover first to get the exact name and input schema — do not guess an ability name. Only abilities their plugin marks read-only and opens to MCP or REST clients are listed and run; anything that changes the site is done on the plugin\'s own screens in wp-admin. The ability enforces its own permission check as your WordPress user. Requires WordPress 6.9 or later.', 'gripmcp' );
		}

		return __( 'Execute one ability registered with the WordPress Abilities API, passing input that matches the schema from wp_abilities_discover. Always call wp_abilities_discover first to get the exact name and input schema — do not guess an ability name. Prefer running an ability directly over wrapping it in mcp-adapter/execute-ability; a wrapped call is judged by the ability it carries. The ability enforces its own permission check as your WordPress user. An ability that does not declare itself read-only or not destructive is treated as destructive (wp_abilities_discover marks it destructive_assumed), so it follows the site\'s destructive-actions setting: it may be refused, or held until the person approves it. Requires WordPress 6.9 or later.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'name' ),
			'properties'           => array(
				'name'  => array(
					'type'        => 'string',
					'description' => __( 'Ability name in "namespace/ability-name" form, exactly as returned by wp_abilities_discover.', 'gripmcp' ),
				),
				'input' => array(
					'type'        => 'object',
					'description' => __( 'Arguments for the ability, matching its input schema. Omit when the ability takes no input.', 'gripmcp' ),
				),
			),
		);
	}

	/**
	 * Declared false because destructiveness is a property of the ability being
	 * invoked, not of this dispatcher. Blanket-annotating the tool as destructive
	 * would hide every read-only ability behind the setting. Each call is judged
	 * by the ability it runs: see is_destructive_call().
	 */
	protected function is_destructive(): bool {
		return false;
	}

	/**
	 * A call is destructive when the ability it runs is, so a destructive
	 * ability is held for approval like any dedicated delete tool. An unknown
	 * or blocked name is not: run() refuses it without touching anything.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function is_destructive_call( array $arguments ): bool {
		$annotations = $this->call_annotations( $arguments );

		return null !== $annotations && ! empty( $annotations['destructive'] );
	}

	/**
	 * The annotations a call is judged by: those of the ability it runs in
	 * the end. A wrapper such as mcp-adapter/execute-ability is judged by the
	 * ability it carries, when that is registered here; otherwise by its own.
	 * Null when the call will be refused (an unknown or blocked name).
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @return array<string, mixed>|null
	 */
	private function call_annotations( array $arguments ): ?array {
		$name  = (string) ( $arguments['name'] ?? '' );
		$outer = $this->annotations_by_name( $name );

		if ( null === $outer ) {
			return null;
		}

		$call = Ability_Call::resolve( $name, $arguments['input'] ?? null );

		// Refused by run(), so neither held nor counted.
		if ( '' !== Ability_Call::problem( $call ) ) {
			return null;
		}

		if ( empty( $call['via'] ) ) {
			return $outer;
		}

		if ( $this->is_denied( $call['name'] ) ) {
			return null;
		}

		return $this->annotations_by_name( $call['name'] ) ?? $outer;
	}

	/**
	 * The checks a call would fail before doing anything, run before it is
	 * held for approval: the ability's own permission check, and for a
	 * wrapped call that of the ability it carries. Nobody is asked to approve
	 * a call this account may not make, and nothing about the item it names
	 * is looked up for someone who may not act on it.
	 *
	 * An unknown or blocked name passes here; run() refuses it.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 * @return true|\WP_Error
	 */
	public function preflight( array $arguments, Request_Context $context ) {
		if ( true !== $this->abilities_available() ) {
			return true;
		}

		$name = trim( (string) ( $arguments['name'] ?? '' ) );
		$call = Ability_Call::resolve( $name, $arguments['input'] ?? null );

		// A wrapper whose ability cannot be told is refused before anyone
		// is asked to approve it. An unknown or blocked outer name is left
		// to run(), as before.
		if ( null !== Ability_Call::ability( $name ) && ! $this->is_denied( $name ) ) {
			$unresolved = Ability_Call::problem( $call );
			if ( '' !== $unresolved ) {
				return new \WP_Error( 'gripmcp_invalid_argument', $unresolved );
			}
		}

		// Refused before anyone is asked to approve it.
		$placeholder = $this->placeholder_problem( $arguments );
		if ( '' !== $placeholder ) {
			return new \WP_Error( 'gripmcp_invalid_argument', $placeholder );
		}

		$checks = array( $name => $this->normalize_input( $arguments ) );
		if ( ! empty( $call['via'] ) ) {
			$checks[ $call['name'] ] = $call['input'];
		}

		foreach ( $checks as $ability_name => $input ) {
			$ability_name = (string) $ability_name;
			if ( '' === $ability_name || $this->is_denied( $ability_name ) ) {
				continue;
			}

			$ability = Ability_Call::ability( $ability_name );

			if ( null === $ability || ! method_exists( $ability, 'check_permissions' ) ) {
				continue;
			}

			$problem = self::input_problem( $ability, $ability_name, $input );
			if ( null !== $problem ) {
				return $problem;
			}

			try {
				$allowed = $ability->check_permissions( $input );
			} catch ( \Throwable $e ) {
				// run() reports this, with the same words.
				continue;
			}

			if ( is_wp_error( $allowed ) ) {
				return new \WP_Error( $allowed->get_error_code(), Secret_Values::redact_inline( $allowed->get_error_message() ) );
			}

			if ( true !== $allowed ) {
				return new \WP_Error(
					'gripmcp_forbidden',
					sprintf(
						/* translators: %s: ability name. */
						__( 'Your WordPress account does not have permission to run "%s".', 'gripmcp' ),
						$ability_name
					)
				);
			}
		}

		return true;
	}

	/**
	 * This tool's own floor is "read" (each ability checks its own
	 * permissions), so approving a held destructive ability takes an
	 * administrator.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function get_approval_capability( array $arguments ): string {
		return 'manage_options';
	}

	/**
	 * Why a denied ability was not run: the code-snippet rule and this
	 * plan's rule (Ability_Access) name themselves, anything the site or
	 * this plugin fences off gets the plain line.
	 *
	 * @param string $name Ability name.
	 */
	private function denied_message( string $name ): string {
		if ( Code_Snippets::is_ability( $name ) && ! Code_Snippets::writable() ) {
			return Code_Snippets::ability_error( $name );
		}

		if ( ! $this->plan_allows( $name ) ) {
			// A wrapper changes nothing itself, but it would run what it
			// carries: the ability is run directly, where the rule reads it.
			if ( isset( Ability_Call::wrappers()[ Ability_Call::key( $name ) ] ) ) {
				return sprintf(
					/* translators: %s: ability name, e.g. "mcp-adapter/execute-ability". */
					__( 'Not run: "%s" runs another ability inside it, which GripMCP does not do here. Run the ability itself with wp_abilities_run, by the name wp_abilities_discover lists. Nothing was changed.', 'gripmcp' ),
					$name
				);
			}

			return Ability_Access::refusal( $name );
		}

		return sprintf(
			/* translators: %s: ability name. */
			__( 'The ability "%s" is blocked on this site and cannot be run.', 'gripmcp' ),
			$name
		);
	}

	/**
	 * What "Destructive actions: Off" says about this call: the ability may
	 * change or remove data, or its plugin does not say.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function destructive_refusal( array $arguments ): string {
		$annotations = $this->call_annotations( $arguments );

		return null !== $annotations ? self::destructive_off_message( $annotations ) : '';
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$available = $this->abilities_available();
		if ( is_wp_error( $available ) ) {
			return $this->fail( $available->get_error_message() );
		}

		$name = trim( (string) $arguments['name'] );

		if ( '' === $name ) {
			return $this->fail( __( 'An ability name is required. Call wp_abilities_discover to list the available names.', 'gripmcp' ) );
		}

		if ( $this->is_denied( $name ) ) {
			return $this->fail( $this->denied_message( $name ) );
		}

		// The registry only registers this tool on WordPress 6.9+, where the
		// Abilities API exists; the lookup keeps the call safe regardless.
		$ability = Ability_Call::ability( $name );

		if ( null === $ability ) {
			return $this->fail(
				sprintf(
					/* translators: %s: ability name. */
					__( 'No ability named "%s" is registered on this site. Call wp_abilities_discover to see what is available.', 'gripmcp' ),
					$name
				)
			);
		}

		// A wrapper (mcp-adapter/execute-ability) is judged by the ability
		// it carries: the denylist applies to that one too, and so does its
		// own risk level when it is registered here.
		$call        = Ability_Call::resolve( $name, $arguments['input'] ?? null );
		$annotations = $this->annotations_for( $ability );

		// Checked here too, so no way of reaching run() skips it.
		$unresolved = Ability_Call::problem( $call );
		if ( '' !== $unresolved ) {
			return $this->fail( $unresolved );
		}

		if ( ! empty( $call['via'] ) ) {
			if ( $this->is_denied( $call['name'] ) ) {
				return $this->fail( $this->denied_message( $call['name'] ) );
			}
			$annotations = $this->annotations_by_name( $call['name'] ) ?? $annotations;
		}

		$policy = $this->check_destructive_policy( $annotations, $context );
		if ( is_wp_error( $policy ) ) {
			return $this->fail( $policy->get_error_message() );
		}

		// Checked here too, so no way of reaching run() skips it.
		$placeholder = $this->placeholder_problem( $arguments );
		if ( '' !== $placeholder ) {
			return $this->fail( $placeholder );
		}

		$input = $this->normalize_input( $arguments );

		$problem = self::input_problem( $ability, $name, $input );
		if ( null !== $problem ) {
			return $this->fail( $problem->get_error_message() );
		}

		// Ask the ability's own permission callback before executing. execute()
		// checks again internally; doing it here turns a refusal into a precise
		// message instead of a generic failure, and avoids entering the callback
		// at all when the answer is no.
		if ( method_exists( $ability, 'check_permissions' ) ) {
			try {
				$allowed = $ability->check_permissions( $input );
			} catch ( \Throwable $e ) {
				return $this->fail(
					sprintf(
						/* translators: %s: ability name. */
						__( 'The permission check for "%s" could not be completed. The input may not match the ability\'s schema.', 'gripmcp' ),
						$name
					)
				);
			}

			if ( is_wp_error( $allowed ) ) {
				return $this->fail( Secret_Values::redact_inline( $allowed->get_error_message() ) );
			}

			if ( true !== $allowed ) {
				return $this->fail(
					sprintf(
						/* translators: %s: ability name. */
						__( 'Your WordPress account does not have permission to run "%s".', 'gripmcp' ),
						$name
					)
				);
			}
		}

		// An ability's own messages can quote a key ("Invalid API key
		// sk_live_…"): shown with their secrets hidden, as its result is.
		try {
			$result = $ability->execute( $input );
		} catch ( \Throwable $e ) {
			return $this->fail(
				sprintf(
					/* translators: 1: ability name, 2: error message. */
					__( 'The ability "%1$s" failed while running: %2$s', 'gripmcp' ),
					$name,
					Secret_Values::redact_inline( $e->getMessage() )
				)
			);
		}

		if ( is_wp_error( $result ) ) {
			return $this->fail(
				sprintf(
					/* translators: 1: ability name, 2: error message. */
					__( 'The ability "%1$s" returned an error: %2$s', 'gripmcp' ),
					$name,
					Secret_Values::redact_inline( $result->get_error_message() )
				)
			);
		}

		return $this->present( $name, $annotations, $result );
	}

	/**
	 * Why a call that may change data cannot carry the placeholder, or ''.
	 * Results show secrets as "[redacted]"; sent back to an ability that
	 * saves what it is given, the placeholder would replace the secret.
	 * There is no stored value here to put back (a settings save has one),
	 * so the call is refused. A read-only ability's input saves nothing,
	 * and an unknown or blocked name is refused by run() anyway.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	private function placeholder_problem( array $arguments ): string {
		$annotations = $this->call_annotations( $arguments );

		if ( null === $annotations || ! empty( $annotations['readonly'] ) || ! Secret_Values::has_placeholder( $this->normalize_input( $arguments ) ) ) {
			return '';
		}

		return __( 'Not run: the input holds "[redacted]", which stands for a secret that was not shown. Sent like this, it would replace the secret. Leave those fields out, or send the real values. Nothing was changed.', 'gripmcp' );
	}

	/**
	 * What is wrong with the input for an ability's schema, or null.
	 *
	 * Checked before the ability's permission callback, in the order
	 * execute() checks them. A callback often looks up the item the input
	 * names, and with a misspelt key ("order_id" for "id") finds nothing and
	 * says no, which read as "your account may not run this" when the input
	 * was what was wrong. Uses the ability's own validate_input() where it is
	 * public, and the REST schema check it is built on otherwise.
	 *
	 * @param object $ability WP_Ability.
	 * @param string $name    Ability name, for the message.
	 * @param mixed  $input   Input, as passed to the ability.
	 */
	private static function input_problem( $ability, string $name, $input ): ?\WP_Error {
		try {
			if ( is_callable( array( $ability, 'normalize_input' ) ) ) {
				$input = $ability->normalize_input( $input );
				if ( is_wp_error( $input ) ) {
					return self::input_error( $name, $input );
				}
			}

			if ( is_callable( array( $ability, 'validate_input' ) ) ) {
				$valid = $ability->validate_input( $input );
			} elseif ( method_exists( $ability, 'get_input_schema' ) && function_exists( 'rest_validate_value_from_schema' ) ) {
				$schema = (array) $ability->get_input_schema();
				$valid  = empty( $schema ) || null === $input ? true : rest_validate_value_from_schema( $input, $schema, 'input' );
			} else {
				return null;
			}
		} catch ( \Throwable $e ) {
			// execute() meets the same fault and run() reports it there.
			return null;
		}

		return is_wp_error( $valid ) ? self::input_error( $name, $valid ) : null;
	}

	/**
	 * A schema problem as the tool reports it.
	 *
	 * @param string    $name  Ability name.
	 * @param \WP_Error $error What the check said.
	 */
	private static function input_error( string $name, \WP_Error $error ): \WP_Error {
		return new \WP_Error(
			'gripmcp_invalid_argument',
			sprintf(
				/* translators: 1: ability name, 2: what is wrong with the input. */
				__( 'Not run: the input does not match what "%1$s" takes. %2$s wp_abilities_discover shows its input schema.', 'gripmcp' ),
				$name,
				rtrim( $error->get_error_message(), '.' ) . '.'
			)
		);
	}

	/**
	 * Normalise the caller's input into plain associative arrays.
	 *
	 * The schema validator may hand back stdClass for nested objects, which the
	 * Abilities API's own schema validation does not expect. A JSON round-trip
	 * flattens the whole structure in one step.
	 *
	 * @param array<string, mixed> $arguments Validated tool arguments.
	 * @return array<string, mixed>|null
	 */
	private function normalize_input( array $arguments ) {
		if ( ! isset( $arguments['input'] ) ) {
			return null;
		}

		$encoded = wp_json_encode( $arguments['input'] );

		if ( ! is_string( $encoded ) ) {
			return null;
		}

		$decoded = json_decode( $encoded, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Build the tool result, keeping the payload to a sane size.
	 *
	 * @param string               $name        Ability name.
	 * @param array<string, mixed> $annotations Normalised annotations.
	 * @param mixed                $result      Whatever the ability returned.
	 */
	private function present( string $name, array $annotations, $result ): Tool_Result {
		$encoded = wp_json_encode( $result );

		// Secrets never leave the site: a key in what an ability returns is
		// shown as the placeholder, as settings, SQL and REST replies show
		// it. Read as the JSON that would be sent, so objects that encode
		// themselves are checked as they would appear.
		$hidden = array();
		if ( is_string( $encoded ) ) {
			$result  = Secret_Values::redact_output( json_decode( $encoded, true ), $hidden );
			$encoded = wp_json_encode( $result );
		}

		if ( ! is_string( $encoded ) ) {
			return $this->data(
				array(
					'ability' => $name,
					'note'    => __( 'The ability ran successfully but returned a value that cannot be represented as JSON.', 'gripmcp' ),
				),
				sprintf(
					/* translators: %s: ability name. */
					__( '"%s" ran, but its result could not be encoded.', 'gripmcp' ),
					$name
				)
			);
		}

		if ( strlen( $encoded ) > self::MAX_BYTES ) {
			return $this->data(
				array(
					'ability' => $name,
					'bytes'   => strlen( $encoded ),
					'note'    => __( 'The ability ran successfully but its result was too large to return in full. Narrow the request if the ability supports filtering or pagination.', 'gripmcp' ),
				),
				sprintf(
					/* translators: %s: ability name. */
					__( '"%s" ran; the result was too large to return.', 'gripmcp' ),
					$name
				)
			);
		}

		$payload = array(
			'ability'     => $name,
			'destructive' => $annotations['destructive'],
			'result'      => $result,
		);
		$summary = sprintf(
			/* translators: %s: ability name. */
			__( '"%s" ran successfully.', 'gripmcp' ),
			$name
		);

		if ( ! empty( $hidden ) ) {
			$payload['redacted'] = array_slice( array_values( array_unique( $hidden ) ), 0, 20 );
			$summary            .= ' ' . __( 'Secrets in the result (passwords, API keys) are shown as "[redacted]" and never leave the site.', 'gripmcp' );
		}

		return $this->data( $payload, $summary );
	}
}
