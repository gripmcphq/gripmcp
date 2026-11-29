<?php
/**
 * Support report.
 *
 * One block of plain text a site owner copies from the Activity tab and pastes
 * into an email to support: versions, the site's setup, the GripMCP settings
 * that differ from the defaults and the newest failures, connection events,
 * crashes and error lines. It holds only what helps find a cause, so a section
 * with nothing to say is left out. It is built when the page loads and only
 * ever leaves the site by the owner's own copy and paste; nothing here sends
 * anything.
 *
 * What GripMCP finds comes in two kinds. Blockers are settings or server
 * faults that stop every app for certain, and the screen shows each one where
 * its fix is. Observations (refusals, failed calls, crashes, error lines) are
 * leads, not verdicts: a scanner can cause a refusal, and a failed call can be
 * the assistant's own mistake. They go in the report for support only, so the
 * owner is never told their site is broken on a guess.
 *
 * It holds what a support reply needs and nothing that identifies a person: no
 * user names, e-mail addresses, IP addresses or tokens. The plugin list is in
 * it, and the email's greeting names the site, which is why the screen asks
 * the owner to read it before sending.
 *
 * The report is in English whatever the site's language, so support can read
 * every report the same way.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Admin;

use GripMCP\Licensing\Plans;
use GripMCP\OAuth\Storage;
use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Settings;
use GripMCP\Support\Debug_Logging;
use GripMCP\Transport\Header_Check;
use GripMCP\Transport\Short_Endpoint;

defined( 'ABSPATH' ) || exit;

final class Support_Report {

	/** The server passes the Authorization header on (tested). */
	public const HEADER_PASSES = 'passes';

	/** The server removes the Authorization header (tested). */
	public const HEADER_STRIPPED = 'stripped';

	/** Not tested, but an app got a token and its requests arrive without one. */
	public const HEADER_LIKELY_STRIPPED = 'likely_stripped';

	/** Not tested, and nothing in the log points to a problem. */
	public const HEADER_UNTESTED = 'untested';

	/** Bytes read from the end of each error log. */
	private const SITE_LOG_TAIL_BYTES = 65536;

	/** Distinct error lines kept from all the logs together, newest. */
	private const ERROR_LINES = 10;

	/** Failed tool calls kept, newest. */
	private const FAILED_CALLS = 5;

	/** Connection events kept, newest. */
	private const EVENTS = 10;

	/** Crashes kept, newest. */
	private const CRASHES = 3;

	/** Longest line kept from any log or message. */
	private const MAX_LINE = 400;

	/** Where the copied problem email is addressed. */
	private const SUPPORT_EMAIL = 'support@gripmcp.com';

	/** Explorer's support: a new topic on the plugin's WordPress.org forum. */
	public const FORUM_URL = 'https://wordpress.org/support/plugin/gripmcp/#new-topic-0';

	/**
	 * Where the email takes the owner's own description. The screen puts what
	 * they typed in its place; the report never contains these braces.
	 */
	public const DESCRIPTION_SLOT = '{{what_happened}}';

	/**
	 * Refusal reasons a stranger can cause with any made-up token, so the
	 * report says they need not come from an app.
	 */
	private const STRANGER_REFUSALS = array( 'access_token_rejected', 'non_oauth_credential' );

	/**
	 * Token refusals anyone can cause without holding a code or token. They
	 * are noticed only when they name an app someone approved here; anyone
	 * can register an app, or copy a real app's public client id. The raw
	 * Connection diagnostics section still lists every one.
	 */
	private const UNPROVEN_REFUSALS = array( 'unsupported_grant_type', 'no_code', 'code_not_found_or_expired', 'no_refresh_token', 'refresh_token_unknown' );

	/**
	 * Words after "token:" or "password:" that describe a value rather than
	 * being one ("Invalid token: expired"), so they stay readable.
	 */
	private const STATUS_WORDS = array( 'expired', 'missing', 'invalid', 'revoked', 'rejected', 'required', 'unknown', 'empty', 'none', 'null', 'true', 'false', 'yes', 'no', 'on', 'off', 'not', 'denied', 'mismatch', 'bearer', 'basic', '[hidden]' );

	private Settings $settings;

	/** One of the HEADER_* states. */
	private string $header;

	private ?Storage $storage;

	/**
	 * Approved-client lookups already made.
	 *
	 * @var array<string, bool>
	 */
	private array $clients = array();

	/**
	 * Error entries already read, for observations() and error_logs().
	 *
	 * @var array<int, array{time: int, head: string, gripmcp: bool}>|null
	 */
	private ?array $entries = null;

	/**
	 * @param Settings     $settings Settings.
	 * @param string       $header   One of the HEADER_* states, from header_state().
	 * @param Storage|null $storage  OAuth storage, to tell an approved app from a stranger.
	 */
	public function __construct( Settings $settings, string $header = self::HEADER_UNTESTED, ?Storage $storage = null ) {
		$this->settings = $settings;
		$this->header   = $header;
		$this->storage  = $storage;
	}

	/**
	 * The address the copied problem email is written to. The report is never
	 * sent from the site: the person pastes it into their own email.
	 */
	public static function support_email(): string {
		/**
		 * Filters the address problem reports are addressed to, for a site
		 * that resells or supports GripMCP itself.
		 *
		 * @param string $email Support address.
		 */
		$email = sanitize_email( (string) apply_filters( 'gripmcp/support_email', self::SUPPORT_EMAIL ) );

		return is_email( $email ) ? $email : self::SUPPORT_EMAIL;
	}

	/**
	 * Whether problems are reported on the WordPress.org forum rather than by
	 * email. The forum supports the free plugin from WordPress.org, so it is
	 * used there, once WordPress.org lists the plugin: before that the forum
	 * does not exist. The paid version gets email on every plan, Explorer
	 * included when its licence has ended, and so does a site that sends
	 * reports to its own address.
	 */
	public static function uses_forum(): bool {
		return Plans::EXPLORER === Plans::current()
			&& ! Plans::is_paid_version()
			&& self::SUPPORT_EMAIL === self::support_email()
			&& self::listed_on_org();
	}

	/**
	 * Whether WordPress.org lists GripMCP, so its support forum exists.
	 * WordPress's own update check asks WordPress.org about every installed
	 * plugin and keeps the answers for those it knows, with an id of
	 * "w.org/plugins/<slug>", in the update_plugins transient. Before the
	 * first check, or where a site blocks it, the answer is no.
	 */
	private static function listed_on_org(): bool {
		$updates = get_site_transient( 'update_plugins' );

		if ( ! is_object( $updates ) ) {
			return false;
		}

		foreach ( array( 'response', 'no_update' ) as $list ) {
			$entry = isset( $updates->{$list} ) && is_array( $updates->{$list} ) ? ( $updates->{$list}[ GRIPMCP_BASENAME ] ?? null ) : null;
			$id    = is_object( $entry ) ? ( $entry->id ?? '' ) : ( is_array( $entry ) ? ( $entry['id'] ?? '' ) : '' );

			if ( 'w.org/plugins/gripmcp' === $id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether apps' Authorization header reaches WordPress, as one of the
	 * HEADER_* states. The GripMCP screen tests it from the browser
	 * (Header_Check).
	 * Where it cannot, the log decides: an app was issued a token, no request
	 * has signed in since, and requests keep arriving with no header. A
	 * header-less request on its own proves nothing; every app's first one
	 * has none, and so does a browser or a scanner.
	 *
	 * @param array<int, array<string, mixed>> $oauth_log Event log, newest first.
	 */
	public static function header_state( array $oauth_log ): string {
		$tested = Header_Check::status();
		if ( Header_Check::PASSES === $tested ) {
			return self::HEADER_PASSES;
		}
		if ( Header_Check::STRIPPED === $tested ) {
			return self::HEADER_STRIPPED;
		}

		$signed_in = Header_Check::last_signed_in();
		$refused   = false;

		foreach ( $oauth_log as $entry ) {
			$when = strtotime( (string) ( $entry['time'] ?? '' ) . ' UTC' );
			if ( false === $when || $when <= $signed_in ) {
				break;
			}
			if ( 'token_issued' === ( $entry['event'] ?? '' ) ) {
				return $refused ? self::HEADER_LIKELY_STRIPPED : self::HEADER_UNTESTED;
			}
			if ( 'no_authorization_header' === ( $entry['reason'] ?? '' ) ) {
				$refused = true;
			}
		}

		return self::HEADER_UNTESTED;
	}

	/**
	 * Whether a header state means apps are being refused for it.
	 *
	 * @param string $state One of the HEADER_* states.
	 */
	public static function header_is_stripped( string $state ): bool {
		return self::HEADER_STRIPPED === $state || self::HEADER_LIKELY_STRIPPED === $state;
	}

	/**
	 * A failure, for the email: its kind, message and place, without the
	 * server's folder names.
	 *
	 * @param \Throwable $e Failure.
	 */
	public static function failure( \Throwable $e ): string {
		return self::mask( get_class( $e ) . ': ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')' );
	}

	/**
	 * Everything the screen needs from the report: the blockers, for the
	 * places their fixes are, and the email's subject and body around the
	 * report. Each part, and each section of the report, is built on its own,
	 * so one that fails costs only itself and says why, and there is always an
	 * email to copy.
	 *
	 * @param array<int, array<string, mixed>> $logs        Recent tool-call rows, newest first.
	 * @param array<int, array<string, mixed>> $oauth_log   Connection event log, newest first.
	 * @param array<int, array<string, mixed>> $connections Connected apps.
	 * @param array<int, array<string, mixed>> $tokens      Access-token metadata.
	 * @return array{blockers: array<string, array{title: string, detail: string}>, subject: string, body: string}
	 */
	public function compose( array $logs, array $oauth_log, array $connections, array $tokens ): array {
		try {
			$blockers = $this->blockers( $tokens );
		} catch ( \Throwable $e ) {
			$blockers = array();
		}

		return array(
			'blockers' => $blockers,
			'subject'  => self::subject(),
			'body'     => self::frame( $this->build( $logs, $oauth_log, $connections, $tokens ) ),
		);
	}

	/**
	 * The email's subject: the plan and the site, so support can answer each
	 * plan in its own time. The screen adds the first words of the owner's
	 * description, never a guess of GripMCP's, so support starts from what the
	 * owner saw. A forum topic is public, so its title is those words alone.
	 */
	public static function subject(): string {
		if ( self::uses_forum() ) {
			return '';
		}

		return 'GripMCP ' . Plans::label( Plans::current() ) . ' support (' . (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ')';
	}

	/**
	 * Build the report: only what helps find the cause. A section with
	 * nothing to say is left out, settings are listed only where they differ
	 * from the defaults, and the logs give their newest few distinct lines.
	 *
	 * @param array<int, array<string, mixed>> $logs        Recent tool-call rows, newest first.
	 * @param array<int, array<string, mixed>> $oauth_log   Connection event log, newest first.
	 * @param array<int, array<string, mixed>> $connections Connected apps.
	 * @param array<int, array<string, mixed>> $tokens      Access-token metadata.
	 */
	public function build( array $logs, array $oauth_log, array $connections, array $tokens ): string {
		$sections = array(
			'GripMCP support report' => function (): array {
				return $this->versions();
			},
			'Setup problems'         => function () use ( $tokens ): array {
				return self::listed( $this->blockers( $tokens ) );
			},
			'Noticed by GripMCP'     => function () use ( $logs, $oauth_log ): array {
				return self::listed( $this->observations( $logs, $oauth_log ) );
			},
			'Site'                   => function (): array {
				return $this->site();
			},
			'GripMCP settings'       => function () use ( $connections, $tokens ): array {
				return $this->gripmcp( $connections, $tokens );
			},
			'Failed tool calls'      => function () use ( $logs ): array {
				return $this->failed_calls( $logs );
			},
			'Connection events'      => function () use ( $oauth_log ): array {
				return $this->connection_events( $oauth_log );
			},
			'Crashes'                => function (): array {
				return $this->crashes();
			},
			'Error logs'             => function (): array {
				return $this->error_logs();
			},
		);

		$out = array();
		foreach ( $sections as $title => $section ) {
			// One section that trips (a host that hides a setting, a plugin
			// that breaks a WordPress function) must not cost the others.
			try {
				$lines = $section();
			} catch ( \Throwable $e ) {
				$lines = array( 'Could not be read: ' . self::failure( $e ) );
			}
			if ( empty( $lines ) ) {
				continue;
			}

			$out[] = '## ' . $title;
			foreach ( $lines as $line ) {
				$out[] = $line;
			}
			$out[] = '';
		}

		return rtrim( implode( "\n", $out ) ) . "\n";
	}

	/**
	 * Settings and server faults that stop apps for certain, keyed by what
	 * they are, so the screen shows each one where its fix is: endpoint_off,
	 * https, header, no_sign_in, no_registration, subfolder, no_groups. Each
	 * holds a short title and one sentence for support, in English like the
	 * rest of the report; the screen says it in the site's own language.
	 * Nothing here is a guess from the logs, apart from the header when the
	 * site cannot test itself (see header_state()).
	 *
	 * @param array<int, array<string, mixed>> $tokens Access-token metadata.
	 * @return array<string, array{title: string, detail: string}>
	 */
	public function blockers( array $tokens ): array {
		$s        = $this->settings->all();
		$blockers = array();
		$add      = static function ( string $key, string $title, string $detail ) use ( &$blockers ): void {
			$blockers[ $key ] = array(
				'title'  => $title,
				'detail' => $detail,
			);
		};

		// Nothing can connect at all.
		if ( empty( $s['enabled'] ) ) {
			$add( 'endpoint_off', 'The endpoint is switched off', 'The switch at the top of the GripMCP screen is off, so every app is refused.' );
		}
		if ( ! empty( $s['require_https'] ) && ! is_ssl() ) {
			$add( 'https', 'The site is not on HTTPS', 'Require HTTPS is on but the site is served over plain HTTP, so the endpoint refuses connections.' );
		}
		if ( self::HEADER_STRIPPED === $this->header ) {
			$add( 'header', 'The server removes the Authorization header', 'GripMCP sent the site a test request with the header and it did not reach WordPress, so every app is refused however good its token. The .htaccess fix on the Activity tab usually solves it.' );
		} elseif ( self::HEADER_LIKELY_STRIPPED === $this->header ) {
			$add( 'header', 'The server probably removes the Authorization header', 'An app was given a token, but its requests reach WordPress without the header and none has signed in since. The .htaccess fix on the Activity tab usually solves it.' );
		}

		if ( empty( $s['oauth_enabled'] ) && 0 === $this->live_tokens( $tokens ) ) {
			$add( 'no_sign_in', 'No way to sign in', 'One-click connect is off and there are no access tokens, so no app can sign in.' );
		} elseif ( ! empty( $s['oauth_enabled'] ) && ! $this->settings->dcr_allowed() ) {
			$add( 'no_registration', 'New apps cannot register', 'Let new apps register is off, so one-click connect fails for any app that is not already connected.' );
		}

		$path = self::subfolder();
		if ( '' !== $path && ! empty( $s['oauth_enabled'] ) ) {
			$add( 'subfolder', 'WordPress is in a subfolder', 'The site lives at /' . $path . '/, and one-click connect needs the site at the root of its domain. An access token works instead.' );
		}

		// Connected, but cannot do anything.
		if ( empty( $s['enabled_groups'] ) ) {
			$add( 'no_groups', 'Every tool group is off', 'Apps can connect but see no tools at all.' );
		}

		return $blockers;
	}

	/**
	 * The folder WordPress lives in below its domain ("blog"), or '' at the
	 * root.
	 */
	public static function subfolder(): string {
		return trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	}

	/**
	 * What GripMCP noticed in the logs, for support to weigh: refusals since
	 * the last sign-in, failed calls, crashes, error lines and a low memory
	 * limit. Each is a title and one sentence. None of it is shown to the
	 * owner as a problem, since none of it proves one on its own.
	 *
	 * @param array<int, array<string, mixed>> $logs      Recent tool-call rows, newest first.
	 * @param array<int, array<string, mixed>> $oauth_log Connection event log, newest first.
	 * @return array<int, array{title: string, detail: string}>
	 */
	public function observations( array $logs, array $oauth_log ): array {
		$found = array();
		$add   = static function ( string $title, string $detail ) use ( &$found ): void {
			$found[] = array(
				'title'  => $title,
				'detail' => $detail,
			);
		};

		// Connections refused since the last successful sign-in, in the past
		// week. A token being issued counts as a sign-in too, and so does any
		// request that signed in with an access token or Application Password,
		// which never shows as token_issued.
		$refusals  = array();
		$strangers = false;
		$week_ago  = time() - WEEK_IN_SECONDS;
		$signed_in = Header_Check::last_signed_in();
		foreach ( $oauth_log as $entry ) {
			$event = (string) ( $entry['event'] ?? '' );
			if ( 'token_issued' === $event ) {
				break;
			}
			$when   = strtotime( (string) ( $entry['time'] ?? '' ) . ' UTC' );
			$reason = (string) ( $entry['reason'] ?? '' );
			if ( false !== $when && $when <= $signed_in ) {
				break;
			}
			if ( false === $when || $when < $week_ago ) {
				continue;
			}
			// Every app's first request carries no token; that is how it learns
			// to sign in, not a failure. A stripped header is reported above.
			if ( 'mcp_unauthorized' === $event && 'no_authorization_header' === $reason ) {
				continue;
			}
			// Anyone can post nonsense to the token endpoint. Unless it names
			// an app someone approved here, it says nothing about this site.
			if ( 'token_denied' === $event && in_array( $reason, self::UNPROVEN_REFUSALS, true ) && ! $this->approved_client( (string) ( $entry['client_id'] ?? '' ) ) ) {
				continue;
			}
			if ( in_array( $event, array( 'token_denied', 'mcp_unauthorized', 'mcp_blocked', 'register_denied', 'register_throttled', 'refresh_token_reused', 'refresh_token_replayed' ), true ) ) {
				$key              = $event . ( '' !== $reason ? ' (' . $reason . ')' : '' );
				$refusals[ $key ] = ( $refusals[ $key ] ?? 0 ) + 1;
				$strangers        = $strangers || in_array( $reason, self::STRANGER_REFUSALS, true );
			}
		}
		if ( ! empty( $refusals ) ) {
			$parts = array();
			foreach ( $refusals as $key => $count ) {
				$parts[] = $key . ( $count > 1 ? ' x' . $count : '' );
			}
			$add(
				'Refused connections',
				'Since the last successful sign-in: ' . implode( ', ', $parts ) . '.'
					. ( $strangers ? ' A request with an unrecognised token can come from any bot or browser, not only an app.' : '' )
			);
		}

		// Tool calls that failed.
		$failed = array();
		foreach ( $logs as $row ) {
			if ( in_array( (string) ( $row['status'] ?? '' ), array( 'error', 'denied' ), true ) ) {
				$failed[] = $row;
			}
		}
		if ( ! empty( $failed ) ) {
			$latest = $failed[0];
			$tool   = (string) ( ! empty( $latest['tool'] ) ? $latest['tool'] : ( $latest['method'] ?? '' ) );
			$add(
				count( $failed ) . ' of the last ' . count( $logs ) . ' tool calls failed',
				'The latest: ' . $tool . ' (' . (string) ( $latest['status'] ?? '' ) . '): ' . self::without_content( (string) ( $latest['message'] ?? '' ) )
			);
		}

		// PHP fatal errors in the past week.
		$recent_crashes = array();
		foreach ( Debug_Logging::crashes() as $crash ) {
			$when = strtotime( (string) ( $crash['time'] ?? '' ) );
			if ( false !== $when && $when >= $week_ago ) {
				$recent_crashes[] = $crash;
			}
		}
		if ( ! empty( $recent_crashes ) ) {
			$crash = end( $recent_crashes );
			$add(
				'PHP fatal errors on the site',
				count( $recent_crashes ) . ' recorded in the past week. The latest: ' . (string) ( $crash['message'] ?? '' ) . self::crash_place( $crash )
			);
		}

		// The error logs, past week only: fatal errors (unless the crash
		// recorder already reported them), and anything naming GripMCP. Each
		// entry counts once, however many lines its stack trace runs to.
		$fatal   = array();
		$gripmcp = array();
		foreach ( $this->error_entries() as $entry ) {
			if ( $entry['time'] < $week_ago ) {
				continue;
			}
			if ( $this->is_fatal_line( $entry['head'] ) ) {
				$fatal[] = $entry;
			}
			if ( $entry['gripmcp'] ) {
				$gripmcp[] = $entry;
			}
		}
		if ( ! empty( $gripmcp ) ) {
			$latest = end( $gripmcp );
			$add(
				'GripMCP logged PHP errors',
				count( $gripmcp ) . ( 1 === count( $gripmcp ) ? ' error in the past week mentions' : ' errors in the past week mention' ) . ' GripMCP. The latest: ' . $latest['head']
			);
		}
		if ( ! empty( $fatal ) && empty( $recent_crashes ) ) {
			$latest = end( $fatal );
			$add(
				'PHP fatal errors in the error log',
				count( $fatal ) . ' in the past week. The latest: ' . $latest['head']
			);
		}

		$limit = $this->request_memory_limit();
		if ( 'unknown' !== $limit && '-1' !== $limit && wp_convert_hr_to_bytes( $limit ) < 128 * MB_IN_BYTES ) {
			$add( 'Low PHP memory', 'Requests from apps run with ' . $limit . ' of PHP memory; larger tasks can fail below 128M.' );
		}

		foreach ( $found as $i => $item ) {
			$found[ $i ]['detail'] = self::clip( $item['detail'] );
		}

		return $found;
	}

	/**
	 * Findings as report lines; none when there are none.
	 *
	 * @param array<int|string, array{title: string, detail: string}> $findings From blockers() or observations().
	 * @return array<int, string>
	 */
	private static function listed( array $findings ): array {
		$lines = array();
		foreach ( $findings as $finding ) {
			$lines[] = '- ' . $finding['title'] . '. ' . $finding['detail'];
		}

		return $lines;
	}

	/**
	 * The body of the support email: a greeting, the owner's own words in
	 * place of DESCRIPTION_SLOT, then the report. What they saw comes first
	 * because it is the best lead support has; what GripMCP noticed is in the
	 * report below. The To and Subject lines are shown beside it on screen,
	 * so pasting the body never puts them in the message. The frame is in
	 * English whatever the site's language, like the report, so support reads
	 * every email alike. A forum post is public, so it leaves the site's
	 * address out altogether.
	 *
	 * @param string $report The report from build(), or why it could not be built.
	 */
	public static function frame( string $report ): string {
		$forum = self::uses_forum();
		$lines = array(
			$forum ? 'Hi,' : 'Hi GripMCP support,',
			'',
			$forum ? 'Something is not working with GripMCP on my site.' : 'Something is not working with GripMCP on my site ' . home_url( '/' ) . '.',
			'',
			'What I was trying to do, and what happened:',
			'',
			self::DESCRIPTION_SLOT,
			'',
			'Thanks',
			'',
			'-------- Site report --------',
			'',
		);

		return implode( "\n", $lines ) . "\n" . str_replace( self::DESCRIPTION_SLOT, '', $report );
	}

	/**
	 * Versions, the web server and when the report was made.
	 *
	 * @return array<int, string>
	 */
	private function versions(): array {
		global $wp_version;

		$lines = array(
			'GripMCP ' . GRIPMCP_VERSION . ( Plans::is_paid_version() ? ' (paid version, ' : ' (free version, ' ) . Plans::label( Plans::current() ) . ' plan), running from plugins/' . Plugin_Copies::running()['folder'],
		);

		// A second active copy: support needs to know which one answers.
		$copies = Plugin_Copies::summary();
		if ( '' !== $copies ) {
			$lines[] = $copies;
		}

		$lines[] = 'WordPress ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ) . ', PHP ' . PHP_VERSION . ', ' . $this->server_software();
		$lines[] = 'Generated ' . gmdate( 'Y-m-d H:i' ) . ' UTC';

		return $lines;
	}

	/**
	 * The setup a cause can hide in: the endpoint, PHP limits, the theme and
	 * plugins. Settings that are usually right are named only when they are
	 * not, and the site address is left to the email, since a forum post is
	 * public.
	 *
	 * @return array<int, string>
	 */
	private function site(): array {
		$structure = (string) get_option( 'permalink_structure' );
		$theme     = wp_get_theme();
		$parent    = $theme->parent();

		$lines = array(
			// The path only says which of the two forms is in use.
			'Endpoint: ' . $this->endpoint_path() . ', HTTPS ' . $this->yes( is_ssl() ) . ', permalinks ' . ( '' !== $structure ? $structure : 'plain' ),
			'PHP memory for app requests: ' . $this->request_memory_limit() . ', max execution time ' . $this->ini( 'max_execution_time' ) . 's',
		);

		// The extensions GripMCP's tools lean on: HTTP downloads, package
		// installs, multibyte text and page parsing.
		$missing = array();
		foreach ( array( 'curl', 'openssl', 'zip', 'mbstring', 'dom', 'json' ) as $extension ) {
			if ( ! extension_loaded( $extension ) ) {
				$missing[] = $extension;
			}
		}
		if ( ! empty( $missing ) ) {
			$lines[] = 'Missing PHP extensions: ' . implode( ', ', $missing );
		}
		// Core leaves this flag null, not false, on sites without an
		// object-cache drop-in, which is most of them.
		if ( wp_using_ext_object_cache() ) {
			$lines[] = 'Persistent object cache: yes';
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$lines[] = 'WP-Cron: off';
		}
		if ( 'production' !== wp_get_environment_type() ) {
			$lines[] = 'Environment: ' . wp_get_environment_type();
		}

		$lines[] = 'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' )
			. ( $parent ? ' (child of ' . $parent->get( 'Name' ) . ' ' . $parent->get( 'Version' ) . ')' : '' );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = get_plugins();
		$active    = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$active = array_values( array_unique( array_map( 'strval', $active ) ) );

		$names = array();
		foreach ( $active as $file ) {
			$names[] = isset( $installed[ $file ] )
				? $installed[ $file ]['Name'] . ' ' . $installed[ $file ]['Version']
				: $file;
		}
		sort( $names );

		// One line each, so a long plugin list costs one line, not forty.
		$lines[] = 'Active plugins (' . count( $names ) . '): ' . ( empty( $names ) ? 'none' : implode( ', ', $names ) );

		$mu = array();
		foreach ( get_mu_plugins() as $plugin ) {
			$mu[] = $plugin['Name'] . ' ' . $plugin['Version'];
		}
		if ( ! empty( $mu ) ) {
			$lines[] = 'Must-use plugins (' . count( $mu ) . '): ' . implode( ', ', $mu );
		}

		return $lines;
	}

	/**
	 * GripMCP's own state: the connection, then only the settings that differ
	 * from a new install's, since those are where a cause hides.
	 *
	 * @param array<int, array<string, mixed>> $connections Connected apps.
	 * @param array<int, array<string, mixed>> $tokens      Access-token metadata.
	 * @return array<int, string>
	 */
	private function gripmcp( array $connections, array $tokens ): array {
		$s = $this->settings->all();

		$apps = array();
		foreach ( $connections as $connection ) {
			if ( empty( $connection['replaced_at'] ) ) {
				$apps[] = (string) ( $connection['client_name'] ?? '' );
			}
		}

		$headers = array(
			self::HEADER_PASSES          => 'reaches WordPress (tested)',
			self::HEADER_STRIPPED        => 'removed by the server (tested)',
			self::HEADER_LIKELY_STRIPPED => 'probably removed by the server: an app got a token, then its requests arrived without it (could not test)',
			self::HEADER_UNTESTED        => 'could not test; no sign of a problem in the log',
		);

		$signed_in = Header_Check::last_signed_in();

		$changed = array();
		if ( empty( $s['oauth_enabled'] ) ) {
			$changed[] = 'one-click connect off';
		} elseif ( ! $this->settings->dcr_allowed() ) {
			$changed[] = 'new apps may not register';
		}
		if ( empty( $s['require_https'] ) ) {
			$changed[] = 'Require HTTPS off';
		}
		$roles = $this->settings->allowed_roles();
		if ( ! empty( $roles ) ) {
			$changed[] = 'who can connect also: ' . implode( ', ', $roles );
		}
		$off = array_values( array_diff( (array) Settings::defaults()['enabled_groups'], (array) ( $s['enabled_groups'] ?? array() ) ) );
		if ( ! empty( $off ) ) {
			$changed[] = 'tool groups off: ' . implode( ', ', array_map( 'strval', $off ) );
		}
		if ( empty( $s['require_approval'] ) ) {
			$changed[] = 'destructive actions: ' . ( empty( $s['allow_destructive'] ) ? 'off' : 'allow' );
		}
		/**
		 * Filter the report's list of settings changed from their defaults,
		 * so far. The paid version adds its switches; the plugin from
		 * WordPress.org has none.
		 *
		 * @param string[]             $changed One short phrase each.
		 * @param array<string, mixed> $s       GripMCP's stored settings.
		 */
		$changed = array_values( array_map( 'strval', (array) apply_filters( 'gripmcp/support_report_settings', $changed, $s ) ) );
		if ( empty( $s['enable_progress_cards'] ) ) {
			$changed[] = 'progress cards off';
		}
		if ( ! Ui_Widgets::enabled() ) {
			$changed[] = 'in-chat uploads off';
		}
		if ( empty( $s['logging_enabled'] ) ) {
			$changed[] = 'tool calls not logged';
		}
		if ( Settings::RATE_LIMIT !== $this->settings->rate_limit() ) {
			$changed[] = 'rate limit: ' . ( $this->settings->rate_limit() > 0 ? $this->settings->rate_limit() . ' requests a minute' : 'off' );
		}
		$live = $this->live_tokens( $tokens );
		if ( $live > 0 ) {
			$changed[] = 'access tokens: ' . $live;
		}

		return array(
			'Endpoint: ' . $this->on( ! empty( $s['enabled'] ) ) . '; connected apps (' . count( $apps ) . '): ' . ( empty( $apps ) ? 'none' : implode( ', ', $apps ) ),
			'Authorization header: ' . ( $headers[ $this->header ] ?? $headers[ self::HEADER_UNTESTED ] ),
			'Last signed-in request: ' . ( $signed_in > 0 ? gmdate( 'Y-m-d H:i', $signed_in ) . ' UTC' : 'none recorded' ),
			'Changed from the defaults: ' . ( empty( $changed ) ? 'nothing' : implode( '; ', $changed ) ),
		);
	}

	/**
	 * The newest tool calls that did not succeed. The message keeps the
	 * error but not the site's content it quotes (a heading, a product name).
	 *
	 * @param array<int, array<string, mixed>> $logs Recent tool-call rows, newest first.
	 * @return array<int, string>
	 */
	private function failed_calls( array $logs ): array {
		$lines = array();

		foreach ( $logs as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			if ( ! in_array( $status, array( 'error', 'denied' ), true ) ) {
				continue;
			}

			$tool    = (string) ( ! empty( $row['tool'] ) ? $row['tool'] : ( $row['method'] ?? '' ) );
			$lines[] = self::clip( (string) ( $row['created_at'] ?? '' ) . ' ' . $tool . ' ' . $status . ': ' . self::without_content( (string) ( $row['message'] ?? '' ) ) );
			if ( count( $lines ) >= self::FAILED_CALLS ) {
				break;
			}
		}

		return $lines;
	}

	/**
	 * The connection event log, without IP addresses, token fingerprints or
	 * client ids (anyone can send one).
	 *
	 * @param array<int, array<string, mixed>> $oauth_log Connection event log, newest first.
	 * @return array<int, string>
	 */
	private function connection_events( array $oauth_log ): array {
		$lines = array();

		foreach ( array_slice( $oauth_log, 0, self::EVENTS ) as $entry ) {
			$parts = array( (string) ( $entry['time'] ?? '' ), (string) ( $entry['event'] ?? '' ) );
			if ( ! empty( $entry['reason'] ) ) {
				$parts[] = 'reason=' . substr( sanitize_key( (string) $entry['reason'] ), 0, 60 );
			}
			// Only the two grants there are; older rows can hold whatever a
			// stranger posted.
			if ( ! empty( $entry['grant'] ) ) {
				$parts[] = 'grant=' . ( in_array( $entry['grant'], array( 'authorization_code', 'refresh_token' ), true ) ? $entry['grant'] : 'other' );
			}
			// Only the product name ("Claude-User"), not the rest of the
			// user agent, which for a browser describes the person's device.
			if ( ! empty( $entry['agent'] ) ) {
				$parts[] = 'app=' . substr( (string) strtok( (string) $entry['agent'], ' /;(' ), 0, 40 );
			}
			$lines[] = self::clip( implode( ' ', $parts ) );
		}

		return $lines;
	}

	/**
	 * The newest fatal errors the crash recorder kept, newest first.
	 *
	 * @return array<int, string>
	 */
	private function crashes(): array {
		$lines = array();

		foreach ( array_reverse( array_slice( Debug_Logging::crashes(), -self::CRASHES ) ) as $crash ) {
			$count   = (int) ( $crash['count'] ?? 1 );
			$lines[] = self::clip(
				(string) ( $crash['time'] ?? '' ) . ' ' . (string) ( $crash['type'] ?? '' ) . ': ' . (string) ( $crash['message'] ?? '' )
				. self::crash_place( $crash )
				. ( empty( $crash['request'] ) ? '' : ' (request ' . (string) $crash['request'] . ')' )
				. ( $count > 1 ? ' x' . $count : '' )
			);
		}

		return $lines;
	}

	/**
	 * Where a crash happened, as " in file:line", or '' when PHP's message
	 * already ends with it, as an uncaught exception's does.
	 *
	 * @param array<string, mixed> $crash A crash from Debug_Logging::crashes().
	 */
	private static function crash_place( array $crash ): string {
		$file = (string) ( $crash['file'] ?? '' );
		$line = (int) ( $crash['line'] ?? 0 );
		if ( '' === $file || false !== strpos( (string) ( $crash['message'] ?? '' ), basename( $file ) . ':' . $line ) ) {
			return '';
		}

		return ' in ' . $file . ':' . $line;
	}


	/**
	 * The endpoint's path: "/mcp" or the long REST form, without the site.
	 */
	private function endpoint_path(): string {
		$url   = Short_Endpoint::url();
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return ( '' !== $path ? $path : '/' ) . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * The error lines that can explain a GripMCP problem, from PHP's error
	 * log, WordPress's debug.log and the paid version's temporary log: past week
	 * only, and only fatal errors, lines
	 * naming GripMCP, and "headers already sent", which breaks an app's
	 * reply. Other plugins' warnings are left out. A line that repeats is
	 * kept once with its count, and only the newest few are kept.
	 *
	 * @return array<int, string>
	 */
	private function error_logs(): array {
		$files = $this->site_log_files();
		$own   = Debug_Logging::log_file();
		if ( '' !== $own ) {
			$files[] = $own;
		}
		if ( empty( $files ) ) {
			return array( 'None to read: WP_DEBUG_LOG is off and PHP\'s error log is not a file this site can read.' );
		}

		$week_ago = time() - WEEK_IN_SECONDS;
		$kept     = array();
		foreach ( $this->error_entries() as $entry ) {
			if ( $entry['time'] < $week_ago ) {
				continue;
			}
			if ( ! $entry['gripmcp'] && ! $this->is_fatal_line( $entry['head'] ) && false === stripos( $entry['head'], 'headers already sent' ) ) {
				continue;
			}
			// The same error without its date, so repeats count as one.
			$key   = (string) preg_replace( '/^\[[^\]]+\]\s*|^\d{4}[\/-]\d{2}[\/-]\d{2}[ T]\d{2}:\d{2}:\d{2}\s*/', '', $entry['head'] );
			$count = isset( $kept[ $key ] ) ? $kept[ $key ]['count'] + 1 : 1;
			// Moved to the end, so the order is by the newest repeat.
			unset( $kept[ $key ] );
			$kept[ $key ] = array(
				'head'  => $entry['head'],
				'count' => $count,
			);
		}

		$read = implode( ', ', array_map( array( self::class, 'mask' ), array_unique( $files ) ) );
		if ( empty( $kept ) ) {
			return array( 'Read ' . $read . ': no fatal errors or GripMCP errors in the past week.' );
		}

		$lines = array( 'From ' . $read . ', past week, oldest first:' );
		foreach ( array_slice( $kept, -self::ERROR_LINES ) as $entry ) {
			$lines[] = $entry['head'] . ( $entry['count'] > 1 ? ' (x' . $entry['count'] . ')' : '' );
		}

		return $lines;
	}

	/**
	 * Readable PHP error logs belonging to this site.
	 *
	 * @return array<int, string>
	 */
	private function site_log_files(): array {
		$candidates = array();

		// Where PHP logs, as PHP is set up: wp_debug_mode() points this at
		// debug.log while WP_DEBUG_LOG is on, and many hosts set their own
		// file. A bare name (cPanel's "error_log") is a file beside the script
		// that raised the error; MCP requests run from the site's root.
		$ini = function_exists( 'ini_get' ) ? (string) ini_get( 'error_log' ) : '';
		if ( '' !== $ini && 'syslog' !== $ini ) {
			$candidates[] = path_is_absolute( $ini ) ? $ini : ABSPATH . $ini;
		}

		// Where WordPress itself logs, read the way wp_debug_mode() reads it,
		// and its default file, which keeps what an earlier debug session wrote.
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$candidates[] = is_string( WP_DEBUG_LOG ) && ! in_array( strtolower( WP_DEBUG_LOG ), array( 'true', '1' ), true )
				? WP_DEBUG_LOG
				: WP_CONTENT_DIR . '/debug.log';
		}
		$candidates[] = WP_CONTENT_DIR . '/debug.log';

		$files = array();
		foreach ( $candidates as $file ) {
			// A custom WP_DEBUG_LOG path can sit outside open_basedir, where
			// even asking about it raises a warning.
			$real = @realpath( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $real && ! in_array( $real, $files, true ) && @is_file( $real ) && @is_readable( $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$files[] = $real;
			}
		}

		return $files;
	}

	/**
	 * Lines from the end of a file, without a partial first line.
	 *
	 * @param string $file  Path.
	 * @param int    $bytes How much of the end to read.
	 * @return array<int, string>
	 */
	private function tail_lines( string $file, int $bytes ): array {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $size <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local log file; unreadable means no lines.
		$text = (string) @file_get_contents( $file, false, null, max( 0, $size - $bytes ) );
		$rows = preg_split( '/\r\n|\r|\n/', $text );
		$rows = is_array( $rows ) ? array_values( array_filter( $rows, 'strlen' ) ) : array();

		// Reading from the middle of the file can start mid-line.
		if ( $size > $bytes && ! empty( $rows ) ) {
			array_shift( $rows );
		}

		return $rows;
	}

	/**
	 * Whether a log line reports an error worth sending: a fatal, a parse
	 * error, an uncaught exception or a warning, or anything naming GripMCP.
	 * Notices and deprecations from other code are left out; they are rarely
	 * the cause and would push the useful lines out.
	 *
	 * @param string $line Log line.
	 */
	private function is_error_line( string $line ): bool {
		return 1 === preg_match( '/PHP (Fatal error|Parse error|Recoverable fatal error|Warning)|Uncaught /', $line )
			|| $this->mentions_gripmcp( $line );
	}

	/**
	 * Whether a log line names GripMCP, other than the marker lines the paid
	 * version writes into its temporary log ("] GripMCP: ").
	 *
	 * @param string $line Log line.
	 */
	private function mentions_gripmcp( string $line ): bool {
		return false !== stripos( $line, 'gripmcp' ) && false === strpos( $line, '] GripMCP: ' );
	}

	/**
	 * Whether a log line is a fatal error.
	 *
	 * @param string $line Log line.
	 */
	private function is_fatal_line( string $line ): bool {
		return 1 === preg_match( '/PHP (Fatal error|Parse error|Recoverable fatal error)|Uncaught /', $line );
	}

	/**
	 * The time at the start of a log line ("[18-Oct-2026 10:00:00 UTC]", or
	 * "2026/10/18 10:00:00" as some servers write it), or 0 when it has none.
	 *
	 * @param string $line Log line.
	 */
	private function line_time( string $line ): int {
		if ( 1 !== preg_match( '/^\[([^\]]+)\]|^(\d{4}[\/-]\d{2}[\/-]\d{2}[ T]\d{2}:\d{2}:\d{2})/', $line, $m ) ) {
			return 0;
		}
		$time = strtotime( '' !== $m[1] ? $m[1] : str_replace( '/', '-', $m[2] ) );

		return false === $time ? 0 : $time;
	}

	/**
	 * Error entries from every log this report reads, oldest first. An entry
	 * is a dated line and the undated lines after it: PHP writes one uncaught
	 * exception as a dated message, then its stack trace and "thrown in"
	 * without dates. Lines before the first date in what was read are left
	 * out, since when they were written is unknown.
	 *
	 * @return array<int, array{time: int, head: string, gripmcp: bool}>
	 */
	private function error_entries(): array {
		if ( null !== $this->entries ) {
			return $this->entries;
		}

		$files = $this->site_log_files();
		$own   = Debug_Logging::log_file();
		if ( '' !== $own ) {
			$files[] = $own;
		}

		$entries = array();
		foreach ( array_unique( $files ) as $file ) {
			$current = null;
			foreach ( $this->tail_lines( $file, self::SITE_LOG_TAIL_BYTES ) as $row ) {
				$time = $this->line_time( $row );
				if ( 0 !== $time ) {
					if ( null !== $current ) {
						$entries[] = $current;
					}
					$current = array(
						'time'    => $time,
						'head'    => $row,
						'gripmcp' => $this->mentions_gripmcp( $row ),
					);
				} elseif ( null !== $current && ! $current['gripmcp'] ) {
					$current['gripmcp'] = $this->mentions_gripmcp( $row );
				}
			}
			if ( null !== $current ) {
				$entries[] = $current;
			}
		}

		$kept = array();
		foreach ( $entries as $entry ) {
			if ( $entry['gripmcp'] || $this->is_error_line( $entry['head'] ) ) {
				$entry['head'] = self::mask( $entry['head'] );
				$kept[]        = $entry;
			}
		}

		$this->entries = $kept;

		return $kept;
	}

	/**
	 * The memory limit requests from apps run with, as the last one that
	 * signed in saw it, or "unknown" before any has. wp-admin raises PHP's
	 * limit to WP_MAX_MEMORY_LIMIT before this screen is built, so the value
	 * read here would say nothing about the MCP endpoint.
	 */
	private function request_memory_limit(): string {
		$limit = Header_Check::request_memory_limit();

		return '' !== $limit ? $limit : 'unknown';
	}

	/**
	 * Access tokens that have not expired.
	 *
	 * @param array<int, array<string, mixed>> $tokens Access-token metadata.
	 */
	private function live_tokens( array $tokens ): int {
		$live = 0;
		foreach ( $tokens as $token ) {
			$expires = (int) ( $token['expires'] ?? 0 );
			if ( 0 === $expires || $expires > time() ) {
				++$live;
			}
		}

		return $live;
	}

	/**
	 * Whether a client id belongs to an app someone approved on this site.
	 *
	 * @param string $client_id Client id.
	 */
	private function approved_client( string $client_id ): bool {
		if ( '' === $client_id || null === $this->storage ) {
			return false;
		}
		if ( ! isset( $this->clients[ $client_id ] ) ) {
			$this->clients[ $client_id ] = $this->storage->client_was_approved( $client_id );
		}

		return $this->clients[ $client_id ];
	}

	/**
	 * A log line, path or message ready for the email: the server's own
	 * folders taken out, then masked and shortened by clip().
	 *
	 * @param string $text Text.
	 */
	public static function mask( string $text ): string {
		return self::clip( $text );
	}

	/**
	 * A message with the text it quotes replaced by "...": failed calls quote
	 * headings, button labels and product names, which are the site's content.
	 * The error itself, ids and tool names stay, and so does a quoted name
	 * that can only be code (a command, a column, a setting): lowercase
	 * letters, digits and underscores. A slug has hyphens and comes from a
	 * title, so it goes.
	 *
	 * @param string $message Message.
	 */
	private static function without_content( string $message ): string {
		$hide = static function ( array $m ): string {
			return 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $m[2] ) ? $m[0] : $m[1] . '...' . $m[3];
		};

		$message = (string) preg_replace_callback( '/(")([^"\n]*)(")/', $hide, $message );
		// Curly quotes need UTF-8 matching, which gives up on a malformed
		// message; keep the message rather than lose it.
		$curly = preg_replace_callback( '/(\x{201C})([^\x{201D}\n]*)(\x{201D})/u', $hide, $message );

		return null === $curly ? $message : $curly;
	}

	/**
	 * Text without the site's folders: paths under WordPress become relative
	 * ("wp-content/plugins/gripmcp/…"), so the hosting account name in them
	 * never reaches the email, or an assistant when a tool call fails.
	 *
	 * @param string $text Text.
	 */
	public static function strip_roots( string $text ): string {
		$roots = array();
		foreach (
			array(
				( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' ) => 'plugins/',
				( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) => 'wp-content/',
				ABSPATH => '',
			) as $dir => $replacement
		) {
			$dir = rtrim( (string) $dir, '/\\' );
			if ( '' === $dir ) {
				continue;
			}
			$forward = wp_normalize_path( $dir );
			foreach ( array_unique( array( $dir, $forward, str_replace( '/', '\\', $forward ) ) ) as $form ) {
				$roots[ $form . '/' ]  = $replacement;
				$roots[ $form . '\\' ] = $replacement;
			}
		}

		// Longest first, so a plugin path is not cut at the WordPress folder.
		uksort(
			$roots,
			static function ( string $a, string $b ): int {
				return strlen( $b ) - strlen( $a );
			}
		);

		return str_replace( array_keys( $roots ), array_values( $roots ), $text );
	}

	/**
	 * Masks a line's personal and secret parts, then shortens it. Every line
	 * the report takes from a log or a message goes through here: the
	 * customer sends the email, and it should carry nothing about them, their
	 * visitors or their content that support does not need to find a bug.
	 *
	 * @param string $line Text.
	 */
	private static function clip( string $line ): string {
		$line = self::strip_roots( $line );

		// This site's database name and user, which shared hosts often start
		// with the hosting account's name ("u123_wp"), the name the path rule
		// below hides. Masked where an error quotes them ('u123_wp.wp_posts',
		// `u123_wp`, 'u123_user'@'localhost'), so a database simply called
		// "wordpress" leaves "wordpress.org" alone.
		foreach ( array( 'DB_NAME' => '[database]', 'DB_USER' => '[db-user]' ) as $constant => $mask ) {
			$value = defined( $constant ) ? (string) constant( $constant ) : '';
			if ( '' !== $value ) {
				$line = (string) preg_replace( '/(?<=[\'"`])' . preg_quote( $value, '/' ) . '(?=[\'"`.@])/', $mask, $line );
			}
		}

		$rules = array(
			// This plugin's tokens.
			'/\b(wpmcpo?_)[A-Za-z0-9_-]{16,}/'                => '$1[hidden]',
			// The temporary log's random name, its only protection on servers
			// that ignore .htaccess. A forum post is public.
			'/\b(debug-)[A-Za-z0-9]{32}(\.log)\b/'             => '$1[hidden]$2',
			// Credentials in headers: "Bearer …", "Basic …".
			'/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i'    => '$1 [hidden]',
			// Email addresses.
			'/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
			// IP addresses, version 4. Version 6 is found below.
			'/\b(?:\d{1,3}\.){3}\d{1,3}\b/'                    => '[ip]',
			// The account name in hosting paths outside the site's folder:
			// /home/…, /homepages/12/…, Plesk vhosts, ServerPilot, macOS.
			'#/(home\d*|homepages/\d+|vhosts|srv/users|var/www/clients/client\d+|usr/home|Users)/[^/\s]+#' => '/$1/[user]',
			// Windows user folders.
			'#\b([A-Za-z]:[\\\\/](?:Users|Documents and Settings)[\\\\/])[^\\\\/\s]+#i' => '$1[user]',
			// Query strings, on full links and on relative ones
			// ("wp-login.php?action=rp&key=…"), which can carry anything.
			'#(https?://[^\s?\'"]+)\?[^\s\'"]+#'               => '$1?[query]',
			'#(?<=[^\s?=&])\?[^\s\'"<>]*=[^\s\'"<>]*#'         => '?[query]',
			// Phone numbers in links and international form.
			'#\b(tel:|wa\.me/)\+?[\d\s().-]{6,}\d#i'           => '$1[phone]',
			'#(?<![\w+])\+\d[\d\s().-]{6,}\d#'                 => '[phone]',
			// Database queries quoted in a "WordPress database error" line.
			'/(for query)\s.*?(\s+made by\s|$)/'               => '$1 [hidden]$2',
		);
		$line = (string) preg_replace( array_keys( $rules ), array_values( $rules ), $line );

		// Secrets by name, anywhere in an identifier: "password=…",
		// "access_token":"…", "client_secret=…", "DB_PASSWORD: …". A whole
		// quoted value is hidden, not just its first word. A status word after
		// a colon is kept, so "Invalid token: expired" still reads.
		$line = (string) preg_replace_callback(
			// "::" is a PHP class and method ("Token_Endpoint::handle"), not a value.
			'/([A-Za-z0-9_-]*(?:pass(?:word|wd|phrase)?|pwd|secret|api[_-]?key|private[_-]?key|license[_-]?key|token|auth|cookie|session|nonce|salt|credential)[A-Za-z0-9_-]*)(["\']?\s*(?:=|:(?!:))\s*)("[^"]*"|\'[^\']*\'|[^\s"\',&;]+)/i',
			static function ( array $m ): string {
				if ( false === strpos( $m[2], '=' ) && in_array( strtolower( $m[3] ), self::STATUS_WORDS, true ) ) {
					return $m[0];
				}

				return $m[1] . $m[2] . '[hidden]';
			},
			$line
		);

		// IP addresses, version 6, in any of their short forms: each run of
		// hex digits and colons that PHP accepts as an address.
		$line = (string) preg_replace_callback(
			'/(?<![\w:.])[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?![\w:])/',
			static function ( array $m ): string {
				return 1 === preg_match( '/[0-9A-Fa-f]/', $m[0] ) && false !== filter_var( $m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[ip]' : $m[0];
			},
			$line
		);

		// The string arguments PHP prints in a stack frame ("#0 …('…')").
		if ( 1 === preg_match( '/^\s*#\d+ /', $line ) ) {
			$line = (string) preg_replace( "/'[^']*'/", "'...'", $line );
		}

		$line = trim( (string) preg_replace( '/\s+/', ' ', $line ) );

		return strlen( $line ) > self::MAX_LINE ? substr( $line, 0, self::MAX_LINE ) . '...' : $line;
	}

	/**
	 * The web server's name, as PHP reports it.
	 */
	private function server_software(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';

		return '' !== $software ? $software : 'unknown';
	}

	/**
	 * A PHP setting, or "unknown" where the host hides it.
	 *
	 * @param string $name Setting name.
	 */
	private function ini( string $name ): string {
		$value = function_exists( 'ini_get' ) ? ini_get( $name ) : false;

		return false === $value || '' === $value ? 'unknown' : (string) $value;
	}

	/**
	 * "on" or "off". Takes any value: several WordPress functions return null
	 * where false is meant, which a bool parameter refuses under strict types.
	 *
	 * @param mixed $value Value.
	 */
	private function on( $value ): string {
		return $value ? 'on' : 'off';
	}

	/**
	 * "yes" or "no". Takes any value, like on().
	 *
	 * @param mixed $value Value.
	 */
	private function yes( $value ): string {
		return $value ? 'yes' : 'no';
	}
}
