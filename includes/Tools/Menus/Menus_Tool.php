<?php
/**
 * Tool: wp_menus_list — inspect navigation menus and their items.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Menus;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Menus_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_menus_list';
	}

	public function get_title(): string {
		return __( 'List menus', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List navigation menus, their assigned theme locations, and the items inside each one. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'menus';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'menu' => array(
					'type'        => 'string',
					'description' => __( 'Menu name, slug, or ID. Omit to list all menus.', 'gripmcp' ),
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_theme_options';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$locations = get_nav_menu_locations();
		$assigned  = array();
		foreach ( (array) $locations as $location => $menu_id ) {
			$assigned[ (int) $menu_id ][] = (string) $location;
		}

		if ( ! empty( $arguments['menu'] ) ) {
			$menu = wp_get_nav_menu_object( (string) $arguments['menu'] );
			if ( ! $menu ) {
				return $this->fail( __( 'No menu found with that name or ID.', 'gripmcp' ) );
			}
			$menus = array( $menu );
		} else {
			$menus = wp_get_nav_menus();
		}

		$out = array();
		foreach ( (array) $menus as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
				$items[] = array(
					'id'     => (int) $item->ID,
					'title'  => $item->title,
					'url'    => $item->url,
					'type'   => $item->type,
					'object' => $item->object,
					'parent' => (int) $item->menu_item_parent,
					'order'  => (int) $item->menu_order,
				);
			}

			$out[] = array(
				'id'        => (int) $menu->term_id,
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'locations' => $assigned[ (int) $menu->term_id ] ?? array(),
				'count'     => count( $items ),
				'items'     => $items,
			);
		}

		return $this->data(
			array(
				'menus'              => $out,
				'registered_locations' => array_keys( get_registered_nav_menus() ),
			),
			sprintf(
				/* translators: %d: menu count. */
				__( '%d menus.', 'gripmcp' ),
				count( $out )
			)
		);
	}
}
