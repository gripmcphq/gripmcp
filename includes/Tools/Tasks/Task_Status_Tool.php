<?php
/**
 * Tool: wp_task_status — what the progress card polls to stay current.
 *
 * Called by the card, not the assistant: MCP Apps lets a panel call tools on
 * its own server, and "visibility": ["app"] keeps this one out of the
 * assistant's tool list on hosts that implement it. The ChatGPT key marks it
 * callable from a panel there. Calls are not written to the activity log,
 * since a card refreshing itself every few seconds is not activity.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Tasks;

use GripMCP\Tasks\Task_Store;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Task_Status_Tool extends Abstract_Tool {

	public const NAME = 'wp_task_status';

	public function get_name(): string {
		return self::NAME;
	}

	public function get_title(): string {
		return __( 'Progress card status', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Used by the GripMCP progress card to refresh itself. Do not call this yourself: it only reports what the card already shows.', 'gripmcp' );
	}

	public function get_group(): string {
		return Task_Store::GROUP;
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'task_id' ),
			'properties'           => array(
				'task_id' => array(
					'type'      => 'string',
					'maxLength' => 40,
				),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_meta(): array {
		return array(
			'ui'                      => array( 'visibility' => array( 'app' ) ),
			'openai/widgetAccessible' => true,
		);
	}

	protected function required_capability(): string {
		return 'read';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$task_id = trim( (string) $arguments['task_id'] );
		$task    = Task_Store::is_valid_id( $task_id ) ? Task_Store::get( $task_id, $context->user_id() ) : null;

		if ( null === $task ) {
			return $this->fail( __( 'That progress card no longer exists.', 'gripmcp' ) );
		}

		// No summary: the text block is then the bare JSON, which is what a
		// host that passes only text gives the card to parse.
		return $this->data( Task_Store::snapshot( $task ) );
	}
}
