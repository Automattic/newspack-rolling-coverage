<?php
/**
 * The built-in layouts as this version of the plugin ships them.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a built-in layout from `includes/blocks/layouts/`, where
 * `npm run build:layouts` writes the editor's templates, and fills in what
 * the editor takes from the site: its translations, its name for entries,
 * its time format, and the theme's muted color and font sizes.
 *
 * `tests/js/layout-tokens.test.ts` checks that filling the tokens in as
 * fill_in() does gives the layout the editor builds on the same site.
 */
class Layout_Templates {

	/**
	 * A token in a template: its name, then what follows a colon, if anything.
	 */
	const TOKEN = '/\{\{([a-z_0-9]+)(?::([^}]*))?\}\}/';

	/**
	 * An attribute value that is one token and nothing else.
	 */
	const WHOLE_TOKEN = '/^\{\{([a-z_0-9]+)(?::([^}]*))?\}\}$/';

	/**
	 * The muted text colors, the block theme's then the classic theme's,
	 * mirroring MUTED_TEXT_COLORS in `src/blocks/shared/muted-color.ts`.
	 */
	const MUTED_TEXT_COLORS = [ 'contrast-3', 'medium-gray' ];

	/**
	 * Parsed templates by slug, before they are filled in.
	 *
	 * @var array<string, array[]>
	 */
	private static $parsed = [];

	/**
	 * A built-in layout's inner blocks, filled in for this site, with the
	 * author blocks the site renders, as the editor builds the layout:
	 * Newspack's while Rolling_Coverage_Block::uses_newspack_author_blocks()
	 * says so, and core's otherwise
	 * (Rolling_Coverage_Block::with_site_author_blocks()). The source
	 * templates keep core's blocks so Rolling Coverage works alone.
	 *
	 * @param string $slug Built-in layout slug.
	 * @return array[]|null Parsed blocks, or null for a slug without a template.
	 */
	public static function get_blocks( string $slug ): ?array {
		if ( ! in_array( $slug, Layout::BUILT_IN_SLUGS, true ) ) {
			return null;
		}

		if ( ! isset( self::$parsed[ $slug ] ) ) {
			$file = __DIR__ . '/layouts/' . $slug . '.html';

			if ( ! is_readable( $file ) ) {
				return null;
			}

			self::$parsed[ $slug ] = array_values(
				array_filter(
					parse_blocks( (string) file_get_contents( $file ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A template shipped with the plugin.
					static fn( $block ) => ! empty( $block['blockName'] )
				)
			);
		}

		return Rolling_Coverage_Block::with_site_author_blocks( self::fill_in( self::$parsed[ $slug ], self::site_values() ) );
	}

	/**
	 * A built-in layout as its pattern holds it: one Rolling Coverage block
	 * around the layout's inner blocks, as the editor creates it.
	 *
	 * @param string $slug Built-in layout slug.
	 * @return string|null Block markup, or null for a slug without a template.
	 */
	public static function get_pattern_content( string $slug ): ?string {
		$blocks = self::get_blocks( $slug );

		if ( null === $blocks ) {
			return null;
		}

		return serialize_block(
			[
				'blockName'    => Rolling_Coverage_Block::BLOCK_NAME,
				'attrs'        => [],
				'innerBlocks'  => $blocks,
				'innerHTML'    => '',
				'innerContent' => array_fill( 0, count( $blocks ), null ),
			]
		);
	}

	/**
	 * The text a link to the coverage page starts with, in the site's own
	 * plural for entries when it sets one.
	 *
	 * @return string
	 */
	public static function all_updates_text(): string {
		$plural = Entry_Name::word( 2 );

		return '' === $plural
			? __( 'See all entries', 'newspack-rolling-coverage' )
			/* translators: %s: the site's name for several liveblog entries, as it reads mid-sentence, e.g. "updates". */
			: sprintf( __( 'See all %s', 'newspack-rolling-coverage' ), $plural );
	}

	/**
	 * What the tokens stand for on this site, translations included.
	 *
	 * @return array{time_format: string, date_format: string, muted_color: ?string, font_sizes: string[], all_updates: string, strings: array<string, string>}
	 */
	private static function site_values(): array {
		$palette = wp_get_global_settings( [ 'color', 'palette' ] );
		$colors  = [];

		foreach ( is_array( $palette ) ? $palette : [] as $origin ) {
			foreach ( is_array( $origin ) ? $origin : [] as $color ) {
				$colors[] = $color['slug'] ?? '';
			}
		}

		$muted       = array_values( array_intersect( self::MUTED_TEXT_COLORS, $colors ) );
		$font_sizes  = wp_get_global_settings( [ 'typography', 'fontSizes' ] );
		$time_format = (string) get_option( 'time_format' );
		$date_format = (string) get_option( 'date_format' );

		return [
			'time_format' => '' !== $time_format ? $time_format : 'g:i a',
			'date_format' => '' !== $date_format ? $date_format : 'F j, Y',
			'muted_color' => $muted[0] ?? null,
			'font_sizes'  => array_column( $font_sizes['theme'] ?? [], 'slug' ),
			'all_updates' => self::all_updates_text(),
			'strings'     => self::strings(),
		];
	}

	/**
	 * The words built-in layouts name in `{{i18n:...}}` tokens, translated.
	 *
	 * Each string is written out so translation tools find it. The editor's
	 * script translates the same strings, and `tests/test-layout-templates.php`
	 * fails when a layout names one that is missing here.
	 *
	 * @return array<string, string> Translations keyed by the template's words.
	 */
	public static function strings(): array {
		return [
			'Arrow'             => __( 'Arrow', 'newspack-rolling-coverage' ),
			'Author'            => __( 'Author', 'newspack-rolling-coverage' ),
			'Author + Date'     => __( 'Author + Date', 'newspack-rolling-coverage' ),
			'Avatar'            => __( 'Avatar', 'newspack-rolling-coverage' ),
			'Bar'               => __( 'Bar', 'newspack-rolling-coverage' ),
			'Body'              => __( 'Body', 'newspack-rolling-coverage' ),
			'Byline'            => __( 'Byline', 'newspack-rolling-coverage' ),
			'Card'              => __( 'Card', 'newspack-rolling-coverage' ),
			'Dates'             => __( 'Dates', 'newspack-rolling-coverage' ),
			'Details'           => __( 'Details', 'newspack-rolling-coverage' ),
			'Entry'             => __( 'Entry', 'newspack-rolling-coverage' ),
			'Feed'              => __( 'Feed', 'newspack-rolling-coverage' ),
			'Footer'            => __( 'Footer', 'newspack-rolling-coverage' ),
			'Full Story Entry'  => __( 'Full Story Entry', 'newspack-rolling-coverage' ),
			'Full Story Label'  => __( 'Full Story Label', 'newspack-rolling-coverage' ),
			'Full story'        => __( 'Full story', 'newspack-rolling-coverage' ),
			'Header'            => __( 'Header', 'newspack-rolling-coverage' ),
			'Image'             => __( 'Image', 'newspack-rolling-coverage' ),
			'Label Row'         => __( 'Label Row', 'newspack-rolling-coverage' ),
			'Links'             => __( 'Links', 'newspack-rolling-coverage' ),
			'Live coverage'     => __( 'Live coverage', 'newspack-rolling-coverage' ),
			'Liveblog Name'     => __( 'Liveblog Name', 'newspack-rolling-coverage' ),
			'Load More'         => __( 'Load More', 'newspack-rolling-coverage' ),
			'Load more'         => __( 'Load more', 'newspack-rolling-coverage' ),
			'Marks'             => __( 'Marks', 'newspack-rolling-coverage' ),
			'Meta'              => __( 'Meta', 'newspack-rolling-coverage' ),
			'Pinned'            => __( 'Pinned', 'newspack-rolling-coverage' ),
			'Pinned Entry'      => __( 'Pinned Entry', 'newspack-rolling-coverage' ),
			'Pinned Full Story' => __( 'Pinned Full Story', 'newspack-rolling-coverage' ),
			'Read More'         => __( 'Read More', 'newspack-rolling-coverage' ),
			'Read more'         => __( 'Read more', 'newspack-rolling-coverage' ),
			'Row'               => __( 'Row', 'newspack-rolling-coverage' ),
			'Share'             => __( 'Share', 'newspack-rolling-coverage' ),
			'Side'              => __( 'Side', 'newspack-rolling-coverage' ),
			'Summary'           => __( 'Summary', 'newspack-rolling-coverage' ),
			'Text'              => __( 'Text', 'newspack-rolling-coverage' ),
			'Time'              => __( 'Time', 'newspack-rolling-coverage' ),
			'Updated'           => __( 'Updated', 'newspack-rolling-coverage' ),
		];
	}

	/**
	 * A token's value, or null where the attribute holding it goes.
	 *
	 * @param string $name     Token name.
	 * @param string $argument What follows the token's colon.
	 * @param array  $site     The site's values, from site_values().
	 * @return string|null
	 */
	private static function token_value( string $name, string $argument, array $site ): ?string {
		switch ( $name ) {
			case 'i18n':
				// The template's words, which the editor's script translates too.
				return $site['strings'][ $argument ] ?? $argument;
			case 'all_updates':
			case 'time_format':
			case 'date_format':
			case 'muted_color':
				return $site[ $name ];
			case 'font_size':
				// The preferred size where the theme has it, else its fallback,
				// as themeFontSize() in `src/blocks/shared/theme-font-size.ts`.
				$sizes     = array_pad( explode( '|', $argument, 2 ), 2, '' );
				$preferred = $sizes[0];
				$fallback  = $sizes[1];

				return ! in_array( $preferred, $site['font_sizes'], true ) && in_array( $fallback, $site['font_sizes'], true ) ? $fallback : $preferred;
		}

		// A token this version can't fill stays as written, where tests and readers notice it.
		return '{{' . $name . ( '' === $argument ? '' : ':' . $argument ) . '}}';
	}

	/**
	 * The blocks with their tokens filled in: as they are in attributes,
	 * escaped in markup. An attribute that is only a token without a value,
	 * such as the muted color on a theme without one, is dropped.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param array   $site   The site's values, from site_values().
	 * @return array[]
	 */
	private static function fill_in( array $blocks, array $site ): array {
		$in_markup = static fn( $chunk ) => is_string( $chunk )
			? preg_replace_callback( self::TOKEN, static fn( $match ) => esc_html( (string) self::token_value( $match[1], $match[2] ?? '', $site ) ), $chunk )
			: $chunk;

		foreach ( $blocks as $index => $block ) {
			$blocks[ $index ]['attrs']        = self::fill_in_attributes( $block['attrs'] ?? [], $site );
			$blocks[ $index ]['innerHTML']    = $in_markup( $block['innerHTML'] ?? '' );
			$blocks[ $index ]['innerContent'] = array_map( $in_markup, $block['innerContent'] ?? [] );
			$blocks[ $index ]['innerBlocks']  = self::fill_in( $block['innerBlocks'] ?? [], $site );
		}

		return $blocks;
	}

	/**
	 * Block attributes with their tokens filled in.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $site       The site's values, from site_values().
	 * @return array
	 */
	private static function fill_in_attributes( array $attributes, array $site ): array {
		foreach ( $attributes as $key => $value ) {
			if ( is_array( $value ) ) {
				$attributes[ $key ] = self::fill_in_attributes( $value, $site );
				continue;
			}

			if ( ! is_string( $value ) ) {
				continue;
			}

			if ( preg_match( self::WHOLE_TOKEN, $value, $match ) && null === self::token_value( $match[1], $match[2] ?? '', $site ) ) {
				unset( $attributes[ $key ] );
				continue;
			}

			$attributes[ $key ] = preg_replace_callback( self::TOKEN, static fn( $match ) => (string) self::token_value( $match[1], $match[2] ?? '', $site ), $value );
		}

		return $attributes;
	}
}
