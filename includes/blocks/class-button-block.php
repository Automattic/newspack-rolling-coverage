<?php
/**
 * What the plugin's button blocks share on the server.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

defined( 'ABSPATH' ) || exit;

/**
 * The Follow Coverage, Check for Updates and Load More blocks are single
 * blocks that save only their attributes. Before core renders one, expand()
 * gives it the core Buttons and Button blocks its attributes describe, so
 * the button takes everything core and the theme do for a core Button: styles,
 * layout, width, block styles, bindings and dark colors.
 *
 * Content saved while the blocks held those core blocks themselves renders
 * from them, as it was saved. The editor turns it into the attributes when it
 * loads it (`src/blocks/shared/button-block-migration.ts`).
 */
class Button_Block {

	/**
	 * The attributes that style the button. The others, such as the chosen
	 * coverage or one another plugin adds, stay with the block.
	 */
	const BUTTON_ATTRIBUTES = [
		'anchor',
		'backgroundColor',
		'borderColor',
		'className',
		'fontFamily',
		'fontSize',
		'gradient',
		'newspackDark',
		'style',
		'textColor',
	];

	/**
	 * Initialize hooks. Runs before core's own filters, which read the
	 * attributes expand() hands to the inner blocks.
	 */
	public static function init(): void {
		add_filter( 'render_block_data', [ __CLASS__, 'expand' ], 5 );

		foreach ( [ Coverage_Follow_Block::BLOCK_NAME, Check_Updates_Block::BLOCK_NAME, Load_More_Block::BLOCK_NAME ] as $block_name ) {
			add_filter( 'block_bindings_supported_attributes_' . $block_name, [ __CLASS__, 'add_bindable_text' ] );
		}
	}

	/**
	 * Lets the editor bind the button's text, or override it where a synced
	 * pattern is used. On the site expand() moves the binding to the core
	 * Button, so it applies once.
	 *
	 * @param array $attributes Attributes that take bindings.
	 * @return array
	 */
	public static function add_bindable_text( $attributes ) {
		return array_values( array_unique( array_merge( (array) $attributes, [ 'text' ] ) ) );
	}

	/**
	 * Gives a button block that saves only its attributes its core blocks.
	 *
	 * Untyped: the filter runs for every block, and another callback may
	 * hand it something that isn't a block.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return array
	 */
	public static function expand( $parsed_block ) {
		$label = is_array( $parsed_block ) ? self::default_label( (string) ( $parsed_block['blockName'] ?? '' ) ) : null;

		if ( null === $label || ! empty( $parsed_block['innerBlocks'] ) || '' !== trim( (string) ( $parsed_block['innerHTML'] ?? '' ) ) ) {
			return $parsed_block;
		}

		$attributes = is_array( $parsed_block['attrs'] ?? null ) ? $parsed_block['attrs'] : [];
		$buttons    = self::core_buttons( $attributes, self::core_button( (string) $parsed_block['blockName'], $attributes, $label ) );

		$layout = self::styles_at( self::array_value( $attributes, 'style' ), [ 'layout' ] );

		unset( $attributes['text'], $attributes['layout'], $attributes['buttonsAttributes'], $attributes['buttonAttributes'] );

		if ( is_array( $attributes['metadata'] ?? null ) ) {
			unset( $attributes['metadata']['bindings'] );
		}

		$attributes = array_diff_key( $attributes, array_flip( self::BUTTON_ATTRIBUTES ) );

		// The block's size and place in a Row, Stack or Grid belong to the block itself.
		if ( $layout ) {
			$attributes['style'] = $layout;
		}

		$parsed_block['attrs']        = $attributes;
		$parsed_block['innerBlocks']  = [ $buttons ];
		$parsed_block['innerHTML']    = "\n\n";
		$parsed_block['innerContent'] = [ "\n", null, "\n" ];

		return $parsed_block;
	}

	/**
	 * The text of a button nobody has reworded.
	 *
	 * @param string $block_name Block name.
	 * @return string|null Null for a block that isn't one of the button blocks.
	 */
	private static function default_label( string $block_name ): ?string {
		switch ( $block_name ) {
			case Coverage_Follow_Block::BLOCK_NAME:
				return __( 'Get alerts', 'newspack-rolling-coverage' );
			case Check_Updates_Block::BLOCK_NAME:
				return __( 'Check for updates', 'newspack-rolling-coverage' );
			case Load_More_Block::BLOCK_NAME:
				/* translators: Button that loads older entries at the end of a liveblog's feed. */
				return __( 'Load more', 'newspack-rolling-coverage' );
		}

		return null;
	}

	/**
	 * The core Buttons block: the block's justification and margin, and
	 * whatever else was set on the Buttons block it used to hold.
	 *
	 * @param array $attributes The block's attributes.
	 * @param array $button     Parsed core Button block.
	 * @return array Parsed block.
	 */
	private static function core_buttons( array $attributes, array $button ): array {
		$buttons = self::array_value( $attributes, 'buttonsAttributes' );
		$style   = array_replace_recursive( self::array_value( $buttons, 'style' ), self::styles_at( self::array_value( $attributes, 'style' ), [ 'spacing', 'margin' ] ) );

		if ( $style ) {
			$buttons['style'] = $style;
		}

		if ( self::array_value( $attributes, 'layout' ) ) {
			$buttons['layout'] = $attributes['layout'];
		}

		$open = "\n" . self::open_tag(
			'div',
			[
				'class' => array_merge(
					[ 'wp-block-buttons', '' !== self::string_value( $buttons, 'align' ) ? 'align' . $buttons['align'] : '', self::string_value( $buttons, 'className' ) ],
					self::has_font_size( $buttons ) ? [ 'has-custom-font-size' ] : [],
					self::style_classes( $buttons )
				),
				'id'    => $buttons['anchor'] ?? '',
				'style' => self::inline_styles( $style, [ 'border', 'color', 'dimensions', 'shadow', 'spacing', 'typography' ] ),
			]
		);

		return [
			'blockName'    => 'core/buttons',
			'attrs'        => $buttons,
			'innerBlocks'  => [ $button ],
			'innerHTML'    => $open . "</div>\n",
			'innerContent' => [ $open, null, "</div>\n" ],
		];
	}

	/**
	 * The core Button block, with the markup core saves for it.
	 *
	 * @param string $block_name Name of the block holding it.
	 * @param array  $attributes The block's attributes.
	 * @param string $label      The button's text when it has none of its own.
	 * @return array Parsed block.
	 */
	private static function core_button( string $block_name, array $attributes, string $label ): array {
		$extra  = self::array_value( $attributes, 'buttonAttributes' );
		$button = array_merge(
			$extra,
			array_intersect_key( $attributes, array_flip( self::BUTTON_ATTRIBUTES ) ),
			[ 'tagName' => 'button' ]
		);
		$style  = array_replace_recursive( self::array_value( $extra, 'style' ), self::own_styles( self::array_value( $attributes, 'style' ) ) );

		$button['style'] = $style;

		if ( ! $style ) {
			unset( $button['style'] );
		}

		$metadata = self::array_value( $attributes, 'metadata' );
		$bindings = self::array_value( $metadata, 'bindings' );

		if ( Coverage_Follow_Block::BLOCK_NAME === $block_name ) {
			$bindings['url'] = [
				'source' => Entry_Bindings::SOURCE_NAME,
				'args'   => [ 'key' => 'followTag' ],
			];
		}

		if ( $bindings ) {
			// Pattern overrides find a page's text by the button's name.
			$button['metadata'] = array_merge( array_intersect_key( $metadata, [ 'name' => true ] ), [ 'bindings' => $bindings ] );
		}

		$typography   = self::array_value( $style, 'typography' );
		$writing_mode = $typography['writingMode'] ?? null;

		if ( null !== $writing_mode ) {
			unset( $style['typography']['writingMode'] );
		}

		$html = "\n"
			. self::open_tag(
				'div',
				[
					'id'    => $button['anchor'] ?? '',
					'style' => self::inline_styles( [ 'typography' => [ 'writingMode' => $writing_mode ] ], [ 'typography' ] ),
					'class' => [ 'wp-block-button', self::string_value( $button, 'className' ) ],
				]
			)
			. self::open_tag(
				'button',
				[
					'type'  => 'button',
					'class' => array_merge(
						[ 'wp-block-button__link' ],
						self::style_classes( $button ),
						0 === ( self::array_value( $style, 'border' )['radius'] ?? null ) ? [ 'no-border-radius' ] : [],
						self::has_font_size( $button ) ? [ 'has-custom-font-size' ] : [],
						[ 'wp-element-button' ]
					),
					'title' => $button['title'] ?? '',
					'style' => self::inline_styles( $style, [ 'border', 'color', 'spacing', 'shadow', 'typography' ] ),
				]
			)
			. self::sanitize_text( is_string( $attributes['text'] ?? null ) ? $attributes['text'] : $label )
			. "</button></div>\n";

		return [
			'blockName'    => 'core/button',
			'attrs'        => $button,
			'innerBlocks'  => [],
			'innerHTML'    => $html,
			'innerContent' => [ $html ],
		];
	}

	/**
	 * The classes core saves for a block's colors, border color, fonts and
	 * text alignment.
	 *
	 * @param array $attributes Block attributes.
	 * @return string[]
	 */
	private static function style_classes( array $attributes ): array {
		$style    = self::array_value( $attributes, 'style' );
		$preset   = static fn( string $attribute, string $suffix ) => ! empty( $attributes[ $attribute ] ) && is_string( $attributes[ $attribute ] )
			? 'has-' . _wp_to_kebab_case( $attributes[ $attribute ] ) . $suffix
			: '';
		$gradient = $preset( 'gradient', '-gradient-background' );
		$fill     = $preset( 'backgroundColor', '-background-color' );
		$text     = $preset( 'textColor', '-color' );
		$border   = $preset( 'borderColor', '-border-color' );
		$align    = self::array_value( $style, 'typography' )['textAlign'] ?? '';
		$color    = self::array_value( $style, 'color' );

		return [
			$text,
			$gradient,
			'' === $gradient && empty( $color['gradient'] ) ? $fill : '',
			'' !== $text || ! empty( $color['text'] ) ? 'has-text-color' : '',
			'' !== $fill || '' !== $gradient || ! empty( $color['background'] ) || ! empty( $color['gradient'] ) ? 'has-background' : '',
			! empty( _wp_array_get( $style, [ 'elements', 'link', 'color' ] ) ) ? 'has-link-color' : '',
			'' !== $border || ! empty( self::array_value( $style, 'border' )['color'] ) ? 'has-border-color' : '',
			$border,
			$preset( 'fontFamily', '-font-family' ),
			is_string( $align ) && '' !== $align ? 'has-text-align-' . $align : '',
			$preset( 'fontSize', '-font-size' ),
		];
	}

	/**
	 * The inline styles core saves for a block's `style` attribute.
	 *
	 * @param array    $style  The `style` attribute.
	 * @param string[] $groups The style groups to include, in the order core saves them.
	 * @return string
	 */
	private static function inline_styles( array $style, array $groups ): string {
		// Core saves nothing for a radius without a unit, and a class for zero.
		if ( is_array( $style['border'] ?? null ) && ! is_string( $style['border']['radius'] ?? '' ) && ! is_array( $style['border']['radius'] ) ) {
			unset( $style['border']['radius'] );
		}

		$css = [];

		foreach ( $groups as $group ) {
			if ( ! empty( $style[ $group ] ) && ( is_array( $style[ $group ] ) || 'shadow' === $group ) ) {
				$css[] = rtrim( (string) ( wp_style_engine_get_styles( [ $group => $style[ $group ] ] )['css'] ?? '' ), ';' );
			}
		}

		return implode( ';', array_filter( $css ) );
	}

	/**
	 * Whether a block sets a font size.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	private static function has_font_size( array $attributes ): bool {
		return ! empty( $attributes['fontSize'] ) || ! empty( _wp_array_get( $attributes, [ 'style', 'typography', 'fontSize' ] ) );
	}

	/**
	 * One setting of a `style` attribute, on every screen size.
	 *
	 * @param array    $style The `style` attribute.
	 * @param string[] $path  Where the setting is, such as `spacing`, `margin`.
	 * @return array A `style` attribute with that setting alone, empty without it.
	 */
	private static function styles_at( array $style, array $path ): array {
		$value = _wp_array_get( $style, $path );
		$found = [];

		if ( null !== $value ) {
			_wp_array_set( $found, $path, $value );
		}

		foreach ( $style as $key => $screen ) {
			if ( is_array( $screen ) && 0 === strpos( (string) $key, '@' ) ) {
				$found += array_filter( [ $key => self::styles_at( $screen, $path ) ] );
			}
		}

		return $found;
	}

	/**
	 * A `style` attribute without what the button's container takes: the
	 * margins, and the size and place in a parent layout.
	 *
	 * @param array $style The `style` attribute.
	 * @return array
	 */
	private static function own_styles( array $style ): array {
		unset( $style['layout'] );

		if ( is_array( $style['spacing'] ?? null ) ) {
			unset( $style['spacing']['margin'] );
		}

		foreach ( $style as $key => $value ) {
			if ( is_array( $value ) && 0 === strpos( (string) $key, '@' ) ) {
				$style[ $key ] = self::own_styles( $value );
			}
		}

		return array_filter( $style, static fn( $value ) => [] !== $value );
	}

	/**
	 * The button's text with the markup post content allows, plus the
	 * translucent highlight colors the editor writes and simple inline SVG
	 * icons.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function sanitize_text( string $text ): string {
		$allow_colors = static fn( $allowed, $css ) => $allowed || 1 === preg_match( '/^(?:background-)?color:\s*(?:rgb|hsl)a?\([\d\s.,%\/]+(?:deg)?[\d\s.,%\/]*\)$/i', (string) $css );

		add_filter( 'safecss_filter_attr_allow_css', $allow_colors, 10, 2 );
		$text = wp_kses( $text, array_merge( wp_kses_allowed_html( 'post' ), self::svg_tags() ) );
		remove_filter( 'safecss_filter_attr_allow_css', $allow_colors, 10 );

		return $text;
	}

	/**
	 * The SVG a label can hold: shapes, their size and their paint. Nothing
	 * that runs, or that points outside the element.
	 *
	 * @return array Allowed attributes by tag, as wp_kses() takes them.
	 */
	private static function svg_tags(): array {
		$value  = [ 'value_callback' => static fn( $value ) => 1 !== preg_match( '/url\s*\(|[\\\\:&]/i', (string) $value ) ];
		$common = array_fill_keys( [ 'class', 'fill', 'fill-rule', 'fill-opacity', 'clip-rule', 'opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-opacity', 'transform' ], $value );
		$shapes = [
			'circle'   => [ 'cx', 'cy', 'r' ],
			'ellipse'  => [ 'cx', 'cy', 'rx', 'ry' ],
			'g'        => [],
			'line'     => [ 'x1', 'x2', 'y1', 'y2' ],
			'path'     => [ 'd' ],
			'polygon'  => [ 'points' ],
			'polyline' => [ 'points' ],
			'rect'     => [ 'x', 'y', 'width', 'height', 'rx', 'ry' ],
			'svg'      => [ 'width', 'height', 'viewbox', 'preserveaspectratio', 'role', 'focusable' ],
		];
		$tags   = array_map( static fn( $attributes ) => array_merge( $common, array_fill_keys( $attributes, $value ) ), $shapes );

		$tags['svg']['aria-hidden'] = true;
		$tags['svg']['aria-label']  = true;
		$tags['svg']['xmlns'] = [ 'values' => [ 'http://www.w3.org/2000/svg' ] ];

		return $tags;
	}

	/**
	 * An array held in another, or an empty one.
	 *
	 * @param array  $values The array.
	 * @param string $key    The key.
	 * @return array
	 */
	private static function array_value( array $values, string $key ): array {
		return is_array( $values[ $key ] ?? null ) ? $values[ $key ] : [];
	}

	/**
	 * A string held in an array, or an empty one.
	 *
	 * @param array  $values The array.
	 * @param string $key    The key.
	 * @return string
	 */
	private static function string_value( array $values, string $key ): string {
		return is_string( $values[ $key ] ?? null ) ? $values[ $key ] : '';
	}

	/**
	 * An element's opening tag, without its empty attributes.
	 *
	 * @param string $tag        Tag name.
	 * @param array  $attributes Attribute values by name; a list of classes for `class`.
	 * @return string
	 */
	private static function open_tag( string $tag, array $attributes ): string {
		$html = '<' . $tag;

		foreach ( $attributes as $name => $value ) {
			$value = is_array( $value ) ? implode( ' ', array_filter( $value ) ) : $value;

			if ( is_string( $value ) && '' !== $value ) {
				$html .= sprintf( ' %s="%s"', $name, esc_attr( $value ) );
			}
		}

		return $html . '>';
	}
}
