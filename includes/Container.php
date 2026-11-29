<?php
/**
 * A tiny dependency-injection container.
 *
 * Deliberately minimal: factories are closures that receive the container, so
 * services can declare their own dependencies without a heavyweight framework.
 * Singletons are resolved once and cached.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP;

defined( 'ABSPATH' ) || exit;

final class Container {

	/**
	 * Registered factories, keyed by service id.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Ids that should be resolved as singletons.
	 *
	 * @var array<string, bool>
	 */
	private array $shared = array();

	/**
	 * Resolved singleton instances.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Register a shared (singleton) service.
	 *
	 * @param string   $id      Service identifier.
	 * @param callable $factory Factory receiving the container.
	 */
	public function singleton( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		$this->shared[ $id ]    = true;
	}

	/**
	 * Register a factory that produces a fresh instance each time.
	 *
	 * @param string   $id      Service identifier.
	 * @param callable $factory Factory receiving the container.
	 */
	public function bind( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		$this->shared[ $id ]    = false;
	}

	/**
	 * Determine whether a service is registered.
	 *
	 * @param string $id Service identifier.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Resolve a service.
	 *
	 * @param string $id Service identifier.
	 * @return mixed
	 * @throws \RuntimeException When the service is not registered.
	 */
	public function get( string $id ) {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'Service "%s" is not registered in the container.', esc_html( $id ) ) );
		}

		$object = ( $this->factories[ $id ] )( $this );

		if ( ! empty( $this->shared[ $id ] ) ) {
			$this->instances[ $id ] = $object;
		}

		return $object;
	}
}
