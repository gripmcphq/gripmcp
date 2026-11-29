<?php
/**
 * JSON-RPC 2.0 primitives used by the MCP transport.
 *
 * Small, dependency-free helpers for building spec-compliant success and error
 * envelopes. Keeping these in one place makes the Server dispatcher readable.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Protocol;

defined( 'ABSPATH' ) || exit;

final class Json_Rpc {

	public const VERSION = '2.0';

	// Standard JSON-RPC error codes.
	public const PARSE_ERROR      = -32700;
	public const INVALID_REQUEST  = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS   = -32602;
	public const INTERNAL_ERROR   = -32603;

	// Implementation-defined server error range (-32000 to -32099).
	public const UNAUTHORIZED = -32001;
	public const FORBIDDEN    = -32002;
	public const DISABLED     = -32003;
	public const RATE_LIMITED = -32004;

	/**
	 * Build a success envelope.
	 *
	 * @param mixed          $result Result payload.
	 * @param int|string|null $id    Request id (null for notifications, but those get no response).
	 * @return array<string, mixed>
	 */
	public static function result( $result, $id ): array {
		return array(
			'jsonrpc' => self::VERSION,
			'id'      => $id,
			'result'  => $result,
		);
	}

	/**
	 * Build an error envelope.
	 *
	 * @param int             $code    Error code.
	 * @param string          $message Human-readable message.
	 * @param int|string|null $id      Request id.
	 * @param mixed           $data    Optional structured error data.
	 * @return array<string, mixed>
	 */
	public static function error( int $code, string $message, $id = null, $data = null ): array {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);

		if ( null !== $data ) {
			$error['data'] = $data;
		}

		return array(
			'jsonrpc' => self::VERSION,
			'id'      => $id,
			'error'   => $error,
		);
	}

	/**
	 * Validate the basic shape of a decoded JSON-RPC message.
	 *
	 * @param mixed $message Decoded message.
	 */
	public static function is_valid_message( $message ): bool {
		return is_array( $message )
			&& isset( $message['jsonrpc'] )
			&& self::VERSION === $message['jsonrpc']
			&& isset( $message['method'] )
			&& is_string( $message['method'] );
	}

	/**
	 * A message without an "id" is a notification and expects no response.
	 *
	 * @param array<string, mixed> $message Decoded message.
	 */
	public static function is_notification( array $message ): bool {
		return ! array_key_exists( 'id', $message );
	}
}
