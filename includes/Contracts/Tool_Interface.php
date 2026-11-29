<?php
/**
 * Contract every MCP tool must satisfy.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Contracts;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

interface Tool_Interface {

	/**
	 * Machine name, unique across the server. Pattern: ^[a-z0-9_]+$.
	 */
	public function get_name(): string;

	/**
	 * Human-friendly title shown to users by MCP clients.
	 */
	public function get_title(): string;

	/**
	 * Natural-language description that helps the AI decide when to use the tool.
	 */
	public function get_description(): string;

	/**
	 * JSON Schema describing the tool's input arguments.
	 *
	 * @return array<string, mixed>
	 */
	public function get_input_schema(): array;

	/**
	 * MCP tool annotations (title, readOnlyHint, destructiveHint, idempotentHint, openWorldHint).
	 *
	 * @return array<string, mixed>
	 */
	public function get_annotations(): array;

	/**
	 * The logical group this tool belongs to (e.g. "site", "content", "users").
	 * Used for enable/disable toggles and premium packaging.
	 */
	public function get_group(): string;

	/**
	 * Verify the current user is permitted to run this tool.
	 *
	 * @param Request_Context $context Request context.
	 * @return true|\WP_Error True when allowed, WP_Error otherwise.
	 */
	public function check_permission( Request_Context $context );

	/**
	 * Execute the tool.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Request context.
	 */
	public function execute( array $arguments, Request_Context $context ): Tool_Result;
}
