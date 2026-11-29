<?php
/**
 * Base class for Abilities API tools.
 *
 * The WordPress Abilities API (WordPress 6.9+) lets a plugin register discrete,
 * self-describing units of work — each with a JSON input schema, an output
 * schema, and its own permission callback. Exposing that registry means a plugin
 * shipping abilities becomes usable through GripMCP with no bespoke tool written
 * for it, which is the point of this group.
 *
 * It also means running third-party code, so the guards shared by both tools
 * live here:
 *
 * - `abilities_available()` — the API may simply not exist on the site.
 * - `is_denied()` — a site owner can fence off names or whole namespaces,
 *   and without a plan that runs every ability, only the read-only ones
 *   their plugin opened to outside clients are listed or run
 *   (`Ability_Access`).
 * - `annotations_for()` — reads an ability's self-declared risk level, applying
 *   the specification's defaults rather than assuming the ability is safe.
 *
 * Every call into an ability object is wrapped against \Throwable. A third-party
 * callback that fatals must surface as a failed tool call, not as a broken
 * JSON-RPC response for the whole request.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Abilities;

use GripMCP\Approvals\Approval_Gate;
use GripMCP\Settings;
use GripMCP\Support\Code_Snippets;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

abstract class Abstract_Abilities_Tool extends Abstract_Tool {

	protected Settings $settings;

	/**
	 * How many abilities the last collect_abilities() left out under
	 * Ability_Access, for wp_abilities_discover to say so.
	 */
	protected int $not_listed = 0;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function get_group(): string {
		return 'abilities';
	}

	/**
	 * Abilities are gated by their own permission callbacks, which run as the
	 * authenticated user. A low floor here is deliberate: raising it would hide
	 * abilities a plugin deliberately published to lower-privileged roles.
	 */
	protected function required_capability(): string {
		return 'read';
	}

	/**
	 * Guard: the Abilities API must exist on this site.
	 *
	 * @return true|\WP_Error
	 */
	protected function abilities_available() {
		if ( ! function_exists( 'wp_get_abilities' ) || ! function_exists( 'wp_get_ability' ) ) {
			return new \WP_Error(
				'gripmcp_abilities_unavailable',
				__( 'The WordPress Abilities API is not available on this site. It ships with WordPress 6.9 and later; on an earlier version it can be added with the Abilities API feature plugin.', 'gripmcp' )
			);
		}

		return true;
	}

	/**
	 * Whether an ability is neither listed nor run: fenced off on this site,
	 * or outside what this site's plan runs (Ability_Access).
	 *
	 * @param string $name Ability name.
	 */
	protected function is_denied( string $name ): bool {
		return $this->is_fenced( $name ) || ! $this->plan_allows( $name );
	}

	/**
	 * Whether this site's plan runs a registered ability. Without a plan
	 * that runs every ability, only the read-only ones their plugin opened
	 * to outside clients (Ability_Access); no filter turns this off. An
	 * unknown name passes here, and run() says it is not registered.
	 *
	 * @param string $name Ability name.
	 */
	protected function plan_allows( string $name ): bool {
		if ( Ability_Access::all_open() ) {
			return true;
		}

		$ability = Ability_Call::ability( Ability_Call::key( $name ) );

		return null === $ability || Ability_Access::allowed( $ability );
	}

	/**
	 * Whether an ability name is fenced off on this site.
	 *
	 * @param string $name Ability name.
	 */
	private function is_fenced( string $name ): bool {
		// Compared as WordPress registers names: trimmed, in lower case. A
		// site's pattern written with capitals still fences off the ability.
		$name = Ability_Call::key( $name );

		// Another plugin's abilities that write code that runs on the site
		// are neither listed nor run without a plan that changes such code
		// (Code_Snippets). No filter turns this off.
		if ( Code_Snippets::is_ability( $name ) && ! Code_Snippets::writable() ) {
			return true;
		}

		/**
		 * Filter the ability names GripMCP refuses to list or run.
		 *
		 * Each entry matches either exactly ("acme/send-invoice") or as a
		 * namespace wildcard ("acme/*"). This plugin's own namespaces are always
		 * refused so the MCP layer cannot be driven through itself.
		 *
		 * @param string[] $denylist Denied ability names or namespace patterns.
		 */
		$denylist = apply_filters( 'gripmcp/abilities_denylist', array( 'gripmcp/*' ) );

		foreach ( (array) $denylist as $pattern ) {
			$pattern = Ability_Call::key( (string) $pattern );

			if ( '' === $pattern ) {
				continue;
			}

			if ( $pattern === $name ) {
				return true;
			}

			if ( '*' === substr( $pattern, -1 ) && 0 === strpos( $name, substr( $pattern, 0, -1 ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Registered abilities keyed by name, with denied entries removed.
	 *
	 * Values are read from each object rather than from the array keys so the
	 * shape returned by wp_get_abilities() does not matter.
	 *
	 * @return array<string, object>
	 */
	protected function collect_abilities(): array {
		$collected        = array();
		$this->not_listed = 0;

		try {
			$abilities = wp_get_abilities();
		} catch ( \Throwable $e ) {
			return $collected;
		}

		if ( ! is_array( $abilities ) ) {
			return $collected;
		}

		foreach ( $abilities as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
				continue;
			}

			$name = (string) $ability->get_name();

			if ( '' === $name || $this->is_fenced( $name ) ) {
				continue;
			}

			if ( ! Ability_Access::allowed( $ability ) ) {
				++$this->not_listed;
				continue;
			}

			$collected[ $name ] = $ability;
		}

		ksort( $collected );

		return $collected;
	}

	/**
	 * An ability's self-declared annotations, as GripMCP's policy reads them.
	 *
	 * An ability that says nothing about itself is destructive: WordPress
	 * 6.9 stores null for each annotation left out, and only a declared true
	 * or false counts, so such an ability stays behind the "Destructive
	 * actions" setting instead of being assumed harmless. That default is the
	 * load-bearing part of this group's safety posture.
	 *
	 * An ability that declares itself read-only and says nothing about damage is
	 * taken as non-destructive, matching MCP's rule that destructiveHint is only
	 * meaningful when readOnlyHint is false. An explicit `destructive` flag is
	 * honoured either way, so an author who sets both — a contradiction — gets
	 * the cautious answer rather than the permissive one.
	 *
	 * @param object $ability Ability object.
	 * @return array<string, mixed>
	 */
	protected function annotations_for( $ability ): array {
		// WordPress 6.9 fills every annotation a plugin leaves out with null;
		// only a declared true or false counts. See Ability_Annotations.
		return Ability_Annotations::of( $ability );
	}

	/**
	 * Read a string-returning accessor defensively.
	 *
	 * @param object $ability Ability object.
	 * @param string $method  Accessor name.
	 */
	protected function read_string( $ability, string $method ): string {
		try {
			if ( ! method_exists( $ability, $method ) ) {
				return '';
			}

			return (string) $ability->{$method}();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Whether this plugin's destructive policy permits running an ability.
	 *
	 * With a context, this is the run-time check: an approved call runs, and
	 * with approvals on an unapproved destructive call is refused (the gate
	 * should already have held it). Without one, it answers for discovery:
	 * with approvals on, a destructive ability can run once approved.
	 *
	 * @param array<string, mixed>  $annotations Normalised annotations.
	 * @param Request_Context|null  $context     Context of the call, or null when listing.
	 * @return true|\WP_Error
	 */
	protected function check_destructive_policy( array $annotations, ?Request_Context $context = null ) {
		if ( empty( $annotations['destructive'] ) ) {
			return true;
		}

		if ( null === $context && Approval_Gate::enabled() ) {
			return true;
		}

		if ( null !== $context ) {
			$permit = Approval_Gate::permit_destructive( $context, $this->settings->allow_destructive() );
			if ( true === $permit || 'gripmcp_destructive_disabled' !== $permit->get_error_code() ) {
				return $permit;
			}
		} elseif ( $this->settings->allow_destructive() ) {
			return true;
		}

		return new \WP_Error(
			'gripmcp_destructive_disabled',
			self::destructive_off_message( $annotations )
		);
	}

	/**
	 * Why "Destructive actions: Off" refuses an ability: it says it may
	 * change or remove data, or its plugin does not say either way.
	 *
	 * @param array<string, mixed> $annotations Normalised annotations.
	 */
	protected static function destructive_off_message( array $annotations ): string {
		if ( ! empty( $annotations['destructive_assumed'] ) ) {
			return __( 'This ability\'s plugin does not say whether it can remove or overwrite data, so GripMCP treats it as destructive, and destructive operations are currently disabled. An administrator can set "Destructive actions" to "Ask me first" or "Allow" under GripMCP → Permissions, then retry — no reconnection needed.', 'gripmcp' );
		}

		return __( 'This ability may change or remove data, and destructive operations are currently disabled. An administrator can set "Destructive actions" to "Ask me first" or "Allow" under GripMCP → Permissions, then retry — no reconnection needed. An ability counts as destructive unless it declares itself read-only or not destructive.', 'gripmcp' );
	}

	/**
	 * The normalised annotations of a named ability, or null when it is
	 * unknown, fenced off, or the API is missing — run() refuses those anyway.
	 *
	 * @param string $name Ability name.
	 * @return array<string, mixed>|null
	 */
	protected function annotations_by_name( string $name ): ?array {
		$name = trim( $name );

		if ( '' === $name || true !== $this->abilities_available() || $this->is_denied( $name ) ) {
			return null;
		}

		$ability = Ability_Call::ability( $name );

		return null !== $ability ? $this->annotations_for( $ability ) : null;
	}
}
