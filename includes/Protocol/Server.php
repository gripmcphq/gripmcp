<?php
/**
 * The MCP server: decodes JSON-RPC, dispatches methods, and shapes results
 * into MCP-compliant envelopes.
 *
 * Protocol reference: Model Context Protocol (JSON-RPC 2.0 over HTTP).
 * Implements: initialize, notifications/initialized, ping, tools/list,
 * tools/call, logging/setLevel, plus graceful empty responses for
 * resources/list and prompts/list. New methods can be registered by filter
 * without touching this class.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Protocol;

use GripMCP\Admin\Support_Report;
use GripMCP\Approvals\Approval_Gate;
use GripMCP\Support\Logger;
use GripMCP\Tasks\Task_Recorder;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Schema_Validator;
use GripMCP\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Server {

	/**
	 * Protocol versions we can speak, newest first.
	 */
	private const SUPPORTED_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );

	private Tool_Registry $tools;
	private Schema_Validator $validator;
	private Logger $logger;

	public function __construct( Tool_Registry $tools, Schema_Validator $validator, Logger $logger ) {
		$this->tools     = $tools;
		$this->validator = $validator;
		$this->logger    = $logger;
	}

	/**
	 * Handle a raw request body.
	 *
	 * @param string          $raw     Raw JSON request body.
	 * @param Request_Context $context Request context (user, session, etc.).
	 * @return array<int|string, mixed>|null Response array to encode, or null when
	 *                                       the request contained only notifications.
	 */
	public function handle( string $raw, Request_Context $context ): ?array {
		$decoded = json_decode( $raw, true );

		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return Json_Rpc::error( Json_Rpc::PARSE_ERROR, __( 'Parse error: invalid JSON.', 'gripmcp' ), null );
		}

		// Batch request: an array of message objects.
		if ( is_array( $decoded ) && array_key_exists( 0, $decoded ) ) {
			$responses = array();
			foreach ( $decoded as $message ) {
				$response = $this->dispatch_message( $message, $context );
				if ( null !== $response ) {
					$responses[] = $response;
				}
			}
			return empty( $responses ) ? null : $responses;
		}

		// Single message.
		return $this->dispatch_message( $decoded, $context );
	}

	/**
	 * Dispatch a single JSON-RPC message.
	 *
	 * @param mixed           $message Decoded message.
	 * @param Request_Context $context Request context.
	 * @return array<string, mixed>|null Response, or null for notifications.
	 */
	private function dispatch_message( $message, Request_Context $context ): ?array {
		if ( ! Json_Rpc::is_valid_message( $message ) ) {
			return Json_Rpc::error( Json_Rpc::INVALID_REQUEST, __( 'Invalid request.', 'gripmcp' ), null );
		}

		$method = (string) $message['method'];
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();
		$id     = Json_Rpc::is_notification( $message ) ? null : ( $message['id'] ?? null );

		// Notifications produce no response, regardless of method.
		$is_notification = Json_Rpc::is_notification( $message );

		try {
			$result = $this->route( $method, $params, $context, $id, $is_notification );
		} catch ( \Throwable $e ) {
			$this->logger->log_error( $method, $e->getMessage() );

			/** This action is documented in includes/Protocol/Server.php (record_call). */
			do_action( 'gripmcp/tool_error', $method, 'internal_exception', $e->getMessage(), $e );

			return $is_notification
				? null
				: Json_Rpc::error( Json_Rpc::INTERNAL_ERROR, __( 'Internal server error.', 'gripmcp' ), $id );
		}

		if ( $is_notification ) {
			return null;
		}

		// A route may return a fully-formed error envelope already.
		if ( is_array( $result ) && isset( $result['error'] ) && isset( $result['jsonrpc'] ) ) {
			return $result;
		}

		return Json_Rpc::result( $result, $id );
	}

	/**
	 * Route a method to its handler.
	 *
	 * @param string          $method          Method name.
	 * @param array           $params          Params.
	 * @param Request_Context $context         Context.
	 * @param int|string|null $id              Request id.
	 * @param bool            $is_notification Whether this is a notification.
	 * @return mixed
	 */
	private function route( string $method, array $params, Request_Context $context, $id, bool $is_notification ) {
		/**
		 * Filter the map of custom RPC method handlers.
		 *
		 * Handlers are callables: fn( array $params, Request_Context $ctx ): mixed.
		 * Returning a JSON-RPC error envelope short-circuits with that error.
		 *
		 * @param array<string, callable> $handlers Custom method handlers.
		 */
		$custom = apply_filters( 'gripmcp/rpc_methods', array() );

		if ( isset( $custom[ $method ] ) && is_callable( $custom[ $method ] ) ) {
			return $custom[ $method ]( $params, $context );
		}

		switch ( $method ) {
			case 'initialize':
				return $this->handle_initialize( $params, $context );

			case 'notifications/initialized':
			case 'notifications/cancelled':
				return null; // Acknowledged silently.

			case 'ping':
				return (object) array();

			case 'tools/list':
				return $this->handle_tools_list( $params, $context );

			case 'tools/call':
				return $this->handle_tools_call( $params, $context, $id );

			case 'logging/setLevel':
				return (object) array();

			case 'resources/list':
				return array( 'resources' => Ui_Widgets::list() );

			case 'resources/read':
				return $this->handle_resources_read( $params, $id );

			case 'resources/templates/list':
				return array( 'resourceTemplates' => array() );

			case 'prompts/list':
				return array( 'prompts' => array() );

			default:
				if ( $is_notification ) {
					return null;
				}
				return Json_Rpc::error(
					Json_Rpc::METHOD_NOT_FOUND,
					sprintf(
						/* translators: %s: method name. */
						__( 'Method not found: %s', 'gripmcp' ),
						$method
					),
					$id
				);
		}
	}

	/**
	 * Handle the `initialize` handshake.
	 *
	 * @param array           $params  Params.
	 * @param Request_Context $context Context.
	 * @return array<string, mixed>
	 */
	private function handle_initialize( array $params, Request_Context $context ): array {
		$requested = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
		$version   = in_array( $requested, self::SUPPORTED_VERSIONS, true ) ? $requested : self::SUPPORTED_VERSIONS[0];

		$context->set_protocol_version( $version );

		if ( isset( $params['clientInfo'] ) && is_array( $params['clientInfo'] ) ) {
			$context->set_client_info( $params['clientInfo'] );
		}

		// What the app declared decides whether it is offered progress cards
		// (the card tools and their instructions); the handshake is kept for
		// wp_capabilities_check.
		$params['protocolVersion'] = $version;
		Ui_Widgets::remember_client( $context, $params );
		$ui = Ui_Widgets::cards_for_capabilities( $params['capabilities'] ?? null );

		/**
		 * Filter the advertised server capabilities.
		 *
		 * @param array<string, mixed> $capabilities Capabilities object.
		 */
		// listChanged is false because it cannot be kept: a stateless HTTP
		// server has no open stream to send notifications/tools/list_changed
		// on. A client that connected before a plugin added tools is told in
		// a tool result instead (see Tool_List_Watch).
		$base_capabilities = array(
			'tools'   => array( 'listChanged' => false ),
			'logging' => (object) array(),
		);

		// The UI panel is served as a `ui://` resource, so a host implementing
		// MCP Apps needs to know it can call resources/read. This is a standard
		// capability; the switch is only an escape hatch.
		if ( Ui_Widgets::any_enabled() ) {
			$base_capabilities['resources'] = array( 'listChanged' => false );
		}

		$capabilities = apply_filters( 'gripmcp/capabilities', $base_capabilities );

		$server_info = array(
			'name'    => get_bloginfo( 'name' ) . ' (MCP)',
			'version' => GRIPMCP_VERSION,
		);

		// Kept to exactly the fields the negotiated schema defines. `icons`,
		// `websiteUrl` and `description` only exist from 2025-11-25; sent to a
		// client that negotiated an older version, strict clients reject the
		// entire handshake over them, which breaks connecting outright.
		if ( self::speaks( $version, '2025-11-25' ) ) {
			$server_info['description'] = __( 'Gives an AI assistant tools to work on this WordPress site. Every action runs as the connected WordPress user and is limited by that user\'s role.', 'gripmcp' );
			$server_info['websiteUrl']  = 'https://gripmcp.com';
			$server_info['icons']       = self::icons();
		}

		/**
		 * Filter the serverInfo block returned to clients.
		 *
		 * @param array<string, mixed> $server_info Server info.
		 * @param string               $version     Negotiated protocol version.
		 */
		$server_info = apply_filters( 'gripmcp/server_info', $server_info, $version );

		return array(
			'protocolVersion' => $version,
			'capabilities'    => $capabilities,
			'serverInfo'      => $server_info,
			'instructions'    => apply_filters( 'gripmcp/instructions', $this->instructions( $ui ) ),
		);
	}

	/**
	 * Handle `resources/read`. The only resources this server exposes are the
	 * `ui://` UI widgets, and only while widgets are switched on.
	 *
	 * @param array           $params Params (expects `uri`).
	 * @param int|string|null $id     Request id.
	 * @return array<string, mixed>
	 */
	private function handle_resources_read( array $params, $id ): array {
		$uri = isset( $params['uri'] ) ? (string) $params['uri'] : '';

		$contents = '' !== $uri ? Ui_Widgets::read( $uri ) : null;

		if ( null === $contents ) {
			return Json_Rpc::error(
				Json_Rpc::INVALID_PARAMS,
				sprintf(
					/* translators: %s: resource URI. */
					__( 'Unknown resource: %s', 'gripmcp' ),
					$uri
				),
				$id
			);
		}

		return array( 'contents' => array( $contents ) );
	}

	/**
	 * Handle `tools/list`.
	 *
	 * @param array           $params  Params (supports optional `cursor`).
	 * @param Request_Context $context Context.
	 * @return array<string, mixed>
	 */
	private function handle_tools_list( array $params, Request_Context $context ): array {
		Tool_List_Watch::listed( $context );

		return array(
			'tools' => $this->tools->to_list_array( $context ),
		);
	}

	/**
	 * The server instructions sent at connect. With progress cards on, and to
	 * a client that declared it can show them, they also say when to open and
	 * close one, since that is what makes the card reflect the request rather
	 * than a single tool call.
	 *
	 * @param bool $ui Whether this app is offered progress cards (it did not leave MCP Apps out of the extensions it declared).
	 */
	private function instructions( bool $ui ): string {
		$text = __( 'This server gives an AI assistant tools to work on this WordPress site. Every action runs as the connected WordPress user and is limited by that user\'s role and capabilities.', 'gripmcp' );

		if ( $ui && Ui_Widgets::cards_enabled() ) {
			$text .= ' ' . sprintf(
				/* translators: %s: examples of slow or many-step requests, e.g. "uploading several images, updating many posts, and diagnosing a problem". */
				__( 'When a request needs several tool calls or a slow action (such as %s), call wp_task_start once before you begin, with a short title restating what the person asked. Every tool you call after that is shown to them as a step on one live progress card. When the work is done, call wp_task_finish with the outcome and the key results. Skip both for a single quick read or edit.', 'gripmcp' ),
				Ui_Widgets::task_examples()
			);
		}

		return $text;
	}

	/**
	 * Handle `tools/call`.
	 *
	 * Protocol-level problems (unknown tool; bad arguments before 2025-11-25)
	 * return a JSON-RPC error. Tool execution failures and permission denials
	 * return a normal result with `isError: true`, so the assistant can read
	 * and relay them.
	 *
	 * @param array           $params  Params.
	 * @param Request_Context $context Context.
	 * @param int|string|null $id      Request id.
	 * @return array<string, mixed>
	 */
	private function handle_tools_call( array $params, Request_Context $context, $id ): array {
		$name      = isset( $params['name'] ) ? (string) $params['name'] : '';
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();

		if ( '' === $name ) {
			return Json_Rpc::error( Json_Rpc::INVALID_PARAMS, __( 'Missing tool name.', 'gripmcp' ), $id );
		}

		$tool = $this->tools->get( $name );

		if ( null === $tool ) {
			// A tool this site's plan does not include: a result the assistant
			// can read and pass on, naming the plan that has it, rather than a
			// protocol error.
			$locked = $this->tools->locked( $name );
			if ( null !== $locked ) {
				$this->record_call( $name, '', $context, 'denied', 0, $locked->get_error_message(), 'plan_required' );
				return $this->error_result( $locked->get_error_message() );
			}

			$this->record_call(
				$name,
				'',
				$context,
				'error',
				0,
				__( 'Unknown or disabled tool. The tool group may be switched off in settings.', 'gripmcp' ),
				'unknown_tool'
			);

			return Json_Rpc::error(
				Json_Rpc::INVALID_PARAMS,
				sprintf(
					/* translators: %s: tool name. */
					__( 'Unknown tool: %s', 'gripmcp' ),
					$name
				),
				$id
			);
		}

		$start = microtime( true );

		// Permission check (mapped to WordPress capabilities) -> isError result.
		$permitted = $tool->check_permission( $context );
		if ( is_wp_error( $permitted ) ) {
			$this->record_call( $name, $tool->get_group(), $context, 'denied', $this->elapsed_ms( $start ), $permitted->get_error_message(), 'permission_denied' );
			Task_Recorder::refused( $tool, $arguments, $context, $permitted->get_error_message() );
			return $this->error_result( $permitted->get_error_message() );
		}

		// Validate & coerce arguments against the tool's input schema. From
		// 2025-11-25 a bad argument is a tool execution error, so the assistant
		// sees what was wrong and can correct its next call; older revisions
		// define it as a protocol error.
		$validated = $this->validator->validate( $arguments, $tool->get_input_schema() );
		if ( is_wp_error( $validated ) ) {
			if ( self::speaks( $context->get_protocol_version(), '2025-11-25' ) ) {
				return $this->error_result( $validated->get_error_message() );
			}
			return Json_Rpc::error( Json_Rpc::INVALID_PARAMS, $validated->get_error_message(), $id, $validated->get_error_data() );
		}

		// Runtime policy (e.g. destructive operations disabled) -> isError result
		// so the assistant can relay the reason to the user. Decided on the
		// validated arguments: whether a call is destructive can depend on them.
		$policy = $this->tools->check_policy( $tool, $validated );
		if ( is_wp_error( $policy ) ) {
			$this->record_call( $name, $tool->get_group(), $context, 'denied', $this->elapsed_ms( $start ), $policy->get_error_message(), 'policy_denied' );
			Task_Recorder::refused( $tool, $validated, $context, $policy->get_error_message() );
			return $this->error_result( $policy->get_error_message() );
		}

		// A call that cannot succeed fails here, before anyone is asked to
		// approve it (a refund larger than the order, a delete of something that
		// is not there).
		if ( method_exists( $tool, 'preflight' ) ) {
			$preflight = $tool->preflight( $validated, $context );
			if ( is_wp_error( $preflight ) ) {
				// A refusal by the site's own settings or the account's rights
				// (a switch that is off, a protected setting) is logged as
				// denied, as the permission and policy checks are, not as a tool
				// that failed.
				$refused = in_array( $preflight->get_error_code(), array( 'gripmcp_forbidden', 'gripmcp_cli_denied', 'gripmcp_destructive_disabled' ), true );
				$this->record_call( $name, $tool->get_group(), $context, $refused ? 'denied' : 'error', $this->elapsed_ms( $start ), $preflight->get_error_message(), $refused ? 'policy_denied' : 'tool_error' );
				// A question for the person (what happens to a deleted user's
				// content) is not a failure, so it is not shown as a failed step;
				// the call made once they answer is.
				if ( 'gripmcp_content_choice' !== $preflight->get_error_code() ) {
					Task_Recorder::refused( $tool, $validated, $context, $preflight->get_error_message() );
				}
				return $this->error_result( $preflight->get_error_message() );
			}
		}

		// Human approval gate. A held call is not an error and not a refusal:
		// the arguments are stored exactly as validated here, the person is
		// shown what they will do, and they run the moment it is approved in
		// WordPress; wp_approval_check reports the outcome. Placed after validation so that what is
		// approved is what would have run, and before execute() so nothing
		// touches the site first.
		// If the person has a progress card open for this request, this call
		// becomes a step on it: shown as running now, settled below.
		$step = Task_Recorder::begin( $tool, $validated, $context );

		$held = Approval_Gate::intercept( $tool, $validated, $context );
		if ( null !== $held ) {
			$this->record_call( $name, $tool->get_group(), $context, 'pending', $this->elapsed_ms( $start ), $held->get_text(), '' );
			Task_Recorder::end( $step, $held );
			return $held->to_array();
		}

		// Execute.
		try {
			$result = $tool->execute( $validated, $context );
		} catch ( \Throwable $e ) {
			// PHP's own messages name files by their absolute path, which
			// shows the hosting account; the assistant gets it relative.
			$message = Support_Report::strip_roots( $e->getMessage() );
			$this->record_call( $name, $tool->get_group(), $context, 'error', $this->elapsed_ms( $start ), $message, 'exception', $e );
			Task_Recorder::fail( $step, $message );
			return $this->error_result(
				sprintf(
					/* translators: %s: error message. */
					__( 'Tool execution failed: %s', 'gripmcp' ),
					$message
				)
			);
		}

		// Record why a call failed, so the activity log shows the reason rather
		// than a bare "error" the site owner cannot act on. A declined
		// approval keeps what was declined, and a change that went through
		// what it changed, in the one line its progress-card step shows.
		$status = $result->log_status();
		$change = 'ok' === $status && empty( $tool->get_annotations()['readOnlyHint'] );
		$this->record_call(
			$name,
			$tool->get_group(),
			$context,
			$status,
			$this->elapsed_ms( $start ),
			'error' === $status ? $result->get_text() : ( 'declined' === $status || $change ? Logger::summary_of( $result ) : '' ),
			$result->is_error() ? 'tool_error' : ''
		);

		Task_Recorder::end( $step, $result );

		// Tools that reached the site after this client loaded its tool list.
		// Not on a panel's own checks (wp_task_status, wp_media_upload_status):
		// a panel calls them by itself every few seconds, so the note would go
		// to the panel and be marked as told before the assistant ever saw it.
		$notice = Ui_Widgets::is_panel_poll( $name ) ? '' : Tool_List_Watch::notice_for( $context, $this->tools );
		if ( '' !== $notice ) {
			$result = $result->with_notice( $notice );
		}

		return $result->to_array();
	}

	/**
	 * Record one tool call: to the audit log, and to the runtime signal that
	 * anything counting usage listens on.
	 *
	 * The action fires whether or not audit logging is switched on, so a counter
	 * keeps working while the audit log stays optional. It carries the tool
	 * group, the outcome, and the duration only — never arguments, results, or
	 * the caller's identity.
	 *
	 * @param string          $name     Tool name.
	 * @param string          $group    Tool group id ('' when the tool is unknown).
	 * @param Request_Context $context  Context.
	 * @param string          $status   ok|error|denied|pending|declined.
	 * @param int             $duration Duration in ms.
	 * @param string          $message  Optional message for the audit log.
	 * @param string          $code     Optional short reason code for failures.
	 * @param \Throwable|null $error    The exception, when the failure was one.
	 */
	private function record_call( string $name, string $group, Request_Context $context, string $status, int $duration, string $message = '', string $code = '', ?\Throwable $error = null ): void {
		if ( Ui_Widgets::is_panel_poll( $name ) ) {
			return;
		}

		$this->logger->log_call( $name, $context, $status, $duration, $message );

		/**
		 * Fires after every MCP tool call, successful or not.
		 *
		 * @param string $group    Tool group id ('' when the tool was unknown).
		 * @param string $status   ok|error|denied|pending|declined.
		 * @param int    $duration Duration in ms.
		 */
		do_action( 'gripmcp/tool_called', $group, $status, $duration );

		if ( '' !== $code ) {
			/**
			 * Fires when a tool call fails, with a short reason code.
			 *
			 * @param string          $name    Tool name.
			 * @param string          $code    Machine-readable reason.
			 * @param string          $message Human-readable message.
			 * @param \Throwable|null $error   The exception, when the failure was one.
			 */
			do_action( 'gripmcp/tool_error', $name, $code, $message, $error );
		}
	}

	/**
	 * Build an MCP isError tool result.
	 *
	 * @param string $message Message.
	 * @return array<string, mixed>
	 */
	private function error_result( string $message ): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $message,
				),
			),
			'isError' => true,
		);
	}

	/**
	 * Whether a negotiated protocol version is a supported revision at or
	 * after the given one. Revisions are dates, so they order as strings.
	 *
	 * @param string $version Negotiated version ('' when the client sent none).
	 * @param string $minimum Earliest revision that qualifies.
	 */
	private static function speaks( string $version, string $minimum ): bool {
		return in_array( $version, self::SUPPORTED_VERSIONS, true ) && strcmp( $version, $minimum ) >= 0;
	}

	/**
	 * The GripMCP logo as MCP icons. Served from this plugin's own folder, so
	 * the client fetches them from the same domain as the server.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function icons(): array {
		$base = GRIPMCP_URL . 'assets/img/';

		return array(
			array(
				'src'      => $base . 'gripmcp-icon-512.png',
				'mimeType' => 'image/png',
				'sizes'    => array( '512x512' ),
			),
			array(
				'src'      => $base . 'gripmcp-icon-180.png',
				'mimeType' => 'image/png',
				'sizes'    => array( '180x180' ),
			),
			array(
				'src'      => $base . 'gripmcp-icon-32.png',
				'mimeType' => 'image/png',
				'sizes'    => array( '32x32' ),
			),
			array(
				'src'      => $base . 'gripmcp-icon.svg',
				'mimeType' => 'image/svg+xml',
				'sizes'    => array( 'any' ),
			),
		);
	}

	/**
	 * Elapsed milliseconds since a start time.
	 *
	 * @param float $start microtime(true) start.
	 */
	private function elapsed_ms( float $start ): int {
		return (int) round( ( microtime( true ) - $start ) * 1000 );
	}
}
