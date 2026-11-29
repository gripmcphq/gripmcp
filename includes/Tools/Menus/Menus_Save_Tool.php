<?php
/**
 * Tool: wp_menus_save — create a menu, add items, assign a location.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Menus;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Menus_Save_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_menus_save';
	}

	public function get_title(): string {
		return __( 'Create or update menu', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Create a navigation menu (or update one by name), optionally adding items and assigning it to a theme location. Items may point at a post/page ID or a custom URL (with a title). The location and every item are checked first: if any of them cannot be used, nothing is changed and the reason is given.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'menus';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'name' ),
			'properties'           => array(
				'name'     => array(
					'type'        => 'string',
					'description' => __( 'Menu name. An existing menu with this name is reused.', 'gripmcp' ),
					'minLength'   => 1,
				),
				'location' => array(
					'type'        => 'string',
					'description' => __( 'Theme location slug to assign, e.g. "primary".', 'gripmcp' ),
				),
				'items'    => array(
					'type'        => 'array',
					'description' => __( 'Items to add to the menu.', 'gripmcp' ),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'title'   => array(
								'type'        => 'string',
								'description' => __( 'Link label.', 'gripmcp' ),
							),
							'post_id' => array(
								'type'        => 'integer',
								'description' => __( 'Link to this post or page.', 'gripmcp' ),
							),
							'url'     => array(
								'type'        => 'string',
								'description' => __( 'Custom URL, used when post_id is absent: https://…, /path, #anchor, mailto: or tel:. Needs a title.', 'gripmcp' ),
							),
						),
					),
				),
				'replace_items' => array(
					'type'        => 'boolean',
					'description' => __( 'Remove existing items before adding the new ones.', 'gripmcp' ),
					'default'     => false,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'edit_theme_options';
	}

	/**
	 * replace_items permanently deletes every item already in the menu, so
	 * that call is destructive; adding items is not, and neither is a
	 * replace on a menu that does not exist yet, which has nothing to delete.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 */
	public function is_destructive_call( array $arguments ): bool {
		return ! empty( $arguments['replace_items'] ) && null !== $this->find_menu( $arguments );
	}

	/**
	 * A replace that was held for approval was meant for a menu that existed
	 * then. If that menu has gone by the time it is approved, creating a new
	 * one in its place is not what the person agreed to.
	 *
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context      $context   Context.
	 * @return true|\WP_Error
	 */
	public function preflight( array $arguments, Request_Context $context ) {
		if ( ! empty( $arguments['replace_items'] ) && $context->is_approved() && null === $this->find_menu( $arguments ) ) {
			return new \WP_Error(
				'gripmcp_menu_missing',
				sprintf(
					/* translators: %s: menu name. */
					__( 'The menu "%s" no longer exists, so there were no items to replace. Nothing was changed. Ask again to create it as a new menu.', 'gripmcp' ),
					sanitize_text_field( (string) ( $arguments['name'] ?? '' ) )
				)
			);
		}

		return true;
	}

	/**
	 * The existing menu with the requested name, if there is one.
	 *
	 * Menus are terms: the name lookup and wp_insert_term() both unslash, so
	 * the name is passed slashed, and so is each item in run(), which
	 * wp_update_nav_menu_item() saves through wp_insert_post().
	 *
	 * @param array<string, mixed> $arguments Arguments.
	 */
	private function find_menu( array $arguments ): ?\WP_Term {
		$name = sanitize_text_field( (string) ( $arguments['name'] ?? '' ) );
		$menu = '' === $name ? false : wp_get_nav_menu_object( wp_slash( $name ) );

		return $menu instanceof \WP_Term ? $menu : null;
	}

	/**
	 * One requested item as the data wp_update_nav_menu_item() takes, or why
	 * it cannot be added.
	 *
	 * @param array<string, mixed> $item Item as sent.
	 * @return array<string, mixed>|string
	 */
	private function menu_item( array $item ) {
		$data = array(
			'menu-item-status' => 'publish',
			'menu-item-title'  => isset( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : '',
		);

		if ( ! empty( $item['post_id'] ) ) {
			$post_id = (int) $item['post_id'];
			$post    = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || in_array( $post->post_type, array( 'nav_menu_item', 'revision' ), true ) ) {
				/* translators: %d: post id. */
				return sprintf( __( 'there is no post or page #%d.', 'gripmcp' ), $post_id );
			}
			if ( 'trash' === $post->post_status ) {
				/* translators: %d: post id. */
				return sprintf( __( 'post #%d is in the trash, and WordPress hides menu items that point at trashed content.', 'gripmcp' ), $post_id );
			}
			$data['menu-item-object-id'] = $post_id;
			$data['menu-item-object']    = $post->post_type;
			// With no label of its own, a menu item shows the page's title
			// as it is then, renames included, as one added in wp-admin
			// does. Copying get_the_title() here would freeze it, with a
			// "Private: " in front for a private page.
			$data['menu-item-type'] = 'post_type';

			return $data;
		}

		if ( isset( $item['url'] ) && '' !== trim( (string) $item['url'] ) ) {
			$url = esc_url_raw( trim( (string) $item['url'] ) );
			if ( '' === $url ) {
				return sprintf(
					/* translators: %s: the URL sent. */
					__( '"%s" is not a link WordPress allows in a menu. Use a web address (https://…), a path on this site (/about), an anchor (#top), mailto: or tel:.', 'gripmcp' ),
					wp_html_excerpt( trim( (string) $item['url'] ), 60, '…' )
				);
			}
			if ( '' === $data['menu-item-title'] ) {
				return __( 'a custom link needs a title, the text the menu shows for it.', 'gripmcp' );
			}
			$data['menu-item-url']  = $url;
			$data['menu-item-type'] = 'custom';

			return $data;
		}

		return __( 'it needs a post_id (a post or page) or a url.', 'gripmcp' );
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$name = sanitize_text_field( (string) $arguments['name'] );

		// Everything is checked before anything is written. A call that
		// failed part-way would leave items added (and added again on a
		// retry), or a menu emptied by replace_items with nothing in place.
		$location = '';
		if ( ! empty( $arguments['location'] ) ) {
			$location   = sanitize_key( (string) $arguments['location'] );
			$registered = get_registered_nav_menus();

			if ( ! isset( $registered[ $location ] ) ) {
				return $this->fail(
					sprintf(
						/* translators: 1: requested location, 2: available locations. */
						__( 'The theme has no menu location "%1$s". Available: %2$s. Nothing was changed.', 'gripmcp' ),
						$location,
						implode( ', ', array_keys( $registered ) ) ?: __( '(none)', 'gripmcp' )
					)
				);
			}
		}

		$items    = array();
		$problems = array();
		foreach ( array_values( (array) ( $arguments['items'] ?? array() ) ) as $index => $item ) {
			$built = $this->menu_item( (array) $item );
			if ( is_string( $built ) ) {
				/* translators: 1: item number, starting at 1, 2: what is wrong with it. */
				$problems[] = sprintf( __( 'Item %1$d: %2$s', 'gripmcp' ), $index + 1, $built );
				continue;
			}
			$items[] = $built;
		}

		if ( ! empty( $problems ) ) {
			return $this->fail(
				__( 'Nothing was changed, because some items cannot be added.', 'gripmcp' ) . ' ' . implode( ' ', $problems ) . ' ' . __( 'Fix or leave out those items and send the whole call again.', 'gripmcp' )
			);
		}

		$menu = $this->find_menu( $arguments );

		if ( null === $menu ) {
			$menu_id = wp_create_nav_menu( wp_slash( $name ) );
			if ( is_wp_error( $menu_id ) ) {
				return $this->fail( $menu_id->get_error_message() );
			}
			$menu    = wp_get_nav_menu_object( (int) $menu_id );
			$created = true;
		} else {
			$created = false;
		}

		if ( ! $menu ) {
			return $this->fail( __( 'The menu could not be created.', 'gripmcp' ) );
		}

		$menu_id = (int) $menu->term_id;

		if ( ! empty( $arguments['replace_items'] ) ) {
			foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $existing ) {
				wp_delete_post( (int) $existing->ID, true );
			}
		}

		$added  = array();
		$failed = array();
		foreach ( $items as $data ) {
			$item_id = wp_update_nav_menu_item( $menu_id, 0, wp_slash( $data ) );
			$title   = '' !== $data['menu-item-title'] || empty( $data['menu-item-object-id'] )
				? $data['menu-item-title']
				: Post_Presenter::title( (int) $data['menu-item-object-id'] );

			if ( is_wp_error( $item_id ) || (int) $item_id <= 0 ) {
				$failed[] = array(
					'title' => $title,
					'error' => is_wp_error( $item_id ) ? $item_id->get_error_message() : __( 'WordPress did not save it.', 'gripmcp' ),
				);
				continue;
			}

			$added[] = array(
				'id'    => (int) $item_id,
				'title' => $title,
			);
		}

		// Assign to a theme location if requested (checked above).
		$location_set = false;
		if ( '' !== $location ) {
			$locations              = get_nav_menu_locations();
			$locations[ $location ] = $menu_id;
			set_theme_mod( 'nav_menu_locations', $locations );
			$location_set = true;
		}

		$payload = array(
			'id'           => $menu_id,
			'name'         => $menu->name,
			'created'      => $created,
			'items_added'  => $added,
			'location_set' => $location_set,
		);

		$summary = sprintf(
			/* translators: 1: Created/Updated, 2: menu name, 3: item count. */
			_n( '%1$s menu "%2$s" with %3$d item added.', '%1$s menu "%2$s" with %3$d items added.', count( $added ), 'gripmcp' ),
			$created ? __( 'Created', 'gripmcp' ) : __( 'Updated', 'gripmcp' ),
			$menu->name,
			count( $added )
		);

		if ( $location_set ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: theme location slug. */
				__( 'It is now the menu in the "%s" location.', 'gripmcp' ),
				$location
			);
		}

		if ( ! empty( $failed ) ) {
			$payload['items_failed'] = $failed;
			$summary                .= ' ' . sprintf(
				/* translators: %d: number of items. */
				_n( '%d item could not be added: see items_failed.', '%d items could not be added: see items_failed.', count( $failed ), 'gripmcp' ),
				count( $failed )
			);
		}

		return $this->data( $payload, $summary );
	}
}
