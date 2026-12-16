<?php
/**
 * Tests for the ads a Rolling Coverage feed places between its entries.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Ads;
use Newspack_Rolling_Coverage\Rolling_Coverage_Block;

/**
 * The block places an ad after every few entries, only where a page can
 * fill it.
 */
class Test_Ads extends Rolling_Coverage_TestCase {

	/**
	 * Render the block with the default entry template.
	 *
	 * @param array $attributes Block attributes.
	 * @return string Rendered HTML.
	 */
	private static function render_block( array $attributes ): string {
		$block = parse_blocks( '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( $attributes ) . ' /-->' )[0];

		return Rolling_Coverage_Block::render_block( $attributes, '', new WP_Block( $block ) );
	}

	/**
	 * A syndication feed carries no ads. Feed readers run no ad code, so the
	 * slot would stay empty, and apps that read the feed place their own. The
	 * same block on a page shows them.
	 */
	public function test_syndication_feeds_carry_no_ads() {
		self::enable_ad_placement();

		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id );

		$attributes = [
			'coverageId'  => $coverage_id,
			'enableAds'   => true,
			'adsInterval' => 1,
		];

		$this->assertStringContainsString( 'test-ad-code', self::render_block( $attributes ), 'A page shows an ad.' );

		$this->go_to( get_feed_link() );

		$feed = self::render_block( $attributes );

		$this->assertTrue( is_feed() );
		$this->assertStringNotContainsString( 'test-ad-code', $feed, 'A feed shows none.' );
		$this->assertStringNotContainsString( 'data-ads=', $feed, 'Nor does it tell the view script to expect any.' );
	}

	/**
	 * The placement shows ads only once it is enabled and has an ad unit, so
	 * the editor asks for both.
	 */
	public function test_placement_needs_an_ad_unit() {
		self::enable_ad_placement();

		$this->assertTrue( Ads::is_placement_ready() );

		\Newspack_Ads\Placements::$placements['rolling_coverage_entry']['data']['ad_unit'] = '';
		$this->assertFalse( Ads::is_placement_ready(), 'Enabled without an ad unit.' );

		\Newspack_Ads\Placements::$placements['rolling_coverage_entry']['data'] = [
			'enabled' => false,
			'ad_unit' => 'test-unit',
		];
		$this->assertFalse( Ads::is_placement_ready(), 'An ad unit, but not enabled.' );
	}

	/**
	 * The Placements screen comes with the Newspack plugin and is for
	 * administrators, so nobody else gets a link to it.
	 */
	public function test_placements_link_needs_the_newspack_plugin_and_an_administrator() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( '', Ads::get_placements_url(), 'Without the Newspack plugin.' );

		require_once __DIR__ . '/mocks/class-wizards.php';

		$this->assertSame( admin_url( 'admin.php?page=newspack-ads-display-ads#/placements' ), Ads::get_placements_url() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( '', Ads::get_placements_url(), 'An editor cannot open the screen.' );
	}
}
