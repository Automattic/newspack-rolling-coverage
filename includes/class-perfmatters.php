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
	 * Part of the URL of every stylesheet the plugin loads, including copies a
	 * CDN serves from the same path.
	 */
	const STYLESHEET_IDENTIFIER = 'newspack-rolling-coverage';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_filter( 'perfmatters_rucss_excluded_stylesheets', [ __CLASS__, 'exclude_stylesheets' ] );
	}

	/**
	 * Adds the plugin's stylesheets to the ones Perfmatters leaves alone.
	 *
	 * @param array $stylesheets Stylesheet identifiers already excluded.
	 * @return array
	 */
	public static function exclude_stylesheets( $stylesheets ): array {
		return array_merge( (array) $stylesheets, [ self::STYLESHEET_IDENTIFIER ] );
	}
}
