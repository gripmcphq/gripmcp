<?php
/**
 * Tool: wp_task_start — open one live progress card for a request.
 *
 * This is the only tool bound to the progress card. Hosts that render MCP
 * Apps mount a separate panel for every call of a tool that has a UI, so the
 * card hangs off this one call per request, and everything the assistant does
 * afterwards is recorded on it as steps (see Task_Recorder). The card keeps
 * itself current by polling wp_task_status, and wp_task_finish closes it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Tasks;

use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Tasks\Task_Store;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Task_Start_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_task_start';
	}

	public function get_title(): string {
		return __( 'Start a progress card', 'gripmcp' );
	}

	public function get_description(): string {
		return sprintf(
			/* translators: %s: examples of slow or many-step requests, e.g. "uploading several images, updating many posts, and diagnosing a problem". */
			__( 'Show the person one live progress card for their request. Call it once, before you start, when the request needs several tool calls or a slow action, such as %s. Give a short title that restates what they asked, in their words (for example "Alt text for every image on the Services page"). Every GripMCP tool you call afterwards appears on that same card as a step, with its result, while you work. When you are done, call wp_task_finish with the outcome so the card shows it. Do not call this again for the same request, and skip it for a single quick read or edit. On apps that do not show cards it changes nothing.', 'gripmcp' ),
			Ui_Widgets::task_examples()
		);
	}

	public function get_group(): string {
		return Task_Store::GROUP;
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'title' ),
			'properties'           => array(
				'title' => array(
					'type'        => 'string',
					'description' => __( 'What the person asked for, restated in a few words. Shown as the card heading.', 'gripmcp' ),
					'minLength'   => 2,
					'maxLength'   => 480,
				),
			),
		);
	}

	/**
	 * Binds the call to the progress card. The flat "ui/resourceUri" key is
	 * the older spelling some hosts still read.
	 *
	 * @return array<string, mixed>
	 */
	public function get_meta(): array {
		$uri = Ui_Widgets::task_uri();

		return array(
			'ui'             => array( 'resourceUri' => $uri ),
			'ui/resourceUri' => $uri,
		);
	}

	protected function required_capability(): string {
		return 'read';
	}

	/**
	 * Nothing on the site changes; the card's own record is all it writes.
	 */
	protected function is_read_only(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$title = self::clip( sanitize_text_field( (string) $arguments['title'] ), 120 );
		if ( '' === $title ) {
			return $this->fail( __( 'Give the card a title: what the person asked for.', 'gripmcp' ) );
		}

		$task = Task_Store::create( $context->user_id(), $title, $context->connection_key() );
		$card = Task_Store::snapshot( $task );

		$note = sprintf(
			/* translators: %s: task id. */
			__( 'Progress card %s is open. Do the work now: each GripMCP tool you call is added to the card as a step with its result. When you have finished, call wp_task_finish with this task_id, a one or two sentence summary of the outcome, and up to five key results as label and value pairs. Do not call wp_task_start again for this request.', 'gripmcp' ),
			$task['id']
		);

		// Some hosts give the assistant only the structured data, so the
		// instruction travels there as well as in the text.
		$card['note'] = $note;

		return $this->data( $card, $note );
	}

	/**
	 * Shorten to a number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 */
	private static function clip( string $text, int $max ): string {
		$text = trim( $text );
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…' : $text;
		}
		return strlen( $text ) > $max ? rtrim( substr( $text, 0, $max - 1 ) ) . '…' : $text;
	}
}
