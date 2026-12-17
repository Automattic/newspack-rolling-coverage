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

	/**
	 * What a feed brings: on the page, and after it loads, by how each request
	 * asks for entries.
	 *
	 * @param int         $host_post_id The post current where the feed renders.
	 * @param string      $url          Optional. The page the feed is on, when it
	 *                                  isn't that post's own.
	 * @param string|null $host_key Optional. The key to send, when it
	 *                                   isn't the page's.
	 * @return array The page's HTML and each response's data, by kind.
	 */
	private function load_feed( int $host_post_id, string $url = '', ?string $host_key = null ): array {
		$coverage_id = self::create_coverage();
		self::create_dated_entry( $coverage_id, '2026-01-01 10:00:00' );
		self::create_dated_entry( $coverage_id, '2026-01-01 11:00:00' );

		$attributes = [
			'coverageId'     => $coverage_id,
			'enableAds'      => true,
			'adsInterval'    => 1,
			'entriesPerPage' => 1,
		];

		$this->go_to( '' !== $url ? $url : get_permalink( $host_post_id ) );
		$GLOBALS['post'] = get_post( $host_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.

		$html = do_blocks( '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( $attributes ) . ' /-->' );

		preg_match_all( '/data-(template-key|before|host-post-id|on-host-page|host-key)="([^"]*)"/', $html, $data );
		$data = array_combine( $data[1], $data[2] );
		$feed = [ 'page' => $html ];

		// A REST request is on no post's page.
		$this->go_to( home_url( '/' ) );

		foreach ( [
			'poll'        => [ 'cursor' => '0:2020-01-01 00:00:00' ],
			'shared poll' => [ 'recent' => true ],
			'load more'   => [ 'before' => $data['before'] ],
		] as $kind => $params ) {
			$feed[ $kind ] = self::dispatch(
				'GET',
				"/coverages/$coverage_id/entries",
				array_merge(
					$params,
					[
						'template_key' => $data['template-key'],
						'host_post_id' => $data['host-post-id'],
						'on_host_page' => $data['on-host-page'] ?? '0',
						'host_key'     => $host_key ?? $data['host-key'] ?? '',
					]
				)
			)->get_data();
		}

		return $feed;
	}

	/**
	 * Check that the page and every kind of request for later entries bring
	 * ads, or that none does.
	 *
	 * @param bool   $expected     Whether there should be ads.
	 * @param string $message      What the case is.
	 * @param int    $host_post_id The post current where the feed renders.
	 * @param string $url          Optional. The page the feed is on, when it
	 *                             isn't that post's own.
	 */
	private function assert_ads( bool $expected, string $message, int $host_post_id, string $url = '' ) {
		foreach ( $this->load_feed( $host_post_id, $url ) as $kind => $data ) {
			$this->assertSame( $expected, str_contains( wp_json_encode( $data ), 'test-ad-code' ), "$message ($kind)" );
		}
	}

	/**
	 * Entries that arrive after the page loads bring no ads to a post with ads
	 * turned off, for the whole post or for the feed's placement.
	 */
	public function test_later_entries_keep_to_the_host_posts_ad_settings() {
		self::enable_ad_placement();

		$this->assert_ads( true, 'A post with ads on gets them.', self::factory()->post->create() );

		foreach ( [ 'post', 'page' ] as $type ) {
			$ads_off = self::factory()->post->create(
				[
					'post_type'  => $type,
					'meta_input' => [ 'newspack_ads_suppress_ads' => true ],
				]
			);

			$this->assert_ads( false, "A $type with ads off gets none.", $ads_off );
		}

		$placement_off = self::factory()->post->create( [ 'meta_input' => [ 'newspack_ads_suppress_ads_placements' => [ 'rolling_coverage_entry' ] ] ] );

		$this->assert_ads( false, 'A post with the placement off gets none.', $placement_off );
	}

	/**
	 * A feed outside a post, such as in a homepage widget, renders with a post
	 * the page lists as the current one. That post's settings don't apply to
	 * the page, so they don't apply to later entries.
	 */
	public function test_later_entries_ignore_a_listed_posts_ad_settings() {
		self::enable_ad_placement();

		$listed = self::factory()->post->create( [ 'meta_input' => [ 'newspack_ads_suppress_ads' => true ] ] );

		$this->assert_ads( true, 'The homepage gets ads.', $listed, home_url( '/' ) );
	}

	/**
	 * A plugin that turns ads off only on a single post's page, as Newspack
	 * Sponsors does, is asked as if on that page.
	 */
	public function test_later_entries_keep_to_other_plugins_ad_rules() {
		self::enable_ad_placement();

		$sponsored = self::factory()->post->create();

		add_filter(
			'newspack_ads_should_show_ads',
			static fn( $show, $post_id ) => is_single() && is_main_query() && $post_id === $sponsored && get_queried_object_id() === $sponsored ? false : $show,
			10,
			2
		);

		$this->assert_ads( false, 'A sponsored post gets none.', $sponsored );
		$this->assert_ads( true, 'Another post keeps its ads.', self::factory()->post->create() );
	}

	/**
	 * Checking the host post's settings, and reading its targeting, leaves the
	 * request as it was.
	 */
	public function test_rendering_an_ad_puts_the_request_back() {
		self::enable_ad_placement();

		$globals = [ 'post', 'wp_query', 'wp_the_query', 'authordata' ];

		$this->go_to( home_url( '/' ) );
		$GLOBALS['post'] = self::factory()->post->create_and_get(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by the test suite.

		$GLOBALS['authordata'] = get_userdata( self::factory()->user->create() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by the test suite.

		$before = array_map( static fn( $name ) => $GLOBALS[ $name ], $globals );

		Ads::render_placement( self::factory()->post->create(), true );

		foreach ( $globals as $i => $name ) {
			$this->assertSame( $before[ $i ], $GLOBALS[ $name ], "\$$name should be put back." );
		}
	}

	/**
	 * Check the targeting of every ad later entries bring.
	 *
	 * @param array       $expected     The targeting.
	 * @param string      $message      What the case is.
	 * @param int         $host_post_id The post current where the feed renders.
	 * @param string      $url          Optional. The page the feed is on, when it
	 *                                  isn't that post's own.
	 * @param string|null $host_key Optional. The key to send, when it
	 *                                   isn't the page's.
	 */
	private function assert_later_targeting( array $expected, string $message, int $host_post_id, string $url = '', ?string $host_key = null ) {
		$feed = $this->load_feed( $host_post_id, $url, $host_key );
		unset( $feed['page'] );

		foreach ( $feed as $kind => $data ) {
			$targeting = [];
			$collect   = static function ( $item ) use ( &$collect, &$targeting ) {
				if ( ! is_array( $item ) ) {
					return;
				}
				if ( isset( $item['targeting'] ) ) {
					$targeting[] = $item['targeting'];
				}
				array_walk( $item, $collect );
			};
			$collect( $data );

			$this->assertNotEmpty( $targeting, "$message ($kind has ads)" );

			foreach ( $targeting as $values ) {
				$this->assertSame( $expected, $values, "$message ($kind)" );
			}
		}
	}

	/**
	 * Ads in later entries send the host post's details, as ads on its page do.
	 */
	public function test_later_ads_send_the_host_posts_targeting() {
		self::enable_ad_placement();

		$author   = self::factory()->user->create( [ 'user_login' => 'reporter' ] );
		$category = self::factory()->category->create( [ 'slug' => 'politics' ] );

		foreach ( [ 'post', 'page' ] as $type ) {
			$host_post_id = self::factory()->post->create(
				[
					'post_type'   => $type,
					'post_name'   => "election-$type",
					'post_author' => $author,
				]
			);
			if ( 'post' === $type ) {
				wp_set_post_categories( $host_post_id, [ $category ] );
			}

			$this->assert_later_targeting(
				[
					'site'     => 'example',
					'slug'     => "election-$type",
					'category' => 'post' === $type ? [ 'politics' ] : [],
					'author'   => [ 'reporter' ],
					'ID'       => $host_post_id,
				],
				"A $type gives its details.",
				$host_post_id
			);
		}
	}

	/**
	 * A post the page only lists gives no details to the page's ads.
	 */
	public function test_later_ads_ignore_a_listed_posts_targeting() {
		self::enable_ad_placement();

		$this->assert_later_targeting( [ 'site' => 'example' ], 'The homepage gives none.', self::factory()->post->create(), home_url( '/' ) );
	}

	/**
	 * Anyone can send any post's ID. Without the key from that post's page, or
	 * with another page's, its ads give none of its details.
	 */
	public function test_later_ads_need_the_host_pages_key() {
		self::enable_ad_placement();

		$host_post_id = self::factory()->post->create();
		$other        = $this->load_feed( self::factory()->post->create() )['page'];

		$this->assertSame( 1, preg_match( '/data-host-key="([^"]+)"/', $other, $key ) );
		$this->assert_later_targeting( [ 'site' => 'example' ], 'No key.', $host_post_id, '', '' );
		$this->assert_later_targeting( [ 'site' => 'example' ], "Another page's key.", $host_post_id, '', $key[1] );
	}

	/**
	 * A post that isn't public, or has a password, gives no details even to
	 * its own page.
	 */
	public function test_later_ads_give_no_details_of_a_hidden_post() {
		self::enable_ad_placement();

		$this->go_to( home_url( '/' ) );

		foreach ( [
			'draft'    => [ 'post_status' => 'draft' ],
			'private'  => [ 'post_status' => 'private' ],
			'future'   => [
				'post_status' => 'future',
				'post_date'   => '2100-01-01 00:00:00',
			],
			'password' => [ 'post_password' => 'secret' ],
		] as $kind => $args ) {
			$hidden = self::factory()->post->create( array_merge( [ 'post_name' => "hidden-$kind" ], $args ) );
			$slots  = Ads::render_placement( $hidden, true )['slots'];

			$this->assertCount( 1, $slots, "A $kind post still gets an ad." );
			$this->assertSame( [ 'site' => 'example' ], $slots[0]['targeting'], "A $kind post gives no details." );
		}
	}
}
