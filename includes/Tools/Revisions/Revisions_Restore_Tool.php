<?php
/**
 * Tool: wp_revisions_restore — roll a post back to a revision.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Revisions;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Posts\Custom_Css;
use GripMCP\Tools\Posts\Post_Access;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Revisions_Restore_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_revisions_restore';
	}

	public function get_title(): string {
		return __( 'Restore revision', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Restore a post to a previous revision. The current content is itself saved as a revision first, so this is reversible.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'revisions';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'revision_id' ),
			'properties'           => array(
				'revision_id' => array(
					'type'        => 'integer',
					'description' => __( 'Revision ID from wp_revisions_list.', 'gripmcp' ),
					'minimum'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$revision_id = (int) $arguments['revision_id'];

		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision ) {
			return $this->fail( __( 'No revision found with that ID.', 'gripmcp' ) );
		}

		$parent_id = (int) $revision->post_parent;
		$parent    = get_post( $parent_id );

		if ( ! $parent instanceof \WP_Post || ! Custom_Css::can_change( $context, $parent ) ) {
			return $this->fail( __( 'You do not have permission to edit that post.', 'gripmcp' ) );
		}

		if ( Custom_Css::is_css( $parent ) && ! Custom_Css::writable() ) {
			return $this->fail( Custom_Css::read_only() );
		}

		// A revision brings back its title, content and excerpt: checked as an
		// update of those, so no order or font is rewritten and the site's
		// saved styles stay a document WordPress reads.
		$change = Post_Access::change_error(
			$parent,
			Post_Access::CHANGE_UPDATE,
			array(
				'post_title'   => (string) $revision->post_title,
				'post_content' => (string) $revision->post_content,
				'post_excerpt' => (string) $revision->post_excerpt,
			)
		);
		if ( '' !== $change ) {
			return $this->fail( $change );
		}

		// Page builders copy their own fields back with it, custom CSS and
		// JavaScript included.
		$code = Revision_Code::refusal( $parent_id, $revision_id );
		if ( null !== $code ) {
			return $this->fail( $code );
		}

		$restored = wp_restore_post_revision( $revision_id );

		if ( null === $restored || is_wp_error( $restored ) ) {
			return $this->fail( __( 'The revision could not be restored.', 'gripmcp' ) );
		}

		$payload = array(
			'post_id'     => $parent_id,
			'revision_id' => $revision_id,
			'restored'    => true,
			'link'        => get_permalink( $parent_id ),
		);

		$summary = sprintf(
			/* translators: 1: post id, 2: revision id. */
			__( 'Restored post #%1$d to revision #%2$d.', 'gripmcp' ),
			$parent_id,
			$revision_id
		);

		// Elementor copies the revision's layout back into the page, but keeps
		// serving its rendered copies of the newer one until they are dropped.
		if ( Elementor_Support::builds( $parent_id ) ) {
			$payload['refreshed'] = Elementor_Support::refresh_post( $parent_id );
			$summary             .= ' ' . __( 'Elementor\'s copies of the page and the page cache were refreshed, so visitors see the restored version now.', 'gripmcp' );
		}

		// Additional CSS is printed on every page.
		if ( Custom_Css::is_css( $parent ) ) {
			$after = Custom_Css::after_save( get_post( $parent_id ) ?? $parent );

			$payload['refreshed'] = $after['refreshed'];

			if ( '' !== $after['summary'] ) {
				$summary .= ' ' . $after['summary'];
			}

			if ( ! empty( $after['notes'] ) ) {
				$payload['notes'] = $after['notes'];
				$summary         .= ' ' . implode( ' ', $after['notes'] );
			}
		}

		return $this->data( $payload, $summary );
	}
}
