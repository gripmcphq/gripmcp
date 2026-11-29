<?php
/**
 * Storage for progress-card tasks.
 *
 * A task is one request the person made ("sales for the last 45 days and the
 * best sellers"). The assistant opens it with wp_task_start, every GripMCP
 * call it makes afterwards is recorded as a step, and wp_task_finish closes it
 * with the outcome. The progress card polls the task through wp_task_status,
 * which is how one card keeps updating for the whole request instead of a new
 * card appearing for every tool call.
 *
 * Each task is one row in the options table, read and written with direct
 * queries. Tool calls and card polls arrive as separate, sometimes parallel
 * requests, and the object cache (persistent or per-request) would otherwise
 * hand one of them a stale copy and lose another's step. Writes happen under
 * a MySQL named lock for the same reason.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tasks;

defined( 'ABSPATH' ) || exit;

final class Task_Store {

	/**
	 * Tool group of the task tools. Like the approval tools, they follow their
	 * feature switch rather than the group toggles.
	 */
	public const GROUP = 'tasks';

	/**
	 * Option-name prefix of a task row.
	 */
	private const PREFIX = 'gripmcp_task_';

	/**
	 * Option-name prefix of a user's active-task pointer.
	 */
	private const ACTIVE = 'gripmcp_task_active_';

	/**
	 * Seconds without activity after which an unfinished task counts as done.
	 * Covers an assistant that never calls wp_task_finish.
	 */
	public const AUTO_DONE = 120;

	/**
	 * Seconds after the last activity during which new steps still join the
	 * task (and reopen one that was only finished by the idle rule). An
	 * assistant writing a long file can go quiet for minutes mid-task.
	 */
	public const REOPEN = 600;

	/**
	 * A step still "running" after this long was cut off (a fatal, a timeout)
	 * and is reported as failed.
	 */
	private const STUCK = 900;

	/**
	 * Steps kept per task. Older ones are dropped; the total is still counted.
	 */
	private const MAX_STEPS = 30;

	/**
	 * Tasks are kept this long so a reopened conversation still shows them.
	 */
	private const KEEP = 604800; // 7 days.

	/**
	 * Start a task for a user, closing whatever task that connection had
	 * open. Another chat signed in as the same account keeps its own card.
	 *
	 * @param int    $user_id    User id.
	 * @param string $title      What the person asked, in their words.
	 * @param string $connection Request_Context::connection_key(); the user id when ''.
	 * @return array<string, mixed> The new task.
	 */
	public static function create( int $user_id, string $title, string $connection = '' ): array {
		$connection = '' !== $connection ? $connection : (string) $user_id;
		self::purge();

		$now  = time();
		$task = array(
			'id'          => 't_' . bin2hex( random_bytes( 8 ) ),
			'user_id'     => $user_id,
			'title'       => $title,
			'status'      => 'running',
			'started_at'  => $now,
			'updated_at'  => $now,
			'finished_at' => 0,
			'steps'       => array(),
			'steps_total' => 0,
			'result'      => null,
			'superseded'  => '',
		);

		$previous = self::active_id( $connection );
		if ( '' !== $previous ) {
			self::mutate(
				$previous,
				static function ( array $old ) use ( $task, $now ): array {
					if ( 'running' === $old['status'] ) {
						// A task with work on it is complete as far as anyone will
						// know; an empty one was simply replaced.
						$old['status']      = empty( $old['steps'] ) ? 'superseded' : 'done';
						$old['finished_at'] = $now;
						$old['superseded']  = $task['id'];
					}
					return $old;
				}
			);
		}

		self::write( $task['id'], $task );
		self::write_raw( self::ACTIVE . $connection, $task['id'] );

		return $task;
	}

	/**
	 * Load a task, or null when it does not exist or belongs to someone else.
	 *
	 * @param string $id      Task id.
	 * @param int    $user_id User id the task must belong to.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id, int $user_id ): ?array {
		$task = self::read( $id );
		if ( null === $task || (int) $task['user_id'] !== $user_id ) {
			return null;
		}
		return $task;
	}

	/**
	 * The task new steps should join for this connection, or '' when there is
	 * none: no task, finished by the assistant, replaced, or quiet for too long.
	 *
	 * @param string $connection Request_Context::connection_key().
	 */
	public static function recording_id( string $connection ): string {
		$id = self::active_id( $connection );
		if ( '' === $id ) {
			return '';
		}

		$task = self::read( $id );
		if ( null === $task || 'running' !== $task['status'] ) {
			return '';
		}

		return ( time() - (int) $task['updated_at'] ) < self::REOPEN ? $id : '';
	}

	/**
	 * The connection's most recent task id whatever its state, or ''. Used to
	 * finish a card the idle rule already counted as done.
	 *
	 * @param string $connection Request_Context::connection_key().
	 */
	public static function current_id( string $connection ): string {
		return self::active_id( $connection );
	}

	/**
	 * Add a running step and return its number, or 0 if the task is gone.
	 *
	 * Consecutive calls of the same tool with the same arguments (an assistant
	 * polling wp_approval_check or an upload) update one step instead of
	 * piling up identical rows.
	 *
	 * @param string               $id   Task id.
	 * @param array<string, mixed> $step tool, label, detail, sig.
	 */
	public static function begin_step( string $id, array $step ): int {
		$number = 0;

		self::mutate(
			$id,
			static function ( array $task ) use ( $step, &$number ): array {
				$now  = time();
				$last = empty( $task['steps'] ) ? null : $task['steps'][ count( $task['steps'] ) - 1 ];

				if ( null !== $last && $last['sig'] === $step['sig'] && 'running' !== $last['status'] ) {
					$index                             = count( $task['steps'] ) - 1;
					$task['steps'][ $index ]['status'] = 'running';
					$task['steps'][ $index ]['start']  = $now;
					$task['steps'][ $index ]['times']  = (int) $last['times'] + 1;
					$number                            = (int) $last['n'];
				} else {
					$number          = (int) $task['steps_total'] + 1;
					$task['steps'][] = array(
						'n'        => $number,
						'tool'     => (string) $step['tool'],
						'label'    => (string) $step['label'],
						'detail'   => (string) $step['detail'],
						'sig'      => (string) $step['sig'],
						'status'   => 'running',
						'start'    => $now,
						'ms'       => 0,
						'summary'  => '',
						'link'     => '',
						'approval' => '',
						'times'    => 1,
					);
					$task['steps_total'] = $number;

					if ( count( $task['steps'] ) > self::MAX_STEPS ) {
						$task['steps'] = array_slice( $task['steps'], -self::MAX_STEPS );
					}
				}

				$task['updated_at'] = $now;
				return $task;
			}
		);

		return $number;
	}

	/**
	 * Record how a step ended.
	 *
	 * @param string               $id     Task id.
	 * @param int                  $number Step number from begin_step().
	 * @param array<string, mixed> $end    status (done|failed|waiting), ms, summary, link, approval.
	 */
	public static function end_step( string $id, int $number, array $end ): void {
		self::mutate(
			$id,
			static function ( array $task ) use ( $number, $end ): array {
				foreach ( $task['steps'] as $i => $step ) {
					if ( (int) $step['n'] !== $number ) {
						continue;
					}
					$task['steps'][ $i ]['status']   = (string) $end['status'];
					$task['steps'][ $i ]['ms']       = (int) ( $end['ms'] ?? 0 );
					$task['steps'][ $i ]['summary']  = (string) ( $end['summary'] ?? '' );
					$task['steps'][ $i ]['link']     = (string) ( $end['link'] ?? '' );
					$task['steps'][ $i ]['approval'] = (string) ( $end['approval'] ?? '' );
				}
				$task['updated_at'] = time();
				return $task;
			}
		);
	}

	/**
	 * Settle a step that was held for approval, once the approved call ran.
	 * Looks only at the requester's current task.
	 *
	 * @param int    $user_id     Requester.
	 * @param string $approval_id Approval id.
	 * @param string $status      done|failed.
	 * @param string $summary     Result line.
	 * @param int    $ms          Duration.
	 */
	public static function settle_approval( int $user_id, string $approval_id, string $status, string $summary, int $ms ): void {
		// The card the call was held on, which need not be the newest one:
		// the person may have started another request, or another chat, since.
		$id = '' !== $approval_id ? self::holding( $user_id, $approval_id ) : '';
		if ( '' === $id ) {
			return;
		}

		self::mutate(
			$id,
			static function ( array $task ) use ( $approval_id, $status, $summary, $ms ): array {
				foreach ( $task['steps'] as $i => $step ) {
					if ( $step['approval'] === $approval_id ) {
						$task['steps'][ $i ]['status']  = $status;
						$task['steps'][ $i ]['summary'] = $summary;
						$task['steps'][ $i ]['ms']      = $ms;
						$task['steps'][ $i ]['link']    = '';
						$task['updated_at']             = time();
					}
				}
				return $task;
			}
		);
	}

	/**
	 * Close a task with the outcome the assistant reports.
	 *
	 * @param string               $id     Task id.
	 * @param string               $status done|failed.
	 * @param array<string, mixed> $result summary, highlights, next, links.
	 * @return array<string, mixed>|null The task, or null if it is gone.
	 */
	public static function finish( string $id, string $status, array $result ): ?array {
		return self::mutate(
			$id,
			static function ( array $task ) use ( $status, $result ): array {
				$now                 = time();
				$task['status']      = $status;
				$task['result']      = $result;
				$task['finished_at'] = $now;
				$task['updated_at']  = $now;
				return $task;
			}
		);
	}

	/**
	 * The task as the card sees it, with the phase worked out for right now.
	 *
	 * @param array<string, mixed> $task Task.
	 * @return array<string, mixed>
	 */
	public static function snapshot( array $task ): array {
		$now   = time();
		$steps = array();
		$busy  = false;

		foreach ( (array) $task['steps'] as $step ) {
			$status = (string) $step['status'];
			$ms     = (int) $step['ms'];

			if ( 'running' === $status ) {
				if ( ( $now - (int) $step['start'] ) > self::STUCK ) {
					$status = 'failed';
				} else {
					$busy = true;
					$ms   = ( $now - (int) $step['start'] ) * 1000;
				}
			}

			$steps[] = array(
				'n'       => (int) $step['n'],
				'tool'    => (string) $step['tool'],
				'label'   => (string) $step['label'],
				'detail'  => (string) $step['detail'],
				'status'  => $status,
				'ms'      => $ms,
				'summary' => (string) $step['summary'],
				'link'    => (string) $step['link'],
				'times'   => (int) $step['times'],
			);
		}

		$status = (string) $task['status'];
		$idle   = $now - (int) $task['updated_at'];
		$auto   = false;

		if ( 'running' === $status ) {
			if ( $busy ) {
				$phase = 'working';
			} elseif ( $idle >= self::AUTO_DONE ) {
				$phase = 'done';
				$auto  = true;
			} else {
				$phase = empty( $steps ) ? 'starting' : 'thinking';
			}
		} else {
			$phase = $status; // done | failed | superseded.
		}

		return array(
			'task_id'       => (string) $task['id'],
			'title'         => (string) $task['title'],
			'phase'         => $phase,
			'auto_finished' => $auto,
			'reopen_until'  => $auto ? (int) $task['updated_at'] + self::REOPEN : 0,
			'started_at'    => (int) $task['started_at'],
			'finished_at'   => (int) $task['finished_at'],
			'updated_at'    => (int) $task['updated_at'],
			'now'           => $now,
			'steps'         => $steps,
			'steps_total'   => (int) $task['steps_total'],
			'result'        => $task['result'],
			'superseded_by' => (string) $task['superseded'],
			'site'          => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ),
		);
	}

	/**
	 * Whether a string looks like a task id.
	 *
	 * @param string $id Candidate.
	 */
	public static function is_valid_id( string $id ): bool {
		return 1 === preg_match( '/^t_[0-9a-f]{16}$/', $id );
	}

	/* ---------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------- */

	/**
	 * The connection's most recent task id, or ''.
	 *
	 * @param string $connection Request_Context::connection_key(), or a user id.
	 */
	private static function active_id( string $connection ): string {
		$id = (string) self::read_raw( self::ACTIVE . $connection );
		return self::is_valid_id( $id ) ? $id : '';
	}

	/**
	 * The id of the user's task that holds a step waiting on this approval,
	 * or ''.
	 *
	 * @param int    $user_id     User id.
	 * @param string $approval_id Approval id.
	 */
	private static function holding( int $user_id, string $approval_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s ORDER BY option_id DESC LIMIT 5",
				$wpdb->esc_like( self::PREFIX . 't_' ) . '%',
				'%' . $wpdb->esc_like( '"' . $approval_id . '"' ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$id   = substr( (string) $name, strlen( self::PREFIX ) );
			$task = self::is_valid_id( $id ) ? self::read( $id ) : null;

			if ( null !== $task && (int) $task['user_id'] === $user_id ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Read-modify-write one task under its lock.
	 *
	 * @param string   $id     Task id.
	 * @param callable $change fn( array $task ): array.
	 * @return array<string, mixed>|null The task after the change, or null.
	 */
	private static function mutate( string $id, callable $change ): ?array {
		$locked = self::lock( $id );

		try {
			$task = self::read( $id );
			if ( null === $task ) {
				return null;
			}
			$task = $change( $task );
			self::write( $id, $task );
			return $task;
		} finally {
			if ( $locked ) {
				self::unlock( $id );
			}
		}
	}

	/**
	 * Load and decode a task row.
	 *
	 * @param string $id Task id.
	 * @return array<string, mixed>|null
	 */
	private static function read( string $id ): ?array {
		if ( ! self::is_valid_id( $id ) ) {
			return null;
		}

		$raw = self::read_raw( self::PREFIX . $id );
		if ( null === $raw ) {
			return null;
		}

		$task = json_decode( $raw, true );
		return is_array( $task ) && isset( $task['id'], $task['steps'] ) ? $task : null;
	}

	/**
	 * Encode and store a task row.
	 *
	 * @param string               $id   Task id.
	 * @param array<string, mixed> $task Task.
	 */
	private static function write( string $id, array $task ): void {
		$json = wp_json_encode( $task, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false !== $json ) {
			self::write_raw( self::PREFIX . $id, $json );
		}
	}

	/**
	 * Read one option row straight from the database.
	 *
	 * @param string $name Option name.
	 */
	private static function read_raw( string $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Insert or replace one option row (never autoloaded).
	 *
	 * @param string $name  Option name.
	 * @param string $value Value.
	 */
	private static function write_raw( string $name, string $value ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				$name,
				$value
			)
		);
	}

	/**
	 * Drop tasks older than KEEP. Runs when a task is created, which is rare
	 * enough that a scan of the task rows costs nothing that matters.
	 */
	private static function purge(): void {
		global $wpdb;

		$like = $wpdb->esc_like( self::PREFIX . 't_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like ), ARRAY_A );

		$cutoff = time() - self::KEEP;
		foreach ( (array) $rows as $row ) {
			$task = json_decode( (string) $row['option_value'], true );
			if ( ! is_array( $task ) || (int) ( $task['updated_at'] ?? 0 ) < $cutoff ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->options, array( 'option_name' => (string) $row['option_name'] ) );
			}
		}

		// Each chat session keeps a pointer to its card. Once the card is
		// gone, so is the pointer.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE a FROM {$wpdb->options} a LEFT JOIN {$wpdb->options} t ON t.option_name = CONCAT( %s, a.option_value ) WHERE a.option_name LIKE %s AND t.option_id IS NULL",
				self::PREFIX,
				$wpdb->esc_like( self::ACTIVE ) . '%'
			)
		);
	}

	/**
	 * Take the task's named lock, waiting up to three seconds. Best effort: a
	 * database without GET_LOCK (SQLite) just runs unlocked.
	 *
	 * @param string $id Task id.
	 */
	private static function lock( string $id ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $id ), 3 ) );
		$wpdb->suppress_errors( $suppress );

		return '1' === (string) $got;
	}

	/**
	 * Release the task's named lock.
	 *
	 * @param string $id Task id.
	 */
	private static function unlock( string $id ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $id ) ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Lock names are global to the database server, so they carry this site's
	 * database and table prefix as well as the task id.
	 *
	 * @param string $id Task id.
	 */
	private static function lock_name( string $id ): string {
		global $wpdb;
		return 'gripmcp_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $id );
	}
}
