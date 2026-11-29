<?php
/**
 * Registry of interactive UI widgets (MCP resources with a `ui://` URI).
 *
 * These implement MCP Apps (SEP-1865): a tool points at its interface with
 * `_meta.ui.resourceUri`, the host fetches that `ui://` resource with
 * `resources/read` (mimeType `text/html;profile=mcp-app`) and renders it in a
 * sandboxed iframe. The iframe talks back over JSON-RPC on postMessage, so it
 * can call `tools/call` itself and receives this call's structuredContent as a
 * `ui/notifications/tool-result` notification.
 *
 * Every widget is advertised under a URI that carries a hash of its HTML
 * (ui://gripmcp/task.1a2b3c4d5e.html). Hosts may cache a resource by its URI
 * and the spec gives no way to invalidate that, so a changed widget has to
 * arrive under a new name or the host keeps showing the old one. Any hash, or
 * none, is accepted on read and always gets the current HTML.
 *
 * Kept deliberately static so the protocol layer can reach it without new
 * constructor wiring.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Protocol;

use GripMCP\Approvals\Approval_Gate;
use GripMCP\Transport\Upload_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Ui_Widgets {

	/**
	 * Base URI of the media-upload widget. Advertised with a version hash; use
	 * versioned() when binding a tool or result to it.
	 */
	public const MEDIA_UPLOAD_URI = 'ui://gripmcp/media-upload.html';

	/**
	 * Base URI of the approval panel. See MEDIA_UPLOAD_URI.
	 */
	public const APPROVAL_URI = 'ui://gripmcp/approval.html';

	/**
	 * Base URI of the progress card opened by wp_task_start. See
	 * MEDIA_UPLOAD_URI.
	 */
	public const TASK_URI = 'ui://gripmcp/task.html';

	/**
	 * Widget HTML files, relative to the plugin root, by base URI.
	 */
	private const FILES = array(
		self::MEDIA_UPLOAD_URI => 'assets/widgets/media-upload.html',
		self::APPROVAL_URI     => 'assets/widgets/approval.html',
		self::TASK_URI         => 'assets/widgets/task.html',
	);

	/**
	 * MIME type required by MCP Apps (SEP-1865) for a renderable UI resource.
	 * The spec is explicit that it MUST be exactly this.
	 */
	public const UI_MIME = 'text/html;profile=mcp-app';

	/**
	 * The MCP Apps extension a client declares at initialize, under
	 * capabilities.extensions, when it can show UI resources.
	 */
	public const UI_EXTENSION = 'io.modelcontextprotocol/ui';

	/**
	 * Transient prefix for what a connection declared, by MCP session.
	 */
	private const CLIENT_UI_PREFIX = 'gripmcp_client_ui_';

	/**
	 * User option for what the account's latest connection declared, for a
	 * client that does not send its session id back.
	 */
	private const CLIENT_UI_OPTION = 'gripmcp_client_ui';

	/**
	 * What a client's initialize capabilities say about MCP Apps:
	 * "declared" when they list io.modelcontextprotocol/ui (under
	 * "extensions", or "experimental" where drafts put it); "not_declared"
	 * when they list extensions without it, so the client knows the
	 * mechanism and left panels out; "unknown" when they list no extensions
	 * at all, as Claude's client does while it still shows panels.
	 *
	 * @param mixed $capabilities The client's capabilities object.
	 */
	public static function panels_declared( $capabilities ): string {
		if ( ! is_array( $capabilities ) ) {
			return 'unknown';
		}

		foreach ( array( 'extensions', 'experimental' ) as $group ) {
			if ( isset( $capabilities[ $group ] ) && is_array( $capabilities[ $group ] ) && array_key_exists( self::UI_EXTENSION, $capabilities[ $group ] )
				&& false !== $capabilities[ $group ][ self::UI_EXTENSION ] && null !== $capabilities[ $group ][ self::UI_EXTENSION ] ) {
				return 'declared';
			}
		}

		return array_key_exists( 'extensions', $capabilities ) ? 'not_declared' : 'unknown';
	}

	/**
	 * Remember a connection's handshake: the app's name and version, the
	 * protocol version, the names (never the values) of the capabilities and
	 * extensions it declared, and what that says about panels. Kept by its
	 * MCP session (the id the server returns with initialize, which a client
	 * sends back) and, as the account's latest connection, for a client that
	 * sends no session back.
	 *
	 * @param Request_Context      $context Context of the initialize request.
	 * @param array<string, mixed> $params  The initialize params.
	 */
	public static function remember_client( \GripMCP\Tools\Request_Context $context, array $params ): void {
		$capabilities = isset( $params['capabilities'] ) && is_array( $params['capabilities'] ) ? $params['capabilities'] : array();
		$info         = isset( $params['clientInfo'] ) && is_array( $params['clientInfo'] ) ? $params['clientInfo'] : array();
		$names        = static function ( $map ): array {
			return is_array( $map ) ? array_slice( array_map( static fn( $key ): string => substr( sanitize_text_field( (string) $key ), 0, 80 ), array_keys( $map ) ), 0, 30 ) : array();
		};

		$record = array(
			'panels'       => self::panels_declared( $capabilities ),
			'name'         => substr( sanitize_text_field( (string) ( $info['name'] ?? '' ) ), 0, 100 ),
			'version'      => substr( sanitize_text_field( (string) ( $info['version'] ?? '' ) ), 0, 40 ),
			'protocol'     => substr( sanitize_text_field( (string) ( $params['protocolVersion'] ?? '' ) ), 0, 20 ),
			'capabilities' => $names( $capabilities ),
			'extensions'   => $names( $capabilities['extensions'] ?? null ),
			'experimental' => $names( $capabilities['experimental'] ?? null ),
			'connected'    => gmdate( 'Y-m-d H:i' ) . ' UTC',
		);

		if ( '' !== $context->get_session_id() ) {
			set_transient( self::CLIENT_UI_PREFIX . md5( $context->get_session_id() ), $record, 30 * DAY_IN_SECONDS );
		}

		if ( $context->user_id() > 0 ) {
			update_user_option( $context->user_id(), self::CLIENT_UI_OPTION, $record );
		}
	}

	/**
	 * The handshake of the connection a request came from: its session's
	 * record, or the account's latest connection, or null when none was
	 * recorded (an app that connected before this release).
	 *
	 * @param Request_Context $context Context.
	 * @return array<string, mixed>|null
	 */
	public static function client( \GripMCP\Tools\Request_Context $context ): ?array {
		$record = '' !== $context->get_session_id() ? get_transient( self::CLIENT_UI_PREFIX . md5( $context->get_session_id() ) ) : false;

		if ( ! is_array( $record ) && $context->user_id() > 0 ) {
			$record = get_user_option( self::CLIENT_UI_OPTION, $context->user_id() );
		}

		return is_array( $record ) ? $record : null;
	}

	/**
	 * Whether the connection's app declared MCP Apps.
	 *
	 * @param Request_Context $context Context.
	 */
	public static function client_supports_ui( \GripMCP\Tools\Request_Context $context ): bool {
		$client = self::client( $context );

		return null !== $client && 'declared' === ( $client['panels'] ?? '' );
	}

	/**
	 * Whether progress cards are offered to a connection: on for the site,
	 * unless its app declared extensions and left MCP Apps out of them. An
	 * app that declares nothing about extensions (Claude's client among
	 * them) keeps the cards it has always had.
	 *
	 * @param Request_Context $context Context.
	 */
	public static function cards_for( \GripMCP\Tools\Request_Context $context ): bool {
		return self::cards_enabled() && self::panels_for( $context );
	}

	/**
	 * Whether a connection's app may show panels at all: unless it declared
	 * extensions and left MCP Apps out of them (Claude's client declares
	 * nothing about extensions, and shows them).
	 *
	 * @param Request_Context $context Context.
	 */
	public static function panels_for( \GripMCP\Tools\Request_Context $context ): bool {
		$client = self::client( $context );

		return null === $client || 'not_declared' !== ( $client['panels'] ?? '' );
	}

	/**
	 * Whether a tool is one a panel calls by itself every few seconds (the
	 * progress card's refresh, the upload panel's status check). Those calls
	 * are not activity: they go to no activity log, no progress-card step and
	 * no tool-list notice, which would reach the panel instead of the
	 * assistant.
	 *
	 * @param string $name Tool name.
	 */
	public static function is_panel_poll( string $name ): bool {
		return in_array( $name, array( 'wp_task_status', 'wp_media_upload_status' ), true );
	}

	/**
	 * Whether cards go to an app, from its initialize capabilities alone.
	 *
	 * @param mixed $capabilities The client's capabilities object.
	 */
	public static function cards_for_capabilities( $capabilities ): bool {
		return self::cards_enabled() && 'not_declared' !== self::panels_declared( $capabilities );
	}

	/**
	 * Loaded widget HTML, by base URI.
	 *
	 * @var array<string, string>
	 */
	private static array $cache = array();

	/**
	 * Whether in-chat uploads are offered.
	 *
	 * This covers the whole in-chat upload feature, not just the inline panel:
	 * with it off, the upload tools are hidden and the panel resource is not
	 * advertised. Always on: uploads wait for the person's approval in the
	 * chat before anything reaches the media library, so the settings screen
	 * no longer offers a switch, and the enable_ui_widgets value an earlier
	 * build may have saved is not read. The filter is how a site turns it off.
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether in-chat uploads are offered. Return false to leave
		 * the upload tools and panel out; takes effect when an assistant next
		 * connects.
		 *
		 * @param bool $enabled Whether uploads are on.
		 */
		return (bool) apply_filters( 'gripmcp/in_chat_uploads', true );
	}

	/**
	 * Whether progress cards are switched on. Separate from enabled() so a
	 * site can keep one feature without the other. Read straight from the
	 * option for the same reason as enabled(); an absent key means on.
	 *
	 * The settings screen shows this switch only while a site has it off, so
	 * the filter is how a site turns cards off from now on.
	 */
	public static function cards_enabled(): bool {
		$settings = get_option( 'gripmcp_settings', array() );
		$enabled  = true;

		if ( is_array( $settings ) && array_key_exists( 'enable_progress_cards', $settings ) ) {
			$enabled = ! empty( $settings['enable_progress_cards'] );
		}

		/**
		 * Filters whether progress cards are offered. Return false to leave
		 * them out: the card tools and their instructions are then not sent
		 * to clients, which takes effect when an assistant next connects.
		 *
		 * @param bool $enabled Whether cards are on.
		 */
		return (bool) apply_filters( 'gripmcp/progress_cards', $enabled );
	}

	/**
	 * Whether any widget is on, which is when the server should advertise
	 * resources and tools may carry a UI binding.
	 */
	public static function any_enabled(): bool {
		return self::enabled() || self::cards_enabled();
	}

	/**
	 * The URI to advertise for a widget: its base URI with a hash of its
	 * current HTML, so an updated widget is never served from a host's cache.
	 *
	 * @param string $base Base URI (one of the *_URI constants).
	 */
	public static function versioned( string $base ): string {
		$html = self::html_for( $base );
		if ( '' === $html ) {
			return $base;
		}

		return substr( $base, 0, -strlen( '.html' ) ) . '.' . substr( md5( $html ), 0, 10 ) . '.html';
	}

	/**
	 * The progress card's current URI.
	 */
	public static function task_uri(): string {
		return self::versioned( self::TASK_URI );
	}

	/**
	 * Examples of requests that get a progress card, as one list ("a, b and
	 * c"), for the wp_task_start description, the server instructions and
	 * the settings screen. These are things every plan can do; a plan's own
	 * tools add theirs through the gripmcp/task_examples filter.
	 */
	public static function task_examples(): string {
		$examples = array(
			__( 'uploading several images', 'gripmcp' ),
			__( 'updating many posts', 'gripmcp' ),
			__( 'diagnosing a problem', 'gripmcp' ),
		);

		/**
		 * Filters the examples of requests that get a progress card.
		 *
		 * @param array<int, string> $examples Short phrases, e.g. "updating many posts".
		 */
		$filtered = apply_filters( 'gripmcp/task_examples', $examples );
		if ( is_array( $filtered ) ) {
			$filtered = array_values( array_filter( $filtered, static fn( $example ): bool => is_string( $example ) && '' !== $example ) );
			if ( ! empty( $filtered ) ) {
				$examples = $filtered;
			}
		}

		return wp_sprintf( '%l', $examples );
	}

	/**
	 * All widget resources, for `resources/list`. Empty when widgets are off.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list(): array {
		$widgets = array();

		if ( self::enabled() ) {
			$widgets[] = array(
				'uri'         => self::versioned( self::MEDIA_UPLOAD_URI ),
				'name'        => 'gripmcp-media-upload',
				'title'       => __( 'GripMCP media upload panel', 'gripmcp' ),
				'description' => __( 'An upload panel for adding images to the WordPress media library from the chat.', 'gripmcp' ),
				'mimeType'    => self::UI_MIME,
				'_meta'       => self::meta( self::MEDIA_UPLOAD_URI ),
			);
		}

		if ( self::cards_enabled() ) {
			$widgets[] = array(
				'uri'         => self::task_uri(),
				'name'        => 'gripmcp-task',
				'title'       => __( 'GripMCP progress card', 'gripmcp' ),
				'description' => __( 'One live card per request: what the person asked, each step as it runs with its result, and the outcome when the work is done.', 'gripmcp' ),
				'mimeType'    => self::UI_MIME,
				'_meta'       => self::meta( self::TASK_URI ),
			);
		}

		// The approval panel is only meaningful while calls are actually being
		// held, so it is advertised only then — a host should not offer to
		// render a panel for a flow the site has switched off.
		if ( self::enabled() && Approval_Gate::enabled() ) {
			$widgets[] = array(
				'uri'         => self::versioned( self::APPROVAL_URI ),
				'name'        => 'gripmcp-approval',
				'title'       => __( 'GripMCP approval panel', 'gripmcp' ),
				'description' => __( 'A summary of a tool call that is being held until someone approves it in WordPress.', 'gripmcp' ),
				'mimeType'    => self::UI_MIME,
				'_meta'       => self::meta( self::APPROVAL_URI ),
			);
		}

		/**
		 * Filter the list of UI widget resources advertised to clients.
		 *
		 * @param array<int, array<string, mixed>> $widgets Widget descriptors.
		 */
		return apply_filters( 'gripmcp/ui_widgets', $widgets );
	}

	/**
	 * Whether a URI names a widget that is currently switched on, under any
	 * version hash.
	 *
	 * @param string $uri Resource URI.
	 */
	public static function has( string $uri ): bool {
		$base = self::base_of( $uri );
		if ( '' === $base ) {
			return false;
		}

		foreach ( self::list() as $widget ) {
			if ( isset( $widget['uri'] ) && self::base_of( (string) $widget['uri'] ) === $base ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The `resources/read` contents block for a widget URI, or null if unknown.
	 *
	 * @param string $uri Resource URI.
	 * @return array<string, mixed>|null
	 */
	public static function read( string $uri ): ?array {
		if ( ! self::has( $uri ) ) {
			return null;
		}

		$base = self::base_of( $uri );

		return array(
			'uri'      => $uri,
			'mimeType' => self::UI_MIME,
			'text'     => self::html_for( $base ),
			'_meta'    => self::meta( $base ),
		);
	}

	/**
	 * Raw widget HTML for a URI, under any version hash. Empty string if the
	 * URI is unknown or the file is missing.
	 *
	 * @param string $uri Resource URI.
	 */
	public static function html( string $uri ): string {
		return self::html_for( self::base_of( $uri ) );
	}

	/**
	 * Resource `_meta` for a widget.
	 *
	 * Borderless, per Claude's guidance: the panels draw their own structure
	 * on a transparent background. The sandbox only lets a panel reach origins
	 * declared here: the progress card loads the host's fonts (Anthropic Sans
	 * on Claude), and the upload panel posts the picked images to this site.
	 * Logos are inline in the HTML, so no panel loads images from the site.
	 *
	 * @param string $base Base URI.
	 * @return array<string, mixed>
	 */
	private static function meta( string $base ): array {
		$ui = array( 'prefersBorder' => false );

		if ( self::TASK_URI === $base ) {
			$ui['csp'] = array( 'resourceDomains' => array( 'https://assets.claude.ai' ) );
		} elseif ( self::MEDIA_UPLOAD_URI === $base ) {
			$origin = self::origin( Upload_Endpoint::post_url() );
			if ( '' !== $origin ) {
				$ui['csp'] = array( 'connectDomains' => array( $origin ) );
			}
		}

		return array( 'ui' => $ui );
	}

	/**
	 * The scheme://host[:port] of a URL, or '' when it has none.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		return strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * The base URI a (possibly versioned) URI refers to, or '' if it is not
	 * one of ours.
	 *
	 * @param string $uri Resource URI.
	 */
	private static function base_of( string $uri ): string {
		if ( 1 !== preg_match( '#^(ui://gripmcp/[a-z-]+)(?:\.[0-9a-f]{10})?\.html$#', $uri, $match ) ) {
			return '';
		}

		$base = $match[1] . '.html';
		return isset( self::FILES[ $base ] ) ? $base : '';
	}

	/**
	 * Widget HTML by base URI.
	 *
	 * @param string $base Base URI.
	 */
	private static function html_for( string $base ): string {
		if ( '' === $base || ! isset( self::FILES[ $base ] ) ) {
			return '';
		}

		if ( ! isset( self::$cache[ $base ] ) ) {
			$file = GRIPMCP_DIR . self::FILES[ $base ];
			$html = is_readable( $file )
				? (string) file_get_contents( $file ) // phpcs:ignore WordPress.WP.AlternativeFunctions
				: '';

			/**
			 * Filters a widget's HTML before it is served. The URI it is
			 * offered under carries a hash of the result (versioned()), so a
			 * changed page reaches the host under a new address.
			 *
			 * @param string $html Widget HTML.
			 * @param string $base Base URI, one of the *_URI constants.
			 */
			$filtered = '' === $html ? '' : apply_filters( 'gripmcp/widget_html', $html, $base );

			self::$cache[ $base ] = is_string( $filtered ) ? $filtered : $html;
		}

		return self::$cache[ $base ];
	}

	// A widget receives its per-call data (the upload URL, the task id, the
	// result) from the host as `ui/notifications/tool-input` and
	// `ui/notifications/tool-result` notifications, so nothing in the HTML
	// served here changes from one call to the next.
}
