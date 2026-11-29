<?php
/**
 * Storage and verification of MCP access tokens.
 *
 * Tokens are shown to the user exactly once at creation. Only a SHA-256 hash is
 * stored, keyed by the hash for O(1) lookup, and compared with hash_equals().
 * Each token maps to a WordPress user; the token grants no more than that
 * user's own capabilities.
 *
 * Token format: `wpmcp_<43-char url-safe secret>`.
 *
 * All tokens are one stored list, written whole. So nothing that happens
 * while a token is being used writes that list: a write made from a copy
 * read a moment before a revoke would put the revoked token back. Only
 * creating and revoking write it. When a token was last used is kept in a
 * record of its own (USED_OPTION), and an expired token is refused and left
 * in the list, shown as expired, until it is revoked.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Auth;

defined( 'ABSPATH' ) || exit;

final class Token_Repository {

	private const OPTION = 'gripmcp_tokens';
	private const PREFIX = 'wpmcp_';

	/**
	 * When each token was last used: token hash => time. Apart from the
	 * list, so recording a use can never bring a revoked token back.
	 */
	public const USED_OPTION = 'gripmcp_tokens_used';

	/**
	 * Create a new token for a user.
	 *
	 * @param int    $user_id User id.
	 * @param string $label   Human label for the token.
	 * @param int    $ttl     Lifetime in seconds; 0 (default) means the token never expires.
	 * @return array{id:string,token:string} The record id and the plaintext token (show once).
	 */
	public function create( int $user_id, string $label, int $ttl = 0 ): array {
		$secret = self::PREFIX . $this->random_secret();
		$hash   = hash( 'sha256', $secret );
		$id     = substr( $hash, 0, 12 );

		$tokens          = $this->read();
		$tokens[ $hash ] = array(
			'id'        => $id,
			'user_id'   => $user_id,
			'label'     => sanitize_text_field( $label ),
			'created'   => time(),
			'last_used' => 0,
			'expires'   => $ttl > 0 ? time() + $ttl : 0,
		);

		$this->write( $tokens );

		return array(
			'id'    => $id,
			'token' => $secret,
		);
	}

	/**
	 * Verify a plaintext token and return the associated user id (0 on failure).
	 *
	 * @param string $token Plaintext token.
	 */
	public function verify( string $token ): int {
		if ( 0 !== strncmp( $token, self::PREFIX, strlen( self::PREFIX ) ) ) {
			return 0;
		}

		$hash   = hash( 'sha256', $token );
		$tokens = $this->read();

		if ( ! isset( $tokens[ $hash ] ) ) {
			return 0;
		}

		// Constant-time confirmation (defense in depth even with keyed lookup).
		$found = false;
		foreach ( array_keys( $tokens ) as $stored_hash ) {
			if ( hash_equals( $stored_hash, $hash ) ) {
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			return 0;
		}

		// Reject an expired token. It stays in the list, where the Access tab
		// shows it as expired, until someone revokes it: removing it here
		// would write the list while a token is in use (see the file header).
		// Tokens created before expiry support (no 'expires' key) default to 0,
		// i.e. never expire, so existing tokens keep working.
		$expires = (int) ( $tokens[ $hash ]['expires'] ?? 0 );
		if ( $expires > 0 && time() >= $expires ) {
			return 0;
		}

		$this->note_used( $hash, $tokens );

		return (int) $tokens[ $hash ]['user_id'];
	}

	/**
	 * Record that a token was used just now, at most once a minute per
	 * token. Written to USED_OPTION and never to the list.
	 *
	 * @param string                              $hash   Token hash.
	 * @param array<string, array<string, mixed>> $tokens The list as just read.
	 */
	private function note_used( string $hash, array $tokens ): void {
		$used = $this->used();
		$last = max( (int) ( $used[ $hash ] ?? 0 ), (int) ( $tokens[ $hash ]['last_used'] ?? 0 ) );

		if ( time() - $last <= 60 ) {
			return;
		}

		$used[ $hash ] = time();

		// Times of tokens that are gone go too, so this never outgrows the list.
		update_option( self::USED_OPTION, array_intersect_key( $used, $tokens ), false );
	}

	/**
	 * When each token was last used: token hash => time.
	 *
	 * @return array<string, int>
	 */
	private function used(): array {
		$used = get_option( self::USED_OPTION, array() );
		return is_array( $used ) ? $used : array();
	}

	/**
	 * Revoke a token by its short id.
	 *
	 * @param string $id Token record id.
	 */
	public function revoke( string $id ): bool {
		$tokens = $this->read();
		foreach ( $tokens as $hash => $record ) {
			if ( hash_equals( (string) $record['id'], $id ) ) {
				unset( $tokens[ $hash ] );
				$this->write( $tokens );
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove every token of a user, when the account is deleted.
	 *
	 * @param int $user_id User id.
	 * @return int Tokens removed.
	 */
	public function revoke_user( int $user_id ): int {
		$tokens = $this->read();
		$kept   = array_filter(
			$tokens,
			static fn( $record ) => (int) ( $record['user_id'] ?? 0 ) !== $user_id
		);

		if ( count( $kept ) !== count( $tokens ) ) {
			$this->write( $kept );
		}

		return count( $tokens ) - count( $kept );
	}

	/**
	 * List token metadata (never secrets) for the admin UI.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$out  = array();
		$used = $this->used();
		foreach ( $this->read() as $hash => $record ) {
			$user     = get_userdata( (int) $record['user_id'] );
			$out[]    = array(
				'id'        => $record['id'],
				'label'     => $record['label'],
				'user_id'   => (int) $record['user_id'],
				'user_name' => $user ? $user->user_login : __( '(deleted user)', 'gripmcp' ),
				'created'   => (int) $record['created'],
				// Earlier versions kept it in the list itself.
				'last_used' => max( (int) ( $record['last_used'] ?? 0 ), (int) ( $used[ $hash ] ?? 0 ) ),
				'expires'   => (int) ( $record['expires'] ?? 0 ),
			);
		}

		usort(
			$out,
			static fn( $a, $b ) => $b['created'] <=> $a['created']
		);

		return $out;
	}

	/**
	 * Generate a URL-safe random secret.
	 */
	private function random_secret(): string {
		$bytes = function_exists( 'random_bytes' ) ? random_bytes( 32 ) : wp_generate_password( 32, true, true );
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function read(): array {
		$tokens = get_option( self::OPTION, array() );
		return is_array( $tokens ) ? $tokens : array();
	}

	/**
	 * @param array<string, array<string, mixed>> $tokens Tokens.
	 */
	private function write( array $tokens ): void {
		update_option( self::OPTION, $tokens, false );
	}
}
