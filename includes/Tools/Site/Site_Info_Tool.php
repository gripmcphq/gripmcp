<?php
/**
 * Tool: wp_site_info — a read-only snapshot of the WordPress install.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Site;

use GripMCP\Packages\Package_Service;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Posts\Post_Presenter;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Site_Info_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_site_info';
	}

	public function get_title(): string {
		return __( 'Get site information', 'gripmcp' );
	}

	public function get_description(): string {
		return __( 'Return a snapshot of the WordPress site: name, URL, description, WordPress and PHP versions, active theme, content counts, and the current user. Read-only.', 'gripmcp' );
	}

	public function get_group(): string {
		return 'site';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => (object) array(),
			'additionalProperties' => false,
		);
	}

	protected function required_capability(): string {
		return 'read';
	}

	protected function is_read_only(): bool {
		return true;
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$theme = wp_get_theme();
		$user  = $context->user();

		$counts = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
			$n = wp_count_posts( $type );
			// Media items are never "publish": everything in the library
			// has the status "inherit".
			$status = 'attachment' === $type ? 'inherit' : 'publish';
			if ( isset( $n->$status ) ) {
				$counts[ $type ] = (int) $n->$status;
			}
		}

		// WordPress stores the title and tagline HTML-escaped ("&#039;" for
		// an apostrophe); they are given as a person reads them.
		$data = array(
			'name'             => Post_Presenter::decoded( (string) get_bloginfo( 'name' ) ),
			'description'      => Post_Presenter::decoded( (string) get_bloginfo( 'description' ) ),
			'url'              => home_url(),
			'admin_url'        => admin_url(),
			'wordpress_version' => get_bloginfo( 'version' ),
			'php_version'      => PHP_VERSION,
			'language'         => get_bloginfo( 'language' ),
			'timezone'         => wp_timezone_string(),
			'active_theme'     => array(
				'name'    => Package_Service::theme_name( $theme ),
				'version' => $theme->get( 'Version' ),
			),
			'published_counts' => $counts,
			'current_user'     => array(
				'id'    => (int) $user->ID,
				'login' => $user->user_login,
				'roles' => array_values( $user->roles ),
			),
			'mcp_plugin_version' => GRIPMCP_VERSION,
		);

		return $this->data(
			$data,
			sprintf(
				/* translators: %s: site name. */
				__( 'Site "%s" information.', 'gripmcp' ),
				$data['name']
			)
		);
	}
}
