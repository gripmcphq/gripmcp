<?php
/**
 * Tool: wp_cache_flush — clear caches and rewrite rules.
 *
 * "Flush caches" has to reach the caches visitors are actually served from,
 * not only the object cache: Elementor's generated CSS and rendered widgets,
 * and the page cache (LiteSpeed, WP Rocket and the like). Clearing only the
 * object cache leaves a stale page in front of every visitor while the tool
 * reports that caches were cleared.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Health;

use GripMCP\Licensing\Plans;
use GripMCP\Support\Page_Cache;
use GripMCP\Tools\Abstract_Tool;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Tool_Result;

defined( 'ABSPATH' ) || exit;

final class Cache_Flush_Tool extends Abstract_Tool {

	public function get_name(): string {
		return 'wp_cache_flush';
	}

	public function get_title(): string {
		return __( 'Flush caches', 'gripmcp' );
	}

	public function get_description(): string {
		// Only the tools this site's plan has, so the assistant is not sent
		// looking for one it cannot call.
		$refreshing = array();
		if ( Elementor_Support::tools_in_plan() ) {
			$refreshing[] = __( 'the Elementor tools', 'gripmcp' );
		}
		$refreshing[] = __( 'wp_meta_set on Elementor fields', 'gripmcp' );
		if ( Plans::tool_allowed( 'wp_rest_request' ) ) {
			$refreshing[] = 'wp_rest_request';
		}
		$refreshing[] = 'wp_revisions_restore';
		if ( Plans::tool_allowed( 'wp_search_replace' ) ) {
			$refreshing[] = __( 'live wp_search_replace runs', 'gripmcp' );
		}

		return sprintf(
			/* translators: %s: list of tools, e.g. "wp_meta_set on Elementor fields and wp_revisions_restore". */
			__( 'Clear the WordPress object cache, the theme cache, Elementor\'s generated CSS and rendered widgets, and the page cache of plugins such as LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache and SiteGround Optimizer, and refresh permalink rewrite rules. Run this after editing theme files or changing permalink settings if changes are not appearing, or after Elementor\'s Site Settings, global colours and fonts, or page settings were changed in a way not listed next. Changes made with %s already refresh the caches they affect, so there is no need to call this after them; every page is rebuilt on its next visit, which briefly slows the site.', 'gripmcp' ),
			wp_sprintf( '%l', $refreshing )
		);
	}

	public function get_group(): string {
		return 'health';
	}

	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'flush_rewrite_rules' => array(
					'type'        => 'boolean',
					'description' => __( 'Also regenerate permalink rewrite rules.', 'gripmcp' ),
					'default'     => true,
				),
				'page_cache'          => array(
					'type'        => 'boolean',
					'description' => __( 'Also clear Elementor\'s generated files and purge the page cache, so visitors get freshly built pages. Defaults to true.', 'gripmcp' ),
					'default'     => true,
				),
			),
		);
	}

	protected function required_capability(): string {
		return 'manage_options';
	}

	protected function is_idempotent(): bool {
		return true;
	}

	protected function run( array $arguments, Request_Context $context ): Tool_Result {
		$done = array();

		if ( wp_cache_flush() ) {
			$done[] = 'object_cache';
		}

		wp_clean_themes_cache();
		$done[] = 'theme_cache';

		// The update transients are left alone. Deleting them hid every pending
		// update until WordPress's next scheduled check, hours later; the tools
		// that report updates refresh them whenever they are missing or stale.

		if ( ! isset( $arguments['flush_rewrite_rules'] ) || ! empty( $arguments['flush_rewrite_rules'] ) ) {
			flush_rewrite_rules( false );
			$done[] = 'rewrite_rules';
		}

		$page_cache = ! isset( $arguments['page_cache'] ) || ! empty( $arguments['page_cache'] );
		$engines    = array();

		if ( $page_cache ) {
			$done = array_merge( $done, Elementor_Support::clear_all() );

			$engines = Page_Cache::purge_all();
			foreach ( $engines as $engine ) {
				$done[] = 'page_cache:' . $engine;
			}
		}

		$summary = sprintf(
			/* translators: %s: list of caches cleared. */
			__( 'Cleared: %s.', 'gripmcp' ),
			implode( ', ', $done )
		);

		// Said plainly, so a stale page is not blamed on WordPress when it is
		// served by something this tool cannot reach.
		if ( $page_cache && empty( $engines ) ) {
			$summary .= ' ' . __( 'No page-cache plugin this tool knows was found. If pages still look old, the host or a CDN such as Cloudflare may be caching them; purge it from its own dashboard.', 'gripmcp' );
		}

		return $this->data( array( 'flushed' => $done ), $summary );
	}
}
