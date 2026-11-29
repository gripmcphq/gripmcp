<?php
/**
 * Tool: wp_connection_diagnostics — explain why the connector dropped.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\OAuth\Event_Log;
use GripMCP\OAuth\Storage;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Connection_Diagnostics_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_connection_diagnostics';
	}

	public function get_title(): string {
		return __( 'Diagnose connection drops', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Report why the MCP connection has been dropping: the OAuth event history (tokens issued, refreshes accepted or refused and for what reason, unauthorized requests), current token lifetimes, and whether the server environment is passing the Authorization header through correctly. Run this after a reconnect to find out what happened before the drop. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'limit'  => array(
					'type'        => 'integer',
					'description' => __( 'How many recent events to return, newest first.', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 300,
					'default'     => 50,
				),
				'events' => array(
					'type'        => 'array',
					'description' => __( 'Restrict to these event names, e.g. token_denied, mcp_unauthorized.', 'gripmcp' ),
					'items'       => array( 'type' => 'string' ),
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
		$limit  = isset( $arguments['limit'] ) ? (int) $arguments['limit'] : 50;
		$filter = isset( $arguments['events'] ) && is_array( $arguments['events'] )
			? array_map( 'strval', $arguments['events'] )
			: array();

		$events = Event_Log::read( 300 );

		if ( ! empty( $filter ) ) {
			$events = array_values(
				array_filter(
					$events,
					static function ( array $entry ) use ( $filter ): bool {
						return in_array( (string) ( $entry['event'] ?? '' ), $filter, true );
					}
				)
			);
		}

		$events = array_slice( $events, 0, max( 1, $limit ) );

		return $this->data(
			array(
				'events'      => $events,
				'summary'     => $this->summarise( Event_Log::read( 300 ) ),
				'lifetimes'   => array(
					'access_token_seconds'  => Storage::access_ttl(),
					'refresh_token_seconds' => Storage::refresh_ttl(),
					'rotation_grace_seconds' => Storage::rotation_grace(),
				),
				'environment' => $this->environment(),
			),
			sprintf(
				/* translators: %d: number of events. */
				__( 'Returned %d OAuth events. Check "summary" first: it names the most common failure reason, which is usually the cause.', 'gripmcp' ),
				count( $events )
			)
		);
	}

	/**
	 * Count failure reasons so the dominant cause is obvious without reading
	 * the whole log.
	 *
	 * @param array<int, array<string, string>> $events Events.
	 * @return array<string, mixed>
	 */
	private function summarise( array $events ): array {
		$reasons = array();
		$revoked = array();
		$counts  = array();

		foreach ( $events as $entry ) {
			$name            = (string) ( $entry['event'] ?? 'unknown' );
			$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;

			if ( ! isset( $entry['reason'] ) || '' === $entry['reason'] ) {
				continue;
			}
			$reason = (string) $entry['reason'];

			// A registration's "reason" is its auth method, not a failure.
			if ( in_array( $name, array( 'client_registered', 'token_issued' ), true ) ) {
				continue;
			}

			// Tokens revoked on purpose (a password change, a sign-out, an
			// administrator) end a connection, but nothing failed: they are
			// counted apart, so they never read as the most common failure.
			if ( 'tokens_revoked' === $name ) {
				$revoked[ $reason ] = ( $revoked[ $reason ] ?? 0 ) + 1;
				continue;
			}

			$reasons[ $reason ] = ( $reasons[ $reason ] ?? 0 ) + 1;
		}

		arsort( $counts );
		arsort( $reasons );
		arsort( $revoked );

		$last_issue = '';
		foreach ( $events as $entry ) {
			if ( 'token_issued' === ( $entry['event'] ?? '' ) ) {
				$last_issue = (string) ( $entry['time'] ?? '' );
				break;
			}
		}

		return array(
			'events_by_type'     => $counts,
			'failure_reasons'    => $reasons,
			'revoked_reasons'    => $revoked,
			'last_token_issued'  => $last_issue,
			'total_events'       => count( $events ),
		);
	}

	/**
	 * Environment facts that commonly explain a dropped connection.
	 *
	 * @return array<string, mixed>
	 */
	private function environment(): array {
		$authorization_visible = isset( $_SERVER['HTTP_AUTHORIZATION'] ) || isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );

		$notes = array();

		if ( ! $authorization_visible ) {
			$notes[] = __( 'This request carried no Authorization header in $_SERVER. If you are connected over OAuth, the header is being stripped before PHP sees it — add the mod_rewrite HTTP_AUTHORIZATION rule to the top of .htaccess.', 'gripmcp' );
		}

		if ( ! wp_next_scheduled( 'gripmcp/oauth_gc' ) ) {
			$notes[] = __( 'The OAuth cleanup event is not scheduled. Harmless for connectivity, but the token table will grow.', 'gripmcp' );
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$notes[] = __( 'WP-Cron is disabled, so token cleanup depends on a system cron being configured.', 'gripmcp' );
		}

		return array(
			'authorization_header_visible' => $authorization_visible,
			'server_software'              => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'is_ssl'                       => is_ssl(),
			'home_url'                     => home_url( '/' ),
			'site_time_utc'                => gmdate( 'Y-m-d H:i:s' ),
			'notes'                        => $notes,
		);
	}
}
