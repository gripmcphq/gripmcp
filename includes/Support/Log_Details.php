<?php
/**
 * How a logged call reads on the Activity tab.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Support;

use GripMCP\Admin\Support_Report;

defined( 'ABSPATH' ) || exit;

/**
 * A row's message is what the assistant was told when the call ran: written
 * for it, sometimes with instructions for it or a PHP error. The site owner
 * gets a status word and one plain sentence, with the rest a click away. The
 * stored row and the CSV export keep the message as it was.
 */
final class Log_Details {

	/**
	 * Longest summary, in characters, before it is cut at a word.
	 */
	private const SUMMARY_MAX = 200;

	/**
	 * The status, in words.
	 *
	 * @param string $status ok|error|denied|pending|declined.
	 */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case 'ok':
				return __( 'Succeeded', 'gripmcp' );
			case 'error':
				return __( 'Failed', 'gripmcp' );
			case 'denied':
				return __( 'Blocked', 'gripmcp' );
			case 'pending':
				return __( 'Held for approval', 'gripmcp' );
			case 'declined':
				return __( 'Declined', 'gripmcp' );
		}

		return ucfirst( $status );
	}

	/**
	 * The Details cell for a row: the summary, and the full message folded
	 * under it when it says more. Escaped HTML.
	 *
	 * @param array<string, mixed> $row Log row.
	 */
	public static function cell( array $row ): string {
		$details = self::describe( $row );
		$html    = esc_html( $details['summary'] );

		if ( '' !== $details['more'] ) {
			$html .= '<details class="gripmcp-log-more"><summary>' . esc_html__( 'Full message', 'gripmcp' ) . '</summary><p>' . esc_html( $details['more'] ) . '</p></details>';
		}

		return $html;
	}

	/**
	 * A row's summary, and the full message when the summary leaves part of
	 * it out ('' otherwise).
	 *
	 * @param array<string, mixed> $row Log row.
	 * @return array{summary: string, more: string}
	 */
	public static function describe( array $row ): array {
		$status  = (string) ( $row['status'] ?? '' );
		$tool    = (string) ( $row['tool'] ?? '' );
		$message = trim( Support_Report::strip_roots( (string) ( $row['message'] ?? '' ) ) );

		// Logged against the protocol method rather than a tool: an exception
		// GripMCP did not expect.
		if ( '' === $tool ) {
			return array(
				'summary' => __( 'GripMCP could not handle this request because of an internal error.', 'gripmcp' ),
				'more'    => $message,
			);
		}

		if ( 'pending' === $status ) {
			// The rest of the message tells the assistant how to pass the
			// approval link on, which is no use here.
			$line = self::first_line( $message );
			// Approval_Gate's own wording, matched to pull the action out.
			/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
			$action = self::match( __( 'Waiting for approval: %s. Nothing has changed on the site yet.', 'gripmcp' ), $line );

			return array(
				'summary' => null !== $action
					/* translators: %s: what the call does, e.g. 'Move the post "Hello world!" (#1) to the trash'. */
					? sprintf( __( 'Sent for approval in WordPress: %s.', 'gripmcp' ), $action )
					: ( '' !== $line ? $line : __( 'Sent for approval in WordPress.', 'gripmcp' ) ),
				'more'    => '',
			);
		}

		if ( 'declined' === $status ) {
			// wp_approval_check's own wording; the rest tells the assistant
			// not to retry.
			/* translators: %s: what the call was to do, e.g. 'Permanently delete the page "About" (#12)'. */
			$action = self::match( __( 'The person declined, so nothing was changed: %s. Do not retry the same call unless they ask for it.', 'gripmcp' ), self::first_line( $message ) );

			return array(
				'summary' => null !== $action
					/* translators: %s: what the call was to do, e.g. 'Move the post "Hello world!" (#1) to the trash'. */
					? sprintf( __( 'Declined in WordPress, so nothing was changed: %s.', 'gripmcp' ), $action )
					: __( 'Declined in WordPress, so nothing was changed.', 'gripmcp' ),
				'more'    => '',
			);
		}

		if ( '' === $message ) {
			return array(
				'summary' => 'ok' === $status ? __( 'Completed.', 'gripmcp' ) : __( 'No reason was recorded.', 'gripmcp' ),
				'more'    => '',
			);
		}

		$approved = __( 'Run after approval.', 'gripmcp' );
		if ( 0 === strpos( $message, $approved ) ) {
			// What it did follows the marker (rows from earlier builds have none).
			$done = trim( substr( $message, strlen( $approved ) ) );

			return array(
				'summary' => '' === $done
					? __( 'Approved in WordPress, then run.', 'gripmcp' )
					/* translators: %s: what the call did, e.g. 'Moved the post "Hello world!" (#1) to the trash.'. */
					: sprintf( __( 'Approved in WordPress, then run: %s', 'gripmcp' ), self::clip( $done ) ),
				'more'    => '' !== $done && self::clip( $done ) !== $done ? $done : '',
			);
		}

		$summary = self::clip( self::first_sentence( self::plain_php_error( self::first_line( $message ) ) ) );

		return array(
			'summary' => $summary,
			'more'    => $summary === $message ? '' : $message,
		);
	}

	/**
	 * The text up to the first line break.
	 *
	 * @param string $text Text.
	 */
	private static function first_line( string $text ): string {
		$lines = preg_split( '/\R/u', trim( $text ), 2 );

		return is_array( $lines ) ? trim( (string) $lines[0] ) : trim( $text );
	}

	/**
	 * The first sentence: up to a full stop, question or exclamation mark
	 * that a new sentence follows.
	 *
	 * @param string $text One line.
	 */
	private static function first_sentence( string $text ): string {
		// Some refusals open with a sentence that says nothing on its own
		// ("Nothing was changed. The value must be…"): the reason follows.
		foreach ( array( __( 'Nothing was changed.', 'gripmcp' ), 'Nothing was changed.' ) as $lead ) {
			$rest = trim( (string) substr( $text, strlen( $lead ) ) );
			if ( 0 === strpos( $text, $lead ) && '' !== $rest ) {
				$text = $rest;
				break;
			}
		}

		if ( 1 === preg_match( '/^(.+?[.!?])\s+(?=["\x{201C}(\p{Lu}\d])/u', $text, $m ) ) {
			return $m[1];
		}

		return $text;
	}

	/**
	 * A PHP warning reworded: "func(wp-content/x.php): Failed to open
	 * stream: No such file" reads "Failed to open stream: No such file
	 * (wp-content/x.php)".
	 *
	 * @param string $text One line.
	 */
	private static function plain_php_error( string $text ): string {
		if ( 1 === preg_match( '/^[A-Za-z_\\\\]+(?:::[A-Za-z_]+)?\(([^()]*)\):\s*(.+)$/u', $text, $m ) ) {
			return ucfirst( $m[2] ) . ( '' !== $m[1] ? ' (' . $m[1] . ')' : '' );
		}

		return $text;
	}

	/**
	 * The text, cut at a word once it is longer than SUMMARY_MAX.
	 *
	 * @param string $text Text.
	 */
	private static function clip( string $text ): string {
		if ( mb_strlen( $text ) <= self::SUMMARY_MAX ) {
			return $text;
		}

		// WordPress supplies mb_substr() and mb_strlen() when mbstring is
		// missing, but not mb_strrpos(). strrpos() counts bytes, and so does
		// substr(), so the cut still falls between characters.
		$cut   = mb_substr( $text, 0, self::SUMMARY_MAX );
		$space = strrpos( $cut, ' ' );

		return rtrim( false !== $space ? substr( $cut, 0, $space ) : $cut, " ,;:" ) . '…';
	}

	/**
	 * What %s stood for when $text was made from the sprintf() pattern, or
	 * null when it was not.
	 *
	 * @param string $pattern Pattern with one %s.
	 * @param string $text    Text.
	 */
	private static function match( string $pattern, string $text ): ?string {
		$parts = explode( '%s', $pattern );

		if ( 2 !== count( $parts ) ) {
			return null;
		}

		$regex = '/^' . preg_quote( $parts[0], '/' ) . '(.+)' . preg_quote( $parts[1], '/' ) . '$/us';

		return 1 === preg_match( $regex, $text, $m ) ? $m[1] : null;
	}
}
