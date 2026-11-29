<?php
/**
 * Which shortcode page builders are active, and which one built a post.
 *
 * Shared by the tool registry (to decide whether the group is offered at all),
 * wp_capabilities_check (to explain why it is not), and the tools themselves.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Builders;

defined( 'ABSPATH' ) || exit;

final class Builder_Detector {

	public const WPBAKERY = 'wpbakery';
	public const DIVI     = 'divi';

	/**
	 * Divi 5 stores blocks rather than shortcodes. Recognised so it can be
	 * named and pointed elsewhere instead of being reported as "no builder".
	 */
	public const DIVI5 = 'divi5';

	public static function wpbakery_active(): bool {
		return defined( 'WPB_VC_VERSION' ) || class_exists( 'Vc_Manager' );
	}

	/**
	 * Divi ships as a theme (Divi, Extra, or a child of either) and as the
	 * standalone Divi Builder plugin. The builder framework defines its
	 * constants late, so the active theme is checked as well.
	 */
	public static function divi_active(): bool {
		if ( defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_BUILDER_PLUGIN_VERSION' ) || defined( 'ET_BUILDER_THEME' ) ) {
			return true;
		}

		if ( class_exists( 'ET_Builder_Element' ) ) {
			return true;
		}

		$template = function_exists( 'get_template' ) ? strtolower( (string) get_template() ) : '';

		return in_array( $template, array( 'divi', 'extra' ), true );
	}

	public static function any_active(): bool {
		return self::wpbakery_active() || self::divi_active();
	}

	/**
	 * Whether a builder is active on this site.
	 *
	 * @param string $builder Builder id.
	 */
	public static function is_active( string $builder ): bool {
		if ( self::WPBAKERY === $builder ) {
			return self::wpbakery_active();
		}

		if ( self::DIVI === $builder || self::DIVI5 === $builder ) {
			return self::divi_active();
		}

		return false;
	}

	/**
	 * The builder whose layout a post body holds, or '' for none.
	 *
	 * Decided from the content rather than from flags such as
	 * `_wpb_vc_js_status` or `_et_pb_use_builder`: those record which editor
	 * was last opened, but the front end renders whatever shortcodes are in the
	 * body, so the body is what an edit has to target.
	 *
	 * @param string $content post_content.
	 */
	public static function detect( string $content ): string {
		if ( false !== strpos( $content, '<!-- wp:divi/' ) ) {
			return self::DIVI5;
		}

		$divi = self::first_of( $content, array( '[et_pb_section' ) );
		$wpb  = self::first_of( $content, array( '[vc_row', '[vc_section' ) );

		if ( null === $divi && null === $wpb ) {
			return '';
		}

		if ( null === $wpb ) {
			return self::DIVI;
		}

		if ( null === $divi ) {
			return self::WPBAKERY;
		}

		return $divi < $wpb ? self::DIVI : self::WPBAKERY;
	}

	/**
	 * A reader-facing builder name.
	 *
	 * @param string $builder Builder id.
	 */
	public static function label( string $builder ): string {
		switch ( $builder ) {
			case self::WPBAKERY:
				return 'WPBakery';
			case self::DIVI:
				return 'Divi';
			case self::DIVI5:
				return 'Divi 5';
		}

		return $builder;
	}

	/**
	 * The shortcode tag prefix a builder's own elements share.
	 *
	 * @param string $builder Builder id.
	 */
	public static function prefix( string $builder ): string {
		return self::WPBAKERY === $builder ? 'vc_' : 'et_pb_';
	}

	/**
	 * Earliest offset of any needle, or null.
	 *
	 * @param string            $haystack Text.
	 * @param array<int,string> $needles  Needles.
	 */
	private static function first_of( string $haystack, array $needles ): ?int {
		$best = null;

		foreach ( $needles as $needle ) {
			$pos = strpos( $haystack, $needle );

			if ( false !== $pos && ( null === $best || $pos < $best ) ) {
				$best = $pos;
			}
		}

		return $best;
	}
}
