<?php
/**
 * Stand-in for the Newspack Block Theme's dark mode.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Block_Theme;

/**
 * The methods Rolling Coverage calls. The page has a dark version only while
 * a test sets a dark palette.
 */
class Dark_Mode {

	/**
	 * Dark colors by slug.
	 *
	 * @var array
	 */
	public static $palette = [];

	/**
	 * Whether the page has a dark version.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) self::$palette;
	}

	/**
	 * The dark palette.
	 *
	 * @return array
	 */
	public static function get_palette(): array {
		return self::$palette;
	}

	/**
	 * Marks declarations as the dark page's.
	 *
	 * @param string $declarations CSS declarations.
	 * @return string
	 */
	public static function scope_css( string $declarations ): string {
		return '@dark{' . $declarations . '}';
	}
}
