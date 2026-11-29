<?php
/**
 * Browser-facing endpoint for the in-chat image upload.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Transport;

use GripMCP\Settings;
use GripMCP\Filesystem\Local_Fs;
use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Support\Client_Address;
use GripMCP\Tools\Media\Media_Guard;
use GripMCP\Tools\Media\Upload_Session;

defined( 'ABSPATH' ) || exit;

/**
 * wp_media_request_upload hands the person a link to a page served here. They
 * open it in a normal browser (not the sandboxed chat iframe), pick image files,
 * and those files POST straight back here into a staging area. Only later, once
 * the assistant hears the upload is done (the chat panel tells it, after
 * checking the status route here when the person used the page), does
 * wp_media_finalize_upload move them into the media library.
 *
 * The routes ride admin-post.php, which is reachable without pretty permalinks
 * and without the visitor being logged in. That last point is the whole design:
 * the person in the chat is not a WordPress user. Authority comes instead from a
 * high-entropy session token (minted only by an authenticated MCP user who holds
 * upload_files) that the page carries in its URL fragment and sends back in the
 * form body. This handler therefore:
 *
 *   - never writes to the media library (only to the non-public staging dir),
 *   - never runs as a WordPress user,
 *   - validates every file through Media_Guard before it touches disk,
 *   - and is rate limited per IP.
 *
 * The staging and status routes also answer cross-origin requests, because the
 * same upload can be driven from the inline chat panel, which runs in a
 * sandboxed iframe on the host's origin. That costs nothing: the routes carry
 * no ambient authority. They send `Access-Control-Allow-Origin: *` and never
 * `Access-Control-Allow-Credentials`, so a browser attaches no cookies; the
 * session token alone is the key, and whoever held it could post from anywhere
 * regardless of CORS. CORS only lets the panel read the JSON reply.
 *
 * The panel's requests must stay "simple" (form fields, no custom header), so
 * the browser sends them without first asking permission with OPTIONS:
 * admin-post.php answers that preflight itself, before any admin_post_ hook,
 * with a 403 for every origin but the site's own (core's
 * send_origin_headers()), so a request needing one never reaches this class.
 */
final class Upload_Endpoint {

	/**
	 * admin-post action that serves the uploader page.
	 */
	private const ACTION_PAGE = 'gripmcp_upload_page';

	/**
	 * admin-post action that receives a staged file.
	 */
	private const ACTION_FILE = 'gripmcp_upload_file';

	/**
	 * admin-post action that tells the chat panel how many files a session
	 * holds, so it can tell the assistant when the person used the page.
	 */
	private const ACTION_STATUS = 'gripmcp_upload_status';

	/**
	 * Per-IP ceiling for status checks within RATE_WINDOW: a panel checks
	 * every few seconds while the person is on the page.
	 */
	private const STATUS_LIMIT = 240;

	/**
	 * Form field the page and the panel send the session token in.
	 */
	private const TOKEN_FIELD = 't';

	/**
	 * Header a page opened before the token moved into the form sends it in.
	 * Only a same-site page can use it: from another origin it needs the
	 * preflight admin-post.php refuses.
	 */
	private const TOKEN_HEADER = 'HTTP_X_MCP_UPLOAD_TOKEN';

	/**
	 * Per-IP POST ceiling within the window below.
	 */
	private const RATE_LIMIT = 60;

	/**
	 * Rate-limit window, seconds.
	 */
	private const RATE_WINDOW = 300;

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * The URL of the uploader page for a session. The token rides in the URL
	 * fragment, which browsers never send to the server (so it stays out of
	 * access logs) — the page reads it client-side and sends it as a header.
	 *
	 * @param string $upload_id Session id.
	 * @param string $token     Session token.
	 */
	public static function page_url( string $upload_id, string $token ): string {
		$url = add_query_arg(
			array(
				'action'       => self::ACTION_PAGE,
				'u'      => $upload_id,
			),
			admin_url( 'admin-post.php' )
		);

		return $url . '#' . $token;
	}

	/**
	 * The URL the staging POST goes to. The inline chat panel uploads straight
	 * here, so it needs the address without the page around it.
	 */
	public static function post_url(): string {
		return add_query_arg(
			array( 'action' => self::ACTION_FILE ),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The URL the chat panel checks a session's progress at, by POST with the
	 * session id ("u") and token ("t") as form fields.
	 */
	public static function status_url(): string {
		return add_query_arg(
			array( 'action' => self::ACTION_STATUS ),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Attach the admin-post handlers, for logged-out and logged-in visitors alike.
	 */
	public function register(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION_PAGE, array( $this, 'serve_page' ) );
		add_action( 'admin_post_' . self::ACTION_PAGE, array( $this, 'serve_page' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_FILE, array( $this, 'handle_file' ) );
		add_action( 'admin_post_' . self::ACTION_FILE, array( $this, 'handle_file' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_STATUS, array( $this, 'handle_status' ) );
		add_action( 'admin_post_' . self::ACTION_STATUS, array( $this, 'handle_status' ) );
	}

	/**
	 * How many files a session holds, for the chat panel. The same token as
	 * an upload is the only key, and the answer is a count and the seconds
	 * left, or that the images were already added: no names, no files.
	 * Responds JSON and exits.
	 */
	public function handle_status(): void {
		nocache_headers();
		$this->send_cors_headers();

		if ( ! $this->feature_available() ) {
			wp_send_json_error( array( 'message' => __( 'Uploads are turned off.', 'gripmcp' ) ), 403 );
		}

		if ( ! $this->https_ok() ) {
			wp_send_json_error( array( 'message' => __( 'A secure (HTTPS) connection is required to upload.', 'gripmcp' ) ), 403 );
		}

		if ( ! $this->within_rate_limit( 'gripmcp_uplst_', self::STATUS_LIMIT ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many checks from this address. Try again shortly.', 'gripmcp' ) ), 429 );
		}

		// Both in the form body: nothing about the session is in the address.
		$upload_id = self::posted( 'u' );
		$token     = self::token();
		$session   = Upload_Session::verify( $upload_id, $token );

		// The upload page says it finished sending a batch.
		if ( null !== $session && '1' === self::posted( 'settled' ) ) {
			$session = Upload_Session::settle( $upload_id, $session );
		}

		if ( null === $session ) {
			// Added to the library already (by the assistant, or the panel).
			$done = Upload_Session::verify_finished( $upload_id, $token );
			if ( null !== $done ) {
				wp_send_json_success(
					array(
						'staged' => 0,
						'done'   => true,
						'added'  => count( (array) ( $done['added'] ?? array() ) ),
					)
				);
			}

			// Expired or never valid: the panel stops checking.
			wp_send_json_error( array( 'message' => __( 'This upload link is invalid or has expired.', 'gripmcp' ) ), 410 );
		}

		wp_send_json_success(
			array(
				'staged'     => count( (array) ( $session['files'] ?? array() ) ),
				'settled'    => Upload_Session::is_settled( $session ),
				'expires_in' => max( 0, Upload_Session::expires_at( $session ) - time() ),
			)
		);
	}

	/**
	 * A form field the browser posted, as plain text ('' when absent).
	 *
	 * @param string $field Field name.
	 */
	private static function posted( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the session token is the capability: the person uploading need not be a WordPress user.
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
	}

	/**
	 * The session token: from the form body, or the header a page opened
	 * before the token moved into the form sends.
	 */
	private static function token(): string {
		$token = self::posted( self::TOKEN_FIELD );

		if ( '' === $token && isset( $_SERVER[ self::TOKEN_HEADER ] ) ) {
			$token = sanitize_text_field( wp_unslash( $_SERVER[ self::TOKEN_HEADER ] ) );
		}

		return $token;
	}

	/**
	 * Whether the upload feature is switched on and reachable at all.
	 */
	private function feature_available(): bool {
		return $this->settings->is_enabled()
			&& $this->settings->is_group_enabled( 'media' )
			&& Ui_Widgets::enabled();
	}

	/**
	 * Serve the uploader HTML page.
	 */
	public function serve_page(): void {
		nocache_headers();

		if ( ! $this->feature_available() ) {
			$this->page_shell(
				__( 'Uploads are turned off', 'gripmcp' ),
				__( 'The in-chat image upload feature is not enabled on this site.', 'gripmcp' )
			);
		}

		$upload_id = isset( $_GET['u'] ) ? sanitize_text_field( wp_unslash( $_GET['u'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- capability is the fragment token, checked on POST.

		if ( ! Upload_Session::is_valid_id( $upload_id ) || null === Upload_Session::get( $upload_id ) ) {
			$this->page_shell(
				__( 'Link expired', 'gripmcp' ),
				__( 'This upload link has expired or is invalid. Ask your assistant to start a new upload.', 'gripmcp' )
			);
		}

		$config = array(
			'uploadId'     => $upload_id,
			'actionUrl'    => admin_url( 'admin-post.php' ),
			'action'       => self::ACTION_FILE,
			// Where the page says it finished sending a batch.
			'statusAction' => self::ACTION_STATUS,
			'maxBytes'     => Media_Guard::max_upload_bytes(),
			'maxFiles'     => Upload_Session::MAX_FILES,
			'siteName'     => get_bloginfo( 'name' ),
			'logoUrl'      => GRIPMCP_URL . 'assets/img/gripmcp-lockup.svg',
			// The page follows the visitor's system theme, and the standard
			// lockup's wordmark is near-black — unreadable on the dark card.
			'logoDarkUrl'  => GRIPMCP_URL . 'assets/img/gripmcp-lockup-dark.svg',
		);

		$this->render_uploader( $config );
	}

	/**
	 * Receive one staged file. Responds JSON and exits.
	 */
	public function handle_file(): void {
		nocache_headers();
		$this->send_cors_headers();

		if ( ! $this->feature_available() ) {
			wp_send_json_error( array( 'message' => __( 'Uploads are turned off.', 'gripmcp' ) ), 403 );
		}

		if ( ! $this->https_ok() ) {
			wp_send_json_error( array( 'message' => __( 'A secure (HTTPS) connection is required to upload.', 'gripmcp' ) ), 403 );
		}

		if ( ! $this->within_rate_limit() ) {
			wp_send_json_error( array( 'message' => __( 'Too many uploads from this address. Try again shortly.', 'gripmcp' ) ), 429 );
		}

		$upload_id = self::posted( 'u' );
		$session   = Upload_Session::verify( $upload_id, self::token() );

		if ( null === $session ) {
			wp_send_json_error( array( 'message' => __( 'This upload link is invalid or has expired.', 'gripmcp' ) ), 403 );
		}

		if ( count( (array) ( $session['files'] ?? array() ) ) >= Upload_Session::MAX_FILES ) {
			wp_send_json_error( array( 'message' => __( 'This upload already has the maximum number of files.', 'gripmcp' ) ), 409 );
		}

		// No nonce here by design: the person uploading need not be a WordPress
		// user. The single-use session token checked above is the credential.
		// phpcs:disable WordPress.Security.NonceVerification.Missing

		// Exactly one real uploaded file, please.
		if ( ! isset( $_FILES['file'] ) || ! is_array( $_FILES['file'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file was received.', 'gripmcp' ) ), 400 );
		}

		$error = isset( $_FILES['file']['error'] ) ? (int) $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error ) {
			wp_send_json_error( array( 'message' => __( 'The file did not upload correctly. It may be larger than the server allows.', 'gripmcp' ) ), 400 );
		}

		// The temp path PHP itself chose (the sender never sets it), as core's
		// wp_handle_upload() reads it; is_uploaded_file() checks it next.
		$tmp = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP's own temp path, verified with is_uploaded_file() below.
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( array( 'message' => __( 'The upload could not be verified.', 'gripmcp' ) ), 400 );
		}

		// The sender's name for the file, as plain text for the
		// disguised-extension check below (which needs its dots), then passed
		// through sanitize_file_name() before it is used.
		$original = isset( $_FILES['file']['name'] ) && is_string( $_FILES['file']['name'] ) ? sanitize_text_field( wp_unslash( $_FILES['file']['name'] ) ) : '';

		// Same filename rules as every other MCP upload: refuse executable or
		// scriptable names, including disguised double extensions.
		$name_error = Media_Guard::filename_error( $original );

		// The name the file is recorded under, and added to the library as,
		// is the cleaned one. It is worked out here and held to the same
		// rules itself, so the name that was checked is the name that is kept.
		$clean_name = sanitize_file_name( $original );

		if ( null === $name_error ) {
			$name_error = Media_Guard::filename_error( $clean_name );
		}

		if ( null !== $name_error ) {
			wp_send_json_error( array( 'message' => $name_error ), 415 );
		}

		$size = isset( $_FILES['file']['size'] ) ? absint( $_FILES['file']['size'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$max = Media_Guard::max_upload_bytes();
		if ( $size <= 0 || $size > $max ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: maximum size. */
						__( 'That file is over this site\'s %s upload limit.', 'gripmcp' ),
						size_format( $max )
					),
				),
				413
			);
		}

		// This browser path is only for images: sniff the real content and
		// refuse anything that is not an image, whatever the name says.
		$mime = $this->sniff_image_mime( $tmp );
		if ( null === $mime ) {
			wp_send_json_error( array( 'message' => __( 'Only image files can be uploaded here.', 'gripmcp' ) ), 415 );
		}

		$dir = Upload_Session::ensure_dir( $session );
		if ( null === $dir ) {
			wp_send_json_error( array( 'message' => __( 'The site could not prepare a place to store the upload.', 'gripmcp' ) ), 500 );
		}

		$stored = bin2hex( random_bytes( 8 ) ) . '.upload';
		$dest   = $dir . '/' . $stored;

		// $tmp was verified with is_uploaded_file() above.
		if ( ! Local_Fs::get()->move( $tmp, $dest ) ) {
			wp_send_json_error( array( 'message' => __( 'The upload could not be saved.', 'gripmcp' ) ), 500 );
		}

		// Re-read the session immediately before recording, to fold in any file
		// staged by a parallel request rather than overwriting it.
		$fresh = Upload_Session::get( $upload_id );
		if ( null === $fresh ) {
			wp_delete_file( $dest );
			wp_send_json_error( array( 'message' => __( 'This upload link expired while saving.', 'gripmcp' ) ), 410 );
		}

		Upload_Session::record_file(
			$upload_id,
			$fresh,
			array(
				'name'      => $clean_name,
				'stored'    => $stored,
				'size'      => $size,
				'type'      => $mime,
				'staged_at' => time(),
			)
		);

		wp_send_json_success(
			array(
				'name' => $clean_name,
				'size' => $size,
			)
		);
	}

	/**
	 * Let the chat host's sandboxed panel, on another origin, read the reply.
	 *
	 * Credentials are deliberately not allowed, so no cookie or auth header is
	 * ever attached by the browser and these routes stay exactly as powerful
	 * as the session token makes them: no more. No preflight headers: the
	 * panel's requests are simple ones, and admin-post.php answers any
	 * preflight itself before this class runs (see the class docblock).
	 */
	private function send_cors_headers(): void {
		header( 'Access-Control-Allow-Origin: *' );
	}

	/**
	 * Return the sniffed MIME type when a file is genuinely an image, else null.
	 *
	 * @param string $path File path.
	 */
	private function sniff_image_mime( string $path ): ?string {
		// Media_Guard::is_picture() and not "any image/ type": formats that
		// are text underneath (XBM, SVG) can be written to double as a page
		// of HTML, so only binary picture formats count here.
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_array( $info ) && ! empty( $info['mime'] ) ) {
			// What these bytes are is settled: a text-based image is refused
			// here, and not passed on for a second opinion below.
			return Media_Guard::is_picture( (string) $info['mime'] ) ? (string) $info['mime'] : null;
		}

		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$mime = (string) finfo_file( $finfo, $path );
				// PHP 8.1 frees the object itself, and 8.5 deprecates closing it.
				if ( PHP_VERSION_ID < 80100 ) {
					finfo_close( $finfo );
				}
				if ( Media_Guard::is_picture( $mime ) ) {
					return $mime;
				}
			}
		}

		return null;
	}

	/**
	 * Fixed-window per-IP rate limit: the staging POST by default, status
	 * checks in a bucket of their own.
	 *
	 * @param string $prefix Transient prefix of the bucket.
	 * @param int    $limit  Requests allowed per window.
	 */
	private function within_rate_limit( string $prefix = 'gripmcp_uplrl_', int $limit = self::RATE_LIMIT ): bool {
		// An IPv6 client counts by its /64, which it can pick addresses from.
		$ip  = Client_Address::bucket();
		$key = $prefix . md5( '' !== $ip ? $ip : 'unknown' );

		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}

	/**
	 * Whether the request satisfies the HTTPS policy. Mirrors the transport's
	 * intent: only enforced when the site itself is served over HTTPS, so a
	 * plain-HTTP dev site is not locked out.
	 */
	private function https_ok(): bool {
		if ( ! $this->settings->get( 'require_https', true ) ) {
			return true;
		}

		if ( is_ssl() ) {
			return true;
		}

		if ( 'https' !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ) ) {
			return true; // Site is not HTTPS; nothing to enforce.
		}

		$forwarded = array(
			'HTTP_X_FORWARDED_PROTO'  => 'https',
			'HTTP_X_FORWARDED_SSL'    => 'on',
			'HTTP_X_FORWARDED_SCHEME' => 'https',
			'HTTP_FRONT_END_HTTPS'    => 'on',
			'HTTP_X_URL_SCHEME'       => 'https',
		);

		foreach ( $forwarded as $key => $expected ) {
			if ( ! isset( $_SERVER[ $key ] ) ) {
				continue;
			}
			// The last entry is the one the proxy nearest this server added.
			$hops  = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
			$value = strtolower( trim( (string) end( $hops ) ) );
			if ( $value === $expected ) {
				return true;
			}
		}

		if ( isset( $_SERVER['HTTP_CF_VISITOR'] ) ) {
			$visitor = json_decode( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ) ), true );
			if ( is_array( $visitor ) && 'https' === strtolower( (string) ( $visitor['scheme'] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Emit a minimal standalone HTML page and exit. Used for the off/expired
	 * states so the person sees a clear message rather than a bare admin error.
	 *
	 * @param string $title   Title, plain text.
	 * @param string $message Message, plain text.
	 */
	private function page_shell( string $title, string $message ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );

		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow">';
		echo '<title>' . esc_html( $title ) . '</title>';
		Page_Assets::style( 'gripmcp-page-shell', 'page-shell.css' );
		echo '</head><body><div class="b"><img src="' . esc_url( GRIPMCP_URL . 'assets/img/gripmcp-lockup.svg' ) . '" alt=""><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p></div></body></html>';
		exit;
	}

	/**
	 * Render the interactive uploader page and exit.
	 *
	 * @param array<string, mixed> $config Page config.
	 */
	private function render_uploader( array $config ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );

		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow">';
		echo '<title>' . esc_html__( 'Upload images', 'gripmcp' ) . '</title>';
		Page_Assets::style( 'gripmcp-upload-page', 'upload-page.css' );
		echo '</head><body>';
		$this->print_uploader();
		// Dynamic values go through JSON into a global the static script reads, so
		// nothing user- or site-derived is interpolated into markup or JS by hand.
		Page_Assets::script( 'gripmcp-upload-page', 'upload-page.js', 'GRIPMCP_UPLOAD', array_merge( $config, array( 'i18n' => $this->uploader_strings() ) ) );
		echo '</body></html>';
		exit;
	}

	/**
	 * Print the markup for the uploader, in the site's language. Its
	 * stylesheet and script live in assets/; everything variable arrives via
	 * window.GRIPMCP_UPLOAD and the URL fragment.
	 */
	private function print_uploader(): void {
		echo '<div class="wrap"><div class="card"><div class="top"><span class="brand">'
			. '<img class="light" id="logo" src="" alt="GripMCP"><img class="dark" id="logoDark" src="" alt="GripMCP">'
			. '</span><div class="site" id="site"></div></div>'
			. '<h1>' . esc_html__( 'Add images to your media library', 'gripmcp' ) . '</h1>'
			. '<p class="sub">' . esc_html__( 'Pick images from this device. Your assistant adds them to your media library once they are uploaded — nothing is added before that.', 'gripmcp' ) . '</p>'
			. '<label class="drop" id="drop">'
			. '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"></path><path d="m7 9 5-5 5 5"></path><path d="M4 16v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"></path></svg>'
			/* translators: the <b> part is the button-like link that opens the file picker. */
			. '<span class="lead">' . wp_kses( __( '<b>Choose images</b> or drop them here', 'gripmcp' ), array( 'b' => array() ) ) . '</span>'
			. '<span class="limits" id="limits"></span><input type="file" id="input" accept="image/*" multiple></label>'
			. '<ul class="list" id="list"></ul>'
			. '<button class="btn" id="send" disabled>' . esc_html__( 'Upload', 'gripmcp' ) . '</button>'
			. '<div class="note" id="note" hidden></div>'
			. '<p class="foot">' . esc_html__( 'You can close this page once your images are uploaded.', 'gripmcp' ) . '</p>'
			. '</div></div>';
	}

	/**
	 * The uploader script's words, in the site's language. The page is not
	 * a wp-admin screen, so script translations are not loaded for it.
	 * "%s" and "%d" are filled in by the script, in order; "%1$d" and
	 * "%2$d" by position.
	 *
	 * @return array<string, string>
	 */
	private function uploader_strings(): array {
		return array(
			'imagesOnly'   => __( 'Images only', 'gripmcp' ),
			/* translators: %s: size, e.g. "8.0 MB". */
			'upToEach'     => __( 'up to %s each', 'gripmcp' ),
			/* translators: %d: number of files. */
			'upToFiles'    => __( 'up to %d files', 'gripmcp' ),
			/* translators: %d: number of images. */
			'tooMany'      => __( 'Only %d images can go in one upload.', 'gripmcp' ),
			/* translators: %s: size, e.g. "8.0 MB". */
			'overLimit'    => __( 'Over the %s limit', 'gripmcp' ),
			'uploaded'     => __( 'Uploaded', 'gripmcp' ),
			'uploading'    => __( 'Uploading…', 'gripmcp' ),
			'failed'       => __( 'Failed', 'gripmcp' ),
			/* translators: %s: file name. */
			'remove'       => __( 'Remove %s', 'gripmcp' ),
			'upload'       => __( 'Upload', 'gripmcp' ),
			/* translators: %d: number of images, 2 or more. */
			'uploadMany'   => __( 'Upload %d images', 'gripmcp' ),
			'uploadFailed' => __( 'Upload failed', 'gripmcp' ),
			'network'      => __( 'Network error — check your connection and try again.', 'gripmcp' ),
			'noToken'      => __( 'This link is missing its security token. Ask your assistant for a fresh upload link.', 'gripmcp' ),
			'expired'      => __( 'This upload link is no longer valid, so no more images can be added here. Ask your assistant for a new upload link if you need one.', 'gripmcp' ),
			/* translators: %s: why, e.g. "Over the 8.0 MB limit". */
			'oneFailed'    => __( 'The image was not uploaded: %s.', 'gripmcp' ),
			/* translators: %s: why, e.g. "Over the 8.0 MB limit". */
			'allFailed'    => __( 'None of the images were uploaded: %s.', 'gripmcp' ),
			/* translators: 1: images that failed, 2: images sent. */
			'someFailed'   => __( '%1$d of %2$d images were not uploaded (see the list).', 'gripmcp' ),
			'restOne'      => __( '1 image is uploaded. Your assistant adds it to your library: if its chat panel does not tell it, go back and say you are done.', 'gripmcp' ),
			/* translators: %d: number of images, 2 or more. */
			'restMany'     => __( '%d images are uploaded. Your assistant adds them to your library: if its chat panel does not tell it, go back and say you are done.', 'gripmcp' ),
			'doneOne'      => __( '1 image uploaded. Your assistant adds it to your library: if its chat panel does not tell it, go back and say you are done.', 'gripmcp' ),
			/* translators: %d: number of images, 2 or more. */
			'doneMany'     => __( '%d images uploaded. Your assistant adds them to your library: if its chat panel does not tell it, go back and say you are done.', 'gripmcp' ),
			/* translators: %s: comma-separated file names. */
			'skipped'      => __( 'Not added: %s (only image files can be uploaded here).', 'gripmcp' ),
		);
	}
}
