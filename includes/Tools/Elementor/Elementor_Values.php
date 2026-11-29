<?php
/**
 * What Elementor's settings take, checked before anything is saved.
 *
 * Elementor's editor only ever stores a value in the shape its control
 * takes: a link as {"url": ...}, a size as {"unit": "px", "size": 24}, a
 * list of items as a list. Elementor's PHP relies on that, and nothing in it
 * checks. A list where a heading's tag is expected makes the widget fail to
 * render; text where a size or a link is expected makes the page's styles
 * fail. Either is a fatal error for every visitor. Text where a list is
 * expected empties the list, and a choice the control does not offer ("h9"
 * as a heading tag) changes the page in a way nobody asked for. So each
 * value sent is checked against its control, and one in the wrong shape is
 * refused with the shape it takes.
 *
 * Only the shape is checked, and only for control types Elementor itself
 * has. A third-party control, or a setting with no control, is left to
 * Elementor as before. Elementor 4 elements wrap every value in their own
 * {"$$type": ..., "value": ...} form, which Elementor checks itself.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class Elementor_Values {

	/**
	 * Controls that hold one plain value: text, a number, a choice.
	 */
	private const SCALAR = array( 'text', 'textarea', 'wysiwyg', 'code', 'number', 'select', 'choose', 'color', 'switcher', 'font', 'animation', 'hover_animation', 'exit_animation', 'date_time', 'icon', 'popover_toggle', 'structure' );

	/**
	 * Controls that hold an object, each with an example for the message.
	 */
	private const OBJECTS = array(
		'url'              => '{"url": "https://example.com"}',
		'media'            => '{"id": 123, "url": "https://example.com/wp-content/uploads/photo.jpg"}',
		'slider'           => '{"unit": "px", "size": 24}',
		'dimensions'       => '{"unit": "px", "top": "10", "right": "10", "bottom": "10", "left": "10", "isLinked": true}',
		'image_dimensions' => '{"width": "300", "height": "200"}',
		'box_shadow'       => '{"horizontal": 0, "vertical": 4, "blur": 10, "spread": 0, "color": "rgba(0,0,0,0.3)"}',
		'text_shadow'      => '{"horizontal": 0, "vertical": 0, "blur": 10, "color": "rgba(0,0,0,0.3)"}',
		'icons'            => '{"value": "fas fa-star", "library": "fa-solid"}',
		'gaps'             => '{"unit": "px", "column": "20", "row": "20", "isLinked": true}',
	);

	/**
	 * Controls that hold a list of objects.
	 */
	private const LISTS = array( 'repeater', 'global-style-repeater', 'gallery' );

	/**
	 * Controls that only lay out the editor's panel: a section, a tab, a
	 * heading, a notice, an upsell. They hold no value, so one stored under
	 * their name does nothing.
	 */
	private const LAYOUT_ONLY = array( 'section', 'tab', 'tabs', 'heading', 'raw_html', 'divider', 'deprecated_notice', 'notice', 'alert', 'button' );

	/**
	 * Keys every item of a list may have besides its fields.
	 */
	private const ITEM_KEYS = array( '_id', '__globals__', '__dynamic__' );

	/**
	 * The column widths Elementor has a class for (elementor-col-<size>).
	 * Any other width is set with _inline_size.
	 */
	public const COLUMN_SIZES = array( 10, 11, 12, 14, 16, 20, 25, 30, 33, 40, 50, 60, 66, 70, 75, 80, 83, 90, 100 );

	/**
	 * The CSS colour names.
	 */
	private const COLOR_NAMES = 'aliceblue antiquewhite aqua aquamarine azure beige bisque black blanchedalmond blue blueviolet brown burlywood cadetblue chartreuse chocolate coral cornflowerblue cornsilk crimson cyan darkblue darkcyan darkgoldenrod darkgray darkgreen darkgrey darkkhaki darkmagenta darkolivegreen darkorange darkorchid darkred darksalmon darkseagreen darkslateblue darkslategray darkslategrey darkturquoise darkviolet deeppink deepskyblue dimgray dimgrey dodgerblue firebrick floralwhite forestgreen fuchsia gainsboro ghostwhite gold goldenrod gray green greenyellow grey honeydew hotpink indianred indigo ivory khaki lavender lavenderblush lawngreen lemonchiffon lightblue lightcoral lightcyan lightgoldenrodyellow lightgray lightgreen lightgrey lightpink lightsalmon lightseagreen lightskyblue lightslategray lightslategrey lightsteelblue lightyellow lime limegreen linen magenta maroon mediumaquamarine mediumblue mediumorchid mediumpurple mediumseagreen mediumslateblue mediumspringgreen mediumturquoise mediumvioletred midnightblue mintcream mistyrose moccasin navajowhite navy oldlace olive olivedrab orange orangered orchid palegoldenrod palegreen paleturquoise palevioletred papayawhip peachpuff peru pink plum powderblue purple rebeccapurple red rosybrown royalblue saddlebrown salmon sandybrown seagreen seashell sienna silver skyblue slateblue slategray slategrey snow springgreen steelblue tan teal thistle tomato turquoise violet wheat white whitesmoke yellow yellowgreen';

	/**
	 * Most options listed when a choice is not one of them.
	 */
	private const MAX_OPTIONS = 12;

	/**
	 * Deepest nesting walked in a document. Deeper than any real page.
	 */
	private const MAX_DEPTH = 40;

	/**
	 * Elementor's controls by element type, for this request.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private static $controls = array();

	/**
	 * Whether a whole document is being checked rather than values sent to
	 * one element. A document carries what pages already hold, including
	 * names older Elementor versions used, so list items' names are only
	 * checked for values sent to an element.
	 *
	 * @var bool
	 */
	private static $whole_document = false;

	/* ------------------------------------------------------------------ */
	/* Elementor's controls                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Elementor's registered type object for an element, or null.
	 *
	 * @param array<string, mixed> $element Element.
	 */
	public static function stack( array $element ): ?object {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return null;
		}

		$plugin = \Elementor\Plugin::$instance;
		$type   = isset( $element['elType'] ) && is_string( $element['elType'] ) ? $element['elType'] : '';
		$stack  = null;

		if ( 'widget' === $type && isset( $plugin->widgets_manager ) && method_exists( $plugin->widgets_manager, 'get_widget_types' ) ) {
			$stack = $plugin->widgets_manager->get_widget_types( isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) ? $element['widgetType'] : '' );
		} elseif ( '' !== $type && isset( $plugin->elements_manager ) && method_exists( $plugin->elements_manager, 'get_element_types' ) ) {
			$stack = $plugin->elements_manager->get_element_types( $type );
		}

		return is_object( $stack ) ? $stack : null;
	}

	/**
	 * Elementor's controls for an element's type, by setting name, or null
	 * when it cannot be asked.
	 *
	 * @param array<string, mixed> $element Element.
	 * @return array<string, mixed>|null
	 */
	public static function element_controls( array $element ): ?array {
		$type = isset( $element['elType'] ) && is_string( $element['elType'] ) ? $element['elType'] : '';

		if ( '' === $type ) {
			return null;
		}

		$key = 'widget' === $type ? 'widget:' . ( isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) ? $element['widgetType'] : '' ) : $type;

		if ( ! array_key_exists( $key, self::$controls ) ) {
			try {
				$stack    = self::stack( $element );
				$controls = null !== $stack && method_exists( $stack, 'get_controls' ) ? $stack->get_controls() : null;
			} catch ( \Throwable $e ) {
				unset( $e );
				$controls = null;
			}

			self::$controls[ $key ] = is_array( $controls ) && ! empty( $controls ) ? $controls : null;
		}

		return self::$controls[ $key ];
	}

	/**
	 * The controls of a post's own settings (a page's settings, or the kit's
	 * Site Settings), by setting name, or null when Elementor cannot be
	 * asked.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>|null
	 */
	public static function document_controls( int $post_id ): ?array {
		$document = Elementor_Support::document_object( $post_id );

		if ( null === $document || ! method_exists( $document, 'get_controls' ) ) {
			return null;
		}

		try {
			$controls = $document->get_controls();
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}

		return is_array( $controls ) && ! empty( $controls ) ? $controls : null;
	}

	/**
	 * The settings of each item of a list control, by name.
	 *
	 * @param mixed $control Control.
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( $control ): array {
		$out = array();

		if ( ! is_array( $control ) || ! isset( $control['fields'] ) || ! is_array( $control['fields'] ) ) {
			return $out;
		}

		foreach ( $control['fields'] as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$name = isset( $field['name'] ) && is_scalar( $field['name'] ) ? (string) $field['name'] : (string) $key;

			if ( '' !== $name && ! is_numeric( $name ) ) {
				$out[ $name ] = $field;
			}
		}

		return $out;
	}

	/**
	 * The names of the controls that hold a value: every control but those
	 * that only lay out the editor's panel.
	 *
	 * @param array<string, mixed> $controls Controls by setting name.
	 * @return array<int, string>
	 */
	public static function value_names( array $controls ): array {
		$out = array();

		foreach ( $controls as $name => $control ) {
			if ( is_array( $control ) && isset( $control['type'] ) && in_array( $control['type'], self::LAYOUT_ONLY, true ) ) {
				continue;
			}

			$out[] = (string) $name;
		}

		return $out;
	}

	/**
	 * The real name nearest to a misspelt one, or ''.
	 *
	 * @param string             $key   Name sent.
	 * @param array<int, string> $names Real names.
	 */
	public static function closest( string $key, array $names ): string {
		$best     = '';
		$distance = PHP_INT_MAX;
		$limit    = max( 2, (int) floor( strlen( $key ) / 4 ) );

		if ( strlen( $key ) > 255 ) {
			return '';
		}

		foreach ( $names as $name ) {
			$name = (string) $name;

			if ( strlen( $name ) > 255 ) {
				continue;
			}

			$here = levenshtein( strtolower( $key ), strtolower( $name ) );

			if ( $here < $distance ) {
				$best     = $name;
				$distance = $here;
			}
		}

		return $distance <= $limit ? $best : '';
	}

	/**
	 * A link address a browser would run as code rather than open
	 * ("javascript:…", "data:…"), or ''. WordPress drops such an address
	 * when it prints a link, and Elementor 4 when it saves one, so the link
	 * would go nowhere.
	 *
	 * @param mixed $value Address.
	 */
	public static function unsafe_url( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( $value );

		return '' !== $value && '' === esc_url_raw( $value ) ? $value : '';
	}

	/**
	 * The first unsafe link address anywhere in an Elementor 4 value: a
	 * link's "destination", or any {"$$type": "url"}. '' when there is none.
	 * Deep enough for a link inside a component's overrides, which sits 10
	 * to 12 levels into an element's settings.
	 *
	 * @param mixed $value Value sent.
	 * @param int   $depth Current depth.
	 */
	public static function unsafe_address_in( $value, int $depth = 0 ): string {
		if ( ! is_array( $value ) || $depth > 16 ) {
			return '';
		}

		if ( isset( $value['destination'] ) ) {
			$found = self::unsafe_url( $value['destination'] );

			if ( '' !== $found ) {
				return $found;
			}
		}

		if ( isset( $value['$$type'] ) && 'url' === $value['$$type'] && isset( $value['value'] ) ) {
			$found = self::unsafe_url( $value['value'] );

			if ( '' !== $found ) {
				return $found;
			}
		}

		foreach ( $value as $item ) {
			$found = self::unsafe_address_in( $item, $depth + 1 );

			if ( '' !== $found ) {
				return $found;
			}
		}

		return '';
	}

	/**
	 * The refusal for an unsafe link address.
	 *
	 * @param string $key Setting name.
	 * @param string $url Address sent.
	 */
	public static function unsafe_url_problem( string $key, string $url ): string {
		$shown  = strlen( $url ) > 80 ? substr( $url, 0, 77 ) . '…' : $url;
		$scheme = strtolower( (string) strtok( trim( $url ), ':' ) );

		// javascript:, data: and vbscript: run as code. Anything else here
		// (skype:, whatsapp:) is a scheme WordPress simply does not allow.
		if ( in_array( preg_replace( '/[\s\x00-\x1f]+/', '', $scheme ), array( 'javascript', 'data', 'vbscript' ), true ) ) {
			return sprintf(
				/* translators: 1: setting name, 2: address sent. */
				__( '"%1$s" links to "%2$s", which a browser would run as code rather than open: WordPress removes such an address, so the link would go nowhere. Use a web address (https://…), a path such as "/contact", "#section", mailto: or tel:', 'gripmcp' ),
				$key,
				$shown
			);
		}

		$problem = sprintf(
			/* translators: 1: setting name, 2: address sent. */
			__( '"%1$s" links to "%2$s", an address type WordPress does not allow in links: it removes it, so the link would go nowhere. Use a web address (https://…), a path such as "/contact", "#section", mailto: or tel:', 'gripmcp' ),
			$key,
			$shown
		);

		if ( 'whatsapp' === $scheme ) {
			$problem .= ' ' . __( 'For WhatsApp, link to https://wa.me/ followed by the number in international format, digits only.', 'gripmcp' );
		}

		return $problem;
	}

	/* ------------------------------------------------------------------ */
	/* Checking values                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * What is wrong with the values an element is given, one sentence per
	 * setting, or none.
	 *
	 * @param array<string, mixed>      $element Element; its type is what counts.
	 * @param array<string, mixed>      $values  Settings sent.
	 * @param array<string, mixed>|null $current Its settings now. A value equal to the current one is not checked.
	 * @return array<int, string>
	 */
	public static function element_problems( array $element, array $values, ?array $current = null ): array {
		$type = isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) && '' !== $element['widgetType']
			? $element['widgetType']
			: ( isset( $element['elType'] ) && is_string( $element['elType'] ) ? $element['elType'] : '' );

		// Elementor 4 elements keep each value in their own wrapped form.
		if ( 0 === strpos( $type, 'e-' ) ) {
			return array();
		}

		$out = array();

		// Not a control: Elementor reads it straight into the column's class.
		if ( 'column' === $type && isset( $values['_column_size'] ) && ! self::unchanged( '_column_size', $values, $current ) && ! self::is_column_size( $values['_column_size'] ) ) {
			$out[] = sprintf(
				/* translators: %s: list of sizes. */
				__( '"_column_size" must be one of %s, the widths Elementor has a column class for; for any other width, set "_inline_size" to a percentage', 'gripmcp' ),
				implode( ', ', self::COLUMN_SIZES )
			);
		}

		$controls = self::element_controls( $element );

		return null === $controls ? $out : array_merge( $out, self::problems( $controls, $values, $current ) );
	}

	/**
	 * What is wrong with some values for a set of controls, one sentence per
	 * setting, or none. Values with no control, or for a control type this
	 * does not know, are not checked.
	 *
	 * @param array<string, mixed>      $controls Controls by setting name.
	 * @param array<string, mixed>      $values   Values sent; null clears one and is not checked.
	 * @param array<string, mixed>|null $current  Values now. A value equal to the current one is not checked.
	 * @param int                       $depth    Current depth.
	 * @return array<int, string>
	 */
	public static function problems( array $controls, array $values, ?array $current = null, int $depth = 0 ): array {
		$out = array();

		foreach ( $values as $key => $value ) {
			$key = (string) $key;

			if ( null === $value || '__globals__' === $key || '__dynamic__' === $key || self::unchanged( $key, $values, $current ) ) {
				continue;
			}

			if ( ! isset( $controls[ $key ] ) || ! is_array( $controls[ $key ] ) || ! isset( $controls[ $key ]['type'] ) || ! is_string( $controls[ $key ]['type'] ) ) {
				continue;
			}

			$problem = self::value_problem( $key, $controls[ $key ], $value, $depth, is_array( $current ) ? ( $current[ $key ] ?? null ) : null );

			if ( '' !== $problem ) {
				$out[] = $problem;
			}
		}

		return $out;
	}

	/**
	 * What is wrong with a global font's settings, or nothing. The kit's
	 * font list gives each setting's control; without it, the sizes, which
	 * are what fail, are known by name.
	 *
	 * @param array<string, mixed>|null $kit_controls The kit's controls.
	 * @param array<string, mixed>      $values       The font's settings sent.
	 * @return array<int, string>
	 */
	public static function font_problems( ?array $kit_controls, array $values ): array {
		$fields = self::fields( $kit_controls['system_typography'] ?? null );

		if ( empty( $fields ) ) {
			foreach ( array_keys( $values ) as $key ) {
				if ( 1 === preg_match( '/^typography_(font_size|line_height|letter_spacing|word_spacing)(_[a-z_]+)?$/', (string) $key ) ) {
					$fields[ (string) $key ] = array( 'type' => 'slider' );
				} elseif ( 'typography_font_family' === (string) $key ) {
					$fields[ (string) $key ] = array( 'type' => 'font' );
				}
			}
		}

		return self::problems( $fields, $values );
	}

	/**
	 * The first element of a document given a value in a shape its control
	 * does not take, where it is and what is wrong, or null.
	 *
	 * @param array<int|string, mixed> $document Document being written.
	 * @param array<int, mixed>|null   $current  The document now. Values an element already has are not checked.
	 */
	public static function document_problem( array $document, ?array $current ): ?string {
		$index = array();

		if ( null !== $current ) {
			self::index( $current, $index, 0 );
		}

		$was                  = self::$whole_document;
		self::$whole_document = true;

		try {
			return self::elements_problem( $document, $index, '', 0 );
		} finally {
			self::$whole_document = $was;
		}
	}

	/**
	 * Problems joined for a refusal: the first $max, then how many more
	 * there are, so a refusal never hides that it left some out.
	 *
	 * @param array<int, string> $problems What is wrong, one per setting.
	 * @param int                $max      How many to name.
	 */
	public static function listing( array $problems, int $max = 4 ): string {
		$problems = array_values( $problems );
		$list     = implode( '; ', array_slice( $problems, 0, $max ) );
		$more     = count( $problems ) - $max;

		if ( $more > 0 ) {
			/* translators: %d: number of further problems. */
			$list .= '; ' . sprintf( _n( 'and %d more', 'and %d more', $more, 'gripmcp' ), $more );
		}

		return $list;
	}

	/**
	 * Whether a value is a colour a colour setting can take: hex, rgb()/
	 * rgba(), hsl()/hsla() or one of the newer colour functions with numbers
	 * in it, a CSS colour name, or "transparent". Loosely also "inherit" and
	 * the other CSS-wide words, "currentColor" and a CSS variable.
	 *
	 * @param mixed $value Value.
	 * @param bool  $loose Whether words that are not a colour of their own may stand in for one.
	 */
	public static function is_css_color( $value, bool $loose = true ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$value = strtolower( trim( $value ) );

		if ( '' === $value || strlen( $value ) > 120 ) {
			return false;
		}

		if ( 1 === preg_match( '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value ) ) {
			return true;
		}

		if ( 'transparent' === $value || in_array( $value, explode( ' ', self::COLOR_NAMES ), true ) ) {
			return true;
		}

		if ( $loose && ( in_array( $value, array( 'currentcolor', 'inherit', 'initial', 'unset', 'revert' ), true ) || 1 === preg_match( '/^var\(--[a-z0-9_-]{1,80}\)$/', $value ) ) ) {
			return true;
		}

		if ( 1 !== preg_match( '/^(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch)\((.*)\)$/', $value, $match ) ) {
			return false;
		}

		// Three numbers and an optional alpha, with commas or with spaces and
		// a slash. Anything else in the brackets is not a colour, and the
		// browser would drop the whole rule.
		$part = '(?:[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?(?:%|deg|rad|grad|turn)?|none)';
		$args = trim( $match[1] );

		return 1 === preg_match( '/^' . $part . '\s*,\s*' . $part . '\s*,\s*' . $part . '(?:\s*,\s*' . $part . ')?$/', $args )
			|| 1 === preg_match( '/^' . $part . '\s+' . $part . '\s+' . $part . '(?:\s*\/\s*' . $part . ')?$/', $args );
	}

	/**
	 * Whether a value is a column width Elementor has a class for.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_column_size( $value ): bool {
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,3}$/', $value ) ) {
			$value = (int) $value;
		} elseif ( is_float( $value ) && floor( $value ) === $value ) {
			$value = (int) $value;
		}

		return is_int( $value ) && in_array( $value, self::COLUMN_SIZES, true );
	}

	/**
	 * What is wrong with one value for its control, or ''.
	 *
	 * @param string               $key     Setting name.
	 * @param array<string, mixed> $control Control.
	 * @param mixed                $value   Value sent.
	 * @param int                  $depth   Current depth.
	 * @param mixed                $now     The value stored now, if any.
	 */
	private static function value_problem( string $key, array $control, $value, int $depth, $now = null ): string {
		$type = (string) $control['type'];

		// A page being copied whole keeps the links it has, which already go
		// nowhere; one sent to an element is refused with the reason.
		if ( 'url' === $type && ! self::$whole_document && is_array( $value ) && isset( $value['url'] ) ) {
			$unsafe = self::unsafe_url( $value['url'] );

			if ( '' !== $unsafe ) {
				return self::unsafe_url_problem( $key, $unsafe );
			}
		}

		if ( in_array( $type, self::SCALAR, true ) ) {
			return self::scalar_problem( $key, $type, $control, $value, $now );
		}

		if ( isset( self::OBJECTS[ $type ] ) ) {
			if ( '' === $value ) {
				return sprintf(
					/* translators: 1: setting name, 2: an example value. */
					__( '"%1$s" takes an object such as %2$s; to clear it, send null', 'gripmcp' ),
					$key,
					self::example( $type, $control, $value )
				);
			}

			if ( ! is_array( $value ) || ( array() !== $value && self::is_list( $value ) ) ) {
				return sprintf(
					/* translators: 1: setting name, 2: an example value. */
					__( '"%1$s" takes an object such as %2$s', 'gripmcp' ),
					$key,
					self::example( $type, $control, $value )
				);
			}

			return '';
		}

		if ( in_array( $type, self::LISTS, true ) ) {
			return self::list_problem( $key, $type, $control, $value, $depth, $now );
		}

		if ( 'select2' === $type ) {
			if ( is_scalar( $value ) ) {
				return '';
			}

			if ( ! empty( $control['multiple'] ) ) {
				return is_array( $value ) && self::is_list( $value ) && count( array_filter( $value, 'is_scalar' ) ) === count( $value )
					? ''
					/* translators: %s: setting name. */
					: sprintf( __( '"%s" takes a list of values such as ["one", "two"]', 'gripmcp' ), $key );
			}

			/* translators: %s: setting name. */
			return sprintf( __( '"%s" takes a single value, not a list or an object', 'gripmcp' ), $key );
		}

		return '';
	}

	/**
	 * What is wrong with a value for a control that holds one plain value.
	 *
	 * @param string               $key     Setting name.
	 * @param string               $type    Control type.
	 * @param array<string, mixed> $control Control.
	 * @param mixed                $value   Value sent.
	 * @param mixed                $now     The value stored now, if any.
	 */
	private static function scalar_problem( string $key, string $type, array $control, $value, $now = null ): string {
		if ( ! is_scalar( $value ) ) {
			return sprintf(
				/* translators: 1: setting name, 2: an example value. */
				__( '"%1$s" takes a single value such as %2$s, not a list or an object', 'gripmcp' ),
				$key,
				self::scalar_example( $type, $control )
			);
		}

		// A switch is on only when it holds its own word ("yes"); true is not it.
		if ( 'switcher' === $type && is_bool( $value ) ) {
			return sprintf(
				/* translators: 1: setting name, 2: the value that turns it on. */
				__( '"%1$s" is a switch: send "%2$s" to turn it on and "" to turn it off, not true or false', 'gripmcp' ),
				$key,
				self::switch_on( $control )
			);
		}

		// Any other word is stored and read as off, so "maybe" or "on" would
		// report a change that turned the switch off. The control's default
		// and the value already there are kept as they are, and a page copied
		// whole keeps what it has.
		if ( 'switcher' === $type && ! self::$whole_document && '' !== (string) $value && self::switch_on( $control ) !== (string) $value
			&& ! ( isset( $control['default'] ) && is_scalar( $control['default'] ) && (string) $control['default'] === (string) $value )
			&& ! ( is_scalar( $now ) && (string) $now === (string) $value ) ) {
			return sprintf(
				/* translators: 1: setting name, 2: the value that turns it on, 3: value sent. */
				__( '"%1$s" is a switch: send "%2$s" to turn it on and "" to turn it off, not "%3$s"', 'gripmcp' ),
				$key,
				self::switch_on( $control ),
				(string) $value
			);
		}

		if ( 'color' === $type && '' !== $value && ! self::is_css_color( $value ) ) {
			return sprintf(
				/* translators: 1: setting name, 2: value sent. */
				__( '"%1$s" is a colour, and "%2$s" is not one: use a hex value such as "#1B1B2F", rgb() or hsl() with numbers, or a colour name such as "white"', 'gripmcp' ),
				$key,
				is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value
			);
		}

		if ( ( 'select' === $type || 'choose' === $type ) && '' !== (string) $value ) {
			$options = self::options( $control );

			if ( ! empty( $options ) && ! in_array( (string) $value, $options, true ) ) {
				return self::option_problem( $key, (string) $value, $options );
			}
		}

		// A family Elementor doesn't offer is stored and never loaded: the
		// text keeps the theme's font, as if nothing had changed. A page
		// copied whole keeps the fonts it names, as it keeps its links.
		if ( 'font' === $type && '' !== (string) $value && ! self::$whole_document ) {
			$fonts = self::font_families();

			if ( ! empty( $fonts ) && ! in_array( (string) $value, $fonts, true ) ) {
				return self::font_problem( $key, (string) $value, $fonts );
			}
		}

		return '';
	}

	/**
	 * The font families Elementor offers: its system fonts, Google Fonts and
	 * any a plugin adds (Elementor Pro's custom fonts, Adobe Fonts), or none
	 * when its list can't be read, so nothing is refused on a guess.
	 *
	 * @return array<int, string>
	 */
	private static function font_families(): array {
		if ( ! class_exists( '\Elementor\Fonts' ) || ! is_callable( array( '\Elementor\Fonts', 'get_fonts' ) ) ) {
			return array();
		}

		try {
			$fonts = \Elementor\Fonts::get_fonts();
		} catch ( \Throwable $e ) {
			return array();
		}

		return is_array( $fonts ) ? array_map( 'strval', array_keys( $fonts ) ) : array();
	}

	/**
	 * The refusal for a font family Elementor doesn't offer, with the one
	 * meant when only the case differs, or the closest names.
	 *
	 * @param string             $key   Setting name.
	 * @param string             $value Value sent.
	 * @param array<int, string> $fonts The families Elementor offers.
	 */
	private static function font_problem( string $key, string $value, array $fonts ): string {
		foreach ( $fonts as $font ) {
			if ( 0 === strcasecmp( $font, $value ) ) {
				return sprintf(
					/* translators: 1: setting name, 2: value sent, 3: the value meant. */
					__( '"%1$s" cannot be "%2$s" (did you mean "%3$s"?)', 'gripmcp' ),
					$key,
					$value,
					$font
				);
			}
		}

		$asked = strtolower( $value );
		$close = array();

		foreach ( $fonts as $font ) {
			$name     = strtolower( $font );
			$distance = strlen( $asked ) <= 255 ? levenshtein( $name, $asked ) : -1;

			if ( ( $distance >= 0 && $distance <= 2 ) || ( strlen( $asked ) >= 4 && ( false !== strpos( $name, $asked ) || false !== strpos( $asked, $name ) ) ) ) {
				$close[] = $font;
			}
		}

		return empty( $close )
			? sprintf(
				/* translators: 1: setting name, 2: value sent. */
				__( '"%1$s" cannot be "%2$s": Elementor has no font of that name. It offers its system fonts, Google Fonts and the fonts added under Elementor → Custom Fonts', 'gripmcp' ),
				$key,
				$value
			)
			: sprintf(
				/* translators: 1: setting name, 2: value sent, 3: list of similar font names. */
				__( '"%1$s" cannot be "%2$s": Elementor has no font of that name. Close matches: %3$s', 'gripmcp' ),
				$key,
				$value,
				self::quoted( $close )
			);
	}

	/**
	 * What is wrong with a value for a control that holds a list, or ''.
	 * Each item's settings are checked against the list's own controls, and
	 * so are their names: a misspelt one would be stored beside the real
	 * setting and change nothing. A name the list's items already have is
	 * allowed, so an item sent back as wp_elementor_get showed it passes.
	 *
	 * @param string               $key     Setting name.
	 * @param string               $type    Control type.
	 * @param array<string, mixed> $control Control.
	 * @param mixed                $value   Value sent.
	 * @param int                  $depth   Current depth.
	 * @param mixed                $now     The list stored now, if any.
	 */
	private static function list_problem( string $key, string $type, array $control, $value, int $depth, $now = null ): string {
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return 'gallery' === $type
				/* translators: %s: setting name. */
				? sprintf( __( '"%s" is a list of images such as [{"id": 123, "url": "https://example.com/wp-content/uploads/photo.jpg"}]', 'gripmcp' ), $key )
				/* translators: %s: setting name. */
				: sprintf( __( '"%s" is a list: send its items as [{...}, {...}], each with the "_id" it has on the page', 'gripmcp' ), $key );
		}

		$fields = 'gallery' === $type || $depth > 1 ? array() : self::fields( $control );

		// The names an item may have: its fields, Elementor's own keys, and
		// any name an item of this list has now.
		$names = array_merge( array_map( 'strval', array_keys( $fields ) ), self::ITEM_KEYS );
		foreach ( is_array( $now ) ? $now : array() as $stored ) {
			if ( is_array( $stored ) ) {
				$names = array_merge( $names, array_map( 'strval', array_keys( $stored ) ) );
			}
		}
		$names = array_flip( $names );

		foreach ( array_values( $value ) as $index => $item ) {
			if ( ! is_array( $item ) || ( array() !== $item && self::is_list( $item ) ) ) {
				return sprintf(
					/* translators: 1: setting name, 2: item number, from 1. */
					__( 'item %2$d of "%1$s" is not an object of settings', 'gripmcp' ),
					$key,
					$index + 1
				);
			}

			if ( empty( $fields ) ) {
				continue;
			}

			foreach ( array_keys( $item ) as $name ) {
				$name = (string) $name;

				if ( self::$whole_document || isset( $names[ $name ] ) ) {
					continue;
				}

				$close = self::closest( $name, array_map( 'strval', array_keys( $fields ) ) );

				return '' === $close
					? sprintf(
						/* translators: 1: setting name, 2: item number, from 1, 3: name sent, 4: the names an item has. */
						__( 'item %2$d of "%1$s" has no setting named "%3$s" (an item has: %4$s)', 'gripmcp' ),
						$key,
						$index + 1,
						$name,
						implode( ', ', array_slice( array_map( 'strval', array_keys( $fields ) ), 0, self::MAX_OPTIONS ) )
					)
					: sprintf(
						/* translators: 1: setting name, 2: item number, from 1, 3: name sent, 4: the nearest real name. */
						__( 'item %2$d of "%1$s" has no setting named "%3$s" (did you mean "%4$s"?)', 'gripmcp' ),
						$key,
						$index + 1,
						$name,
						$close
					);
			}

			$inner = self::problems( $fields, $item, null, $depth + 1 );

			if ( ! empty( $inner ) ) {
				return sprintf(
					/* translators: 1: setting name, 2: item number, from 1, 3: what is wrong. */
					__( 'in item %2$d of "%1$s", %3$s', 'gripmcp' ),
					$key,
					$index + 1,
					$inner[0]
				);
			}
		}

		return '';
	}

	/**
	 * The refusal for a choice a setting does not offer: a select or choose
	 * control, or an Elementor 4 setting with fixed choices.
	 *
	 * @param string             $key     Setting name.
	 * @param string             $value   Value sent.
	 * @param array<int, string> $options The values it offers.
	 */
	public static function option_problem( string $key, string $value, array $options ): string {
		foreach ( $options as $option ) {
			if ( 0 === strcasecmp( $option, $value ) ) {
				return sprintf(
					/* translators: 1: setting name, 2: value sent, 3: the value meant. */
					__( '"%1$s" cannot be "%2$s" (did you mean "%3$s"?)', 'gripmcp' ),
					$key,
					$value,
					$option
				);
			}
		}

		return sprintf(
			/* translators: 1: setting name, 2: value sent, 3: list of the values it takes. */
			__( '"%1$s" cannot be "%2$s": use one of %3$s', 'gripmcp' ),
			$key,
			$value,
			self::quoted( $options )
		);
	}

	/**
	 * Values quoted and listed for a message, the first few of a long list
	 * and then "…".
	 *
	 * @param array<int, string> $values Values.
	 */
	public static function quoted( array $values ): string {
		$shown = array();
		foreach ( array_slice( $values, 0, self::MAX_OPTIONS ) as $value ) {
			$shown[] = '"' . $value . '"';
		}

		if ( count( $values ) > count( $shown ) ) {
			$shown[] = '…';
		}

		return implode( ', ', $shown );
	}

	/**
	 * The values a select or choose control offers, '' (its default) left
	 * out. Grouped options count too.
	 *
	 * @param array<string, mixed> $control Control.
	 * @return array<int, string>
	 */
	private static function options( array $control ): array {
		$options = isset( $control['options'] ) && is_array( $control['options'] ) ? $control['options'] : array();

		if ( empty( $options ) && isset( $control['groups'] ) && is_array( $control['groups'] ) ) {
			foreach ( $control['groups'] as $group ) {
				if ( is_array( $group ) && isset( $group['options'] ) && is_array( $group['options'] ) ) {
					$options += $group['options'];
				}
			}
		}

		$out = array();
		foreach ( array_keys( $options ) as $option ) {
			if ( '' !== (string) $option ) {
				$out[] = (string) $option;
			}
		}

		return $out;
	}

	/**
	 * An example of a plain value for a control, for a message.
	 *
	 * @param string               $type    Control type.
	 * @param array<string, mixed> $control Control.
	 */
	private static function scalar_example( string $type, array $control ): string {
		if ( 'select' === $type || 'choose' === $type ) {
			$options = self::options( $control );

			if ( ! empty( $options ) ) {
				return '"' . $options[0] . '"';
			}
		}

		if ( 'color' === $type ) {
			return '"#1B1B2F"';
		}

		if ( 'switcher' === $type ) {
			return '"' . self::switch_on( $control ) . '"';
		}

		return 'number' === $type ? '24' : '"text"';
	}

	/**
	 * An example of an object for a control, for a message. A size sent as
	 * a number or as text ("24px") is shown back in the shape it takes.
	 *
	 * @param string               $type    Control type.
	 * @param array<string, mixed> $control Control.
	 * @param mixed                $value   Value sent.
	 */
	private static function example( string $type, array $control, $value ): string {
		$example = self::OBJECTS[ $type ];

		if ( ! in_array( $type, array( 'slider', 'dimensions', 'gaps' ), true ) ) {
			return $example;
		}

		$unit = self::unit( $control );

		if ( 'slider' === $type && ( is_int( $value ) || is_float( $value ) || is_string( $value ) ) && 1 === preg_match( '/^\s*(-?\d*\.?\d+)\s*([a-z%]*)\s*$/i', (string) $value, $match ) ) {
			return sprintf( '{"unit": "%1$s", "size": %2$s}', '' !== $match[2] ? strtolower( $match[2] ) : $unit, (string) ( 0 + $match[1] ) );
		}

		return str_replace( '"unit": "px"', '"unit": "' . $unit . '"', $example );
	}

	/**
	 * The unit a size control uses by default.
	 *
	 * @param array<string, mixed> $control Control.
	 */
	private static function unit( array $control ): string {
		if ( isset( $control['default']['unit'] ) && is_string( $control['default']['unit'] ) && '' !== $control['default']['unit'] ) {
			return $control['default']['unit'];
		}

		if ( isset( $control['size_units'] ) && is_array( $control['size_units'] ) ) {
			foreach ( $control['size_units'] as $key => $unit ) {
				if ( is_string( $unit ) && '' !== $unit ) {
					return $unit;
				}

				if ( is_string( $key ) && '' !== $key ) {
					return $key;
				}
			}
		}

		return 'px';
	}

	/**
	 * The value that turns a switch on.
	 *
	 * @param array<string, mixed> $control Control.
	 */
	private static function switch_on( array $control ): string {
		return isset( $control['return_value'] ) && is_scalar( $control['return_value'] ) && '' !== (string) $control['return_value'] ? (string) $control['return_value'] : 'yes';
	}

	/**
	 * Whether a value is the same as the one already there.
	 *
	 * @param string                    $key     Setting name.
	 * @param array<string, mixed>      $values  Values sent.
	 * @param array<string, mixed>|null $current Values now.
	 */
	private static function unchanged( string $key, array $values, ?array $current ): bool {
		return null !== $current && array_key_exists( $key, $current ) && wp_json_encode( $values[ $key ] ) === wp_json_encode( $current[ $key ] );
	}

	/**
	 * Whether an array is a list rather than an object. An empty one is both.
	 *
	 * @param array<int|string, mixed> $value Value.
	 */
	private static function is_list( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Every element of a document by id.
	 *
	 * @param array<int|string, mixed>            $elements Element list.
	 * @param array<string, array<string, mixed>> $index    Elements by id, by reference.
	 * @param int                                 $depth    Current depth.
	 */
	private static function index( array $elements, array &$index, int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( isset( $element['id'] ) && is_scalar( $element['id'] ) ) {
				$index[ (string) $element['id'] ] = $element;
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::index( $element['elements'], $index, $depth + 1 );
			}
		}
	}

	/**
	 * The first element in a list, or inside one, given a value its control
	 * does not take: where it is, which element, and what is wrong.
	 *
	 * @param array<int|string, mixed>            $elements Element list.
	 * @param array<string, array<string, mixed>> $index    The current document's elements by id.
	 * @param string                              $where    Position of the list's holder, '' at the top.
	 * @param int                                 $depth    Current depth.
	 */
	private static function elements_problem( array $elements, array $index, string $where, int $depth ): ?string {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}

		foreach ( array_values( $elements ) as $position => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$at = '' === $where
				/* translators: %d: position in the list, from 0. */
				? sprintf( __( 'element [%d]', 'gripmcp' ), $position )
				: $where . '[' . $position . ']';

			$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
			$id       = isset( $element['id'] ) && is_scalar( $element['id'] ) ? (string) $element['id'] : '';
			$before   = '' !== $id && isset( $index[ $id ]['settings'] ) && is_array( $index[ $id ]['settings'] ) ? $index[ $id ]['settings'] : null;
			$problems = self::element_problems( $element, $settings, $before );

			if ( ! empty( $problems ) ) {
				return sprintf( '%1$s, %2$s: %3$s', $at, Elementor_Support::label( $element ), self::listing( $problems, 3 ) );
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$deeper = self::elements_problem( $element['elements'], $index, $at, $depth + 1 );

				if ( null !== $deeper ) {
					return $deeper;
				}
			}
		}

		return null;
	}
}
