<?php
/**
 * The result of a tool call, shaped into MCP content blocks.
 *
 * Supports MCP's `content` array (text/image/resource blocks) and the 2025
 * `structuredContent` field for machine-readable output. Factories keep tool
 * code terse.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools;

defined( 'ABSPATH' ) || exit;

final class Tool_Result {

	/**
	 * @var array<int, array<string, mixed>>
	 */
	private array $content = array();

	/**
	 * @var array<string, mixed>|null
	 */
	private ?array $structured = null;

	private bool $is_error = false;

	/**
	 * Set by declined(): the call answered normally, but what it reports is
	 * that a person turned the request down.
	 */
	private bool $declined = false;

	/**
	 * @var array<string, mixed>|null
	 */
	private ?array $meta = null;

	/**
	 * The human summary passed to data(), kept apart from the text block.
	 */
	private string $summary = '';

	/**
	 * Create a text result, optionally attaching structured data.
	 *
	 * @param string                    $text       Human-readable text.
	 * @param array<string, mixed>|null $structured Optional machine-readable payload.
	 */
	public static function text( string $text, ?array $structured = null ): self {
		$result             = new self();
		$result->content[]  = array(
			'type' => 'text',
			'text' => $text,
		);
		$result->structured = $structured;
		return $result;
	}

	/**
	 * Create a result from structured data, rendering a JSON text block too so
	 * clients without structuredContent support still receive the data.
	 *
	 * The text copy is compact, not pretty-printed: some clients give the
	 * assistant both copies, and indentation alone adds a quarter to a third
	 * to every result's token cost.
	 *
	 * The summary goes into the structured copy too, as "summary", unless
	 * the data has a field of that name, or a "note" saying the same: a
	 * client that reads structuredContent (Claude does) shows the assistant
	 * that copy alone, and summaries carry notes it has to act on, such as
	 * what else changed or what to do next.
	 *
	 * @param array<string, mixed> $data    Structured data.
	 * @param string               $summary Optional human summary prepended as text.
	 */
	public static function data( array $data, string $summary = '' ): self {
		$json       = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$text       = '' !== $summary ? $summary . "\n\n" . $json : $json;
		$structured = $data;
		$repeated   = isset( $data['note'] ) && $data['note'] === $summary;

		if ( '' !== $summary && ( empty( $data ) || ! wp_is_numeric_array( $data ) ) && ! array_key_exists( 'summary', $data ) && ! $repeated ) {
			$structured = array( 'summary' => $summary ) + $data;
		}

		$result = self::text( $text, $structured );

		$result->summary = $summary;
		return $result;
	}

	/**
	 * A one-line, human description of this result, for the progress card.
	 *
	 * The summary given to data() when there is one. Otherwise the first
	 * paragraph of the text, unless that is JSON or markup (a page's HTML, a
	 * raw dump), which would mean nothing on a card. Errors give their message.
	 */
	public function get_summary(): string {
		$text = '' !== $this->summary ? $this->summary : '';

		if ( '' === $text ) {
			foreach ( $this->content as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text = trim( (string) strtok( (string) $block['text'], "\n" ) );
					break;
				}
			}
			if ( '' !== $text && in_array( $text[0], array( '{', '[', '<' ), true ) ) {
				$text = '';
			}
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 280 ) {
			$text = rtrim( mb_substr( $text, 0, 279 ) ) . '…';
		} elseif ( ! function_exists( 'mb_strlen' ) && strlen( $text ) > 280 ) {
			$text = rtrim( substr( $text, 0, 279 ) ) . '…';
		}

		return $text;
	}

	/**
	 * Create an error result.
	 *
	 * @param string $message Error message.
	 */
	public static function error( string $message ): self {
		$result             = self::text( $message );
		$result->is_error   = true;
		return $result;
	}

	public function is_error(): bool {
		return $this->is_error;
	}

	/**
	 * Mark this result as reporting a declined approval, so the activity log
	 * shows "Declined" rather than counting it as a call that succeeded or
	 * failed.
	 */
	public function declined(): self {
		$this->declined = true;
		return $this;
	}

	/**
	 * The status the activity log records: error, declined or ok.
	 */
	public function log_status(): string {
		if ( $this->is_error ) {
			return 'error';
		}

		return $this->declined ? 'declined' : 'ok';
	}

	/**
	 * Attach MCP `_meta` to the result — here, the MCP Apps `ui.resourceUri`
	 * binding that points a host at the panel it should render for this result.
	 *
	 * @param array<string, mixed> $meta Meta payload.
	 */
	public function with_meta( array $meta ): self {
		$this->meta = null === $this->meta ? $meta : array_merge( $this->meta, $meta );
		return $this;
	}

	/**
	 * Add a note for the assistant that is not part of the tool's own result.
	 *
	 * It goes into the structured payload as well as the text: a client that
	 * reads structuredContent shows that in place of the text.
	 *
	 * @param string $notice Note.
	 */
	public function with_notice( string $notice ): self {
		$this->content[] = array(
			'type' => 'text',
			'text' => $notice,
		);

		if ( null !== $this->structured && ! wp_is_numeric_array( $this->structured ) ) {
			$this->structured['gripmcp_notice'] = $notice;
		}

		return $this;
	}

	/**
	 * The structured payload, when the result carries one.
	 *
	 * Needed when one result is wrapped in another: an approved call's result
	 * comes back through wp_approval_check, and dropping its structuredContent
	 * there would lose data the client was meant to receive.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_structured(): ?array {
		return $this->structured;
	}

	/**
	 * The plain-text content of this result, used for the activity log.
	 */
	public function get_text(): string {
		$parts = array();

		foreach ( $this->content as $block ) {
			if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
				$parts[] = (string) $block['text'];
			}
		}

		return implode( ' ', $parts );
	}

	public function to_array(): array {
		$out = array( 'content' => $this->content );

		if ( null !== $this->structured ) {
			$out['structuredContent'] = $this->structured;
		}

		if ( $this->is_error ) {
			$out['isError'] = true;
		}

		if ( null !== $this->meta ) {
			$out['_meta'] = $this->meta;
		}

		return $out;
	}
}
