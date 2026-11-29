<?php
/**
 * Authentication orchestrator.
 *
 * Holds the registered auth providers and wires their WordPress hooks. It does
 * not decide capabilities — it only ensures a request can be resolved to a
 * WordPress user. Authorization is enforced per-tool via capabilities.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

use GripMCP\Contracts\Auth_Provider_Interface;

defined( 'ABSPATH' ) || exit;

final class Authenticator {

	/**
	 * @var Auth_Provider_Interface[]
	 */
	private array $providers = array();

	/**
	 * Register a provider.
	 *
	 * @param Auth_Provider_Interface $provider Provider.
	 */
	public function add_provider( Auth_Provider_Interface $provider ): void {
		$this->providers[ $provider->get_id() ] = $provider;
	}

	/**
	 * Attach every provider's hooks.
	 */
	public function register(): void {
		foreach ( $this->providers as $provider ) {
			$provider->register();
		}

		// Whatever the URL said, a GripMCP token only ever reaches the
		// GripMCP REST routes.
		Token_Scope::register();
	}

	/**
	 * @return Auth_Provider_Interface[]
	 */
	public function providers(): array {
		return $this->providers;
	}
}
