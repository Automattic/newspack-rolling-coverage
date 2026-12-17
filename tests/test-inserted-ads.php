<?php
/**
 * Tests that Super Cool Ad Inserter's ads stay out of a feed's entries.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * On a single post's page, Super Cool Ad Inserter adds ads to every
 * `the_content` the request runs, and the feed runs each entry's content
 * through `the_content` inside the post's own. Without a guard every entry
 * gets ads that none of the feed's ad settings turn off.
 */
class Test_Inserted_Ads extends Rolling_Coverage_TestCase {

	/**
	 * What marks an inserted ad in rendered content.
	 */
	const INSERTED_AD = 'class="scaip scaip-1"';

	/**
	 * Load the stand-in for the plugin, and register the feed block so a
	 * post's content renders it.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/super-cool-ad-inserter.php';
		add_filter( 'the_content', 'scaip_maybe_insert_shortcode', 5 );
		$this->register_feed_block();
	}

	/**
	 * Render the content of a post, as the post's own page does.
	 *
	 * @param string $content Post content.
	 * @return string The post's rendered content.
	 */
	private function render_post( string $content ): string {
		$this->go_to( get_permalink( self::factory()->post->create( [ 'post_content' => $content ] ) ) );
		the_post();

		return apply_filters( 'the_content', get_the_content() );
	}

	/**
	 * Render the content of a post holding a feed of two entries.
	 *
	 * @return string The post's rendered content.
	 */
	private function render_post_with_feed(): string {
		$coverage_id = self::create_coverage();

		for ( $i = 0; $i < 2; $i++ ) {
			self::create_entry( $coverage_id, [ 'post_content' => '<!-- wp:paragraph --><p>Entry text</p><!-- /wp:paragraph -->' ] );
		}

		return $this->render_post(
			'<!-- wp:paragraph --><p>Post text</p><!-- /wp:paragraph -->'
			. '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} --><!-- wp:post-content /--><!-- /wp:newspack-rolling-coverage/rolling-coverage -->'
		);
	}

	/**
	 * Check that a post's only inserted ad is its own, after the feed.
	 *
	 * @param string $html The post's rendered content.
	 */
	private function assert_only_the_post_has_an_inserted_ad( string $html ) {
		$this->assertSame( 2, substr_count( $html, 'Entry text' ), "The feed should show both entries' content." );
		$this->assertSame( 1, substr_count( $html, self::INSERTED_AD ), 'Only the post should get an inserted ad.' );
		$this->assertGreaterThan( strrpos( $html, '</article>' ), strpos( $html, self::INSERTED_AD ), 'The inserted ad should follow the feed.' );
	}

	/**
	 * The entries get no inserted ad, and the post holding the feed keeps its
	 * own, after the feed.
	 */
	public function test_only_the_post_gets_inserted_ads() {
		$this->assert_only_the_post_has_an_inserted_ad( $this->render_post_with_feed() );
	}

	/**
	 * A site's own callback that turns inserted ads on for the post, whatever
	 * the value it is given, doesn't turn them on inside its entries.
	 */
	public function test_a_site_cannot_turn_inserted_ads_on_inside_entries() {
		add_filter( 'scaip_whether_insert', '__return_true', 20 );

		$this->assert_only_the_post_has_an_inserted_ad( $this->render_post_with_feed() );
	}

	/**
	 * Outside an entry, another plugin's answer to the filter stands.
	 */
	public function test_a_site_can_still_turn_inserted_ads_off() {
		$this->assertStringContainsString( self::INSERTED_AD, $this->render_post( 'Post text' ) );

		add_filter( 'scaip_whether_insert', '__return_false', 5 );

		$this->assertStringNotContainsString( self::INSERTED_AD, $this->render_post( 'Post text' ) );
	}
}
