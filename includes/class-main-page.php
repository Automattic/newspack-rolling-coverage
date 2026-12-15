<?php
/**
 * Saving a coverage's main page.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Fills in a coverage's main page (its canonical URL meta) when the first
 * post showing all of its entries is published. Nothing here replaces a
 * saved value, so links, notifications and redirects keep pointing at the
 * page an editor can see in the settings until an editor changes it. An
 * editor who clears it gets it filled in again by the next such post saved.
 * A saved value that is a post's address moves with that post when its
 * address changes.
 */
class Main_Page {

	// Option set once coverages that predate saved main pages have been given one.
	const FILLED_OPTION = 'rolling_coverage_main_pages_filled';

	// Scheduled event that gives those coverages a main page.
	const FILL_HOOK = 'newspack_rolling_coverage_fill_main_pages';

	// Option counting the fill's runs, so a site whose placements map never builds stops trying.
	const FILL_ATTEMPTS_OPTION = 'rolling_coverage_main_pages_fill_attempts';

	const MAX_FILL_ATTEMPTS = 5;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'wp_after_insert_post', [ __CLASS__, 'claim_on_publish' ], 10, 2 );
		add_action( 'post_updated', [ __CLASS__, 'follow_permalink' ], 10, 3 );
		add_action( 'init', [ __CLASS__, 'maybe_schedule_fill' ] );
		add_action( self::FILL_HOOK, [ __CLASS__, 'fill' ] );
	}

	/**
	 * Schedules the one-time fill until it has run or used up its attempts.
	 * Checked on every request rather than on activation, since sites can get
	 * a new version of the plugin without activating it again.
	 */
	public static function maybe_schedule_fill(): void {
		if ( get_option( self::FILLED_OPTION ) || self::fill_attempts() >= self::MAX_FILL_ATTEMPTS || wp_next_scheduled( self::FILL_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time(), self::FILL_HOOK );
	}

	/**
	 * Gives each coverage without a main page the newest published post
	 * showing all of its entries: the page Taxonomy::get_coverage_page_url()
	 * already returns for it until this has run, when readers can still open
	 * that page, so its links don't move.
	 * Tries again later while the placements map can't be trusted, and runs
	 * once. Each run counts as an attempt before it reads the map, so a run
	 * that dies building the map counts too. After MAX_FILL_ATTEMPTS it stops
	 * without marking itself done, which leaves coverages on the page
	 * Taxonomy::get_coverage_page_url() falls back to.
	 */
	public static function fill(): void {
		$attempts = self::fill_attempts() + 1;
		update_option( self::FILL_ATTEMPTS_OPTION, $attempts, true );

		$pages = Placements::fresh_pages();

		if ( null === $pages ) {
			if ( $attempts < self::MAX_FILL_ATTEMPTS && ! wp_next_scheduled( self::FILL_HOOK ) ) {
				wp_schedule_single_event( time() + Placements::LOCK_TTL, self::FILL_HOOK );
			}
			return;
		}

		foreach ( $pages as $coverage_id => $post_id ) {
			self::claim( (int) $coverage_id, (int) $post_id );
		}

		update_option( self::FILLED_OPTION, 1, true );
		delete_option( self::FILL_ATTEMPTS_OPTION );
	}

	/**
	 * How many times the fill has run without finishing.
	 *
	 * @return int
	 */
	private static function fill_attempts(): int {
		return (int) get_option( self::FILL_ATTEMPTS_OPTION, 0 );
	}

	/**
	 * Forgets the fill when the plugin is deactivated, so it runs again on
	 * reactivation for coverages whose pages were added in the meantime.
	 */
	public static function deactivate(): void {
		delete_option( self::FILLED_OPTION );
		delete_option( self::FILL_ATTEMPTS_OPTION );
		wp_clear_scheduled_hook( self::FILL_HOOK );
	}

	/**
	 * Saves a published post as the main page of each coverage it shows a
	 * full feed of. Runs after the post's content, meta and terms are saved,
	 * including when a scheduled post goes live, and within the block
	 * editor's save request, so the editor can tell the author afterwards.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function claim_on_publish( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		foreach ( Placements::full_feed_coverages( $post ) as $coverage_id ) {
			self::claim( $coverage_id, (int) $post_id );
		}
	}

	/**
	 * Keeps a saved main page on its post when the post's address changes,
	 * such as a new slug or parent, so links don't go to the old address.
	 * Only a value equal to the old address moves: an address an editor typed
	 * for somewhere else is left alone.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post after the update.
	 * @param WP_Post $post_before Post before the update.
	 */
	public static function follow_permalink( $post_id, $post_after, $post_before ): void {
		if ( ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post || 'publish' !== $post_after->post_status || 'publish' !== $post_before->post_status ) {
			return;
		}

		$old_url = (string) get_permalink( $post_before );
		$new_url = (string) get_permalink( $post_after );

		if ( '' === $old_url || '' === $new_url || $old_url === $new_url ) {
			return;
		}

		$coverage_ids = get_terms(
			[
				'taxonomy'   => Taxonomy::TAXONOMY_SLUG,
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_key'   => Taxonomy::CANONICAL_URL_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $old_url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		if ( ! is_array( $coverage_ids ) ) {
			return;
		}

		foreach ( $coverage_ids as $coverage_id ) {
			update_term_meta( (int) $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, $new_url );
		}
	}

	/**
	 * Saves a post as a coverage's main page, unless the coverage already has
	 * one, is trashed, or doesn't exist.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @param int $post_id     Post ID.
	 * @return bool Whether it was saved.
	 */
	public static function claim( int $coverage_id, int $post_id ): bool {
		if ( ! term_exists( $coverage_id, Taxonomy::TAXONOMY_SLUG ) ) {
			return false;
		}

		// Read past the cache: an editor may have just saved a main page in another request.
		wp_cache_delete( $coverage_id, 'term_meta' );

		if ( '' !== (string) get_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, true ) ) {
			return false;
		}

		if ( 'trash' === get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ) ) {
			return false;
		}

		$url = (string) get_permalink( $post_id );

		return '' !== $url && (bool) update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, $url );
	}
}
