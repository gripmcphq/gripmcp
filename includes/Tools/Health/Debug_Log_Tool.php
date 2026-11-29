<?php
/**
 * Tool: wp_debug_log — read recent PHP errors.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Premium\Paid_Debug_Logging;
use GripMCP\Support\Debug_Logging;
use GripMCP\Support\Secret_Values;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Debug_Log_Tool extends Abstract_Tool {

	/**
	 * Maximum bytes read from the tail of the log.
	 */
	private const TAIL_BYTES = 262144; // 256 KB.

	public function get_name(): string {
		return 'wp_debug_log';
	}

	public function get_title(): string {
		return __( 'Read debug log', 'gripmcp' );
	}

	public function get_description(): string {
		if ( self::temporary() ) {
			return Paid_Debug_Logging::read_description();
		}

		return __( 'Read the most recent PHP errors, newest last, from the WordPress debug log (wp-content/debug.log, or the file WP_DEBUG_LOG names). Also returns the latest fatal errors ("crashes") the site recorded, which are kept even when no log is on. Use this after an edit to check whether it introduced PHP errors, or to find out why a page is blank. WordPress writes the debug log only while WP_DEBUG and WP_DEBUG_LOG are on in wp-config.php. Read-only.', 'gripmcp' );
	}

	/**
	 * Whether this site's plan has temporary logging to read too (the paid
	 * version, from Creator).
	 */
	private static function temporary(): bool {
		return class_exists( Paid_Debug_Logging::class ) && Paid_Debug_Logging::available();
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'lines'  => array(
					'type'        => 'integer',
					'description' => __( 'Number of trailing lines to return (1-500).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 500,
					'default'     => 50,
				),
				'filter' => array(
					'type'        => 'string',
					'description' => __( 'Only return lines containing this text, e.g. "Fatal error".', 'gripmcp' ),
				),
				'source' => array(
					'type'        => 'string',
					'enum'        => self::temporary() ? array( 'auto', 'site', 'temporary', 'crashes' ) : array( 'auto', 'site', 'crashes' ),
					'description' => self::temporary() ? Paid_Debug_Logging::source_description() : __( '"auto" (default) and "site" read the WordPress debug.log; "crashes" only the recorded fatal errors.', 'gripmcp' ),
					'default'     => 'auto',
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
		$source  = (string) ( $arguments['source'] ?? 'auto' );
		$limit   = (int) ( $arguments['lines'] ?? 50 );
		$hidden  = array();
		$crashes = Debug_Logging::crashes();

		if ( 'crashes' === $source ) {
			// A crash's message can quote a key, as a log line can.
			$shown = Secret_Values::redact_output( array_slice( $crashes, -$limit ), $hidden );

			return $this->data(
				self::with_redacted( array( 'crashes' => $shown ), $hidden ),
				sprintf(
					/* translators: %d: crash count. */
					__( '%d recorded crashes.', 'gripmcp' ),
					count( $shown )
				) . self::redacted_note( $hidden )
			);
		}

		$path = $this->pick_log( $source );

		// The latest few crashes ride along with every read: they are the
		// errors most worth seeing, and they exist even when no log does.
		$recent_crashes = Secret_Values::redact_output( array_slice( $crashes, -5 ), $hidden, 'recent_crashes' );

		if ( '' === $path || ! is_file( $path ) ) {
			return $this->data(
				self::with_redacted(
					array(
						'exists'         => false,
						'path'           => $this->display_path( $path ),
						'entries'        => array(),
						'logging'        => Debug_Logging::status(),
						'recent_crashes' => $recent_crashes,
					),
					$hidden
				),
				( self::temporary() ? Paid_Debug_Logging::no_log_message() : __( 'No debug log found. WordPress keeps one only while WP_DEBUG and WP_DEBUG_LOG are on in wp-config.php: the person can turn them on there, reproduce the problem, then ask again. Recent crashes, if any, are listed under recent_crashes.', 'gripmcp' ) ) . self::redacted_note( $hidden )
			);
		}

		$size   = (int) filesize( $path );
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! $handle ) {
			return $this->fail( __( 'The debug log could not be opened.', 'gripmcp' ) );
		}

		// Read only the tail — these files grow without bound.
		if ( $size > self::TAIL_BYTES ) {
			fseek( $handle, -self::TAIL_BYTES, SEEK_END );
			fgets( $handle ); // Discard the partial first line.
		}

		$contents = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$lines = array_values( array_filter( preg_split( '/\r\n|\r|\n/', $contents ) ?: array() ) );

		// Plugins log the requests they send, keys included. Hidden before
		// the filter is applied, so filtering for the start of a key cannot
		// tell, line by line, whether it is there.
		$found = array();
		foreach ( $lines as $i => $line ) {
			$lines[ $i ] = Secret_Values::redact_inline( $line, $found );
		}
		if ( ! empty( $found ) ) {
			$hidden[] = 'entries';
		}

		if ( ! empty( $arguments['filter'] ) ) {
			$needle = (string) $arguments['filter'];
			$lines  = array_values(
				array_filter(
					$lines,
					static function ( string $line ) use ( $needle ): bool {
						return false !== stripos( $line, $needle );
					}
				)
			);
		}

		$entries = array_slice( $lines, -$limit );

		return $this->data(
			self::with_redacted(
				array(
					'exists'         => true,
					'source'         => $path === Debug_Logging::log_file() ? 'temporary' : 'site',
					'path'           => $this->display_path( $path ),
					'size'           => $size,
					'truncated'      => $size > self::TAIL_BYTES,
					'entries'        => $entries,
					'logging'        => Debug_Logging::status(),
					'recent_crashes' => $recent_crashes,
				),
				$hidden
			),
			sprintf(
				/* translators: %d: line count. */
				__( '%d log lines.', 'gripmcp' ),
				count( $entries )
			) . self::redacted_note( $hidden )
		);
	}

	/**
	 * A payload with the parts that had secrets hidden named under
	 * "redacted", when there are any.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param array<int, string>   $hidden  Paths hidden.
	 * @return array<string, mixed>
	 */
	private static function with_redacted( array $payload, array $hidden ): array {
		if ( ! empty( $hidden ) ) {
			$payload['redacted'] = array_slice( array_values( array_unique( $hidden ) ), 0, 20 );
		}

		return $payload;
	}

	/**
	 * The summary's sentence when secrets were hidden, with a leading
	 * space, or ''.
	 *
	 * @param array<int, string> $hidden Paths hidden.
	 */
	private static function redacted_note( array $hidden ): string {
		return empty( $hidden ) ? '' : ' ' . __( 'Secrets written into the log (passwords, API keys) are shown as "[redacted]".', 'gripmcp' );
	}

	/**
	 * Choose which log to read.
	 *
	 * @param string $source auto|site|temporary.
	 */
	private function pick_log( string $source ): string {
		$site      = $this->log_path();
		$temporary = self::temporary() ? Debug_Logging::log_file() : '';

		if ( 'site' === $source ) {
			return $site;
		}

		if ( 'temporary' === $source || ! is_file( $site ) ) {
			return $temporary;
		}

		if ( '' === $temporary ) {
			return $site;
		}

		return (int) filemtime( $temporary ) >= (int) filemtime( $site ) ? $temporary : $site;
	}

	/**
	 * A log path without the server-specific prefix. The temporary log's
	 * random name is what keeps it private on servers that ignore .htaccess,
	 * so only its folder is shown.
	 *
	 * @param string $path Absolute path.
	 */
	private function display_path( string $path ): string {
		if ( '' !== $path && $path === Debug_Logging::log_file() ) {
			return Debug_Logging::log_folder() . '/';
		}

		return str_replace( ABSPATH, '', $path );
	}

	/**
	 * Resolve the debug log location.
	 */
	private function log_path(): string {
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			return WP_DEBUG_LOG;
		}

		return WP_CONTENT_DIR . '/debug.log';
	}
}
