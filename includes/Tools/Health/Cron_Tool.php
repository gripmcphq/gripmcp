<?php
/**
 * Tool: wp_cron_list — inspect scheduled events.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Cron_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_cron_list';
	}

	public function get_title(): string {
		return __( 'List scheduled events', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List WP-Cron scheduled events with their next run time and recurrence. Useful for spotting stuck or overdue jobs. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'overdue_only' => array(
					'type'        => 'boolean',
					'description' => __( 'Only show events whose scheduled time has passed.', 'gripmcp' ),
					'default'     => false,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'manage_options';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$crons = _get_cron_array();
		$now   = time();
		$only_overdue = ! empty( $arguments['overdue_only'] );

		$events = array();
		foreach ( (array) $crons as $timestamp => $hooks ) {
			$timestamp = (int) $timestamp;

			if ( $only_overdue && $timestamp > $now ) {
				continue;
			}

			foreach ( (array) $hooks as $hook => $instances ) {
				foreach ( (array) $instances as $instance ) {
					$events[] = array(
						'hook'       => (string) $hook,
						'next_run'   => gmdate( 'c', $timestamp ),
						'overdue_by' => $timestamp < $now ? $now - $timestamp : 0,
						'schedule'   => ! empty( $instance['schedule'] ) ? (string) $instance['schedule'] : 'once',
						'interval'   => isset( $instance['interval'] ) ? (int) $instance['interval'] : null,
					);
				}
			}
		}

		usort(
			$events,
			static function ( array $a, array $b ): int {
				return strcmp( (string) $a['next_run'], (string) $b['next_run'] );
			}
		);

		return $this->data(
			array(
				'events'       => array_slice( $events, 0, 100 ),
				'count'        => count( $events ),
				'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			),
			sprintf(
				/* translators: %d: event count. */
				__( '%d scheduled events.', 'gripmcp' ),
				count( $events )
			)
		);
	}
}
