<?php
/**
 * A pending human approval for one tool call.
 *
 * When the approval gate holds a destructive call, the exact call — tool name,
 * validated arguments, the capability it needs, and who asked for it — is stored
 * here and nowhere else. The site owner approves or denies it from a WordPress
 * page, and the approval runs it there and then; `wp_approval_check` only
 * reports the outcome back to the assistant.
 *
 * Lifecycle: pending → running → done, or pending → denied. A request stored
 * as "approved" but not yet run is a defensive fallback; wp_approval_check
 * runs it once, and claim() moves it on to running first.
 *
 * Storing the arguments server-side is the point of the design: what the person
 * reads on the approval screen is byte-for-byte what executes. An assistant
 * cannot approve a small change and then run a larger one, because it never gets
 * to resend the arguments.
 *
 * State is one option per request (autoload off) carrying its own expiry,
 * plus a small index option so pending requests can be listed. Not a
 * transient: with a persistent object cache (Redis, Memcached) transients
 * live only in the cache, so a cache flush or the cache's own eviction would
 * drop a request the person is about to approve. An expired record is
 * deleted when it is next read, and records nobody reads again are swept
 * when a new request is made; the index is pruned on every write.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Approvals;

defined( 'ABSPATH' ) || exit;

final class Approval_Request {

	/**
	 * Option name prefix for a request record.
	 */
	private const PREFIX = 'gripmcp_apr_';

	/**
	 * Added to a request's option name for the row that settles who decides
	 * it (take_claim()). The prefix keeps it in the sweep and the uninstall.
	 */
	private const CLAIM_SUFFIX = '_claim';

	/**
	 * Transient that spaces out sweeps of expired records. Losing it only
	 * means sweeping again.
	 */
	private const SWEPT = 'gripmcp_approvals_swept';

	/**
	 * Most records one sweep reads.
	 */
	private const SWEEP_LIMIT = 500;

	/**
	 * Option holding the pending-request index (autoload off).
	 */
	public const INDEX_OPTION = 'gripmcp_approvals_index';

	/**
	 * How long a request stays decidable, in seconds.
	 */
	public const TTL = 1800; // 30 minutes.

	/**
	 * Most pending requests tracked at once. Beyond this the oldest are dropped
	 * from the index, so a runaway assistant cannot grow the option unbounded.
	 */
	private const MAX_INDEX = 50;

	/**
	 * Largest serialized argument payload we will hold for approval. A call
	 * bigger than this cannot be summarised usefully on the approval screen,
	 * and an approval nobody can read is not an approval.
	 */
	private const MAX_ARGS_BYTES = 262144; // 256 KB.

	/**
	 * Most result text kept for the assistant to collect. The result waits in
	 * the record until the assistant next checks, so it is bounded like
	 * everything else stored here.
	 */
	private const MAX_RESULT_CHARS = 60000;

	/**
	 * Largest structured result kept, serialized. Bigger ones are dropped and
	 * the text result stands alone.
	 */
	private const MAX_RESULT_BYTES = 131072; // 128 KB.

	/**
	 * Option name prefix for what is remembered of a request once its record
	 * has gone (expired, or collected by the assistant).
	 */
	private const TRACE_PREFIX = 'gripmcp_apt_';

	/**
	 * How long that is remembered: long enough for someone opening an old
	 * approval link to be told what it was and how it ended.
	 */
	private const TRACE_TTL = 86400; // A day.

	/**
	 * Create a pending request and return its id, or null when the arguments
	 * are too large to hold.
	 *
	 * @param array<string, mixed> $record tool, group, title, capability, arguments, user_id, impact, action, state.
	 * @return string|null Approval id.
	 */
	public static function create( array $record ): ?string {
		$arguments = isset( $record['arguments'] ) && is_array( $record['arguments'] ) ? $record['arguments'] : array();

		$encoded = wp_json_encode( $arguments );
		if ( false === $encoded || strlen( $encoded ) > self::MAX_ARGS_BYTES ) {
			return null;
		}

		$approval_id = 'apr_' . bin2hex( random_bytes( 9 ) );

		$session = array(
			'tool'       => isset( $record['tool'] ) ? (string) $record['tool'] : '',
			'group'      => isset( $record['group'] ) ? (string) $record['group'] : '',
			'title'      => isset( $record['title'] ) ? (string) $record['title'] : '',
			'capability' => isset( $record['capability'] ) ? (string) $record['capability'] : '',
			'arguments'  => $arguments,
			'user_id'    => isset( $record['user_id'] ) ? (int) $record['user_id'] : 0,
			'impact'     => isset( $record['impact'] ) && is_array( $record['impact'] ) ? $record['impact'] : array(),
			'action'     => isset( $record['action'] ) && is_array( $record['action'] ) ? $record['action'] : array(),
			'state'      => isset( $record['state'] ) ? (string) $record['state'] : '',
			'created'    => time(),
			'status'     => 'pending',
			'decided_by' => 0,
			'decided_at' => 0,
		);

		self::sweep();

		self::store( self::PREFIX . $approval_id, $session, self::TTL );
		self::index_add( $approval_id, $session );

		self::store(
			self::TRACE_PREFIX . $approval_id,
			array(
				'tool'       => $session['tool'],
				'capability' => $session['capability'],
				'text'       => Action_Summary::text_of( $session ),
				'done'       => Action_Summary::done_of( $session ),
				'outcome'    => 'pending',
				'user_id'    => $session['user_id'],
			),
			self::TRACE_TTL
		);

		return $approval_id;
	}

	/**
	 * What is remembered of a request whose record may have gone: tool,
	 * capability, what it was to do (text, done) and how it ended (outcome:
	 * pending, running, denied, done or failed). Null when nothing is.
	 *
	 * @param string $approval_id Request id.
	 * @return array<string, mixed>|null
	 */
	public static function trace( string $approval_id ): ?array {
		if ( ! self::is_valid_id( $approval_id ) ) {
			return null;
		}

		return self::load( self::TRACE_PREFIX . $approval_id );
	}

	/**
	 * Record how a request ended in its trace.
	 *
	 * @param string $approval_id Request id.
	 * @param string $outcome     running|denied|done|failed.
	 */
	private static function trace_outcome( string $approval_id, string $outcome ): void {
		$trace = self::trace( $approval_id );

		if ( null === $trace ) {
			return;
		}

		$trace['outcome'] = $outcome;
		self::store( self::TRACE_PREFIX . $approval_id, $trace, self::TRACE_TTL );
	}

	/**
	 * Load a request by id, or null if unknown, expired or malformed.
	 *
	 * @param string $approval_id Request id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $approval_id ): ?array {
		if ( ! self::is_valid_id( $approval_id ) ) {
			return null;
		}

		return self::load( self::PREFIX . $approval_id );
	}

	/**
	 * Persist changes without extending the original expiry — deciding on a
	 * request must not let it live longer than the window it was minted with.
	 *
	 * @param string               $approval_id Request id.
	 * @param array<string, mixed> $session     Request data.
	 */
	public static function save( string $approval_id, array $session ): void {
		$created   = isset( $session['created'] ) ? (int) $session['created'] : time();
		$remaining = ( $created + self::TTL ) - time();

		if ( $remaining < 1 ) {
			return; // Already past its window; let it lapse.
		}

		self::store( self::PREFIX . $approval_id, $session, $remaining );
	}

	/**
	 * Record a decision. Returns the updated request, or null when the request
	 * is gone or has already been decided — a second click must not flip an
	 * approval that has already run.
	 *
	 * An approval is written straight to "running", never to "approved": the
	 * caller runs the call immediately, and an "approved" record sitting in
	 * storage would be one that a concurrent wp_approval_check could also pick
	 * up and run a second time.
	 *
	 * @param string $approval_id Request id.
	 * @param string $decision    approved|denied.
	 * @param int    $user_id     WordPress user who decided.
	 * @return array<string, mixed>|null
	 */
	public static function decide( string $approval_id, string $decision, int $user_id ): ?array {
		$session = self::get( $approval_id );

		// Past its window the record may linger a moment before it lapses;
		// wp_approval_check already calls it expired, so it cannot be approved.
		if ( null === $session || 'pending' !== ( $session['status'] ?? '' ) || self::seconds_left( $session ) <= 0 ) {
			return null;
		}

		if ( 'approved' !== $decision && 'denied' !== $decision ) {
			return null;
		}

		// Two clicks at once both read it as pending; only one decides.
		if ( ! self::take_claim( $approval_id ) ) {
			return null;
		}

		$status = 'approved' === $decision ? 'running' : 'denied';

		$session['status']     = $status;
		$session['decided_by'] = $user_id;
		$session['decided_at'] = time();

		self::save( $approval_id, $session );
		self::index_update_status( $approval_id, $status );
		self::trace_outcome( $approval_id, $status );

		return $session;
	}

	/**
	 * Take an "approved" request that has not run yet and mark it running, so
	 * it is run once. Returns null if it is not in that state.
	 *
	 * @param string $approval_id Request id.
	 * @return array<string, mixed>|null
	 */
	public static function claim( string $approval_id ): ?array {
		$session = self::get( $approval_id );

		if ( null === $session || 'approved' !== ( $session['status'] ?? '' ) || ! self::take_claim( $approval_id ) ) {
			return null;
		}

		$session['status'] = 'running';
		self::save( $approval_id, $session );
		self::index_update_status( $approval_id, 'running' );
		self::trace_outcome( $approval_id, 'running' );

		return $session;
	}

	/**
	 * Store the outcome of a call that ran after approval, for the assistant
	 * to collect with wp_approval_check.
	 *
	 * Unlike save(), this starts a fresh window. The request can no longer run
	 * anything, so keeping it longer extends nothing but the time the
	 * assistant has to come back and read what happened — which matters when
	 * the approval landed in the last minute of the original window.
	 *
	 * @param string                    $approval_id Request id.
	 * @param array<string, mixed>      $session     Request data as it was run.
	 * @param bool                      $ok          Whether the call succeeded.
	 * @param string                    $text        Result text.
	 * @param array<string, mixed>|null $structured  Structured result, if any.
	 */
	public static function finish( string $approval_id, array $session, bool $ok, string $text, ?array $structured ): void {
		if ( function_exists( 'mb_substr' ) ) {
			$text = mb_substr( $text, 0, self::MAX_RESULT_CHARS );
		} else {
			$text = substr( $text, 0, self::MAX_RESULT_CHARS );
		}

		if ( null !== $structured ) {
			$encoded = wp_json_encode( $structured );
			if ( false === $encoded || strlen( $encoded ) > self::MAX_RESULT_BYTES ) {
				$structured = null;
			}
		}

		$session['status']      = 'done';
		$session['finished_at'] = time();
		$session['result']      = array(
			'ok'         => $ok,
			'text'       => $text,
			'structured' => $structured,
		);

		// The arguments have done their job; do not keep them around longer
		// than the call needed them.
		$session['arguments'] = array();

		self::store( self::PREFIX . $approval_id, $session, self::TTL );
		self::index_update_status( $approval_id, 'done' );
		self::trace_outcome( $approval_id, $ok ? 'done' : 'failed' );
	}

	/**
	 * Mark an approved request as run and remove it. Approval is single-use:
	 * once the call has executed, the same approval cannot run it again.
	 *
	 * @param string $approval_id Request id.
	 */
	public static function consume( string $approval_id ): void {
		delete_option( self::PREFIX . $approval_id );
		delete_option( self::PREFIX . $approval_id . self::CLAIM_SUFFIX );
		// One made before records moved to options.
		delete_transient( self::PREFIX . $approval_id );
		self::index_remove( $approval_id );
	}

	/**
	 * Settle that this request to the site, and no other running at the same
	 * moment, moves a held call on from where it is (pending, or approved but
	 * not yet run). Two clicks on Approve, or a click and wp_approval_check,
	 * can each read the call as pending before either saves; reading and then
	 * saving cannot tell them apart, so each would run it.
	 *
	 * The first to insert the call's claim row wins: the database refuses a
	 * second row with the same name, whatever any cache holds. This is the
	 * lock WordPress's own upgrader takes (WP_Upgrader::create_lock()). The
	 * row is never released, since a call moves on only once; it carries the
	 * call's expiry, so the sweep deletes it like any other record, and
	 * consume() removes it with the call.
	 *
	 * @param string $approval_id Request id.
	 */
	private static function take_claim( string $approval_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::PREFIX . $approval_id . self::CLAIM_SUFFIX,
				maybe_serialize( array( '_expires' => time() + self::TTL ) )
			)
		);

		return 1 === (int) $inserted;
	}

	/**
	 * Store a record with its expiry.
	 *
	 * @param string               $name  Option name.
	 * @param array<string, mixed> $value Record.
	 * @param int                  $ttl   Seconds it lives.
	 */
	private static function store( string $name, array $value, int $ttl ): void {
		$value['_expires'] = time() + $ttl;

		update_option( $name, $value, false );
	}

	/**
	 * A stored record, or null when there is none or it has expired (then
	 * it is deleted). A record kept as a transient by an earlier build is
	 * still read, so a request made just before an update can be decided.
	 *
	 * @param string $name Option name.
	 * @return array<string, mixed>|null
	 */
	private static function load( string $name ): ?array {
		$value = get_option( $name, null );

		if ( ! is_array( $value ) ) {
			$legacy = get_transient( $name );

			return is_array( $legacy ) ? $legacy : null;
		}

		if ( (int) ( $value['_expires'] ?? 0 ) <= time() ) {
			delete_option( $name );
			return null;
		}

		unset( $value['_expires'] );

		return $value;
	}

	/**
	 * Delete expired records nobody will read again (an approval link never
	 * opened, a trace a day old), at most once an hour.
	 */
	private static function sweep(): void {
		global $wpdb;

		if ( false !== get_transient( self::SWEPT ) ) {
			return;
		}
		set_transient( self::SWEPT, 1, HOUR_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s LIMIT %d",
				$wpdb->esc_like( self::PREFIX ) . '%',
				$wpdb->esc_like( self::TRACE_PREFIX ) . '%',
				self::SWEEP_LIMIT
			)
		);

		foreach ( $names as $name ) {
			// load() deletes it when it has expired.
			self::load( (string) $name );
		}
	}

	/**
	 * Pending requests, newest first, optionally limited to one MCP user.
	 *
	 * Reads the index and then each live record, so expired entries disappear
	 * on their own rather than needing a scheduled sweep.
	 *
	 * @param int $user_id Owner filter, or 0 for all.
	 * @return array<int, array<string, mixed>> Each entry carries its `id`.
	 */
	public static function pending( int $user_id = 0 ): array {
		$out     = array();
		$index   = self::index();
		$stale   = array();
		$order   = array();

		foreach ( $index as $approval_id => $_meta ) {
			$session = self::get( (string) $approval_id );

			if ( null === $session ) {
				// The record's transient has lapsed. Without this the index
				// keeps the dead row until the next request is created, which
				// on a quiet site may be never.
				$stale[] = (string) $approval_id;
				continue;
			}

			if ( 'pending' !== ( $session['status'] ?? '' ) ) {
				continue;
			}

			if ( $user_id > 0 && (int) ( $session['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}

			$session['id'] = (string) $approval_id;
			$out[]         = $session;

			$order[ $session['id'] ] = count( $order );
		}

		// Only write when something actually rotted, so listing stays a read.
		if ( ! empty( $stale ) ) {
			foreach ( $stale as $dead ) {
				unset( $index[ $dead ] );
			}
			self::index_save( $index );
		}

		// Several asked for in the same second keep the order they came in, so
		// the list read backwards is the order the assistant meant.
		usort(
			$out,
			static function ( array $a, array $b ) use ( $order ): int {
				$newer = (int) ( $b['created'] ?? 0 ) <=> (int) ( $a['created'] ?? 0 );

				return 0 !== $newer ? $newer : $order[ $b['id'] ] <=> $order[ $a['id'] ];
			}
		);

		return $out;
	}

	/**
	 * Whether an id looks like one we minted (cheap check before any I/O).
	 *
	 * @param string $approval_id Candidate id.
	 */
	public static function is_valid_id( string $approval_id ): bool {
		return (bool) preg_match( '/^apr_[a-f0-9]{18}$/', $approval_id );
	}

	/**
	 * Seconds left before a request expires (0 when already past).
	 *
	 * @param array<string, mixed> $session Request data.
	 */
	public static function seconds_left( array $session ): int {
		$created   = isset( $session['created'] ) ? (int) $session['created'] : 0;
		$remaining = ( $created + self::TTL ) - time();

		return max( 0, $remaining );
	}

	/**
	 * The pending-request index.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function index(): array {
		$index = get_option( self::INDEX_OPTION, array() );

		return is_array( $index ) ? $index : array();
	}

	/**
	 * Write the index back. Always autoload-off: this option is read only by
	 * the approval screen and the approval tools, never on a front-end request.
	 *
	 * @param array<string, array<string, mixed>> $index Index.
	 */
	private static function index_save( array $index ): void {
		update_option( self::INDEX_OPTION, $index, false );
	}

	/**
	 * Add a request to the index, pruning expired and excess entries.
	 *
	 * @param string               $approval_id Request id.
	 * @param array<string, mixed> $session     Request data.
	 */
	private static function index_add( string $approval_id, array $session ): void {
		$index  = self::index();
		$cutoff = time() - self::TTL;

		foreach ( $index as $id => $meta ) {
			if ( (int) ( $meta['created'] ?? 0 ) < $cutoff ) {
				unset( $index[ $id ] );
			}
		}

		$index[ $approval_id ] = array(
			'tool'    => (string) ( $session['tool'] ?? '' ),
			'user_id' => (int) ( $session['user_id'] ?? 0 ),
			'created' => (int) ( $session['created'] ?? time() ),
			'status'  => 'pending',
		);

		if ( count( $index ) > self::MAX_INDEX ) {
			uasort(
				$index,
				static function ( array $a, array $b ): int {
					return (int) ( $a['created'] ?? 0 ) <=> (int) ( $b['created'] ?? 0 );
				}
			);
			$index = array_slice( $index, -self::MAX_INDEX, null, true );
		}

		self::index_save( $index );
	}

	/**
	 * Reflect a decision in the index.
	 *
	 * @param string $approval_id Request id.
	 * @param string $status      New status.
	 */
	private static function index_update_status( string $approval_id, string $status ): void {
		$index = self::index();

		if ( ! isset( $index[ $approval_id ] ) ) {
			return;
		}

		$index[ $approval_id ]['status'] = $status;
		self::index_save( $index );
	}

	/**
	 * Drop a request from the index.
	 *
	 * @param string $approval_id Request id.
	 */
	private static function index_remove( string $approval_id ): void {
		$index = self::index();

		if ( ! isset( $index[ $approval_id ] ) ) {
			return;
		}

		unset( $index[ $approval_id ] );
		self::index_save( $index );
	}
}
