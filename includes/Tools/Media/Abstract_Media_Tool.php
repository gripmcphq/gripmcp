<?php
/**
 * Shared behaviour for media library tools.
 *
 * Three jobs are easy to get subtly wrong and are needed by more than one tool:
 * deciding whether a filename is safe to accept at all, turning a file already
 * on disk into a real attachment (image sizes, alt text, caption), and writing
 * the resulting markup into a post. They live here so the URL importer, the
 * direct byte upload, and the standalone insert tool all behave identically.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Media;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Post_Access;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

abstract class Abstract_Media_Tool extends Abstract_Tool {

	/**
	 * Blocks whose inner blocks can be anything, so media may sit beside a
	 * child of theirs. Inside any other parent (a list, buttons, a navigation)
	 * media placed at an anchor goes next to the parent instead.
	 */
	private const OPEN_CONTAINERS = array( 'core/group', 'core/column', 'core/cover', 'core/media-text', 'core/details' );

	public function get_group(): string {
		return 'media';
	}

	protected function required_capability(): string {
		return 'upload_files';
	}

	/**
	 * Pull in the wp-admin helpers the media path needs.
	 *
	 * These are not loaded on a REST request, and each one is fatal by omission
	 * rather than merely absent.
	 */
	protected function load_media_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/**
	 * Largest payload this site will accept, in bytes.
	 *
	 * Delegates to Media_Guard so the tools and the browser-facing upload
	 * endpoint share one ceiling.
	 */
	protected function max_upload_bytes(): int {
		return Media_Guard::max_upload_bytes();
	}

	/**
	 * The extensions this site refuses through MCP.
	 *
	 * @return array<int, string>
	 */
	protected function blocked_extensions(): array {
		return Media_Guard::blocked_extensions();
	}

	/**
	 * Reject a filename whose *any* extension segment is one we refuse.
	 *
	 * The rule (every segment after the first, so double extensions like
	 * "invoice.php.png" are caught) lives in Media_Guard and is shared with the
	 * upload endpoint. This wrapper keeps the method the media tools already call.
	 *
	 * @param string $filename Raw, unsanitized filename.
	 * @return string|null Error message, or null when the name is acceptable.
	 */
	protected function filename_error( string $filename ): ?string {
		return Media_Guard::filename_error( $filename );
	}

	/**
	 * Verify a post exists and the caller may edit it.
	 *
	 * @param int             $post_id Post id.
	 * @param Request_Context $context Context.
	 * @return string|null Error message, or null when the post is writable.
	 */
	protected function post_target_error( int $post_id, Request_Context $context ): ?string {
		if ( $post_id <= 0 ) {
			return null;
		}

		if ( ! get_post( $post_id ) ) {
			return sprintf(
				/* translators: %d: post id. */
				__( 'No post or page found with id %d.', 'gripmcp' ),
				$post_id
			);
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return __( 'You do not have permission to edit that post.', 'gripmcp' );
		}

		// An order is changed by WooCommerce, and a font's body is its
		// settings, so neither takes media.
		$target = get_post( $post_id );
		$change = $target instanceof \WP_Post ? Post_Access::change_error( $target, Post_Access::CHANGE_UPDATE ) : '';
		if ( '' !== $change ) {
			return $change;
		}

		// Images placed in, or featured on, a trashed post would be seen by no
		// one, and it may have been trashed after the upload was started.
		if ( 'trash' === get_post_status( $post_id ) ) {
			return sprintf(
				/* translators: %d: post id. */
				__( 'Post %d is in the trash, so nothing was added to it. Restore it first, or add the images to the media library without a post.', 'gripmcp' ),
				$post_id
			);
		}

		return null;
	}

	/**
	 * Turn a file already on disk into an attachment.
	 *
	 * The file is *moved* into the uploads directory by wp_handle_sideload(),
	 * so the caller must not reuse the source path afterwards.
	 *
	 * @param string               $temp_path Absolute path to the source file.
	 * @param string               $filename  Desired filename, including extension.
	 * @param array<string, mixed> $arguments Tool arguments (title/alt/caption/description).
	 * @param int                  $post_id   Post to attach to, or 0.
	 * @return array<string, mixed>|\WP_Error Attachment payload, or an error.
	 */
	protected function sideload_into_library( string $temp_path, string $filename, array $arguments, int $post_id ) {
		$this->load_media_includes();

		// Validate the type against the bytes on disk, not just the name: for
		// images this compares the real content and can correct the extension.
		$checked = wp_check_filetype_and_ext( $temp_path, $filename );

		if ( ! empty( $checked['proper_filename'] ) ) {
			$filename = (string) $checked['proper_filename'];
		}

		// Always, whatever the caller checked: this is the name WordPress is
		// given. A browser upload is named in one request and added in
		// another, and a corrected name is a fresh chance to smuggle
		// something past us.
		$error = $this->filename_error( $filename );
		if ( null !== $error ) {
			$this->cleanup( $temp_path );
			return new \WP_Error( 'gripmcp_media_type', $error );
		}

		if ( empty( $checked['type'] ) ) {
			$this->cleanup( $temp_path );
			return new \WP_Error(
				'gripmcp_media_type',
				sprintf(
					/* translators: %s: filename. */
					__( 'The file type of "%s" is not permitted on this site, or its contents do not match its extension. WordPress decides which file types a site accepts; check the file and its extension.', 'gripmcp' ),
					$filename
				)
			);
		}

		// Media_Guard::sideload() is wp_handle_sideload() with the name rules
		// applied once more to the name WordPress wrote.
		$sideload = Media_Guard::sideload( $temp_path, $filename );

		if ( isset( $sideload['error'] ) ) {
			$this->cleanup( $temp_path );
			return new \WP_Error(
				'gripmcp_media_sideload',
				sprintf(
					/* translators: %s: error message. */
					__( 'Upload failed: %s', 'gripmcp' ),
					(string) $sideload['error']
				)
			);
		}

		$attachment = array(
			'post_mime_type' => (string) $sideload['type'],
			'post_title'     => isset( $arguments['title'] ) && '' !== (string) $arguments['title']
				? sanitize_text_field( (string) $arguments['title'] )
				: sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) ),
			'post_content'   => isset( $arguments['description'] ) ? wp_kses_post( (string) $arguments['description'] ) : '',
			'post_excerpt'   => isset( $arguments['caption'] ) ? sanitize_text_field( (string) $arguments['caption'] ) : '',
			'post_status'    => 'inherit',
		);

		// wp_insert_attachment() unslashes the post fields it receives, as
		// wp_insert_post() does, so they are slashed first.
		$attachment_id = wp_insert_attachment( wp_slash( $attachment ), (string) $sideload['file'], $post_id, true );

		if ( is_wp_error( $attachment_id ) ) {
			// Remove the orphaned file so a failure does not litter uploads.
			$this->cleanup( (string) $sideload['file'] );
			return $attachment_id;
		}

		$attachment_id = (int) $attachment_id;

		$metadata = wp_generate_attachment_metadata( $attachment_id, (string) $sideload['file'] );
		if ( ! empty( $metadata ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		if ( isset( $arguments['alt'] ) && '' !== (string) $arguments['alt'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $arguments['alt'] ) ) );
		}

		return array(
			'id'        => $attachment_id,
			'url'       => wp_get_attachment_url( $attachment_id ),
			// As stored and read by a person: get_the_title() would send
			// "Tom &#038; Jerry".
			'title'     => Post_Presenter::title( $attachment_id ),
			'filename'  => wp_basename( (string) $sideload['file'] ),
			'mime_type' => (string) $sideload['type'],
			'width'     => isset( $metadata['width'] ) ? (int) $metadata['width'] : null,
			'height'    => isset( $metadata['height'] ) ? (int) $metadata['height'] : null,
			'filesize'  => file_exists( (string) $sideload['file'] ) ? (int) filesize( (string) $sideload['file'] ) : null,
		);
	}

	/**
	 * Apply the optional post-side effects of an upload: featured image and
	 * placing the media in the post body.
	 *
	 * The attachment already exists by the time this runs, so a failure here is
	 * reported as a warning rather than failing the whole call — telling the
	 * assistant "upload failed" when the file is sitting in the library would
	 * only invite a duplicate upload.
	 *
	 * @param int                  $attachment_id Attachment id.
	 * @param int                  $post_id       Target post, or 0.
	 * @param array<string, mixed> $arguments     Tool arguments.
	 * @return array<string, mixed> Keys: featured, inserted, warning.
	 */
	protected function apply_post_actions( int $attachment_id, int $post_id, array $arguments ): array {
		$out = array(
			'featured' => false,
			'inserted' => false,
			'warning'  => null,
		);

		if ( $post_id <= 0 ) {
			return $out;
		}

		if ( ! empty( $arguments['set_featured'] ) ) {
			$featured = self::set_featured( $post_id, $attachment_id );

			$out['featured'] = true === $featured;
			if ( is_string( $featured ) ) {
				$out['warning'] = $featured;
			}
		}

		if ( empty( $arguments['insert_into_post'] ) ) {
			return $out;
		}

		// Elementor renders the page from its own data, so markup added to
		// the body would never show while the upload reported it placed.
		// wp_media_insert refuses the same.
		if ( Elementor_Support::builds( $post_id ) ) {
			$out['warning'] = self::join_warnings( $out['warning'], __( 'It was added to the media library but not to the post\'s content.', 'gripmcp' ) . ' ' . Elementor_Support::image_note( $post_id ) );
			return $out;
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			$out['warning'] = self::join_warnings( $out['warning'], __( 'The file was uploaded but could not be placed in the post: the post could no longer be loaded.', 'gripmcp' ) );
			return $out;
		}

		$format = $this->resolve_format( $post, 'auto' );

		$markup = $this->build_embed_markup(
			$attachment_id,
			array(
				'format'  => $format,
				'size'    => 'large',
				'align'   => 'none',
				'link_to' => 'none',
				'alt'     => isset( $arguments['alt'] ) ? (string) $arguments['alt'] : '',
				'caption' => isset( $arguments['caption'] ) ? (string) $arguments['caption'] : '',
			)
		);

		$spliced = $this->splice_into_post( $post, $markup, 'append', '' );

		if ( is_wp_error( $spliced ) ) {
			$out['warning'] = self::join_warnings(
				$out['warning'],
				sprintf(
					/* translators: %s: error message. */
					__( 'The file was uploaded but could not be placed in the post: %s', 'gripmcp' ),
					$spliced->get_error_message()
				)
			);
			return $out;
		}

		$out['inserted'] = true;

		return $out;
	}

	/**
	 * Make an attachment a post's featured image: true when it is one now,
	 * or why it is not. Only an image can be one: set_post_thumbnail() turns
	 * a PDF down without saying why. It also answers false when the image
	 * already was the featured one, which is no failure.
	 *
	 * @param int $post_id       Post.
	 * @param int $attachment_id Attachment.
	 * @return true|string
	 */
	protected static function set_featured( int $post_id, int $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return __( 'Only an image can be a featured image, so this file was not made the post\'s featured image.', 'gripmcp' );
		}

		set_post_thumbnail( $post_id, $attachment_id );

		return (int) get_post_thumbnail_id( $post_id ) === $attachment_id
			? true
			: __( 'WordPress did not make it the featured image.', 'gripmcp' );
	}

	/**
	 * Two warnings as one, either of which may be missing.
	 *
	 * @param string|null $first  A warning, or null.
	 * @param string      $second Another.
	 */
	private static function join_warnings( ?string $first, string $second ): string {
		return null === $first || '' === $first ? $second : $first . ' ' . $second;
	}

	/**
	 * Build the markup that embeds an attachment in post content.
	 *
	 * @param int                  $attachment_id Attachment id.
	 * @param array<string, mixed> $options       size, align, caption, alt, link_to, format.
	 */
	protected function build_embed_markup( int $attachment_id, array $options ): string {
		$mime     = (string) get_post_mime_type( $attachment_id );
		$is_image = 0 === strpos( $mime, 'image/' );
		$blocks   = 'html' !== ( $options['format'] ?? 'blocks' );

		return $is_image
			? $this->build_image_markup( $attachment_id, $options, $blocks )
			: $this->build_file_markup( $attachment_id, $options, $blocks );
	}

	/**
	 * Image markup, as a core image block or a plain figure.
	 *
	 * @param int                  $attachment_id Attachment id.
	 * @param array<string, mixed> $options       Options.
	 * @param bool                 $blocks        Emit block markup.
	 */
	private function build_image_markup( int $attachment_id, array $options, bool $blocks ): string {
		$size  = (string) ( $options['size'] ?? 'large' );
		$align = (string) ( $options['align'] ?? 'none' );
		$link  = (string) ( $options['link_to'] ?? 'none' );

		$src = wp_get_attachment_image_src( $attachment_id, $size );
		$url = is_array( $src ) ? (string) $src[0] : (string) wp_get_attachment_url( $attachment_id );

		$alt = isset( $options['alt'] ) && '' !== (string) $options['alt']
			? (string) $options['alt']
			: (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

		$caption = isset( $options['caption'] ) ? (string) $options['caption'] : '';

		$href = '';
		if ( 'media' === $link ) {
			$href = (string) wp_get_attachment_url( $attachment_id );
		} elseif ( 'attachment' === $link ) {
			$href = (string) get_attachment_link( $attachment_id );
		}

		$img = sprintf(
			'<img src="%1$s" alt="%2$s" class="wp-image-%3$d"/>',
			esc_url( $url ),
			esc_attr( $alt ),
			$attachment_id
		);

		if ( '' !== $href ) {
			$img = sprintf( '<a href="%s">%s</a>', esc_url( $href ), $img );
		}

		$figcaption = '' !== $caption
			? sprintf( '<figcaption class="wp-element-caption">%s</figcaption>', wp_kses_post( $caption ) )
			: '';

		$classes = array( 'wp-block-image' );
		if ( 'none' !== $align && '' !== $align ) {
			$classes[] = 'align' . $align;
		}
		$classes[] = 'size-' . $size;

		$figure = sprintf(
			'<figure class="%1$s">%2$s%3$s</figure>',
			esc_attr( implode( ' ', $classes ) ),
			$img,
			$figcaption
		);

		if ( ! $blocks ) {
			return $figure;
		}

		$attributes = array(
			'id'              => $attachment_id,
			'sizeSlug'        => $size,
			'linkDestination' => $link,
		);

		if ( 'none' !== $align && '' !== $align ) {
			$attributes['align'] = $align;
		}

		return sprintf(
			"<!-- wp:image %s -->\n%s\n<!-- /wp:image -->",
			(string) wp_json_encode( $attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			$figure
		);
	}

	/**
	 * Non-image markup, as a core file block or a plain link.
	 *
	 * @param int                  $attachment_id Attachment id.
	 * @param array<string, mixed> $options       Options.
	 * @param bool                 $blocks        Emit block markup.
	 */
	private function build_file_markup( int $attachment_id, array $options, bool $blocks ): string {
		$url = (string) wp_get_attachment_url( $attachment_id );

		$label = isset( $options['caption'] ) && '' !== (string) $options['caption']
			? (string) $options['caption']
			: (string) get_the_title( $attachment_id );

		if ( '' === $label ) {
			$label = wp_basename( $url );
		}

		if ( ! $blocks ) {
			return sprintf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html( $label ) );
		}

		$inner = sprintf(
			'<div class="wp-block-file"><a id="wp-block-file--media-%1$d" href="%2$s">%3$s</a><a href="%2$s" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-%1$d">%4$s</a></div>',
			$attachment_id,
			esc_url( $url ),
			esc_html( $label ),
			esc_html__( 'Download', 'gripmcp' )
		);

		return sprintf(
			"<!-- wp:file %s -->\n%s\n<!-- /wp:file -->",
			(string) wp_json_encode(
				array(
					'id'   => $attachment_id,
					'href' => $url,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			),
			$inner
		);
	}

	/**
	 * Decide whether a post's body should receive block or classic markup.
	 *
	 * An empty body gets blocks — that is what the editor would produce today.
	 * A body that already contains blocks gets blocks. Anything else is classic
	 * HTML, because dropping a block comment into a classic post makes the
	 * editor offer to convert the whole document.
	 *
	 * @param \WP_Post $post      Post.
	 * @param string   $requested auto|blocks|html.
	 */
	protected function resolve_format( \WP_Post $post, string $requested ): string {
		if ( 'blocks' === $requested || 'html' === $requested ) {
			return $requested;
		}

		$content = (string) $post->post_content;

		if ( '' === trim( $content ) ) {
			return 'blocks';
		}

		return has_blocks( $content ) ? 'blocks' : 'html';
	}

	/**
	 * Splice markup into a post's content and save it.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $markup   Markup to insert.
	 * @param string   $position append|prepend|before|after|replace.
	 * @param string   $anchor   Text to position against, for before/after/replace.
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function splice_into_post( \WP_Post $post, string $markup, string $position, string $anchor ) {
		$content = (string) $post->post_content;

		if ( in_array( $position, array( 'before', 'after', 'replace' ), true ) ) {
			if ( '' === $anchor ) {
				return new \WP_Error(
					'gripmcp_media_anchor',
					sprintf(
						/* translators: %s: position value. */
						__( 'Position "%s" needs an "anchor" — the existing text to position the media against.', 'gripmcp' ),
						$position
					)
				);
			}

			$count = substr_count( $content, $anchor );

			if ( 0 === $count ) {
				return new \WP_Error(
					'gripmcp_media_anchor',
					__( 'That anchor text was not found in the post content. Read the post with wp_posts_get first and copy the exact stored text — WordPress may store curly quotes or HTML entities where the rendered page shows plain characters.', 'gripmcp' )
				);
			}

			if ( $count > 1 ) {
				return new \WP_Error(
					'gripmcp_media_anchor',
					sprintf(
						/* translators: %d: number of matches. */
						__( 'That anchor text appears %d times in the post, so the insertion point is ambiguous. Include more surrounding text to make it unique.', 'gripmcp' ),
						$count
					)
				);
			}

			$updated = $this->place_at_anchor( $content, $markup, $position, (int) strpos( $content, $anchor ), strlen( $anchor ) );

			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		} elseif ( 'prepend' === $position ) {
			$updated = '' === trim( $content ) ? $markup : $markup . "\n\n" . $content;
		} else {
			$updated = '' === trim( $content ) ? $markup : rtrim( $content ) . "\n\n" . $markup;
		}

		// The site's saved styles are a theme.json document, which media
		// markup would break: checked as wp_posts_update checks it.
		$change = Post_Access::change_error( $post, Post_Access::CHANGE_UPDATE, array( 'post_content' => $updated ) );
		if ( '' !== $change ) {
			return new \WP_Error( 'gripmcp_forbidden', $change );
		}

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => (int) $post->ID,
					'post_content' => $updated,
				)
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'post_id'   => (int) $post->ID,
			'position'  => $position,
			'permalink' => get_permalink( (int) $post->ID ),
		);
	}

	/**
	 * Insert markup before, after, or in place of an anchor, next to the block
	 * or paragraph that holds it rather than inside it.
	 *
	 * Splicing at the anchor itself would put an image block inside a
	 * paragraph block — an invalid block tree the editor flags as broken, and
	 * a <figure> inside a <p>, which browsers split apart. So "before" and
	 * "after" go outside the enclosing block. "replace" replaces the whole
	 * block when the anchor is all of its visible text, and otherwise removes
	 * the anchor and puts the media straight after the block.
	 *
	 * @param string $content  Post content.
	 * @param string $markup   Markup to insert.
	 * @param string $position before|after|replace.
	 * @param int    $offset   Byte offset of the anchor.
	 * @param int    $length   Byte length of the anchor.
	 * @return string|\WP_Error Updated content.
	 */
	private function place_at_anchor( string $content, string $markup, string $position, int $offset, int $length ) {
		$end  = $offset + $length;
		$unit = null;

		// Text inside a tag (a link's title, an alt attribute) or a comment is
		// not something a reader sees, and cutting it out would quietly damage
		// that markup.
		if ( $this->cuts_into_markup( $content, $offset, $end ) ) {
			return new \WP_Error(
				'gripmcp_media_anchor',
				__( 'That anchor text is inside the page\'s markup (a tag, an attribute such as a link title, or a comment), not its visible text. Use a phrase or placeholder that readers can see.', 'gripmcp' )
			);
		}

		// Replacing an anchor that holds half of an element ("X</strong>
		// end") would leave the other half unclosed.
		if ( 'replace' === $position && ! $this->tags_balanced( substr( $content, $offset, $length ) ) ) {
			return new \WP_Error(
				'gripmcp_media_anchor',
				__( 'That anchor text starts inside one piece of formatting (bold, a link…) and ends outside it, so replacing it would break the page\'s markup. Use text that lies wholly inside, or wholly outside, the formatting.', 'gripmcp' )
			);
		}

		if ( has_blocks( $content ) ) {
			$unit = $this->enclosing_block( $content, $offset, $end );
			if ( is_wp_error( $unit ) ) {
				return $unit;
			}
		}

		if ( null === $unit ) {
			$unit = $this->enclosing_paragraph( $content, $offset, $end );
		}

		// Not inside any block or paragraph (bare classic text, or an anchor
		// spanning several blocks): place the media at the anchor itself.
		if ( null === $unit ) {
			if ( 'before' === $position ) {
				return substr( $content, 0, $offset ) . $markup . "\n\n" . substr( $content, $offset );
			}
			if ( 'after' === $position ) {
				return substr( $content, 0, $end ) . "\n\n" . $markup . substr( $content, $end );
			}
			return substr( $content, 0, $offset ) . $markup . substr( $content, $end );
		}

		list( $start, $stop ) = $unit;

		if ( 'before' === $position ) {
			return substr( $content, 0, $start ) . $markup . "\n\n" . substr( $content, $start );
		}

		if ( 'after' === $position ) {
			return substr( $content, 0, $stop ) . "\n\n" . $markup . substr( $content, $stop );
		}

		// The block as it would read with the anchor taken out.
		list( $before, $after ) = $this->close_gap(
			substr( $content, $start, $offset - $start ),
			substr( $content, $end, $stop - $end )
		);
		$rest = $before . $after;

		if ( '' === $this->visible_text( $rest ) ) {
			return substr( $content, 0, $start ) . $markup . substr( $content, $stop );
		}

		return substr( $content, 0, $start ) . $rest . "\n\n" . $markup . substr( $content, $stop );
	}

	/**
	 * Whether either end of an anchor falls inside an HTML tag or comment.
	 * An anchor may contain whole tags; it may not start or stop inside one.
	 *
	 * @param string $content Post content.
	 * @param int    $from    Anchor start offset.
	 * @param int    $to      Anchor end offset.
	 */
	private function cuts_into_markup( string $content, int $from, int $to ): bool {
		// Comments, then tags, allowing ">" inside quoted attribute values.
		$pattern = '/<!--.*?-->|<\/?[a-zA-Z][^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>/s';

		if ( ! preg_match_all( $pattern, $content, $tags, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}

		foreach ( $tags[0] as $tag ) {
			$tag_start = (int) $tag[1];
			$tag_end   = $tag_start + strlen( (string) $tag[0] );

			if ( ( $from > $tag_start && $from < $tag_end ) || ( $to > $tag_start && $to < $tag_end ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every element opened in a piece of markup is closed in it, and
	 * nothing is closed that it did not open. Void elements (<br>, <img>…)
	 * and self-closed ones need no closing tag.
	 *
	 * @param string $markup Markup.
	 */
	private function tags_balanced( string $markup ): bool {
		if ( ! preg_match_all( '#<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*?(/?)>#', $markup, $tags, PREG_SET_ORDER ) ) {
			return true;
		}

		$void  = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );
		$stack = array();

		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2] );

			if ( in_array( $name, $void, true ) || '/' === $tag[3] ) {
				continue;
			}

			if ( '/' !== $tag[1] ) {
				$stack[] = $name;
				continue;
			}

			if ( array_pop( $stack ) !== $name ) {
				return false;
			}
		}

		return empty( $stack );
	}

	/**
	 * Tidy the spaces left where an anchor was cut out of a sentence: one
	 * space between two words, and none before punctuation or at either end
	 * of the paragraph.
	 *
	 * @param string $before Block content before the anchor.
	 * @param string $after  Block content after the anchor.
	 * @return array{0:string, 1:string}
	 */
	private function close_gap( string $before, string $after ): array {
		// An inline element the anchor was the whole text of ("Bold
		// <strong>X</strong> word") would be left empty; it goes too.
		while ( 1 === preg_match( '#<(strong|b|em|i|u|s|span|a|mark|code|small|sub|sup|del|ins)\b[^>]*>$#i', $before, $open )
			&& 1 === preg_match( '#^</' . $open[1] . '\s*>#i', $after, $close ) ) {
			$before = substr( $before, 0, -strlen( $open[0] ) );
			$after  = substr( $after, strlen( $close[0] ) );
		}

		// A no-break space counts as a space, written either way.
		$space        = '(?:[ \t]|&nbsp;|&#160;|\xC2\xA0)';
		$space_before = 1 === preg_match( '/' . $space . '$/', $before );

		if ( $space_before && 1 === preg_match( '/^' . $space . '/', $after ) ) {
			$after = (string) preg_replace( '/^' . $space . '+/', '', $after );
		}

		if ( $space_before && ( '' === $this->visible_text( $after ) || 1 === preg_match( '/^[.,;:!?)]/', $after ) ) ) {
			$before = (string) preg_replace( '/' . $space . '+$/', '', $before );
		}

		if ( '' === $this->visible_text( $before ) ) {
			$after = (string) preg_replace( '/^' . $space . '+/', '', $after );
		}

		return array( $before, $after );
	}

	/**
	 * Byte span of the block that should receive media placed at an anchor:
	 * the innermost block containing it, moved out of any parent that only
	 * accepts particular children. Null when no block contains the anchor.
	 *
	 * Delimiters are found with the same pattern WordPress's block parser
	 * uses, so offsets line up with the stored content exactly.
	 *
	 * @param string $content Post content.
	 * @param int    $from    Anchor start offset.
	 * @param int    $to      Anchor end offset.
	 * @return array{0:int, 1:int}|null|\WP_Error
	 */
	private function enclosing_block( string $content, int $from, int $to ) {
		$pattern = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

		if ( ! preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}

		$blocks = array();
		$stack  = array();

		foreach ( $matches as $match ) {
			$m_start = (int) $match[0][1];
			$m_end   = $m_start + strlen( (string) $match[0][0] );

			// The anchor has to be visible text. Text that falls inside a block
			// comment would be cut out of the block's own markup.
			if ( $from < $m_end && $to > $m_start ) {
				return new \WP_Error(
					'gripmcp_media_anchor',
					__( 'That anchor text is part of the block markup, not the visible text. Use a phrase or placeholder that appears in the post as readers see it.', 'gripmcp' )
				);
			}

			$namespace = self::match_group( $match, 'namespace' );
			$name      = ( null !== $namespace ? $namespace : 'core/' ) . (string) self::match_group( $match, 'name' );
			$parent    = empty( $stack ) ? -1 : (int) end( $stack );

			if ( null !== self::match_group( $match, 'void' ) ) {
				$blocks[] = array(
					'name'   => $name,
					'start'  => $m_start,
					'end'    => $m_end,
					'parent' => $parent,
				);
				continue;
			}

			if ( null === self::match_group( $match, 'closer' ) ) {
				$blocks[] = array(
					'name'   => $name,
					'start'  => $m_start,
					'end'    => -1,
					'parent' => $parent,
				);
				$stack[]  = count( $blocks ) - 1;
				continue;
			}

			// A closer ends the nearest open block of the same name.
			while ( ! empty( $stack ) ) {
				$open = (int) array_pop( $stack );
				if ( $blocks[ $open ]['name'] === $name ) {
					$blocks[ $open ]['end'] = $m_end;
					break;
				}
			}
		}

		// Openers are recorded in document order, so the last block containing
		// the anchor is the innermost one.
		$found = -1;
		foreach ( $blocks as $index => $block ) {
			if ( $block['end'] >= 0 && $block['start'] <= $from && $to <= $block['end'] ) {
				$found = $index;
			}
		}

		if ( -1 === $found ) {
			return null;
		}

		while ( -1 !== $blocks[ $found ]['parent']
			&& ! in_array( $blocks[ $blocks[ $found ]['parent'] ]['name'], self::OPEN_CONTAINERS, true ) ) {
			$found = $blocks[ $found ]['parent'];
		}

		return array( $blocks[ $found ]['start'], $blocks[ $found ]['end'] );
	}

	/**
	 * A named group of a PREG_OFFSET_CAPTURE match, or null when it did not
	 * take part. PHP versions differ in how they report an unmatched group
	 * (missing, null, or an empty string at offset -1), so all three count.
	 *
	 * @param array<int|string, mixed> $match Match.
	 * @param string                   $key   Group name.
	 */
	private static function match_group( array $match, string $key ): ?string {
		if ( ! isset( $match[ $key ] ) || ! is_array( $match[ $key ] ) ) {
			return null;
		}

		$text   = $match[ $key ][0] ?? null;
		$offset = $match[ $key ][1] ?? -1;

		return ( null === $text || '' === $text || -1 === $offset ) ? null : (string) $text;
	}

	/**
	 * Byte span of the <p>…</p> element holding an anchor in classic HTML, or
	 * null when the anchor is not inside one (or itself spans paragraphs).
	 *
	 * @param string $content Post content.
	 * @param int    $from    Anchor start offset.
	 * @param int    $to      Anchor end offset.
	 * @return array{0:int, 1:int}|null
	 */
	private function enclosing_paragraph( string $content, int $from, int $to ): ?array {
		$anchor = substr( $content, $from, $to - $from );

		if ( 1 === preg_match( '#</?p[\s>]#i', $anchor ) ) {
			return null;
		}

		if ( ! preg_match_all( '#<p(?:\s[^>]*)?>#i', substr( $content, 0, $from ), $opens, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$last  = end( $opens[0] );
		$start = (int) $last[1];

		// The nearest <p> must still be open when the anchor starts.
		if ( false !== stripos( substr( $content, $start, $from - $start ), '</p>' ) ) {
			return null;
		}

		$close = stripos( $content, '</p>', $to );

		if ( false === $close ) {
			return null;
		}

		return array( $start, $close + 4 );
	}

	/**
	 * The visible text of a fragment: no block comments, tags, or whitespace
	 * (including non-breaking spaces).
	 *
	 * @param string $html Fragment.
	 */
	private function visible_text( string $html ): string {
		$text = preg_replace( '/<!--.*?-->/s', '', $html );
		$text = html_entity_decode( wp_strip_all_tags( null === $text ? $html : $text ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', '', $text );

		return null === $text ? '' : $text;
	}

	/**
	 * Remove a temp or orphaned file, ignoring failures.
	 *
	 * @param string $path File path.
	 */
	protected function cleanup( string $path ): void {
		if ( '' !== $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
