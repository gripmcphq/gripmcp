<?php
/**
 * Tool: wp_media_request_upload — start an in-chat image upload.
 *
 * This is the front door for "upload an image from my computer". It does NOT
 * move any bytes through the chat. Instead it mints a short-lived, token-scoped
 * upload session on the site; the browser sends the file straight to the site's
 * own staging area, and only a small status record travels back over MCP.
 *
 * The flow:
 *   1. This tool → returns an upload URL + `upload_id`.
 *   2. The person picks image(s). On a host that renders MCP Apps this happens
 *      inline: the panel is a real drag-and-drop picker and uploads to the
 *      staging endpoint itself. Everywhere else — and whenever the host's
 *      sandbox blocks that request — the same panel hands over the link to a
 *      WordPress-hosted page that does exactly the same thing.
 *   3. The panel tells the chat once the files are staged (or, where the chat
 *      takes no message from it, adds them itself and tells the assistant
 *      through the chat context); otherwise the person says they are done.
 *   4. `wp_media_finalize_upload` moves them into the library through the same
 *      secure path every other upload uses: uploading them was the approval.
 *
 * Staged files are never in the media library, so an abandoned upload leaves
 * nothing behind but a directory that expires with the session.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Protocol\Ui_Widgets;
use GripMCP\Transport\Upload_Endpoint;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Request_Upload_Tool extends Abstract_Media_Tool {

	public function get_name(): string {
		return 'wp_media_request_upload';
	}

	public function get_title(): string {
		return __( 'Start an in-chat image upload', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Begin an upload so the person can add image files from their own computer to the WordPress media library. Call this whenever they ask to upload, add, or attach an image and have not already given you the file. On hosts that render MCP Apps it shows an inline drag-and-drop panel right in the chat; everywhere else it returns a link to an upload page — always paste that link in your reply too, since it is the path that works on every client. It does NOT move the file through the chat. When the images are uploaded the panel posts a message in the chat, or adds them itself and tells you through the chat; otherwise the person tells you. Then call wp_media_check_upload with the returned "upload_id": when it reports staged files call wp_media_finalize_upload straight away (uploading them was the person\'s approval); when it reports "done" they are already in the library, so do not add them again. Tell the person what was added and where. Pass "post_id" (with "insert_into_post" or "set_featured") here or to wp_media_finalize_upload to place the images in that post or page. If you already hold the image bytes, call wp_media_upload_file instead; if the image is at a public URL, use wp_media_upload.', 'gripmcp' );
	}

	/**
	 * MCP Apps (SEP-1865) binding: points a host at the upload panel resource so
	 * it can render it inline. Hosts that do not implement MCP Apps ignore this
	 * and use the link in the text result instead.
	 *
	 * @return array<string, mixed>
	 */
	public function get_meta(): array {
		return array(
			'ui' => array(
				'resourceUri' => Ui_Widgets::versioned( Ui_Widgets::MEDIA_UPLOAD_URI ),
			),
		);
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'post_id'          => array(
					'type'        => 'integer',
					'description' => __( 'Optional post or page to place the uploaded images in when they are finalized.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'insert_into_post' => array(
					'type'        => 'boolean',
					'description' => __( 'When true and "post_id" is set, each finalized image is inserted into that post\'s body. Ignored without "post_id".', 'gripmcp' ),
				),
				'set_featured'     => array(
					'type'        => 'boolean',
					'description' => __( 'When true and "post_id" is set, a finalized image becomes that post\'s featured image. Ignored without "post_id".', 'gripmcp' ),
				),
			),
		);
	}

	/**
	 * Starting an upload neither reads nor writes site data beyond a transient —
	 * the write (and its single approval) happens at wp_media_finalize_upload.
	 */
	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return false;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$post_id  = isset( $arguments['post_id'] ) ? (int) $arguments['post_id'] : 0;
		$insert   = ! empty( $arguments['insert_into_post'] );
		$featured = ! empty( $arguments['set_featured'] );

		if ( $post_id > 0 ) {
			$target_error = $this->post_target_error( $post_id, $context );
			if ( null !== $target_error ) {
				return $this->fail( $target_error );
			}
		}

		$session = Upload_Session::create(
			$context->user_id(),
			array(
				'post_id'  => $post_id,
				'insert'   => $insert && $post_id > 0,
				'featured' => $featured && $post_id > 0,
			)
		);

		$upload_url = Upload_Endpoint::page_url( $session['upload_id'], $session['token'] );

		$config = array(
			'uploadUrl'        => $upload_url,
			'uploadId'         => $session['upload_id'],
			// Where the inline panel POSTs each file. With this (and the token it
			// reads out of uploadUrl's fragment) the panel can do the whole upload
			// itself; without it, it falls back to offering the link.
			'postUrl'          => Upload_Endpoint::post_url(),
			// Where the panel checks progress when the person used the page
			// instead, so it can tell the chat once the images are there.
			'statusUrl'        => Upload_Endpoint::status_url(),
			'siteName'         => get_bloginfo( 'name' ),
			// No "logoUrl": current panels draw the logo themselves, and the
			// assistant reads this whole config, so an image here only costs
			// tokens. A panel a host saved from an early test build just shows
			// no logo; it draws one only when the field is set.
			'postId'           => $post_id,
			'maxBytes'         => Media_Guard::max_upload_bytes(),
			'maxFiles'         => Upload_Session::MAX_FILES,
			'expiresInMinutes' => (int) round( Upload_Session::TTL / 60 ),
		);

		$summary  = __( 'Upload started. An upload panel should appear in the chat; also share this link, which works on every client:', 'gripmcp' ) . "\n\n";
		$summary .= $upload_url . "\n\n";
		$summary .= sprintf(
			/* translators: 1: upload_id, 2: number of minutes. */
			__( 'The panel and the link do the same thing and feed the same upload. Both stay valid for %2$d minutes, and for %2$d minutes after each image uploaded. When the images are uploaded the panel posts a message in the chat, or adds them itself and tells you through the chat; otherwise the person tells you. Then call wp_media_check_upload with upload_id "%1$s": when it reports staged files, call wp_media_finalize_upload with the same upload_id straight away (uploading them was the person\'s approval); when it reports "done" they are already in the library. Tell the person what was added and where.', 'gripmcp' ),
			$session['upload_id'],
			(int) round( Upload_Session::TTL / 60 )
		);

		// A client that reads structuredContent shows the assistant this config
		// in place of the text, so what to do next goes here too.
		$config['instructions'] = sprintf(
			/* translators: %s: upload_id. */
			__( 'An upload panel should appear in the chat; also share the uploadUrl link, which works on every client and feeds the same upload. When the images are uploaded the panel posts a message in the chat, or adds them itself and tells you through the chat; otherwise the person tells you. Then call wp_media_check_upload with upload_id "%s": when it reports staged files, call wp_media_finalize_upload with the same upload_id straight away (uploading them was the person\'s approval); when it reports "done" they are already in the library. Tell the person what was added and where.', 'gripmcp' ),
			$session['upload_id']
		);

		// structuredContent is forwarded to the inline panel as its
		// `ui/notifications/tool-result` payload; the panel reads uploadUrl/logo
		// from here. The panel HTML itself is fetched via resources/read.
		return Tool_Result::text( $summary, $config )
			->with_meta( array( 'ui' => array( 'resourceUri' => Ui_Widgets::versioned( Ui_Widgets::MEDIA_UPLOAD_URI ) ) ) );
	}
}
