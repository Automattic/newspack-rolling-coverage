<?php
/**
 * Tests for the ads a Rolling Coverage feed places between its entries.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Rolling_Coverage_Block;

/**
 * The block places an ad after every few entries, only where a page can
 * fill it.
 */
class Test_Ads extends Rolling_Coverage_TestCase {

	/**
	 * Register the feed block when the build isn't there.
	 */
	public function set_up() {
		parent::set_up();

		$this->register_feed_block();
	}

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
	 * The ads a feed in the given post gets after its page loads, by how each
	 * request asks for entries.
	 *
	 * @param int $host_post_id The post the feed shows in.
	 * @return array Number of ads, by kind of request.
	 */
	private static function count_later_ads( int $host_post_id ): array {
		$coverage_id = self::create_coverage();
		self::create_dated_entry( $coverage_id, '2026-01-01 10:00:00' );
		self::create_dated_entry( $coverage_id, '2026-01-01 11:00:00' );

		$attributes = [
			'coverageId'     => $coverage_id,
			'adsInterval'    => 1,
			'entriesPerPage' => 1,
		];

		$html = do_blocks( '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( $attributes ) . ' /-->' );

		preg_match_all( '/data-(template-key|before)="([^"]*)"/', $html, $data );
		$data = array_combine( $data[1], $data[2] );
		$ads  = [];

		foreach ( [
			'poll'        => [ 'cursor' => '0:2020-01-01 00:00:00' ],
			'shared poll' => [ 'recent' => true ],
			'load more'   => [ 'before' => $data['before'] ],
		] as $kind => $params ) {
			$response = self::dispatch(
				'GET',
				"/coverages/$coverage_id/entries",
				array_merge(
					$params,
					[
						'template_key' => $data['template-key'],
						'host_post_id' => $host_post_id,
					]
				)
			);

			$ads[ $kind ] = substr_count( wp_json_encode( $response->get_data() ), 'test-ad-code' );
		}

		return $ads;
	}

	/**
	 * Check that every kind of request for later entries brings ads, or that
	 * none does.
	 *
	 * @param bool   $expected     Whether the requests should bring ads.
	 * @param int    $host_post_id The post the feed shows in.
	 * @param string $message      What the case is.
	 */
	private function assert_later_ads( bool $expected, int $host_post_id, string $message ) {
		foreach ( self::count_later_ads( $host_post_id ) as $kind => $count ) {
			$this->assertSame( $expected, $count > 0, "$message ($kind)" );
		}
	}

	/**
	 * Entries that arrive after the page loads bring no ads to a post with ads
	 * turned off, for the whole post or for the feed's placement.
	 */
	public function test_later_entries_keep_to_the_host_posts_ad_settings() {
		self::enable_ad_placement();

		$this->assert_later_ads( true, self::factory()->post->create(), 'A post with ads on gets them.' );

		foreach ( [ 'post', 'page' ] as $type ) {
			$ads_off = self::factory()->post->create(
				[
					'post_type'  => $type,
					'meta_input' => [ 'newspack_ads_suppress_ads' => true ],
				]
			);

			$this->assert_later_ads( false, $ads_off, "A $type with ads off gets none." );
		}

		$placement_off = self::factory()->post->create( [ 'meta_input' => [ 'newspack_ads_suppress_ads_placements' => [ 'rolling_coverage_entry' ] ] ] );

		$this->assert_later_ads( false, $placement_off, 'A post with the placement off gets none.' );
	}

	/**
	 * A plugin that turns ads off only on a single post's page, as Newspack
	 * Sponsors does, is asked as if on that page, and the request is left as
	 * it was.
	 */
	public function test_later_entries_keep_to_other_plugins_ad_rules() {
		self::enable_ad_placement();

		$sponsored = self::factory()->post->create();

		add_filter(
			'newspack_ads_should_show_ads',
			static fn( $show, $post_id ) => is_single() && $post_id === $sponsored && get_queried_object_id() === $sponsored ? false : $show,
			10,
			2
		);

		$query = $GLOBALS['wp_query'];

		$this->assert_later_ads( false, $sponsored, 'A sponsored post gets none.' );
		$this->assert_later_ads( true, self::factory()->post->create(), 'Another post keeps its ads.' );
		$this->assertSame( $query, $GLOBALS['wp_query'], 'The main query is put back.' );
	}
}
