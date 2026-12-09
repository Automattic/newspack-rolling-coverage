<?php
/**
 * Tests for saving a liveblog's main page.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Main_Page;
use Newspack_Rolling_Coverage\Placements;
use Newspack_Rolling_Coverage\Taxonomy;

/**
 * Covers which published posts become a coverage's main page, that a saved
 * main page is never replaced automatically, and the one-time fill for
 * coverages that had none.
 */
class Test_Main_Page extends Rolling_Coverage_TestCase {

	/**
	 * Start every test from a fresh placements map.
	 */
	public function set_up() {
		parent::set_up();
		Placements::flush();
	}

	/**
	 * A Rolling Coverage block.
	 *
	 * @param int   $coverage_id Coverage term ID.
	 * @param array $attrs       More attributes.
	 * @return string
	 */
	private static function feed( int $coverage_id, array $attrs = [] ): string {
		return '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( array_merge( [ 'coverageId' => $coverage_id ], $attrs ) ) . ' /-->';
	}

	/**
	 * A coverage's saved main page.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return string
	 */
	private static function main_page( int $coverage_id ): string {
		return (string) get_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, true );
	}

	/**
	 * Publishing a post with a full feed saves it as the main page.
	 */
	public function test_publishing_a_full_feed_claims_the_main_page() {
		$coverage_id = self::create_coverage();
		$post_id     = self::factory()->post->create( [ 'post_content' => self::feed( $coverage_id ) ] );

		$this->assertSame( get_permalink( $post_id ), self::main_page( $coverage_id ) );
	}

	/**
	 * A main page already saved is never replaced.
	 */
	public function test_existing_value_is_kept() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live/' ) );

		self::factory()->post->create( [ 'post_content' => self::feed( $coverage_id ) ] );

		$this->assertSame( home_url( '/live/' ), self::main_page( $coverage_id ) );
	}

	/**
	 * A feed showing only the latest entries doesn't make a main page.
	 */
	public function test_latest_feed_does_not_claim() {
		$coverage_id = self::create_coverage();

		self::factory()->post->create(
			[
				'post_content' => self::feed(
					$coverage_id,
					[
						'latestOnly'  => true,
						'latestCount' => 3,
					]
				),
			]
		);

		$this->assertSame( '', self::main_page( $coverage_id ) );
	}

	/**
	 * Drafts and password-protected posts don't make a main page.
	 */
	public function test_draft_and_password_posts_do_not_claim() {
		$coverage_id = self::create_coverage();

		self::factory()->post->create(
			[
				'post_content' => self::feed( $coverage_id ),
				'post_status'  => 'draft',
			]
		);
		self::factory()->post->create(
			[
				'post_content'  => self::feed( $coverage_id ),
				'post_password' => 'secret',
			]
		);

		$this->assertSame( '', self::main_page( $coverage_id ) );
	}

	/**
	 * A scheduled post makes the main page when it goes live.
	 */
	public function test_scheduled_post_claims_when_it_goes_live() {
		$coverage_id = self::create_coverage();
		$post_id     = self::factory()->post->create(
			[
				'post_content' => self::feed( $coverage_id ),
				'post_status'  => 'future',
				'post_date'    => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			]
		);

		$this->assertSame( '', self::main_page( $coverage_id ) );

		wp_publish_post( $post_id );

		$this->assertSame( get_permalink( $post_id ), self::main_page( $coverage_id ) );
	}

	/**
	 * A post with full feeds for two coverages is the main page of both.
	 */
	public function test_claims_every_liveblog_on_the_post() {
		$first   = self::create_coverage();
		$second  = self::create_coverage();
		$post_id = self::factory()->post->create( [ 'post_content' => self::feed( $first ) . self::feed( $second ) ] );

		$this->assertSame( get_permalink( $post_id ), self::main_page( $first ) );
		$this->assertSame( get_permalink( $post_id ), self::main_page( $second ) );
	}

	/**
	 * A post type readers can't view can't be a main page.
	 */
	public function test_non_viewable_post_type_does_not_claim() {
		register_post_type( 'rc_hidden', [ 'public' => false ] );
		$coverage_id = self::create_coverage();

		self::factory()->post->create(
			[
				'post_type'    => 'rc_hidden',
				'post_content' => self::feed( $coverage_id ),
			]
		);
		unregister_post_type( 'rc_hidden' );

		$this->assertSame( '', self::main_page( $coverage_id ) );
	}

	/**
	 * A trashed coverage gets no main page.
	 */
	public function test_trashed_liveblog_is_not_claimed() {
		$coverage_id = self::create_coverage( 'trash' );

		self::factory()->post->create( [ 'post_content' => self::feed( $coverage_id ) ] );

		$this->assertSame( '', self::main_page( $coverage_id ) );
	}

	/**
	 * Publishes a full-feed post for a coverage as an earlier version of the
	 * plugin would have: without saving a main page.
	 *
	 * @param int    $coverage_id Coverage term ID.
	 * @param string $date        Post date.
	 * @return int Post ID.
	 */
	private static function publish_without_main_page( int $coverage_id, string $date ): int {
		$post_id = self::factory()->post->create(
			[
				'post_content' => self::feed( $coverage_id ),
				'post_date'    => $date,
			]
		);
		delete_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY );

		return $post_id;
	}

	/**
	 * Holds the placements rebuild lock, as another request mid-rebuild would.
	 */
	private static function hold_rebuild_lock(): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->options,
			[
				'option_name'  => Placements::LOCK_OPTION,
				'option_value' => (string) ( time() + 60 ),
				'autoload'     => 'off',
			]
		);
	}

	/**
	 * The fill saves the newest full-feed post, where the coverage's links
	 * already went before main pages were saved, and marks itself done.
	 */
	public function test_fill_saves_the_newest_full_feed_post() {
		$coverage_id = self::create_coverage();
		self::publish_without_main_page( $coverage_id, '2026-01-01 10:00:00' );
		$newest_id = self::publish_without_main_page( $coverage_id, '2026-02-01 10:00:00' );

		Main_Page::fill();

		$this->assertSame( get_permalink( $newest_id ), self::main_page( $coverage_id ) );
		$this->assertArrayHasKey( Main_Page::FILLED_OPTION, wp_load_alloptions(), 'Every request reads it, so it loads with the other options.' );
	}

	/**
	 * The fill leaves a saved main page alone.
	 */
	public function test_fill_keeps_existing_values() {
		$coverage_id = self::create_coverage();
		self::publish_without_main_page( $coverage_id, '2026-01-01 10:00:00' );
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live/' ) );

		Main_Page::fill();

		$this->assertSame( home_url( '/live/' ), self::main_page( $coverage_id ) );
	}

	/**
	 * While another request holds the rebuild lock, the map can't be trusted,
	 * so the fill tries again later instead of marking itself done.
	 */
	public function test_fill_waits_for_a_fresh_map() {
		$coverage_id = self::create_coverage();
		self::publish_without_main_page( $coverage_id, '2026-01-01 10:00:00' );
		Placements::flush();
		self::hold_rebuild_lock();
		wp_clear_scheduled_hook( Main_Page::FILL_HOOK );

		Main_Page::fill();

		$this->assertSame( '', self::main_page( $coverage_id ) );
		$this->assertFalse( get_option( Main_Page::FILLED_OPTION ) );
		$this->assertGreaterThanOrEqual( time() + Placements::LOCK_TTL - 5, wp_next_scheduled( Main_Page::FILL_HOOK ), 'It tries again once the lock has expired.' );
	}

	/**
	 * The fill is scheduled while it hasn't run, and never again after it has.
	 */
	public function test_fill_schedules_until_it_has_run() {
		wp_clear_scheduled_hook( Main_Page::FILL_HOOK );
		delete_option( Main_Page::FILLED_OPTION );

		Main_Page::maybe_schedule_fill();

		$this->assertNotFalse( wp_next_scheduled( Main_Page::FILL_HOOK ) );

		wp_clear_scheduled_hook( Main_Page::FILL_HOOK );
		update_option( Main_Page::FILLED_OPTION, 1 );

		Main_Page::maybe_schedule_fill();

		$this->assertFalse( wp_next_scheduled( Main_Page::FILL_HOOK ) );
	}

	/**
	 * A fill already waiting, such as a retry after the rebuild lock, isn't
	 * joined by a second one on every request.
	 */
	public function test_a_waiting_fill_is_not_scheduled_again() {
		wp_clear_scheduled_hook( Main_Page::FILL_HOOK );
		delete_option( Main_Page::FILLED_OPTION );
		$retry_at = time() + HOUR_IN_SECONDS;
		wp_schedule_single_event( $retry_at, Main_Page::FILL_HOOK );

		Main_Page::maybe_schedule_fill();

		$fills = array_filter(
			_get_cron_array(),
			static fn( $hooks ) => isset( $hooks[ Main_Page::FILL_HOOK ] )
		);
		$this->assertSame( [ $retry_at ], array_keys( $fills ) );
	}

	/**
	 * A main page saved by another request after this one first read the
	 * coverage's meta is kept: the claim reads past the object cache.
	 */
	public function test_claim_keeps_a_main_page_saved_by_another_request() {
		global $wpdb;

		$coverage_id = self::create_coverage();
		get_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->termmeta,
			[
				'term_id'    => $coverage_id,
				'meta_key'   => Taxonomy::CANONICAL_URL_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => home_url( '/chosen/' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		self::factory()->post->create( [ 'post_content' => self::feed( $coverage_id ) ] );

		wp_cache_delete( $coverage_id, 'term_meta' );
		$this->assertSame( home_url( '/chosen/' ), self::main_page( $coverage_id ) );
	}

	/**
	 * A fill that keeps finding the map unusable stops after its last
	 * attempt, without marking itself done, so coverages stay on the page
	 * their links already use.
	 */
	public function test_fill_stops_after_its_last_attempt() {
		self::hold_rebuild_lock();
		update_option( Main_Page::FILL_ATTEMPTS_OPTION, Main_Page::MAX_FILL_ATTEMPTS - 1 );
		wp_clear_scheduled_hook( Main_Page::FILL_HOOK );

		Main_Page::fill();
		Main_Page::maybe_schedule_fill();

		$this->assertFalse( wp_next_scheduled( Main_Page::FILL_HOOK ) );
		$this->assertFalse( get_option( Main_Page::FILLED_OPTION ) );
	}

	/**
	 * Main pages to move, and not to move, when a post's slug changes.
	 *
	 * @return array[]
	 */
	public function slug_change_cases(): array {
		return [
			'the post is the main page'       => [ '', true ],
			'an editor typed another address' => [ '/elsewhere/', false ],
		];
	}

	/**
	 * A main page that is a post's address follows the post to its new
	 * address. An address typed for somewhere else stays as typed.
	 *
	 * @dataProvider slug_change_cases
	 *
	 * @param string $typed_path Path an editor typed as the main page, or '' to keep the claimed one.
	 * @param bool   $follows    Whether the main page moves with the post.
	 */
	public function test_main_page_follows_its_post_to_a_new_address( string $typed_path, bool $follows ) {
		$this->set_permalink_structure( '/%postname%/' );
		$coverage_id = self::create_coverage();
		$post_id     = self::factory()->post->create(
			[
				'post_content' => self::feed( $coverage_id ),
				'post_name'    => 'live',
			]
		);

		if ( '' !== $typed_path ) {
			update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( $typed_path ) );
		}

		wp_update_post(
			[
				'ID'        => $post_id,
				'post_name' => 'live-moved',
			]
		);

		$this->assertSame( $follows ? home_url( '/live-moved/' ) : home_url( $typed_path ), self::main_page( $coverage_id ) );
	}
}
