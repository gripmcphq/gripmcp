<?php
/**
 * Tool: wp_terms_assign — attach terms to a post.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Taxonomy;

use GripMCP\Support\Code_Snippets;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Terms_Assign_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_terms_assign';
	}

	public function get_title(): string {
		return __( 'Assign terms to post', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Set the categories, tags, or custom taxonomy terms on a post. Terms may be given as names or IDs; names that do not exist are created (a new category needs permission to create categories), and an ID no term has is refused. By default this replaces existing terms — set append to true to add instead. An empty list removes every term of the taxonomy from the post (a post keeps the default category).', 'gripmcp' );
	}

	public function get_group(): string {
		return 'taxonomy';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'post_id', 'terms' ),
			'properties'           => array(
				'post_id'  => array(
					'type'        => 'integer',
					'description' => __( 'Post ID.', 'gripmcp' ),
					'minimum'     => 1,
				),
				'taxonomy' => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy slug. Defaults to "category".', 'gripmcp' ),
					'default'     => 'category',
				),
				'terms'    => array(
					'type'        => 'array',
					'description' => __( 'Term names or IDs to assign. An empty list removes them all.', 'gripmcp' ),
					'items'       => array( 'type' => 'string' ),
				),
				'append'   => array(
					'type'        => 'boolean',
					'description' => __( 'Add to existing terms instead of replacing them.', 'gripmcp' ),
					'default'     => false,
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
		$post_id  = (int) $arguments['post_id'];
		$taxonomy = sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) );

		if ( ! get_post( $post_id ) ) {
			return $this->fail( __( 'No post found with that ID.', 'gripmcp' ) );
		}

		if ( ! $context->user_can( 'edit_post', $post_id ) ) {
			return $this->fail( __( 'You do not have permission to edit that post.', 'gripmcp' ) );
		}

		// Another plugin's code snippet: its terms can say where and how the
		// code runs, so they are left to that plugin's screen too.
		$snippet_type = (string) get_post_type( $post_id );
		if ( Code_Snippets::is_type( $snippet_type ) && ! Code_Snippets::writable() ) {
			return $this->fail( Code_Snippets::post_error( $snippet_type ) );
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return $this->fail(
				sprintf(
					/* translators: %s: taxonomy. */
					__( 'The taxonomy "%s" does not exist.', 'gripmcp' ),
					$taxonomy
				)
			);
		}

		// Only a taxonomy the post's type uses. WordPress would write the
		// link anyway, where no screen shows it and no count includes it;
		// the REST API ignores it instead.
		$post_type = (string) get_post_type( $post_id );
		if ( ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
			$used = array();
			foreach ( get_object_taxonomies( $post_type, 'objects' ) as $object ) {
				if ( ! empty( $object->show_ui ) || ! empty( $object->public ) ) {
					$used[] = $object->name;
				}
			}
			$type_object = get_post_type_object( $post_type );
			$type_label  = $type_object && ! empty( $type_object->labels->name ) ? (string) $type_object->labels->name : $post_type;

			return $this->fail(
				empty( $used )
					? sprintf(
						/* translators: 1: post type label, e.g. "Pages", 2: taxonomy. */
						__( '%1$s do not use "%2$s", and use no taxonomies at all, so nothing was changed.', 'gripmcp' ),
						$type_label,
						$taxonomy
					)
					: sprintf(
						/* translators: 1: post type label, e.g. "Pages", 2: taxonomy, 3: taxonomies the type uses. */
						__( '%1$s do not use "%2$s", so nothing was changed. Taxonomies they use: %3$s.', 'gripmcp' ),
						$type_label,
						$taxonomy,
						implode( ', ', $used )
					)
			);
		}

		$tax_object = get_taxonomy( $taxonomy );

		$internal = Taxonomy_Access::internal_error( $tax_object );
		if ( '' !== $internal ) {
			return $this->fail( $internal );
		}

		if ( 'nav_menu' === $taxonomy ) {
			return $this->fail( __( 'Items are put in a menu with wp_menus_save. Nothing was changed.', 'gripmcp' ) );
		}

		// The taxonomy's own capability, as the post editor checks it.
		if ( ! Taxonomy_Access::can( $tax_object, 'assign_terms', $context ) ) {
			return $this->fail( Taxonomy_Access::denied( $tax_object, 'assign_terms' ) );
		}

		// A name with no term behind it creates one. The REST API's rule:
		// anyone who may set tags may add new ones, but a new category needs
		// the taxonomy's edit capability.
		$hierarchical = is_taxonomy_hierarchical( $taxonomy );
		$may_create   = ! $hierarchical || Taxonomy_Access::can( $tax_object, 'edit_terms', $context );

		// Numeric strings are term IDs, or the name of a term called that
		// ("2026"); everything else is a name. A number that is neither is a
		// new tag, as the tag box takes it (year tags are common). In a
		// hierarchical taxonomy, where items are picked by id, it is far
		// likelier a mistyped id, and WordPress would skip it without a
		// word, so it is refused instead.
		$terms     = array();
		$missing   = array();
		$new_names = array();
		foreach ( (array) $arguments['terms'] as $term ) {
			$term = trim( (string) $term );
			if ( '' === $term ) {
				continue;
			}

			if ( ctype_digit( $term ) ) {
				$by_id = get_term( (int) $term, $taxonomy );

				if ( $by_id instanceof \WP_Term ) {
					$terms[] = (int) $by_id->term_id;
					continue;
				}

				$by_name = term_exists( $term, $taxonomy );

				if ( is_array( $by_name ) && ! empty( $by_name['term_id'] ) ) {
					$terms[] = (int) $by_name['term_id'];
					continue;
				}

				if ( $hierarchical ) {
					$missing[] = $term;
					continue;
				}

				// A new tag named "2031". As a string WordPress would read it
				// as an id, so it is created by name here.
				$created = wp_insert_term( wp_slash( $term ), $taxonomy );
				if ( is_wp_error( $created ) ) {
					return $this->fail( $created->get_error_message() );
				}
				$terms[] = (int) $created['term_id'];
				continue;
			}

			// Names are slashed because term_exists() and wp_insert_term(),
			// which wp_set_object_terms() calls, unslash them.
			if ( ! $may_create && ! term_exists( wp_slash( $term ), $taxonomy ) ) {
				$new_names[] = $term;
				continue;
			}

			$terms[] = wp_slash( $term );
		}

		if ( ! empty( $new_names ) ) {
			return $this->fail(
				sprintf(
					/* translators: 1: comma-separated names, 2: taxonomy. */
					__( 'Nothing was changed: no %2$s term is called %1$s, and your WordPress account cannot create %2$s terms. Pick existing ones (wp_terms_list), or ask someone who can to create them first.', 'gripmcp' ),
					implode( ', ', $new_names ),
					$taxonomy
				)
			);
		}

		if ( ! empty( $missing ) ) {
			return $this->fail(
				sprintf(
					/* translators: 1: comma-separated ids, 2: taxonomy. */
					__( 'Nothing was changed: no %2$s term has the id or the name %1$s. Use wp_terms_list to find the right ids. To create a term with a number for its name, create it with wp_terms_save first, then assign it.', 'gripmcp' ),
					implode( ', ', $missing ),
					$taxonomy
				)
			);
		}

		// An empty list clears the taxonomy on the post, as an empty list does
		// in the REST API: the only way to take a post's last tag off.
		$clear = empty( (array) $arguments['terms'] );

		if ( $clear && ! empty( $arguments['append'] ) ) {
			return $this->fail( __( 'There are no terms to add: the list is empty. To remove every term of this taxonomy from the post, send an empty list without "append".', 'gripmcp' ) );
		}

		if ( empty( $terms ) && ! $clear ) {
			return $this->fail( __( 'No valid terms were provided.', 'gripmcp' ) );
		}

		// A post always keeps a category: WordPress puts it in the default
		// one, as wp-admin does when the last category is unticked.
		$result = $clear && 'category' === $taxonomy
			? wp_set_post_categories( $post_id, array() )
			: wp_set_object_terms( $post_id, $terms, $taxonomy, ! empty( $arguments['append'] ) );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_message() );
		}

		if ( false === $result ) {
			return $this->fail( __( 'WordPress did not change the terms on this post.', 'gripmcp' ) );
		}

		$assigned = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );

		if ( $clear ) {
			$left = is_wp_error( $assigned ) ? array() : array_map(
				static function ( $name ): string {
					return html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
				},
				$assigned
			);

			return $this->data(
				array(
					'post_id'  => $post_id,
					'taxonomy' => $taxonomy,
					'terms'    => $left,
				),
				empty( $left )
					? sprintf(
						/* translators: 1: taxonomy, 2: post id. */
						__( 'Removed every %1$s term from post #%2$d.', 'gripmcp' ),
						$taxonomy,
						$post_id
					)
					: sprintf(
						/* translators: 1: post id, 2: category name. */
						__( 'Removed the categories of post #%1$d. A post always has a category, so WordPress put it in the default one, "%2$s".', 'gripmcp' ),
						$post_id,
						implode( ', ', $left )
					)
			);
		}

		return $this->data(
			array(
				'post_id'  => $post_id,
				'taxonomy' => $taxonomy,
				// WordPress stores "&" in a name as "&amp;".
				'terms'    => is_wp_error( $assigned ) ? array() : array_map(
					static function ( $name ): string {
						return html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
					},
					$assigned
				),
			),
			sprintf(
				/* translators: 1: taxonomy, 2: post id. */
				__( 'Updated %1$s on post #%2$d.', 'gripmcp' ),
				$taxonomy,
				$post_id
			)
		);
	}
}
