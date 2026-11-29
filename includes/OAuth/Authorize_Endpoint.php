<?php
/**
 * Authorization endpoint (OAuth 2.1 authorization-code flow with PKCE).
 *
 * GET renders a consent screen (after ensuring the visitor is logged into
 * WordPress); POST processes the decision and, on approval, issues a short-lived
 * authorization code bound to the client, redirect URI, and PKCE challenge.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class Authorize_Endpoint {

	private Storage $storage;

	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Handle GET/POST /gripmcp-oauth/authorize.
	 */
	public function handle(): void {
		$is_post = ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) );

		$params = array(
			'response_type'         => $this->req( 'response_type' ),
			'client_id'             => $this->req( 'client_id' ),
			'redirect_uri'          => $this->req( 'redirect_uri' ),
			'scope'                 => $this->req( 'scope' ),
			'state'                 => $this->req( 'state' ),
			'code_challenge'        => $this->req( 'code_challenge' ),
			'code_challenge_method' => $this->req( 'code_challenge_method' ),
			'resource'              => $this->req( 'resource' ),
		);

		$client = $this->storage->get_client( (string) $params['client_id'] );

		// Invalid client or redirect URI: render an error page, never redirect
		// to an unvalidated destination.
		if ( ! $client ) {
			$this->fail_page( __( 'This app is not registered here, or its registration has expired. Remove the connector in your AI app and add it again.', 'gripmcp' ) );
		}
		// Both sides in the form esc_url_raw() gives, as req() reads the
		// request's: an app registered before registration stored that form
		// still matches.
		$registered = array_map( 'esc_url_raw', array_map( 'strval', (array) $client['redirect_uris'] ) );
		if ( '' === $params['redirect_uri'] || ! in_array( $params['redirect_uri'], $registered, true ) ) {
			$this->fail_page( __( 'The redirect URI does not match this client\'s registration.', 'gripmcp' ) );
		}

		// A malformed request is answered here, not by sending the visitor to
		// the app's address. Anyone can register an app with any address, so
		// redirecting at this point would let a link on this site forward
		// visitors to a site of the registrant's choosing (RFC 9700, section
		// 4.11.2). Real apps never send these.
		if ( 'code' !== $params['response_type'] ) {
			$this->fail_page( __( 'This connection request is not one GripMCP supports (it must use the authorization code flow). Try connecting again from your AI app.', 'gripmcp' ) );
		}
		if ( '' === $params['code_challenge'] || 'S256' !== $params['code_challenge_method'] ) {
			$this->fail_page( __( 'This connection request is missing its PKCE (S256) protection, which GripMCP requires. Try connecting again from your AI app.', 'gripmcp' ) );
		}

		// Ensure the visitor is authenticated with WordPress.
		if ( ! is_user_logged_in() ) {
			Http::redirect( wp_login_url( $this->login_return_url( $params ) ) );
		}

		if ( ! ( new \GripMCP\Settings() )->user_may_connect( wp_get_current_user() ) ) {
			$this->fail_page( __( 'This WordPress account is not allowed to connect apps to GripMCP. A site administrator can allow its role on the GripMCP page in wp-admin, under Permissions.', 'gripmcp' ) );
		}

		if ( $is_post ) {
			$this->process_decision( $params, $client );
			return;
		}

		$this->render_consent( $params, $client );
	}

	/**
	 * Process an approve/deny decision.
	 *
	 * @param array<string, string> $params OAuth params.
	 * @param array<string, mixed>  $client Client row.
	 */
	private function process_decision( array $params, array $client ): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'gripmcp_oauth_consent' ) ) {
			$this->fail_page( __( 'Security check failed. Please try connecting again.', 'gripmcp' ) );
		}

		$decision = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : 'deny';
		if ( 'approve' !== $decision ) {
			$this->deny_redirect( $params, 'access_denied', 'The user declined the authorization request.' );
		}

		$code = $this->storage->issue_code(
			array(
				'client_id'             => $params['client_id'],
				'user_id'               => get_current_user_id(),
				'scope'                 => $params['scope'],
				'redirect_uri'          => $params['redirect_uri'],
				'code_challenge'        => $params['code_challenge'],
				'code_challenge_method' => $params['code_challenge_method'],
				'resource'              => $params['resource'],
			)
		);

		$args = array( 'code' => $code );
		if ( '' !== $params['state'] ) {
			$args['state'] = $params['state'];
		}

		Http::redirect( Http::build_redirect( $params['redirect_uri'], $args ) );
	}

	/**
	 * Render the consent screen.
	 *
	 * @param array<string, string> $params OAuth params.
	 * @param array<string, mixed>  $client Client row.
	 */
	private function render_consent( array $params, array $client ): void {
		$user  = wp_get_current_user();
		$nonce = wp_create_nonce( 'gripmcp_oauth_consent' );

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		// The page is self-contained: no scripts, no external assets, only its
		// own inline stylesheet and a form that posts back here. Everything
		// dynamic is already escaped, so this is defence in depth against a
		// future escaping regression rather than a fix for a live hole.
		//
		// NOTE: `form-action` is deliberately omitted. Approving the consent
		// form redirects to the client's registered redirect_uri, which is on
		// a different origin by design. Browsers enforce `form-action` against
		// the redirect target of a submission, so any value here (including
		// 'self') blocks the OAuth handshake. The redirect_uri is already
		// validated against the client's registered set before we redirect,
		// which is the correct control for where this form may end up.
		header(
			"Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'"
		);
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );

		$site  = get_bloginfo( 'name' );
		$cname = (string) $client['client_name'];

		// A self-contained page (no theme chrome) so it renders consistently.
		echo '<!DOCTYPE html><html><head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		printf( '<title>%s</title>', esc_html__( 'Authorize connection', 'gripmcp' ) );
		// Inline on purpose: this page's Content-Security-Policy allows inline
		// styles and nothing else, so a stylesheet URL would be blocked.
		\GripMCP\Transport\Page_Assets::inline_style(
			'gripmcp-consent',
			'body{font-family:-apple-system,Segoe UI,Roboto,sans-serif;background:#f0f0f1;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center}'
			. '.card{background:#fff;max-width:440px;width:92%;padding:32px;border-radius:12px;box-shadow:0 2px 20px rgba(0,0,0,.08)}'
			. 'h1{font-size:20px;margin:0 0 4px}p{color:#3c434a;line-height:1.5}'
			. '.who{background:#f6f7f7;border-radius:8px;padding:12px 16px;margin:20px 0}'
			. '.who strong{display:block}.muted{color:#787c82;font-size:13px}'
			. '.dest{margin:16px 0 0}.dest strong{font-family:ui-monospace,Consolas,monospace;word-break:break-all}'
			. '.row{display:flex;gap:12px;margin-top:24px}'
			. 'button{flex:1;padding:12px;border-radius:8px;border:1px solid #c3c4c7;font-size:15px;cursor:pointer}'
			. '.approve{background:#2271b1;border-color:#2271b1;color:#fff;font-weight:600}'
			. '.deny{background:#fff;color:#3c434a}'
			. '.off{background:#fcf9e8;border-left:4px solid #dba617;border-radius:4px;padding:10px 12px;font-size:14px}'
		);
		echo '</head><body><div class="card">';
		printf(
			'<h1>%s</h1>',
			esc_html__( 'Authorize connection', 'gripmcp' )
		);
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: client app name, 2: site name. */
					__( '%1$s wants to connect to %2$s and act on your behalf.', 'gripmcp' ),
					$cname,
					$site
				)
			)
		);
		echo '<div class="who">';
		printf( '<strong>%s</strong>', esc_html( $user->display_name ) );
		printf(
			'<span class="muted">%s</span>',
			esc_html(
				sprintf(
					/* translators: %s: user login. */
					__( 'Signed in as %s. The connection inherits exactly your capabilities.', 'gripmcp' ),
					$user->user_login
				)
			)
		);
		echo '</div>';

		// The app name is whatever the registering client chose, so it proves
		// nothing. Where the token is delivered is the one fact the person can
		// check: show that host, so a link that names "Claude" but returns to
		// someone else's server is visible before anyone clicks Approve.
		$dest_host = (string) wp_parse_url( (string) $params['redirect_uri'], PHP_URL_HOST );
		if ( '' !== $dest_host ) {
			printf(
				'<p class="dest">%s <strong>%s</strong></p><p class="muted">%s</p>',
				esc_html__( 'Approving sends access to:', 'gripmcp' ),
				esc_html( $dest_host ),
				esc_html__( 'Only approve if you started this connection yourself and recognise this address as your AI app.', 'gripmcp' )
			);
		}

		// Connecting works with the endpoint switched off, but every request the
		// app then makes is refused, which looks like a broken connection.
		if ( ! ( new \GripMCP\Settings() )->is_enabled() ) {
			printf(
				'<p class="off">%s</p>',
				esc_html__( 'GripMCP is switched off on this site. The app can connect, but it cannot do anything until the switch at the top of the GripMCP page in wp-admin is turned on.', 'gripmcp' )
			);
		}

		printf( '<form method="post" action="%s">', esc_url( Discovery::authorize_url() ) );
		foreach ( $params as $key => $value ) {
			printf(
				'<input type="hidden" name="%s" value="%s" />',
				esc_attr( $key ),
				esc_attr( $value )
			);
		}
		printf( '<input type="hidden" name="_wpnonce" value="%s" />', esc_attr( $nonce ) );
		echo '<div class="row">';
		printf( '<button class="deny" type="submit" name="decision" value="deny">%s</button>', esc_html__( 'Deny', 'gripmcp' ) );
		printf( '<button class="approve" type="submit" name="decision" value="approve">%s</button>', esc_html__( 'Approve', 'gripmcp' ) );
		echo '</div></form></div></body></html>';
		exit;
	}

	/**
	 * Redirect an error back to the client's redirect URI.
	 *
	 * @param array<string, string> $params      OAuth params.
	 * @param string                 $error       Error code.
	 * @param string                 $description Optional description.
	 */
	private function deny_redirect( array $params, string $error, string $description = '' ): void {
		$args = array( 'error' => $error );
		if ( '' !== $description ) {
			$args['error_description'] = $description;
		}
		if ( '' !== $params['state'] ) {
			$args['state'] = $params['state'];
		}
		Http::redirect( Http::build_redirect( $params['redirect_uri'], $args ) );
	}

	/**
	 * Render a terminal error page (used when we cannot trust the redirect URI).
	 *
	 * @param string $message Message.
	 */
	private function fail_page( string $message ): void {
		status_header( 400 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8" /><title>';
		echo esc_html__( 'Authorization error', 'gripmcp' );
		echo '</title></head><body style="font-family:sans-serif;max-width:420px;margin:80px auto;color:#3c434a">';
		printf( '<h1>%s</h1><p>%s</p>', esc_html__( 'Authorization error', 'gripmcp' ), esc_html( $message ) );
		echo '</body></html>';
		exit;
	}

	/**
	 * Read a request parameter (GET or POST).
	 *
	 * @param string $key Key.
	 */
	private function req( string $key ): string {
		// phpcs:disable WordPress.Security.NonceVerification -- these are the OAuth request itself, sent by the app; the consent POST is nonce-checked in process_decision().
		if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
			return '';
		}

		// The two URLs as esc_url_raw() leaves them; redirect_uri is then
		// matched exactly against the registered list. Everything else is
		// plain text: the ids and codes this site issued, and the app's
		// state and PKCE challenge, which use only letters, digits and -._~.
		if ( 'redirect_uri' === $key || 'resource' === $key ) {
			return trim( esc_url_raw( wp_unslash( $_REQUEST[ $key ] ) ) );
		}

		return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * Where the login screen sends the visitor back to: this endpoint's own
	 * address with the request's (already sanitized) parameters. The
	 * request's own address is not read.
	 *
	 * @param array<string, string> $params OAuth params.
	 */
	private function login_return_url( array $params ): string {
		$args = array_filter(
			$params,
			static function ( $value ): bool {
				return '' !== $value;
			}
		);

		// add_query_arg() does not encode values itself.
		return add_query_arg( array_map( 'rawurlencode', $args ), Discovery::authorize_url() );
	}
}
