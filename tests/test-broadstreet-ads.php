<?php
/**
 * Tests that Broadstreet's ads stay with the post holding the feed.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Rolling_Coverage_Block;

/**
 * On a single post's page, Broadstreet adds ads to every `the_content` the
 * request runs, and the feed runs each entry's content through `the_content`
 * inside the post's own. It also counts the feed's paragraphs when it places
 * the post's own ads.
 */
class Test_Broadstreet_Ads extends Rolling_Coverage_TestCase {

	/**
	 * Load the stand-in for the plugin, and register the feed block so a
	 * post's content renders it.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/class-broadstreet-core.php';
		$this->register_feed_block();
		( new Broadstreet_Core() )->execute();
	}

	/**
	 * Render a post's content as its own page does: a feed of two entries,
	 * with the given number of the post's paragraphs before and after it.
	 *
	 * @param int   $before Paragraphs before the feed.
	 * @param int   $after  Paragraphs after the feed.
	 * @param array $args   Optional. More of the post's fields.
	 * @return string The post's rendered content.
	 */
	private function render_post_with_feed( int $before, int $after, array $args = [] ): string {
		$coverage_id = self::create_coverage();

		for ( $i = 0; $i < 2; $i++ ) {
			self::create_entry( $coverage_id, [ 'post_content' => str_repeat( '<!-- wp:paragraph --><p>Entry text</p><!-- /wp:paragraph -->', 3 ) ] );
		}

		$paragraph = '<!-- wp:paragraph --><p>Post text</p><!-- /wp:paragraph -->';
		$post_id   = self::factory()->post->create(
			$args + [
				'post_content' => str_repeat( $paragraph, $before )
					. '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} --><!-- wp:post-content /--><!-- /wp:newspack-rolling-coverage/rolling-coverage -->'
					. str_repeat( $paragraph, $after ),
			]
		);

		$this->go_to( get_permalink( $post_id ) );
		the_post();

		return apply_filters( 'the_content', get_the_content() );
	}

	/**
	 * Check that the feed shows its entries whole, with none of the ads.
	 *
	 * @param string $html The post's rendered content.
	 */
	private function assert_feed_has_no_ads( string $html ) {
		$start = strpos( $html, '<article' );
		$feed  = substr( $html, $start, strrpos( $html, '</article>' ) - $start );

		$this->assertSame( 6, substr_count( $feed, 'Entry text</p>' ), "The feed should show both entries' content." );
		$this->assertStringNotContainsString( '<broadstreet-zone', $feed, 'The feed should hold no ads.' );
		$this->assertStringNotContainsString( 'street-address', $feed, 'The feed should hold no sponsor ads.' );
		$this->assertStringNotContainsString( '</p >', $html, 'The closing tags should be put back.' );
	}

	/**
	 * A post with enough paragraphs of its own keeps all its ads, outside the
	 * feed.
	 */
	public function test_only_the_post_gets_ads() {
		$html = $this->render_post_with_feed( 3, 0 );

		$this->assert_feed_has_no_ads( $html );

		foreach ( [ 'above', 'in', 'below' ] as $zone ) {
			$this->assertSame( 1, substr_count( $html, 'zone-id="' . $zone . '"' ), "The post should keep its ad: $zone." );
		}
	}

	/**
	 * A post that opens with the feed gets its in-content ad among its own
	 * paragraphs, not the feed's.
	 */
	public function test_the_posts_ad_skips_the_feeds_paragraphs() {
		$html = $this->render_post_with_feed( 0, 3 );

		$this->assert_feed_has_no_ads( $html );
		$this->assertSame( 2, substr_count( strstr( $html, 'zone-id="in"', true ), 'Post text' ), "The ad should follow the post's second paragraph." );
	}

	/**
	 * A post too short for an in-content ad gets none from the feed's length.
	 */
	public function test_the_feed_does_not_earn_a_short_post_an_ad() {
		$html = $this->render_post_with_feed( 1, 0 );

		$this->assert_feed_has_no_ads( $html );
		$this->assertStringNotContainsString( 'zone-id="in"', $html );
	}

	/**
	 * On a sponsored post or page, the plugin adds the sponsor's ad to every
	 * `the_content`. Only the one for the host's own content stays.
	 */
	public function test_only_the_host_gets_its_sponsors_ad() {
		foreach ( [ 'post', 'page' ] as $type ) {
			$html = $this->render_post_with_feed(
				1,
				0,
				[
					'post_type'  => $type,
					'meta_input' => [ 'bs_sponsor_is_sponsored' => '1' ],
				]
			);

			$this->assert_feed_has_no_ads( $html );
			$this->assertSame( 1, substr_count( $html, 'street-address="sponsor"' ), "The $type should keep its sponsor's ad." );
		}
	}

	/**
	 * Newspack's content gate makes a gated post's preview by counting the
	 * closing tags of its paragraphs, and does it inside the content of a post
	 * that lists the gated one. A shortcode stands in for that list.
	 */
	public function test_a_gated_posts_preview_can_count_the_feeds_paragraphs() {
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_content' => str_repeat( '<!-- wp:paragraph --><p>Entry text</p><!-- /wp:paragraph -->', 3 ) ] );

		$gated   = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} --><!-- wp:post-content /--><!-- /wp:newspack-rolling-coverage/rolling-coverage -->';
		$preview = '';

		add_filter( 'newspack_gate_content', 'do_blocks', 9 );
		add_shortcode(
			'gated_post_list',
			static function () use ( $gated, &$preview ) {
				$preview = apply_filters( 'newspack_gate_content', $gated );
				return '';
			}
		);

		$this->go_to( get_permalink( self::factory()->post->create() ) );
		the_post();
		apply_filters( 'the_content', '[gated_post_list]' );
		remove_shortcode( 'gated_post_list' );

		$this->assertSame( 3, substr_count( $preview, 'Entry text</p>' ), 'The gate should find the end of each paragraph in the feed.' );
		$this->assertStringNotContainsString( '</p >', $preview );
	}

	/**
	 * Where the feed sits outside the post's content, such as in a template,
	 * the plugin never gets to the entries through the post's content. An
	 * entry still gets its macros filled in, without the ads, and the plugin's
	 * callback goes back in place.
	 */
	public function test_entries_keep_their_macros_outside_the_posts_content() {
		$this->go_to( get_permalink( self::factory()->post->create() ) );

		$render = static fn() => apply_filters( 'the_content', '%%timestamp%%' );
		$entry  = Rolling_Coverage_Block::render_as_entry( $render );

		$this->assertStringContainsString( '1700000000', $entry );
		$this->assertStringNotContainsString( '<broadstreet-zone', $entry );
		$this->assertStringContainsString( 'zone-id="above"', $render(), 'The post should still get its ads.' );
		$this->assertSame( [ 'addAdsContent' ], self::broadstreet_callbacks(), 'Only the callback the plugin added should be left.' );
	}

	/**
	 * The plugin's methods on `the_content`.
	 *
	 * @return string[]
	 */
	private static function broadstreet_callbacks(): array {
		$methods = [];

		foreach ( $GLOBALS['wp_filter']['the_content']->callbacks[20] ?? [] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Broadstreet_Core ) {
				$methods[] = $callback['function'][1];
			}
		}

		return $methods;
	}

	/**
	 * Away from a single post's page, such as in a poll, the plugin adds no
	 * ads, and an entry still gets its macros filled in.
	 */
	public function test_entries_keep_their_macros_away_from_a_post() {
		$this->go_to( home_url( '/' ) );

		$this->assertStringContainsString( '1700000000', Rolling_Coverage_Block::render_as_entry( static fn() => apply_filters( 'the_content', '%%timestamp%%' ) ) );
	}
}
