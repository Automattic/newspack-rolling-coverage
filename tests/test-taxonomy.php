<?php
/**
 * Tests for the coverage taxonomy: term meta, lifecycle routes and what the
 * REST API exposes about a coverage.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Main_Page;
use Newspack_Rolling_Coverage\Placements;
use Newspack_Rolling_Coverage\Post_Type;
use Newspack_Rolling_Coverage\Rolling_Coverage_Block;
use Newspack_Rolling_Coverage\Taxonomy;

/**
 * Covers the coverage lifecycle (trash, restore, delete), the archive end-time
 * snapshot, and the boundaries on coverage meta: off-site canonical URLs are
 * refused and chat-source linkage stays out of public responses.
 */
class Test_Taxonomy extends Rolling_Coverage_TestCase {

	/**
	 * Fetch a coverage through the core terms route.
	 *
	 * @param int    $coverage_id Coverage term ID.
	 * @param string $context     REST context.
	 * @return array Response data.
	 */
	private static function get_coverage_via_rest( $coverage_id, $context ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/' . Taxonomy::REST_BASE . '/' . $coverage_id );
		$request->set_param( 'context', $context );
		return rest_get_server()->dispatch( $request )->get_data();
	}

	/**
	 * Create or update a coverage through the core terms route, as the
	 * coverage drawer does.
	 *
	 * @param array    $meta        Term meta to send.
	 * @param int|null $coverage_id Coverage to update, or null to create one.
	 * @return WP_REST_Response
	 */
	private static function save_coverage_via_rest( array $meta, $coverage_id = null ) {
		$path    = '/wp/v2/' . Taxonomy::REST_BASE . ( $coverage_id ? '/' . $coverage_id : '' );
		$request = new WP_REST_Request( 'POST', $path );
		$request->set_param( 'name', 'Election night' );
		$request->set_param( 'meta', $meta );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Canonical URLs feed push-notification links, so only URLs on this site
	 * are stored.
	 */
	public function test_canonical_url_must_be_on_this_site() {
		$on_site_url = home_url( '/live/election-night/' );

		$this->assertSame( $on_site_url, Taxonomy::sanitize_canonical_url( $on_site_url ), 'A URL on this site should be kept.' );
		$this->assertSame( '', Taxonomy::sanitize_canonical_url( 'https://elsewhere.example.test/live/' ), 'A URL on another host should be refused.' );
		$this->assertSame( '', Taxonomy::sanitize_canonical_url( 'javascript:alert(1)' ), 'A non-http URL should be refused.' );
	}

	/**
	 * The host comparison ignores case, so a differently-cased copy of the
	 * site's own URL is still accepted.
	 */
	public function test_canonical_url_host_comparison_ignores_case() {
		$site_host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$uppercase_url = 'http://' . strtoupper( $site_host ) . '/live/';

		$this->assertSame( $uppercase_url, Taxonomy::sanitize_canonical_url( $uppercase_url ) );
	}

	/**
	 * The sanitizer is wired to the meta key, so the rule holds for every
	 * writer, not only for callers that remember to sanitize.
	 */
	public function test_off_site_canonical_url_is_not_stored() {
		$coverage_id = self::create_coverage();

		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, 'https://elsewhere.example.test/live/' );

		$this->assertSame( '', get_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, true ) );
	}

	/**
	 * Archiving a coverage snapshots its last activity as the end time, and
	 * re-archiving after more activity refreshes the snapshot.
	 */
	public function test_archiving_snapshots_the_last_activity_as_the_end_time() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, '2026-01-01 20:00:00' );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );

		$this->assertSame( '2026-01-01 20:00:00', get_term_meta( $coverage_id, Taxonomy::END_TIME_META_KEY, true ), 'The first archive should snapshot the last activity.' );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ACTIVE );
		update_term_meta( $coverage_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, '2026-01-02 09:30:00' );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );

		$this->assertSame( '2026-01-02 09:30:00', get_term_meta( $coverage_id, Taxonomy::END_TIME_META_KEY, true ), 'Re-archiving should refresh the snapshot.' );
	}

	/**
	 * Pausing a coverage is not an ending, so no end time is recorded.
	 */
	public function test_pausing_does_not_record_an_end_time() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, '2026-01-01 20:00:00' );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_PAUSED );

		$this->assertSame( '', get_term_meta( $coverage_id, Taxonomy::END_TIME_META_KEY, true ) );
	}

	/**
	 * The entry count on a coverage includes unpublished entries, because the
	 * admin list shows them, but leaves out trashed ones.
	 */
	public function test_entry_count_includes_drafts_and_excludes_trash() {
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id );
		self::create_entry( $coverage_id, [ 'post_status' => 'draft' ] );
		wp_trash_post( self::create_entry( $coverage_id ) );

		$this->assertSame( 2, get_term( $coverage_id )->count );
	}

	/**
	 * Trashing a coverage only flips its status. Its entries are left alone
	 * so the coverage can be restored as it was.
	 */
	public function test_trashing_a_coverage_leaves_its_entries_untouched() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id );

		$response = self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );

		$this->assertSame( 200, $response->get_status(), 'The request should succeed.' );
		$this->assertSame( 'trash', get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be marked as trashed.' );
		$this->assertSame( 'publish', get_post_status( $entry_id ), 'The entry should keep its status.' );
	}

	/**
	 * Restore brings a trashed coverage with no status kept from before the
	 * trash back as active.
	 */
	public function test_restoring_a_trashed_coverage_makes_it_active() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage( 'trash' );

		$response = self::dispatch( 'POST', "/coverages/{$coverage_id}/restore" );

		$this->assertSame( 200, $response->get_status(), 'The request should succeed.' );
		$this->assertSame( Taxonomy::STATUS_ACTIVE, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be active again.' );
	}

	/**
	 * Restore puts a coverage back in the status it had when it was trashed,
	 * so trashing and restoring an ended coverage doesn't reopen it.
	 *
	 * @dataProvider provide_statuses_before_trash
	 *
	 * @param string $status Status the coverage had before it was trashed.
	 */
	public function test_restore_brings_a_coverage_back_in_the_status_it_had( $status ) {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage( $status );

		self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );
		$response = self::dispatch( 'POST', "/coverages/{$coverage_id}/restore" );

		$this->assertSame( 200, $response->get_status(), 'The request should succeed.' );
		$this->assertSame( $status, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be back in its status.' );
		$this->assertFalse( metadata_exists( 'term', $coverage_id, Taxonomy::STATUS_BEFORE_TRASH_META_KEY ), 'The kept status should be cleared.' );
	}

	/**
	 * Statuses a coverage can have when it is trashed.
	 *
	 * @return array
	 */
	public function provide_statuses_before_trash() {
		return [
			'live'   => [ Taxonomy::STATUS_ACTIVE ],
			'paused' => [ Taxonomy::STATUS_PAUSED ],
			'ended'  => [ Taxonomy::STATUS_ARCHIVED ],
		];
	}

	/**
	 * Trashing a coverage that is already in the trash keeps the status it had
	 * before the first trash.
	 */
	public function test_trashing_a_trashed_coverage_keeps_its_earlier_status() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage( Taxonomy::STATUS_ARCHIVED );

		self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );
		self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );
		self::dispatch( 'POST', "/coverages/{$coverage_id}/restore" );

		$this->assertSame( Taxonomy::STATUS_ARCHIVED, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ) );
	}

	/**
	 * An ended coverage restored from the trash keeps its end time, though
	 * its last activity changed while it was in the trash.
	 */
	public function test_restoring_an_ended_coverage_keeps_its_end_time() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, '2026-01-01 20:00:00' );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );

		self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );
		update_term_meta( $coverage_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, '2026-01-03 08:00:00' );
		self::dispatch( 'POST', "/coverages/{$coverage_id}/restore" );

		$this->assertSame( '2026-01-01 20:00:00', get_term_meta( $coverage_id, Taxonomy::END_TIME_META_KEY, true ) );
	}

	/**
	 * Restore is not a back door out of Archive Mode: it only acts on
	 * coverages that are in the trash.
	 */
	public function test_restore_does_not_reopen_an_archived_coverage() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage( Taxonomy::STATUS_ARCHIVED );

		$response = self::dispatch( 'POST', "/coverages/{$coverage_id}/restore" );

		$this->assertSame( 400, $response->get_status(), 'The request should be refused.' );
		$this->assertSame( Taxonomy::STATUS_ARCHIVED, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should stay archived.' );
	}

	/**
	 * Deleting a coverage removes the term right away and leaves its entries
	 * to a scheduled cleanup, so the request stays fast on large coverages.
	 */
	public function test_deleting_a_coverage_schedules_the_entry_cleanup() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id );

		$response = self::dispatch( 'DELETE', "/coverages/{$coverage_id}" );

		$this->assertSame( 200, $response->get_status(), 'The request should succeed.' );
		$this->assertNull( get_term( $coverage_id ), 'The coverage should be gone.' );
		$this->assertNotNull( get_post( $entry_id ), 'The entry should still exist until the cleanup runs.' );
		$this->assertNotFalse( wp_next_scheduled( Post_Type::CLEANUP_CRON_HOOK ), 'The cleanup should be scheduled.' );
	}

	/**
	 * Lifecycle routes answer 404 for a term that is not a coverage.
	 */
	public function test_lifecycle_routes_only_act_on_coverages() {
		self::log_in_as( 'editor' );
		$category_id = self::factory()->category->create();

		$response = self::dispatch( 'DELETE', "/coverages/{$category_id}" );

		$this->assertSame( 404, $response->get_status(), 'The request should not find a coverage.' );
		$this->assertNotNull( get_term( $category_id ), 'The category should be untouched.' );
	}

	/**
	 * Authors write entries but do not manage coverages.
	 */
	public function test_authors_cannot_trash_a_coverage() {
		self::log_in_as( 'author' );
		$coverage_id = self::create_coverage();

		$response = self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );

		$this->assertSame( 403, $response->get_status(), 'The request should be refused.' );
		$this->assertSame( Taxonomy::STATUS_ACTIVE, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should stay active.' );
	}

	/**
	 * The taxonomy isn't hierarchical, so core lets anyone who can assign
	 * coverages create one; creating needs manage_categories here, as in the
	 * dashboard.
	 *
	 * @dataProvider provide_roles_without_manage_categories
	 *
	 * @param string $role User role.
	 */
	public function test_users_without_manage_categories_cannot_create_a_coverage( $role ) {
		self::log_in_as( $role );

		$response = self::save_coverage_via_rest( [] );

		$this->assertSame( 403, $response->get_status(), 'The request should be refused.' );
		$this->assertSame( 'rest_cannot_create', $response->as_error()->get_error_code(), 'The refusal should use core\'s error code.' );
		$this->assertEmpty( term_exists( 'Election night', Taxonomy::TAXONOMY_SLUG ), 'No coverage should be created.' );
	}

	/**
	 * Roles that write entries but don't manage coverages.
	 *
	 * @return array[]
	 */
	public function provide_roles_without_manage_categories() {
		return [
			'contributor' => [ 'contributor' ],
			'author'      => [ 'author' ],
		];
	}

	/**
	 * Contributors still file their entries into a coverage.
	 */
	public function test_contributors_can_assign_an_entry_to_a_coverage() {
		$coverage_id = self::create_coverage( Taxonomy::STATUS_ACTIVE );
		self::log_in_as( 'contributor' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Post_Type::REST_BASE );
		$request->set_param( 'title', 'Polls close' );
		$request->set_param( Taxonomy::REST_BASE, [ $coverage_id ] );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), 'The entry should be created.' );
		$this->assertSame( [ $coverage_id ], wp_get_object_terms( $response->get_data()['id'], Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] ), 'The entry should be in the coverage.' );
	}

	/**
	 * Editors add coverages from the coverage drawer, which sends every
	 * field, Advertising included.
	 */
	public function test_editors_can_add_a_coverage_with_ads_turned_off() {
		self::log_in_as( 'editor' );

		$response = self::save_coverage_via_rest(
			[
				Taxonomy::STATUS_META_KEY        => Taxonomy::STATUS_ACTIVE,
				Taxonomy::CANONICAL_URL_META_KEY => '',
				Taxonomy::ADS_DISABLED_META_KEY  => true,
			]
		);

		$this->assertSame( 201, $response->get_status(), 'The coverage should be created.' );
		$this->assertTrue( (bool) get_term_meta( $response->get_data()['id'], Taxonomy::ADS_DISABLED_META_KEY, true ), 'Ads should be turned off for the coverage.' );
	}

	/**
	 * The coverage drawer sends Advertising with every save, even when it is
	 * unchanged. This coverage has no stored Advertising value, so core checks
	 * the permission for it, and an Editor's pause must not fail over it.
	 */
	public function test_an_unchanged_advertising_flag_does_not_fail_an_editors_save() {
		self::log_in_as( 'editor' );
		$coverage_id = self::create_coverage();

		$response = self::save_coverage_via_rest(
			[
				Taxonomy::STATUS_META_KEY        => Taxonomy::STATUS_PAUSED,
				Taxonomy::CANONICAL_URL_META_KEY => '',
				Taxonomy::ADS_DISABLED_META_KEY  => false,
			],
			$coverage_id
		);

		$this->assertSame( 200, $response->get_status(), 'The edit should be saved.' );
		$this->assertSame( Taxonomy::STATUS_PAUSED, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be paused.' );
	}

	/**
	 * The terms route is public, so the chat-source linkage is removed from
	 * everything except edit-context responses.
	 */
	public function test_chat_source_linkage_is_only_exposed_in_edit_context() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Taxonomy::META_SLACK_CHANNEL_ID, 'C0TESTCHAN' );
		update_term_meta( $coverage_id, Taxonomy::META_SLACK_CHANNEL_NAME, 'test-channel' );
		update_term_meta( $coverage_id, Taxonomy::META_SOURCE, 'slack' );
		update_term_meta( $coverage_id, Taxonomy::META_SOURCE_REF, 'C0TESTCHAN' );

		// Logged out, every linkage key is hidden.
		wp_set_current_user( 0 );
		$public_meta = self::get_coverage_via_rest( $coverage_id, 'view' )['meta'];

		// Named rather than read from RESTRICTED_META or VIEWABLE_META, so a key drop can't drop its check.
		$this->assertArrayNotHasKey( Taxonomy::META_SLACK_CHANNEL_ID, $public_meta, 'The Slack channel ID should be hidden from the public response.' );
		$this->assertArrayNotHasKey( Taxonomy::META_SLACK_CHANNEL_NAME, $public_meta, 'The Slack channel name should be hidden from the public response.' );
		$this->assertArrayNotHasKey( Taxonomy::META_SOURCE, $public_meta, 'The chat source should be hidden from the public response.' );
		$this->assertArrayNotHasKey( Taxonomy::META_SOURCE_REF, $public_meta, 'The chat source reference should be hidden from the public response.' );
		$this->assertArrayHasKey( Taxonomy::STATUS_META_KEY, $public_meta, 'Non-sensitive meta should stay public.' );

		// Contributors pass the edit_posts gate, but source keys stay manager-only.
		self::log_in_as( 'contributor' );
		$contributor_meta = self::get_coverage_via_rest( $coverage_id, 'view' )['meta'];

		$this->assertArrayHasKey( Taxonomy::META_SLACK_CHANNEL_ID, $contributor_meta, 'The Slack channel ID should be visible to contributors.' );
		$this->assertArrayHasKey( Taxonomy::META_SLACK_CHANNEL_NAME, $contributor_meta, 'The Slack channel name should be visible to contributors.' );
		$this->assertArrayNotHasKey( Taxonomy::META_SOURCE, $contributor_meta, 'The chat source should stay hidden from contributors.' );
		$this->assertArrayNotHasKey( Taxonomy::META_SOURCE_REF, $contributor_meta, 'The chat source reference should stay hidden from contributors.' );

		// The edit context still carries the linkage.
		self::log_in_as( 'editor' );
		$edit_meta = self::get_coverage_via_rest( $coverage_id, 'edit' )['meta'];

		$this->assertSame( 'C0TESTCHAN', $edit_meta[ Taxonomy::META_SLACK_CHANNEL_ID ], 'The edit context should include the linkage.' );
	}

	/**
	 * The description is an internal note, so only edit-context responses
	 * carry it.
	 */
	public function test_description_is_only_exposed_in_edit_context() {
		$coverage_id = self::create_coverage( '', [ 'description' => 'Embargoed until 9pm.' ] );

		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'description', self::get_coverage_via_rest( $coverage_id, 'view' ), 'The description should be hidden from the public response.' );

		self::log_in_as( 'author' );
		$this->assertArrayNotHasKey( 'description', self::get_coverage_via_rest( $coverage_id, 'view' ), 'The description should be hidden from view-context responses for plugin users too.' );

		self::log_in_as( 'editor' );
		$this->assertSame( 'Embargoed until 9pm.', self::get_coverage_via_rest( $coverage_id, 'edit' )['description'], 'The edit context should include the description.' );
	}

	/**
	 * The coverage exposes the newest published page embedding it, found
	 * inside nested blocks, and the next one once that page is unpublished.
	 */
	public function test_map_page_is_the_newest_published_page_showing_the_coverage() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$coverage_id = self::create_coverage();
		$other_id    = self::create_coverage();
		$block       = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->';

		$older_id  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_date'    => '2026-01-01 10:00:00',
				'post_content' => $block,
			]
		);
		$newest_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_date'    => '2026-02-01 10:00:00',
				'post_content' => '<!-- wp:group --><div class="wp-block-group">' . $block . '</div><!-- /wp:group -->',
			]
		);
		self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_date'    => '2026-03-01 10:00:00',
				'post_content' => $block,
			]
		);

		Placements::rebuild();

		$this->assertSame( $newest_id, Placements::page_id( $coverage_id ), 'The newest published page should win over older and draft ones.' );
		$this->assertSame( 0, Placements::page_id( $other_id ), 'A coverage no page embeds should have no page.' );

		wp_update_post(
			[
				'ID'          => $newest_id,
				'post_status' => 'draft',
			]
		);
		Placements::rebuild();

		$this->assertSame( $older_id, Placements::page_id( $coverage_id ), 'Unpublishing the newest page should hand over to the next one.' );
	}

	/**
	 * A post that only embeds a capped block is never the coverage page,
	 * while one that also embeds an uncapped block still can be.
	 */
	public function test_map_page_skips_posts_that_only_embed_a_capped_block() {
		$coverage_id = self::create_coverage();
		$full        = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->';
		$capped      = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . ',"latestOnly":true} /-->';

		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_date'    => '2026-01-01 10:00:00',
				'post_content' => $full,
			]
		);
		$only_capped_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_date'    => '2026-02-01 10:00:00',
				'post_content' => $capped,
			]
		);

		Placements::rebuild();

		$this->assertSame( $page_id, Placements::page_id( $coverage_id ), 'A capped-only post should be skipped.' );

		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => $capped,
			]
		);

		Placements::rebuild();

		$this->assertSame( 0, Placements::page_id( $coverage_id ), 'With only capped blocks there is no page.' );

		wp_update_post(
			[
				'ID'           => $only_capped_id,
				'post_content' => $capped . '<!-- wp:group --><div class="wp-block-group">' . $full . '</div><!-- /wp:group -->',
			]
		);

		Placements::rebuild();

		$this->assertSame( $only_capped_id, Placements::page_id( $coverage_id ), 'A post with a capped and an uncapped block is eligible.' );
	}

	/**
	 * A coverage with a full-feed page but no saved main page, as coverages
	 * were before main pages were saved.
	 *
	 * @return array{0: int, 1: int} Coverage term ID and page ID.
	 */
	private static function coverage_with_unsaved_page(): array {
		$coverage_id = self::create_coverage();
		$page_id     = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->',
			]
		);
		delete_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY );
		Placements::rebuild();

		return [ $coverage_id, $page_id ];
	}

	/**
	 * Once the one-time fill has run, the page a coverage's links lead to is
	 * only ever its saved main page, never one looked up on the fly, so it
	 * can't move unless an editor changes it.
	 */
	public function test_page_url_is_only_the_saved_value() {
		[ $coverage_id ] = self::coverage_with_unsaved_page();
		update_option( Main_Page::FILLED_OPTION, 1 );

		$this->assertSame( '', Taxonomy::get_coverage_page_url( $coverage_id ) );
	}

	/**
	 * Until the one-time fill runs, a coverage with no saved main page uses
	 * the page the fill will save, so links and notifications keep working
	 * between a site's update and the fill.
	 */
	public function test_page_url_uses_the_found_page_until_the_fill_runs() {
		[ $coverage_id, $page_id ] = self::coverage_with_unsaved_page();
		delete_option( Main_Page::FILLED_OPTION );

		$this->assertSame( get_permalink( $page_id ), Taxonomy::get_coverage_page_url( $coverage_id ) );
	}

	/**
	 * Before the fill, a found page that was unpublished or given a password
	 * since the map was built isn't used, so readers and notifications aren't
	 * sent to a page they can't open.
	 *
	 * @dataProvider data_page_changes_that_hide_it
	 *
	 * @param array $change Post fields that hide the page from readers.
	 */
	public function test_page_url_skips_a_found_page_readers_cannot_open( array $change ) {
		[ $coverage_id, $page_id ] = self::coverage_with_unsaved_page();
		delete_option( Main_Page::FILLED_OPTION );
		wp_update_post( array_merge( [ 'ID' => $page_id ], $change ) );

		$this->assertSame( $page_id, Placements::page_id( $coverage_id ), 'The map still lists the page until it rebuilds.' );
		$this->assertSame( '', Taxonomy::get_coverage_page_url( $coverage_id ) );
	}

	/**
	 * Changes that keep readers from opening a page.
	 *
	 * @return array[]
	 */
	public function data_page_changes_that_hide_it(): array {
		return [
			'unpublished'   => [ [ 'post_status' => 'draft' ] ],
			'password-only' => [ [ 'post_password' => 'secret' ] ],
		];
	}

	/**
	 * A canonical URL is where share links and notifications send readers,
	 * so it wins over the newest embedding page.
	 */
	public function test_page_url_prefers_the_canonical_url() {
		$coverage_id   = self::create_coverage();
		$canonical_url = home_url( '/live/election-night/' );

		self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->',
			]
		);
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, $canonical_url );

		$this->assertSame( $canonical_url, Taxonomy::get_coverage_page_url( $coverage_id ) );
	}

	/**
	 * The page lookup scans post content, so it only runs for users who can
	 * reach the admin that shows it.
	 */
	public function test_page_url_is_empty_for_users_who_cannot_edit_posts() {
		$coverage_id = self::create_coverage();

		self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->',
			]
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( '', self::get_coverage_via_rest( $coverage_id, 'view' )[ Taxonomy::PAGE_URL_REST_FIELD ] );
	}

	/**
	 * Whether an action clears the coverage-page lookup.
	 *
	 * @param callable $action Action to run.
	 * @return bool
	 */
	private static function clears_page_lookup( callable $action ): bool {
		update_option( Placements::OPTION, self::stored_map( [ 1 => 1 ] ), false );
		delete_option( Placements::STALE_OPTION );

		$action();

		return false !== get_option( Placements::STALE_OPTION );
	}

	/**
	 * A stored placements map holding only the given page lookup.
	 *
	 * @param array $pages Map of coverage ID => page ID.
	 * @return array
	 */
	private static function stored_map( array $pages ): array {
		return [
			'pages'    => $pages,
			'places'   => [],
			'breakout' => [],
			'patterns' => [],
			'theme'    => get_stylesheet() . '@' . wp_get_theme()->get( 'Version' ),
		];
	}

	/**
	 * Capped feeds look the page up on every front-end render, so a save
	 * never waits on the scan: it marks the map out of date and schedules one
	 * rebuild as the request ends, readers keep the stored map until it runs,
	 * and a change made while it runs leaves the map marked for the next one.
	 */
	public function test_a_change_schedules_one_rebuild_and_readers_keep_the_stored_map() {
		$coverage_id = self::create_coverage();
		update_option( Placements::OPTION, self::stored_map( [] ), false );
		delete_option( Placements::STALE_OPTION );
		wp_clear_scheduled_hook( Placements::REBUILD_HOOK );
		$block = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->';

		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $block,
			]
		);

		$this->assertSame( 0, Placements::page_id( $coverage_id ), 'Readers keep the stored map until the rebuild runs.' );
		$this->assertSame( 10, has_action( 'shutdown', [ Placements::class, 'schedule_rebuild' ] ), 'The rebuild is scheduled as the request ends.' );
		$this->assertFalse( wp_next_scheduled( Placements::REBUILD_HOOK ), 'Not before.' );

		Placements::schedule_rebuild();
		Placements::schedule_rebuild();

		$this->assertCount( 1, array_filter( _get_cron_array(), fn( $events ) => isset( $events[ Placements::REBUILD_HOOK ] ) ), 'One rebuild is scheduled.' );

		do_action( Placements::REBUILD_HOOK );

		$this->assertSame( [ $coverage_id => $page_id ], get_option( Placements::OPTION )['pages'] );
		$this->assertFalse( get_option( Placements::STALE_OPTION ), 'The rebuild clears the mark.' );

		Placements::flush();
		$changed_mid_build = false;
		$change_mid_build  = function ( $query ) use ( &$changed_mid_build ) {
			if ( ! $changed_mid_build && str_contains( $query, 'ORDER BY post_date DESC' ) ) {
				$changed_mid_build = true;
				Placements::flush();
			}
			return $query;
		};
		add_filter( 'query', $change_mid_build );
		do_action( Placements::REBUILD_HOOK );
		remove_filter( 'query', $change_mid_build );

		$this->assertTrue( $changed_mid_build );
		$this->assertNotFalse( get_option( Placements::STALE_OPTION ), 'A change made during the rebuild keeps the map marked out of date.' );
	}

	/**
	 * Without a stored map, the front end never builds one: it schedules a
	 * build and has no page until it runs.
	 */
	public function test_the_front_end_schedules_a_missing_map_instead_of_building_it() {
		$coverage_id = self::create_coverage();
		$page_id     = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->',
			]
		);
		delete_option( Placements::OPTION );
		delete_option( Placements::STALE_OPTION );
		remove_all_actions( 'shutdown' );

		$this->assertSame( 0, Placements::page_id( $coverage_id ) );
		$this->assertFalse( get_option( Placements::OPTION ), 'Nothing was built.' );
		$this->assertSame( 10, has_action( 'shutdown', [ Placements::class, 'schedule_rebuild' ] ), 'A build is scheduled as the request ends.' );

		remove_all_actions( 'shutdown' );
		Placements::page_id( $coverage_id );

		$this->assertFalse( has_action( 'shutdown', [ Placements::class, 'schedule_rebuild' ] ), 'Once per request.' );

		Placements::flush();
		remove_all_actions( 'shutdown' );
		Placements::page_id( $coverage_id );

		$this->assertSame( 10, has_action( 'shutdown', [ Placements::class, 'schedule_rebuild' ] ), 'Even with an out-of-date mark left behind, for instance by a build that died.' );

		Placements::rebuild();

		$this->assertSame( $page_id, Placements::page_id( $coverage_id ) );
	}

	/**
	 * Entries and revisions change constantly during live coverage, so saving
	 * them keeps the page lookup cached; saving a page with the block clears it.
	 */
	public function test_only_pages_that_can_host_the_block_clear_the_page_lookup() {
		$block = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":1} /-->';

		$this->assertFalse(
			self::clears_page_lookup(
				function () use ( $block ) {
					$entry_id = self::factory()->post->create(
						[
							'post_type'    => Post_Type::CPT_SLUG,
							'post_content' => $block,
						]
					);
					self::factory()->post->create(
						[
							'post_type'    => 'revision',
							'post_status'  => 'inherit',
							'post_parent'  => $entry_id,
							'post_content' => $block,
						]
					);
				}
			),
			'Entry and revision writes should keep the lookup cached.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => self::factory()->post->create(
					[
						'post_type'    => 'page',
						'post_content' => $block,
					]
				)
			),
			'Saving a page with the block should clear the lookup.'
		);
	}

	/**
	 * Only posts that hold the block, or held it before the change, can
	 * change which page shows a coverage, so other writes keep the lookup.
	 */
	public function test_only_changes_to_posts_holding_the_block_clear_the_page_lookup() {
		$block    = '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":1} /-->';
		$plain_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$host_id  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $block,
			]
		);

		$this->assertFalse( self::clears_page_lookup( fn() => self::factory()->post->create( [ 'post_type' => 'page' ] ) ), 'A new page without the block keeps the lookup.' );
		$this->assertFalse(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'         => $plain_id,
						'post_title' => 'Renamed',
					]
				)
			),
			'Editing a page without the block keeps the lookup.'
		);
		$this->assertFalse(
			self::clears_page_lookup(
				fn() => self::factory()->comment->create(
					[
						'comment_post_ID'  => $host_id,
						'comment_approved' => 1,
					]
				)
			),
			'An approved comment on the page keeps the lookup.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => self::factory()->post->create(
					[
						'post_type'    => 'page',
						'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":1,"latestOnly":true} /-->',
					]
				)
			),
			'A capped block is a placement too, so a page holding one clears the lookup.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'           => $plain_id,
						'post_content' => $block,
					]
				)
			),
			'Adding the block clears the lookup.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'           => $plain_id,
						'post_content' => 'No block.',
					]
				)
			),
			'Removing the block clears the lookup.'
		);
		$this->assertFalse(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'         => $host_id,
						'post_title' => 'Renamed',
					]
				)
			),
			'Renaming a page with the block keeps the lookup; titles are read when listed.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'           => $host_id,
						'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":2} /-->',
					]
				)
			),
			'Pointing the block at another coverage clears the lookup.'
		);
		$this->assertTrue(
			self::clears_page_lookup(
				fn() => wp_update_post(
					[
						'ID'        => $host_id,
						'post_date' => '2020-01-01 10:00:00',
					]
				)
			),
			'Redating a page with the block clears the lookup, since the newest page wins.'
		);
		$this->assertTrue( self::clears_page_lookup( fn() => wp_trash_post( $host_id ) ), 'Trashing a page with the block clears the lookup.' );
		$this->assertFalse( self::clears_page_lookup( fn() => wp_delete_post( $host_id, true ) ), 'Deleting a trashed page keeps the lookup.' );
		$other_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $block,
			]
		);
		$this->assertTrue( self::clears_page_lookup( fn() => wp_delete_post( $other_id, true ) ), 'Deleting a published page with the block clears the lookup.' );
	}

	/**
	 * A scheduled page publishes without an update, so the status change
	 * itself clears the lookup.
	 */
	public function test_publishing_a_scheduled_page_with_the_block_clears_the_page_lookup() {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'future',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":1} /-->',
			]
		);

		$this->assertTrue( self::clears_page_lookup( fn() => wp_publish_post( $page_id ) ) );
	}
}
