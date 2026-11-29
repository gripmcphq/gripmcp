<?php
/**
 * Tool: wp_task_finish — close the progress card with the outcome.
 *
 * The assistant reports what the request came to: a short summary, the key
 * results, and optionally a follow-up the person may want and up to two
 * links. The card switches to its finished state on its next refresh; no new
 * card is created, because this tool has no UI of its own.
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

final class Task_Finish_Tool extends Abstract_Tool {

	private const MAX_HIGHLIGHTS = 5;

	private const MAX_LINKS = 2;

	public function get_name(): string {
		return 'wp_task_finish';
	}

	public function get_title(): string {
		return __( 'Finish the progress card', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Close the progress card opened with wp_task_start and show the outcome on it. Call it once, after the last tool call for the request. "summary" answers what the person asked in one or two sentences; "highlights" are up to five key results as label and value pairs (figures, names, versions); "next" is an optional follow-up they might want, phrased as their request; "links" are up to two pages worth opening, such as a preview. Use status "failed" if the request could not be done, and say why in the summary.', 'gripmcp' );
	}

	public function get_group(): string {
		return Task_Store::GROUP;
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'summary' ),
			'properties'           => array(
				'task_id'    => array(
					'type'        => 'string',
					'description' => __( 'The task_id from wp_task_start. Defaults to the card opened most recently.', 'gripmcp' ),
					'maxLength'   => 40,
				),
				'status'     => array(
					'type'    => 'string',
					'enum'    => array( 'done', 'failed' ),
					'default' => 'done',
				),
				'summary'    => array(
					'type'        => 'string',
					'description' => __( 'One or two sentences answering what the person asked.', 'gripmcp' ),
					'minLength'   => 2,
					'maxLength'   => 1600,
				),
				'highlights' => array(
					'type'        => 'array',
					'description' => __( 'Up to five key results, e.g. {"label":"Orders","value":"0"}.', 'gripmcp' ),
					'items'       => array(
						'type'       => 'object',
						'required'   => array( 'label', 'value' ),
						'properties' => array(
							'label' => array(
								'type'      => 'string',
								'maxLength' => 160,
							),
							'value' => array(
								'type'      => 'string',
								'maxLength' => 480,
							),
						),
					),
				),
				'next'       => array(
					'type'        => 'string',
					'description' => __( 'Optional follow-up the person might want, phrased as their request.', 'gripmcp' ),
					'maxLength'   => 560,
				),
				'links'      => array(
					'type'        => 'array',
					'description' => __( 'Up to two pages worth opening, e.g. {"label":"Open preview","url":"https://…"}.', 'gripmcp' ),
					'items'       => array(
						'type'       => 'object',
						'required'   => array( 'label', 'url' ),
						'properties' => array(
							'label' => array(
								'type'      => 'string',
								'maxLength' => 120,
							),
							'url'   => array(
								'type'      => 'string',
								'maxLength' => 2000,
							),
						),
					),
				),
			),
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
		$user_id = $context->user_id();
		$task_id = isset( $arguments['task_id'] ) ? trim( (string) $arguments['task_id'] ) : '';

		if ( '' === $task_id ) {
			$task_id = Task_Store::current_id( $context->connection_key() );
		}

		if ( '' === $task_id || ! Task_Store::is_valid_id( $task_id ) || null === Task_Store::get( $task_id, $user_id ) ) {
			return $this->ok( __( 'No progress card is open, so there was nothing to update.', 'gripmcp' ) );
		}

		$status = isset( $arguments['status'] ) && 'failed' === $arguments['status'] ? 'failed' : 'done';

		$result = array(
			'summary'    => self::clip( sanitize_textarea_field( (string) $arguments['summary'] ), 400 ),
			'highlights' => array(),
			'next'       => isset( $arguments['next'] ) ? self::clip( sanitize_text_field( (string) $arguments['next'] ), 140 ) : '',
			'links'      => array(),
		);

		foreach ( array_slice( (array) ( $arguments['highlights'] ?? array() ), 0, self::MAX_HIGHLIGHTS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = self::clip( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 40 );
			$value = self::clip( sanitize_text_field( (string) ( $row['value'] ?? '' ) ), 120 );
			if ( '' !== $label && '' !== $value ) {
				$result['highlights'][] = array(
					'label' => $label,
					'value' => $value,
				);
			}
		}

		foreach ( array_slice( (array) ( $arguments['links'] ?? array() ), 0, self::MAX_LINKS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = self::clip( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 30 );
			$url   = esc_url_raw( (string) ( $row['url'] ?? '' ), array( 'http', 'https' ) );
			if ( '' !== $label && '' !== $url ) {
				$result['links'][] = array(
					'label' => $label,
					'url'   => $url,
				);
			}
		}

		$task = Task_Store::finish( $task_id, $status, $result );
		if ( null === $task ) {
			return $this->ok( __( 'No progress card is open, so there was nothing to update.', 'gripmcp' ) );
		}

		return $this->data(
			array(
				'task_id' => $task_id,
				'status'  => $status,
				'steps'   => (int) $task['steps_total'],
			),
			'failed' === $status
				? __( 'The progress card now shows that the request could not be completed.', 'gripmcp' )
				: __( 'The progress card now shows the outcome.', 'gripmcp' )
		);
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
