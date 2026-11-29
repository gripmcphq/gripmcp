<?php
/**
 * Contract for authentication providers.
 *
 * A provider hooks into WordPress (typically `determine_current_user`) to
 * resolve an incoming MCP request to a WordPress user. Providers must never
 * elevate privileges — they only identify the user; capability checks happen
 * per-tool afterwards.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Contracts;

defined( 'ABSPATH' ) || exit;

interface Auth_Provider_Interface {

	/**
	 * Stable identifier for the provider (e.g. "bearer", "app_password").
	 */
	public function get_id(): string;

	/**
	 * Attach the provider's WordPress hooks.
	 */
	public function register(): void;
}
