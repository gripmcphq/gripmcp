<?php
/**
 * Tool: wp_posts_get — fetch a single post with full content.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Posts;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Posts_Get_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_posts_get';
	}

	public function get_title(): string {
		return __( 'Get a post', 'gripmcp' );
	}

	public function get_description(): string {
		return Elementor_Support::tools_in_plan()
			? __( 'Retrieve a single post, page, or custom post type item by id, including its full content. For a page built with Elementor the body is left out, because it is not what visitors see; read those with wp_elementor_get. Read-only.', 'gripmcp' )
			: __( 'Retrieve a single post, page, or custom post type item by id, including its full content. For a page built with Elementor the body is left out, because it is not what visitors see; its layout is the _elementor_data field, which wp_meta_get reads. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'content';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'description' => __( 'The post id.', 'gripmcp' ),
					'minimum'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		// Baseline gate; per-object read is checked in run().
		return 'edit_posts';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$id   = (int) $arguments['id'];
		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post ) {
			return $this->fail(
				sprintf(
					/* translators: %d: post id. */
					__( 'No post found with id %d.', 'gripmcp' ),
					$id
				)
			);
		}

		// Enforce per-object read permission.
		if ( ! Post_Access::can_see( $post, $context ) && ! $context->user_can( 'edit_post', $id ) ) {
			return $this->fail( __( 'You do not have permission to read this post.', 'gripmcp' ) );
		}

		// An Elementor page's body is a stale plain-text copy. Handing it over
		// as the content gets it quoted as the page, or edited to no effect.
		if ( Elementor_Support::builds( $id ) ) {
			$data            = Post_Presenter::to_array( $post, false );
			$data['builder'] = 'elementor';
			$data['note']    = Elementor_Support::body_note( $id );

			return $this->data(
				$data,
				sprintf(
					Elementor_Support::tools_in_plan()
						/* translators: %s: post title. */
						? __( 'Post: %s (built with Elementor; read it with wp_elementor_get)', 'gripmcp' )
						/* translators: %s: post title. */
						: __( 'Post: %s (built with Elementor; its layout is the _elementor_data field)', 'gripmcp' ),
					Post_Presenter::title( $post )
				)
			);
		}

		// A password-protected post's body is for those who can edit it, as in
		// the REST API.
		if ( ! Post_Access::can_read_body( $post, $context ) ) {
			$data            = Post_Presenter::to_array( $post, false );
			$data['excerpt'] = '';
			$data['note']    = __( 'This post is password protected, and only accounts that can edit it may read its content.', 'gripmcp' );

			return $this->data(
				$data,
				sprintf(
					/* translators: %s: post title. */
					__( 'Post: %s (password protected)', 'gripmcp' ),
					Post_Presenter::title( $post )
				)
			);
		}

		return $this->data(
			Post_Presenter::to_array( $post, true ),
			sprintf(
				/* translators: %s: post title. */
				__( 'Post: %s', 'gripmcp' ),
				Post_Presenter::title( $post )
			)
		);
	}
}
