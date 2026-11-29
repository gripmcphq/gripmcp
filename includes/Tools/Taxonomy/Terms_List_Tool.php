<?php
/**
 * Tool: wp_terms_list — list taxonomy terms.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Taxonomy;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Terms_List_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_terms_list';
	}

	public function get_title(): string {
		return __( 'List terms', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List terms in a taxonomy (categories, tags, or any custom taxonomy) with post counts and hierarchy. Call with taxonomy "category" or "post_tag" for the built-ins. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'taxonomy';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'taxonomy'   => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy slug. Defaults to "category".', 'gripmcp' ),
					'default'     => 'category',
				),
				'search'     => array(
					'type'        => 'string',
					'description' => __( 'Filter terms by name.', 'gripmcp' ),
				),
				'hide_empty' => array(
					'type'        => 'boolean',
					'description' => __( 'Exclude terms with no posts.', 'gripmcp' ),
					'default'     => false,
				),
				'per_page'   => array(
					'type'        => 'integer',
					'description' => __( 'Maximum terms to return (1-200).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 200,
					'default'     => 50,
				),
				'page'       => array(
					'type'        => 'integer',
					'description' => __( 'Page of results, from 1, for taxonomies with more terms than per_page.', 'gripmcp' ),
					'minimum'     => 1,
					'default'     => 1,
				),
			),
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
		$taxonomy = sanitize_key( (string) ( $arguments['taxonomy'] ?? 'category' ) );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return $this->fail(
				sprintf(
					/* translators: 1: taxonomy, 2: available taxonomies. */
					__( 'The taxonomy "%1$s" does not exist. Available: %2$s.', 'gripmcp' ),
					$taxonomy,
					implode( ', ', get_taxonomies( array( 'public' => true ) ) )
				)
			);
		}

		$limit = (int) ( $arguments['per_page'] ?? 50 );
		$page  = max( 1, (int) ( $arguments['page'] ?? 1 ) );

		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => ! empty( $arguments['hide_empty'] ),
			'number'     => $limit,
			'offset'     => ( $page - 1 ) * $limit,
		);

		if ( ! empty( $arguments['search'] ) ) {
			$args['search'] = (string) $arguments['search'];
		}

		$terms = get_terms( $args );

		if ( is_wp_error( $terms ) ) {
			return $this->fail( $terms->get_error_message() );
		}

		$items = array();
		foreach ( (array) $terms as $term ) {
			$items[] = array(
				'id'          => (int) $term->term_id,
				'name'        => html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'slug'        => $term->slug,
				'parent'      => (int) $term->parent,
				'count'       => (int) $term->count,
				'description' => $term->description,
			);
		}

		// Report the true total so a full result is not mistaken for a partial
		// one (and vice versa). The count query ignores the number limit.
		$total_args           = $args;
		$total_args['number'] = 0;
		$total_args['fields'] = 'count';
		unset( $total_args['offset'] );
		$total     = get_terms( $total_args );
		$total     = is_wp_error( $total ) ? count( $items ) : (int) $total;
		$shown_to  = $args['offset'] + count( $items );
		$truncated = $shown_to < $total;

		$data = array(
			'taxonomy'  => $taxonomy,
			'terms'     => $items,
			'count'     => count( $items ),
			'total'     => $total,
			'page'      => $page,
			'truncated' => $truncated,
		);

		$summary = sprintf(
			/* translators: 1: count, 2: taxonomy. */
			__( '%1$d terms in %2$s.', 'gripmcp' ),
			count( $items ),
			$taxonomy
		);

		if ( $truncated ) {
			$data['next_page'] = $page + 1;
			$data['note']      = sprintf(
				/* translators: %d: next page number. */
				__( 'More terms exist than were returned: call again with page %d for the next ones, or narrow the search. Do not treat this as the complete set.', 'gripmcp' ),
				$page + 1
			);
			$summary .= ' ' . sprintf(
				/* translators: 1: first term shown, 2: last term shown, 3: total. */
				__( 'Terms %1$d to %2$d of %3$d.', 'gripmcp' ),
				$args['offset'] + 1,
				$shown_to,
				$total
			);
		} elseif ( empty( $items ) && $page > 1 ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: total. */
				__( 'This page is past the end: there are %d terms in total.', 'gripmcp' ),
				$total
			);
		}

		return $this->data( $data, $summary );
	}
}
