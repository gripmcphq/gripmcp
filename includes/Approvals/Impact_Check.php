<?php
/**
 * What a held call would break, worked out before anyone is asked to approve it.
 *
 * An approval screen that only lists arguments asks the person to judge
 * "delete plugin: contact-form-7" on their own. This looks at how the thing
 * being removed is actually used on the site — shortcodes in published pages,
 * widgets in sidebars, other plugins that require it, the page set as the
 * homepage, the image used as the site logo — and reports what would stop
 * working, so the person decides with that in front of them.
 *
 * Findings are graded. Most deletes find nothing and the approval reads as
 * before; a delete with a high-risk finding tells the person to try it on a
 * staging copy first, and the approval page makes them confirm they read it.
 *
 * Advisory only and best-effort: every check is bounded, any failure is
 * swallowed, and an empty report never blocks a call.
 *
 * The paid plans' tools are checked by the paid version, through the
 * gripmcp/paid_impact_* filters; the public helpers below are there for it.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Approvals;

use GripMCP\Auth\Admin_Access;
use GripMCP\Tools\Abilities\Ability_Call;
use GripMCP\Tools\Elementor\Elementor_Support;
use GripMCP\Tools\Meta\Meta_Delete_Tool;
use GripMCP\Tools\Meta\Meta_Set_Tool;
use GripMCP\Tools\Request_Context;
use GripMCP\Tools\Users\User_Content;

defined( 'ABSPATH' ) || exit;

final class Impact_Check {

	public const NONE   = 'none';
	public const LOW    = 'low';
	public const MEDIUM = 'medium';
	public const HIGH   = 'high';

	/**
	 * Shown in place of a level when GripMCP has no check for a call and
	 * nothing else reported on it. Only display() uses it; assess() never
	 * returns it.
	 */
	public const UNCHECKED = 'unchecked';

	/**
	 * Levels in rising order, for comparison.
	 */
	private const RANK = array(
		self::NONE   => 0,
		self::LOW    => 1,
		self::MEDIUM => 2,
		self::HIGH   => 3,
	);

	/**
	 * How many matching items a content scan reads. A report says "at least
	 * 25" past this; the exact number does not change the advice.
	 */
	public const SCAN_LIMIT = 25;

	/**
	 * How many titles a finding names before saying "and more".
	 */
	public const NAME_LIMIT = 3;

	/**
	 * Wall-clock budget for the slow, per-item scans (shortcodes, blocks,
	 * files). Past it the remaining scans are skipped and the report says so.
	 */
	private const BUDGET_SECONDS = 4.0;

	/**
	 * Findings gathered by the current assessment.
	 *
	 * @var array<int, array{level:string, text:string}>
	 */
	private static array $findings = array();

	private static float $started = 0.0;

	private static bool $truncated = false;

	/**
	 * Assess one held call.
	 *
	 * @param string               $tool_name Tool name.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Request_Context|null $context   Who is asking, when known.
	 * @return array{level:string, findings:array<int, array{level:string, text:string}>, staging:bool, checked:bool}
	 */
	public static function assess( string $tool_name, array $arguments, ?Request_Context $context = null ): array {
		self::$findings  = array();
		self::$started   = microtime( true );
		self::$truncated = false;

		$checked = false;

		try {
			// A delete sent through WP-CLI or the REST API gets the same check
			// as the dedicated tool that does the same thing.
			list( $check_tool, $check_args ) = self::equivalent( $tool_name, $arguments ) ?? array( $tool_name, $arguments );

			$checked = self::run( $check_tool, $check_args, $context );
		} catch ( \Throwable $e ) {
			// A broken check must never stand between the person and the
			// approval screen. Whatever was found before the failure stays,
			// and the report says the call was not fully checked.
			unset( $e );
		}

		if ( self::$truncated ) {
			self::add( self::LOW, __( 'Some usage checks were skipped to keep this quick, so the list above may be incomplete.', 'gripmcp' ) );
		}

		$report = array(
			'findings' => self::$findings,
			'checked'  => $checked,
		);

		/**
		 * Filter the impact report for a held call.
		 *
		 * Add findings for things only your plugin knows about — for example,
		 * that a form being deleted is embedded in a popup. Each finding is
		 * array{level: 'low'|'medium'|'high', text: string}.
		 *
		 * @param array<string, mixed> $report    findings, checked.
		 * @param string               $tool_name Tool name.
		 * @param array<string, mixed> $arguments The call's validated arguments.
		 */
		$report = (array) apply_filters( 'gripmcp/impact_check', $report, $tool_name, $arguments );

		$findings = array();
		foreach ( (array) ( $report['findings'] ?? array() ) as $finding ) {
			if ( ! is_array( $finding ) || empty( $finding['text'] ) ) {
				continue;
			}
			$level      = isset( $finding['level'], self::RANK[ $finding['level'] ] ) ? (string) $finding['level'] : self::LOW;
			$findings[] = array(
				'level' => self::NONE === $level ? self::LOW : $level,
				'text'  => (string) $finding['text'],
			);
		}

		// Most serious first, so the person reads what matters before the notes.
		usort(
			$findings,
			static function ( array $a, array $b ): int {
				return self::RANK[ $b['level'] ] <=> self::RANK[ $a['level'] ];
			}
		);

		$level = self::NONE;
		foreach ( $findings as $finding ) {
			if ( self::RANK[ $finding['level'] ] > self::RANK[ $level ] ) {
				$level = $finding['level'];
			}
		}

		return array(
			'level'    => $level,
			'findings' => $findings,
			'staging'  => self::HIGH === $level,
			'checked'  => ! empty( $report['checked'] ),
		);
	}

	/**
	 * Check one part of a call that does several things at once, such as one
	 * delete inside a REST batch, the way the call that part amounts to is
	 * checked on its own. Its findings join the current report; with a
	 * label, each of them starts with it, so the person can tell which part
	 * a finding is about once the report is sorted by risk.
	 *
	 * @param string               $tool_name Tool the part amounts to.
	 * @param array<string, mixed> $arguments Its arguments.
	 * @param Request_Context|null $context   Who is asking, when known.
	 * @param string               $label     Which part this is, or ''.
	 * @return bool Whether this kind of call has a check.
	 */
	public static function check_part( string $tool_name, array $arguments, ?Request_Context $context = null, string $label = '' ): bool {
		$from    = count( self::$findings );
		$checked = self::run( $tool_name, $arguments, $context );

		if ( '' !== $label ) {
			$count = count( self::$findings );

			for ( $i = $from; $i < $count; $i++ ) {
				self::$findings[ $i ]['text'] = sprintf(
					/* translators: 1: the part of the request a finding is about, e.g. "DELETE /wp/v2/pages/5", 2: the finding. */
					__( '%1$s: %2$s', 'gripmcp' ),
					$label,
					self::$findings[ $i ]['text']
				);
			}
		}

		return $checked;
	}

	/**
	 * Run the check for a call, adding its findings to the current report.
	 *
	 * @param string               $check_tool Tool name, or the tool a WP-CLI or REST call amounts to.
	 * @param array<string, mixed> $check_args Its arguments.
	 * @param Request_Context|null $context    Who is asking, when known.
	 * @return bool Whether this kind of call has a check.
	 */
	private static function run( string $check_tool, array $check_args, ?Request_Context $context ): bool {
		switch ( $check_tool ) {
			case 'wp_posts_delete':
			case 'wc_products_delete':
				self::post( (int) ( $check_args['id'] ?? 0 ) );
				return true;
			case 'wp_media_delete':
				self::media( (int) ( $check_args['id'] ?? 0 ) );
				return true;
			case 'wp_terms_delete':
				self::term( (int) ( $check_args['id'] ?? 0 ), sanitize_key( (string) ( $check_args['taxonomy'] ?? 'category' ) ) );
				return true;
			case 'wp_users_delete':
				self::user( (int) ( $check_args['id'] ?? 0 ), (int) ( $check_args['reassign_to'] ?? 0 ), $context );
				return true;
			case 'wp_users_save':
				self::account( $check_args );
				return true;
			case 'wp_comments_delete':
				return true;
			case 'wp_meta_delete':
			case 'wp_meta_set':
				// A revision's meta is written to its post: that is the page.
				$post_id = Meta_Set_Tool::owner( (int) ( $check_args['post_id'] ?? 0 ) );
				$keys    = 'wp_meta_set' === $check_tool ? Meta_Set_Tool::layout_removals( $check_args ) : array( (string) ( $check_args['key'] ?? '' ) );
				$checked = ! empty( Elementor_Support::layout_keys( $post_id, $keys ) );
				self::elementor_layout( $post_id, $keys, 'wp_meta_set' === $check_tool ? Meta_Set_Tool::meta_of( $check_args ) : array() );

				$removal = 'wp_meta_set' === $check_tool ? Meta_Set_Tool::settings_removal( $check_args ) : Meta_Delete_Tool::settings_removal( $check_args );
				if ( Meta_Set_Tool::takes_settings( $removal ) ) {
					self::elementor_settings( $post_id, $removal );
					$checked = true;
				}

				return $checked;
		}

		/**
		 * Check a call to a paid plan's tool (plugins, themes, files, search
		 * and replace, page builders, the REST API), which the paid version
		 * does, adding its findings to this report.
		 *
		 * @param bool                 $checked   False.
		 * @param string               $tool_name Tool name, or the tool a WP-CLI or REST call amounts to.
		 * @param array<string, mixed> $arguments Its arguments.
		 * @param Request_Context|null $context   Who is asking, when known.
		 */
		return (bool) apply_filters( 'gripmcp/paid_impact_check', false, $check_tool, $check_args, $context );
	}

	/**
	 * The report as plain text for the chat transcript.
	 *
	 * @param array<string, mixed> $impact Report from assess().
	 */
	public static function describe( array $impact ): string {
		$findings = isset( $impact['findings'] ) && is_array( $impact['findings'] ) ? $impact['findings'] : array();

		if ( empty( $findings ) ) {
			return empty( $impact['checked'] )
				? __( 'Impact check: not available for this kind of action, so nothing else was checked. The details show exactly what will run.', 'gripmcp' )
				: __( 'Impact check: nothing on the site appears to depend on this.', 'gripmcp' );
		}

		$labels = self::level_labels();
		$lines  = array(
			sprintf(
				/* translators: %s: risk level, e.g. "High risk". */
				__( 'Impact check — %s:', 'gripmcp' ),
				$labels[ (string) ( $impact['level'] ?? self::LOW ) ] ?? $labels[ self::LOW ]
			),
		);

		foreach ( $findings as $finding ) {
			$lines[] = '  - [' . strtoupper( (string) $finding['level'] ) . '] ' . $finding['text'];
		}

		if ( empty( $impact['checked'] ) ) {
			$lines[] = '  - ' . self::unchecked_note();
		}

		if ( ! empty( $impact['staging'] ) ) {
			$lines[] = '';
			$lines[] = self::staging_advice();
		}

		return implode( "\n", $lines );
	}

	/**
	 * The report as the approval panel and the approval page show it.
	 *
	 * A call GripMCP cannot check says so in the box, instead of leaving it
	 * empty, which reads as "no risk". The note goes in as a finding, not as a
	 * new field, so that panels a chat host saved before this existed show it
	 * too: they hide the box whenever the findings list is empty. Its level is
	 * "unchecked", not a risk level, so nothing counting findings by level
	 * mistakes it for a warning.
	 *
	 * @param array<string, mixed> $impact Report from assess().
	 * @return array{level:string, label:string, checked:bool, findings:array<int, array{level:string, text:string}>, staging:bool, advice:string}
	 */
	public static function display( array $impact ): array {
		$checked  = ! empty( $impact['checked'] );
		$findings = isset( $impact['findings'] ) && is_array( $impact['findings'] ) ? array_values( $impact['findings'] ) : array();
		$level    = (string) ( $impact['level'] ?? self::NONE );
		$staging  = ! empty( $impact['staging'] );

		if ( ! $checked ) {
			if ( empty( $findings ) ) {
				$level = self::UNCHECKED;
			}
			$findings[] = array(
				'level' => self::UNCHECKED,
				'text'  => self::unchecked_note(),
			);
		}

		$labels = self::level_labels();

		return array(
			'level'    => $level,
			'label'    => $labels[ $level ] ?? $labels[ self::NONE ],
			'checked'  => $checked,
			'findings' => $findings,
			'staging'  => $staging,
			'advice'   => $staging ? self::staging_advice() : '',
		);
	}

	/**
	 * What the person is told about a call GripMCP has no check for.
	 */
	public static function unchecked_note(): string {
		return __( 'GripMCP has no impact check for this kind of action, so it cannot say whether anything else depends on it. The details below show exactly what will run.', 'gripmcp' );
	}

	/**
	 * The staging recommendation shown with a high-risk report.
	 */
	public static function staging_advice(): string {
		return __( 'This could break parts of the live site. Try it on a staging copy first, or make sure a fresh backup exists before approving.', 'gripmcp' );
	}

	/**
	 * Human labels for each level.
	 *
	 * @return array<string, string>
	 */
	public static function level_labels(): array {
		return array(
			self::NONE      => __( 'No risk found', 'gripmcp' ),
			self::LOW       => __( 'Low risk', 'gripmcp' ),
			self::MEDIUM    => __( 'Medium risk', 'gripmcp' ),
			self::HIGH      => __( 'High risk', 'gripmcp' ),
			self::UNCHECKED => __( 'Not checked', 'gripmcp' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* The same delete through WP-CLI or the REST API                      */
	/* ------------------------------------------------------------------ */

	/**
	 * The dedicated tool call that does what a WP-CLI command or REST request
	 * does, when that tool has a check. Null for anything else.
	 *
	 * @param string               $tool_name Tool name.
	 * @param array<string, mixed> $arguments Arguments.
	 * @return array{0:string, 1:array<string, mixed>}|null
	 */
	private static function equivalent( string $tool_name, array $arguments ): ?array {
		if ( 'wp_abilities_run' === $tool_name ) {
			// The ability that does the work, unwrapped from
			// mcp-adapter/execute-ability, when GripMCP has a check for it.
			$call = Ability_Call::resolve( (string) ( $arguments['name'] ?? '' ), $arguments['input'] ?? null );

			return Ability_Call::equivalent( $call['name'], $call['input'] );
		}

		/**
		 * The tool call a paid plan's WP-CLI command or REST request amounts
		 * to, which the paid version works out.
		 *
		 * @param array{0:string, 1:array<string, mixed>}|null $equivalent Null.
		 * @param string                                       $tool_name  Tool name.
		 * @param array<string, mixed>                         $arguments  Arguments.
		 */
		$paid = apply_filters( 'gripmcp/paid_impact_equivalent', null, $tool_name, $arguments );

		return is_array( $paid ) && isset( $paid[0], $paid[1] ) && is_string( $paid[0] ) && is_array( $paid[1] ) ? array( $paid[0], $paid[1] ) : null;
	}

	/* ------------------------------------------------------------------ */
	/* Posts, pages and products                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * A post, page or product being deleted or trashed.
	 *
	 * @param int $id Post id.
	 */
	private static function post( int $id ): void {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$roles = array(
			'page_on_front'              => array( self::HIGH, __( 'It is set as the site homepage. Visitors to the home URL will see something else.', 'gripmcp' ) ),
			'page_for_posts'             => array( self::HIGH, __( 'It is the blog\'s posts page. The blog listing will lose its address.', 'gripmcp' ) ),
			'wp_page_for_privacy_policy' => array( self::MEDIUM, __( 'It is the site\'s privacy policy page, which forms and cookie notices link to.', 'gripmcp' ) ),
			'woocommerce_shop_page_id'   => array( self::HIGH, __( 'It is the WooCommerce shop page.', 'gripmcp' ) ),
			'woocommerce_cart_page_id'   => array( self::HIGH, __( 'It is the WooCommerce cart page. Customers will not be able to buy.', 'gripmcp' ) ),
			'woocommerce_checkout_page_id' => array( self::HIGH, __( 'It is the WooCommerce checkout page. Customers will not be able to buy.', 'gripmcp' ) ),
			'woocommerce_myaccount_page_id' => array( self::HIGH, __( 'It is the WooCommerce My Account page, where customers log in and see orders.', 'gripmcp' ) ),
			'woocommerce_terms_page_id'  => array( self::MEDIUM, __( 'It is the terms and conditions page that checkout links to.', 'gripmcp' ) ),
		);
		foreach ( $roles as $option => $finding ) {
			if ( (int) get_option( $option ) === $id ) {
				self::add( $finding[0], $finding[1] );
			}
		}

		if ( 'wp_block' === $post->post_type ) {
			$used = self::content_using( '<!-- wp:block {"ref":' . $id );
			if ( $used['count'] > 0 ) {
				self::add_usage(
					$used,
					self::HIGH,
					sprintf(
						/* translators: 1: count of items, 2: list of titles. */
						__( 'This synced pattern is placed in %1$s: %2$s. It will disappear from all of them.', 'gripmcp' ),
						self::count_phrase( $used['count'] ),
						self::name_list( $used['titles'], $used['count'] )
					)
				);
			}
		}

		// Worded to hold either way: a trashed item's menu links are hidden
		// (and come back if it is restored), a deleted item's are removed.
		$menus = self::menu_items( $id, 'post_type' );
		if ( $menus > 0 ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %d: number of menu items. */
					_n( 'It is linked from %d navigation menu item, which will disappear from the menu.', 'It is linked from %d navigation menu items, which will disappear from the menu.', $menus, 'gripmcp' ),
					$menus
				)
			);
		}

		$children = get_posts(
			array(
				'post_type'      => $post->post_type,
				'post_parent'    => $id,
				'post_status'    => 'any',
				'posts_per_page' => self::SCAN_LIMIT,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( ! empty( $children ) ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %s: count of child pages. */
					__( 'It has %s under it. Their addresses change when the parent goes.', 'gripmcp' ),
					self::count_phrase( count( $children ), 'child page' )
				)
			);
		}

		if ( 'publish' === $post->post_status ) {
			$path = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
			$path = untrailingslashit( $path );
			if ( strlen( $path ) > 3 ) {
				$used = self::content_using( $path . '/', $id );
				if ( 0 === $used['count'] ) {
					$used = self::content_using( $path . '"', $id );
				}
				if ( $used['count'] > 0 ) {
					self::add_usage(
						$used,
						self::MEDIUM,
						sprintf(
							/* translators: 1: count of items, 2: list of titles. */
							__( 'Links to it appear in %1$s: %2$s. Those links will lead to a "page not found" error.', 'gripmcp' ),
							self::count_phrase( $used['count'] ),
							self::name_list( $used['titles'], $used['count'] )
						)
					);
				}
			}
		}

		// Whether this skips the trash is in the action itself ("Permanently
		// delete …"), so it is not repeated here as a finding.
		if ( 'product' === $post->post_type || 'product_variation' === $post->post_type ) {
			self::product_orders( $id );
		}

		if ( Elementor_Support::LIBRARY_TYPE === $post->post_type ) {
			self::elementor_template( $post );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Elementor                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * An Elementor template being deleted: the Site Settings kit, a Theme
	 * Builder template shown across the site, or a template placed in pages.
	 *
	 * @param \WP_Post $post Template.
	 */
	private static function elementor_template( \WP_Post $post ): void {
		$id = (int) $post->ID;

		if ( Elementor_Support::is_kit( $id ) ) {
			self::add( self::HIGH, __( 'It is Elementor\'s active Site Settings, which hold the site\'s global colours, fonts and layout settings. Every Elementor page loses those styles.', 'gripmcp' ) );
			return;
		}

		$conditions = get_post_meta( $id, '_elementor_conditions', true );
		if ( 'publish' === $post->post_status && is_array( $conditions ) && ! empty( $conditions ) ) {
			self::add(
				self::HIGH,
				sprintf(
					/* translators: %s: template type, e.g. "header". */
					__( 'It is an Elementor Theme Builder template (%s) that is shown on the site. Visitors will stop seeing it on every page it is set to appear on.', 'gripmcp' ),
					(string) get_post_meta( $id, Elementor_Support::TYPE_KEY, true )
				)
			);
		}

		$rows = Elementor_Support::documents_containing(
			array( '"template_id":"' . $id . '"', '"template_id":' . $id . ',', '"template_id":' . $id . '}' ),
			self::SCAN_LIMIT
		);
		$rows = array_merge( $rows, self::content_rows( '[elementor-template id="' . $id . '"' ) );

		$seen = array();
		foreach ( $rows as $index => $row ) {
			if ( (int) $row->ID === $id || isset( $seen[ (int) $row->ID ] ) ) {
				unset( $rows[ $index ] );
				continue;
			}
			$seen[ (int) $row->ID ] = true;
		}

		$used = self::usage( array_values( $rows ) );
		if ( $used['count'] > 0 ) {
			self::add_usage(
				$used,
				self::HIGH,
				sprintf(
					/* translators: 1: count of items, 2: list of titles. */
					__( 'This Elementor template is placed in %1$s: %2$s. It will disappear from all of them.', 'gripmcp' ),
					self::count_phrase( $used['count'] ),
					self::name_list( $used['titles'], $used['count'] )
				)
			);
		}
	}

	/**
	 * Rows of content whose body contains a string, as content_using() finds
	 * them.
	 *
	 * @param string $needle Text to look for.
	 * @return array<int, object>
	 */
	private static function content_rows( string $needle ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_status FROM {$wpdb->posts} WHERE post_status IN ( 'publish', 'private', 'future', 'draft' ) AND post_type NOT IN ( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache' ) AND post_content LIKE %s LIMIT %d",
				'%' . $wpdb->esc_like( $needle ) . '%',
				self::SCAN_LIMIT
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Elements being taken off a page: links that jump to an anchor (CSS ID)
	 * inside them stop working.
	 *
	 * @param array<int, array<string, mixed>> $elements Elements removed.
	 */
	public static function removed_anchors( array $elements ): void {
		$anchors = array();
		self::anchors_in( $elements, $anchors );

		foreach ( array_slice( array_unique( $anchors ), 0, 5 ) as $anchor ) {
			if ( self::out_of_time() ) {
				break;
			}

			$menus = self::menu_links_to( '#' . $anchor );
			$used  = self::usage( Elementor_Support::documents_containing( array( '#' . $anchor . '"' ), self::SCAN_LIMIT ) );

			if ( $menus > 0 ) {
				self::add(
					self::MEDIUM,
					sprintf(
						/* translators: 1: number of menu items, 2: anchor name. */
						_n( '%1$d navigation menu item jumps to "#%2$s" inside it. That link will stop working.', '%1$d navigation menu items jump to "#%2$s" inside it. Those links will stop working.', $menus, 'gripmcp' ),
						$menus,
						$anchor
					)
				);
			}

			if ( $used['count'] > 0 ) {
				self::add_usage(
					$used,
					self::MEDIUM,
					sprintf(
						/* translators: 1: anchor name, 2: count of items, 3: list of titles. */
						__( 'Buttons or links on %2$s jump to "#%1$s" inside it: %3$s. They will stop working.', 'gripmcp' ),
						$anchor,
						self::count_phrase( $used['count'] ),
						self::name_list( $used['titles'], $used['count'] )
					)
				);
			}
		}
	}

	/**
	 * The CSS IDs (anchors) set on elements, at any depth.
	 *
	 * @param array<int, mixed>  $elements Elements.
	 * @param array<int, string> $anchors  Accumulated anchors, by reference.
	 * @param int                $depth    Current depth.
	 */
	private static function anchors_in( array $elements, array &$anchors, int $depth = 0 ): void {
		if ( $depth > 12 ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			foreach ( array( '_element_id', 'button_css_id' ) as $key ) {
				$value = isset( $element['settings'][ $key ] ) ? trim( (string) $element['settings'][ $key ] ) : '';

				if ( '' !== $value && preg_match( '/^[A-Za-z][\w-]*$/', $value ) ) {
					$anchors[] = $value;
				}
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::anchors_in( $element['elements'], $anchors, $depth + 1 );
			}
		}
	}

	/**
	 * Navigation menu items whose custom link ends with a string.
	 *
	 * @param string $suffix End of the URL, e.g. "#contact".
	 */
	private static function menu_links_to( string $suffix ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_menu_item_url' AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( $suffix )
			)
		);

		return (int) $count;
	}

	/**
	 * An Elementor page's layout being taken away: visitors get only a
	 * plain-text copy of the page. A new layout that only leaves out some
	 * elements is checked like removing those elements.
	 *
	 * @param int                  $post_id Page id.
	 * @param array<int, string>   $keys    Layout keys the call takes away or deletes.
	 * @param array<string, mixed> $meta    The values a write sends; empty for a delete.
	 */
	public static function elementor_layout( int $post_id, array $keys, array $meta = array() ): void {
		$keys = Elementor_Support::layout_keys( $post_id, $keys );

		if ( empty( $keys ) ) {
			return;
		}

		if ( ! in_array( Elementor_Support::MODE_KEY, $keys, true ) ) {
			$removed = Elementor_Support::removed_elements( $post_id, array_key_exists( Elementor_Support::DATA_KEY, $meta ) ? $meta[ Elementor_Support::DATA_KEY ] : null );

			if ( $removed['count'] > 0 && ! $removed['empties'] ) {
				self::removed_anchors( $removed['elements'] );
				return;
			}
		}

		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			self::add( self::HIGH, __( 'The page is published. Visitors will see it without its design: only a plain-text copy of its content, with no layout, images placed by Elementor or buttons.', 'gripmcp' ) );
			return;
		}

		self::add( self::LOW, __( 'The page loses its Elementor design. It is not published, so visitors see no change yet.', 'gripmcp' ) );
	}

	/**
	 * Elementor settings being taken away (see
	 * Elementor_Support::settings_removal()). On the active kit they are the
	 * site's Site Settings, used on every Elementor page: losing a global
	 * colour or font changes every element linked to it, and the rest go
	 * back to Elementor's defaults site-wide. On a page, visitors see the
	 * page without its own settings once it is published.
	 *
	 * @param int                                                                    $post_id Post id, not a revision.
	 * @param array{settings:array<int,string>, globals:array<int,string>, kit:bool} $removal What is taken away.
	 */
	public static function elementor_settings( int $post_id, array $removal ): void {
		$names = array_values(
			array_diff(
				array_map( 'strval', (array) ( $removal['settings'] ?? array() ) ),
				array( 'system_colors', 'custom_colors', 'system_typography', 'custom_typography' )
			)
		);
		$globals = array_map( 'strval', (array) ( $removal['globals'] ?? array() ) );

		if ( ! empty( $removal['kit'] ) ) {
			if ( ! Elementor_Support::active() ) {
				self::add( self::LOW, __( 'These are Elementor\'s Site Settings. Elementor is not active now, so visitors see no change until it is switched on again.', 'gripmcp' ) );
				return;
			}

			if ( ! empty( $globals ) ) {
				self::add(
					self::HIGH,
					sprintf(
						/* translators: %s: list of global colours and fonts, e.g. 'the global colour "Primary" and the global font "Text"'. */
						__( 'It removes %s from Elementor\'s Site Settings: every element linked to one of them loses that colour or font, on every Elementor page.', 'gripmcp' ),
						self::label_list( $globals, count( $globals ) )
					)
				);
			}

			if ( ! empty( $names ) ) {
				self::add(
					self::HIGH,
					sprintf(
						/* translators: %s: list of setting names, e.g. '"custom_css" and "container_width"'. */
						__( 'Elementor\'s Site Settings, used on every Elementor page, lose %s, which go back to Elementor\'s defaults across the site.', 'gripmcp' ),
						self::name_list( $names, count( $names ) )
					)
				);
			}

			return;
		}

		if ( empty( $names ) ) {
			return;
		}

		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %s: list of setting names, e.g. '"hide_title" and "background_color"'. */
					__( 'The page is published: visitors will see it without these Elementor page settings: %s.', 'gripmcp' ),
					self::name_list( $names, count( $names ) )
				)
			);
			return;
		}

		self::add(
			self::LOW,
			sprintf(
				/* translators: %s: list of setting names, e.g. '"hide_title" and "background_color"'. */
				__( 'The page loses these Elementor page settings: %s. It is not published, so visitors see no change yet.', 'gripmcp' ),
				self::name_list( $names, count( $names ) )
			)
		);
	}

	/**
	 * Open orders that contain a product.
	 *
	 * @param int $id Product id.
	 */
	private static function product_orders( int $id ): void {
		global $wpdb;

		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		// The order item tables are written as an order is saved, whichever
		// order storage the store uses. WooCommerce's analytics tables are
		// filled later by a background job, and not at all with analytics
		// off, so a new order would not be counted from them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$order_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT i.order_id FROM %i i JOIN %i m ON m.order_item_id = i.order_item_id WHERE i.order_item_type = %s AND m.meta_key IN ( %s, %s ) AND m.meta_value = %s ORDER BY i.order_id DESC LIMIT %d',
				$wpdb->prefix . 'woocommerce_order_items',
				$wpdb->prefix . 'woocommerce_order_itemmeta',
				'line_item',
				'_product_id',
				'_variation_id',
				(string) $id,
				200
			)
		);

		$open    = 0;
		$numbers = array();

		foreach ( (array) $order_ids as $order_id ) {
			if ( self::out_of_time() ) {
				break;
			}

			$order = wc_get_order( (int) $order_id );

			if ( ! $order instanceof \WC_Order || ! in_array( $order->get_status(), array( 'pending', 'processing', 'on-hold' ), true ) ) {
				continue;
			}

			++$open;

			if ( count( $numbers ) < self::NAME_LIMIT ) {
				$numbers[] = '#' . $order->get_order_number();
			}
		}

		if ( $open > 0 ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: 1: number of orders, 2: order numbers, e.g. "#182, #190". */
					_n( '%1$d unfulfilled order contains this product (%2$s). The order keeps its line, but links to the product will break.', '%1$d unfulfilled orders contain this product (%2$s). The orders keep their lines, but links to the product will break.', $open, 'gripmcp' ),
					$open,
					wp_sprintf( '%l', $open > count( $numbers ) ? array_merge( $numbers, array( __( 'others', 'gripmcp' ) ) ) : $numbers )
				)
			);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Media                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * A media item being deleted.
	 *
	 * @param int $id Attachment id.
	 */
	private static function media( int $id ): void {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return;
		}

		// Visible, but nothing stops working: these are not high risk.
		if ( (int) get_option( 'site_icon' ) === $id ) {
			self::add( self::MEDIUM, __( 'It is the site icon (the favicon in browser tabs), which will go back to the default.', 'gripmcp' ) );
		}
		if ( (int) get_theme_mod( 'custom_logo' ) === $id ) {
			self::add( self::MEDIUM, __( 'It is the site logo, which will disappear from the header.', 'gripmcp' ) );
		}

		$featured = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => array( 'publish', 'private', 'future', 'draft' ),
				'posts_per_page' => self::SCAN_LIMIT,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded, one-off check before an approval.
				'meta_key'       => '_thumbnail_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'     => (string) $id,
			)
		);
		$featured = self::usage( $featured );
		if ( $featured['count'] > 0 ) {
			self::add_usage(
				$featured,
				self::MEDIUM,
				sprintf(
					/* translators: 1: count of items, 2: list of titles. */
					__( 'It is the featured image of %1$s: %2$s.', 'gripmcp' ),
					self::count_phrase( $featured['count'] ),
					self::name_list( $featured['titles'], $featured['count'] )
				)
			);
		}

		$used = self::content_using( 'wp-image-' . $id . '"' );
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( 0 === $used['count'] && '' !== $file ) {
			// Matches the original and every resized copy: "photo.jpg" and "photo-300x200.jpg".
			$stem = preg_replace( '/\.[^.\/]+$/', '', $file );
			if ( is_string( $stem ) && strlen( $stem ) > 3 ) {
				$used = self::content_using( '/' . $stem );
			}
		}
		if ( $used['count'] > 0 ) {
			self::add_usage(
				$used,
				self::MEDIUM,
				sprintf(
					/* translators: 1: count of items, 2: list of titles. */
					__( 'It appears inside %1$s: %2$s. Those spots will show a broken image.', 'gripmcp' ),
					self::count_phrase( $used['count'] ),
					self::name_list( $used['titles'], $used['count'] )
				)
			);
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$galleries = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND CONCAT( ',', meta_value, ',' ) LIKE %s",
				'_product_image_gallery',
				'%,' . $id . ',%'
			)
		);
		if ( $galleries > 0 ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %d: number of products. */
					_n( 'It is in the image gallery of %d product.', 'It is in the image gallery of %d products.', $galleries, 'gripmcp' ),
					$galleries
				)
			);
		}

		// That the file goes for good is in the action itself ("Permanently
		// delete the image … and its file"), so it is not repeated here.
	}

	/* ------------------------------------------------------------------ */
	/* Terms                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * A category, tag or other term being deleted.
	 *
	 * @param int    $id       Term id.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function term( int $id, string $taxonomy ): void {
		$term = get_term( $id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}

		// A menu has no archive page and its items go with it, which the
		// action already says: what matters is where the site shows it.
		if ( 'nav_menu' === $taxonomy ) {
			self::nav_menu( $term );
			return;
		}

		$defaults = array(
			'category'    => 'default_category',
			'product_cat' => 'default_product_cat',
		);
		if ( isset( $defaults[ $taxonomy ] ) && (int) get_option( $defaults[ $taxonomy ] ) === $id ) {
			self::add( self::HIGH, __( 'It is the default category that new content falls back to.', 'gripmcp' ) );
		}

		// The expected effect of deleting a term, already named in the action,
		// so a note rather than a warning. The items themselves are kept.
		// WordPress's own count leaves out drafts and other unpublished items,
		// which lose the term all the same.
		$assigned = max( (int) $term->count, self::term_items( (int) $term->term_taxonomy_id ) );

		if ( $assigned > 0 ) {
			self::add(
				self::LOW,
				sprintf(
					/* translators: 1: term name, 2: number of items. */
					_n( '"%1$s" is assigned to %2$d item. Its archive page goes away and the item loses this label.', '"%1$s" is assigned to %2$d items. Its archive page goes away and those items lose this label.', $assigned, 'gripmcp' ),
					$term->name,
					$assigned
				)
			);
		}

		$menus = self::menu_items( $id, 'taxonomy' );
		if ( $menus > 0 ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %d: number of menu items. */
					_n( 'It is linked from %d navigation menu item, which will be removed.', 'It is linked from %d navigation menu items, which will be removed.', $menus, 'gripmcp' ),
					$menus
				)
			);
		}

		$children = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'parent'     => $id,
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => self::SCAN_LIMIT,
			)
		);
		if ( is_array( $children ) && ! empty( $children ) ) {
			self::add( self::LOW, __( 'It has sub-terms, which will move up one level.', 'gripmcp' ) );
		}
	}

	/**
	 * A navigation menu being deleted: the theme locations that show it and
	 * the Navigation Menu widgets placed in a sidebar that show it, whose
	 * part of the site's navigation disappears.
	 *
	 * @param \WP_Term $menu Menu.
	 */
	private static function nav_menu( \WP_Term $menu ): void {
		$id         = (int) $menu->term_id;
		$registered = get_registered_nav_menus();
		$locations  = array();

		foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
			if ( (int) $menu_id === $id ) {
				$locations[] = (string) ( $registered[ $location ] ?? $location );
			}
		}

		if ( ! empty( $locations ) ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %s: theme location name, or a list of them. */
					_n( 'It is the menu shown in the theme\'s "%s" location, so that navigation disappears from the site.', 'It is the menu shown in these theme locations, so that navigation disappears from the site: %s.', count( $locations ), 'gripmcp' ),
					implode( ', ', $locations )
				)
			);
		}

		$placed = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $widget_ids ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $widget_ids ) ) {
				continue;
			}
			foreach ( $widget_ids as $widget_id ) {
				$placed[ (string) $widget_id ] = true;
			}
		}

		$widgets = 0;
		foreach ( (array) get_option( 'widget_nav_menu', array() ) as $number => $settings ) {
			if ( is_array( $settings ) && isset( $settings['nav_menu'] ) && (int) $settings['nav_menu'] === $id && isset( $placed[ 'nav_menu-' . $number ] ) ) {
				++$widgets;
			}
		}

		if ( $widgets > 0 ) {
			self::add(
				self::MEDIUM,
				sprintf(
					/* translators: %d: number of widgets. */
					_n( '%d Navigation Menu widget in a sidebar shows it, and will be left empty.', '%d Navigation Menu widgets in sidebars show it, and will be left empty.', $widgets, 'gripmcp' ),
					$widgets
				)
			);
		}
	}

	/**
	 * How many items a term is assigned to in any state but the trash:
	 * drafts, pending and private items included.
	 *
	 * @param int $term_taxonomy_id Term taxonomy id.
	 */
	public static function term_items( int $term_taxonomy_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE r.term_taxonomy_id = %d AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )",
				$term_taxonomy_id
			)
		);

		return (int) $count;
	}

	/* ------------------------------------------------------------------ */
	/* Users                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * A user being deleted.
	 *
	 * @param int                  $id       User id.
	 * @param int                  $reassign User to receive their content, or 0.
	 * @param Request_Context|null $context  Requesting connection.
	 */
	private static function user( int $id, int $reassign, ?Request_Context $context ): void {
		$user = get_userdata( $id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		if ( null !== $context && $context->user_id() === $id ) {
			self::add( self::HIGH, __( 'This is the account the assistant is connected as. Deleting it ends this connection.', 'gripmcp' ) );
		}

		if ( in_array( 'administrator', (array) $user->roles, true ) ) {
			$admins = get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
					'number' => 2,
				)
			);
			if ( count( $admins ) < 2 ) {
				self::add( self::HIGH, __( 'This is the only administrator. Nobody would be left who can manage the site.', 'gripmcp' ) );
			} else {
				self::add( self::MEDIUM, __( 'This user is an administrator.', 'gripmcp' ) );
			}
		}

		// With a reassign their content simply changes owner, which the action
		// already says. Without one, posts and pages leave the site for the
		// trash, where they can be restored; only what is deleted for good is
		// high risk.
		if ( $reassign <= 0 ) {
			list( $trashed, $deleted ) = User_Content::fate( $id );

			if ( $deleted > 0 ) {
				self::add(
					self::HIGH,
					sprintf(
						/* translators: %d: number of items. */
						_n( '%d item they own (such as an uploaded image) will be deleted permanently and cannot be restored. Reassign their content to another user to keep it.', '%d items they own (such as uploaded images) will be deleted permanently and cannot be restored. Reassign their content to another user to keep them.', $deleted, 'gripmcp' ),
						$deleted
					)
				);
			}

			if ( $trashed > 0 ) {
				self::add(
					self::MEDIUM,
					sprintf(
						/* translators: %d: number of posts and pages. */
						_n( 'Their %d post or page goes to the trash, so it is taken off the site but can be restored. To keep it live, reassign it to another user instead.', 'Their %d posts and pages go to the trash, so they are taken off the site but can be restored. To keep them live, reassign them to another user instead.', $trashed, 'gripmcp' ),
						$trashed
					)
				);
			}
		}

		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'type'        => 'shop_order',
					'customer_id' => $id,
					'limit'       => 1,
					'paginate'    => true,
					'return'      => 'ids',
				)
			);
			$total  = is_object( $orders ) && isset( $orders->total ) ? (int) $orders->total : 0;
			if ( $total > 0 ) {
				self::add(
					self::MEDIUM,
					sprintf(
						/* translators: %d: number of orders. */
						_n( 'They are a customer with %d order. The order stays, but it will no longer be linked to an account.', 'They are a customer with %d orders. The orders stay, but they will no longer be linked to an account.', $total, 'gripmcp' ),
						$total
					)
				);
			}
		}
	}

	/**
	 * A change to admin-level access (see Admin_Access): what the new role
	 * can do, whether it leaves the site without an administrator, and who
	 * can sign in once an email or password changes. Each finding is
	 * medium: the person asked for it or did not, and only they know which.
	 *
	 * @param array<string, mixed> $arguments As wp_users_save takes them.
	 */
	private static function account( array $arguments ): void {
		$change = Admin_Access::of_arguments( $arguments );

		if ( null === $change ) {
			return;
		}

		// What the account can do before and after, by its roles: full
		// control (settings), the shop, or other admin-level access.
		$level = static function ( array $roles ): int {
			$rank = 0;

			foreach ( $roles as $role ) {
				$object = get_role( (string) $role );
				if ( ! $object ) {
					continue;
				}
				if ( ! empty( $object->capabilities['manage_options'] ) ) {
					$rank = max( $rank, 3 );
				} elseif ( ! empty( $object->capabilities['manage_woocommerce'] ) ) {
					$rank = max( $rank, 2 );
				} elseif ( Admin_Access::role_has( (string) $role ) ) {
					$rank = max( $rank, 1 );
				}
			}

			return $rank;
		};

		if ( null !== $change['after'] ) {
			$before = $level( $change['before'] );
			$after  = $level( (array) $change['after'] );

			if ( $after > $before ) {
				if ( 3 === $after ) {
					self::add( self::MEDIUM, __( 'The new role has full control of the site: its settings, its users, and its plugins and code. Approve only if you meant to give this account that access.', 'gripmcp' ) );
				} elseif ( 2 === $after ) {
					self::add( self::MEDIUM, __( 'The new role can run the shop: orders, refunds, customers and the WooCommerce settings, including where payments go. Approve only if you meant to give this account that access.', 'gripmcp' ) );
				} else {
					self::add( self::MEDIUM, __( 'The new role can manage other accounts, or install or change plugins, themes or code. Approve only if you meant to give this account that access.', 'gripmcp' ) );
				}
			}

			$was_admin = in_array( 'administrator', $change['before'], true ) && ! in_array( 'administrator', (array) $change['after'], true );
			$admins    = $was_admin ? get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
					'number' => 2,
				)
			) : array();

			if ( $was_admin && count( $admins ) < 2 ) {
				self::add( self::HIGH, __( 'This is the only administrator. Nobody would be left who can manage the site.', 'gripmcp' ) );
			} elseif ( $after < $before ) {
				self::add(
					self::MEDIUM,
					0 === $after
						? __( 'This takes admin-level access away from them.', 'gripmcp' )
						: __( 'This takes some of their admin-level access away from them.', 'gripmcp' )
				);
			}
		}

		if ( '' !== $change['email'] ) {
			self::add( self::MEDIUM, __( 'Password reset links for this account will go to the new address, so whoever reads that mailbox can take the account over. WordPress emails the old address to say it changed.', 'gripmcp' ) );
		}

		if ( $change['password'] ) {
			self::add( self::MEDIUM, __( 'Whoever knows the new password can sign in with this account\'s access. WordPress emails the account to say its password changed.', 'gripmcp' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Record a finding.
	 *
	 * @param string $level Level.
	 * @param string $text  Plain-language finding.
	 */
	public static function add( string $level, string $text ): void {
		self::$findings[] = array(
			'level' => $level,
			'text'  => $text,
		);
	}

	/**
	 * Whether the slow-scan budget is spent. Marks the report as incomplete.
	 */
	public static function out_of_time(): bool {
		if ( microtime( true ) - self::$started > self::BUDGET_SECONDS ) {
			self::$truncated = true;
			return true;
		}

		return false;
	}

	/**
	 * Mark the report as incomplete: a scan stopped at its own limit.
	 */
	public static function skipped(): void {
		self::$truncated = true;
	}

	/**
	 * Content (not revisions or menu items) whose body contains a string.
	 *
	 * @param string $needle  Text to look for.
	 * @param int    $exclude Post id to leave out.
	 * @return array{count:int, titles:array<int, string>, live:int} live: how
	 *         many of them visitors can see (anything but a draft).
	 */
	public static function content_using( string $needle, int $exclude = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_status FROM {$wpdb->posts} WHERE post_status IN ( 'publish', 'private', 'future', 'draft' ) AND post_type NOT IN ( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache' ) AND ID <> %d AND post_content LIKE %s LIMIT %d",
				$exclude,
				'%' . $wpdb->esc_like( $needle ) . '%',
				self::SCAN_LIMIT
			)
		);

		return self::usage( (array) $rows );
	}

	/**
	 * Count and name posts that use something, noting how many are live.
	 *
	 * @param array<int, object> $posts Rows or WP_Post objects with ID, post_title, post_status.
	 * @return array{count:int, titles:array<int, string>, live:int}
	 */
	public static function usage( array $posts ): array {
		$titles = array();
		$live   = 0;

		foreach ( $posts as $post ) {
			$titles[] = '' !== (string) $post->post_title ? (string) $post->post_title : '#' . (int) $post->ID;
			if ( 'draft' !== (string) $post->post_status ) {
				++$live;
			}
		}

		return array(
			'count'  => count( $titles ),
			'titles' => $titles,
			'live'   => $live,
		);
	}

	/**
	 * Record a finding about where something is used. When only drafts use
	 * it, visitors see no change yet, so it is a note rather than a warning.
	 *
	 * @param array{count:int, titles:array<int, string>, live:int} $used  From usage().
	 * @param string                                                 $level Level when live content uses it.
	 * @param string                                                 $text  Finding.
	 */
	public static function add_usage( array $used, string $level, string $text ): void {
		if ( $used['live'] > 0 ) {
			self::add( $level, $text );
			return;
		}

		self::add( self::LOW, $text . ' ' . __( 'Only drafts use it so far, so visitors see no change.', 'gripmcp' ) );
	}

	/**
	 * Navigation menu items that point at a post or term.
	 *
	 * @param int    $id   Object id.
	 * @param string $type post_type|taxonomy.
	 */
	private static function menu_items( int $id, string $type ): int {
		$items = get_posts(
			array(
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'any',
				'posts_per_page' => self::SCAN_LIMIT,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded, one-off check before an approval.
				'meta_query'     => array(
					array(
						'key'   => '_menu_item_object_id',
						'value' => (string) $id,
					),
					array(
						'key'   => '_menu_item_type',
						'value' => $type,
					),
				),
			)
		);

		return count( $items );
	}

	/**
	 * The file a callable is defined in, or ''.
	 *
	 * @param mixed $callback Callable.
	 */
	public static function callable_file( $callback ): string {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}

			$file = $reflection->getFileName();
		} catch ( \Throwable $e ) {
			return '';
		}

		return is_string( $file ) ? wp_normalize_path( $file ) : '';
	}

	/**
	 * Whether a path is inside a folder, or is the single file given.
	 *
	 * @param string $path Path (normalised).
	 * @param string $root Folder with trailing slash, or a file.
	 */
	public static function within( string $path, string $root ): bool {
		if ( '' === $path || '' === $root ) {
			return false;
		}

		$path = wp_normalize_path( $path );

		return '/' === substr( $root, -1 ) ? 0 === strpos( $path, $root ) : $path === $root;
	}

	/**
	 * "3 items", or "at least 25 items" when a scan hit its limit.
	 *
	 * @param int    $count Count.
	 * @param string $noun  Singular noun; "item" by default.
	 */
	public static function count_phrase( int $count, string $noun = '' ): string {
		if ( 'child page' === $noun ) {
			$phrase = sprintf(
				/* translators: %d: number of pages. */
				_n( '%d child page', '%d child pages', $count, 'gripmcp' ),
				$count
			);
		} else {
			$phrase = sprintf(
				/* translators: %d: number of posts or pages. */
				_n( '%d page or post', '%d pages or posts', $count, 'gripmcp' ),
				$count
			);
		}

		if ( $count >= self::SCAN_LIMIT ) {
			/* translators: %s: e.g. "25 pages or posts". */
			$phrase = sprintf( __( 'at least %s', 'gripmcp' ), $phrase );
		}

		return $phrase;
	}

	/**
	 * The first few names, quoted, then "and N more".
	 *
	 * @param array<int, mixed> $names Names.
	 * @param int               $total Total count they stand for.
	 */
	public static function name_list( array $names, int $total ): string {
		$names = array_values( array_filter( array_map( 'strval', $names ), 'strlen' ) );
		$shown = array();

		foreach ( array_slice( $names, 0, self::NAME_LIMIT ) as $name ) {
			$shown[] = '"' . $name . '"';
		}

		return self::joined( $shown, $total );
	}

	/**
	 * The first few labels that already say what they are (Elementor's
	 * `Heading "Welcome" (#a1b2c3d)`), so not quoted again, then "and N more".
	 *
	 * @param array<int, mixed> $labels Labels.
	 * @param int               $total  Total count they stand for.
	 */
	public static function label_list( array $labels, int $total ): string {
		$labels = array_values( array_filter( array_map( 'strval', $labels ), 'strlen' ) );

		return self::joined( array_slice( $labels, 0, self::NAME_LIMIT ), $total );
	}

	/**
	 * Items joined as a sentence lists them, "a, b, and c", with the rest of
	 * the total counted at the end.
	 *
	 * @param array<int, string> $shown Items shown.
	 * @param int                $total Total count they stand for.
	 */
	private static function joined( array $shown, int $total ): string {
		$more = $total - count( $shown );

		if ( $more > 0 ) {
			/* translators: %d: number of further items. */
			$shown[] = sprintf( __( '%d more', 'gripmcp' ), $more );
		}

		return wp_sprintf( '%l', $shown );
	}
}
