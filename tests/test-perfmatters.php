<?php
/**
 * Tests for the Perfmatters integration.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * The plugin's styles stay out of Perfmatters' Remove Unused CSS.
 */
class Test_Perfmatters extends WP_UnitTestCase {

	/**
	 * The stylesheets already excluded are kept and the plugin's are added.
	 */
	public function test_excludes_plugin_stylesheets() {
		$excluded = apply_filters( 'perfmatters_rucss_excluded_stylesheets', [ 'wp-includes', 'cache/perfmatters' ] );

		$this->assertSame( [ 'wp-includes', 'cache/perfmatters', 'newspack-rolling-coverage' ], $excluded );
	}

	/**
	 * An entry already on the list is not added again.
	 */
	public function test_does_not_add_a_duplicate_entry() {
		$excluded = apply_filters( 'perfmatters_rucss_excluded_stylesheets', [ 'newspack-rolling-coverage' ] );

		$this->assertSame( [ 'newspack-rolling-coverage' ], $excluded );
	}
}
