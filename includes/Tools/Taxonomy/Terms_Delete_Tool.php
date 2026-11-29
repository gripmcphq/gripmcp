<?php
/**
 * Tool: wp_terms_delete — delete a taxonomy term.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Taxonomy;

use GripMCP\Approvals\Impact_Check;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Terms_Delete_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_terms_delete';
	}

	public function get_title(): string {
		return __( 'Delete term', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Delete a taxonomy term by id. Reports how many posts and child terms are affected. Deleting a term does not delete its posts; they simply lose the term (and, for categories, fall back to the default category). Child terms are re-parented to the deleted term\'s parent, matching WordPress behaviour. A navigation menu (taxonomy nav_menu) is deleted with the items in it, as in wp-admin. This is destructive and cannot be undone.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'taxonomy';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id'       => array(
					'type'        => 'integer',
					'description' => __( 'Term ID to delete.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'taxonomy' => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy slug. Defaults to "category".', 'gripmcp' ),
					'default'     => 'category',
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'manage_categories';
	}

	protected function is_destructive(): bool {
		return true;
	}

	/**
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 * @return true|\WP_Error
	 */
	public function preflight( array $arguments, Request_Context $context ) {
		$taxonomy = sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) );
		$id       = (int) ( $arguments['id'] ?? 0 );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new \WP_Error(
				'gripmcp_invalid_argument',
				sprintf(
					/* translators: %s: taxonomy. */
					__( 'The taxonomy "%s" does not exist.', 'gripmcp' ),
					$taxonomy
				)
			);
		}

		$tax_object = get_taxonomy( $taxonomy );

		$internal = Taxonomy_Access::internal_error( $tax_object );
		if ( '' !== $internal ) {
			return new \WP_Error( 'gripmcp_forbidden', $internal );
		}

		if ( ! get_term( $id, $taxonomy ) instanceof \WP_Term ) {
			return new \WP_Error(
				'gripmcp_not_found',
				sprintf(
					/* translators: 1: term id, 2: taxonomy. */
					__( 'No term with id %1$d exists in the "%2$s" taxonomy.', 'gripmcp' ),
					$id,
					$taxonomy
				)
			);
		}

		// The default category cannot be deleted, mirroring wp-admin.
		if ( 'category' === $taxonomy && (int) get_option( 'default_category' ) === $id ) {
			return new \WP_Error( 'gripmcp_forbidden', __( 'This is the site\'s default category and cannot be deleted. Set a different default category first.', 'gripmcp' ) );
		}

		// The taxonomy's own capability, as wp-admin checks it: product
		// categories need WooCommerce's, menus edit_theme_options.
		if ( ! Taxonomy_Access::can( $tax_object, 'delete_terms', $context ) ) {
			return new \WP_Error( 'gripmcp_forbidden', Taxonomy_Access::denied( $tax_object, 'delete_terms' ) );
		}

		// WordPress also keeps every taxonomy's default term (a plugin's
		// "Uncategorized" product category, say).
		if ( ! $context->user_can( 'delete_term', $id ) ) {
			return new \WP_Error( 'gripmcp_forbidden', __( 'WordPress does not let this term be deleted: it is the default term of its taxonomy. Set a different default first.', 'gripmcp' ) );
		}

		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$check = $this->preflight( $arguments, $context );
		if ( is_wp_error( $check ) ) {
			return $this->fail( $check->get_error_message() );
		}

		$taxonomy = sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) );
		$id       = (int) $arguments['id'];
		$term     = get_term( $id, $taxonomy );

		$children = get_term_children( $id, $taxonomy );
		$children = is_wp_error( $children ) ? array() : $children;

		$name    = $term->name;
		$affected = array(
			// Counted as the approval page counted them: drafts and private
			// items too, where the term count holds published ones only.
			'posts'    => Impact_Check::term_items( (int) $term->term_taxonomy_id ),
			'children' => count( $children ),
		);

		// A menu goes with its items and leaves its theme locations, as in
		// wp-admin; wp_delete_term() alone would leave the items behind.
		$menu   = 'nav_menu' === $taxonomy;
		$result = $menu ? wp_delete_nav_menu( $id ) : wp_delete_term( $id, $taxonomy );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_message() );
		}

		if ( false === $result || 0 === $result ) {
			return $this->fail( __( 'The term could not be deleted.', 'gripmcp' ) );
		}

		$display = html_entity_decode( (string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( $menu ) {
			$summary = sprintf(
				/* translators: 1: menu name, 2: number of items. */
				_n( 'Deleted the menu "%1$s" and the %2$d item in it.', 'Deleted the menu "%1$s" and the %2$d items in it.', $affected['posts'], 'gripmcp' ),
				$display,
				$affected['posts']
			);
		} else {
			/* translators: %s: term name. */
			$summary = sprintf( __( 'Deleted term "%s".', 'gripmcp' ), $display )
				. ' ' . sprintf(
					/* translators: %d: number of items. */
					_n( '%d item lost the term.', '%d items lost the term.', $affected['posts'], 'gripmcp' ),
					$affected['posts']
				);
			if ( $affected['children'] > 0 ) {
				$summary .= ' ' . sprintf(
					/* translators: %d: number of child terms. */
					_n( '%d child term moved up a level.', '%d child terms moved up a level.', $affected['children'], 'gripmcp' ),
					$affected['children']
				);
			}
		}

		return $this->data(
			array(
				'deleted'  => true,
				'id'       => $id,
				'name'     => $display,
				'taxonomy' => $taxonomy,
				'affected' => $affected,
			),
			$summary
		);
	}
}
