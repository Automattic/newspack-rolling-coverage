<?php
/**
 * Tests for the entries-view route that feeds the admin entries list.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Archive_Mode;
use Newspack_Rolling_Coverage\Post_Type;

/**
 * The route has two modes. Page mode answers the list's filters, several of
 * which treat "no meta row" as a value. Sync mode answers the list's polling
 * with the entries that changed since a cursor.
 */
class Test_Entries_View extends Rolling_Coverage_TestCase {

	/**
	 * Coverage the entries belong to.
	 *
	 * @var int
	 */
	private $coverage_id;

	/**
	 * Create the coverage and log in as someone who can use the list.
	 */
	public function set_up() {
		parent::set_up();
		$this->coverage_id = self::create_coverage();
		self::log_in_as( 'editor' );
	}

	/**
	 * Request the entries view for the test coverage.
	 *
	 * @param array $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function get_entries_view( array $params = [] ) {
		return self::dispatch( 'GET', "/coverages/{$this->coverage_id}/entries-view", $params );
	}

	/**
	 * IDs of the entries a page-mode request returns, in order.
	 *
	 * @param array $params Query parameters.
	 * @return int[]
	 */
	private function get_listed_entry_ids( array $params = [] ) {
		return wp_list_pluck( $this->get_entries_view( $params )->get_data()['entries'], 'id' );
	}

	/**
	 * Create an entry in the test coverage at a fixed time.
	 *
	 * On insert WordPress copies the date into the modified columns, so a
	 * published entry's `post_modified_gmt`, which cursors are built from, is
	 * this time too. A draft's is a concrete GMT date derived from its local
	 * date by normalize_entry_gmt_dates(), not the zero date.
	 *
	 * @param string $post_date Entry date, `Y-m-d H:i:s`. The test site runs on UTC.
	 * @param array  $args      Post factory arguments.
	 * @return int Entry post ID.
	 */
	private function create_entry_at( $post_date, array $args = [] ) {
		return self::create_entry( $this->coverage_id, array_merge( [ 'post_date' => $post_date ], $args ) );
	}

	/**
	 * The list shows drafts, so it is limited to users who can edit posts.
	 */
	public function test_entries_view_is_closed_to_users_who_cannot_edit_posts() {
		self::log_in_as( 'subscriber' );

		$this->assertSame( 403, $this->get_entries_view()->get_status() );
	}

	/**
	 * An unknown coverage is a 404, not an empty list.
	 */
	public function test_unknown_coverage_is_a_404() {
		$category_id = self::factory()->category->create();

		$response = self::dispatch( 'GET', "/coverages/{$category_id}/entries-view" );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Pinned entries lead the list regardless of their date.
	 */
	public function test_pinned_entries_are_listed_first() {
		$older_pinned_id = $this->create_entry_at( '2026-01-01 10:00:00' );
		$newer_entry_id  = $this->create_entry_at( '2026-01-01 11:00:00' );
		Post_Type::pin_entry( $older_pinned_id );

		$this->assertSame( [ $older_pinned_id, $newer_entry_id ], $this->get_listed_entry_ids() );
	}

	/**
	 * Pinned entries list most recently edited first, whatever their date or
	 * the order they were pinned in, while unpinned entries keep listing by
	 * date.
	 */
	public function test_pinned_entries_are_listed_most_recently_edited_first() {
		$edited_pinned_id   = $this->create_entry_at( '2026-01-01 10:00:00' );
		$unedited_pinned_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		$edited_entry_id    = $this->create_entry_at( '2026-01-01 12:00:00' );
		$newest_entry_id    = $this->create_entry_at( '2026-01-01 13:00:00' );
		Post_Type::pin_entry( $unedited_pinned_id );
		Post_Type::pin_entry( $edited_pinned_id );
		self::set_entry_modified( $edited_pinned_id, '2026-01-01 14:00:00' );
		self::set_entry_modified( $edited_entry_id, '2026-01-01 15:00:00' );

		$this->assertSame( [ $edited_pinned_id, $unedited_pinned_id, $newest_entry_id, $edited_entry_id ], $this->get_listed_entry_ids() );
	}

	/**
	 * Pinning counts as an edit, so an entry pinned last lists first.
	 */
	public function test_entry_pinned_last_is_listed_first() {
		$older_entry_id  = $this->create_entry_at( '2026-01-01 10:00:00' );
		$newer_pinned_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		Post_Type::pin_entry( $newer_pinned_id );

		$pin_request = new WP_REST_Request( 'POST' );
		$pin_request->set_param( 'entry_id', $older_entry_id );
		Post_Type::handle_toggle_pin( $pin_request );

		$this->assertSame( [ $older_entry_id, $newer_pinned_id ], $this->get_listed_entry_ids() );
	}

	/**
	 * Entries written in the editor before the source meta existed have no
	 * meta row. The source filters count them as editor entries.
	 */
	public function test_source_filters_treat_entries_without_source_meta_as_editor_entries() {
		$legacy_entry_id = $this->create_entry_at( '2026-01-01 10:00:00' );
		$slack_entry_id  = $this->create_entry_at( '2026-01-01 11:00:00' );
		update_post_meta( $slack_entry_id, Post_Type::META_ENTRY_SOURCE, 'slack' );

		$this->assertSame( [ $legacy_entry_id ], $this->get_listed_entry_ids( [ 'source' => 'wordpress' ] ), 'Filtering for editor entries should include the legacy entry.' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Machine value.
		$this->assertSame( [ $legacy_entry_id ], $this->get_listed_entry_ids( [ 'source_exclude' => 'slack' ] ), 'Excluding Slack should keep the legacy entry.' );
		$this->assertSame( [ $slack_entry_id ], $this->get_listed_entry_ids( [ 'source_exclude' => 'wordpress' ] ), 'Excluding editor entries should drop the legacy entry.' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Machine value.
	}

	/**
	 * A filter value that matches nothing returns nothing. It must not fall
	 * back to the unfiltered list.
	 *
	 * @dataProvider unmatched_filter_provider
	 *
	 * @param array $filter_params Query parameters for a filter that matches nothing.
	 */
	public function test_filter_that_matches_nothing_returns_an_empty_list( array $filter_params ) {
		$this->create_entry_at( '2026-01-01 10:00:00' );

		$this->assertSame( [], $this->get_listed_entry_ids( $filter_params ) );
	}

	/**
	 * Filters whose value resolves to no term, no user or no valid date.
	 *
	 * @return array[]
	 */
	public function unmatched_filter_provider() {
		return [
			'category name nobody uses' => [ [ 'category_search' => 'no-such-category' ] ],
			'tag name nobody uses'      => [ [ 'tag_search' => 'no-such-tag' ] ],
			'author name nobody has'    => [ [ 'author' => 'no-such-author' ] ],
			'unparseable date filter'   => [ [ 'date_filter' => 'not json' ] ],
			'unknown date operator'     => [
				[
					'date_filter' => wp_json_encode(
						[
							'operator' => 'sometime',
							'value'    => '2026-01-01',
						]
					),
				],
			],
		];
	}

	/**
	 * The title filter matches the title only, unlike the general search.
	 */
	public function test_title_filter_does_not_match_entry_content() {
		$titled_entry_id = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_title' => 'Recount ordered' ] );
		$this->create_entry_at(
			'2026-01-01 11:00:00',
			[
				'post_title'   => 'Polls close',
				'post_content' => 'A recount is possible.',
			]
		);

		$this->assertSame( [ $titled_entry_id ], $this->get_listed_entry_ids( [ 'title' => 'recount' ] ) );
	}

	/**
	 * An untitled entry carries the first words of its content, so the admin
	 * can name it; a titled entry does not need one.
	 */
	public function test_untitled_entries_carry_a_summary() {
		$untitled_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'   => '',
				'post_content' => "<!-- wp:paragraph -->\n<p><strong>Polls have closed</strong> across the county &amp; counting starts at 9pm.</p>\n<!-- /wp:paragraph -->",
			]
		);
		$titled_id   = $this->create_entry_at( '2026-01-01 11:00:00', [ 'post_title' => 'Recount ordered' ] );

		$rows = array_column( $this->get_entries_view()->get_data()['entries'], null, 'id' );

		$this->assertSame( 'Polls have closed across the county & counting…', $rows[ $untitled_id ]['summary'] );
		$this->assertSame( '', $rows[ $titled_id ]['summary'] );
	}

	/**
	 * The summary keeps words apart across line breaks and list items, and
	 * reads lists and code blocks too.
	 *
	 * @dataProvider summary_content_provider
	 *
	 * @param string $content  Entry content.
	 * @param string $expected Expected summary.
	 */
	public function test_summary_reads_every_block( $content, $expected ) {
		$entry_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'   => '',
				'post_content' => $content,
			]
		);

		$rows = array_column( $this->get_entries_view()->get_data()['entries'], null, 'id' );

		$this->assertSame( $expected, $rows[ $entry_id ]['summary'] );
	}

	/**
	 * Entry content and the summary it should produce.
	 *
	 * @return array[]
	 */
	public function summary_content_provider() {
		return [
			'line break'      => [ "<!-- wp:paragraph -->\n<p>Counting starts at 9pm<br>in the town hall.</p>\n<!-- /wp:paragraph -->", 'Counting starts at 9pm in the town hall.' ],
			'list only'       => [ "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Ward 1</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Ward 2</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->", 'Ward 1 Ward 2' ],
			'inline tags'     => [ "<!-- wp:paragraph -->\n<p><strong>Breaking</strong>: polls closed at <a href=\"https://example.test\">the hall</a>. Un<em>believ</em>able.</p>\n<!-- /wp:paragraph -->", 'Breaking: polls closed at the hall. Unbelievable.' ],
			'code block only' => [ "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>Ward 1  1,204\nWard 2  980</code></pre>\n<!-- /wp:code -->", 'Ward 1 1,204 Ward 2 980' ],
		];
	}

	/**
	 * A shortcode stored escaped in an entry does not come back live in its
	 * summary, which is shown inside rendered content, including forms that
	 * a single strip turns back into a shortcode.
	 *
	 * @dataProvider escaped_shortcode_provider
	 *
	 * @param string $content Entry content.
	 */
	public function test_summary_never_carries_a_shortcode( $content ) {
		add_shortcode( 'nrc_probe', fn() => 'SHORTCODE-RAN' );
		$entry_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'   => '',
				'post_content' => $content,
			]
		);

		$rows    = array_column( $this->get_entries_view()->get_data()['entries'], null, 'id' );
		$summary = $rows[ $entry_id ]['summary'];
		$ran     = do_shortcode( esc_html( $summary ) );
		remove_shortcode( 'nrc_probe' );

		$this->assertStringNotContainsString( 'SHORTCODE-RAN', $ran );
		$this->assertStringEndsWith( 'results soon', $summary );
	}

	/**
	 * Escaped shortcodes as Slack text stores them.
	 *
	 * @return array[]
	 */
	public function escaped_shortcode_provider() {
		return [
			'plain'   => [ '<p>&#91;nrc_probe&#93; results soon</p>' ],
			'doubled' => [ '<p>&#91;&#91;nrc_probe&#93;&#93; results soon</p>' ],
			'nested'  => [ '<p>&#91;nrc_pr&#91;nrc_probe&#93;obe&#93; results soon</p>' ],
		];
	}

	/**
	 * The title filter also finds untitled entries by the words they are
	 * listed by.
	 */
	public function test_title_filter_matches_untitled_entries_by_their_content() {
		$untitled_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'   => '',
				'post_content' => 'A recount is possible.',
			]
		);
		$this->create_entry_at(
			'2026-01-01 11:00:00',
			[
				'post_title'   => 'Polls close',
				'post_content' => 'A recount is possible.',
			]
		);

		$this->assertSame( [ $untitled_id ], $this->get_listed_entry_ids( [ 'title' => 'recount' ] ) );
	}

	/**
	 * An author sees another author's published protected entry in the list,
	 * but not its text: no summary, and the title filter does not match it.
	 * The entry's own author still gets both.
	 */
	public function test_protected_entry_text_is_only_for_those_who_can_edit_it() {
		$owner_id     = self::factory()->user->create( [ 'role' => 'author' ] );
		$protected_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'    => '',
				'post_content'  => 'A recount is possible.',
				'post_password' => 'hunter2',
				'post_author'   => $owner_id,
			]
		);

		self::log_in_as( 'author' );
		$rows = array_column( $this->get_entries_view()->get_data()['entries'], null, 'id' );
		$this->assertSame( '', $rows[ $protected_id ]['summary'] );
		$this->assertSame( [], $this->get_listed_entry_ids( [ 'title' => 'recount' ] ) );

		wp_set_current_user( $owner_id );
		$rows = array_column( $this->get_entries_view()->get_data()['entries'], null, 'id' );
		$this->assertSame( 'A recount is possible.', $rows[ $protected_id ]['summary'] );
		$this->assertSame( [ $protected_id ], $this->get_listed_entry_ids( [ 'title' => 'recount' ] ) );

		self::log_in_as( 'editor' );
		$this->assertSame( [ $protected_id ], $this->get_listed_entry_ids( [ 'title' => 'recount' ] ) );
	}

	/**
	 * The title filter finds untitled entries by text that is stored
	 * HTML-escaped, such as apostrophes in Slack messages.
	 */
	public function test_title_filter_matches_escaped_text_in_untitled_entries() {
		$untitled_id = $this->create_entry_at(
			'2026-01-01 10:00:00',
			[
				'post_title'   => '',
				'post_content' => '<p>We don&#039;t expect a recount.</p>',
			]
		);

		$this->assertSame( [ $untitled_id ], $this->get_listed_entry_ids( [ 'title' => "don't expect" ] ) );
	}

	/**
	 * The list and its new-entry notices show titles as plain text, though a
	 * title can be stored with characters encoded as entities, or with tags.
	 *
	 * @dataProvider plain_title_provider
	 *
	 * @param string $stored_title Title as stored.
	 * @param string $plain_title  Title as the list should show it.
	 */
	public function test_titles_are_listed_as_plain_text( $stored_title, $plain_title ) {
		$cursor_entry_id = $this->create_entry_at( '2026-01-01 10:00:00' );
		$entry_id        = $this->create_entry_at( '2026-01-01 11:00:00', [ 'post_title' => $stored_title ] );

		$listed = array_column( $this->get_entries_view()->get_data()['entries'], 'title', 'id' );
		$synced = array_column( $this->get_entries_view( [ 'since' => "{$cursor_entry_id}:2026-01-01 10:00:00" ] )->get_data()['changed'], 'title', 'id' );

		$this->assertSame( $plain_title, $listed[ $entry_id ], 'The list should show the title as plain text.' );
		$this->assertSame( $plain_title, $synced[ $entry_id ], 'A new-entry notice should show the title as plain text.' );
	}

	/**
	 * Titles as stored, and as the list should show them.
	 *
	 * @return array[]
	 */
	public function plain_title_provider() {
		return [
			'stored with entities'   => [ '&#091;Live&#093; Q&amp;A: turnout &lt;40%', '[Live] Q&A: turnout <40%' ],
			'with inline formatting' => [ 'Q&amp;A with <em>the mayor</em>', 'Q&A with the mayor' ],
			'< that opens no tag'    => [ 'Turnout <40% by noon', 'Turnout <40% by noon' ],
		];
	}

	/**
	 * The title filter finds a title by the text the list shows, however its
	 * characters are encoded.
	 *
	 * @dataProvider stored_title_provider
	 *
	 * @param string $stored_title Title as stored.
	 * @param string $search       Text typed in the filter.
	 */
	public function test_title_filter_matches_titles_stored_with_entities( $stored_title, $search ) {
		$entry_id = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_title' => $stored_title ] );
		$this->create_entry_at( '2026-01-01 11:00:00', [ 'post_title' => 'Polls close' ] );

		$this->assertSame( [ $entry_id ], $this->get_listed_entry_ids( [ 'title' => $search ] ) );
	}

	/**
	 * Titles as stored, and filter text that should find them.
	 *
	 * Each search goes on past its `&`: the match ignores case, so `Q&A`
	 * alone would find `Q&amp;A` by accident.
	 *
	 * @return array[]
	 */
	public function stored_title_provider() {
		return [
			'as typed, outside the visual editor'  => [ 'Fish & chips at noon', 'Fish & chips' ],
			'< as typed'                           => [ 'Turnout <40% by noon', 'Turnout <40' ],
			'in the editor, which encodes & and <' => [ 'Turnout > 40% &amp; rising', 'Turnout > 40% & rising' ],
			'by an author, as kses stores'         => [ 'Mayor\'s turnout &gt; 40% &amp; rising', 'Mayor\'s turnout > 40% & rising' ],
			'< by an author'                       => [ 'Turnout &lt;40% by noon', 'Turnout <40' ],
			'from a Slack message, as kses stores' => [ '&#091;Live&#093; fish &amp; chips', '[Live] fish & chips' ],
		];
	}

	/**
	 * The "on" date filter covers the whole calendar day in the site's
	 * timezone, not the UTC day.
	 */
	public function test_on_date_filter_uses_the_site_timezone_day() {
		update_option( 'gmt_offset', -5 );
		// 03:30 UTC on Jan 2 is 22:30 on Jan 1 at UTC-5.
		$late_evening_entry_id = $this->create_entry_at(
			'2026-01-01 22:30:00',
			[ 'post_date_gmt' => '2026-01-02 03:30:00' ]
		);

		$on_january_first = wp_json_encode(
			[
				'operator' => 'on',
				'value'    => '2026-01-01T12:00:00-05:00',
			]
		);

		$this->assertSame( [ $late_evening_entry_id ], $this->get_listed_entry_ids( [ 'date_filter' => $on_january_first ] ) );
	}

	/**
	 * Both ends of the 25-hour day belong to the selected date.
	 */
	public function test_date_filter_covers_the_fall_back_day() {
		update_option( 'timezone_string', 'America/New_York' );
		$early = $this->create_entry_at(
			'2026-11-01 00:30:00',
			[ 'post_date_gmt' => '2026-11-01 04:30:00' ]
		);
		$late  = $this->create_entry_at(
			'2026-11-01 23:30:00',
			[ 'post_date_gmt' => '2026-11-02 04:30:00' ]
		);

		$filter = [
			'operator' => 'on',
			'value'    => '2026-11-01T12:00:00-05:00',
		];
		$this->assertEqualsCanonicalizing( [ $early, $late ], $this->get_listed_entry_ids( [ 'date_filter' => wp_json_encode( $filter ) ] ) );

		$filter['operator'] = 'notOn';
		$this->assertSame( [], $this->get_listed_entry_ids( [ 'date_filter' => wp_json_encode( $filter ) ] ) );
	}

	/**
	 * Cursor values the sync mode accepts and refuses.
	 *
	 * @return array[]
	 */
	public function since_cursor_provider() {
		return [
			'id and timestamp'          => [ '42:2026-08-28 12:00:00', true ],
			'bare timestamp'            => [ '2026-08-28 12:00:00', true ],
			'relative time'             => [ 'yesterday', false ],
			'iso 8601 timestamp'        => [ '2026-08-28T12:00:00Z', false ],
			'month that does not exist' => [ '2026-13-01 00:00:00', false ],
			'day that does not exist'   => [ '42:2026-02-30 00:00:00', false ],
			'hour that does not exist'  => [ '2026-08-28 25:00:00', false ],
			'id with no timestamp'      => [ '42:', false ],
			'empty string'              => [ '', false ],
			'not a string'              => [ 1767225600, false ],
		];
	}

	/**
	 * The cursor goes straight into a date query, so only an exact GMT
	 * timestamp is accepted. PHP would otherwise roll "Feb 30" over to March.
	 *
	 * @dataProvider since_cursor_provider
	 *
	 * @param mixed $since    Cursor value.
	 * @param bool  $is_valid Whether it should be accepted.
	 */
	public function test_since_cursor_must_be_an_exact_gmt_timestamp( $since, $is_valid ) {
		$this->assertSame( $is_valid, Post_Type::validate_since( $since ) );
	}

	/**
	 * Entries published after the cursor are new to the client; entries that
	 * existed before it and changed since are updates. The returned cursor
	 * moves to the most recently modified entry.
	 */
	public function test_sync_separates_new_entries_from_updated_ones() {
		$earlier_entry_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		$cursor_entry_id  = $this->create_entry_at( '2026-01-01 12:00:00' );
		$cursor           = "{$cursor_entry_id}:2026-01-01 12:00:00";

		$later_entry_id = $this->create_entry_at( '2026-01-01 12:05:00' );
		wp_update_post(
			[
				'ID'         => $earlier_entry_id,
				'post_title' => 'Corrected',
			]
		);

		$sync = $this->get_entries_view( [ 'since' => $cursor ] )->get_data();

		$change_types = wp_list_pluck( $sync['changed'], 'change_type', 'id' );

		$this->assertSame(
			[
				$earlier_entry_id => 'update',
				$later_entry_id   => 'new',
			],
			$change_types,
			'The edited entry should be an update and the later one new; the cursor entry should not be reported.'
		);
		$this->assertSame( $earlier_entry_id . ':' . get_post( $earlier_entry_id )->post_modified_gmt, $sync['cursor'], 'The cursor should move to the most recently modified entry.' );
		$this->assertFalse( $sync['overflow'], 'A small delta should not overflow.' );
	}

	/**
	 * A trashed entry is reported with its trash status, which is how the
	 * list learns to remove it.
	 *
	 * The entry is a draft because trashing a published one also goes through
	 * the block's publish-status hook, which would report it even without the
	 * trash hook this covers.
	 */
	public function test_sync_reports_trashed_entries() {
		$cursor_entry_id = $this->create_entry_at( '2026-01-01 12:00:00' );
		$doomed_entry_id = $this->create_entry_at( '2026-01-01 11:00:00', [ 'post_status' => 'draft' ] );
		$cursor          = "{$cursor_entry_id}:2026-01-01 12:00:00";

		wp_trash_post( $doomed_entry_id );

		$changed = $this->get_entries_view( [ 'since' => $cursor ] )->get_data()['changed'];

		$this->assertSame( [ $doomed_entry_id => 'trash' ], wp_list_pluck( $changed, 'status', 'id' ) );
	}

	/**
	 * A scheduled entry is reported as published when cron publishes it,
	 * even when the list syncs from a change made after it was scheduled.
	 */
	public function test_sync_reports_a_scheduled_entry_cron_publishes() {
		$scheduled_id = self::create_scheduled_entry( $this->coverage_id, '2026-01-01 11:00:00', '2026-01-01 12:00:00' );

		// Published after the scheduling save, so the list syncs from here.
		$cursor_entry_id = $this->create_entry_at( '2026-01-01 11:30:00' );
		$cursor          = "{$cursor_entry_id}:2026-01-01 11:30:00";

		check_and_publish_future_post( $scheduled_id );

		$changed = $this->get_entries_view( [ 'since' => $cursor ] )->get_data()['changed'];

		$this->assertSame( [ $scheduled_id => 'publish' ], wp_list_pluck( $changed, 'status', 'id' ) );
	}

	/**
	 * When nothing changed the client keeps its cursor.
	 */
	public function test_sync_returns_the_same_cursor_when_nothing_changed() {
		$cursor_entry_id = $this->create_entry_at( '2026-01-01 12:00:00' );
		$cursor          = "{$cursor_entry_id}:2026-01-01 12:00:00";

		$sync = $this->get_entries_view( [ 'since' => $cursor ] )->get_data();

		$this->assertSame( [], $sync['changed'], 'Nothing should be reported.' );
		$this->assertSame( $cursor, $sync['cursor'], 'The cursor should not move.' );
	}

	/**
	 * A delta larger than one page is not sent. The client is told to reload
	 * and keeps its cursor, so nothing is skipped.
	 */
	public function test_sync_asks_the_client_to_reload_when_the_delta_exceeds_one_page() {
		$cursor = '0:2026-01-01 00:00:00';

		for ( $i = 0; $i <= Post_Type::PER_PAGE_MAX; $i++ ) {
			$this->create_entry_at( '2026-01-01 12:00:00' );
		}

		$sync = $this->get_entries_view( [ 'since' => $cursor ] )->get_data();

		$this->assertTrue( $sync['overflow'], 'The response should signal an overflow.' );
		$this->assertSame( [], $sync['changed'], 'No partial delta should be sent.' );
		$this->assertSame( $cursor, $sync['cursor'], 'The cursor should not move.' );
	}

	/**
	 * Contributors cannot publish, so they only ever see their own entries.
	 */
	public function test_contributor_only_sees_their_own_entries() {
		self::log_in_as( 'contributor' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$own_draft_id     = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_status' => 'draft' ] );
		$own_published_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		$this->create_entry_at(
			'2026-01-01 12:00:00',
			[
				'post_status' => 'draft',
				'post_author' => $other_id,
			]
		);
		$this->create_entry_at( '2026-01-01 13:00:00', [ 'post_author' => $other_id ] );

		$listed = $this->get_listed_entry_ids();

		$this->assertEqualsCanonicalizing(
			[ $own_published_id, $own_draft_id ],
			$listed,
			'A contributor should see only their own entries.'
		);
	}

	/**
	 * Authors can publish, so they also see other authors' published entries,
	 * but never another author's drafts.
	 */
	public function test_author_sees_others_published_but_not_their_drafts() {
		self::log_in_as( 'author' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$own_draft_id     = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_status' => 'draft' ] );
		$own_published_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		$this->create_entry_at(
			'2026-01-01 12:00:00',
			[
				'post_status' => 'draft',
				'post_author' => $other_id,
			]
		);
		$other_published_id = $this->create_entry_at( '2026-01-01 13:00:00', [ 'post_author' => $other_id ] );

		$listed = $this->get_listed_entry_ids();

		$this->assertEqualsCanonicalizing(
			[ $own_draft_id, $own_published_id, $other_published_id ],
			$listed,
			"An author should see their own entries and others' published entries, but not another author's draft."
		);
	}

	/**
	 * Sync mode applies the same author scoping as page mode.
	 */
	public function test_author_scope_applies_in_sync_mode() {
		$since = '0:2026-01-01 00:00:00';

		self::log_in_as( 'contributor' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$contributor_published_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		$contributor_draft_id     = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_status' => 'draft' ] );
		$other_published_id       = $this->create_entry_at( '2026-01-01 13:00:00', [ 'post_author' => $other_id ] );
		$other_draft_id           = $this->create_entry_at(
			'2026-01-01 12:00:00',
			[
				'post_status' => 'draft',
				'post_author' => $other_id,
			]
		);

		$changed = $this->get_entries_view( [ 'since' => $since ] )->get_data()['changed'];
		$listed  = wp_list_pluck( $changed, 'id' );

		$this->assertContains( $contributor_published_id, $listed, 'A contributor should receive their own published entry in sync mode.' );
		$this->assertContains( $contributor_draft_id, $listed, 'A contributor should receive their own draft in sync mode.' );
		$this->assertNotContains( $other_published_id, $listed, 'A contributor should not receive another user\'s published entry in sync mode.' );
		$this->assertNotContains( $other_draft_id, $listed, 'A contributor should not receive another user\'s draft in sync mode.' );

		self::log_in_as( 'author' );

		$author_published_id = $this->create_entry_at( '2026-01-01 14:00:00' );
		$author_draft_id     = $this->create_entry_at( '2026-01-01 15:00:00', [ 'post_status' => 'draft' ] );

		$changed = $this->get_entries_view( [ 'since' => $since ] )->get_data()['changed'];
		$listed  = wp_list_pluck( $changed, 'id' );

		$this->assertContains( $author_published_id, $listed, 'An author should receive their own published entry in sync mode.' );
		$this->assertContains( $author_draft_id, $listed, 'An author should receive their own draft in sync mode.' );
		$this->assertContains( $other_published_id, $listed, 'An author should receive another author\'s published entry in sync mode.' );
		$this->assertNotContains( $other_draft_id, $listed, 'An author should not receive another author\'s draft in sync mode.' );
	}

	/**
	 * The cursor is anchored to the coverage's latest entry, so it must also
	 * respect author scoping: a contributor's cursor must not name another
	 * user's entry, which would leak its ID and timestamp.
	 */
	public function test_cursor_is_author_scoped_for_contributor() {
		self::log_in_as( 'contributor' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$own_entry_id = $this->create_entry_at( '2026-01-01 10:00:00' );
		// Another user's entry, modified later, so it is the coverage's latest.
		$other_entry_id = $this->create_entry_at( '2026-06-01 00:00:00', [ 'post_author' => $other_id ] );

		$cursor = $this->get_entries_view()->get_data()['cursor'];

		$this->assertStringStartsWith( "{$own_entry_id}:", $cursor, "The cursor should reference the contributor's own latest entry." );
		$this->assertStringNotContainsString( (string) $other_entry_id, $cursor, "The cursor should not leak another user's entry." );
	}

	/**
	 * Excluding every requested status is an empty result, not the default
	 * published statuses WP_Query falls back to when post_status is empty.
	 */
	public function test_excluding_every_requested_status_returns_an_empty_list() {
		$this->create_entry_at( '2026-01-01 10:00:00' );

		$this->assertSame(
			[],
			$this->get_listed_entry_ids(
				[
					'status'         => 'draft',
					'status_exclude' => 'draft',
				]
			),
			'Excluding every requested status should yield nothing, not WP_Query\'s default published entries.'
		);
	}

	/**
	 * An author finds their own trashed entry in the entries view, so it can
	 * be restored, but never sees another author's trashed entry.
	 */
	public function test_author_sees_their_own_trashed_entry_but_not_others() {
		self::log_in_as( 'author' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$own_trashed_id   = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_status' => 'draft' ] );
		$other_trashed_id = $this->create_entry_at(
			'2026-01-01 11:00:00',
			[
				'post_status' => 'draft',
				'post_author' => $other_id,
			]
		);
		wp_trash_post( $own_trashed_id );
		wp_trash_post( $other_trashed_id );

		$listed = $this->get_listed_entry_ids( [ 'status' => 'trash' ] );

		$this->assertContains( $own_trashed_id, $listed, 'An author should see their own trashed entry.' );
		$this->assertNotContains( $other_trashed_id, $listed, 'An author should not see another author\'s trashed entry.' );
	}

	/**
	 * A contributor cannot publish, and trash is scoped to the user's own
	 * entries, so a contributor only sees their own trashed draft.
	 */
	public function test_contributor_sees_only_their_own_trashed_entry() {
		self::log_in_as( 'contributor' );
		$other_id = self::factory()->user->create( [ 'role' => 'author' ] );

		$own_trashed_id   = $this->create_entry_at( '2026-01-01 10:00:00', [ 'post_status' => 'draft' ] );
		$other_trashed_id = $this->create_entry_at(
			'2026-01-01 11:00:00',
			[
				'post_status' => 'draft',
				'post_author' => $other_id,
			]
		);
		wp_trash_post( $own_trashed_id );
		wp_trash_post( $other_trashed_id );

		$listed = $this->get_listed_entry_ids( [ 'status' => 'trash' ] );

		$this->assertContains( $own_trashed_id, $listed, 'A contributor should see their own trashed entry.' );
		$this->assertNotContains( $other_trashed_id, $listed, 'A contributor should not see another user\'s trashed entry.' );
	}

	/**
	 * The archived filter partitions entries by their archive meta, which is
	 * orthogonal to post status: archived entries stay published.
	 */
	public function test_archived_filter_partitions_by_archive_flag() {
		$archived_id     = $this->create_entry_at( '2026-01-01 10:00:00' );
		$not_archived_id = $this->create_entry_at( '2026-01-01 11:00:00' );
		update_post_meta( $archived_id, Archive_Mode::ENTRY_ARCHIVED_META_KEY, time() );

		$this->assertSame(
			[ $archived_id ],
			$this->get_listed_entry_ids( [ 'archived' => '1' ] ),
			'The archived filter should return only entries with the archive meta.'
		);

		$this->assertSame(
			[ $not_archived_id ],
			$this->get_listed_entry_ids( [ 'archived' => '0' ] ),
			'The not-archived filter should return only entries without the archive meta.'
		);

		$all = $this->get_listed_entry_ids();
		sort( $all );
		$expected = [ $archived_id, $not_archived_id ];
		sort( $expected );
		$this->assertSame(
			$expected,
			$all,
			'Without the filter both archived and unarchived entries are listed.'
		);
	}
}
