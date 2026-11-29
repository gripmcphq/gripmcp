<?php
/**
 * Tool: wp_page_html — fetch the rendered HTML of a page on this site.
 *
 * Lets an assistant verify what a change actually produced, rather than
 * inferring it from source files.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Page_Html_Tool extends Abstract_Tool {

	private const MAX_BYTES = 500000;

	/**
	 * Characters returned per call, unless max_chars says otherwise. A whole
	 * page can run to hundreds of kilobytes, which in one reply would use up
	 * a large share of the person's AI allowance; longer pages are read in
	 * parts with "offset". HTML escapes heavily in JSON, and 50,000
	 * characters went over Claude Code's limit for one tool reply.
	 */
	private const PART_CHARS = 20000;

	private const MIN_PART_CHARS = 1000;

	private const MAX_PART_CHARS = 50000;

	/**
	 * How long the fetched page is kept for reading its later parts.
	 */
	private const COPY_TTL = 300;

	/**
	 * Per user: set while a copy is kept, and when a tool that can change
	 * the site last ran while one was.
	 */
	private const OPEN_KEY = 'gripmcp_page_open_';

	private const WROTE_KEY = 'gripmcp_page_wrote_';

	/**
	 * Site-wide: set while anyone's copy is kept, and when the site last
	 * changed outside GripMCP while one was (a post saved in wp-admin, a
	 * page in the Elementor editor, a menu, the theme).
	 */
	private const SITE_OPEN_KEY = 'gripmcp_page_open';

	private const SITE_CHANGED_KEY = 'gripmcp_page_changed';

	/**
	 * What changes a rendered page, outside GripMCP's own tools. Each fires
	 * when a person or a plugin saves something, not on every page view.
	 */
	private const CHANGE_HOOKS = array(
		'save_post',
		'deleted_post',
		'trashed_post',
		'edited_term',
		'wp_update_nav_menu',
		'customize_save_after',
		'switch_theme',
		'activated_plugin',
		'deactivated_plugin',
		'upgrader_process_complete',
		'elementor/document/after_save',
		'update_option_sidebars_widgets',
		'update_option_blogname',
		'update_option_blogdescription',
		'update_option_show_on_front',
		'update_option_page_on_front',
	);

	public function get_name(): string {
		return 'wp_page_html';
	}

	public function get_title(): string {
		return __( 'Get rendered page HTML', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Fetch the rendered HTML of a URL on this site, so you can verify how a page actually looks after a change. It is fetched as a visitor sees it; as_user fetches it signed in as your account (coming-soon mode, drafts, private pages). Optionally strip tags to read just the visible text. Long pages come back in parts of 20,000 characters (max_chars changes that): pass the returned next_offset as "offset" to read on. Later parts come from the copy fetched for the first part, for up to 5 minutes, unless the site changes in between (a GripMCP tool that changes it, or a post, page, menu or theme saved anywhere else); then the page is fetched again. Only URLs on this site are permitted. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'url'       => array(
					'type'        => 'string',
					'description' => __( 'URL on this site. Defaults to the home page. A path such as "/about" also works.', 'gripmcp' ),
				),
				'text_only' => array(
					'type'        => 'boolean',
					'description' => __( 'Return visible text instead of raw HTML.', 'gripmcp' ),
					'default'     => false,
				),
				'preview_token_url' => array(
					'type'        => 'boolean',
					'description' => __( 'Set true when passing a draft preview URL, so its query string is preserved.', 'gripmcp' ),
					'default'     => false,
				),
				'as_user'   => array(
					'type'        => 'boolean',
					'description' => __( 'Fetch the page signed in as your account instead of as a visitor: for a site in coming-soon or maintenance mode, a draft or private page, or members-only content. The page then also shows what only signed-in users see, such as the admin bar. Leave it off to check what visitors see.', 'gripmcp' ),
					'default'     => false,
				),
				'offset'    => array(
					'type'        => 'integer',
					'description' => __( 'Character to start from, for the next part of a long page: the next_offset of the previous reply.', 'gripmcp' ),
					'minimum'     => 0,
					'default'     => 0,
				),
				'max_chars' => array(
					'type'        => 'integer',
					'description' => __( 'Characters per part.', 'gripmcp' ),
					'minimum'     => self::MIN_PART_CHARS,
					'maximum'     => self::MAX_PART_CHARS,
					'default'     => self::PART_CHARS,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$url = isset( $arguments['url'] ) ? trim( (string) $arguments['url'] ) : '';

		if ( '' === $url ) {
			$url = home_url( '/' );
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$url = home_url( $url );
		}

		$url = esc_url_raw( $url );

		// Confine to this site: fetching arbitrary URLs would make the site an
		// open proxy for whoever holds the token.
		$host      = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( '' === $host || ! self::is_on_site( $url ) ) {
			return $this->fail(
				sprintf(
					/* translators: %s: site host. */
					__( 'Only URLs on this site (%s) can be fetched.', 'gripmcp' ),
					$site_host
				)
			);
		}

		$offset = isset( $arguments['offset'] ) ? max( 0, (int) $arguments['offset'] ) : 0;
		$size   = isset( $arguments['max_chars'] ) ? min( self::MAX_PART_CHARS, max( self::MIN_PART_CHARS, (int) $arguments['max_chars'] ) ) : self::PART_CHARS;

		// A later part comes from the copy the first part was cut from: a
		// page fetched again can differ (a cache rebuilt, a new nonce), and
		// the offsets would no longer line up. Unless something may have
		// changed the page since: then the copy would show it as it was, and
		// an edit would look as if it had not taken.
		$user    = $context->user_id();
		$as_user = ! empty( $arguments['as_user'] );
		$key     = 'gripmcp_page_' . md5( $user . '|' . $url . ( $as_user ? '|as_user' : '' ) );
		$copy   = $offset > 0 ? get_transient( $key ) : false;
		$wrote  = is_array( $copy ) ? max( (float) get_transient( self::WROTE_KEY . $user ), (float) get_transient( self::SITE_CHANGED_KEY ) ) : 0.0;
		$reused = is_array( $copy ) && isset( $copy['status'], $copy['body'], $copy['fetched'] ) && $wrote < (float) $copy['fetched'];
		$stale  = is_array( $copy ) && isset( $copy['fetched'] ) && ! $reused;

		if ( $reused ) {
			$page = array(
				'status'    => (int) $copy['status'],
				'body'      => (string) $copy['body'],
				'truncated' => ! empty( $copy['truncated'] ),
				'fetched'   => (float) $copy['fetched'],
				'final_url' => isset( $copy['final_url'] ) ? (string) $copy['final_url'] : $url,
			);
		} else {
			$page = $this->fetch( $url, $host, $as_user ? $user : 0 );

			if ( is_string( $page ) ) {
				return $this->fail( $page );
			}
		}

		$status    = $page['status'];
		$body      = $page['body'];
		$truncated = $page['truncated'];

		$text_only = ! empty( $arguments['text_only'] );
		if ( $text_only ) {
			$body = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body ) ?? $body;

			// Text as a visitor reads it: "&#8211;" is a dash, "&nbsp;" a space.
			$body = html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$body = trim( (string) ( preg_replace( '/[\s\x{00A0}]+/u', ' ', $body ) ?? preg_replace( '/\s+/', ' ', $body ) ) );
		}

		// WordPress provides mb_* fallbacks, so these work without mbstring.
		$total = (int) mb_strlen( $body, 'UTF-8' );

		if ( $offset > 0 && $offset >= $total ) {
			return $this->fail(
				sprintf(
					/* translators: 1: offset asked for, 2: length of the page in characters. */
					__( 'Offset %1$d is past the end: this page is %2$d characters long.', 'gripmcp' ),
					$offset,
					$total
				)
			);
		}

		$part = (string) mb_substr( $body, $offset, $size, 'UTF-8' );
		$end  = $offset + (int) mb_strlen( $part, 'UTF-8' );
		$more = $end < $total;

		if ( $more && ! $reused ) {
			set_transient( $key, $page, self::COPY_TTL );
			set_transient( self::OPEN_KEY . $user, 1, self::COPY_TTL );
			set_transient( self::SITE_OPEN_KEY, 1, self::COPY_TTL );
		} elseif ( ! $more && is_array( $copy ) ) {
			delete_transient( $key );
		}

		$data = array(
			'url'         => $url,
			'status'      => $status,
			'body'        => $part,
			'offset'      => $offset,
			'total_chars' => $total,
			'next_offset' => $more ? $end : null,
			'truncated'   => $more || $truncated,
		);

		// The page served after following redirects on the site.
		if ( $page['final_url'] !== $url ) {
			$data['final_url'] = $page['final_url'];
		}

		if ( $reused ) {
			$data['copy_fetched_at'] = gmdate( 'Y-m-d\TH:i:s\Z', (int) $page['fetched'] );
		}

		$notes = array();
		if ( $stale ) {
			$notes[] = __( 'The site changed since the earlier parts were read (through GripMCP or elsewhere), so the page was fetched again to show it as it is now; this part may not continue exactly where the last one ended. Read from offset 0 to see the page whole.', 'gripmcp' );
		} elseif ( $offset > 0 && ! $reused ) {
			// No copy: it lapsed, or an earlier read reached the end (none is
			// kept then), or it was never needed. Which one is not known.
			$notes[] = sprintf(
				/* translators: %d: minutes a copy is kept. */
				__( 'No copy of the page was kept from an earlier read (a copy lasts %d minutes, and none is kept once a read reaches the end), so the page was fetched again for this part; if it changed since, this part may not continue exactly where the last one ended.', 'gripmcp' ),
				(int) max( 1, round( self::COPY_TTL / MINUTE_IN_SECONDS ) )
			);
		}
		if ( $more ) {
			$notes[] = sprintf(
				/* translators: %d: offset of the next part. */
				__( 'Call again with offset %d for the next part.', 'gripmcp' ),
				$end
			);
			if ( ! $text_only ) {
				$notes[] = __( 'To read just the visible text, set text_only instead.', 'gripmcp' );
			}
		}
		if ( $truncated ) {
			$notes[] = sprintf(
				/* translators: %d: fetch limit in KB. */
				__( 'The page is larger than %d KB; only that much of it was fetched.', 'gripmcp' ),
				(int) round( self::MAX_BYTES / 1000 )
			);
		}
		// A visitor's view that is not the page: say why, so the assistant
		// does not conclude its edit failed.
		if ( ! $as_user ) {
			$blocked = self::visitor_block( (int) $status, (string) $page['body'] );
			if ( '' !== $blocked ) {
				$notes[] = $blocked;
			}
		}
		if ( $as_user ) {
			$data['as_user'] = true;
		}
		// wp-admin needs a sign-in this fetch does not make, as a visitor or
		// as_user alike, and answers with its sign-in page.
		if ( self::is_admin_path( $url ) || self::is_admin_path( (string) $page['final_url'] ) ) {
			$notes[] = __( 'Admin screens cannot be fetched: wp-admin answers with its sign-in page, even with as_user, which shows front-end pages as your account sees them. Read settings with wp_options_get, and content with the other GripMCP tools.', 'gripmcp' );
		} elseif ( $as_user && self::runs_php_file( $url ) ) {
			$notes[] = __( 'Fetched as a visitor: as_user signs in only on the site\'s pages, and this address runs a PHP file directly, which acts as whoever is signed in.', 'gripmcp' );
		}

		if ( ! empty( $notes ) ) {
			$data['note'] = implode( ' ', $notes );
		}

		return $this->data(
			$data,
			sprintf(
				/* translators: 1: HTTP status, 2: first character shown, 3: last character shown, 4: page length. */
				__( 'HTTP %1$d, characters %2$d to %3$d of %4$d.', 'gripmcp' ),
				$status,
				$offset,
				$end,
				$total
			)
		);
	}

	/**
	 * Fetch a page on this site: its status, its body cut to MAX_BYTES,
	 * whether it was cut and when it was fetched, or why it could not be.
	 *
	 * @param string $url     URL.
	 * @param string $host    Lower-cased host of the URL.
	 * @param int    $as_user Fetch signed in as this user, or 0 for a visitor.
	 * @return array{status:int, body:string, truncated:bool, fetched:float, final_url:string}|string
	 */
	private function fetch( string $url, string $host, int $as_user = 0 ) {
		if ( $as_user <= 0 || ! defined( 'LOGGED_IN_COOKIE' ) ) {
			return $this->fetch_with( $url, $host, array() );
		}

		// A sign-in made for this one fetch: its own session, which ends as
		// soon as the page is back, so the cookie is good for nothing after.
		// It is only ever sent to this site (fetch_with() checks every hop),
		// and only shows what the account could read through its tools.
		// wp-admin, admin-ajax.php, admin-post.php and PHP files reached
		// directly run actions as whoever is signed in, so they are fetched
		// as a visitor (wp-admin answers with the sign-in page, which the
		// reply notes).
		if ( ! self::signs_in_at( $url ) ) {
			return $this->fetch_with( $url, $host, array() );
		}

		// The cookie travels over https on an https site, never plain http.
		if ( self::site_is_https() ) {
			$url = set_url_scheme( $url, 'https' );
		}

		$sessions   = \WP_Session_Tokens::get_instance( $as_user );
		$expiration = time() + 2 * MINUTE_IN_SECONDS;
		$token      = $sessions->create( $expiration );

		// A page cache (LiteSpeed, a CDN) would hand a signed-in request the
		// copy it keeps for visitors; a one-off query argument misses it.
		$fresh = add_query_arg( 'gripmcp_fresh', wp_generate_password( 8, false, false ), $url );

		try {
			$page = $this->fetch_with( $fresh, $host, array( LOGGED_IN_COOKIE => wp_generate_auth_cookie( $as_user, $expiration, 'logged_in', $token ) ) );
		} finally {
			$sessions->destroy( $token );
		}

		if ( is_array( $page ) ) {
			$page['final_url'] = self::without_fresh( (string) $page['final_url'] );
		}

		return $page;
	}

	/**
	 * A URL without the one-off cache-buster fetch() adds: in its query, and
	 * inside a redirect_to the sign-in page carries it in
	 * ("wp-login.php?redirect_to=…%3Fgripmcp_fresh%3D…").
	 *
	 * @param string $url URL.
	 */
	private static function without_fresh( string $url ): string {
		$url   = remove_query_arg( 'gripmcp_fresh', $url );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		if ( '' === $query || false === strpos( $query, 'gripmcp_fresh' ) ) {
			return $url;
		}

		$args = array();
		wp_parse_str( $query, $args );

		if ( isset( $args['redirect_to'] ) && is_string( $args['redirect_to'] ) ) {
			$url = add_query_arg( 'redirect_to', rawurlencode( remove_query_arg( 'gripmcp_fresh', $args['redirect_to'] ) ), $url );
		}

		return $url;
	}

	/**
	 * Why a visitor's view of a page is not the page itself, or ''. A hint
	 * only: it names the likely reason and the way round it.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Page HTML.
	 */
	private static function visitor_block( int $status, string $body ): string {
		// WooCommerce marks its coming-soon page itself, so there is no need
		// to guess from the wording, which is the shop's own and any language.
		if ( 1 === preg_match( '#<meta\b(?=[^>]*\bname=["\']woo-coming-soon-page["\'])(?=[^>]*\bcontent=["\']yes["\'])[^>]*>#i', $body ) ) {
			return __( 'This is WooCommerce\'s coming-soon page, which visitors see instead of the site while it is set to coming soon (WooCommerce → Settings → Site visibility). Call again with as_user: true to see the page as your account does.', 'gripmcp' );
		}

		$title = 1 === preg_match( '#<title[^>]*>(.*?)</title>#is', $body, $match ) ? wp_strip_all_tags( $match[1] ) : '';

		if ( 503 === $status || 1 === preg_match( '/coming\s*soon|under\s*construction|maintenance\s*mode|be\s*right\s*back/i', $title ) ) {
			return __( 'This looks like the coming-soon or maintenance page the site shows visitors instead of itself. Call again with as_user: true to see the page as your account does.', 'gripmcp' );
		}

		if ( in_array( $status, array( 401, 403, 404 ), true ) ) {
			return sprintf(
				/* translators: %d: HTTP status. */
				__( 'Visitors get HTTP %d here. If this is a draft, private or members-only page, call again with as_user: true.', 'gripmcp' ),
				$status
			);
		}

		return '';
	}

	/**
	 * Fetch a page with the given cookies (none for a visitor).
	 *
	 * @param string                $url     URL.
	 * @param string                $host    Lower-cased host of the URL.
	 * @param array<string, string> $cookies Cookies by name.
	 * @return array{status:int, body:string, truncated:bool, fetched:float, final_url:string}|string
	 */
	private function fetch_with( string $url, string $host, array $cookies ) {
		$verify = $this->verify_ssl( $host, $url, ! empty( $cookies ) );

		// Redirects are followed here, one at a time, and only while they stay
		// on this site. Letting the HTTP client follow them would let any page
		// that redirects elsewhere (a short link, a plugin's open redirect)
		// turn this tool into a fetcher of other addresses, internal ones
		// included.
		for ( $hop = 0; ; $hop++ ) {
			// A sign-in goes only where fetch() would send it first: not to
			// wp-admin or a PHP file, and not over plain http on an https
			// site, wherever a redirect leads.
			$send = $cookies;
			if ( ! self::signs_in_at( $url ) || ( self::site_is_https()&& 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) ) {
				$send = array();
			}

			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 20,
					'redirection' => 0,
					'sslverify'   => $verify,
					'headers'     => array( 'X-GripMCP' => 'preview' ),
					'cookies'     => $send,
				)
			);

			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$location = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;

			if ( $code < 300 || $code >= 400 || '' === $location || $hop >= 3 ) {
				break;
			}

			$next = \WP_Http::make_absolute_url( $location, $url );

			if ( ! self::is_on_site( $next ) ) {
				return sprintf(
					/* translators: %s: redirect target. */
					__( 'This page redirects away from the site, to %s, so it was not followed. Only pages on this site can be fetched.', 'gripmcp' ),
					esc_url_raw( $next )
				);
			}

			$url = $next;
		}

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();

			if ( $verify && ! empty( $cookies ) && ( false !== stripos( $message, 'certificate' ) || false !== stripos( $message, 'ssl' ) ) ) {
				return sprintf(
					/* translators: %s: error message. */
					__( 'Could not fetch the page because this site\'s SSL certificate could not be verified: %s. A fetch with as_user sends your sign-in, so it is only made over a verified connection. Fetch the page without as_user, or fix the certificate.', 'gripmcp' ),
					$message
				);
			}

			if ( $verify && ( false !== stripos( $message, 'certificate' ) || false !== stripos( $message, 'ssl' ) ) ) {
				return sprintf(
					/* translators: %s: error message. */
					__( 'Could not fetch the page because this site\'s SSL certificate could not be verified: %s. If this is a staging site with a self-signed certificate, add define( \'WP_ENVIRONMENT_TYPE\', \'staging\' ); to wp-config.php.', 'gripmcp' ),
					$message
				);
			}

			return sprintf(
				/* translators: %s: error message. */
				__( 'Could not fetch the page: %s', 'gripmcp' ),
				$message
			);
		}

		$body      = (string) wp_remote_retrieve_body( $response );
		$truncated = strlen( $body ) > self::MAX_BYTES;

		return array(
			'status'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'      => $truncated ? substr( $body, 0, self::MAX_BYTES ) : $body,
			'truncated' => $truncated,
			'fetched'   => microtime( true ),
			'final_url' => $url,
		);
	}

	/**
	 * Note that a tool which can change the site ran for a user, so the
	 * later parts of a page they are reading are fetched again rather than
	 * taken from a copy made before the change. Only while a copy is kept.
	 *
	 * @param int $user_id User id.
	 */
	public static function forget_copies( int $user_id ): void {
		if ( false !== get_transient( self::OPEN_KEY . $user_id ) ) {
			set_transient( self::WROTE_KEY . $user_id, microtime( true ), self::COPY_TTL );
		}
	}

	/**
	 * Listen for changes made outside GripMCP, so a copy kept for reading
	 * a page in parts is not served after the page changed.
	 */
	public static function watch_changes(): void {
		foreach ( self::CHANGE_HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'site_changed' ), 10, 0 );
		}
	}

	/**
	 * Note that the site changed. Writes only while a copy is kept, so a
	 * busy site pays one small read per save and nothing more.
	 */
	public static function site_changed(): void {
		if ( false !== get_transient( self::SITE_OPEN_KEY ) ) {
			set_transient( self::SITE_CHANGED_KEY, microtime( true ), self::COPY_TTL );
		}
	}

	/**
	 * Whether a URL is a page on this site: http or https, the site's own
	 * host, and its own port. The host alone is not enough: another port on
	 * the same machine is another service (a control panel, a database admin).
	 *
	 * @param string $url URL.
	 */
	private static function is_on_site( string $url ): bool {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );

		if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		if ( strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return false;
		}

		// No port means the scheme's own. The site's address normally has
		// none, so then only 80 and 443 are this site.
		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		$home_port = isset( $home['port'] ) ? (int) $home['port'] : 0;

		return 0 === $home_port ? in_array( $port, array( 80, 443 ), true ) : $port === $home_port;
	}

	/**
	 * Whether a URL is in wp-admin (admin-ajax.php and admin-post.php
	 * included) or is the sign-in page.
	 *
	 * The path is compared as the web server reads it: decoded, with "."
	 * and ".." segments resolved and repeated slashes collapsed, so
	 * "/x/../wp-admin/" or "/wp-%61dmin/" count. On a network the main
	 * site's and the network's wp-admin count too, since the sign-in works
	 * there as well. A path that cannot be read that way counts as admin,
	 * so it is fetched as a visitor.
	 *
	 * @param string $url URL.
	 */
	private static function is_admin_path( string $url ): bool {
		$path = self::server_path( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( null === $path ) {
			return true;
		}

		// The server runs ".../wp-login.php/x" as wp-login.php, and a
		// subdirectory network rewrites "/<site>/wp-login.php" to it too.
		$segments = explode( '/', trim( $path, '/' ) );
		if ( in_array( 'wp-login.php', $segments, true ) ) {
			return true;
		}

		// A plugin that moves the sign-in page says where through login_url.
		$admins = array( admin_url(), wp_login_url() );
		if ( is_multisite() ) {
			$admins[] = network_admin_url();
			$admins[] = get_admin_url( get_main_site_id() );
		}

		foreach ( $admins as $admin ) {
			$admin = self::server_path( (string) wp_parse_url( $admin, PHP_URL_PATH ) );
			if ( null !== $admin && '/' !== $admin && 0 === strpos( trailingslashit( $path ), trailingslashit( $admin ) ) ) {
				return true;
			}
		}

		// A subdirectory network's rewrite rules send "/<any site>/wp-admin/…"
		// to wp-admin, for sites that do not exist as well, so every site's
		// admin counts, not only the ones named above.
		if ( is_multisite() && ! is_subdomain_install() ) {
			$base = self::server_path( (string) wp_parse_url( network_home_url( '/' ), PHP_URL_PATH ) );
			$rest = $path;
			if ( null !== $base && '/' !== $base && 0 === strpos( trailingslashit( $path ), trailingslashit( $base ) ) ) {
				$rest = (string) substr( $path, strlen( rtrim( $base, '/' ) ) );
			}

			$parts = explode( '/', trim( $rest, '/' ) );
			if ( 'wp-admin' === ( $parts[0] ?? '' ) || 'wp-admin' === ( $parts[1] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a URL runs a PHP file other than the site's front page script
	 * (index.php, which serves every page). Such a file acts as whoever is
	 * signed in, as wp-admin does, so as_user fetches it as a visitor. Plugin
	 * files reached directly and wp-signup.php are among them.
	 *
	 * @param string $url URL.
	 */
	private static function runs_php_file( string $url ): bool {
		$path = self::server_path( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( null === $path ) {
			return true;
		}

		$php = false;
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( '.php' === substr( $segment, -4 ) ) {
				$php = true;
				break;
			}
		}
		if ( ! $php ) {
			return false;
		}

		$front = self::server_path( (string) wp_parse_url( home_url( '/index.php' ), PHP_URL_PATH ) );

		return null === $front || ! ( $path === $front || 0 === strpos( $path, trailingslashit( $front ) ) );
	}

	/**
	 * Whether as_user may send its sign-in to a URL: not to wp-admin or the
	 * sign-in page, and not to a PHP file other than index.php.
	 *
	 * @param string $url URL.
	 */
	private static function signs_in_at( string $url ): bool {
		return ! self::is_admin_path( $url ) && ! self::runs_php_file( $url );
	}

	/**
	 * A URL path as the web server maps it to a file: percent-decoded until
	 * nothing changes, backslashes read as slashes (IIS), repeated slashes
	 * collapsed, "." and ".." segments resolved (RFC 3986 5.2.4), trailing
	 * dots and spaces dropped from each segment (Windows), lower-cased.
	 * Null when it holds a NUL byte or is still encoded after five passes.
	 *
	 * @param string $path URL path.
	 */
	private static function server_path( string $path ): ?string {
		for ( $pass = 0; false !== strpos( $path, '%' ); $pass++ ) {
			if ( $pass >= 5 ) {
				return null;
			}

			$decoded = rawurldecode( $path );
			if ( $decoded === $path ) {
				break;
			}
			$path = $decoded;
		}

		if ( false !== strpos( $path, "\0" ) ) {
			return null;
		}

		$segments = array();
		foreach ( explode( '/', str_replace( '\\', '/', $path ) ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $segments );
				continue;
			}

			$segment = rtrim( $segment, '. ' );
			if ( '' !== $segment ) {
				$segments[] = $segment;
			}
		}

		$normal = '/' . implode( '/', $segments );

		return strtolower( '' !== $path && '/' === substr( $path, -1 ) && '/' !== $normal ? $normal . '/' : $normal );
	}

	/**
	 * Whether the site's address is https.
	 */
	private static function site_is_https(): bool {
		return 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) );
	}

	/**
	 * Whether to verify this site's SSL certificate when fetching from it.
	 *
	 * On for production. Local, development and staging sites (as declared by
	 * WP_ENVIRONMENT_TYPE) and loopback hosts often run self-signed
	 * certificates, so those are fetched without verification. A signed-in
	 * fetch carries a sign-in cookie, so it is verified on any environment
	 * unless the host is local.
	 *
	 * @param string $host      Lower-cased host being fetched.
	 * @param string $url       URL being fetched.
	 * @param bool   $signed_in Whether the fetch carries a sign-in cookie.
	 */
	private function verify_ssl( string $host, string $url, bool $signed_in = false ): bool {
		$verify = ( $signed_in || 'production' === wp_get_environment_type() )
			&& ! in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true )
			&& ! preg_match( '/\.(local|localhost|test)$/', $host );

		/**
		 * Filter whether wp_page_html verifies this site's SSL certificate.
		 *
		 * @param bool   $verify Whether to verify.
		 * @param string $url    URL being fetched.
		 */
		return (bool) apply_filters( 'gripmcp/page_html_sslverify', $verify, $url );
	}
}
