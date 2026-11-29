<?php
/**
 * Tool: wp_content_types — discover post types and taxonomies.
 *
 * Assistants otherwise have to guess whether a site uses "product", "portfolio",
 * or a custom type. This makes the site's content model explicit.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Site;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Content_Types_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_content_types';
	}

	public function get_title(): string {
		return __( 'List content types', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List every registered post type and taxonomy on this site, with labels, counts, and which taxonomies apply to which post types. Call this first when working with a site that may use custom content types. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'site';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => (object) array(),
		);
	}

	protected function required_capability(): string {
		return 'edit_posts';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$post_types = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			// Skip internal plumbing types that are never authored directly.
			if ( in_array( $type->name, array( 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' ), true ) ) {
				continue;
			}

			$counts = wp_count_posts( $type->name );
			$by     = array(
				'publish' => isset( $counts->publish ) ? (int) $counts->publish : 0,
				'draft'   => isset( $counts->draft ) ? (int) $counts->draft : 0,
				'trash'   => isset( $counts->trash ) ? (int) $counts->trash : 0,
			);

			// The media library: its items have the status "inherit", never
			// "publish".
			if ( 'attachment' === $type->name ) {
				$by['inherit'] = isset( $counts->inherit ) ? (int) $counts->inherit : 0;
			}

			$post_types[] = array(
				'name'       => $type->name,
				'label'      => $type->label,
				'public'     => (bool) $type->public,
				'hierarchical' => (bool) $type->hierarchical,
				'supports'   => array_keys( get_all_post_type_supports( $type->name ) ),
				'taxonomies' => get_object_taxonomies( $type->name ),
				'counts'     => $by,
			);
		}

		$taxonomies = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, array( 'nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area' ), true ) ) {
				continue;
			}

			$taxonomies[] = array(
				'name'         => $taxonomy->name,
				'label'        => $taxonomy->label,
				'hierarchical' => (bool) $taxonomy->hierarchical,
				'post_types'   => array_values( (array) $taxonomy->object_type ),
				'terms'        => (int) wp_count_terms( array( 'taxonomy' => $taxonomy->name, 'hide_empty' => false ) ),
			);
		}

		return $this->data(
			array(
				'post_types' => $post_types,
				'taxonomies' => $taxonomies,
			),
			sprintf(
				/* translators: 1: post type count, 2: taxonomy count. */
				__( '%1$d post types and %2$d taxonomies.', 'gripmcp' ),
				count( $post_types ),
				count( $taxonomies )
			)
		);
	}
}
