<?php
/**
 * Tool: wp_users_list — list WordPress users (requires list_users capability).
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Users;

use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Users_List_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_users_list';
	}

	public function get_title(): string {
		return __( 'List users', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'List WordPress users with optional role filter, keyword search, and pagination. Email addresses are only included for administrators. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'users';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'role'     => array(
					'type'        => 'string',
					'description' => __( 'Filter by role slug (e.g. administrator, editor, author).', 'gripmcp' ),
				),
				'search'   => array(
					'type'        => 'string',
					'description' => __( 'Keyword search across login, name, and email.', 'gripmcp' ),
				),
				'per_page' => array(
					'type'        => 'integer',
					'description' => __( 'Results per page (1-50).', 'gripmcp' ),
					'minimum'     => 1,
					'maximum'     => 50,
					'default'     => 10,
				),
				'page'     => array(
					'type'        => 'integer',
					'description' => __( 'Page number.', 'gripmcp' ),
					'minimum'     => 1,
					'default'     => 1,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'list_users';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$per_page   = (int) ( $arguments['per_page'] ?? 10 );
		$page       = (int) ( $arguments['page'] ?? 1 );
		$expose_email = $context->user_can( 'manage_options' );

		$query_args = array(
			'number' => $per_page,
			'paged'  => $page,
			'fields' => array( 'ID', 'user_login', 'display_name', 'user_email', 'user_registered' ),
		);

		if ( ! empty( $arguments['role'] ) ) {
			$query_args['role'] = sanitize_key( (string) $arguments['role'] );
		}

		// WP_User_Query escapes the search itself. Escaped here as well, an
		// apostrophe became "&#039;" and "O'Brien" matched nobody.
		if ( ! empty( $arguments['search'] ) ) {
			$query_args['search']         = '*' . trim( (string) $arguments['search'], '* ' ) . '*';
			$query_args['search_columns'] = array( 'user_login', 'user_nicename', 'user_email', 'display_name' );
		}

		$query = new \WP_User_Query( $query_args );
		$total = (int) $query->get_total();

		$items = array();
		foreach ( (array) $query->get_results() as $user ) {
			$row = array(
				'id'         => (int) $user->ID,
				'login'      => $user->user_login,
				// Stored as "O'Brien &amp; Co"; read as "O'Brien & Co".
				'name'       => Post_Presenter::decoded( (string) $user->display_name ),
				'roles'      => array_values( get_userdata( $user->ID )->roles ),
				'registered' => $user->user_registered,
			);
			if ( $expose_email ) {
				$row['email'] = $user->user_email;
			}
			$items[] = $row;
		}

		$total_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
		$truncated   = $page < $total_pages;

		$data = array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'truncated'   => $truncated,
		);

		if ( $truncated ) {
			$data['note'] = __( 'More users exist on later pages; this is not the complete set. Request the next page or narrow the search.', 'gripmcp' );
		}

		return $this->data(
			$data,
			sprintf(
				/* translators: 1: returned, 2: total. */
				__( 'Returned %1$d of %2$d users.', 'gripmcp' ),
				count( $items ),
				$total
			)
		);
	}
}
