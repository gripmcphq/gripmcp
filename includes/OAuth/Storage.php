<?php
/**
 * OAuth persistence: dynamically-registered clients, plus authorization codes,
 * access tokens, and refresh tokens.
 *
 * Secrets and tokens are never stored in the clear — only SHA-256 hashes are
 * persisted and compared in constant time. Codes and tokens are opaque, high
 * entropy strings.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class Storage {

	public const DB_VERSION = '5';

	private const DB_VERSION_OPTION = 'gripmcp_oauth_db_version';

	public const CODE_TTL    = 300;         // 5 minutes.
	public const ACCESS_TTL  = 28800;       // 8 hours.
	public const REFRESH_TTL = 2592000;     // 30 days.

	/**
	 * How long a just-rotated refresh token keeps working.
	 *
	 * Rotation is not atomic across the network: the client may not receive the
	 * response (network error, load-balancer timeout, proxy interference), or
	 * may retry, or may have two requests in flight. Without a grace window any
	 * of those permanently breaks the connection, because the client is left
	 * holding a token the server has already destroyed.
	 *
	 * One day covers every real-world retry scenario — the client attempts its
	 * next refresh within hours (access TTL), so a lost response is retried long
	 * before this lapses — while keeping the window in which a *stolen* refresh
	 * token remains usable after rotation short. A reuse inside this window is
	 * recorded as a potential-theft signal (see Token_Endpoint::handle_refresh),
	 * so the trade between reliability and exposure is observable rather than
	 * silent.
	 */
	public const ROTATION_GRACE = 86400;   // 24 hours.

	/**
	 * How soon after a rotation the old refresh token may be used again
	 * without cancelling the tokens that rotation issued: two requests a
	 * client had in flight at once. Okta allows 0 to 60 seconds.
	 *
	 * Later in the grace window, a reuse is treated as a lost response: the
	 * tokens the earlier rotation issued are cancelled (the client evidently
	 * never received them) and fresh ones are issued. If those cancelled
	 * tokens are ever presented, the client did receive them, so someone else
	 * holds a copy, and the whole family is revoked (RFC 9700, section 4.14).
	 */
	public const CONCURRENT_LEEWAY = 60;

	/**
	 * How many times one refresh token may be exchanged within that leeway.
	 * A client with several requests in flight, or one retrying a lost
	 * response, uses a handful. The token endpoint has no other limit, so
	 * without this a single token could be exchanged without end.
	 */
	public const MAX_EXCHANGES = 10;

	/**
	 * How often a connection's use is written down, at most: once a minute,
	 * like personal access tokens (Auth\Token_Repository), so a busy
	 * connection costs one small UPDATE a minute, not one per request.
	 */
	public const USE_RECORD_INTERVAL = 60;

	/**
	 * Most apps that have registered but not yet been approved by anyone.
	 * Registration needs no login, so this is what bounds the table; when it
	 * is full the oldest unapproved registration makes room.
	 */
	public const MAX_PENDING_CLIENTS = 50;

	/**
	 * Why a token row was revoked (column revoked_reason). Only a cancelled
	 * token, or one of a family already revoked for reuse, turning up again
	 * is a theft signal; a password change signs the account out on purpose.
	 * Rows revoked before the column existed carry '' and count as reuse.
	 */
	public const REVOKED_CANCELLED = 'cancelled';
	public const REVOKED_REUSE     = 'reuse';
	public const REVOKED_PASSWORD  = 'password_changed';

	/**
	 * How long an app registration with no tokens is kept: long enough to
	 * finish connecting, and for a revoked connection to be noticed.
	 */
	public const PENDING_CLIENT_TTL = DAY_IN_SECONDS;

	/**
	 * Access-token lifetime, filterable so site owners can trade convenience
	 * against exposure.
	 */
	public static function access_ttl(): int {
		$ttl = (int) apply_filters( 'gripmcp/oauth_access_ttl', self::ACCESS_TTL );
		return max( 300, $ttl );
	}

	/**
	 * Refresh-token lifetime.
	 */
	public static function refresh_ttl(): int {
		$ttl = (int) apply_filters( 'gripmcp/oauth_refresh_ttl', self::REFRESH_TTL );
		return max( 3600, $ttl );
	}

	/**
	 * How long a rotated-out refresh token keeps working.
	 */
	public static function rotation_grace(): int {
		$grace = (int) apply_filters( 'gripmcp/oauth_rotation_grace', self::ROTATION_GRACE );
		return max( 120, $grace );
	}

	/**
	 * Clients table name.
	 */
	public static function clients_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gripmcp_oauth_clients';
	}

	/**
	 * Tokens table name (holds codes, access and refresh tokens).
	 */
	public static function tokens_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gripmcp_oauth_tokens';
	}

	/**
	 * Create/upgrade tables when the stored DB version differs. Cheap enough to
	 * call on every request (one option read) but only runs dbDelta when needed.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}
		self::install();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Create the OAuth tables.
	 */
	public static function install(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$clients         = self::clients_table();
		$tokens          = self::tokens_table();

		$sql_clients = "CREATE TABLE {$clients} (
			client_id VARCHAR(64) NOT NULL,
			client_secret_hash VARCHAR(64) NULL DEFAULT NULL,
			client_name VARCHAR(191) NOT NULL DEFAULT '',
			redirect_uris LONGTEXT NULL,
			token_endpoint_auth_method VARCHAR(32) NOT NULL DEFAULT 'none',
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (client_id)
		) {$charset_collate};";

		$sql_tokens = "CREATE TABLE {$tokens} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token_hash CHAR(64) NOT NULL,
			type VARCHAR(10) NOT NULL DEFAULT '',
			client_id VARCHAR(64) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			scope VARCHAR(191) NOT NULL DEFAULT '',
			redirect_uri TEXT NULL,
			code_challenge VARCHAR(191) NULL,
			code_challenge_method VARCHAR(10) NULL,
			resource TEXT NULL,
			expires_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			rotated_at DATETIME NULL DEFAULT NULL,
			last_used_at DATETIME NULL DEFAULT NULL,
			family VARCHAR(64) NOT NULL DEFAULT '',
			parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			revoked_at DATETIME NULL DEFAULT NULL,
			revoked_reason VARCHAR(20) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY type (type),
			KEY expires_at (expires_at),
			KEY client_id (client_id),
			KEY family (family),
			KEY parent_id (parent_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_clients );
		dbDelta( $sql_tokens );
	}

	/* ------------------------------------------------------------------ */
	/* Clients                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Register a new client.
	 *
	 * @param string   $name          Human name.
	 * @param string[] $redirect_uris Allowed redirect URIs.
	 * @param string   $auth_method   token_endpoint_auth_method.
	 * @return array{client_id:string, client_secret:?string}
	 */
	public function create_client( string $name, array $redirect_uris, string $auth_method = 'none' ): array {
		global $wpdb;

		$client_id     = 'wpmcpc_' . bin2hex( random_bytes( 16 ) );
		$secret        = null;
		$secret_hash   = null;

		if ( 'none' !== $auth_method ) {
			$secret      = 'wpmcps_' . bin2hex( random_bytes( 24 ) );
			$secret_hash = hash( 'sha256', $secret );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::clients_table(),
			array(
				'client_id'                  => $client_id,
				'client_secret_hash'         => $secret_hash,
				'client_name'                => $name,
				'redirect_uris'              => wp_json_encode( array_values( $redirect_uris ) ),
				'token_endpoint_auth_method' => $auth_method,
				'created_at'                 => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return array(
			'client_id'     => $client_id,
			'client_secret' => $secret,
		);
	}

	/**
	 * Fetch a client row.
	 *
	 * @param string $client_id Client id.
	 * @return array<string, mixed>|null
	 */
	public function get_client( string $client_id ): ?array {
		global $wpdb;
		$table = self::clients_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', $table, $client_id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['redirect_uris'] = json_decode( (string) $row['redirect_uris'], true ) ?: array();
		return $row;
	}

	/**
	 * Verify a confidential client's secret.
	 *
	 * @param array<string, mixed> $client Client row.
	 * @param string               $secret Provided secret.
	 */
	public function verify_client_secret( array $client, string $secret ): bool {
		if ( empty( $client['client_secret_hash'] ) ) {
			return false;
		}
		return hash_equals( (string) $client['client_secret_hash'], hash( 'sha256', $secret ) );
	}

	/* ------------------------------------------------------------------ */
	/* Codes & tokens                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Persist an authorization code.
	 *
	 * @param array<string, mixed> $data Fields.
	 * @return string The plaintext code.
	 */
	public function issue_code( array $data ): string {
		$code = 'wpmcpac_' . bin2hex( random_bytes( 24 ) );
		$this->insert_token(
			'code',
			$code,
			self::CODE_TTL,
			array(
				'client_id'             => $data['client_id'],
				'user_id'               => $data['user_id'],
				'scope'                 => $data['scope'] ?? '',
				'redirect_uri'          => $data['redirect_uri'] ?? '',
				'code_challenge'        => $data['code_challenge'] ?? '',
				'code_challenge_method' => $data['code_challenge_method'] ?? '',
				'resource'              => $data['resource'] ?? '',
			)
		);
		return $code;
	}

	/**
	 * Look up and immediately consume (delete) a code.
	 *
	 * @param string $code Plaintext code.
	 * @return array<string, mixed>|null
	 */
	public function consume_code( string $code ): ?array {
		global $wpdb;

		$row = $this->find_valid( 'code', $code );
		if ( ! $row ) {
			return null;
		}

		// Only the request whose delete removes the row gets the code. Two
		// requests racing with the same code both find it, but only one can
		// delete it, so a code is never exchanged twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->delete( self::tokens_table(), array( 'id' => (int) $row['id'] ), array( '%d' ) );

		return 1 === $deleted ? $row : null;
	}

	/**
	 * Issue an access token. Returns the plaintext token.
	 *
	 * @param array<string, mixed> $data        Fields.
	 * @param int                  $while_valid Refresh token row it is issued in exchange
	 *                                          for: it is stored only while that row is
	 *                                          still valid (see insert_token()). 0 for a
	 *                                          first issue.
	 */
	public function issue_access_token( array $data, int $while_valid = 0 ): string {
		$token = 'wpmcpo_' . bin2hex( random_bytes( 32 ) );
		if ( ! $this->insert_token( 'access', $token, self::access_ttl(), $data, $while_valid ) ) {
			return '';
		}
		return $token;
	}

	/**
	 * Issue a refresh token. Returns the plaintext token.
	 *
	 * @param array<string, mixed> $data        Fields.
	 * @param int                  $while_valid Refresh token row the new one replaces: it is
	 *                                          stored only while that row is still valid
	 *                                          (see insert_token()). 0 for a first issue.
	 */
	public function issue_refresh_token( array $data, int $while_valid = 0 ): string {
		$token = 'wpmcpr_' . bin2hex( random_bytes( 32 ) );
		if ( ! $this->insert_token( 'refresh', $token, self::refresh_ttl(), $data, $while_valid ) ) {
			return '';
		}
		return $token;
	}

	/**
	 * Whether a refresh token row can still be exchanged: it exists, has not
	 * been revoked and has not expired. The token endpoint asks this after a
	 * guarded insert stored nothing, to tell "revoked meanwhile" from a
	 * database fault.
	 *
	 * @param int $id Refresh token row id.
	 */
	public function refresh_token_live( int $id ): bool {
		global $wpdb;
		$table = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND type = 'refresh' AND revoked_at IS NULL AND expires_at > %s", $table, $id, gmdate( 'Y-m-d H:i:s' ) )
		);
		return null !== $found;
	}

	/**
	 * How many times a refresh token has been exchanged in the last seconds:
	 * the refresh tokens issued in exchange for it in that time.
	 *
	 * @param int $id      Refresh token row id.
	 * @param int $seconds How far back to count.
	 */
	public function recent_exchanges( int $id, int $seconds ): int {
		global $wpdb;
		$table = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE parent_id = %d AND type = 'refresh' AND created_at > %s", $table, $id, gmdate( 'Y-m-d H:i:s', time() - $seconds ) )
		);
	}

	/**
	 * Validate an access token and return its user id, or 0.
	 *
	 * @param string $token Plaintext token.
	 */
	public function validate_access_token( string $token ): int {
		$row = $this->find_valid( 'access', $token );
		if ( ! $row ) {
			return 0;
		}

		$this->note_used( $row );

		return (int) $row['user_id'];
	}

	/**
	 * Record that a connection was used just now, at most once a minute.
	 *
	 * The time goes on every live token of the connection (its client and
	 * user), not only the access token: access tokens are deleted soon after
	 * they lapse, while the refresh token lives as long as the connection is
	 * listed. Without it the Access tab could only show when a token was last
	 * issued, and a connection in use would look replaced by any newer one.
	 * The WHERE clause makes concurrent requests write once.
	 *
	 * @param array<string, mixed> $row The access token row just validated.
	 */
	private function note_used( array $row ): void {
		global $wpdb;

		$now  = time();
		$last = empty( $row['last_used_at'] ) ? 0 : (int) strtotime( (string) $row['last_used_at'] . ' UTC' );
		if ( $now - $last < self::USE_RECORD_INTERVAL ) {
			return;
		}

		$table = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET last_used_at = %s
				WHERE client_id = %s AND user_id = %d AND type IN ( 'access', 'refresh' ) AND expires_at > %s
					AND ( last_used_at IS NULL OR last_used_at < %s )",
				$table,
				gmdate( 'Y-m-d H:i:s', $now ),
				(string) $row['client_id'],
				(int) $row['user_id'],
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now - self::USE_RECORD_INTERVAL + 1 )
			)
		);
	}

	/**
	 * Consume a refresh token (single-use rotation). Returns the row or null.
	 *
	 * @param string $token Plaintext token.
	 * @return array<string, mixed>|null
	 */
	public function consume_refresh_token( string $token ): ?array {
		return $this->find_valid( 'refresh', $token );
	}

	/**
	 * A refresh token's row whether or not it is still valid, for telling a
	 * replayed or revoked token from one never issued.
	 *
	 * @param string $token Plaintext token.
	 * @return array<string, mixed>|null
	 */
	public function find_refresh_token( string $token ): ?array {
		global $wpdb;
		$table = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE token_hash = %s AND type = 'refresh'", $table, hash( 'sha256', $token ) ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * The family a token belongs to: every token descended from one
	 * approval. Tokens issued before families existed start their own.
	 *
	 * @param array<string, mixed> $row Token row.
	 */
	public static function family_of( array $row ): string {
		$family = (string) ( $row['family'] ?? '' );

		return '' !== $family ? $family : 'legacy-' . (int) ( $row['id'] ?? 0 );
	}

	/**
	 * A new family id, for the tokens an approval starts.
	 */
	public static function new_family(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Whether any refresh token issued in exchange for this one has itself
	 * been used, which is how a client shows it received it.
	 *
	 * @param int $id Refresh token row id.
	 */
	public function successor_used( int $id ): bool {
		global $wpdb;
		$table = self::tokens_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE parent_id = %d AND type = 'refresh' AND rotated_at IS NOT NULL LIMIT 1", $table, $id )
		);
		return null !== $found;
	}

	/**
	 * Cancel the tokens issued in exchange for a refresh token that are not
	 * in use yet. The row is kept, marked revoked, so presenting one later is
	 * recognised as reuse.
	 *
	 * @param int $id Refresh token row id.
	 * @return int Rows cancelled.
	 */
	public function revoke_successors( int $id ): int {
		global $wpdb;
		$table = self::tokens_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_reason = %s, expires_at = %s, revoked_at = %s WHERE parent_id = %d AND rotated_at IS NULL AND revoked_at IS NULL',
				$table,
				self::REVOKED_CANCELLED,
				$now,
				$now,
				$id
			)
		);
	}

	/**
	 * Revoke every access and refresh token in a family. The rows stay until
	 * housekeeping removes them, so the event log can still name them.
	 *
	 * @param array<string, mixed> $row A token row of the family.
	 * @return int Rows revoked.
	 */
	public function revoke_family( array $row ): int {
		global $wpdb;
		$table  = self::tokens_table();
		$now    = gmdate( 'Y-m-d H:i:s' );
		$family = self::family_of( $row );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$revoked = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_reason = IF( revoked_at IS NULL, %s, revoked_reason ), expires_at = %s, revoked_at = COALESCE( revoked_at, %s ) WHERE family = %s',
				$table,
				self::REVOKED_REUSE,
				$now,
				$now,
				$family
			)
		);

		// A token from before families existed carries none: revoke it by id.
		$revoked += (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_reason = IF( revoked_at IS NULL, %s, revoked_reason ), expires_at = %s, revoked_at = COALESCE( revoked_at, %s ) WHERE id = %d AND expires_at > %s',
				$table,
				self::REVOKED_REUSE,
				$now,
				$now,
				(int) ( $row['id'] ?? 0 ),
				$now
			)
		);
		// phpcs:enable

		return $revoked;
	}

	/**
	 * Revoke every OAuth token a user holds, for example after their password
	 * changes: a connection approved by someone who knew the old password
	 * should not outlive it (RFC 9700, section 4.14.2).
	 *
	 * @param int $user_id User id.
	 * @return int Rows revoked.
	 */
	public function revoke_user( int $user_id ): int {
		global $wpdb;
		$table = self::tokens_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_reason = IF( revoked_at IS NULL, %s, revoked_reason ), expires_at = %s, revoked_at = COALESCE( revoked_at, %s ) WHERE user_id = %d AND expires_at > %s',
				$table,
				self::REVOKED_PASSWORD,
				$now,
				$now,
				$user_id,
				$now
			)
		);
	}

	/**
	 * Remove every OAuth row of a deleted user.
	 *
	 * @param int $user_id User id.
	 */
	public function forget_user( int $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::tokens_table(), array( 'user_id' => $user_id ), array( '%d' ) );
	}

	/**
	 * Retire a refresh token *after* its replacement has been stored.
	 *
	 * The row is not deleted outright: its expiry is pulled in to a short grace
	 * window so an in-flight duplicate or a retried request still succeeds. The
	 * ordering matters — the caller must have confirmed the new tokens exist
	 * before calling this, so a failed issuance leaves the old token usable and
	 * the client can simply try again.
	 *
	 * @param int $id Token row id.
	 */
	public function retire_refresh_token( int $id ): void {
		global $wpdb;

		$table = self::tokens_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$grace = gmdate( 'Y-m-d H:i:s', time() + self::rotation_grace() );

		// Only ever pull the expiry *in*. Re-using an already-retired token
		// must not push its expiry back out again, or a token that leaked once
		// would stay alive indefinitely as long as it kept being replayed.
		//
		// Stamp rotated_at the first time a token is retired (COALESCE keeps the
		// original timestamp on any later touch). Its presence is what lets the
		// token endpoint tell "a fresh, never-rotated refresh token" apart from
		// "a token we already rotated out and are now seeing again" — the latter
		// being the signal of a lost-response retry or a replayed, possibly
		// stolen, token.
		//
		// LEAST() rather than a condition on expires_at: a token in the last
		// day of its life is still stamped rotated_at, or reusing it would
		// pass for a first use and escape reuse detection.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET expires_at = LEAST( expires_at, %s ), rotated_at = COALESCE( rotated_at, %s ) WHERE id = %d AND type = 'refresh'",
				$table,
				$grace,
				$now,
				$id
			)
		);
	}

	/**
	 * Whether a refresh token was ever issued by this site, regardless of
	 * whether it is still valid.
	 *
	 * Purely diagnostic. When a refresh is refused, "we issued this and it has
	 * since lapsed" and "we have never seen this string" have entirely
	 * different causes — the first points at expiry or garbage collection, the
	 * second at the client holding a token from a previous installation or a
	 * different site. Without this distinction the event log cannot tell them
	 * apart, and every disconnection looks identical.
	 *
	 * @param string $token Plaintext token.
	 */
	public function refresh_token_was_issued( string $token ): bool {
		global $wpdb;
		$table = self::tokens_table();
		$hash  = hash( 'sha256', $token );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE token_hash = %s AND type = 'refresh'", $table, $hash )
		);
		return null !== $found;
	}

	/**
	 * Count currently-registered OAuth clients.
	 *
	 * Used to cap dynamic client registration.
	 */
	public function count_clients(): int {
		global $wpdb;
		$table = self::clients_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * Count the apps someone has approved and that still hold a token row
	 * (live, or kept for the log). Unapproved registrations do not count:
	 * anyone can make those without logging in.
	 */
	public function count_connected_clients(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT c.client_id) FROM %i AS c INNER JOIN %i AS t ON t.client_id = c.client_id',
				self::clients_table(),
				self::tokens_table()
			)
		);
	}

	/**
	 * Whether someone has approved this app here: it holds a token row (live,
	 * or kept for the log). Registering takes no login, so a registered app
	 * on its own proves nothing.
	 *
	 * @param string $client_id Client id.
	 */
	public function client_was_approved( string $client_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE client_id = %s LIMIT 1', self::tokens_table(), $client_id )
		);
	}

	/**
	 * Make room for one more unapproved registration: past the limit, the
	 * oldest unapproved ones go. Someone registering junk apps can then only
	 * push out other junk, never an approved app, and never fill the table.
	 */
	public function make_room_for_pending(): void {
		global $wpdb;

		$limit = max( 1, (int) apply_filters( 'gripmcp/oauth_max_pending_clients', self::MAX_PENDING_CLIENTS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$pending = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT c.client_id FROM %i AS c LEFT JOIN %i AS t ON t.client_id = c.client_id WHERE t.id IS NULL ORDER BY c.created_at ASC',
				self::clients_table(),
				self::tokens_table()
			)
		);

		$excess = count( (array) $pending ) - $limit + 1;

		foreach ( array_slice( (array) $pending, 0, max( 0, $excess ) ) as $client_id ) {
			$wpdb->delete( self::clients_table(), array( 'client_id' => (string) $client_id ), array( '%s' ) );
		}
		// phpcs:enable
	}

	/**
	 * Remove app registrations that hold no tokens and are older than a day:
	 * registrations nobody approved, and connections whose tokens were all
	 * revoked or have lapsed and been cleaned up. An app that comes back
	 * registers again, as one-click connect does on every reconnect.
	 *
	 * @return int Registrations removed.
	 */
	public function prune_clients(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE c FROM %i AS c LEFT JOIN %i AS t ON t.client_id = c.client_id WHERE t.id IS NULL AND c.created_at < %s',
				self::clients_table(),
				self::tokens_table(),
				gmdate( 'Y-m-d H:i:s', time() - self::PENDING_CLIENT_TTL )
			)
		);
	}

	/**
	 * List active OAuth connections, grouped by client.
	 *
	 * A "connection" is a client that currently holds at least one unexpired
	 * access or refresh token for a user. This is what the admin screen shows so
	 * you can see exactly which applications have access and revoke them.
	 * 'last_seen' is when it was last active: its last recorded use (see
	 * note_used()) or its last token, whichever is later. Most recent first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_connections(): array {
		global $wpdb;

		$tokens  = self::tokens_table();
		$clients = self::clients_table();
		$now     = gmdate( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.client_id, t.user_id,
					c.client_name,
					MAX( c.redirect_uris ) AS redirect_uris,
					SUM( CASE WHEN t.type = 'access' THEN 1 ELSE 0 END ) AS access_tokens,
					SUM( CASE WHEN t.type = 'refresh' THEN 1 ELSE 0 END ) AS refresh_tokens,
					MIN( t.created_at ) AS first_seen,
					MAX( t.created_at ) AS last_issued,
					MAX( t.last_used_at ) AS last_used
				FROM %i AS t
				LEFT JOIN %i AS c ON c.client_id = t.client_id
				WHERE t.expires_at > %s AND t.type IN ( 'access', 'refresh' )
				GROUP BY t.client_id, t.user_id, c.client_name",
				$tokens,
				$clients,
				$now
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			// Last active: the later of its last recorded use and its last
			// token. Both are UTC 'Y-m-d H:i:s', so they compare as strings.
			$last_seen = max( (string) $row['last_issued'], (string) ( $row['last_used'] ?? '' ) );
			$out[]     = array(
				'client_id'      => (string) $row['client_id'],
				'client_name'    => (string) ( $row['client_name'] ?? __( 'Unknown client', 'gripmcp' ) ),
				'user_id'        => (int) $row['user_id'],
				'user_login'     => $user ? $user->user_login : __( '(deleted user)', 'gripmcp' ),
				'access_tokens'  => (int) $row['access_tokens'],
				'refresh_tokens' => (int) $row['refresh_tokens'],
				'first_seen'     => (string) $row['first_seen'],
				'last_seen'      => $last_seen,
				'app'            => self::app_key( $row ),
				'replaced_at'    => '',
			);
		}

		// Most recently active first.
		usort(
			$out,
			static fn( $a, $b ) => strcmp( (string) $b['last_seen'], (string) $a['last_seen'] )
		);

		// An app registers a new client each time it connects again (after
		// its connector is removed and added back, say), and the old client's
		// refresh token still works for up to 30 days. Such a connection is
		// still listed, since it can still get in, but it is marked: another
		// connection from the same app and person began after it was last
		// used. One still in use (a second connector, say) records its use
		// (note_used()), so it is never marked for long: at most until its
		// next request, a minute at most while it is busy.
		foreach ( $out as $index => $connection ) {
			foreach ( $out as $other ) {
				if ( $other['app'] === $connection['app'] && $other['client_id'] !== $connection['client_id']
					&& $other['first_seen'] > $connection['last_seen']
					&& ( '' === $out[ $index ]['replaced_at'] || $other['first_seen'] < $out[ $index ]['replaced_at'] )
				) {
					$out[ $index ]['replaced_at'] = $other['first_seen'];
				}
			}
		}

		foreach ( $out as $index => $connection ) {
			unset( $out[ $index ]['app'] );
		}

		return $out;
	}

	/**
	 * Which app and person a connection belongs to: the same user, app name
	 * and redirect hosts mean the same app connecting again.
	 *
	 * @param array<string, mixed> $row Connection row.
	 */
	private static function app_key( array $row ): string {
		$uris  = json_decode( (string) ( $row['redirect_uris'] ?? '' ), true );
		$hosts = array();

		foreach ( is_array( $uris ) ? $uris : array() as $uri ) {
			$hosts[] = strtolower( (string) wp_parse_url( (string) $uri, PHP_URL_HOST ) );
		}

		$hosts = array_values( array_unique( $hosts ) );
		sort( $hosts );

		return (int) $row['user_id'] . '|' . strtolower( (string) ( $row['client_name'] ?? '' ) ) . '|' . implode( ',', $hosts );
	}

	/**
	 * Revoke every token issued to a client (optionally for one user only).
	 *
	 * The client registration is left intact; revoking only invalidates access.
	 * A client whose tokens are revoked must go through consent again.
	 *
	 * @param string $client_id Client id.
	 * @param int    $user_id   Restrict to a single user, or 0 for all users.
	 * @return int Number of tokens revoked.
	 */
	public function revoke_client( string $client_id, int $user_id = 0 ): int {
		global $wpdb;

		$table = self::tokens_table();

		if ( $user_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE client_id = %s AND user_id = %d', $table, $client_id, $user_id )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE client_id = %s', $table, $client_id )
			);
		}

		return (int) $deleted;
	}

	/**
	 * Revoke every OAuth token issued by this site.
	 *
	 * @return int Number of tokens revoked.
	 */
	public function revoke_all(): int {
		global $wpdb;

		$table = self::tokens_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
	}

	/**
	 * Remove every client and token, when the tables are there. A fresh
	 * install calls this before anything is issued: whatever is in them then
	 * belongs to an earlier install.
	 */
	public static function forget_all(): void {
		global $wpdb;

		foreach ( array( self::tokens_table(), self::clients_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
			}
		}
	}

	/**
	 * Delete expired rows (housekeeping).
	 */
	public function gc(): void {
		global $wpdb;
		$table = self::tokens_table();

		// Codes and access tokens can go as soon as they lapse. Refresh tokens
		// are kept for a further 30 days after expiry: they are already
		// unusable (find_valid() checks expires_at), but retaining the row lets
		// the event log say "this token existed and expired" rather than "no
		// idea what that was", which is the difference between a diagnosable
		// disconnection and another guess.
		$now  = gmdate( 'Y-m-d H:i:s' );
		$tail = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM %i WHERE type <> 'refresh' AND expires_at < %s", $table, $now )
		);
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM %i WHERE type = 'refresh' AND expires_at < %s", $table, $tail )
		);
		// phpcs:enable

		// Registrations left with no tokens at all. Without this the clients
		// table only ever grows: every reconnect registers again, and anyone
		// can register without logging in.
		$this->prune_clients();
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * A token issued in exchange for a refresh token ($while_valid) is stored
	 * by one statement that also checks that refresh token: the row goes in
	 * only if the refresh token is, at that instant, still there, not revoked
	 * and not expired. Checking first and inserting afterwards leaves a gap,
	 * and a revoke landing in it removes the old rows and never sees the new
	 * ones, so the connection it was meant to end carries on. With one
	 * statement either the revoke comes first and nothing is stored, or the
	 * row is stored first and the revoke, which matches on the client, the
	 * user or the family the new row shares, takes it too. It needs no
	 * transaction, so it holds on MyISAM tables as well.
	 *
	 * @param string               $type        code|access|refresh.
	 * @param string               $token       Plaintext token.
	 * @param int                  $ttl         Lifetime in seconds.
	 * @param array<string, mixed> $data        Row fields.
	 * @param int                  $while_valid Refresh token row that must still be valid, or 0.
	 */
	private function insert_token( string $type, string $token, int $ttl, array $data, int $while_valid = 0 ): bool {
		global $wpdb;

		$row = array(
			'token_hash'            => hash( 'sha256', $token ),
			'type'                  => $type,
			'client_id'             => (string) ( $data['client_id'] ?? '' ),
			'user_id'               => (int) ( $data['user_id'] ?? 0 ),
			'scope'                 => (string) ( $data['scope'] ?? '' ),
			'redirect_uri'          => (string) ( $data['redirect_uri'] ?? '' ),
			'code_challenge'        => (string) ( $data['code_challenge'] ?? '' ),
			'code_challenge_method' => (string) ( $data['code_challenge_method'] ?? '' ),
			'resource'              => (string) ( $data['resource'] ?? '' ),
			'expires_at'            => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
			'created_at'            => gmdate( 'Y-m-d H:i:s' ),
			'family'                => (string) ( $data['family'] ?? '' ),
			'parent_id'             => (int) ( $data['parent_id'] ?? 0 ),
		);

		if ( $while_valid <= 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$inserted = $wpdb->insert(
				self::tokens_table(),
				$row,
				array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
			);

			return false !== $inserted;
		}

		$table = self::tokens_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i ( token_hash, type, client_id, user_id, scope, redirect_uri, code_challenge, code_challenge_method, resource, expires_at, created_at, family, parent_id )
				SELECT %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s, %s, %d
				FROM %i WHERE id = %d AND type = 'refresh' AND revoked_at IS NULL AND expires_at > %s",
				$table,
				$row['token_hash'],
				$row['type'],
				$row['client_id'],
				$row['user_id'],
				$row['scope'],
				$row['redirect_uri'],
				$row['code_challenge'],
				$row['code_challenge_method'],
				$row['resource'],
				$row['expires_at'],
				$row['created_at'],
				$row['family'],
				$row['parent_id'],
				$table,
				$while_valid,
				$row['created_at']
			)
		);

		return 1 === $inserted;
	}

	/**
	 * Find a non-expired row by type and plaintext token.
	 *
	 * @param string $type  Row type.
	 * @param string $token Plaintext token.
	 * @return array<string, mixed>|null
	 */
	private function find_valid( string $type, string $token ): ?array {
		global $wpdb;
		$table = self::tokens_table();
		$hash  = hash( 'sha256', $token );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash = %s AND type = %s AND expires_at > %s',
				$table,
				$hash,
				$type,
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
		return $row ?: null;
	}
}
