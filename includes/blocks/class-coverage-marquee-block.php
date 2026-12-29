<?php
/**
 * Coverage Marquee Gutenberg block: registration, SSR and its entries route.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_Block;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `newspack-rolling-coverage/coverage-marquee` block, a strip
 * the latest entries of a coverage roll past in. The coverage is picked as
 * for the Coverage Status block. The server renders the entries as a plain
 * list, which reads and scrolls without a script; the view script rolls it.
 *
 * Every reader gets the same markup, from the page and from the route its
 * script asks, so nothing here may depend on who is reading.
 */
class Coverage_Marquee_Block {

	// Block name, as registered in block.json.
	const BLOCK_NAME = 'newspack-rolling-coverage/coverage-marquee';

	/**
	 * Class of a group around the marquee, such as the bar in the plugin's
	 * pattern, that goes away with it.
	 */
	const BAR_CLASS = 'newspack-rolling-coverage-marquee-bar';

	// Error code of the route's reply for a coverage that is gone.
	const NOT_FOUND = 'rolling_coverage_coverage_not_found';

	// Class names of the marquee's parts start with this.
	const PREFIX = 'newspack-rolling-coverage-marquee';

	const COUNT_MIN     = 1;
	const COUNT_MAX     = 20;
	const COUNT_DEFAULT = 5;

	const WORDS_MIN     = 5;
	const WORDS_MAX     = 40;
	const WORDS_DEFAULT = 15;

	const SPEED_MIN     = 1;
	const SPEED_MAX     = 10;
	const SPEED_DEFAULT = 4;

	const TEXT_TITLE         = 'title';
	const TEXT_EXCERPT       = 'excerpt';
	const TEXT_TITLE_EXCERPT = 'title-excerpt';

	// The choices of each setting that has a fixed list, its default first.
	const TEXTS      = [ self::TEXT_TITLE, self::TEXT_EXCERPT, self::TEXT_TITLE_EXCERPT ];
	const SEPARATORS = [ 'dot', 'none', 'slash', 'line' ];
	const DIRECTIONS = [ 'forward', 'reverse' ];

	/**
	 * How many entries past the block's number to read, so an entry with
	 * nothing everyone may read, such as an untitled protected one, doesn't
	 * leave the strip one short.
	 */
	const SPARE_ENTRIES = 5;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'localize_editor_config' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'localize_view_config' ] );
		add_filter( 'render_block_core/group', [ __CLASS__, 'drop_empty_bar' ], 10, 2 );
	}

	/**
	 * Registers the block type.
	 */
	public static function register_block(): void {
		register_block_type(
			NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'dist/blocks/coverage-marquee',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
			]
		);
	}

	/**
	 * Registers the route open pages and the editor's preview get the entries
	 * from.
	 */
	public static function register_routes(): void {
		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<term_id>\d+)/marquee',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'get_items' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'term_id' => [
						'required'          => true,
						'validate_callback' => [ Rolling_Coverage_Block::class, 'validate_term_id' ],
					],
					'latest'  => [
						'description' => __( 'How many entries to return.', 'newspack-rolling-coverage' ),
						'type'        => 'integer',
						'minimum'     => self::COUNT_MIN,
						'maximum'     => self::COUNT_MAX,
						'default'     => self::COUNT_DEFAULT,
					],
					'text'    => [
						'description' => __( 'What to show of each entry.', 'newspack-rolling-coverage' ),
						'type'        => 'string',
						'enum'        => self::TEXTS,
						'default'     => self::TEXT_TITLE,
					],
					'words'   => [
						'description' => __( 'How many words an excerpt keeps.', 'newspack-rolling-coverage' ),
						'type'        => 'integer',
						'minimum'     => self::WORDS_MIN,
						'maximum'     => self::WORDS_MAX,
						'default'     => self::WORDS_DEFAULT,
					],
					'time'    => [
						'description' => __( 'Whether each entry starts with its time.', 'newspack-rolling-coverage' ),
						'type'        => 'boolean',
						'default'     => false,
					],
				],
			]
		);
	}

	/**
	 * The route up to the coverage ID.
	 *
	 * @return string
	 */
	private static function rest_url_base(): string {
		return esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' ) );
	}

	/**
	 * Gives the view script the route. It goes with the script rather than in
	 * the block's markup, since the script prints the route's reply as HTML
	 * and an author can write markup of their own.
	 */
	public static function localize_view_config(): void {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		foreach ( $block_type instanceof WP_Block_Type ? $block_type->view_script_handles : [] as $handle ) {
			wp_localize_script( $handle, 'newspackCoverageMarquee', [ 'restUrl' => self::rest_url_base() ] );
		}
	}

	/**
	 * Gives the editor script what its settings and preview need.
	 */
	public static function localize_editor_config(): void {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		foreach ( $block_type instanceof WP_Block_Type ? $block_type->editor_script_handles : [] as $handle ) {
			wp_localize_script(
				$handle,
				'newspackCoverageMarqueeBlock',
				[
					'allUpdatesText'   => Layout_Templates::all_updates_text(),
					'restUrl'          => self::rest_url_base(),
					'sourceEntryField' => Breakout::BREAKOUT_SOURCE_ENTRY_FIELD,
					'statusMetaKey'    => Taxonomy::STATUS_META_KEY,
					'taxonomySlug'     => Taxonomy::TAXONOMY_SLUG,
				]
			);
		}
	}

	/**
	 * Server-side render callback.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content    Block content (unused).
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered HTML, or '' with no coverage, an ended one, or no entries to show.
	 */
	public static function render_block( array $attributes, string $content, WP_Block $block ): string {
		$coverage_id = Page_Coverages::coverage_for_block( $block, (int) ( $attributes['coverageId'] ?? 0 ) );
		$status      = $coverage_id ? Rolling_Coverage_Block::coverage_status( $coverage_id ) : '';

		if ( ! $coverage_id || Taxonomy::STATUS_ARCHIVED === $status ) {
			return '';
		}

		$settings = self::settings( $attributes );

		// Read before the entries: a change landing in between then reaches
		// the page with the next check rather than passing for seen.
		$rendered = self::now();
		$marker   = Poll_Cursor::get_marker( $coverage_id );
		$items    = self::render_items( $coverage_id, $settings );

		if ( '' === $items ) {
			return '';
		}

		$gap     = Rolling_Coverage_Block::gap_css_value( self::item_gap( $attributes ) );
		$wrapper = [
			'class'            => sprintf( 'has-%s-separator', $settings['separator'] ),
			'style'            => '' !== $gap ? sprintf( '--%s-gap:%s', self::PREFIX, $gap ) : '',
			'data-coverage-id' => $coverage_id,
			'data-status'      => $status,
			'data-latest'      => $settings['latest'],
			'data-text'        => $settings['text'],
			'data-words'       => $settings['words'],
			'data-time'        => $settings['time'] ? '1' : '0',
			'data-speed'       => $settings['speed'],
			'data-direction'   => $settings['direction'],
			'data-marker'      => $marker,
			'data-version'     => self::version( $items ),
			'data-rendered'    => $rendered,
		];

		// Feed readers and Lite Site pages run no script, so there is nothing to pause.
		$pause = is_feed() || Lite_Feed::is_lite_render() ? '' : self::render_pause_button( ! empty( $attributes['showPauseButton'] ) );

		return sprintf(
			'<div %1$s><div class="%2$s__strip"><div class="%2$s__viewport"><div class="%2$s__track"><ul class="%2$s__list" role="list" aria-label="%3$s">%4$s</ul></div></div>%5$s</div>%6$s</div>',
			get_block_wrapper_attributes( array_filter( $wrapper, static fn( $value ) => '' !== $value ) ),
			self::PREFIX,
			esc_attr__( 'Latest updates', 'newspack-rolling-coverage' ),
			$items,
			$pause,
			self::render_all_updates_link( $attributes, $coverage_id )
		);
	}

	/**
	 * REST callback: a coverage's marquee entries as the block renders them,
	 * for open pages to replace theirs with when `version` differs. Every
	 * reader with the same block asks the same URL, and the reply is cached
	 * as a poll reply is.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_items( WP_REST_Request $request ): WP_REST_Response {
		$coverage_id = (int) $request['term_id'];
		$rendered    = self::now();

		if ( ! Page_Coverages::is_followable( $coverage_id ) ) {
			return self::cached(
				rest_convert_error_to_response(
					new WP_Error(
						self::NOT_FOUND,
						__( 'Liveblog not found.', 'newspack-rolling-coverage' ),
						[
							'status'   => 404,
							'rendered' => $rendered,
						]
					)
				)
			);
		}

		$settings = self::settings(
			[
				'latestCount'   => $request['latest'],
				'entryText'     => $request['text'],
				'excerptLength' => $request['words'],
				'showTime'      => $request['time'],
			]
		);

		$marker = Poll_Cursor::get_marker( $coverage_id );
		$html   = self::render_items( $coverage_id, $settings );

		return self::cached(
			new WP_REST_Response(
				[
					'html'            => $html,
					'version'         => self::version( $html ),
					'rendered'        => $rendered,
					'marker'          => $marker,
					'status'          => Rolling_Coverage_Block::coverage_status( $coverage_id ),
					'minPollInterval' => Rolling_Coverage_Block::get_min_poll_interval(),
				]
			)
		);
	}

	/**
	 * A reply of the route, for caches to keep as long as a poll reply. One
	 * that says the liveblog is gone too, so a restored one isn't kept out
	 * for as long as caches keep other missing pages.
	 *
	 * @param WP_REST_Response $response Reply.
	 * @return WP_REST_Response
	 */
	private static function cached( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'public, max-age=' . Rolling_Coverage_Block::poll_max_age( Rolling_Coverage_Block::get_min_poll_interval() ) );

		return $response;
	}

	/**
	 * The moment something renders, which the page and the route's replies
	 * carry. Caches can hand a page a reply older than the page itself, and
	 * this is what orders the two, whatever changed: entries, one deleted,
	 * or the liveblog's status, which leaves no date of its own.
	 *
	 * @return int Milliseconds since the epoch.
	 */
	private static function now(): int {
		return (int) ( microtime( true ) * 1000 );
	}

	/**
	 * Render nothing for a bar whose marquee renders nothing, so no empty
	 * bar stays once the liveblog ends. A bar the publisher took the marquee
	 * out of is an ordinary group.
	 *
	 * Parameters stay untyped because this runs for every group on the site,
	 * after other plugins' filters that may hand on unexpected types.
	 *
	 * @param string $block_content Rendered block.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function drop_empty_bar( $block_content, $block ) {
		$class_name = is_array( $block ) ? ( $block['attrs']['className'] ?? '' ) : '';

		if ( ! is_string( $block_content ) || ! is_string( $class_name ) || ! in_array( self::BAR_CLASS, explode( ' ', $class_name ), true ) ) {
			return $block_content;
		}

		return self::holds_marquee( $block['innerBlocks'] ?? [] ) && ! str_contains( $block_content, self::PREFIX . '__list' ) ? '' : $block_content;
	}

	/**
	 * Whether parsed blocks hold a marquee, at any depth.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return bool
	 */
	private static function holds_marquee( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( self::BLOCK_NAME === ( $block['blockName'] ?? '' ) || self::holds_marquee( $block['innerBlocks'] ?? [] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The block's own settings, each within its range or its list of choices.
	 *
	 * The excerpt length is left at its default where no excerpt shows, so
	 * blocks that look the same share one cached reply.
	 *
	 * @param array $attributes Block attributes.
	 * @return array{latest: int, text: string, words: int, time: bool, separator: string, speed: int, direction: string}
	 */
	private static function settings( array $attributes ): array {
		$text = self::choice( $attributes['entryText'] ?? '', self::TEXTS );

		return [
			'latest'    => self::within( $attributes['latestCount'] ?? null, self::COUNT_MIN, self::COUNT_MAX, self::COUNT_DEFAULT ),
			'text'      => $text,
			'words'     => self::TEXT_TITLE === $text ? self::WORDS_DEFAULT : self::within( $attributes['excerptLength'] ?? null, self::WORDS_MIN, self::WORDS_MAX, self::WORDS_DEFAULT ),
			'time'      => ! empty( $attributes['showTime'] ),
			'separator' => self::choice( $attributes['separator'] ?? '', self::SEPARATORS ),
			'speed'     => self::within( $attributes['speed'] ?? null, self::SPEED_MIN, self::SPEED_MAX, self::SPEED_DEFAULT ),
			'direction' => self::choice( $attributes['direction'] ?? '', self::DIRECTIONS ),
		];
	}

	/**
	 * A value from a list of choices, or the list's first for anything else.
	 *
	 * @param mixed    $value   Raw value.
	 * @param string[] $choices The choices, the default first.
	 * @return string
	 */
	private static function choice( $value, array $choices ): string {
		return in_array( $value, $choices, true ) ? $value : $choices[0];
	}

	/**
	 * A whole number held within a range.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Lowest.
	 * @param int   $max      Highest.
	 * @param int   $fallback For a value that isn't a number.
	 * @return int
	 */
	private static function within( $value, int $min, int $max, int $fallback ): int {
		return is_numeric( $value ) ? min( max( $min, (int) $value ), $max ) : $fallback;
	}

	/**
	 * The gap between entries from the block's Block spacing. A value with an
	 * axis each way counts by its horizontal one.
	 *
	 * @param array $attributes Block attributes.
	 * @return mixed
	 */
	private static function item_gap( array $attributes ) {
		$gap = wp_sanitize_block_gap_value( $attributes['style']['spacing']['blockGap'] ?? null );

		return is_array( $gap ) ? ( $gap['left'] ?? $gap['top'] ?? null ) : $gap;
	}

	/**
	 * A short fingerprint of the entries' markup, for a page to tell whether
	 * a reply differs from what it shows.
	 *
	 * @param string $html The entries.
	 * @return string
	 */
	private static function version( string $html ): string {
		return substr( md5( $html ), 0, 12 );
	}

	/**
	 * The entries as list items.
	 *
	 * @param int   $coverage_id Coverage term ID.
	 * @param array $settings    From settings().
	 * @return string
	 */
	private static function render_items( int $coverage_id, array $settings ): string {
		$items   = [];
		$entries = Rolling_Coverage_Block::latest_entries( $coverage_id, $settings['latest'] + self::SPARE_ENTRIES );

		Rolling_Coverage_Block::prime_breakout_posts( $entries );

		foreach ( $entries as $entry ) {
			$item = self::render_item( $entry, $settings );

			if ( '' !== $item ) {
				$items[] = $item;
			}

			if ( count( $items ) === $settings['latest'] ) {
				break;
			}
		}

		return implode( '', $items );
	}

	/**
	 * One entry as a list item, linked as the layouts link it: to its
	 * published breakout post, else to the entry on the coverage page.
	 *
	 * @param WP_Post $entry    Entry post.
	 * @param array   $settings From settings().
	 * @return string '' for an entry with nothing everyone may read.
	 */
	private static function render_item( WP_Post $entry, array $settings ): string {
		$shows_excerpt = self::TEXT_TITLE !== $settings['text'];
		$card          = Breakout_Card::for_entry( $entry->ID, $shows_excerpt );
		$title         = self::title( $entry, $card );
		$excerpt       = $shows_excerpt ? self::excerpt( $entry, $card, $settings['words'] ) : '';

		if ( self::TEXT_EXCERPT === $settings['text'] && '' !== $excerpt ) {
			$title = '';
		}

		if ( '' === $title && '' === $excerpt ) {
			$excerpt = Entry_Bindings::get_fallback_title( $entry );
		}

		if ( '' === $title && '' === $excerpt && null !== $card ) {
			$title = Breakout_Label::for_post( (int) $card['post_id'] );
		}

		if ( '' === $title && '' === $excerpt ) {
			return '';
		}

		$parts = array_filter(
			[
				$settings['time'] ? self::render_time( $entry ) : '',
				'' !== $title ? sprintf( '<span class="%s__title">%s</span>', self::PREFIX, esc_html( $title ) ) : '',
				'' !== $excerpt ? sprintf( '<span class="%s__excerpt">%s</span>', self::PREFIX, esc_html( $excerpt ) ) : '',
			]
		);

		return sprintf(
			'<li class="%1$s__item"><a class="%1$s__link" href="%2$s">%3$s</a></li>',
			self::PREFIX,
			esc_url( null !== $card ? $card['url'] : Entry_Bindings::entry_link_url( $entry->ID ) ),
			implode( ' ', $parts )
		);
	}

	/**
	 * An entry's title as plain text: its published breakout post's, else its
	 * own. Untitled is read from the stored title, since core gives an
	 * untitled password-protected entry the title "Protected: ".
	 *
	 * @param WP_Post    $entry Entry post.
	 * @param array|null $card  From Breakout_Card::for_entry().
	 * @return string
	 */
	private static function title( WP_Post $entry, ?array $card ): string {
		if ( null !== $card && '' !== $card['title'] ) {
			return $card['title'];
		}

		return '' === trim( wp_strip_all_tags( $entry->post_title ) ) ? '' : trim( Post_Type::plain_title( get_the_title( $entry ) ) );
	}

	/**
	 * An entry's opening words as plain text: its published breakout post's
	 * summary, else its own excerpt, else the start of its text. A restricted
	 * entry has none, its own excerpt included (Entry_Bindings::is_restricted()).
	 *
	 * @param WP_Post    $entry Entry post.
	 * @param array|null $card  From Breakout_Card::for_entry().
	 * @param int        $words Number of words to keep.
	 * @return string
	 */
	private static function excerpt( WP_Post $entry, ?array $card, int $words ): string {
		if ( null !== $card ) {
			// The summary is plain text, which get_html_summary() reads as HTML.
			return Post_Type::get_html_summary( esc_html( $card['summary'] ), $words );
		}

		if ( Entry_Bindings::is_restricted( $entry ) ) {
			return '';
		}

		$excerpt = Post_Type::get_html_summary( $entry->post_excerpt, $words );

		return '' !== $excerpt ? $excerpt : Entry_Bindings::public_summary( $entry, $words );
	}

	/**
	 * An entry's time, in the site's time format.
	 *
	 * @param WP_Post $entry Entry post.
	 * @return string
	 */
	private static function render_time( WP_Post $entry ): string {
		$format = (string) get_option( 'time_format' );

		return sprintf(
			'<time class="%s__time" datetime="%s">%s</time>',
			self::PREFIX,
			esc_attr( get_the_date( 'c', $entry ) ),
			esc_html( get_the_date( '' !== $format ? $format : 'g:i a', $entry ) )
		);
	}

	/**
	 * The button that pauses the strip, shown only while the view script
	 * rolls it. The icons are the pause and play icons of `@wordpress/icons`.
	 *
	 * @param bool $is_visible Whether everyone sees it. Otherwise it shows only
	 *                         while it has keyboard focus and while the strip
	 *                         is paused, so keyboard and screen reader users
	 *                         can always stop the text.
	 * @return string
	 */
	private static function render_pause_button( bool $is_visible ): string {
		$pause = __( 'Pause latest updates', 'newspack-rolling-coverage' );
		$icon  = '<svg class="%1$s__%2$s-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="%3$s"%4$s/></svg>';

		return sprintf(
			'<button type="button" class="%1$s__pause%6$s" aria-label="%2$s" data-label-pause="%2$s" data-label-resume="%3$s">%4$s%5$s</button>',
			self::PREFIX,
			esc_attr( $pause ),
			esc_attr__( 'Resume latest updates', 'newspack-rolling-coverage' ),
			sprintf( $icon, self::PREFIX, 'pause', 'M7.75 7.25V16.75H9.25V7.25H7.75ZM14.75 7.25V16.75H16.25V7.25H14.75Z', '' ),
			sprintf( $icon, self::PREFIX, 'resume', 'M8.25 16.75L15.25 12L8.25 7.25L8.25 16.75Z', ' fill="currentColor"' ),
			$is_visible ? '' : ' is-focus-only'
		);
	}

	/**
	 * The link to the coverage page, as a capped feed shows it: nothing
	 * without a page to link to, or on that page itself.
	 *
	 * @param array $attributes  Block attributes.
	 * @param int   $coverage_id Coverage term ID.
	 * @return string
	 */
	private static function render_all_updates_link( array $attributes, int $coverage_id ): string {
		$url = false === ( $attributes['allUpdatesLink'] ?? true ) ? '' : Taxonomy::get_coverage_page_url( $coverage_id );

		if ( '' === $url || Rolling_Coverage_Block::is_coverage_page( $url ) ) {
			return '';
		}

		$text = is_string( $attributes['allUpdatesLinkText'] ?? null ) ? trim( wp_strip_all_tags( $attributes['allUpdatesLinkText'] ) ) : '';

		return sprintf(
			'<a class="%s__all-updates" href="%s">%s</a>',
			self::PREFIX,
			esc_url( $url ),
			esc_html( '' !== $text ? $text : Layout_Templates::all_updates_text() )
		);
	}
}
