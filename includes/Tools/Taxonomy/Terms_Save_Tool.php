<?php
/**
 * Tool: wp_terms_save — create or update a taxonomy term.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Taxonomy;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Terms_Save_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_terms_save';
	}

	public function get_title(): string {
		return __( 'Create or update term', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Create a new taxonomy term, or update an existing one by passing its id. Works for categories, tags, and custom taxonomies; taxonomies WordPress or a plugin manages itself (no admin screen) are refused. Create menus with wp_menus_save.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'taxonomy';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'name' ),
			'properties'           => array(
				'id'          => array(
					'type'        => 'integer',
					'description' => __( 'Term ID to update. Omit to create a new term.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'taxonomy'    => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy slug. Defaults to "category".', 'gripmcp' ),
					'default'     => 'category',
				),
				'name'        => array(
					'type'        => 'string',
					'description' => __( 'Term name.', 'gripmcp' ),
					'minLength'   => 1,
				),
				'slug'        => array(
					'type'        => 'string',
					'description' => __( 'URL slug. Generated from the name if omitted.', 'gripmcp' ),
				),
				'parent'      => array(
					'type'        => 'integer',
					'description' => __( 'Parent term ID, for hierarchical taxonomies.', 'gripmcp' ),
					'minimum'     => 0,
				),
				'description' => array(
					'type'        => 'string',
					'description' => __( 'Term description.', 'gripmcp' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'manage_categories';
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$taxonomy = sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return $this->fail(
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
			return $this->fail( $internal );
		}

		if ( 'nav_menu' === $taxonomy && empty( $arguments['id'] ) ) {
			return $this->fail( __( 'Menus are created with wp_menus_save, which can add their items and a theme location in the same call. Nothing was created.', 'gripmcp' ) );
		}

		if ( ! empty( $arguments['id'] ) && ! get_term( (int) $arguments['id'], $taxonomy ) instanceof \WP_Term ) {
			return $this->fail(
				sprintf(
					/* translators: 1: term id, 2: taxonomy. */
					__( 'No term with id %1$d exists in the "%2$s" taxonomy. Nothing was changed.', 'gripmcp' ),
					(int) $arguments['id'],
					$taxonomy
				)
			);
		}

		// The taxonomy's own capability, as wp-admin checks it: product
		// categories need WooCommerce's, menus edit_theme_options.
		if ( ! Taxonomy_Access::can( $tax_object, 'edit_terms', $context ) ) {
			return $this->fail( Taxonomy_Access::denied( $tax_object, 'edit_terms' ) );
		}

		$fields = array();
		if ( isset( $arguments['slug'] ) ) {
			$fields['slug'] = sanitize_text_field( (string) $arguments['slug'] );
		}

		// The description goes to WordPress as sent, as the REST API sends
		// it: WordPress's own filter on saving keeps the line breaks and the
		// formatting it allows (links, bold, italics, quotes), where
		// sanitize_text_field() stripped every tag and line break.
		$sent_description = isset( $arguments['description'] ) ? (string) $arguments['description'] : null;
		if ( null !== $sent_description ) {
			$fields['description'] = $sent_description;
		}
		if ( isset( $arguments['parent'] ) ) {
			$fields['parent'] = (int) $arguments['parent'];
		}

		$name = sanitize_text_field( (string) $arguments['name'] );

		// wp_insert_term() and wp_update_term() unslash the name and fields they
		// receive, so both are slashed first, as core's REST terms controller
		// does; otherwise C:\temp is saved as C:temp.
		if ( ! empty( $arguments['id'] ) ) {
			$id = (int) $arguments['id'];

			// WordPress quietly turns a term that would be its own parent, or
			// sit inside one of its own children, into a top-level term (or
			// moves another term to break the loop), and reports success.
			if ( ! empty( $fields['parent'] ) ) {
				if ( $fields['parent'] === $id ) {
					return $this->fail( __( 'A term cannot be its own parent. Nothing was changed.', 'gripmcp' ) );
				}
				$children = get_term_children( $id, $taxonomy );
				if ( is_array( $children ) && in_array( $fields['parent'], array_map( 'intval', $children ), true ) ) {
					return $this->fail(
						sprintf(
							/* translators: %d: term id. */
							__( 'Term #%d sits inside this term, so it cannot be its parent: that would make a loop. Nothing was changed.', 'gripmcp' ),
							$fields['parent']
						)
					);
				}
			}

			$fields['name'] = $name;
			$result         = wp_update_term( $id, $taxonomy, wp_slash( $fields ) );
			$verb           = __( 'Updated', 'gripmcp' );
		} else {
			$result = wp_insert_term( wp_slash( $name ), $taxonomy, wp_slash( $fields ) );
			$verb   = __( 'Created', 'gripmcp' );
		}

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_message() );
		}

		$term = get_term( (int) $result['term_id'], $taxonomy );

		if ( ! $term || is_wp_error( $term ) ) {
			return $this->fail( __( 'The term was saved but could not be reloaded.', 'gripmcp' ) );
		}

		$display = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$payload = array(
			'id'       => (int) $term->term_id,
			'name'     => $display,
			'slug'     => $term->slug,
			'taxonomy' => $taxonomy,
			'parent'   => (int) $term->parent,
			'link'     => get_term_link( $term ),
		);
		$summary = sprintf(
			/* translators: 1: Created/Updated, 2: term name. */
			__( '%1$s term "%2$s".', 'gripmcp' ),
			$verb,
			$display
		);

		if ( null !== $sent_description ) {
			$payload['description'] = (string) $term->description;

			// Entities ("&amp;" for "&") are how WordPress stores text, not a change.
			$decode = static function ( string $text ): string {
				return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			};

			if ( $decode( $sent_description ) !== $decode( (string) $term->description ) ) {
				$summary .= ' ' . __( 'WordPress cleaned the description as it saved it, keeping only the formatting it allows there; "description" shows what is stored.', 'gripmcp' );
			}
		}

		return $this->data( $payload, $summary );
	}
}
