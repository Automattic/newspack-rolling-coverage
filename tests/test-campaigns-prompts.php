<?php
/**
 * Tests that what Newspack Campaigns and Collections add to a post stays with
 * the post holding the feed.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * On a single post's page, Campaigns adds the page's prompts to the first
 * `the_content` it can, and then stops. The feed runs each entry's content
 * through `the_content` too, so a feed that renders before the post's
 * content, as in a block theme's template, would use up the post's turn.
 * Collections adds its notice the same way.
 */
class Test_Campaigns_Prompts extends Rolling_Coverage_TestCase {

	/**
	 * Load the stand-in for Campaigns, and register the feed block.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/class-newspack-popups-inserter.php';
		require_once __DIR__ . '/mocks/class-content-inserter.php';
		$this->register_feed_block();
	}

	/**
	 * The markup of a feed holding two entries.
	 *
	 * @return string
	 */
	private static function feed(): string {
		$coverage_id = self::create_coverage();

		for ( $i = 0; $i < 2; $i++ ) {
			self::create_entry( $coverage_id, [ 'post_content' => '<!-- wp:paragraph --><p>Entry text</p><!-- /wp:paragraph -->' ] );
		}

		return '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} --><!-- wp:post-content /--><!-- /wp:newspack-rolling-coverage/rolling-coverage -->';
	}

	/**
	 * Open a post's page, with Campaigns running.
	 *
	 * @param string $content Post content.
	 * @return int Post ID.
	 */
	private function open_post( string $content ): int {
		$post_id = self::factory()->post->create( [ 'post_content' => $content ] );

		$this->go_to( get_permalink( $post_id ) );
		the_post();
		new Newspack_Popups_Inserter();

		return $post_id;
	}

	/**
	 * A feed that renders before the post's content leaves the prompts to the
	 * post.
	 */
	public function test_a_feed_before_the_post_leaves_it_the_prompts() {
		$post_id = $this->open_post( 'Post text' );
		$feed    = do_blocks( self::feed() );

		$this->assertSame( 2, substr_count( $feed, 'Entry text' ), "The feed should show both entries' content." );
		$this->assertStringNotContainsString( 'Prompt', $feed, 'No entry should get a prompt.' );
		$this->assertStringContainsString( "Prompt $post_id", apply_filters( 'the_content', get_the_content() ), 'The post should get its prompt.' );
	}

	/**
	 * A feed in the post's own content leaves the post one prompt, ahead of
	 * the feed.
	 */
	public function test_a_feed_in_the_post_leaves_it_one_prompt() {
		$post_id = $this->open_post( self::feed() );
		$html    = apply_filters( 'the_content', get_the_content() );

		$this->assertSame( 2, substr_count( $html, 'Entry text' ), "The feed should show both entries' content." );
		$this->assertSame( 1, substr_count( $html, 'Prompt ' ), 'The page should get one prompt.' );
		$this->assertLessThan( strpos( $html, '<article' ), strpos( $html, "Prompt $post_id" ), 'The prompt should belong to the post.' );
	}

	/**
	 * A feed that renders before the post's content leaves the post its
	 * collection notice, and leaves Campaigns running before Collections.
	 */
	public function test_a_feed_before_the_post_leaves_it_the_collection_notice() {
		$post_id = $this->open_post( 'Post text' );
		\Newspack\Collections\Content_Inserter::start();
		$feed = do_blocks( self::feed() );
		$html = apply_filters( 'the_content', get_the_content() );

		$this->assertStringNotContainsString( 'In a collection', $feed, 'No entry should get the notice.' );
		$this->assertStringContainsString( "In a collection, after Campaigns: $post_id", $html, 'The post should get its notice, after its prompt.' );
	}
}
