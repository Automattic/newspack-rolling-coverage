<?php
/**
 * Tests for the date an entry gets when it is first published.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Post_Type;

/**
 * Readers see an entry's date as the time it was published. An entry
 * written ahead as a draft is dated when it goes out, unless an editor set
 * its date by hand.
 */
class Test_Entry_Publish_Date extends Rolling_Coverage_TestCase {

	/**
	 * Save an entry through the core entries route, as Quick Edit does.
	 *
	 * @param int   $entry_id Entry post ID.
	 * @param array $fields   Fields to save.
	 * @return WP_REST_Response
	 */
	private static function save_entry( $entry_id, array $fields ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Post_Type::REST_BASE . "/{$entry_id}" );

		foreach ( $fields as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A draft saved from Quick Edit an hour ago, in a new coverage.
	 *
	 * @return array{0: int, 1: string} The entry's ID and its GMT date.
	 */
	private static function draft_saved_an_hour_ago() {
		self::log_in_as( 'editor' );

		$entry_id = self::dispatch( 'POST', '/coverages/' . self::create_coverage() . '/entries' )->get_data()['id'];
		self::save_entry(
			$entry_id,
			[
				'status'  => 'draft',
				'content' => 'The final count is in.',
			]
		);

		return [ $entry_id, self::move_back_an_hour( $entry_id ) ];
	}

	/**
	 * Move an entry's dates an hour back, as if that long had passed since
	 * it was saved.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return string The entry's new GMT date. The test site runs on UTC.
	 */
	private static function move_back_an_hour( $entry_id ) {
		global $wpdb;

		$an_hour_ago = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			[
				'post_date'         => $an_hour_ago,
				'post_date_gmt'     => $an_hour_ago,
				'post_modified'     => $an_hour_ago,
				'post_modified_gmt' => $an_hour_ago,
			],
			[ 'ID' => $entry_id ]
		);
		clean_post_cache( $entry_id );

		return $an_hour_ago;
	}

	/**
	 * Assert an entry is dated within the last few seconds, on both clocks.
	 *
	 * @param int    $entry_id Entry post ID.
	 * @param string $message  What the date stands for.
	 */
	private function assert_dated_now( $entry_id, $message ) {
		$entry = get_post( $entry_id );

		$this->assertEqualsWithDelta( time(), strtotime( $entry->post_date_gmt . ' UTC' ), 5, $message );
		$this->assertSame( get_date_from_gmt( $entry->post_date_gmt ), $entry->post_date, 'The local date should match the GMT date.' );
	}

	/**
	 * A draft published from the editor is dated when it is published, not
	 * when the draft was written.
	 */
	public function test_draft_published_from_the_editor_is_dated_at_publish() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();

		$response = self::save_entry( $entry_id, [ 'status' => 'publish' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_dated_now( $entry_id, 'The entry should be dated when it was published.' );
		$this->assertEqualsWithDelta(
			time(),
			strtotime( $response->get_data()['date_gmt'] . ' UTC' ),
			5,
			'The reply should carry the new date, for the entries list.'
		);
	}

	/**
	 * A pending entry an editor approves is dated when it goes out.
	 */
	public function test_pending_entry_is_dated_at_publish() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();
		self::save_entry( $entry_id, [ 'status' => 'pending' ] );
		self::move_back_an_hour( $entry_id );

		self::save_entry( $entry_id, [ 'status' => 'publish' ] );

		$this->assert_dated_now( $entry_id, 'The entry should be dated when it was published.' );
	}

	/**
	 * A draft saved again is dated at that save, so its date and modified
	 * date stay equal, which is how the editor knows to show it as
	 * publishing "Immediately" and not at the time it was first saved.
	 */
	public function test_draft_saved_again_is_dated_at_that_save() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();

		$saved = self::save_entry( $entry_id, [ 'content' => 'The final count is in, with turnout.' ] )->get_data();

		$this->assertSame( $saved['modified'], $saved['date'] );
		$this->assert_dated_now( $entry_id, 'The draft should be dated when it was last saved.' );
	}

	/**
	 * A draft whose date an editor set keeps it through later saves.
	 */
	public function test_draft_with_a_date_set_by_hand_keeps_it_when_saved_again() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();
		$yesterday    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		self::save_entry( $entry_id, [ 'date' => str_replace( ' ', 'T', $yesterday ) ] );
		self::save_entry( $entry_id, [ 'content' => 'The final count is in, with turnout.' ] );

		$this->assertSame( $yesterday, get_post( $entry_id )->post_date_gmt );
	}

	/**
	 * Publishing without a save, as the Slack publish emoji does, dates the
	 * entry too.
	 */
	public function test_draft_published_without_a_save_is_dated_at_publish() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();

		wp_publish_post( $entry_id );

		$this->assertSame( 'publish', get_post_status( $entry_id ) );
		$this->assert_dated_now( $entry_id, 'The entry should be dated when it was published.' );
	}

	/**
	 * A draft whose date an editor set keeps that date when it is published,
	 * in the same save or a later one.
	 */
	public function test_draft_with_a_date_set_by_hand_keeps_it() {
		[ $entry_id ]      = self::draft_saved_an_hour_ago();
		[ $same_save_id ]  = self::draft_saved_an_hour_ago();
		$yesterday         = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$yesterday_as_rest = str_replace( ' ', 'T', $yesterday );

		self::save_entry( $entry_id, [ 'date' => $yesterday_as_rest ] );
		self::save_entry( $entry_id, [ 'status' => 'publish' ] );
		self::save_entry(
			$same_save_id,
			[
				'date'   => $yesterday_as_rest,
				'status' => 'publish',
			]
		);

		$this->assertSame( $yesterday, get_post( $entry_id )->post_date_gmt, 'A date set on the draft should be kept.' );
		$this->assertSame( $yesterday, get_post( $same_save_id )->post_date_gmt, 'A date set while publishing should be kept.' );
	}

	/**
	 * Clearing a date set by hand lets the entry take its publish time again.
	 */
	public function test_draft_whose_date_was_cleared_is_dated_at_publish() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();

		self::save_entry( $entry_id, [ 'date' => str_replace( ' ', 'T', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ] );
		self::save_entry( $entry_id, [ 'date' => null ] );
		self::move_back_an_hour( $entry_id );
		self::save_entry( $entry_id, [ 'status' => 'publish' ] );

		$this->assert_dated_now( $entry_id, 'The entry should be dated when it was published.' );
	}

	/**
	 * An entry taken down and published again keeps the date readers saw.
	 */
	public function test_entry_published_again_keeps_its_date() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();
		self::save_entry( $entry_id, [ 'status' => 'publish' ] );
		$first_published = self::move_back_an_hour( $entry_id );

		self::save_entry( $entry_id, [ 'status' => 'draft' ] );
		self::save_entry( $entry_id, [ 'status' => 'publish' ] );

		$this->assertSame( $first_published, get_post( $entry_id )->post_date_gmt );
	}

	/**
	 * So does an entry that was created already published, as Slack entries
	 * in an Auto-publish channel are, and so carries no record of it.
	 */
	public function test_entry_created_published_keeps_its_date_when_taken_down() {
		self::log_in_as( 'editor' );
		$entry_id = self::create_entry( self::create_coverage() );
		delete_post_meta( $entry_id, Post_Type::META_DATE_SET );
		$created = self::move_back_an_hour( $entry_id );

		self::save_entry( $entry_id, [ 'status' => 'draft' ] );
		$taken_down = get_post( $entry_id )->post_date_gmt;
		self::save_entry( $entry_id, [ 'status' => 'publish' ] );

		$this->assertSame( $created, $taken_down, 'Taking the entry down should keep its date.' );
		$this->assertSame( $created, get_post( $entry_id )->post_date_gmt, 'Publishing it again should keep its date.' );
	}

	/**
	 * A scheduled entry goes out with the date it was scheduled for.
	 */
	public function test_scheduled_entry_keeps_its_date() {
		[ $entry_id ] = self::draft_saved_an_hour_ago();
		$tomorrow     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );

		self::save_entry(
			$entry_id,
			[
				'date'   => str_replace( ' ', 'T', $tomorrow ),
				'status' => 'future',
			]
		);
		wp_publish_post( $entry_id );

		$this->assertSame( $tomorrow, get_post( $entry_id )->post_date_gmt );
	}
}
