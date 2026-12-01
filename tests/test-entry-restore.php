<?php
/**
 * Tests for restoring trashed entries and cleaning up orphaned ones.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Archive_Mode;
use Newspack_Rolling_Coverage\Post_Type;
use Newspack_Rolling_Coverage\Taxonomy;

/**
 * An entry only makes sense inside a coverage, so restoring one also has to
 * find it a coverage: the one it still has, the one it remembers, or a
 * recovery coverage created for the purpose. Entries left with none are
 * deleted by the cleanup cron.
 */
class Test_Entry_Restore extends Rolling_Coverage_TestCase {

	/**
	 * Log in as someone who can restore any entry.
	 */
	public function set_up() {
		parent::set_up();
		self::log_in_as( 'editor' );
	}

	/**
	 * Create a trashed entry whose coverage has been permanently deleted.
	 *
	 * @param int $coverage_id Coverage the entry belonged to. Deleted unless it is already gone.
	 * @return int Entry post ID.
	 */
	private static function create_trashed_entry_of_deleted_coverage( $coverage_id ) {
		$entry_id = self::create_entry( $coverage_id );
		wp_trash_post( $entry_id );
		wp_delete_term( $coverage_id, Taxonomy::TAXONOMY_SLUG );
		return $entry_id;
	}

	/**
	 * The coverage an entry is currently assigned to.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return WP_Term|null
	 */
	private static function get_entry_coverage( $entry_id ) {
		$coverages = wp_get_post_terms( $entry_id, Taxonomy::TAXONOMY_SLUG );
		return $coverages ? $coverages[0] : null;
	}

	/**
	 * Restoring an entry brings a trashed coverage back with it, since a
	 * live entry in a trashed coverage would be unreachable.
	 */
	public function test_restoring_an_entry_reactivates_its_trashed_coverage() {
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id, [ 'post_status' => 'draft' ] );
		wp_trash_post( $entry_id );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, 'trash' );

		$result = self::dispatch( 'POST', "/entries/{$entry_id}/restore" )->get_data();

		$this->assertSame( 'draft', get_post_status( $entry_id ), 'The entry should return to the status it had before the trash.' );
		$this->assertSame( Taxonomy::STATUS_ACTIVE, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be active again.' );
		$this->assertSame( $coverage_id, $result['coverageId'], 'The response should name the coverage.' );
		$this->assertFalse( $result['coverageCreated'], 'No recovery coverage should be created.' );
	}

	/**
	 * When the coverage was deleted, the entry goes into a recovery coverage
	 * named after the original.
	 */
	public function test_entry_of_a_deleted_coverage_is_restored_into_a_recovery_coverage() {
		$coverage_id = self::create_coverage(
			'',
			[
				'name' => 'Election Night',
				'slug' => 'election-night',
			]
		);
		$entry_id    = self::create_trashed_entry_of_deleted_coverage( $coverage_id );

		$result            = self::dispatch( 'POST', "/entries/{$entry_id}/restore" )->get_data();
		$recovery_coverage = self::get_entry_coverage( $entry_id );

		$this->assertTrue( $result['coverageCreated'], 'The response should say a coverage was created.' );
		$this->assertSame( 'Election Night - recovery', $recovery_coverage->name, 'The recovery coverage should be named after the original.' );
		$this->assertSame( 'election-night-recovery', $recovery_coverage->slug, 'The recovery slug should be derived from the original slug.' );
		$this->assertSame( 'publish', get_post_status( $entry_id ), 'The entry should be restored.' );
	}

	/**
	 * Entries of the same deleted coverage end up together, whether they are
	 * restored in one bulk request or one at a time.
	 */
	public function test_entries_of_the_same_deleted_coverage_share_one_recovery_coverage() {
		$coverage_id     = self::create_coverage();
		$first_entry_id  = self::create_entry( $coverage_id );
		$second_entry_id = self::create_entry( $coverage_id );
		$third_entry_id  = self::create_trashed_entry_of_deleted_coverage( $coverage_id );
		wp_trash_post( $first_entry_id );
		wp_trash_post( $second_entry_id );

		self::dispatch( 'POST', '/entries/restore', [ 'entry_ids' => [ $first_entry_id, $second_entry_id ] ] );
		self::dispatch( 'POST', "/entries/{$third_entry_id}/restore" );

		$recovery_coverage_ids = array_unique(
			[
				self::get_entry_coverage( $first_entry_id )->term_id,
				self::get_entry_coverage( $second_entry_id )->term_id,
				self::get_entry_coverage( $third_entry_id )->term_id,
			]
		);

		$this->assertCount( 1, $recovery_coverage_ids );
	}

	/**
	 * With no coverage and no memory of one, the entry stays in the trash
	 * rather than being restored somewhere arbitrary.
	 */
	public function test_entry_with_no_coverage_context_stays_in_the_trash() {
		$entry_id = self::create_entry();
		wp_trash_post( $entry_id );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 400, $response->get_status(), 'The request should be refused.' );
		$this->assertSame( 'rolling_coverage_no_recovery_context', $response->get_data()['code'], 'The refusal should explain the missing context.' );
		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should stay in the trash.' );
	}

	/**
	 * Restoring out of the trash would add an entry to the archived record,
	 * of an ended coverage, or of one that ended and is itself in the trash,
	 * which the entry's restore would otherwise take out of the trash.
	 *
	 * @dataProvider provide_ended_coverage_cases
	 *
	 * @param bool $trash_the_coverage Whether the ended coverage is then trashed.
	 */
	public function test_entry_of_an_archived_coverage_cannot_be_restored( $trash_the_coverage ) {
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id );
		wp_trash_post( $entry_id );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );
		if ( $trash_the_coverage ) {
			self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );
		}

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 403, $response->get_status(), 'The request should be refused.' );
		$this->assertStringContainsString( '“Ended”', $response->get_data()['message'], "The refusal should name the coverage's status." );
		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should stay in the trash.' );
		$this->assertSame( $trash_the_coverage ? 'trash' : Taxonomy::STATUS_ARCHIVED, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should keep its status.' );
	}

	/**
	 * An ended coverage, on its own and in the trash.
	 *
	 * @return array
	 */
	public function provide_ended_coverage_cases() {
		return [
			'ended'               => [ false ],
			'ended, then trashed' => [ true ],
		];
	}

	/**
	 * Restoring an entry brings its trashed coverage back in the status it
	 * had, not Live.
	 */
	public function test_restoring_an_entry_brings_its_trashed_coverage_back_as_it_was() {
		$coverage_id = self::create_coverage( Taxonomy::STATUS_PAUSED );
		$entry_id    = self::create_entry( $coverage_id );
		wp_trash_post( $entry_id );
		self::dispatch( 'POST', "/coverages/{$coverage_id}/trash" );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 200, $response->get_status(), 'The request should succeed.' );
		$this->assertSame( Taxonomy::STATUS_PAUSED, get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should be paused again.' );
	}

	/**
	 * An archived entry of an open coverage stays in the trash, and the
	 * refusal blames the entry, not its coverage.
	 */
	public function test_archived_entry_cannot_be_restored() {
		$entry_id = self::create_entry( self::create_coverage() );
		update_post_meta( $entry_id, Archive_Mode::ENTRY_ARCHIVED_META_KEY, time() );
		wp_trash_post( $entry_id );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 403, $response->get_status(), 'The request should be refused.' );
		$this->assertStringNotContainsString( 'coverage', $response->get_data()['message'], 'The refusal should not blame the coverage.' );
		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should stay in the trash.' );
	}

	/**
	 * A bulk restore checks permission per entry: entries the user cannot
	 * edit are reported as failures and left alone, without failing the rest.
	 */
	public function test_bulk_restore_skips_entries_the_user_cannot_edit() {
		$coverage_id     = self::create_coverage();
		$author_id       = self::log_in_as( 'author' );
		$own_entry_id    = self::create_entry( $coverage_id, [ 'post_author' => $author_id ] );
		$others_entry_id = self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'role' => 'editor' ] ) ] );
		wp_trash_post( $own_entry_id );
		wp_trash_post( $others_entry_id );

		$results = self::dispatch( 'POST', '/entries/restore', [ 'entry_ids' => [ $own_entry_id, $others_entry_id ] ] )->get_data()['results'];

		$this->assertSame(
			[
				$own_entry_id    => true,
				$others_entry_id => false,
			],
			wp_list_pluck( $results, 'restored', 'entryId' ),
			'Only the entry the author owns should be restored.'
		);
		$this->assertSame( 'trash', get_post_status( $others_entry_id ), "The other user's entry should stay in the trash." );
	}

	/**
	 * The single restore endpoint checks permission per entry: an author may
	 * restore an entry they own.
	 */
	public function test_author_can_restore_their_own_entry_via_single_endpoint() {
		$coverage_id = self::create_coverage();
		$author_id   = self::log_in_as( 'author' );
		$entry_id    = self::create_entry( $coverage_id, [ 'post_author' => $author_id ] );
		wp_trash_post( $entry_id );

		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should start in the trash.' );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore", [] );

		$this->assertSame( 200, $response->get_status(), 'The author should be allowed to restore their own entry.' );
		$this->assertNotSame( 'trash', get_post_status( $entry_id ), 'The entry should be restored.' );
	}

	/**
	 * The single restore endpoint refuses to restore an entry the author does
	 * not own.
	 */
	public function test_author_cannot_restore_another_users_entry_via_single_endpoint() {
		$coverage_id = self::create_coverage();
		self::log_in_as( 'author' );
		$others_entry_id = self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'role' => 'editor' ] ) ] );
		wp_trash_post( $others_entry_id );

		$response = self::dispatch( 'POST', "/entries/{$others_entry_id}/restore", [] );

		$this->assertSame( 403, $response->get_status(), 'The author should not be allowed to restore another user\'s entry.' );
		$this->assertSame( 'trash', get_post_status( $others_entry_id ), "The other user's entry should stay in the trash." );
	}

	/**
	 * Restoring an entry from a trashed coverage must not reactivate the
	 * coverage for a user who cannot manage it; only an editor may.
	 */
	public function test_contributor_cannot_reactivate_a_trashed_coverage_by_restoring_an_entry() {
		$coverage_id = self::create_coverage();
		$contributor = self::log_in_as( 'contributor' );
		$entry_id    = self::create_entry(
			$coverage_id,
			[
				'post_author' => $contributor,
				'post_status' => 'draft',
			] 
		);
		wp_trash_post( $entry_id );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, 'trash' );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 403, $response->get_status(), 'A contributor should not be able to restore into a trashed coverage.' );
		$this->assertSame( 'trash', get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ), 'The coverage should stay trashed.' );
		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should stay in the trash.' );
	}

	/**
	 * Roles that can edit their own entries but not manage liveblogs, with
	 * the status their entry had before it was trashed.
	 *
	 * @return array[]
	 */
	public function entry_authors_without_coverage_rights(): array {
		return [
			'contributor' => [ 'contributor', 'draft' ],
			'author'      => [ 'author', 'publish' ],
		];
	}

	/**
	 * Restoring an entry whose coverage was permanently deleted would create a
	 * recovery coverage, which is an editorial action. A user who can edit
	 * the entry but not manage liveblogs must be refused and no coverage
	 * created.
	 *
	 * @dataProvider entry_authors_without_coverage_rights
	 *
	 * @param string $role        Role of the entry's author.
	 * @param string $post_status Entry status before it was trashed.
	 */
	public function test_entry_author_cannot_create_a_recovery_coverage_by_restoring_an_entry( string $role, string $post_status ) {
		$coverage_id = self::create_coverage(
			'',
			[
				'name' => 'Deleted Coverage',
				'slug' => 'deleted-coverage',
			]
		);
		$author_id   = self::log_in_as( $role );
		$entry_id    = self::create_entry(
			$coverage_id,
			[
				'post_author' => $author_id,
				'post_status' => $post_status,
			]
		);
		wp_trash_post( $entry_id );
		wp_delete_term( $coverage_id, Taxonomy::TAXONOMY_SLUG );

		$this->assertTrue( current_user_can( 'edit_post', $entry_id ), 'The author can edit the trashed entry, so the route lets the request through.' );

		$response = self::dispatch( 'POST', "/entries/{$entry_id}/restore" );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rolling_coverage_coverage_deleted', $response->get_data()['code'] );
		$this->assertSame( 'trash', get_post_status( $entry_id ), 'The entry should stay in the trash.' );
		$this->assertFalse( get_term_by( 'slug', 'deleted-coverage-recovery', Taxonomy::TAXONOMY_SLUG ), 'No recovery coverage should be created.' );
	}

	/**
	 * An entry remembers the first coverage it was assigned to, and keeps that
	 * memory when it is later moved, so recovery names the original.
	 */
	public function test_entry_remembers_its_first_coverage() {
		$first_coverage_id = self::create_coverage( '', [ 'slug' => 'first-coverage' ] );
		$entry_id          = self::create_entry( $first_coverage_id );

		wp_set_object_terms( $entry_id, [ self::create_coverage() ], Taxonomy::TAXONOMY_SLUG );

		$this->assertSame( $first_coverage_id, (int) get_post_meta( $entry_id, Post_Type::META_ORIGINAL_COVERAGE_ID, true ), 'The original coverage id should be kept.' );
		$this->assertSame( 'first-coverage', get_post_meta( $entry_id, Post_Type::META_ORIGINAL_COVERAGE_SLUG, true ), 'The original coverage slug should be kept.' );
	}

	/**
	 * The cleanup deletes entries whose coverage is gone and nothing else:
	 * not entries in a live coverage, and not entries that never had one.
	 */
	public function test_cleanup_deletes_only_entries_whose_coverage_was_deleted() {
		$deleted_coverage_id = self::create_coverage();
		$orphaned_entry_id   = self::create_entry( $deleted_coverage_id );
		$live_entry_id       = self::create_entry( self::create_coverage() );
		$unassigned_entry_id = self::create_entry();
		wp_delete_term( $deleted_coverage_id, Taxonomy::TAXONOMY_SLUG );

		Post_Type::cleanup_orphaned_entries();

		$this->assertNull( get_post( $orphaned_entry_id ), 'The orphaned entry should be deleted.' );
		$this->assertNotNull( get_post( $live_entry_id ), 'The entry in a live coverage should be kept.' );
		$this->assertNotNull( get_post( $unassigned_entry_id ), 'The entry that never had a coverage should be kept.' );
	}

	/**
	 * Trashed orphans are left for the user: they can still be restored into
	 * a recovery coverage.
	 */
	public function test_cleanup_leaves_trashed_orphans_restorable() {
		$trashed_orphan_id = self::create_trashed_entry_of_deleted_coverage( self::create_coverage() );

		Post_Type::cleanup_orphaned_entries();

		$this->assertNotNull( get_post( $trashed_orphan_id ) );
	}

	/**
	 * The cleanup works through large backlogs one batch per cron run.
	 */
	public function test_cleanup_reschedules_itself_while_orphans_remain() {
		$deleted_coverage_id = self::create_coverage();
		for ( $i = 0; $i <= Post_Type::CLEANUP_BATCH_SIZE; $i++ ) {
			self::create_entry( $deleted_coverage_id );
		}
		wp_delete_term( $deleted_coverage_id, Taxonomy::TAXONOMY_SLUG );

		Post_Type::cleanup_orphaned_entries();

		$this->assertNotFalse( wp_next_scheduled( Post_Type::CLEANUP_CRON_HOOK ), 'Another run should be scheduled for the remainder.' );

		wp_clear_scheduled_hook( Post_Type::CLEANUP_CRON_HOOK );
		Post_Type::cleanup_orphaned_entries();

		$this->assertFalse( wp_next_scheduled( Post_Type::CLEANUP_CRON_HOOK ), 'No further run is needed once the backlog is cleared.' );
	}
}
