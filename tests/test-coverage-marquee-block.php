<?php
/**
 * Tests for the Coverage Marquee block.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Breakout;
use Newspack_Rolling_Coverage\Coverage_Marquee_Block;
use Newspack_Rolling_Coverage\Entry_Name;
use Newspack_Rolling_Coverage\Placements;
use Newspack_Rolling_Coverage\Poll_Cursor;
use Newspack_Rolling_Coverage\Taxonomy;

/**
 * The marquee lists a coverage's latest entries as every reader may see
 * them, on the page and from its route.
 */
class Test_Coverage_Marquee_Block extends Rolling_Coverage_TestCase {

	/**
	 * Whether this test registered the block itself.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Register the block from its metadata when the build isn't there.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( Coverage_Marquee_Block::BLOCK_NAME ) ) {
			$metadata = wp_json_file_decode( NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'src/blocks/coverage-marquee/block.json', [ 'associative' => true ] );

			register_block_type(
				Coverage_Marquee_Block::BLOCK_NAME,
				[
					'attributes'      => $metadata['attributes'],
					'supports'        => $metadata['supports'],
					'uses_context'    => $metadata['usesContext'],
					'render_callback' => [ Coverage_Marquee_Block::class, 'render_block' ],
				]
			);
			$this->registered = true;
		}
	}

	/**
	 * Forget the block if the test registered it.
	 */
	public function tear_down() {
		if ( $this->registered ) {
			unregister_block_type( Coverage_Marquee_Block::BLOCK_NAME );
			$this->registered = false;
		}

		parent::tear_down();
	}

	/**
	 * Render the block.
	 *
	 * @param int   $coverage_id Chosen coverage, or 0 for Automatic.
	 * @param array $attributes  Its other settings.
	 * @return string
	 */
	private static function render( int $coverage_id, array $attributes = [] ): string {
		return do_blocks( '<!-- wp:newspack-rolling-coverage/coverage-marquee ' . wp_json_encode( [ 'coverageId' => $coverage_id ] + $attributes, JSON_HEX_TAG | JSON_HEX_AMP ) . ' /-->' );
	}

	/**
	 * The text of each item, as a reader sees it.
	 *
	 * @param string $html Rendered marquee.
	 * @return string[]
	 */
	private static function items( string $html ): array {
		preg_match_all( '#<li\b[^>]*>(.*?)</li>#s', $html, $found );

		return array_map( static fn( $item ) => html_entity_decode( wp_strip_all_tags( $item ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $found[1] );
	}

	/**
	 * Create an entry without the excerpt the post factory writes.
	 *
	 * @param int   $coverage_id Coverage term ID.
	 * @param array $args        Post factory arguments.
	 * @return int Entry post ID.
	 */
	private static function entry( int $coverage_id, array $args ): int {
		return self::create_entry( $coverage_id, $args + [ 'post_excerpt' => '' ] );
	}

	/**
	 * A coverage with an entry per title, the first the newest.
	 *
	 * @param string[] $titles Entry titles.
	 * @return int Coverage term ID.
	 */
	private static function coverage_with( array $titles ): int {
		$coverage_id = self::create_coverage();

		foreach ( $titles as $index => $title ) {
			self::entry(
				$coverage_id,
				[
					'post_title' => $title,
					'post_date'  => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - $index * MINUTE_IN_SECONDS ),
				]
			);
		}

		return $coverage_id;
	}

	/**
	 * A paragraph of numbered words.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	private static function words( int $count ): string {
		return implode( ' ', array_map( static fn( $number ) => 'word' . $number, range( 1, $count ) ) );
	}

	/**
	 * The latest entries, newest first, as many as set, held to the range.
	 */
	public function test_lists_the_latest_entries() {
		$titles      = array_map( static fn( $number ) => 'Update ' . $number, range( 1, 25 ) );
		$coverage_id = self::coverage_with( $titles );

		$this->assertSame( array_slice( $titles, 0, 5 ), self::items( self::render( $coverage_id ) ), 'Five by default.' );
		$this->assertCount( 3, self::items( self::render( $coverage_id, [ 'latestCount' => 3 ] ) ) );
		$this->assertCount( 1, self::items( self::render( $coverage_id, [ 'latestCount' => -4 ] ) ) );
		$this->assertCount( 20, self::items( self::render( $coverage_id, [ 'latestCount' => 500 ] ) ) );
	}

	/**
	 * Nothing without a coverage, without entries, once it ended or while
	 * it's in the trash.
	 */
	public function test_renders_nothing_without_something_to_show() {
		$coverage_id = self::coverage_with( [ 'Update' ] );

		$this->assertNotSame( '', self::render( $coverage_id ) );
		$this->assertSame( '', self::render( 0 ) );
		$this->assertSame( '', self::render( self::create_coverage() ) );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_PAUSED );
		$this->assertNotSame( '', self::render( $coverage_id ), 'A paused liveblog still shows.' );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );
		$this->assertSame( '', self::render( $coverage_id ) );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, 'trash' );
		$this->assertSame( '', self::render( $coverage_id ) );
	}

	/**
	 * Each choice of text, cut on a whole word with an ellipsis.
	 */
	public function test_text_modes_and_word_cutting() {
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title'   => 'Bridge reopens',
				'post_content' => '<!-- wp:paragraph --><p>' . self::words( 60 ) . '</p><!-- /wp:paragraph -->',
			]
		);

		$render = static fn( array $attributes ) => self::items( self::render( $coverage_id, $attributes ) )[0];

		$this->assertSame( 'Bridge reopens', $render( [] ) );
		$this->assertSame( self::words( 15 ) . '…', $render( [ 'entryText' => 'excerpt' ] ) );
		$this->assertSame(
			'Bridge reopens ' . self::words( 7 ) . '…',
			$render(
				[
					'entryText'     => 'title-excerpt',
					'excerptLength' => 7,
				]
			)
		);
		$this->assertSame(
			self::words( 5 ) . '…',
			$render(
				[
					'entryText'     => 'excerpt',
					'excerptLength' => 1,
				]
			)
		);
		$this->assertSame(
			self::words( 40 ) . '…',
			$render(
				[
					'entryText'     => 'excerpt',
					'excerptLength' => 900,
				]
			)
		);
	}

	/**
	 * A text within the length has no ellipsis, and an excerpt written by
	 * hand comes before the entry's text.
	 */
	public function test_short_and_hand_written_excerpts() {
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title'   => 'Bridge reopens',
				'post_content' => '<!-- wp:paragraph --><p>The text.</p><!-- /wp:paragraph -->',
				'post_excerpt' => 'Traffic is moving again.',
			]
		);

		$this->assertSame( [ 'Traffic is moving again.' ], self::items( self::render( $coverage_id, [ 'entryText' => 'excerpt' ] ) ) );
	}

	/**
	 * An untitled entry shows the start of its text whatever the choice, and
	 * a titled entry without text shows its title.
	 */
	public function test_entries_missing_what_the_block_shows() {
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title'   => '',
				'post_content' => '<!-- wp:paragraph --><p>' . self::words( 60 ) . '</p><!-- /wp:paragraph -->',
			]
		);

		foreach ( [ 'title', 'excerpt', 'title-excerpt' ] as $text ) {
			$this->assertSame( [ self::words( 15 ) . '…' ], self::items( self::render( $coverage_id, [ 'entryText' => $text ] ) ), $text );
		}

		$titled_id = self::create_coverage();
		self::entry(
			$titled_id,
			[
				'post_title'   => 'Photo from the pier',
				'post_content' => '',
			]
		);

		$this->assertSame( [ 'Photo from the pier' ], self::items( self::render( $titled_id, [ 'entryText' => 'excerpt' ] ) ) );
	}

	/**
	 * Only published entries show, and an untitled entry with nothing
	 * everyone may read gives its place to the next one.
	 */
	public function test_only_what_everyone_may_read_shows() {
		$coverage_id = self::coverage_with( [ 'First', 'Second' ] );
		$secret      = '<!-- wp:paragraph --><p>Confidential figures.</p><!-- /wp:paragraph -->';

		foreach ( [ 'draft', 'private', 'pending', 'trash' ] as $status ) {
			self::entry(
				$coverage_id,
				[
					'post_title'  => 'Confidential ' . $status,
					'post_status' => $status,
				]
			);
		}

		self::entry(
			$coverage_id,
			[
				'post_title'    => '',
				'post_content'  => $secret,
				'post_excerpt'  => 'Confidential summary.',
				'post_password' => 'pier',
			]
		);
		$gated_id = self::entry(
			$coverage_id,
			[
				'post_title'   => '',
				'post_content' => $secret,
				'post_excerpt' => 'Confidential summary.',
			]
		);
		$this->gate_entry( $gated_id );

		foreach ( [ 'title', 'excerpt', 'title-excerpt' ] as $text ) {
			$html = self::render(
				$coverage_id,
				[
					'entryText'   => $text,
					'latestCount' => 2,
				]
			);

			$this->assertStringNotContainsString( 'Confidential', $html, $text );
			$this->assertCount( 2, self::items( $html ), $text );
		}
	}

	/**
	 * A restricted entry with a title shows the title alone, for an editor
	 * and a reader who typed the password too, since caches keep the page.
	 */
	public function test_restricted_entries_show_their_title_alone() {
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title'    => 'Members briefing',
				'post_content'  => '<!-- wp:paragraph --><p>Confidential figures.</p><!-- /wp:paragraph -->',
				'post_password' => 'pier',
			]
		);

		$signed_out = self::render( $coverage_id, [ 'entryText' => 'title-excerpt' ] );
		self::log_in_as( 'administrator' );
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = wp_hash_password( 'pier' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$signed_in                              = self::render( $coverage_id, [ 'entryText' => 'title-excerpt' ] );
		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		$this->assertSame( [ 'Protected: Members briefing' ], self::items( $signed_out ) );
		$timeless = static fn( $html ) => preg_replace( '/ data-rendered="\d+"/', '', $html );
		$this->assertSame( $timeless( $signed_out ), $timeless( $signed_in ) );
	}

	/**
	 * Blocks meant for members stay out of excerpts.
	 */
	public function test_blocks_hidden_from_the_public_stay_out() {
		$this->use_block_visibility_stub();
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title'   => '',
				'post_content' => self::members_only_paragraph( 'Confidential figures.' ) . '<!-- wp:paragraph --><p>Open to all.</p><!-- /wp:paragraph -->',
			]
		);

		foreach ( [ 'title', 'excerpt' ] as $text ) {
			$this->assertSame( [ 'Open to all.' ], self::items( self::render( $coverage_id, [ 'entryText' => $text ] ) ), $text );
		}
	}

	/**
	 * Entries link to themselves on the coverage page, or to their published
	 * breakout post, whose title they then show.
	 */
	public function test_links() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live-story/' ) );
		$entry_id = self::entry( $coverage_id, [ 'post_title' => 'Entry title' ] );

		$this->assertMatchesRegularExpression( '#<a class="[^"]*__link" href="[^"]*/live-story/[^"]*' . $entry_id . '"#', self::render( $coverage_id ) );

		$breakout_id = self::factory()->post->create( [ 'post_title' => 'The full story' ] );
		update_post_meta( $breakout_id, Breakout::BREAKOUT_SOURCE_ENTRY_META, $entry_id );
		update_post_meta( $entry_id, Breakout::ENTRY_BREAKOUT_POST_ID_META, $breakout_id );
		$html = self::render( $coverage_id );

		$this->assertSame( [ 'The full story' ], self::items( $html ) );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $breakout_id ) ) . '"', $html );
	}

	/**
	 * Titles, excerpts and the link's text print as text.
	 */
	public function test_output_is_escaped() {
		$coverage_id = self::create_coverage();
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live-story/' ) );
		self::entry(
			$coverage_id,
			[
				'post_title'   => 'Fish &amp; chips &lt;img src=x onerror=alert(1)&gt;',
				'post_content' => '<!-- wp:paragraph --><p>&lt;script&gt;alert(2)&lt;/script&gt; [gallery]</p><!-- /wp:paragraph -->',
			]
		);
		$html = self::render(
			$coverage_id,
			[
				'entryText'          => 'title-excerpt',
				'allUpdatesLinkText' => 'All <script>alert(3)</script>"news" & more',
			]
		);

		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '[gallery]', $html );
		$this->assertStringContainsString( 'Fish &amp; chips &lt;img', $html );
		$this->assertStringContainsString( '&quot;news&quot; &amp; more</a>', $html );
	}

	/**
	 * Values outside the choices fall back to the defaults, and nothing an
	 * attribute holds reaches the markup raw.
	 */
	public function test_attributes_are_sanitized() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$html        = self::render(
			$coverage_id,
			[
				'entryText' => '"><script>',
				'separator' => 'dot evil',
				'direction' => '" onload="x',
				'speed'     => 99,
				'style'     => [ 'spacing' => [ 'blockGap' => '1em;background:url(//evil.test)' ] ],
			]
		);

		$this->assertStringNotContainsString( 'evil', $html );
		$this->assertStringNotContainsString( 'onload', $html );
		$this->assertStringContainsString( 'data-text="title"', $html );
		$this->assertStringContainsString( 'has-dot-separator', $html );
		$this->assertStringContainsString( 'data-direction="forward"', $html );
		$this->assertStringContainsString( 'data-speed="10"', $html );
	}

	/**
	 * Block spacing sets the gap between entries.
	 */
	public function test_block_spacing_is_the_gap() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$gap         = static fn( $value ) => self::render( $coverage_id, [ 'style' => [ 'spacing' => [ 'blockGap' => $value ] ] ] );

		$this->assertStringContainsString( '-marquee-gap:var(--wp--preset--spacing--40)', $gap( 'var:preset|spacing|40' ) );
		$this->assertStringContainsString( '-marquee-gap:0px', $gap( '0' ) );
		$this->assertStringNotContainsString( '-marquee-gap', self::render( $coverage_id ) );
	}

	/**
	 * The time follows the site's format, and shows only when asked for.
	 */
	public function test_time_follows_the_sites_format() {
		$coverage_id = self::create_coverage();
		self::entry(
			$coverage_id,
			[
				'post_title' => 'Update',
				'post_date'  => '2026-03-04 15:07:00',
			]
		);
		update_option( 'time_format', 'H:i' );

		$this->assertSame( [ 'Update' ], self::items( self::render( $coverage_id ) ) );
		$this->assertSame( [ '15:07 Update' ], self::items( self::render( $coverage_id, [ 'showTime' => true ] ) ) );
	}

	/**
	 * The link to all updates: its default text in the site's own word for
	 * entries, the block's text, and when it doesn't show.
	 */
	public function test_link_to_all_updates() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$link        = static function ( array $attributes = [] ) use ( $coverage_id ) {
			preg_match( '#<a class="[^"]*__all-updates" href="([^"]*)">(.*?)</a>#', self::render( $coverage_id, $attributes ), $found );

			return array_slice( $found, 1 );
		};

		$this->assertSame( [], $link(), 'No page to link to.' );

		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live-story/' ) );
		$this->go_to( home_url( '/' ) );

		$this->assertSame( [ home_url( '/live-story/' ), 'See all entries' ], $link() );
		$this->assertSame( 'Follow it live', $link( [ 'allUpdatesLinkText' => ' Follow it live ' ] )[1] );
		$this->assertSame( [], $link( [ 'allUpdatesLink' => false ] ) );

		self::log_in_as( 'administrator' );
		self::dispatch(
			'POST',
			'/settings/entry-name',
			[
				'singular' => 'update',
				'plural'   => 'updates',
			]
		);
		$this->assertSame( 'updates', Entry_Name::word( 2 ) );
		$this->assertSame( 'See all updates', $link()[1] );

		$this->go_to( home_url( '/live-story/' ) );
		$this->assertSame( [], $link(), 'Hidden on the page it leads to.' );
	}

	/**
	 * The strip has one list, one labeled pause button and no live region.
	 * The link sits outside the part that moves.
	 */
	public function test_markup_for_assistive_technology() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		update_term_meta( $coverage_id, Taxonomy::CANONICAL_URL_META_KEY, home_url( '/live-story/' ) );
		$this->go_to( home_url( '/' ) );
		$html = self::render( $coverage_id );

		$this->assertSame( 1, substr_count( $html, '<ul' ) );
		$this->assertSame( 1, preg_match_all( '#<button type="button"[^>]*aria-label="Pause latest updates"#', $html ) );
		$this->assertStringNotContainsString( 'aria-live', $html );
		$this->assertGreaterThan( strpos( $html, '</button>' ), strpos( $html, '__all-updates' ) );
	}

	/**
	 * The pause button is there for the keyboard whatever the setting, and
	 * for everyone only when it's on.
	 */
	public function test_pause_button_setting() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$classes     = static function ( array $attributes ) use ( $coverage_id ): array {
			preg_match( '#<button type="button" class="([^"]*)"#', self::render( $coverage_id, $attributes ), $found );

			return explode( ' ', $found[1] );
		};

		$this->assertContains( 'is-focus-only', $classes( [] ), 'Off by default.' );
		$this->assertContains( 'is-focus-only', $classes( [ 'showPauseButton' => false ] ) );
		$this->assertNotContains( 'is-focus-only', $classes( [ 'showPauseButton' => true ] ) );
	}

	/**
	 * The route gives the entries the page shows, and tells an unchanged
	 * reply apart from a changed one.
	 */
	public function test_route_matches_the_page() {
		$coverage_id = self::coverage_with( [ 'First', 'Second' ] );
		$html        = self::render(
			$coverage_id,
			[
				'latestCount'   => 2,
				'entryText'     => 'title-excerpt',
				'excerptLength' => 6,
				'showTime'      => true,
			]
		);
		$params      = [
			'latest' => 2,
			'text'   => 'title-excerpt',
			'words'  => 6,
			'time'   => '1',
		];
		$response    = self::dispatch( 'GET', "/coverages/{$coverage_id}/marquee", $params );
		$data        = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'public, max-age=5', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'active', $data['status'] );
		$this->assertSame( Poll_Cursor::get_marker( $coverage_id ), $data['marker'] );
		$this->assertStringContainsString( $data['html'], $html );
		$this->assertStringContainsString( 'data-version="' . $data['version'] . '"', $html );

		self::entry( $coverage_id, [ 'post_title' => 'Third' ] );
		$changed = self::dispatch( 'GET', "/coverages/{$coverage_id}/marquee", $params )->get_data();

		$this->assertStringContainsString( '__title">Third</span>', $changed['html'] );
		$this->assertStringNotContainsString( '__title">Second</span>', $changed['html'] );
		$this->assertNotSame( $data['version'], $changed['version'] );
	}

	/**
	 * The route refuses values outside its ranges and coverages in the trash.
	 */
	public function test_route_validates() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$path        = "/coverages/{$coverage_id}/marquee";

		$this->assertSame( 400, self::dispatch( 'GET', $path, [ 'latest' => 21 ] )->get_status() );
		$this->assertSame( 400, self::dispatch( 'GET', $path, [ 'text' => 'body' ] )->get_status() );
		$this->assertSame( 400, self::dispatch( 'GET', $path, [ 'words' => 400 ] )->get_status() );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, 'trash' );
		$gone = self::dispatch( 'GET', $path );
		$this->assertSame( 404, $gone->get_status() );
		$this->assertSame( 'rolling_coverage_coverage_not_found', $gone->get_data()['code'] );
		$this->assertIsInt( $gone->get_data()['data']['rendered'] );
		$this->assertSame( 'public, max-age=5', $gone->get_headers()['Cache-Control'] );
	}

	/**
	 * On Automatic the marquee shows the page's liveblog.
	 */
	public function test_automatic_shows_the_pages_liveblog() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$page_id     = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} /-->',
			]
		);
		$this->go_to( get_permalink( $page_id ) );

		$this->assertSame( [ 'Update' ], self::items( self::render( 0 ) ) );
	}

	/**
	 * The pattern's bar holds a Status block and the marquee, and goes away
	 * with the marquee, but not once the publisher takes the marquee out.
	 */
	public function test_pattern_bar_goes_away_with_the_marquee() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		ob_start();
		include dirname( __DIR__ ) . '/includes/patterns/marquee-bar.php';
		$pattern = ob_get_clean();
		$bar     = parse_blocks( trim( $pattern ) )[0];
		$row     = $bar['innerBlocks'][0];

		$this->assertSame( 'full', $bar['attrs']['align'] );
		$this->assertStringContainsString( '--wp--preset--color--accent', $bar['attrs']['style']['color']['background'] );
		$this->assertSame(
			[ 'newspack-rolling-coverage/coverage-status', Coverage_Marquee_Block::BLOCK_NAME ],
			array_values( array_filter( array_column( $row['innerBlocks'], 'blockName' ) ) )
		);

		$chosen = str_replace( 'coverage-marquee {', 'coverage-marquee {"coverageId":' . $coverage_id . ',', $pattern );

		$this->assertStringContainsString( Coverage_Marquee_Block::BAR_CLASS, do_blocks( $chosen ) );
		$this->assertStringNotContainsString( Coverage_Marquee_Block::BAR_CLASS, do_blocks( $pattern ) );

		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );
		$this->assertSame( '', trim( do_blocks( $chosen ) ) );

		$without = preg_replace( '#<!-- wp:newspack-rolling-coverage/coverage-marquee .*?/-->#', '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->', $pattern );
		$this->assertStringContainsString( Coverage_Marquee_Block::BAR_CLASS, do_blocks( $without ) );
	}

	/**
	 * In a feed's layout the marquee renders once, above the entries, with
	 * the feed's liveblog whatever its own setting, and the blocks after it
	 * stay above the entries too.
	 *
	 * @dataProvider own_coverages
	 *
	 * @param bool $has_own Whether the marquee has a liveblog of its own.
	 */
	public function test_renders_once_in_a_feeds_layout( bool $has_own ) {
		$this->register_feed_block();
		$this->register_status_block();
		$coverage_id = self::coverage_with( [ 'First', 'Second' ] );
		$own         = $has_own ? '{"coverageId":' . self::coverage_with( [ 'Elsewhere' ] ) . '} ' : '';
		$this->go_to( home_url( '/' ) );

		$html = do_blocks(
			'<!-- wp:newspack-rolling-coverage/rolling-coverage {"coverageId":' . $coverage_id . '} -->'
			. '<!-- wp:group {"className":"newspack-rolling-coverage-feed","layout":{"type":"flex"}} --><div class="wp-block-group newspack-rolling-coverage-feed">'
			. '<!-- wp:newspack-rolling-coverage/coverage-marquee ' . $own . '/-->'
			. '<!-- wp:newspack-rolling-coverage/coverage-status /-->'
			. '<!-- wp:group {"className":"newspack-rolling-coverage-regular-entry"} --><div class="wp-block-group newspack-rolling-coverage-regular-entry"><!-- wp:post-title /--></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:newspack-rolling-coverage/rolling-coverage -->'
		);

		$this->assertSame( 1, substr_count( $html, '__viewport' ) );
		$this->assertSame( [ 'First', 'Second' ], self::items( $html ) );
		$this->assertSame( 1, substr_count( $html, 'class="newspack-ui__badge' ) );
		$this->assertLessThan( strpos( $html, 'class="newspack-ui__badge' ), strpos( $html, '__viewport' ) );
		$this->assertLessThan( strpos( $html, '<article' ), strpos( $html, 'class="newspack-ui__badge' ) );
	}

	/**
	 * A marquee with and without a liveblog of its own.
	 *
	 * @return array[]
	 */
	public function own_coverages(): array {
		return [
			'automatic' => [ false ],
			'custom'    => [ true ],
		];
	}

	/**
	 * The page and the route say when they rendered, so a page can tell a
	 * reply a cache kept from before it, whatever changed since.
	 */
	public function test_replies_are_ordered() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		$path        = "/coverages/{$coverage_id}/marquee";
		$before      = self::dispatch( 'GET', $path )->get_data()['rendered'];
		usleep( 2000 );
		$processor = new WP_HTML_Tag_Processor( self::render( $coverage_id ) );
		$processor->next_tag( 'div' );
		$page = (int) $processor->get_attribute( 'data-rendered' );
		usleep( 2000 );
		update_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, Taxonomy::STATUS_ARCHIVED );
		$ended = self::dispatch( 'GET', $path )->get_data();

		$this->assertGreaterThan( $before, $page );
		$this->assertGreaterThan( $page, $ended['rendered'] );
		$this->assertSame( 'archived', $ended['status'] );
	}

	/**
	 * The breakout posts of the listed entries load in one go.
	 */
	public function test_breakout_posts_are_primed() {
		$coverage_id = self::create_coverage();
		$count       = function ( int $entries ) use ( $coverage_id ): int {
			for ( $i = 0; $i < $entries; $i++ ) {
				$entry_id    = self::entry( $coverage_id, [ 'post_title' => 'Entry' ] );
				$breakout_id = self::factory()->post->create( [ 'post_title' => 'Story' ] );
				update_post_meta( $breakout_id, Breakout::BREAKOUT_SOURCE_ENTRY_META, $entry_id );
				update_post_meta( $entry_id, Breakout::ENTRY_BREAKOUT_POST_ID_META, $breakout_id );
			}

			self::render( $coverage_id );
			wp_cache_flush();
			$queries = get_num_queries();
			self::render( $coverage_id );

			return get_num_queries() - $queries;
		};

		$this->assertSame( $count( 1 ), $count( 4 ) );
	}

	/**
	 * A page with a marquee is one of the coverage's placements.
	 */
	public function test_counts_as_a_placement() {
		$coverage_id = self::coverage_with( [ 'Update' ] );
		self::factory()->post->create( [ 'post_content' => '<!-- wp:newspack-rolling-coverage/coverage-marquee {"coverageId":' . $coverage_id . '} /-->' ] );
		Placements::ensure_fresh();

		$this->assertSame( [ [ 'Coverage Marquee' ] ], array_column( Placements::for_coverage( $coverage_id ), 'blocks' ) );
	}
}
