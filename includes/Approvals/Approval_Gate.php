<?php
/**
 * The human-approval gate for destructive tool calls.
 *
 * With approvals switched on, a destructive call is no longer either refused
 * outright or run immediately. It is held: the exact call is stored, the person
 * is shown what it will do, and it runs the moment they approve it in
 * WordPress — as themselves, in a logged-in browser session.
 *
 * That last part is the whole security argument, so it is worth stating plainly:
 * **there is deliberately no MCP tool that approves anything.** An approval made
 * over MCP would be an approval the assistant could grant itself, which is not
 * an approval at all. The decision channel is a capability-checked,
 * nonce-protected WordPress page the assistant has no way to reach.
 *
 * Kept static, like Ui_Widgets, so the protocol layer can reach it without
 * extra constructor wiring.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Approvals;

use GripMCP\Contracts\Tool_Interface;
use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Settings;
use GripMCP\Support\Secret_Values;
use GripMCP\Transport\Approval_Endpoint;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Approval_Gate {

	/**
	 * Tool group used by the approval tools themselves. They are infrastructure
	 * for this gate and are never gated by it.
	 */
	public const GROUP = 'approvals';

	/**
	 * Whether destructive calls are held for approval on this site.
	 *
	 * Read straight from the option rather than through Settings, so nothing in
	 * the protocol layer needs a new constructor argument.
	 */
	public static function enabled(): bool {
		$settings = get_option( Settings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();

		// With nothing stored (the plugin's files present but never
		// activated), the default applies, as Settings reads it, so the
		// settings screen and the gate never disagree.
		if ( ! array_key_exists( 'require_approval', $settings ) ) {
			return ! empty( Settings::defaults()['require_approval'] );
		}

		return ! empty( $settings['require_approval'] );
	}

	/**
	 * Whether this exact call may destroy data.
	 *
	 * Decided per call, not per tool: one tool can be harmless or destructive
	 * depending on its arguments (a dry run, a REST DELETE, a CLI delete). A
	 * tool that does not implement the per-call check — one added by another
	 * plugin through the gripmcp/tools filter — falls back to its annotation.
	 *
	 * @param Tool_Interface       $tool      Tool.
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public static function is_destructive_call( Tool_Interface $tool, array $arguments ): bool {
		if ( method_exists( $tool, 'is_destructive_call' ) ) {
			return (bool) $tool->is_destructive_call( $arguments );
		}

		$annotations = $tool->get_annotations();

		return ! empty( $annotations['destructiveHint'] );
	}

	/**
	 * Whether a given tool call must be approved before it runs.
	 *
	 * @param Tool_Interface       $tool      Tool.
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public static function requires_approval( Tool_Interface $tool, array $arguments ): bool {
		if ( ! self::enabled() ) {
			return false;
		}

		// Never gate the tools that complete an approval, or the gate deadlocks.
		if ( self::GROUP === $tool->get_group() ) {
			return false;
		}

		$required = self::is_destructive_call( $tool, $arguments );

		/**
		 * Filter whether a tool call needs human approval.
		 *
		 * Destructive calls are held by default. Return true for a call that is
		 * not destructive to hold it as well — useful for sites that want a
		 * second pair of eyes on, say, plugin installs or option writes.
		 *
		 * @param bool                 $required  Whether approval is required.
		 * @param string               $name      Tool name.
		 * @param Tool_Interface       $tool      The tool.
		 * @param array<string, mixed> $arguments The call's validated arguments.
		 */
		return (bool) apply_filters( 'gripmcp/requires_approval', $required, $tool->get_name(), $tool, $arguments );
	}

	/**
	 * What a destructive operation inside a tool may do right now: run, or be
	 * refused with the reason.
	 *
	 * For code that applies the destructive policy itself, below the tool level
	 * (the CLI router, abilities). An approved call always runs. Otherwise, with
	 * approvals on, the call should already have been held by intercept(); if
	 * it reaches here unapproved, something misclassified it, so it is refused
	 * rather than run without the approval the site asked for. With approvals
	 * off, the "Destructive actions" setting decides ("Off" or "Allow").
	 *
	 * @param Request_Context $context           Context.
	 * @param bool            $allow_destructive The site's destructive switch.
	 * @return true|\WP_Error
	 */
	public static function permit_destructive( Request_Context $context, bool $allow_destructive ) {
		if ( $context->is_approved() ) {
			return true;
		}

		if ( self::enabled() ) {
			return new \WP_Error(
				'gripmcp_approval_required',
				__( 'This permanently removes data, and this site requires approval first, but it could not be held for approval from here. Use the dedicated GripMCP tool for this action instead; it will give the person an approval link.', 'gripmcp' )
			);
		}

		if ( $allow_destructive ) {
			return true;
		}

		return new \WP_Error(
			'gripmcp_destructive_disabled',
			__( 'This permanently removes data, and destructive operations are currently disabled. An administrator can set "Destructive actions" to "Ask me first" or "Allow" under GripMCP → Permissions, then retry — no reconnection needed.', 'gripmcp' )
		);
	}

	/**
	 * Hold a call for approval, if it needs holding.
	 *
	 * Returns null when the call may proceed normally, or the result to send
	 * back instead of running it.
	 *
	 * @param Tool_Interface       $tool      Tool about to run.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 */
	public static function intercept( Tool_Interface $tool, array $arguments, Request_Context $context ): ?Tool_Result {
		if ( ! self::requires_approval( $tool, $arguments ) ) {
			return null;
		}

		$capability = '';
		if ( method_exists( $tool, 'get_approval_capability' ) ) {
			$capability = (string) $tool->get_approval_capability( $arguments );
		} elseif ( method_exists( $tool, 'get_required_capability' ) ) {
			$capability = (string) $tool->get_required_capability();
		}

		// What this would break, worked out now so the person sees it before
		// they decide, in the chat and again on the approval page.
		$impact = Impact_Check::assess( $tool->get_name(), $arguments, $context );

		// What the call does, named now, while the item it acts on still exists.
		$action = Action_Summary::describe( $tool->get_name(), $tool->get_title(), $arguments );

		// And what it acts on, as it is now: approving after that changed
		// would do something other than what the person reads.
		$state = method_exists( $tool, 'approval_state' ) ? (string) $tool->approval_state( $arguments ) : '';

		$approval_id = Approval_Request::create(
			array(
				'tool'       => $tool->get_name(),
				'group'      => $tool->get_group(),
				'title'      => $tool->get_title(),
				'capability' => $capability,
				'arguments'  => $arguments,
				'user_id'    => $context->user_id(),
				'impact'     => $impact,
				'action'     => $action,
				'state'      => $state,
			)
		);

		if ( null === $approval_id ) {
			return Tool_Result::error(
				sprintf(
					/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
					__( 'This needs approval before it can run (%s), but its arguments are too large to show on an approval screen. Split the work into smaller calls and try again.', 'gripmcp' ),
					$action['text']
				)
			);
		}

		$url     = Approval_Endpoint::page_url( $approval_id );
		$minutes = (int) round( Approval_Request::TTL / 60 );

		$summary = sprintf(
			/* translators: %s: what the call does, e.g. 'Permanently delete the page "About" (#12)'. */
			__( 'Waiting for approval: %s. Nothing has changed on the site yet.', 'gripmcp' ),
			$action['text']
		) . "\n";
		if ( '' !== $action['via'] ) {
			$summary .= $action['via'] . "\n";
		}
		// The arguments are not repeated here: the assistant sent them, and
		// the panel and approval page list them for the person.
		$summary .= "\n" . Impact_Check::describe( $impact ) . "\n\n";
		// The warning the person hears should match what was found: the level
		// is the grading, and the assistant is asked not to raise it. Routine
		// changes presented as dangerous teach people to ignore real warnings.
		if ( Impact_Check::HIGH === $impact['level'] ) {
			$tone = __( 'Tell the person plainly what the impact check found and recommend a staging copy or a fresh backup first. Do not play it down.', 'gripmcp' );
		} elseif ( Impact_Check::MEDIUM === $impact['level'] ) {
			$tone = __( 'Tell the person what the impact check found, plainly, without making it sound worse or adding warnings of your own.', 'gripmcp' );
		} elseif ( empty( $impact['checked'] ) ) {
			$tone = __( 'Mention that there is no impact check for this kind of action, so they should look over the details. Call it neither safe nor dangerous.', 'gripmcp' );
		} elseif ( Impact_Check::LOW === $impact['level'] ) {
			$tone = __( 'Only minor notes: mention them if they help, and present this as the routine change it is, without adding warnings.', 'gripmcp' );
		} else {
			$tone = __( 'Present this as the routine change it is, without adding warnings.', 'gripmcp' );
		}
		$give = __( 'Give the person this link as plain text to paste into the browser where they are signed in to this site\'s WordPress admin (anywhere else, including a browser built into this chat app, asks them to sign in):', 'gripmcp' );
		$then = sprintf(
			/* translators: 1: approval id, 2: number of minutes. */
			__( 'Only they can approve, in WordPress; it runs the moment they do. A site administrator also finds it waiting on the Approvals tab of the GripMCP screen in WordPress admin. Describe it in the words of the first line, not by tool name. When they say they have decided (or every few seconds), call wp_approval_check with approval_id "%1$s". Do not call the original tool again. Expires in %2$d minutes.', 'gripmcp' ),
			$approval_id,
			$minutes
		);

		$summary .= $tone . "\n\n" . $give . "\n\n" . $url . "\n\n" . $then;

		$structured = array(
			'approvalId'       => $approval_id,
			'status'           => 'pending',
			'toolName'         => $tool->get_name(),
			// Panels use this as their heading. It carries what the call does,
			// not the tool's title, so panels a host saved before "action"
			// existed show it too.
			'toolTitle'        => $action['text'],
			'action'           => array(
				'text' => $action['text'],
				'via'  => $action['via'],
				'undo' => $action['undo'],
			),
			'destructive'      => true,
			'details'          => self::detail_rows( $arguments ),
			'impact'           => Impact_Check::display( $impact ),
			'reviewUrl'        => $url,
			'siteName'         => get_bloginfo( 'name' ),
			// No "logoUrl": current panels draw the logo themselves, and the
			// assistant reads this whole payload, so an image here only costs
			// tokens on every held call. A panel a host saved from an early
			// test build just shows no logo; it draws one only when it is set.
			'expiresInMinutes' => $minutes,
			// A client that reads structuredContent shows the assistant this
			// payload in place of the text, so what to do with it goes here too.
			'instructions'     => $tone . ' ' . sprintf(
				/* translators: %s: approval id. */
				__( 'Give the person the reviewUrl link as plain text to paste into the browser where they are signed in to this site\'s WordPress admin (anywhere else, including a browser built into this chat app, asks them to sign in). Only they can approve, in WordPress; it runs the moment they do. A site administrator also finds it waiting on the Approvals tab of the GripMCP screen in WordPress admin. Describe it in the words of action.text, not by tool name. When they say they have decided (or every few seconds), call wp_approval_check with approval_id "%s". Do not call the original tool again.', 'gripmcp' ),
				$approval_id
			),
		);

		$result = Tool_Result::text( $summary, $structured );

		if ( Ui_Widgets::enabled() ) {
			$result = $result->with_meta( array( 'ui' => array( 'resourceUri' => Ui_Widgets::versioned( Ui_Widgets::APPROVAL_URI ) ) ) );
		}

		return $result;
	}

	/**
	 * Flatten arguments into label/value rows a person can read at a glance.
	 *
	 * Long values are truncated and arrays summarised: the approval screen has
	 * to be readable to be meaningful, and the full payload is always available
	 * in the stored request.
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array<int, array{label:string, value:string}>
	 */
	public static function detail_rows( array $arguments ): array {
		$rows = array();

		foreach ( $arguments as $key => $value ) {
			// A password, key or token is never shown, on its own, inside a
			// REST request's parameters, or as a WP-CLI flag. The call keeps
			// the real value; only what people read is changed.
			$found = array();
			$value = Secret_Values::redact( $value, $found, (string) $key, Secret_Values::is_secret_key( (string) $key ) );

			$rows[] = array(
				'label' => (string) $key,
				'value' => self::stringify( self::hide_in_text( $value ) ),
			);
		}

		return $rows;
	}

	/**
	 * A value with the secrets inside its text hidden too: a WP-CLI flag
	 * such as --user_pass, or a query parameter such as ?password= in the
	 * path of a request inside a REST batch.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private static function hide_in_text( $value, int $depth = 0 ) {
		if ( is_string( $value ) ) {
			return Secret_Values::redact_query( Secret_Values::redact_command( $value ) );
		}

		if ( is_array( $value ) && $depth < 16 ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::hide_in_text( $item, $depth + 1 );
			}
		}

		return $value;
	}

	/**
	 * Render one argument value as a short string.
	 *
	 * @param mixed $value Value.
	 */
	private static function stringify( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( null === $value ) {
			return 'null';
		}

		if ( is_scalar( $value ) ) {
			$text = (string) $value;
		} else {
			$encoded = wp_json_encode( $value );
			$text    = ( false === $encoded ) ? '(unreadable)' : $encoded;
		}

		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? $text );

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 300 ) {
			return mb_substr( $text, 0, 297 ) . '...';
		}

		if ( strlen( $text ) > 300 ) {
			return substr( $text, 0, 297 ) . '...';
		}

		return $text;
	}
}
