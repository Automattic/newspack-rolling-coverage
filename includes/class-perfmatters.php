<?php
/**
 * Perfmatters compatibility.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the plugin's stylesheets out of Perfmatters' "Remove Unused CSS".
 *
 * Perfmatters holds back a stylesheet it rewrites until the reader first
 * interacts with the page, so a one-line banner shows its full text and then
 * snaps to one line. The exclusion lives here, not in newspack-plugin, so it
 * applies without that plugin and on sites that ignore its Perfmatters
 * defaults.
 */
class Perfmatters {

	/**
	 * Matched by Perfmatters anywhere in the `<link>` tag. Both the handle and
	 * the file URL carry it, so copies served from a CDN match too.
	 */
	const STYLESHEET_IDENTIFIER = 'newspack-rolling-coverage';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'perfmatters_rucss_excluded_stylesheets', [ __CLASS__, 'exclude_stylesheets' ] );
	}

	/**
	 * Adds the plugin's stylesheets to the ones Perfmatters leaves alone.
	 *
	 * @param array $stylesheets Stylesheet identifiers already excluded.
	 * @return array
	 */
	public static function exclude_stylesheets( $stylesheets ) {
		$stylesheets = (array) $stylesheets;

		if ( ! in_array( self::STYLESHEET_IDENTIFIER, $stylesheets, true ) ) {
			$stylesheets[] = self::STYLESHEET_IDENTIFIER;
		}

		return $stylesheets;
	}
}
