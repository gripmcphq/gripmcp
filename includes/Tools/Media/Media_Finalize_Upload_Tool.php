<?php
/**
 * Tool: wp_media_finalize_upload — add staged in-chat uploads to the library.
 *
 * Files the person picked were staged on the site by the browser (via
 * wp_media_request_upload's panel or page); nothing entered the media library.
 * Uploading them was the person's approval, so the assistant calls this as
 * soon as they are staged. It is the single write: each
 * staged file goes through the same secure path as every other upload —
 * Abstract_Media_Tool::sideload_into_library(), which re-checks the type against
 * the bytes on disk, refuses executable/scriptable files, and enforces the size
 * limit — and only then becomes an attachment. The session is consumed either
 * way, so its staged files never linger.
 *
 * The upload panel calls this too, when the chat takes no message from it. A
 * claim on the session keeps two finalizes from adding the same files, and a
 * finalize after the session was used up answers with what was added.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Media_Finalize_Upload_Tool extends Abstract_Media_Tool {

	public function get_name(): string {
		return 'wp_media_finalize_upload';
	}

	public function get_title(): string {
		return __( 'Add staged uploads to the library', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Add the files a person staged with wp_media_request_upload to the WordPress media library. Call this as soon as wp_media_check_upload reports staged files: the person uploading them was their approval, so ask nothing more. Pass the "upload_id", and "post_id" with "insert_into_post" or "set_featured" to place the images in a post or page (these replace what wp_media_request_upload was given). Each staged file is validated again by its actual content and then added to the library. Afterwards, tell the person what was added and where. The upload session is used up by this call: to add more, start again with wp_media_request_upload. If the upload panel already added them, this answers "already added" with the attachment ids instead of adding them twice.', 'gripmcp' );
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'upload_id' ),
			'properties'           => array(
				'upload_id'        => array(
					'type'        => 'string',
					'description' => __( 'The upload_id returned by wp_media_request_upload.', 'gripmcp' ),
					'maxLength'   => 64,
				),
				'post_id'          => array(
					'type'        => 'integer',
					'description' => __( 'Post or page to place the images in. Replaces the post_id the upload was started with.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'insert_into_post' => array(
					'type'        => 'boolean',
					'description' => __( 'Insert each image into the post\'s body. Needs a post_id (given here or when the upload was started).', 'gripmcp' ),
				),
				'set_featured'     => array(
					'type'        => 'boolean',
					'description' => __( 'Make the first image the post\'s featured image. Needs a post_id (given here or when the upload was started).', 'gripmcp' ),
				),
			),
		);
	}

	/**
	 * Where the images go: what this call says, else what the upload was
	 * started with. Inserting and the featured image need a post.
	 *
	 * @param array<string, mixed> $session   Session data.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @return array{post_id:int, insert:bool, featured:bool}
	 */
	private static function placement( array $session, array $arguments ): array {
		$post_id  = isset( $arguments['post_id'] ) ? (int) $arguments['post_id'] : (int) ( $session['post_id'] ?? 0 );
		$insert   = array_key_exists( 'insert_into_post', $arguments ) ? ! empty( $arguments['insert_into_post'] ) : ! empty( $session['insert'] );
		$featured = array_key_exists( 'set_featured', $arguments ) ? ! empty( $arguments['set_featured'] ) : ! empty( $session['featured'] );

		return array(
			'post_id'  => max( 0, $post_id ),
			'insert'   => $insert && $post_id > 0,
			'featured' => $featured && $post_id > 0,
		);
	}

	protected function is_read_only(): bool {
		return false;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$upload_id = isset( $arguments['upload_id'] ) ? (string) $arguments['upload_id'] : '';

		$session = Upload_Session::get( $upload_id );

		if ( null === $session ) {
			return $this->already_done( $upload_id, $context );
		}

		if ( (int) ( $session['user_id'] ?? 0 ) !== $context->user_id() ) {
			return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
		}

		if ( empty( $session['files'] ) ) {
			return $this->fail( __( 'Nothing has been staged for this upload yet. Ask the person to pick files on the upload page, then check again with wp_media_check_upload.', 'gripmcp' ) );
		}

		$place   = self::placement( $session, $arguments );
		$post_id = $place['post_id'];

		// Re-check the post is still writable now, at the moment of the write.
		if ( $post_id > 0 ) {
			$target_error = $this->post_target_error( $post_id, $context );
			if ( null !== $target_error ) {
				return $this->fail( $target_error );
			}
		}

		// One finalize at a time: the upload panel and the assistant can both
		// call this for the same upload.
		if ( ! Upload_Session::claim( $upload_id ) ) {
			return $this->fail( __( 'These images are being added right now by another request (the upload panel, most likely). Wait a few seconds, then call wp_media_check_upload to see what was added.', 'gripmcp' ) );
		}

		try {
			// Read again under the claim: a finalize that held it a moment ago
			// may have used the session up.
			$session = Upload_Session::get( $upload_id );

			if ( null === $session ) {
				return $this->already_done( $upload_id, $context );
			}

			return $this->add_files( $upload_id, $session, $place );
		} finally {
			Upload_Session::release( $upload_id );
		}
	}

	/**
	 * The answer for an upload whose session is gone: what finalizing it
	 * added, when it was finalized, else expired.
	 *
	 * @param string          $upload_id Session id.
	 * @param Request_Context $context   Context.
	 */
	private function already_done( string $upload_id, Request_Context $context ): Tool_Result {
		$done = Upload_Session::finished( $upload_id );

		if ( null === $done ) {
			return $this->fail( __( 'That upload link has expired or is unknown. Start a new one with wp_media_request_upload.', 'gripmcp' ) );
		}

		if ( (int) ( $done['user_id'] ?? 0 ) !== $context->user_id() ) {
			return $this->fail( __( 'That upload was started by a different user.', 'gripmcp' ) );
		}

		$ids = array_values( array_map( 'intval', (array) ( $done['added'] ?? array() ) ) );

		if ( empty( $ids ) ) {
			return $this->fail( __( 'This upload was already finished, and none of its files could be added. Start a new one with wp_media_request_upload if the person wants to try again.', 'gripmcp' ) );
		}

		return $this->data(
			array(
				'status'  => 'done',
				'added'   => $ids,
				'post_id' => (int) ( $done['post_id'] ?? 0 ) > 0 ? (int) $done['post_id'] : null,
				'placed'  => ! empty( $done['placed'] ),
			),
			self::done_sentence( $done )
		);
	}

	/**
	 * The sentence for an upload that was already finalized, for this tool
	 * and wp_media_check_upload.
	 *
	 * @param array<string, mixed> $done Upload_Session::finished() record.
	 */
	public static function done_sentence( array $done ): string {
		$ids = array_values( array_map( 'intval', (array) ( $done['added'] ?? array() ) ) );

		$sentence = sprintf(
			/* translators: 1: number of images, 2: comma-separated attachment ids. */
			_n(
				'Already added: %1$d image from this upload is in the media library (attachment %2$s). Do not add it again; tell the person what was added if you have not.',
				'Already added: %1$d images from this upload are in the media library (attachments %2$s). Do not add them again; tell the person what was added if you have not.',
				count( $ids ),
				'gripmcp'
			),
			count( $ids ),
			implode( ', ', $ids )
		);

		if ( ! empty( $done['placed'] ) && (int) ( $done['post_id'] ?? 0 ) > 0 ) {
			$sentence .= ' ' . sprintf(
				/* translators: %d: post id. */
				__( 'They were placed in post %d.', 'gripmcp' ),
				(int) $done['post_id']
			);
		}

		return $sentence;
	}

	/**
	 * Add a claimed session's staged files to the library, then record what
	 * was added and use the session up.
	 *
	 * @param string                                         $upload_id Session id.
	 * @param array<string, mixed>                           $session   Session data.
	 * @param array{post_id:int, insert:bool, featured:bool} $place     Where the images go.
	 */
	private function add_files( string $upload_id, array $session, array $place ): Tool_Result {
		$files   = array_values( (array) ( $session['files'] ?? array() ) );
		$post_id = $place['post_id'];

		if ( empty( $files ) ) {
			return $this->fail( __( 'Nothing has been staged for this upload yet. Ask the person to pick files on the upload page, then check again with wp_media_check_upload.', 'gripmcp' ) );
		}

		$dir = Upload_Session::dir( $session );

		$this->load_media_includes();

		$uploaded = array();
		$errors   = array();
		$inserted = 0;
		$featured = false;

		foreach ( $files as $index => $file ) {
			$name   = (string) ( $file['name'] ?? '' );
			$stored = (string) ( $file['stored'] ?? '' );
			$path   = ( '' !== $dir && '' !== $stored ) ? $dir . '/' . $stored : '';

			if ( '' === $path || ! is_file( $path ) ) {
				$errors[] = sprintf(
					/* translators: %s: file name. */
					__( '"%s" was no longer on disk and could not be added.', 'gripmcp' ),
					'' !== $name ? $name : $stored
				);
				continue;
			}

			// The upload page takes pictures only, and whoever holds its link
			// chose this file and its name. So ask WordPress what it would
			// store the file as, under that name, and add it only when the
			// answer is a picture: nothing staged as an image leaves here as a
			// page or a script, whatever its name was made to look like. No
			// answer at all (a type this site does not accept, or contents
			// that do not match the name) is refused below, by
			// sideload_into_library(), which says so.
			$as_type = (string) wp_check_filetype_and_ext( $path, $name )['type'];

			if ( '' !== $as_type && ! Media_Guard::is_picture( $as_type ) ) {
				$errors[] = sprintf(
					/* translators: %s: file name. */
					__( '"%s" could not be added: only picture files (such as JPEG, PNG, GIF or WebP) can be added from the upload page.', 'gripmcp' ),
					'' !== $name ? $name : $stored
				);
				continue;
			}

			// Featured image only makes sense once; apply it to the first file.
			$args = array(
				'set_featured'     => $place['featured'] && 0 === $index,
				'insert_into_post' => $place['insert'],
			);

			// sideload_into_library() moves the staged file into uploads (or
			// cleans it up on failure), re-validating type against content first.
			$attachment = $this->sideload_into_library( $path, $name, $args, $post_id );

			if ( is_wp_error( $attachment ) ) {
				$errors[] = sprintf(
					/* translators: 1: file name, 2: error message. */
					__( '"%1$s" could not be added: %2$s', 'gripmcp' ),
					'' !== $name ? $name : $stored,
					$attachment->get_error_message()
				);
				continue;
			}

			$actions = $this->apply_post_actions( (int) $attachment['id'], $post_id, $args );

			if ( $actions['featured'] ) {
				$featured = true;
			}
			if ( $actions['inserted'] ) {
				++$inserted;
			}

			$uploaded[] = array_merge(
				$attachment,
				array(
					'attached_to' => $post_id > 0 ? $post_id : null,
					'featured'    => $actions['featured'],
					'inserted'    => $actions['inserted'],
				)
			);

			if ( null !== $actions['warning'] ) {
				$errors[] = $actions['warning'];
			}
		}

		// The session is spent regardless of per-file outcomes; purge staged
		// files so nothing lingers on disk, and keep what was added so a
		// later call hears "already added".
		Upload_Session::finish(
			$upload_id,
			$session,
			array(
				'added'   => array_map( static fn( array $one ): int => (int) $one['id'], $uploaded ),
				'post_id' => $post_id,
				'placed'  => $inserted > 0 || $featured,
			)
		);

		// The same note for every file (an Elementor page, say) is given once.
		$errors = array_values( array_unique( $errors ) );

		if ( empty( $uploaded ) ) {
			return $this->fail(
				__( 'None of the staged files could be added.', 'gripmcp' ) . ' ' . implode( ' ', $errors )
			);
		}

		$summary = sprintf(
			/* translators: %d: number of files added. */
			_n( 'Added %d file to the media library.', 'Added %d files to the media library.', count( $uploaded ), 'gripmcp' ),
			count( $uploaded )
		);

		if ( $post_id > 0 && $inserted > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: 1: number inserted, 2: post id. */
				_n( 'Placed %1$d in post %2$d.', 'Placed %1$d in post %2$d.', $inserted, 'gripmcp' ),
				$inserted,
				$post_id
			);
		}

		if ( $featured ) {
			$summary .= ' ' . __( 'Set the featured image.', 'gripmcp' );
		}

		if ( ! empty( $errors ) ) {
			$summary .= ' ' . implode( ' ', $errors );
		}

		// Nothing asked to show them anywhere: say so, so "added" is not read
		// as "on the page", and say how to place them.
		if ( ! $place['insert'] && ! $place['featured'] ) {
			$summary .= ' ' . ( $post_id > 0
				? sprintf(
					/* translators: %d: post id. */
					_n( 'It is attached to post %d (listed with its media) but not shown in it. To show it there, call wp_media_insert with its attachment id.', 'They are attached to post %d (listed with its media) but not shown in it. To show one there, call wp_media_insert with its attachment id.', count( $uploaded ), 'gripmcp' ),
					$post_id
				)
				: _n( 'It is in the media library, not in any post or page. To show it on a page, call wp_media_insert with its attachment id and that page\'s post_id.', 'They are in the media library, not in any post or page. To show one on a page, call wp_media_insert with its attachment id and that page\'s post_id.', count( $uploaded ), 'gripmcp' ) );
		}

		return $this->data(
			array(
				'uploaded' => $uploaded,
				'errors'   => $errors,
				'post_id'  => $post_id > 0 ? $post_id : null,
				'placed'   => $inserted > 0 || $featured,
			),
			$summary
		);
	}
}
