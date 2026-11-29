<?php
/**
 * A short-lived, capability-scoped upload session.
 *
 * This is the heart of the in-chat upload flow. `wp_media_request_upload` mints
 * a session; the browser-facing Upload_Endpoint stages files into it after
 * proving it holds the session token; `wp_media_check_upload` reads its status;
 * `wp_media_finalize_upload` moves the staged files into the media library and
 * consumes it, as soon as the assistant learns they are there.
 *
 * The design keeps file bytes out of the chat entirely. The person uploads
 * straight to their own site over a normal browser connection; only a small
 * status record ever travels back through MCP. Nothing here writes to the media
 * library — that happens only in the finalize tool, as the authenticated MCP
 * user. Staged files live in a non-public, unguessable directory and expire.
 *
 * State is a single transient per session, so no schema or table is needed. A
 * session lapses TTL after its last staged file (MAX_LIFETIME at most), and the
 * folders of lapsed sessions are swept whenever a new session starts.
 *
 * Two parties may finalize a session: the assistant, and the upload panel when
 * the chat takes no message from it. finalize claims the session first (one
 * database row per session, so a second finalize running at the same moment
 * is refused), and a finalized session leaves a small record of what it added,
 * so a later finalize, check or status call answers "already added" instead of
 * "expired".
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Filesystem\Local_Fs;

defined( 'ABSPATH' ) || exit;

final class Upload_Session {

	/**
	 * Transient key prefix for a session record.
	 */
	private const PREFIX = 'gripmcp_upl_';

	/**
	 * How long a session stays valid after it starts, and after each file
	 * staged into it, in seconds: a person who uploads near the end of the
	 * window still has time to come back to the chat.
	 */
	public const TTL = 1800; // 30 minutes.

	/**
	 * The longest a session lives however often files arrive, in seconds.
	 */
	public const MAX_LIFETIME = 7200; // 2 hours.

	/**
	 * How long a lapsed session's folder is left before the sweep removes
	 * it, in seconds: room for a finalize that started just in time.
	 */
	private const SWEEP_MARGIN = 3600;

	/**
	 * Most files one session will accept.
	 */
	public const MAX_FILES = 10;

	/**
	 * Transient key prefix for what a finalized session added.
	 */
	private const DONE_PREFIX = 'gripmcp_upld_';

	/**
	 * Option name prefix of the claim a finalize holds while it adds files.
	 */
	private const CLAIM_PREFIX = 'gripmcp_upll_';

	/**
	 * Seconds after which a claim counts as left behind by a request that
	 * stopped (a fatal error, a timeout) and may be taken over. Adding ten
	 * large images, sizes and all, stays well inside it.
	 */
	private const CLAIM_STALE = 600;

	/**
	 * Directory under uploads that holds every session's staging folder.
	 */
	private const STAGING_DIRNAME = 'gripmcp-staging';

	/**
	 * Create a session for a user and return the parts the caller needs.
	 *
	 * @param int                  $user_id Owner (the authenticated MCP user).
	 * @param array<string, mixed> $opts    post_id, insert, featured.
	 * @return array{upload_id:string, token:string, expires:int}
	 */
	public static function create( int $user_id, array $opts ): array {
		// What abandoned sessions left behind goes first.
		self::sweep();

		$upload_id = 'upl_' . bin2hex( random_bytes( 9 ) );
		$token     = bin2hex( random_bytes( 32 ) ); // 256 bits.
		$dir_slug  = bin2hex( random_bytes( 16 ) );

		$session = array(
			'user_id'    => $user_id,
			'post_id'    => isset( $opts['post_id'] ) ? (int) $opts['post_id'] : 0,
			'insert'     => ! empty( $opts['insert'] ),
			'featured'   => ! empty( $opts['featured'] ),
			// Only the hash is stored, so a leaked transient does not leak a
			// usable token.
			'token_hash' => hash( 'sha256', $token ),
			'dir_slug'   => $dir_slug,
			'created'    => time(),
			'last'       => time(),
			'files'      => array(),
		);

		set_transient( self::PREFIX . $upload_id, $session, self::TTL );

		return array(
			'upload_id' => $upload_id,
			'token'     => $token,
			'expires'   => time() + self::TTL,
		);
	}

	/**
	 * When a session lapses: TTL after its last staged file (or its start),
	 * and never later than MAX_LIFETIME after its start.
	 *
	 * @param array<string, mixed> $session Session data.
	 */
	public static function expires_at( array $session ): int {
		$created = isset( $session['created'] ) ? (int) $session['created'] : time();
		$last    = isset( $session['last'] ) ? max( $created, (int) $session['last'] ) : $created;

		return min( $last + self::TTL, $created + self::MAX_LIFETIME );
	}

	/**
	 * Load a session by id, or null if unknown/expired/malformed.
	 *
	 * @param string $upload_id Session id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $upload_id ): ?array {
		if ( ! self::is_valid_id( $upload_id ) ) {
			return null;
		}

		$session = get_transient( self::PREFIX . $upload_id );

		return is_array( $session ) ? $session : null;
	}

	/**
	 * Load a session only if the supplied token matches it.
	 *
	 * @param string $upload_id Session id.
	 * @param string $token     Bearer token from the browser.
	 * @return array<string, mixed>|null
	 */
	public static function verify( string $upload_id, string $token ): ?array {
		$session = self::get( $upload_id );

		if ( null === $session || empty( $session['token_hash'] ) || '' === $token ) {
			return null;
		}

		$presented = hash( 'sha256', $token );

		return hash_equals( (string) $session['token_hash'], $presented ) ? $session : null;
	}

	/**
	 * Persist changes to a session, keeping it until expires_at(): a staged
	 * file extends it, but never past MAX_LIFETIME, so activity cannot let a
	 * session live forever.
	 *
	 * @param string               $upload_id Session id.
	 * @param array<string, mixed> $session   Session data.
	 */
	public static function save( string $upload_id, array $session ): void {
		$remaining = self::expires_at( $session ) - time();

		if ( $remaining < 1 ) {
			return; // Already past its window; let it lapse.
		}

		set_transient( self::PREFIX . $upload_id, $session, $remaining );
	}

	/**
	 * The absolute path of a session's staging directory.
	 *
	 * @param array<string, mixed> $session Session data.
	 */
	public static function dir( array $session ): string {
		$base = self::staging_basedir();
		$slug = isset( $session['dir_slug'] ) ? (string) $session['dir_slug'] : '';

		return ( '' !== $slug ) ? $base . '/' . $slug : '';
	}

	/**
	 * Create (and harden) a session's staging directory, returning its path.
	 *
	 * @param array<string, mixed> $session Session data.
	 * @return string|null Absolute directory path, or null on failure.
	 */
	public static function ensure_dir( array $session ): ?string {
		self::harden_basedir();

		$dir = self::dir( $session );
		if ( '' === $dir ) {
			return null;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		// A second guard file inside the per-session folder, in case the base
		// hardening is ignored (e.g. nginx does not read .htaccess).
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return $dir;
	}

	/**
	 * Record a staged file against a session and save it.
	 *
	 * @param string               $upload_id Session id.
	 * @param array<string, mixed> $session   Current session data.
	 * @param array<string, mixed> $entry     name, stored, size, type, staged_at.
	 * @return array<string, mixed> The updated session.
	 */
	public static function record_file( string $upload_id, array $session, array $entry ): array {
		if ( ! isset( $session['files'] ) || ! is_array( $session['files'] ) ) {
			$session['files'] = array();
		}

		$session['files'][] = $entry;
		$session['last']    = time();
		self::save( $upload_id, $session );

		return $session;
	}

	/**
	 * Mark that the upload page finished sending a batch: the files staged
	 * now are all the person sent so far. The panel waits for this before it
	 * gets the images added, so a slow file still on its way is not left out.
	 * A file staged later unsettles it again.
	 *
	 * @param string               $upload_id Session id.
	 * @param array<string, mixed> $session   Current session data.
	 * @return array<string, mixed> The updated session.
	 */
	public static function settle( string $upload_id, array $session ): array {
		$session['settled'] = count( (array) ( $session['files'] ?? array() ) );
		self::save( $upload_id, $session );

		return $session;
	}

	/**
	 * Whether every staged file is part of a batch the page finished sending.
	 *
	 * @param array<string, mixed> $session Session data.
	 */
	public static function is_settled( array $session ): bool {
		$count = count( (array) ( $session['files'] ?? array() ) );

		return $count > 0 && isset( $session['settled'] ) && (int) $session['settled'] === $count;
	}

	/**
	 * Delete a session and remove any files still staged for it.
	 *
	 * @param string               $upload_id Session id.
	 * @param array<string, mixed> $session   Session data (for the directory).
	 */
	public static function consume( string $upload_id, array $session ): void {
		self::purge_dir( self::dir( $session ) );
		delete_transient( self::PREFIX . $upload_id );
	}

	/**
	 * Remember what finalizing a session added, then remove the session and
	 * anything still staged for it. The record keeps no file names or
	 * contents: the owner, the token hash (so the browser's status check can
	 * still answer), the attachment ids and where they were placed. It lasts
	 * MAX_LIFETIME.
	 *
	 * @param string               $upload_id Session id.
	 * @param array<string, mixed> $session   Session data.
	 * @param array<string, mixed> $outcome   added (attachment ids), post_id, placed.
	 */
	public static function finish( string $upload_id, array $session, array $outcome ): void {
		set_transient(
			self::DONE_PREFIX . $upload_id,
			array(
				'user_id'    => (int) ( $session['user_id'] ?? 0 ),
				'token_hash' => (string) ( $session['token_hash'] ?? '' ),
				'added'      => array_values( array_map( 'intval', (array) ( $outcome['added'] ?? array() ) ) ),
				'post_id'    => max( 0, (int) ( $outcome['post_id'] ?? 0 ) ),
				'placed'     => ! empty( $outcome['placed'] ),
				'finished'   => time(),
			),
			self::MAX_LIFETIME
		);

		self::consume( $upload_id, $session );
	}

	/**
	 * What a finalized session added, or null when it was never finalized
	 * (or that was longer ago than MAX_LIFETIME).
	 *
	 * @param string $upload_id Session id.
	 * @return array<string, mixed>|null
	 */
	public static function finished( string $upload_id ): ?array {
		if ( ! self::is_valid_id( $upload_id ) ) {
			return null;
		}

		$done = get_transient( self::DONE_PREFIX . $upload_id );

		return is_array( $done ) ? $done : null;
	}

	/**
	 * The finalized record, only if the supplied token is the session's.
	 *
	 * @param string $upload_id Session id.
	 * @param string $token     Token from the browser.
	 * @return array<string, mixed>|null
	 */
	public static function verify_finished( string $upload_id, string $token ): ?array {
		$done = self::finished( $upload_id );

		if ( null === $done || empty( $done['token_hash'] ) || '' === $token ) {
			return null;
		}

		return hash_equals( (string) $done['token_hash'], hash( 'sha256', $token ) ) ? $done : null;
	}

	/**
	 * Claim a session for one finalize. The first request to insert the
	 * claim row wins: the database refuses a second row with the same name,
	 * whatever any cache holds (the lock WordPress's own upgrader takes), so
	 * the panel and the assistant finalizing at the same moment cannot both
	 * add the same files. A claim older than CLAIM_STALE was left by a
	 * request that stopped, and is taken over.
	 *
	 * @param string $upload_id Session id.
	 */
	public static function claim( string $upload_id ): bool {
		global $wpdb;

		if ( ! self::is_valid_id( $upload_id ) ) {
			return false;
		}

		$name = self::CLAIM_PREFIX . $upload_id;

		for ( $try = 0; $try < 2; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$name,
					(string) time()
				)
			);

			if ( 1 === (int) $inserted ) {
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$since = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			if ( '' !== $since && (int) $since > time() - self::CLAIM_STALE ) {
				return false;
			}

			// Only the stale row read above: a fresh claim taken meanwhile stays.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $since ) );
		}

		return false;
	}

	/**
	 * Give up a session's claim.
	 *
	 * @param string $upload_id Session id.
	 */
	public static function release( string $upload_id ): void {
		global $wpdb;

		if ( ! self::is_valid_id( $upload_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::CLAIM_PREFIX . $upload_id ) );
	}

	/**
	 * Remove the staging folders of sessions that have lapsed: a session that
	 * was never finalized (the chat moved on, the link ran out) leaves its
	 * folder behind, and its record expires without it.
	 *
	 * A folder changes only while its session is open (each staged file
	 * lands in it), and a session lapses at most TTL after its last file, so
	 * a folder unchanged for TTL plus a margin belongs to a session that has
	 * ended. Only session folders (32 hex characters) are touched; the guard
	 * files beside them stay.
	 */
	public static function sweep(): void {
		$base = self::staging_basedir();

		if ( '' === $base || ! is_dir( $base ) ) {
			return;
		}

		$names = scandir( $base );
		$limit = time() - self::TTL - self::SWEEP_MARGIN;

		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$dir = $base . '/' . $name;

			if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', (string) $name ) || is_link( $dir ) || ! is_dir( $dir ) ) {
				continue;
			}

			$changed = filemtime( $dir );
			if ( false !== $changed && $changed < $limit ) {
				self::purge_dir( $dir );
			}
		}
	}

	/**
	 * Whether an id looks like one we minted (cheap sanity check before any I/O).
	 *
	 * @param string $upload_id Candidate id.
	 */
	public static function is_valid_id( string $upload_id ): bool {
		return (bool) preg_match( '/^upl_[a-f0-9]{18}$/', $upload_id );
	}

	/**
	 * The directory under uploads holding every session's staging folder.
	 */
	public static function staging_basedir(): string {
		$uploads = wp_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';

		return ( '' !== $base ) ? $base . '/' . self::STAGING_DIRNAME : '';
	}

	/**
	 * Drop deny rules at the staging base so raw staged files are never served,
	 * on Apache/LiteSpeed (.htaccess) and IIS (web.config) alike. On nginx these
	 * are ignored, but the folder names are unguessable and files expire quickly.
	 */
	private static function harden_basedir(): void {
		$base = self::staging_basedir();
		if ( '' === $base ) {
			return;
		}

		if ( ! wp_mkdir_p( $base ) ) {
			return;
		}

		$guards = array(
			'index.php'  => "<?php // Silence is golden.\n",
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n",
		);

		foreach ( $guards as $name => $contents ) {
			$path = $base . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Remove a session's staging directory and its contents, best-effort.
	 *
	 * @param string $dir Absolute directory path.
	 */
	private static function purge_dir( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		// Confine deletion to within the staging base — never follow a path that
		// resolves elsewhere.
		// Strictly inside it: "staging-old" is not inside "staging".
		$base = self::staging_basedir();
		$real = realpath( $dir );
		$root = '' === $base ? false : realpath( $base );
		if ( false === $real || false === $root || 0 !== strpos( trailingslashit( wp_normalize_path( $real ) ), trailingslashit( wp_normalize_path( $root ) ) ) || wp_normalize_path( $real ) === wp_normalize_path( $root ) ) {
			return;
		}

		// Everything in it, its guard file and any hidden file included, then
		// the folder, through WordPress's filesystem class. Links are removed
		// as links and never followed. A folder that cannot be read is left
		// for the next sweep.
		try {
			Local_Fs::remove_tree( $real );
		} catch ( \UnexpectedValueException $e ) {
			return;
		}
	}
}
