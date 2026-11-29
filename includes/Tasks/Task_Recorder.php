<?php
/**
 * Turns the assistant's tool calls into steps on its open progress card.
 *
 * The server calls begin() just before a tool runs and end() (or fail())
 * just after, so the card shows each step while it is running and then its
 * result. Nothing is recorded unless the assistant opened a card for the
 * current request with wp_task_start.
 *
 * Step text is built from the tool's own title, a few arguments chosen from a
 * fixed list (slugs, periods, paths, a search and its replacement), and the
 * tool's one-line summary of its result. Free-form arguments such as post
 * content, option values or passwords are never shown.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tasks;

use GripMCP\Contracts\Tool_Interface;
use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Task_Recorder {

	/**
	 * Arguments worth showing next to a step, in order of preference. Only
	 * short scalar values are used, and at most two of them.
	 */
	private const DETAIL_KEYS = array(
		'slug',
		'plugin',
		'theme',
		'action',
		'period',
		'name',
		'title',
		'command',
		'query',
		'search',
		'path',
		'url',
		'filename',
		'version',
		'post_id',
		'id',
		'status',
		'post_type',
		'taxonomy',
		'role',
	);

	/**
	 * Start a step for this call, if the user has a card open.
	 *
	 * @param Tool_Interface       $tool      Tool about to run.
	 * @param array<string, mixed> $arguments Its arguments.
	 * @param Request_Context      $context   Context.
	 * @return array<string, mixed>|null Handle for end()/fail(), or null.
	 */
	public static function begin( Tool_Interface $tool, array $arguments, Request_Context $context ): ?array {
		// A panel's own checks (the upload panel's, every few seconds while the
		// person uploads) are not steps of the request.
		if ( Task_Store::GROUP === $tool->get_group() || ! Ui_Widgets::cards_enabled() || Ui_Widgets::is_panel_poll( $tool->get_name() ) ) {
			return null;
		}

		$task_id = Task_Store::recording_id( $context->connection_key() );
		if ( '' === $task_id ) {
			return null;
		}

		$encoded = wp_json_encode( $arguments );
		$number  = Task_Store::begin_step(
			$task_id,
			array(
				'tool'   => $tool->get_name(),
				'label'  => $tool->get_title(),
				'detail' => self::detail( $arguments ),
				'sig'    => md5( $tool->get_name() . '|' . ( false === $encoded ? '' : $encoded ) ),
			)
		);

		if ( 0 === $number ) {
			return null;
		}

		return array(
			'task'  => $task_id,
			'n'     => $number,
			'start' => microtime( true ),
		);
	}

	/**
	 * Record a step's result. A call held for approval stays open as
	 * "waiting", carrying the review link the person needs.
	 *
	 * @param array<string, mixed>|null $step   Handle from begin().
	 * @param Tool_Result               $result Result.
	 */
	public static function end( ?array $step, Tool_Result $result ): void {
		if ( null === $step ) {
			return;
		}

		$data = $result->get_structured();
		$held = is_array( $data )
			&& 'pending' === ( $data['status'] ?? '' )
			&& ! empty( $data['reviewUrl'] )
			&& ! empty( $data['approvalId'] );

		if ( $held ) {
			$action = (string) ( $data['action']['text'] ?? '' );

			Task_Store::end_step(
				(string) $step['task'],
				(int) $step['n'],
				array(
					'status'   => 'waiting',
					'ms'       => self::ms( $step ),
					'summary'  => '' !== $action
						? sprintf(
							/* translators: %s: what the held call does, e.g. 'Permanently delete the page "About" (#12)'. */
							__( 'Waiting for your approval in WordPress: %s. Nothing has changed yet.', 'gripmcp' ),
							$action
						)
						: __( 'Waiting for your approval in WordPress. Nothing has changed yet.', 'gripmcp' ),
					'link'     => esc_url_raw( (string) $data['reviewUrl'] ),
					'approval' => (string) $data['approvalId'],
				)
			);
			return;
		}

		Task_Store::end_step(
			(string) $step['task'],
			(int) $step['n'],
			array(
				'status'  => $result->is_error() ? 'failed' : 'done',
				'ms'      => self::ms( $step ),
				'summary' => $result->get_summary(),
			)
		);
	}

	/**
	 * Record a step that threw.
	 *
	 * @param array<string, mixed>|null $step    Handle from begin().
	 * @param string                    $message What went wrong.
	 */
	public static function fail( ?array $step, string $message ): void {
		if ( null === $step ) {
			return;
		}

		Task_Store::end_step(
			(string) $step['task'],
			(int) $step['n'],
			array(
				'status'  => 'failed',
				'ms'      => self::ms( $step ),
				'summary' => self::clip( wp_strip_all_tags( $message ), 280 ),
			)
		);
	}

	/**
	 * Record a call that was refused before it ran (a setting is off, or the
	 * account lacks the capability), so the card says why nothing happened.
	 *
	 * @param Tool_Interface       $tool      Tool.
	 * @param array<string, mixed> $arguments Arguments as sent.
	 * @param Request_Context      $context   Context.
	 * @param string               $message   Reason.
	 */
	public static function refused( Tool_Interface $tool, array $arguments, Request_Context $context, string $message ): void {
		self::fail( self::begin( $tool, $arguments, $context ), $message );
	}

	/**
	 * Settle the step of a call that was held for approval, once it has run.
	 *
	 * @param int         $user_id     Requester.
	 * @param string      $approval_id Approval id.
	 * @param Tool_Result $result      Result of the approved call.
	 * @param int         $ms          Duration.
	 */
	public static function approval_settled( int $user_id, string $approval_id, Tool_Result $result, int $ms ): void {
		if ( ! Ui_Widgets::cards_enabled() ) {
			return;
		}

		Task_Store::settle_approval(
			$user_id,
			$approval_id,
			$result->is_error() ? 'failed' : 'done',
			$result->get_summary(),
			$ms
		);
	}

	/**
	 * A short description of what this call is working on, from its
	 * arguments: "2026-08-21 → 2026-10-05", "contact-form-7 · version 5.9".
	 *
	 * @param array<string, mixed> $args Arguments.
	 */
	private static function detail( array $args ): string {
		$parts = array();

		if ( self::text( $args, 'date_from' ) ) {
			$to      = self::text( $args, 'date_to' ) ? $args['date_to'] : __( 'today', 'gripmcp' );
			$parts[] = self::clip( wp_strip_all_tags( $args['date_from'] ), 24 ) . ' → ' . self::clip( wp_strip_all_tags( $to ), 24 );
		}

		if ( self::text( $args, 'search' ) && array_key_exists( 'replace', $args ) && is_string( $args['replace'] ) ) {
			$parts[] = '“' . self::clip( wp_strip_all_tags( $args['search'] ), 40 ) . '” → “' . self::clip( wp_strip_all_tags( $args['replace'] ), 40 ) . '”';
		}

		foreach ( self::DETAIL_KEYS as $key ) {
			if ( count( $parts ) >= 2 ) {
				break;
			}
			if ( ! array_key_exists( $key, $args ) ) {
				continue;
			}
			if ( 'search' === $key && array_key_exists( 'replace', $args ) ) {
				continue; // Already shown as a pair.
			}

			$value = $args[ $key ];
			if ( is_int( $value ) || is_float( $value ) ) {
				$value = (string) $value;
			}
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}

			if ( 'period' === $key ) {
				$value = self::period( $value );
				if ( '' === $value ) {
					continue;
				}
			} elseif ( 'url' === $key ) {
				$path  = (string) wp_parse_url( $value, PHP_URL_PATH );
				$query = (string) wp_parse_url( $value, PHP_URL_QUERY );
				$value = '' !== $path ? $path . ( '' !== $query ? '?' . $query : '' ) : $value;
			} elseif ( 'id' === $key || 'post_id' === $key ) {
				$value = '#' . $value;
			} elseif ( 'version' === $key ) {
				/* translators: %s: version number. */
				$value = sprintf( __( 'version %s', 'gripmcp' ), $value );
			} elseif ( 'command' === $key ) {
				// "user create … --user_pass=…": the card never shows a password.
				$value = Secret_Values::redact_command( $value );
			}

			$parts[] = self::clip( wp_strip_all_tags( $value ), 60 );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Whether an argument is a non-empty string.
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @param string               $key  Key.
	 */
	private static function text( array $args, string $key ): bool {
		return isset( $args[ $key ] ) && is_string( $args[ $key ] ) && '' !== trim( $args[ $key ] );
	}

	/**
	 * Readable name of a reporting period.
	 *
	 * @param string $period Period id.
	 */
	private static function period( string $period ): string {
		switch ( $period ) {
			case 'today':
				return __( 'Today', 'gripmcp' );
			case '7day':
				return __( 'Last 7 days', 'gripmcp' );
			case '30day':
				return __( 'Last 30 days', 'gripmcp' );
			case 'month':
				return __( 'This month', 'gripmcp' );
			default:
				return ''; // "custom" is shown as its date range.
		}
	}

	/**
	 * Milliseconds since the step began.
	 *
	 * @param array<string, mixed> $step Handle.
	 */
	private static function ms( array $step ): int {
		return (int) round( ( microtime( true ) - (float) $step['start'] ) * 1000 );
	}

	/**
	 * Shorten to a number of characters, on a character boundary.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 */
	private static function clip( string $text, int $max ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max ) {
			return rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		if ( ! function_exists( 'mb_strlen' ) && strlen( $text ) > $max ) {
			return rtrim( substr( $text, 0, $max - 1 ) ) . '…';
		}
		return $text;
	}
}
