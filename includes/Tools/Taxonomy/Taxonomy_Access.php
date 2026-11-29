<?php
/**
 * Which taxonomies' terms a connected user may change, for every term tool.
 *
 * WordPress's own rules, as wp-admin and the REST API apply them:
 *
 * - Each taxonomy names its own capabilities. Categories and tags need
 *   manage_categories, but WooCommerce's product categories need its
 *   product-term capabilities, and navigation menus edit_theme_options.
 *   Checking manage_categories for all of them would let an Editor delete
 *   the site's menus or the shop's categories.
 * - A taxonomy with no admin screen that isn't public belongs to WordPress
 *   or a plugin (WooCommerce's product_visibility and product_type, the
 *   block themes' wp_theme): no screen changes its terms, and deleting one
 *   changes the site for every visitor. Navigation menus are the exception
 *   the term tools have always handled, as wp-admin does.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Taxonomy;

use GripMCP\Tools\Request_Context;

defined( 'ABSPATH' ) || exit;

final class Taxonomy_Access {

	/**
	 * Why the terms of a taxonomy can't be changed by these tools, or ''
	 * when they can.
	 *
	 * @param \WP_Taxonomy $taxonomy Taxonomy.
	 */
	public static function internal_error( \WP_Taxonomy $taxonomy ): string {
		if ( 'nav_menu' === $taxonomy->name || ! empty( $taxonomy->show_ui ) || ! empty( $taxonomy->public ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: taxonomy. */
			__( '"%s" is a taxonomy WordPress or a plugin manages itself (it has no admin screen), and changing its terms can break what depends on them, such as WooCommerce\'s shop visibility. Nothing was changed.', 'gripmcp' ),
			$taxonomy->name
		);
	}

	/**
	 * Whether the user holds one of a taxonomy's own capabilities. Menus
	 * also need edit_theme_options, as core's menu screens and REST routes
	 * require, whatever the taxonomy names.
	 *
	 * @param \WP_Taxonomy    $taxonomy Taxonomy.
	 * @param string          $which    'edit_terms', 'delete_terms' or 'assign_terms'.
	 * @param Request_Context $context  Caller.
	 */
	public static function can( \WP_Taxonomy $taxonomy, string $which, Request_Context $context ): bool {
		$cap = isset( $taxonomy->cap->{$which} ) ? (string) $taxonomy->cap->{$which} : '';

		if ( '' === $cap || ! $context->user_can( $cap ) ) {
			return false;
		}

		return 'nav_menu' !== $taxonomy->name || $context->user_can( 'edit_theme_options' );
	}

	/**
	 * The refusal when the user lacks a taxonomy's capability.
	 *
	 * @param \WP_Taxonomy $taxonomy Taxonomy.
	 * @param string       $which    'edit_terms', 'delete_terms' or 'assign_terms'.
	 */
	public static function denied( \WP_Taxonomy $taxonomy, string $which ): string {
		$label = ! empty( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : (string) $taxonomy->name;

		switch ( $which ) {
			case 'delete_terms':
				/* translators: %s: taxonomy label, e.g. "Product categories". */
				return sprintf( __( 'Your WordPress account cannot delete %s. Nothing was deleted.', 'gripmcp' ), $label );
			case 'assign_terms':
				/* translators: %s: taxonomy label, e.g. "Product categories". */
				return sprintf( __( 'Your WordPress account cannot set %s on content. Nothing was changed.', 'gripmcp' ), $label );
			default:
				/* translators: %s: taxonomy label, e.g. "Product categories". */
				return sprintf( __( 'Your WordPress account cannot create or change %s. Nothing was changed.', 'gripmcp' ), $label );
		}
	}
}
