<?php
/**
 * Rolling Coverage Gutenberg block: registration, SSR, and the dedicated
 * polling/pagination REST route.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use Google\Site_Kit\Modules\Analytics_4;
use Google\Site_Kit\Modules\Analytics_4\Settings as Site_Kit_Analytics_4_Settings;
use WP_Block;
use WP_Block_Supports;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Term;
use WP_Theme_JSON;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `newspack-rolling-coverage/rolling-coverage` block, its
 * server-side render, and the REST route used for both forward polling
 * (new entries) and backward pagination (older entries).
 */
class Rolling_Coverage_Block {

	// The block's registered name.
	const BLOCK_NAME = 'newspack-rolling-coverage/rolling-coverage';

	// Max number of entries returned per poll response.
	const POLL_CAP = 50;

	// Seconds a poll response may be cached: enough for readers polling at the
	// same moment to share one response. At most half the block's default poll
	// interval, because a Batcache hit sends this same max-age again, so the
	// edge can serve a response for up to twice as long. A site's minimum poll
	// interval raises it; see get_min_poll_interval().
	const POLL_MAX_AGE = 5;

	// Seconds a shared poll's window reaches back at least. A page needs a
	// reply that still holds a change for its poll interval plus up to twice
	// the reply's cache lifetime; slower pages take their cursor path.
	const SHARED_WINDOW = 300;

	// Max number of entries returned per page.
	const PER_PAGE_MAX = 100;

	// Feed order: newest first, and entries published in the same second in
	// a fixed order, so load more can continue from the last one shown.
	const FEED_ORDER = [
		'date' => 'DESC',
		'ID'   => 'DESC',
	];

	// Query var holding the `[ post_date_gmt, ID ]` load more continues after.
	const LOAD_MORE_BOUND_VAR = 'rolling_coverage_load_more_bound';

	// Newer entries a feed opened at a shared entry counts up to: one past a hundred, which reads as "more than 100".
	const NEWER_COUNT_CAP = 101;

	// CSS class/ID prefix for the block's front-end markup.
	const MARKUP_PREFIX = 'newspack-rolling-coverage';

	// Attribute the view script looks for on the control's link to the live feed.
	const LATEST_ATTRIBUTE = 'data-rc-latest';

	// Word count cap for an archived entry's collapsed-content summary; CSS clips it to one line regardless.
	const ARCHIVED_ENTRY_SUMMARY_WORD_CAP = 50;

	// Level of a title from a Slack message in a layout that shows no titles: the level most layouts give entry titles.
	const MESSAGE_TITLE_HEADING_LEVEL = 4;

	/**
	 * Core's author blocks and the newspack-plugin blocks that stand in for
	 * them (see with_newspack_author_blocks()).
	 *
	 * @var array<string, string>
	 */
	const NEWSPACK_AUTHOR_BLOCKS = [
		'core/post-author-name' => 'newspack/byline',
		'core/avatar'           => 'newspack/avatar',
	];

	/**
	 * The text color a converted byline takes when it has none of its own:
	 * the entry's, as core's author name shows it. The Newspack Block Theme
	 * mutes `newspack/byline` otherwise.
	 *
	 * @var string
	 */
	const BYLINE_TEXT_COLOR = 'currentColor';

	/**
	 * The size newspack-plugin's Avatar block shows when it sets none.
	 *
	 * @var int
	 */
	const NEWSPACK_AVATAR_SIZE = 48;

	/**
	 * The block style a converted avatar takes when it has none of its own,
	 * as core stores a block style: newspack-plugin's Overlapped, which
	 * stacks co-authors' avatars.
	 *
	 * @var string
	 */
	const AVATAR_STYLE_CLASS = 'is-style-overlapped';

	/**
	 * Attributes the editor's block supports add, and the supports that add
	 * each, as `@wordpress/block-editor` registers them. A block type declares
	 * them on the server only once core registers its supports, so a
	 * conversion checks the supports themselves. `className`, the color
	 * attributes and `style` are checked in supports_attribute().
	 *
	 * @var array<string, array[]>
	 */
	const SUPPORT_ATTRIBUTES = [
		'align'       => [ [ 'align' ] ],
		'anchor'      => [ [ 'anchor' ] ],
		'ariaLabel'   => [ [ 'ariaLabel' ] ],
		'borderColor' => [ [ 'border', 'color' ], [ '__experimentalBorder', 'color' ] ],
		'fontFamily'  => [ [ 'typography', '__experimentalFontFamily' ], [ 'typography', 'fontFamily' ] ],
		'fontSize'    => [ [ 'typography', 'fontSize' ] ],
		'gradient'    => [ [ 'color', 'gradients' ] ],
		'layout'      => [ [ 'layout' ] ],
		'style'       => [ [ 'typography' ], [ 'border' ], [ '__experimentalBorder' ], [ 'color' ], [ 'dimensions' ], [ 'background' ], [ 'spacing' ], [ 'shadow' ] ],
	];

	/**
	 * The newspack-plugin helper that shipped with the Byline block update
	 * the conversion needs (see uses_newspack_author_blocks()). It enqueues
	 * newspack-plugin's block stylesheet, which render_block() calls it for.
	 *
	 * @var callable
	 */
	private static $newspack_byline_update = [ '\\Newspack\\Blocks', 'enqueue_frontend_style' ];

	// Option name prefix for persisted entry templates: newspack_rolling_coverage_tpl_{coverage_id}_{hash}.
	const TEMPLATE_OPTION_PREFIX = 'newspack_rolling_coverage_tpl_';

	// The prefix versions up to 0.3.0 stored templates under. Pages cached
	// before an update still poll with those keys, so load_block_config()
	// moves each one to the current prefix the first time it is read.
	const LEGACY_TEMPLATE_OPTION_PREFIX = 'rc_tpl_';

	/**
	 * How many stored block configs to keep per coverage: far more than one
	 * coverage shows at once, so configs in use stay stored while those of
	 * edited layouts age out. A page whose config is gone reloads.
	 *
	 * @var int
	 */
	const CONFIGS_KEPT = 50;

	const PINNED_CARD_CLASS = 'newspack-rolling-coverage-pinned-card';

	/**
	 * Class of the group that shows an entry that isn't pinned.
	 */
	const REGULAR_ENTRY_CLASS = 'newspack-rolling-coverage-regular-entry';

	/**
	 * Class of the Full Story Entry group, which shows an entry whose
	 * breakout post is published: an unpinned one, or a pinned one too when
	 * the group holds the pinned row (see is_full_story()).
	 */
	const BREAKOUT_ENTRY_CLASS = 'newspack-rolling-coverage-breakout-entry';

	/**
	 * Class of the Pinned group, which holds the template for pinned entries:
	 * the pinned card, and a Full Story Entry group for pinned entries whose
	 * breakout post is published. It renders once, around every pinned
	 * entry's article, so the pinned entries stack in its place (see
	 * render_pinned_stack()).
	 */
	const PINNED_STACK_CLASS = 'newspack-rolling-coverage-pinned-stack';

	/**
	 * Class of the summary card, the group showing the coverage's Summary
	 * once, above the entries in the built-in layouts. It belongs to the
	 * coverage rather than to each entry (see Entry_Bindings::is_coverage_item()),
	 * and renders with the Summary as its post (see render_summary_card()).
	 */
	const SUMMARY_CARD_CLASS = 'newspack-rolling-coverage-summary-card';

	/**
	 * Attribute naming the Summary a summary card shows, 0 on the empty
	 * placeholder a feed holds while there is none, so the view script can
	 * swap in the Summary a poll brings.
	 */
	const SUMMARY_ATTRIBUTE = 'data-rc-summary';

	/**
	 * Attribute holding the summary card's "Updated" line in its clock-time
	 * form (Entry_Bindings::updated_text()), which the view script compares
	 * with each poll's to tell when a card showing the time now reads
	 * differently, rather than the card's text, which the browser, an embed's
	 * script or the relative dates the view script keeps current may have
	 * changed.
	 */
	const SUMMARY_UPDATED_ATTRIBUTE = 'data-rc-updated';

	/**
	 * Class of the layout's Feed group, which holds everything the coverage
	 * shows.
	 */
	const FEED_CLASS = 'newspack-rolling-coverage-feed';

	/**
	 * Class of an entry's Post Date that shows only when the entry wasn't
	 * published on the site's current day, as Clock's calendar date under
	 * the time (see mark_earlier_day_entry_date()).
	 */
	const EARLIER_DAY_DATE_CLASS = 'newspack-rolling-coverage-earlier-day-date';

	/**
	 * Attribute holding the site's day an entry was published on, `Y-m-d`,
	 * which the view script compares with the site's current day.
	 */
	const ENTRY_DAY_ATTRIBUTE = 'data-rc-day';

	/**
	 * Class of an entry, ad or Load more button placed in a grid Feed by the
	 * entry group's placement while the pinned card or Pinned group carries
	 * one of its own: it takes the full row while no pinned entry shows (see
	 * place_in_grid() and place_beside_entries()).
	 */
	const BESIDE_PINNED_CLASS = 'newspack-rolling-coverage-entry-beside-pinned';

	/**
	 * The child layout values that place a block in a grid.
	 */
	const GRID_PLACEMENT_KEYS = [ 'columnStart', 'columnSpan', 'rowStart', 'rowSpan' ];

	/**
	 * Object cache group for the coverage's latest breakout post. Keys carry
	 * the posts and terms last-changed stamps, so they expire on their own.
	 */
	const BREAKOUT_CACHE_GROUP = 'newspack-rolling-coverage-breakouts';

	/**
	 * Object cache group for the summary card polls carry, keyed on what it
	 * shows, so an edit, another layout or a new day renders it again.
	 */
	const SUMMARY_CACHE_GROUP = 'newspack-rolling-coverage-summary-cards';

	/**
	 * The custom property holding the space between the coverage's items:
	 * the archived notice, Follow, each entry, the separator and ads. It
	 * comes from the Feed group's Block spacing; its fallback, `spacing-50`,
	 * is in the block's stylesheet.
	 */
	const FEED_GAP_PROPERTY = '--newspack-rolling-coverage-gap';

	/**
	 * The custom property holding a grid Feed's column gap, set only when its
	 * Block spacing gives the columns their own value; the block's stylesheet
	 * falls back to FEED_GAP_PROPERTY.
	 */
	const FEED_COLUMN_GAP_PROPERTY = '--newspack-rolling-coverage-column-gap';

	/**
	 * Marks where the coverage's items go while the Feed group and the groups
	 * wrapping it render.
	 */
	const FEED_ITEMS_PLACEHOLDER = '<!-- newspack-rolling-coverage-feed-items -->';

	/**
	 * The space between the blocks of an entry group or pinned card whose
	 * Block spacing is unset.
	 */
	const DEFAULT_ENTRY_GAP = 'var:preset|spacing|20';

	// Term meta key storing the coverage's latest entry modified timestamp.
	const LAST_MODIFIED_META_KEY = 'rolling_coverage_last_modified';

	// Handle of the Newspack Theme editor script that unregisters the post blocks.
	const THEME_BLOCK_REMOVAL_SCRIPT = 'newspack-hide-fse-blocks';

	// Post blocks the entry template is built from.
	const TEMPLATE_POST_BLOCKS = [
		'core/post-title',
		'core/post-date',
		'core/post-content',
		'core/post-excerpt',
		'core/post-featured-image',
		'core/post-author-name',
		'core/avatar',
	];

	// Marks the layout's own core Avatar blocks, the only ones show_entry_avatars() turns Avatar Display on for.
	const LAYOUT_AVATAR_ATTR = 'newspackRollingCoverageLayoutAvatar';

	/**
	 * The host page's post ID, captured at the start of render_block()
	 * before the global $post is swapped to individual entries. Used by
	 * Social_Sharing::get_entry_share_url() to build the share URL with
	 * an rc_source pointing back to this page, and to link the "Jump to
	 * latest" button to the live feed.
	 *
	 * @var int
	 */
	private static $host_post_id = 0;

	/**
	 * The host post whose ad settings apply to the entries get_entries()
	 * answers with; 0 when the feed isn't on that post's own page.
	 *
	 * @var int
	 */
	private static $ads_host_post_id = 0;

	/**
	 * Whether the request get_entries() is answering comes from the host
	 * post's own page, so its ads may send that post's details.
	 *
	 * @var bool
	 */
	private static $has_host_key = false;

	/**
	 * Whether the feed rendering right now is capped. It shows only a few
	 * entries, so Social_Sharing::get_entry_share_url() sends readers to the
	 * coverage's page rather than back to the page holding the feed.
	 *
	 * @var bool
	 */
	private static $is_capped_feed = false;

	/**
	 * How many entries are rendering right now. The entry filters below act
	 * only while it's non-zero, so an entry's own single page is left alone.
	 *
	 * @var int
	 */
	private static $entry_render_depth = 0;

	/**
	 * Whether each entry has an alternative byline, by post ID, so a bot
	 * entry's author blocks look it up once per request.
	 *
	 * @var array<int, bool>
	 */
	private static $alternative_bylines = [];

	/**
	 * How many coverage-level block lists are rendering right now. The
	 * filters that space an entry's blocks and drop its empty Buttons act
	 * on them too.
	 *
	 * @var int
	 */
	private static $coverage_render_depth = 0;

	/**
	 * Whether the entry rendering now shows as unpinned, whatever its pinned
	 * state. Read by the entry bindings that show the pinned label and row.
	 *
	 * @var bool
	 */
	private static $ignoring_pinning = false;

	/**
	 * The coverage page URL the all-updates paragraph links to while
	 * the coverage-level blocks render; empty otherwise.
	 *
	 * @var string
	 */
	private static $all_updates_url = '';

	/**
	 * The block's own text for the all-updates link while the
	 * coverage-level blocks render; empty keeps the layout's text.
	 *
	 * @var string
	 */
	private static $all_updates_link_text = '';

	/**
	 * The stored summary card a poll reply carries the Summary in (see
	 * poll_response()), set while get_entries() answers a feed that shows
	 * one; null otherwise.
	 *
	 * @var array|null
	 */
	private static $poll_summary_card = null;

	/**
	 * Whether the poll get_entries() answers comes from a lite page, whose
	 * summary card shows the time of the Summary's last edit.
	 *
	 * @var bool
	 */
	private static $poll_is_lite = false;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'localize_block_config' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'keep_template_post_blocks' ], 11 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'localize_frontend_config' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'delete_term', [ __CLASS__, 'delete_coverage_template_options' ], 10, 3 );
		// After Post_Type records publish and takedown times at priority 10, which polls read.
		add_action( 'transition_post_status', [ __CLASS__, 'update_coverage_last_modified' ], 11, 3 );
		add_filter( 'posts_where', [ __CLASS__, 'load_more_bound_where' ], 10, 2 );
		add_filter( 'posts_where', [ __CLASS__, 'marker_where' ], 10, 2 );
		add_filter( 'render_block_core/post-date', [ __CLASS__, 'mark_absolute_entry_date' ], 9, 3 );
		add_filter( 'render_block_core/post-date', [ __CLASS__, 'mark_relative_entry_date' ], 10, 3 );
		add_filter( 'render_block_core/post-date', [ __CLASS__, 'mark_earlier_day_entry_date' ], 10, 3 );
		add_filter( 'pre_option_show_avatars', [ __CLASS__, 'show_entry_avatars' ] );
		add_filter( 'render_block_core/avatar', [ __CLASS__, 'hide_slack_bot_byline' ], 10, 3 );
		add_filter( 'render_block_newspack/avatar', [ __CLASS__, 'hide_slack_bot_byline' ], 10, 3 );
		add_filter( 'render_block_core/avatar', [ __CLASS__, 'size_entry_avatar' ], 10, 2 );
		add_filter( 'render_block_core/post-author-name', [ __CLASS__, 'hide_slack_bot_byline' ], 10, 3 );
		add_filter( 'render_block_newspack/byline', [ __CLASS__, 'hide_slack_bot_byline' ], 10, 3 );
		add_filter( 'get_coauthors', [ __CLASS__, 'drop_slack_bot_coauthor' ], 10, 2 );
		add_filter( 'render_block_core/post-content', [ __CLASS__, 'drop_entry_content_class' ], 10, 3 );
		add_filter( 'render_block_core/group', [ __CLASS__, 'apply_entry_block_gap' ], 10, 3 );
		add_filter( 'render_block_core/columns', [ __CLASS__, 'apply_entry_block_gap' ], 10, 3 );
		add_filter( 'render_block_core/buttons', [ __CLASS__, 'drop_empty_entry_buttons' ], 10, 1 );
		add_filter( 'the_content', [ __CLASS__, 'withhold_gated_entry' ], 999 );
	}

	/**
	 * Renders an entry's blocks with the entry filters active.
	 *
	 * @param callable $render Renders the entry and returns its HTML.
	 * @return string
	 */
	public static function render_as_entry( callable $render ): string {
		++self::$entry_render_depth;
		$restore_additions = self::hold_back_page_additions();

		try {
			return (string) $render();
		} finally {
			$restore_additions();
			--self::$entry_render_depth;
		}
	}

	/**
	 * Keeps what other plugins add once per page out of the entry about to
	 * render, and returns what puts it back.
	 *
	 * These plugins work on `the_content` of a post or page's own page. Entries
	 * run through `the_content` on the same page, so without this an entry
	 * takes what's meant for the host post:
	 *
	 * - On a classic theme, Jetpack adds its Related Posts placeholder to
	 *   every `the_content`, whichever post the content is for, and its script
	 *   fills the first placeholder on the page. The feed's first entry,
	 *   usually the pinned one, would show the host post's related posts, and
	 *   the post's own placeholder would stay empty.
	 * - Broadstreet adds its ads above, below and between the paragraphs on a
	 *   single post, and the sponsor's ad on a sponsored post or page, so each
	 *   entry would get a post's worth, whatever the feed's ad settings say.
	 *   The same callback fills in the macros of ad code pasted into an entry,
	 *   so the plugin's callback that does only that takes its place.
	 * - Newspack Campaigns adds the page's inline prompts to one
	 *   `the_content`, and then stops. Where the feed renders before the
	 *   post's content, as in a block theme's template, the first entry would
	 *   use up that turn, and the post would get no inline prompts.
	 * - Newspack's Collections adds the notice that a post is part of a
	 *   collection the same way, so the first entry would show the post's.
	 *
	 * The callbacks are found on the hook, so the feed only reads what the
	 * plugins hooked and never constructs them itself. They go back in the
	 * order they were in, which Campaigns needs: it skips content that
	 * Collections has already changed.
	 *
	 * @return callable Puts the held-back callbacks back.
	 */
	private static function hold_back_page_additions(): callable {
		global $wp_filter;

		$held_back = [];
		$stand_ins = [];

		foreach ( $wp_filter['the_content']->callbacks ?? [] as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];

				if ( ! is_array( $function ) ) {
					continue;
				}

				$is_broadstreet = $function[0] instanceof \Broadstreet_Core && 'addAdsContent' === $function[1] && is_singular();

				if (
					$is_broadstreet
					|| ( $function[0] instanceof \Jetpack_RelatedPosts && 'filter_add_target_to_dom' === $function[1] )
					|| ( $function[0] instanceof \Newspack_Popups_Inserter && 'insert_popups_in_content' === $function[1] )
					|| [ 'Newspack\Collections\Content_Inserter', 'maybe_insert_collection_indicators' ] === $function
				) {
					$held_back[] = [ $function, $priority, $callback['accepted_args'] ];
				}

				if ( $is_broadstreet && is_callable( [ $function[0], 'addRSSMacros' ] ) ) {
					$stand_ins[] = [ [ $function[0], 'addRSSMacros' ], $priority ];
				}
			}
		}

		foreach ( $held_back as [ $function, $priority ] ) {
			remove_filter( 'the_content', $function, $priority );
		}

		foreach ( $stand_ins as [ $function, $priority ] ) {
			add_filter( 'the_content', $function, $priority );
		}

		return static function () use ( $held_back, $stand_ins ) {
			foreach ( $stand_ins as [ $function, $priority ] ) {
				remove_filter( 'the_content', $function, $priority );
			}

			foreach ( $held_back as [ $function, $priority, $accepted_args ] ) {
				add_filter( 'the_content', $function, $priority, $accepted_args );
			}
		};
	}

	/**
	 * Whether an entry is being rendered, so the entry-only filters apply.
	 *
	 * @return bool
	 */
	public static function is_rendering_entry(): bool {
		return self::$entry_render_depth > 0;
	}

	/**
	 * Whether an entry or the coverage-level blocks are being rendered, so
	 * the filters shaping the layout's blocks apply.
	 *
	 * @return bool
	 */
	private static function is_rendering_template_blocks(): bool {
		return self::$entry_render_depth > 0 || self::$coverage_render_depth > 0;
	}

	/**
	 * Whether the entry rendering now is shown as unpinned, whatever its
	 * pinned state.
	 *
	 * @return bool
	 */
	public static function is_ignoring_pinning(): bool {
		return self::$ignoring_pinning;
	}

	/**
	 * The URL the all-updates paragraph links to now, or an empty
	 * string outside the coverage-level blocks.
	 *
	 * @return string
	 */
	public static function get_all_updates_url(): string {
		return self::$all_updates_url;
	}

	/**
	 * The block's own text for the all-updates link now, or an empty
	 * string to keep the layout's text.
	 *
	 * @return string
	 */
	public static function get_all_updates_link_text(): string {
		return self::$all_updates_link_text;
	}

	/**
	 * Whether a URL is the page being requested: same host as the site and
	 * the same path, ignoring the trailing slash, the case of percent-encoded
	 * octets and the fragment. The URL's query arguments must all be present
	 * in the request with the same values; the request may carry more.
	 *
	 * @param string $url URL to compare.
	 * @return bool
	 */
	public static function is_coverage_page( string $url ): bool {
		$target = wp_parse_url( $url );
		$home   = wp_parse_url( home_url() );

		if ( empty( $target['host'] ) || strtolower( $target['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return false;
		}

		$request_uri  = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) );
		$request_path = untrailingslashit( rawurldecode( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) ) );
		$target_path  = untrailingslashit( rawurldecode( (string) ( $target['path'] ?? '' ) ) );

		if ( $request_path !== $target_path ) {
			return false;
		}

		if ( empty( $target['query'] ) ) {
			return true;
		}

		wp_parse_str( $target['query'], $target_args );
		wp_parse_str( (string) wp_parse_url( $request_uri, PHP_URL_QUERY ), $request_args );

		foreach ( $target_args as $name => $value ) {
			if ( ! isset( $request_args[ $name ] ) || $request_args[ $name ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * How many entries a capped feed shows, as an entries request states it:
	 * the page's own count, which keeps a Lite page, or one with an empty
	 * key, capped without a stored config. 0 when the request states no positive count.
	 *
	 * @param array $params Request parameters.
	 * @return int
	 */
	private static function requested_latest_count( array $params ): int {
		$latest = (int) ( $params['latest'] ?? 0 );

		if ( $latest < 1 ) {
			return 0;
		}

		return self::latest_count(
			[
				'latestOnly'  => true,
				'latestCount' => $latest,
			]
		);
	}

	/**
	 * How many entries a capped feed shows, from the block's attributes or
	 * its stored config: at least one, or 0 when the feed is not capped.
	 *
	 * @param array $settings Block attributes or stored block config.
	 * @return int
	 */
	public static function latest_count( array $settings ): int {
		if ( empty( $settings['latestOnly'] ) ) {
			return 0;
		}

		return min( max( 1, (int) ( $settings['latestCount'] ?? 5 ) ), self::PER_PAGE_MAX );
	}

	/**
	 * Whether the feed checks for new entries only when the reader asks: its
	 * layout holds a Check for Updates block among its coverage-level blocks.
	 * A capped feed always checks on its own, and an ended one not at all.
	 *
	 * @param array  $attributes   Block attributes.
	 * @param array  $layout_parts The layout's parts (see layout_parts()).
	 * @param string $status       Coverage status.
	 * @return bool
	 */
	private static function checks_on_request( array $attributes, array $layout_parts, string $status ): bool {
		if ( self::latest_count( $attributes ) || Taxonomy::STATUS_ARCHIVED === $status ) {
			return false;
		}

		return self::holds_block(
			array_merge( $layout_parts['header'], $layout_parts['footer'] ),
			static fn( array $block ): bool => Check_Updates_Block::BLOCK_NAME === ( $block['blockName'] ?? '' )
		);
	}

	/**
	 * How the feed loads entries older than its first page: 'scroll' as the
	 * reader nears the end, 'button' when the reader asks, or 'none'. A
	 * capped feed loads none.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	private static function older_entries( array $attributes ): string {
		if ( self::latest_count( $attributes ) ) {
			return 'none';
		}

		$older_entries = $attributes['olderEntries'] ?? 'scroll';

		return in_array( $older_entries, [ 'button', 'none' ], true ) ? $older_entries : 'scroll';
	}

	/**
	 * A spacing value as CSS: a preset such as `var:preset|spacing|20`
	 * becomes its custom property, as core writes it; anything else is kept.
	 *
	 * @param string $value Spacing value.
	 * @return string
	 */
	private static function spacing_css_value( string $value ): string {
		if ( ! str_starts_with( $value, 'var:preset|spacing|' ) ) {
			return $value;
		}

		return 'var(--wp--preset--spacing--' . _wp_to_kebab_case( substr( $value, strlen( 'var:preset|spacing|' ) ) ) . ')';
	}

	/**
	 * Whether the block shows the built-in Split layout: its pattern is the
	 * Split one and still published, as an unpublished one renders Bulletin.
	 *
	 * @param array $attributes Block attributes.
	 * @return bool
	 */
	private static function is_split_layout( array $attributes ): bool {
		$layout_id = (int) ( $attributes['layoutId'] ?? 0 );

		return $layout_id > 0
			&& 'publish' === get_post_status( $layout_id )
			&& 'split' === get_post_meta( $layout_id, Layout::SLUG_META_KEY, true );
	}

	/**
	 * A Block spacing value as the declarations setting the space between the
	 * coverage's items, and between a grid's columns when they have their own
	 * value, or an empty string when neither is set or valid. Each axis is
	 * read on its own, so a column gap set without a row gap still applies.
	 *
	 * @param mixed $block_gap Block spacing value, a string or an array with `top` and `left` values.
	 * @return string
	 */
	private static function feed_gap_declaration( $block_gap ): string {
		$sanitized = wp_sanitize_block_gap_value( $block_gap );
		$values    = [
			self::FEED_GAP_PROPERTY        => self::gap_css_value( is_array( $sanitized ) ? ( $sanitized['top'] ?? null ) : $sanitized ),
			self::FEED_COLUMN_GAP_PROPERTY => is_array( $sanitized ) ? self::gap_css_value( $sanitized['left'] ?? null ) : '',
		];
		$declarations = [];

		foreach ( array_filter( $values ) as $property => $value ) {
			$declarations[] = $property . ':' . $value;
		}

		return implode( ';', $declarations );
	}

	/**
	 * One axis of a sanitized Block spacing value as CSS, or an empty string
	 * when it's unset.
	 *
	 * @param mixed $gap The axis's value.
	 * @return string
	 */
	public static function gap_css_value( $gap ): string {
		$gap = is_string( $gap ) ? trim( explode( ';', $gap )[0] ) : '';

		if ( '' === $gap ) {
			return '';
		}

		// The property is used in calc(), where a unitless 0 isn't a length.
		return '0' === $gap ? '0px' : self::spacing_css_value( $gap );
	}

	/**
	 * The layout's Feed group: the group holding everything the coverage
	 * shows, whose Block spacing sets the space between its items.
	 *
	 * @param WP_Block $block The Rolling Coverage block instance.
	 * @return array|null Parsed Feed group, or null for a layout without one.
	 */
	private static function feed_group( WP_Block $block ): ?array {
		$path = self::feed_path( $block->parsed_block['innerBlocks'] ?? [] );

		return $path ? end( $path ) : null;
	}

	/**
	 * The groups leading to the layout's Feed group, from the outermost
	 * wrapper group down to the Feed itself, which may sit at the layout's top
	 * level or inside plain groups.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[] Parsed groups, the Feed last, or an empty list for a layout without one.
	 */
	private static function feed_path( array $blocks ): array {
		foreach ( $blocks as $inner_block ) {
			if ( ! is_array( $inner_block ) || 'core/group' !== ( $inner_block['blockName'] ?? '' ) ) {
				continue;
			}

			if ( in_array( self::FEED_CLASS, explode( ' ', (string) ( $inner_block['attrs']['className'] ?? '' ) ), true ) ) {
				return [ $inner_block ];
			}

			$path = self::feed_path( $inner_block['innerBlocks'] ?? [] );

			if ( $path ) {
				return array_merge( [ $inner_block ], $path );
			}
		}

		return [];
	}

	/**
	 * The layout's items: the blocks inside its Feed group, or for a layout
	 * without one, its top-level blocks.
	 *
	 * @param WP_Block $block The Rolling Coverage block instance.
	 * @return array[] Parsed blocks.
	 */
	private static function layout_items( WP_Block $block ): array {
		$feed = self::feed_group( $block );

		return $feed ? ( $feed['innerBlocks'] ?? [] ) : ( $block->parsed_block['innerBlocks'] ?? [] );
	}

	/**
	 * The layout's items split by where they render: the coverage-level
	 * items before the first per-entry item render above the entries, the
	 * per-entry items make the entry template, and the coverage-level items
	 * after it render below the entries.
	 *
	 * @param WP_Block $block The Rolling Coverage block instance.
	 * @return array{header: array[], template: array[], footer: array[]} Parsed blocks.
	 */
	private static function layout_parts( WP_Block $block ): array {
		$parts = [
			'header'   => [],
			'template' => [],
			'footer'   => [],
		];

		foreach ( self::layout_items( $block ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( ! Entry_Bindings::is_coverage_item( $item ) ) {
				$parts['template'][] = $item;
			} else {
				$parts[ $parts['template'] ? 'footer' : 'header' ][] = $item;
			}
		}

		return $parts;
	}

	/**
	 * Wraps the coverage's items in the Feed group, rendered by core so its
	 * classes and styles apply, then in each group wrapping the Feed, or in a
	 * plain container for a layout without one.
	 *
	 * @param WP_Block $block The Rolling Coverage block instance.
	 * @param string   $items The items' HTML.
	 * @return string
	 */
	private static function render_feed( WP_Block $block, string $items ): string {
		$path    = self::feed_path( $block->parsed_block['innerBlocks'] ?? [] );
		$feed    = array_pop( $path );
		$content = array_values( array_filter( $feed['innerContent'] ?? [], 'is_string' ) );

		if ( count( $content ) < 2 ) {
			return '<div class="' . esc_attr( self::FEED_CLASS ) . '">' . $items . '</div>';
		}

		$shell = $feed;

		$shell['innerBlocks']  = [];
		$shell['innerHTML']    = $content[0] . end( $content );
		$shell['innerContent'] = [ $content[0], self::FEED_ITEMS_PLACEHOLDER, end( $content ) ];

		$html = self::render_around( $shell, $items );

		if ( null === $html ) {
			return '<div class="' . esc_attr( self::FEED_CLASS ) . '">' . $items . '</div>';
		}

		$html  = self::with_grid_feed_gap( $html, $feed );
		$child = $feed;

		foreach ( array_reverse( $path ) as $wrapper ) {
			$index = array_search( $child, $wrapper['innerBlocks'], true );
			$shell = $wrapper;
			$slot  = -1;

			foreach ( $shell['innerContent'] as $position => $chunk ) {
				if ( null === $chunk && ++$slot === $index ) {
					$shell['innerContent'][ $position ] = self::FEED_ITEMS_PLACEHOLDER;
					break;
				}
			}

			array_splice( $shell['innerBlocks'], $index, 1 );

			$wrapped = self::render_around( $shell, $html );
			$html    = $wrapped ?? $html;
			$child   = $wrapper;
		}

		return $html;
	}

	/**
	 * Lays a grid Feed out with its own Block spacing on a theme without
	 * block spacing support, where core leaves the gap at its 0.5em fallback
	 * and works any responsive column widths out from that. The Feed gets
	 * the grid styles core would give it with that support, its tablet and
	 * mobile overrides included, which a single rule would otherwise
	 * outrank. The class depends only on the layout and the spacing.
	 *
	 * @param string $html Rendered Feed group.
	 * @param array  $feed Parsed Feed group.
	 * @return string
	 */
	private static function with_grid_feed_gap( string $html, array $feed ): string {
		$layout = (array) ( $feed['attrs']['layout'] ?? [] );
		$style  = (array) ( $feed['attrs']['style'] ?? [] );
		$gap    = wp_sanitize_block_gap_value( $style['spacing']['blockGap'] ?? null );

		if ( 'grid' !== ( $layout['type'] ?? '' ) || null === $gap || '' === $gap || null !== wp_get_global_settings( [ 'spacing', 'blockGap' ] ) ) {
			return $html;
		}

		$media_queries = WP_Theme_JSON::get_viewport_media_queries( wp_get_global_settings( [ 'viewport' ] ) );
		$class         = self::MARKUP_PREFIX . '-feed-layout-' . substr( md5( (string) wp_json_encode( [ $layout, $gap, array_intersect_key( $style, $media_queries ) ] ) ), 0, 8 );
		$selector      = '.' . self::FEED_CLASS . '.' . $class;
		$processor     = new WP_HTML_Tag_Processor( $html );

		if ( ! $processor->next_tag() ) {
			return $html;
		}

		wp_get_layout_style( $selector, $layout, true, $gap );

		foreach ( $media_queries as $breakpoint => $media_query ) {
			$viewport         = is_array( $style[ $breakpoint ] ?? null ) ? $style[ $breakpoint ] : [];
			$viewport_layout  = wp_get_layout_container_values( $viewport['layout'] ?? null );
			$has_viewport_gap = isset( $viewport['spacing']['blockGap'] );

			if ( ! $viewport_layout && ! $has_viewport_gap ) {
				continue;
			}

			wp_get_layout_style(
				$selector,
				$layout,
				true,
				$has_viewport_gap ? wp_sanitize_block_gap_value( $viewport['spacing']['blockGap'] ) : $gap,
				false,
				'0.5em',
				null,
				[
					'rules_group'            => $media_query,
					'viewport_overrides'     => $viewport_layout,
					'has_block_gap_override' => $has_viewport_gap,
				]
			);
		}

		$processor->add_class( $class );

		return $processor->get_updated_html();
	}

	/**
	 * Renders a block whose content holds the Feed's items placeholder, with
	 * the given HTML in its place.
	 *
	 * @param array  $block Parsed block.
	 * @param string $html  HTML for the placeholder.
	 * @return string|null The block's HTML, or null when rendering dropped the placeholder.
	 */
	private static function render_around( array $block, string $html ): ?string {
		$rendered = render_block( $block );

		if ( false === strpos( $rendered, self::FEED_ITEMS_PLACEHOLDER ) ) {
			return null;
		}

		return str_replace( self::FEED_ITEMS_PLACEHOLDER, $html, $rendered );
	}

	/**
	 * Drops fixed dates from an entry template's post date blocks so each
	 * entry shows its own date.
	 *
	 * Templates saved before the post date carried its `core/post-data`
	 * binding have the time they were saved stored as a custom date, which
	 * core would show on every entry. Only the template is touched, so a
	 * custom date written in an entry's own content stays.
	 *
	 * @param array[] $blocks Parsed template blocks.
	 * @return array[]
	 */
	public static function drop_fixed_template_dates( array $blocks ): array {
		foreach ( $blocks as $index => $block ) {
			if (
				'core/post-date' === ( $block['blockName'] ?? '' ) &&
				isset( $block['attrs']['datetime'] ) &&
				! isset( $block['attrs']['metadata']['bindings']['datetime'] )
			) {
				unset( $blocks[ $index ]['attrs']['datetime'] );
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::drop_fixed_template_dates( $block['innerBlocks'] );
			}
		}

		return $blocks;
	}

	/**
	 * Writes an entry's flex group and columns block spacing (e.g. the date
	 * and title stack) onto the block on the Newspack Theme.
	 *
	 * Core only outputs block spacing for themes that support it through
	 * theme.json; the classic Newspack Theme doesn't, so core falls back to
	 * its 0.5em default and ignores the value set in the editor. Themes that
	 * support block spacing, like the Newspack Block Theme, are left to core.
	 *
	 * Columns are flex by default, so they count without a layout attribute. A
	 * columns gap that only sets the horizontal value is written as a column
	 * gap.
	 *
	 * Parameters stay untyped because this runs for every group and columns
	 * block on the site, after other plugins' filters that may hand on unexpected types.
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function apply_entry_block_gap( $block_content, $block, $instance ) {
		if (
			! is_string( $block_content ) ||
			! is_array( $block ) ||
			'flex' !== ( $block['attrs']['layout']['type'] ?? ( 'core/columns' === ( $block['blockName'] ?? '' ) ? 'flex' : '' ) ) ||
			! self::is_rendering_template_blocks() ||
			'newspack-theme' !== get_template() ||
			null !== wp_get_global_settings( [ 'spacing', 'blockGap' ] )
		) {
			return $block_content;
		}

		$gap = wp_sanitize_block_gap_value( $block['attrs']['style']['spacing']['blockGap'] ?? null );
		$gap = is_array( $gap ) ? [ $gap['top'] ?? null, $gap['left'] ?? null ] : [ $gap ];
		$gap = array_map(
			fn( $value ) => is_scalar( $value ) && '' !== (string) $value ? self::spacing_css_value( (string) $value ) : null,
			$gap
		);

		if ( ! array_filter( $gap, 'is_string' ) ) {
			return $block_content;
		}

		$properties = 2 === count( $gap ) && null === $gap[0] ? [ 'column-gap' => $gap[1] ] : [ 'gap' => implode( ' ', array_filter( $gap, 'is_string' ) ) ];

		$declaration = ( new \WP_Style_Engine_CSS_Declarations( $properties ) )->get_declarations_string();
		$group       = new WP_HTML_Tag_Processor( $block_content );

		if ( $declaration && $group->next_tag() ) {
			$style = trim( (string) $group->get_attribute( 'style' ), " \t\n\r;" );
			$group->set_attribute( 'style', ( $style ? $style . ';' : '' ) . $declaration );
		}

		return $group->get_updated_html();
	}

	/**
	 * Drops an entry's Buttons block when none of its buttons render, e.g.
	 * "Read more" before the breakout post is published, so the empty row
	 * doesn't add the entry's block spacing twice.
	 *
	 * The parameter stays untyped because this runs for every Buttons block on
	 * the site, after other plugins' filters that may hand on unexpected types.
	 *
	 * @param string $block_content Rendered block.
	 * @return string
	 */
	public static function drop_empty_entry_buttons( $block_content ) {
		if ( ! is_string( $block_content ) || ! self::is_rendering_template_blocks() ) {
			return $block_content;
		}

		$buttons = new WP_HTML_Tag_Processor( $block_content );

		while ( $buttons->next_tag() ) {
			if ( $buttons->has_class( 'wp-block-button' ) ) {
				return $block_content;
			}
		}

		return '';
	}

	/**
	 * Drops the `entry-content` class core adds to an entry's post content.
	 * Entries render inside the host page's own `.entry-content`, so themes'
	 * rules for top-level page content would space the entry's paragraphs as
	 * if they were the page's.
	 *
	 * Parameters stay untyped because this runs for every post content block on
	 * the site, after other plugins' filters that may hand on unexpected types.
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function drop_entry_content_class( $block_content, $block, $instance ) {
		if (
			! is_string( $block_content ) ||
			! $instance instanceof WP_Block ||
			! self::$entry_render_depth
		) {
			return $block_content;
		}

		$content = new WP_HTML_Tag_Processor( $block_content );

		if ( $content->next_tag() ) {
			$content->remove_class( 'entry-content' );
		}

		return $content->get_updated_html();
	}

	/**
	 * Marks an entry's absolute date, any format but the relative one, the
	 * site's default included, so Newspack's site-wide relative dates leave it
	 * alone: converted text would never update as entries arrive. Runs before
	 * that conversion, which is at priority 10. Dates of other posts rendered
	 * inside an entry, such as a Query Loop in its content, keep the site's
	 * behavior.
	 *
	 * Parameters stay untyped, as in mark_relative_entry_date().
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function mark_absolute_entry_date( $block_content, $block, $instance ) {
		$format = $block['attrs']['format'] ?? '';

		if (
			! is_string( $block_content ) ||
			! $instance instanceof WP_Block ||
			'human-diff' === $format ||
			! self::$entry_render_depth ||
			Post_Type::CPT_SLUG !== ( $instance->context['postType'] ?? '' )
		) {
			return $block_content;
		}

		$date = new WP_HTML_Tag_Processor( $block_content );

		if ( $date->next_tag() ) {
			$date->set_attribute( 'data-newspack-absolute-date', '' );
		}

		return $date->get_updated_html();
	}

	/**
	 * Marks an entry's relative date ("5 mins ago") so the front-end script
	 * keeps it current; the text is only true when the page is rendered.
	 *
	 * Parameters stay untyped because this runs for every post date block on
	 * the site, after other plugins' filters that may hand on unexpected types.
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function mark_relative_entry_date( $block_content, $block, $instance ) {
		if (
			! is_string( $block_content ) ||
			! $instance instanceof WP_Block ||
			'human-diff' !== ( $block['attrs']['format'] ?? '' ) ||
			! self::$entry_render_depth
		) {
			return $block_content;
		}

		$time = new WP_HTML_Tag_Processor( $block_content );

		if ( $time->next_tag( 'time' ) ) {
			$time->set_attribute( 'data-rc-relative', '' );
		}

		return $time->get_updated_html();
	}

	/**
	 * Marks an entry's earlier-day date with the site's day the entry was
	 * published on, and hides it when that day is today, so only entries from
	 * earlier days show their date. The view script checks again as the page
	 * stays open, since a cached page can outlive the day it was made on. A
	 * syndication feed always shows it, as nothing checks it there and the
	 * feed is read on later days.
	 *
	 * Parameters stay untyped, as in mark_relative_entry_date().
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function mark_earlier_day_entry_date( $block_content, $block, $instance ) {
		if (
			! is_string( $block_content ) ||
			! $instance instanceof WP_Block ||
			! self::$entry_render_depth ||
			! in_array( self::EARLIER_DAY_DATE_CLASS, preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) ), true )
		) {
			return $block_content;
		}

		$date = new WP_HTML_Tag_Processor( $block_content );

		if ( ! $date->next_tag() ) {
			return $block_content;
		}

		$date->set_bookmark( 'wrapper' );

		$timestamp = $date->next_tag( 'time' ) ? strtotime( (string) $date->get_attribute( 'datetime' ) ) : false;

		if ( false === $timestamp ) {
			return $block_content;
		}

		$date->seek( 'wrapper' );
		$date->release_bookmark( 'wrapper' );
		$date->set_attribute( self::ENTRY_DAY_ATTRIBUTE, self::site_day( $timestamp ) );

		if ( ! is_feed() && self::is_site_today( $timestamp ) ) {
			$date->set_attribute( 'hidden', true );
		}

		return $date->get_updated_html();
	}

	/**
	 * The site's day a moment falls on, `Y-m-d` in the site's timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function site_day( int $timestamp ): string {
		return (string) wp_date( 'Y-m-d', $timestamp );
	}

	/**
	 * Whether a moment falls on the site's current day, in the site's
	 * timezone, the one entry times are shown in.
	 *
	 * @param int      $timestamp Unix timestamp.
	 * @param int|null $now       The current time, for tests; now by default.
	 * @return bool
	 */
	public static function is_site_today( int $timestamp, ?int $now = null ): bool {
		return self::site_day( $timestamp ) === self::site_day( $now ?? time() );
	}

	/**
	 * Hides an entry's avatar and author name while the Slack bot is its
	 * author, unless the block is Newspack's and the entry has an
	 * alternative byline for it to show: a custom byline, or a co-author
	 * other than the bot. Core's blocks only know the post author, so they
	 * always go. The rule keys on the author, so an entry an editor
	 * reassigns to a reporter shows that reporter. render_entry() already
	 * drops them from the template; this catches any that reach the entry
	 * another way, such as blocks in its own content.
	 *
	 * @param string   $block_content Rendered block.
	 * @param array    $block         Parsed block.
	 * @param WP_Block $instance      Block instance.
	 * @return string
	 */
	public static function hide_slack_bot_byline( $block_content, $block, $instance ) {
		if ( ! self::is_rendering_entry() || ! $instance instanceof WP_Block ) {
			return $block_content;
		}

		$post_id    = (int) ( $instance->context['postId'] ?? 0 );
		$block_name = $block['blockName'] ?? '';
		$supports_alternative_authors = in_array( $block_name, [ 'newspack/avatar', 'newspack/byline' ], true );
		if ( ! self::should_hide_bot_byline( $post_id, $supports_alternative_authors ) ) {
			return $block_content;
		}

		return '';
	}

	/**
	 * Whether a post has an active custom byline.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function has_custom_byline( int $post_id ): bool {
		return class_exists( '\\Newspack\\Bylines' )
			&& \Newspack\Bylines::is_enabled()
			&& (bool) \Newspack\Bylines::get_post_byline_html( false, false, $post_id );
	}

	/**
	 * Whether Co-Authors Plus supplies an author other than the Slack bot.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function has_alternative_coauthor( int $post_id ): bool {
		if ( ! function_exists( 'get_coauthors' ) ) {
			return false;
		}

		foreach ( (array) get_coauthors( $post_id ) as $coauthor ) {
			if ( ! Slack_Config::is_bot_user( $coauthor ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Takes the Slack bot out of an entry's Co-Authors Plus authors while the
	 * entry renders, when anyone else is credited, so the Newspack author
	 * blocks name and picture only the people who wrote it.
	 *
	 * @param mixed $coauthors Co-authors.
	 * @param int   $post_id   Post ID.
	 * @return mixed
	 */
	public static function drop_slack_bot_coauthor( $coauthors, $post_id = 0 ) {
		if ( ! is_array( $coauthors ) || ! self::is_rendering_entry() || Post_Type::CPT_SLUG !== get_post_type( (int) $post_id ) ) {
			return $coauthors;
		}

		return Slack_Config::without_bot_user( $coauthors );
	}

	/**
	 * Whether a post has an alternative attribution the Newspack blocks can show.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function has_alternative_byline( int $post_id ): bool {
		if ( ! isset( self::$alternative_bylines[ $post_id ] ) ) {
			self::$alternative_bylines[ $post_id ] = self::has_custom_byline( $post_id ) || self::has_alternative_coauthor( $post_id );
		}

		return self::$alternative_bylines[ $post_id ];
	}

	/**
	 * Whether the Slack bot's default author line should be hidden.
	 *
	 * @param int  $post_id                      Post ID.
	 * @param bool $supports_alternative_authors Whether the block can show an alternative author.
	 * @return bool
	 */
	private static function should_hide_bot_byline( int $post_id, bool $supports_alternative_authors = false ): bool {
		return self::is_bot_authored( $post_id )
			&& ( ! $supports_alternative_authors || ! self::has_alternative_byline( $post_id ) );
	}

	/**
	 * Whether the Slack bot is a post's author.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_bot_authored( int $post_id ): bool {
		$author = $post_id > 0 ? get_userdata( (int) get_post_field( 'post_author', $post_id ) ) : false;

		return Slack_Config::is_bot_user( $author );
	}

	/**
	 * Turns the site's Avatar Display on while one of the layout's core
	 * Avatar blocks renders in an entry (see with_layout_avatars_marked()),
	 * so the block's Author avatar setting decides whether entries show their
	 * author's picture. A site can keep avatars off everywhere else, such as
	 * in comments, and still show them in its coverage. Blocks in an entry's
	 * own content, an Avatar block included, still follow Avatar Display.
	 * Newspack's Avatar block never reads the setting, so needs no help.
	 *
	 * @param mixed $pre The value to return instead of the stored option, or false for the stored one.
	 * @return mixed
	 */
	public static function show_entry_avatars( $pre ) {
		if ( ! self::is_rendering_entry() || empty( WP_Block_Supports::$block_to_render['attrs'][ self::LAYOUT_AVATAR_ATTR ] ) ) {
			return $pre;
		}

		return '1';
	}

	/**
	 * Writes an entry avatar's block size onto its image as inline width and
	 * height. Core only sets them as attributes, which classic themes'
	 * global avatar sizing overrides. When get_avatar() gives nothing, as for
	 * an Avatar block in an entry's content while Avatar Display is off, core
	 * still prints an empty wrapper, around an empty link for a linked block,
	 * which is dropped so it leaves no gap and no link without a name; an
	 * avatar with no image otherwise, such as initials from an avatar filter,
	 * is left as it is.
	 *
	 * @param string $block_content Rendered block.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function size_entry_avatar( $block_content, $block ) {
		if ( ! is_string( $block_content ) || '' === $block_content || ! self::is_rendering_entry() ) {
			return $block_content;
		}

		$size = absint( $block['attrs']['size'] ?? 0 );

		if ( ! $size ) {
			$size = 96;
		}

		$html = new WP_HTML_Tag_Processor( $block_content );

		if ( ! $html->next_tag( 'img' ) ) {
			return preg_match( '#^<div\b[^>]*>\s*(?:<a\b[^>]*\bclass="wp-block-avatar__link"[^>]*>\s*</a>\s*)?</div>$#', trim( $block_content ) ) ? '' : $block_content;
		}

		$style = trim( (string) $html->get_attribute( 'style' ), " \t\n\r;" );
		$html->set_attribute( 'style', ( $style ? $style . ';' : '' ) . sprintf( 'width:%1$dpx;height:%1$dpx;', $size ) );

		return $html->get_updated_html();
	}

	/**
	 * Updates the coverage's last-modified term meta and change marker when
	 * an entry's status changes to or from 'publish', and on saves while
	 * already published.
	 *
	 * Runs after Post_Type records publish and takedown times: a poll that
	 * reads the new marker before them holds the change back.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Entry post object.
	 */
	public static function update_coverage_last_modified( string $new_status, string $old_status, WP_Post $post ): void {
		if ( Post_Type::CPT_SLUG !== $post->post_type ) {
			return;
		}

		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		$term_ids = wp_get_post_terms( $post->ID, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] );

		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return;
		}

		$modified = $post->post_modified_gmt;

		foreach ( $term_ids as $term_id ) {
			update_term_meta( (int) $term_id, self::LAST_MODIFIED_META_KEY, $modified );
			Poll_Cursor::mark_changed( (int) $term_id );
		}
	}

	/**
	 * Registers the block type.
	 */
	public static function register_block() {
		register_block_type(
			NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'dist/blocks/rolling-coverage',
			self::block_type_args()
		);
	}

	/**
	 * The block type's server-side settings.
	 *
	 * @return array
	 */
	public static function block_type_args(): array {
		return [
			'render_callback'   => [ __CLASS__, 'render_block' ],
			// The layout is rendered per entry by render_block(), never as the block's own content.
			'skip_inner_blocks' => true,
		];
	}

	/**
	 * Localizes the block editor script with config data.
	 *
	 * Runs on enqueue_block_editor_assets (after init) so that
	 * AI_Service::is_available() sees a fully initialized AI client.
	 */
	public static function localize_block_config() {
		if ( ! wp_should_load_block_editor_scripts_and_styles() ) {
			return;
		}

		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		if ( ! $block_type instanceof WP_Block_Type ) {
			return;
		}

		foreach ( $block_type->editor_script_handles as $handle ) {
			wp_localize_script(
				$handle,
				'newspackRollingCoverageBlock',
				[
					'coveragesRestBase'           => esc_url_raw( rest_url( 'wp/v2/' . Taxonomy::REST_BASE ) ),
					'statusMetaKey'               => Taxonomy::STATUS_META_KEY,
					'adsDisabledMetaKey'          => Taxonomy::ADS_DISABLED_META_KEY,
					'entriesPreviewRestBase'      => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages' ) ),
					'aiEndpoint'                  => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages' ) ),
					'aiAvailable'                 => AI_Service::is_available(),
					'aiSettingsUrl'               => AI_Settings::can_manage_settings() ? esc_url_raw( Admin::get_settings_url( 'ai' ) ) : '',
					'newspackAdsAvailable'        => Ads::is_available(),
					'newspackAdsPlacementIsReady' => Ads::is_placement_ready(),
					'newspackAdsPlacementsUrl'    => esc_url_raw( Ads::get_placements_url() ),
					'canonicalUrlMetaKey'         => Taxonomy::CANONICAL_URL_META_KEY,
					'onesignalConfigured'         => Push_Notifications::is_onesignal_configured(),
					'minPollInterval'             => self::get_min_poll_interval(),
					'statusLabels'                => Status_Labels::get_all(),
					'layoutIds'                   => array_combine(
						Layout::BUILT_IN_SLUGS,
						array_map( [ Layout::class, 'get_layout_id' ], Layout::BUILT_IN_SLUGS )
					),
					'layoutsRestBase'             => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/layouts' ) ),
					'adminUrl'                    => esc_url_raw( admin_url() ),
					'isBlockTheme'                => wp_is_block_theme(),
					'newspackAuthorBlocks'        => self::uses_newspack_author_blocks(),
					'canEditThemeOptions'         => current_user_can( 'edit_theme_options' ),
					'canManageCoverages'          => current_user_can( 'manage_categories' ),
					'layoutCategoryId'            => Layout::get_pattern_category_id(),
					'entryPostType'               => Post_Type::CPT_SLUG,
					'entryPlural'                 => Entry_Name::word( 2 ),
					'breakoutLabel'               => Breakout_Label::get(),
					'sampleAvatarUrls'            => [
						'mq' => esc_url_raw( NEWSPACK_ROLLING_COVERAGE_URL . 'assets/sample-avatars/mq.svg' ),
						'hb' => esc_url_raw( NEWSPACK_ROLLING_COVERAGE_URL . 'assets/sample-avatars/hb.svg' ),
						'wc' => esc_url_raw( NEWSPACK_ROLLING_COVERAGE_URL . 'assets/sample-avatars/wc.svg' ),
					],
					'sampleImageUrls'             => [
						'entry'    => esc_url_raw( NEWSPACK_ROLLING_COVERAGE_URL . 'assets/sample-images/corner.webp' ),
						'breakout' => esc_url_raw( NEWSPACK_ROLLING_COVERAGE_URL . 'assets/sample-images/stadium.webp' ),
					],
				]
			);
		}
	}

	/**
	 * Keeps the post blocks used by the block's templates registered in the
	 * editor when the Newspack Theme is active.
	 *
	 * The theme unregisters most post blocks in the editor, which leaves the
	 * entry template unable to render. Its script reads the list from the
	 * `updateAllowedBlocks` global, so localizing that global once more, after
	 * the theme has localized it, hands the script a list that leaves these
	 * blocks out. Every other block the theme removes stays removed.
	 */
	public static function keep_template_post_blocks() {
		if ( ! function_exists( 'newspack_fse_blocks_to_remove' ) || ! wp_script_is( self::THEME_BLOCK_REMOVAL_SCRIPT, 'enqueued' ) ) {
			return;
		}

		$blocks_to_remove = array_diff(
			explode( ',', newspack_fse_blocks_to_remove()['removeblocks'] ?? '' ),
			self::TEMPLATE_POST_BLOCKS
		);

		wp_localize_script(
			self::THEME_BLOCK_REMOVAL_SCRIPT,
			'updateAllowedBlocks',
			[ 'removeblocks' => implode( ',', $blocks_to_remove ) ]
		);
	}

	/**
	 * Localizes the block's view script with config data.
	 *
	 * Runs on wp_enqueue_scripts so the config reaches the frontend, where
	 * the view script actually runs.
	 */
	public static function localize_frontend_config() {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		if ( ! $block_type instanceof WP_Block_Type ) {
			return;
		}

		// Reader events reach analytics only once the site opts in, and
		// never for the site's own staff. The flag is named apart from the
		// `readerTrackingEnabled` that versions up to 0.3.0 printed, which
		// pages cached before the update still carry and the view script no
		// longer reads, so those pages send nothing.
		$can_edit_posts             = current_user_can( 'edit_posts' );
		$should_track_reader_events = ! $can_edit_posts && Reader_Analytics::is_enabled();

		foreach ( $block_type->view_script_handles as $handle ) {
			wp_localize_script(
				$handle,
				'newspackRollingCoverageFrontend',
				[
					'readerAnalyticsEnabled' => $should_track_reader_events,
					'siteKitGa4Enabled'      => $should_track_reader_events && self::is_site_kit_ga4_tracking_ready(),
					// The view script requests entries past the caches for these users.
					'canEditPosts'           => $can_edit_posts,
					// For the site's current day, which shows or hides entries' earlier-day dates.
					'timezone'               => [
						'string' => (string) get_option( 'timezone_string' ),
						'offset' => (float) get_option( 'gmt_offset' ),
					],
				]
			);
		}
	}

	/**
	 * Checks whether Site Kit's GA4 module is ready to receive frontend events.
	 *
	 * @return bool Whether GA4 tracking via Site Kit is ready for this request.
	 */
	private static function is_site_kit_ga4_tracking_ready(): bool {
		if ( ! class_exists( Analytics_4::class ) || ! class_exists( Site_Kit_Analytics_4_Settings::class ) ) {
			return false;
		}

		$settings = get_option( Site_Kit_Analytics_4_Settings::OPTION, [] );

		if ( ! is_array( $settings ) ) {
			return false;
		}

		return ! empty( $settings['useSnippet'] ) && ! empty( $settings['measurementID'] );
	}

	/**
	 * SSR render callback for the block.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content    Saved inner content.
	 * @param WP_Block $block      Block instance, carrying the saved
	 *                              per-entry template in its parsed_block.
	 * @return string Rendered HTML.
	 */
	public static function render_block( $attributes, $content, WP_Block $block ) {
		// Lite Site caches a page by its path for every reader, so a lite
		// page gets the feed a signed-out reader gets, as its polls and load
		// more do. Otherwise blocks that render by reader, in the layout or in
		// an entry, would serve whoever filled the cache's view to everyone.
		$reader_id = get_current_user_id();

		if ( $reader_id && Lite_Feed::is_lite_render() ) {
			wp_set_current_user( 0 );

			try {
				return self::render_block( $attributes, $content, $block );
			} finally {
				wp_set_current_user( $reader_id );
			}
		}

		if ( ! empty( $block->parsed_block['innerBlocks'] ) ) {
			$block->parsed_block['innerBlocks'] = self::with_site_author_blocks( $block->parsed_block['innerBlocks'] );
		}

		// Capture the host page's post ID before any entry rendering
		// swaps the global $post. Used by the share-link block to build
		// share URLs pointing back to this page. Save the previous
		// value so nested rolling-coverage renders restore it on exit.
		$previous_post_id   = self::$host_post_id;
		self::$host_post_id = (int) get_the_ID();

		// Preload so polled entries' blocks are styled and work even if none appeared on initial render. Those include the photos Slack messages add, and Follow, Status, Marquee, Update Timer and Scoreboard blocks placed in an entry or in a feed nested in one.
		foreach ( [ 'core/buttons', 'core/button', 'core/separator', 'core/icon', 'core/image', 'core/gallery', Coverage_Status_Block::BLOCK_NAME, Update_Timer_Block::BLOCK_NAME, Scoreboard_Block::BLOCK_NAME, Coverage_Follow_Block::BLOCK_NAME, Coverage_Marquee_Block::BLOCK_NAME ] as $entry_block_name ) {
			$entry_block_type = WP_Block_Type_Registry::get_instance()->get_registered( $entry_block_name );

			foreach ( $entry_block_type ? $entry_block_type->style_handles : [] as $style_handle ) {
				wp_enqueue_style( $style_handle );
			}
		}

		if ( self::uses_newspack_author_blocks() ) {
			call_user_func( self::$newspack_byline_update );
		}

		self::enqueue_template_block_styles( ! empty( $block->parsed_block['innerBlocks'] ) ? $block->parsed_block['innerBlocks'] : self::default_entry_template() );

		$scripted_block_names = [ 'newspack-rolling-coverage/share', Coverage_Status_Block::BLOCK_NAME, Update_Timer_Block::BLOCK_NAME ];

		// Follow renders nothing until OneSignal is set up.
		if ( Push_Notifications::is_onesignal_configured() ) {
			$scripted_block_names[] = Coverage_Follow_Block::BLOCK_NAME;
		}

		foreach ( $scripted_block_names as $scripted_block_name ) {
			$scripted_block_type = WP_Block_Type_Registry::get_instance()->get_registered( $scripted_block_name );

			foreach ( $scripted_block_type ? $scripted_block_type->view_script_handles : [] as $script_handle ) {
				wp_enqueue_script( $script_handle );
			}
		}

		$coverage_id     = (int) ( $attributes['coverageId'] ?? 0 );
		$latest_count    = self::latest_count( $attributes );
		$is_capped       = $latest_count > 0;
		$previous_capped = self::$is_capped_feed;

		self::$is_capped_feed = $is_capped;

		// Capped feeds sit in site-wide placements, where readers must never see the notices meant for editors.
		$hides_when_gone = ! empty( $attributes['hideWhenEnded'] ) || $is_capped;

		if ( ! $coverage_id || ! term_exists( $coverage_id, Taxonomy::TAXONOMY_SLUG ) ) {
			self::$host_post_id   = $previous_post_id;
			self::$is_capped_feed = $previous_capped;

			return $hides_when_gone ? '' : sprintf(
				'<p %s>%s</p>',
				get_block_wrapper_attributes(),
				esc_html__( 'Select a liveblog to display its entries.', 'newspack-rolling-coverage' )
			);
		}

		$entries_per_page = $is_capped ? $latest_count : min( max( 1, (int) ( $attributes['entriesPerPage'] ?? 20 ) ), self::PER_PAGE_MAX );
		$poll_interval    = max( 1, (int) ( $attributes['pollInterval'] ?? 30 ) );
		$ads_interval     = max( 1, (int) ( $attributes['adsInterval'] ?? 4 ) );
		$status           = get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true );
		$status           = $status ? $status : 'active';

		if ( ! empty( $attributes['hideWhenEnded'] ) && Taxonomy::STATUS_ARCHIVED === $status ) {
			self::$host_post_id   = $previous_post_id;
			self::$is_capped_feed = $previous_capped;

			return '';
		}

		$ads_enabled_attr = ! empty( $attributes['enableAds'] );

		// Feed readers run no ad code to fill a slot, and apps that read the feed place their own.
		$ads_enabled = ! $is_capped && ! is_feed() && $ads_enabled_attr && ! self::is_coverage_ads_disabled( $coverage_id );

		// A trashed coverage is effectively invisible on the frontend.
		if ( 'trash' === $status ) {
			self::$host_post_id   = $previous_post_id;
			self::$is_capped_feed = $previous_capped;

			return $hides_when_gone ? '' : sprintf(
				'<p %s>%s</p>',
				get_block_wrapper_attributes(),
				esc_html__( 'This liveblog is no longer available.', 'newspack-rolling-coverage' )
			);
		}

		// On a Lite Site page the feed renders its entries as text and polls
		// with the same view script, without ads or a Follow button. It opens
		// at the newest entries: Lite Site caches a page by its path alone, so
		// one reader's shared entry would be served to everyone.
		$is_lite = Lite_Feed::is_lite_render();

		if ( $is_lite ) {
			Lite_Feed::add_feed();

			$ads_enabled = false;
		}

		$change_marker = Poll_Cursor::get_marker( $coverage_id );

		// Read before the entries, like the marker: a change that lands in
		// between then reaches the page by poll rather than passing for seen.
		$newest_change = self::newest_change( $coverage_id );

		$query_args = array_merge(
			self::coverage_entries_args( $coverage_id ),
			[
				'orderby'        => self::FEED_ORDER,
				'posts_per_page' => $is_capped ? $entries_per_page : $entries_per_page + 1,
			]
		);

		if ( $is_capped ) {
			$query_args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;
		}

		$query = new WP_Query( $query_args );

		$feed         = self::feed_group( $block );
		$feed_layout  = (array) ( $feed['attrs']['layout'] ?? [] );
		$template     = self::with_layout_avatars_marked( self::with_author_settings( self::get_entry_template( $block ), $attributes ) );
		$layout_parts = self::layout_parts( $block );
		$summary_card = $is_capped ? null : self::summary_card( array_merge( $layout_parts['header'], $layout_parts['footer'] ) );
		$template_key = self::persist_block_config( $coverage_id, $template, $ads_enabled_attr, $ads_interval, $latest_count, $feed_layout, $summary_card );
		$unplaced     = 'grid' === ( $feed_layout['type'] ?? '' ) ? self::without_grid_placements( $template ) : $template;
		$column_rules = $is_capped ? [] : self::column_rules( $template, $feed_layout );

		self::store_entry_layout_styles( $template );
		self::store_grid_placement_styles( $template, $feed_layout );

		$posts        = array_slice( $query->posts, 0, $entries_per_page );
		$has_more     = count( $query->posts ) > $entries_per_page;
		$linked_entry = ( $is_lite || $is_capped ) ? null : self::get_linked_entry( $coverage_id );
		$shared_entry = self::get_shared_entry( $linked_entry, $posts );

		if ( $shared_entry ) {
			$page = self::query_unpinned_entries(
				array_merge(
					self::coverage_entries_args( $coverage_id ),
					[
						'date_query' => [
							[
								'column'    => 'post_date_gmt',
								'before'    => self::gmt_date_bound( self::post_date_gmt( $shared_entry ) ),
								'inclusive' => true,
							],
						],
						'orderby'    => self::FEED_ORDER,
					]
				),
				$entries_per_page
			);

			$posts    = array_merge( self::query_pinned_entries( $coverage_id ), $page['posts'] );
			$has_more = $page['has_more'];
		}

		self::prime_author_caches( $posts, $template, $is_lite );

		$older_entries = $template ? self::older_entries( $attributes ) : 'none';

		// The view script keeps an entry that lists below the page's bound off
		// the page, as this render does, so only a page that leaves entries
		// out sends one, whether or not it can load them.
		$leaves_out = $has_more;

		if ( 'none' === $older_entries ) {
			$has_more = false;
		}

		$before = '';

		if ( $posts ) {
			$last_entry = $posts[ count( $posts ) - 1 ];

			// A page ending on a pinned entry shows only pinned entries, which
			// list above newer unpinned ones, so no entry's date marks where its
			// load more starts.
			$before = ! $is_capped && Post_Type::is_pinned( $last_entry->ID ) ? self::load_more_top_bound() : self::load_more_bound( $last_entry );
		}

		// Taken before the entries render, so it holds what the page's query
		// found: an entry published while the page renders reaches it by poll.
		// A feed opened at a shared entry takes its cursor after them instead
		// (coverage_cursor()).
		if ( ! $shared_entry ) {
			$cursor = Poll_Cursor::for_entries( $posts, $change_marker, $newest_change );

			// A full page leaves out the entries the feed lists below its bound,
			// which its polls must not report as new, up to the page of held
			// entries a poll makes room for.
			if ( '' !== $before && count( $query->posts ) >= ( $is_capped ? $entries_per_page : $entries_per_page + 1 ) ) {
				$cursor = $cursor->holding( self::listed_below( $coverage_id, $cursor->modified, $before, self::PER_PAGE_MAX - count( $cursor->ids ) ) );
			}
		}

		$entries_html            = '';
		$entry_index             = 0;
		$shows_pinned            = false;
		$shows_regular           = false;
		$shows_full_story        = false;
		$shows_pinned_full_story = false;
		$lead_pinned_id          = 0;
		$follows_lead            = false;
		$stack                   = $is_capped || $is_lite ? null : self::pinned_stack( $template );
		$stack_html              = '';
		$column_headed           = false;

		if ( $template ) {
			self::prime_breakout_posts( $posts );
		}

		foreach ( $template ? $posts : [] as $entry ) {
			$entry_index++;
			$is_pinned               = ! $is_capped && Post_Type::is_pinned( $entry->ID );
			$is_full_story           = self::is_full_story( $entry, $template, $is_pinned );
			$in_stack                = $stack && $is_pinned;
			$shows_pinned            = $shows_pinned || ( $is_pinned && ! $is_full_story );
			$shows_regular           = $shows_regular || ( ! $is_pinned && ! $is_full_story );
			$shows_full_story        = $shows_full_story || ( $is_full_story && ! $in_stack );
			$shows_pinned_full_story = $shows_pinned_full_story || ( $is_full_story && $in_stack );

			if ( $is_pinned && ! $is_full_story && ! $lead_pinned_id ) {
				$lead_pinned_id = $entry->ID;
			}

			if ( $stack ) {
				$follows_lead  = $column_rules && ! $in_stack && '' !== $stack_html && ! $column_headed;
				$column_headed = $column_headed || ! $in_stack;
			}

			$entry_html = $is_lite
				? Lite_Feed::render_entry( $entry, 'initial', $is_capped )
				: self::render_entry( $entry, $template, 'initial', is_last: ! $has_more && count( $posts ) === $entry_index, is_linked: $linked_entry && $linked_entry->ID === $entry->ID, is_capped: $is_capped, feed_layout: $feed_layout, coverage_id: $coverage_id, lead_pinned_id: $lead_pinned_id, column_rule: $follows_lead ? $column_rules['top'] : [] );

			if ( $in_stack ) {
				$stack_html .= $entry_html;
			} else {
				$entries_html .= $entry_html;
			}

			$follows_lead = $column_rules && $entry->ID === $lead_pinned_id;

			// Positions count every entry, as load more's do, but the Pinned group holds no ad.
			if ( $ads_enabled && ! $in_stack && Ads::is_capped_ad_position( $entry_index, $ads_interval ) ) {
				$entries_html .= self::place_beside_entries( Ads::render_placement()['html'], $template, $feed_layout );
			}
		}

		wp_reset_postdata();

		if ( $shared_entry ) {
			$cursor = self::coverage_cursor( $coverage_id, $change_marker );
		}

		if ( $posts && ! $shows_pinned && ! $is_capped ) {
			self::store_template_layout_styles( self::pinned_cards( $unplaced ) );
		}

		if ( $posts && ! $shows_regular ) {
			self::store_template_layout_styles( array_filter( $unplaced, static fn( $block ) => is_array( $block ) && self::is_regular_entry( $block ) ) );
		}

		if ( $posts && ! $shows_full_story ) {
			self::store_template_layout_styles( array_filter( $unplaced, static fn( $block ) => is_array( $block ) && self::is_breakout_entry( $block ) ) );
		}

		if ( $posts && $stack && ! $shows_pinned_full_story ) {
			self::store_template_layout_styles( array_filter( self::pinned_stack_groups( $unplaced ), [ __CLASS__, 'is_breakout_entry' ] ) );
		}

		$title_rows = self::title_rows( $unplaced );

		if ( $title_rows ) {
			self::store_template_layout_styles( $title_rows );
			self::store_template_layout_styles( self::with_centered_title_rows( $title_rows ) );
		}

		if ( empty( $posts ) && $template ) {
			self::store_template_layout_styles( $unplaced );

			$entries_html = sprintf(
				'<p class="%s-entries__empty">%s</p>',
				self::MARKUP_PREFIX,
				esc_html( self::no_entries_text() )
			);
		}

		if ( $stack ) {
			$entries_html = self::render_pinned_stack( $stack, $feed_layout, $stack_html ) . $entries_html;
		}

		$checks_on_request = self::checks_on_request( $attributes, $layout_parts, $status );
		$holds_load_more   = self::holds_block(
			array_merge( $layout_parts['header'], $layout_parts['footer'] ),
			static fn( array $block ): bool => Load_More_Block::BLOCK_NAME === ( $block['blockName'] ?? '' )
		);
		$wrapper_data = [
			'data-coverage-id'      => $coverage_id,
			'data-poll-interval'    => $poll_interval,
			'data-entries-per-page' => $entries_per_page,
			'data-cursor'           => (string) $cursor,
			'data-before'           => $leaves_out ? $before : '',
			'data-has-more'         => $has_more ? '1' : '0',
			'data-status'           => $status,
			'data-template-key'     => $template_key,
			'data-host-post-id'     => (int) self::$host_post_id,
			'data-rest-url'         => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' . $coverage_id . '/entries' ) ),
			'style'                 => self::feed_gap_declaration( $feed['attrs']['style']['spacing']['blockGap'] ?? null ),
		];

		if ( $shared_entry ) {
			$wrapper_data['data-view'] = 'entry';
		}

		if ( $column_rules ) {
			$wrapper_data['data-column-rule'] = $column_rules['column'];
			$wrapper_data['data-entry-rule']  = $column_rules['entry'];

			if ( '' !== $column_rules['breakout'] ) {
				$wrapper_data['data-breakout-rule'] = $column_rules['breakout'];
			}
		}

		if ( self::is_on_host_page() ) {
			$wrapper_data['data-on-host-page'] = '1';
			$wrapper_data['data-host-key']     = self::host_key( self::$host_post_id );
		}

		if ( $is_capped ) {
			$wrapper_data['data-latest'] = $latest_count;
		}

		if ( ! $template ) {
			$wrapper_data['data-entries'] = 'none';
		}

		if ( ! empty( $attributes['hideWhenEnded'] ) ) {
			$wrapper_data['data-hide-when-ended'] = 'true';
		} elseif ( Taxonomy::STATUS_ARCHIVED !== $status ) {
			$wrapper_data = array_merge( $wrapper_data, self::ended_notice_data( $attributes, $coverage_id ) );
		}

		if ( $checks_on_request ) {
			$wrapper_data['data-new-entries'] = 'button';
		}

		$entry_name = Entry_Name::for_script();

		if ( '' !== $entry_name ) {
			$wrapper_data['data-entry-name'] = $entry_name;
		}

		if ( $is_lite ) {
			// Polls from a lite page ask for text-only entries. The host ID only
			// feeds share links, which lite entries don't carry, and a lite
			// request's global post isn't the host.
			$wrapper_data['data-lite'] = '1';
			unset( $wrapper_data['data-host-post-id'], $wrapper_data['data-on-host-page'], $wrapper_data['data-host-key'] );
		}

		// Polls carry the minimum too; the page has it so a first poll that fails still waits.
		$min_poll_interval = self::get_min_poll_interval();

		if ( $min_poll_interval ) {
			$wrapper_data['data-min-poll-interval'] = $min_poll_interval;
		}

		// Every reader of the page polls the same URL, so the edge can answer right after a change.
		if ( self::is_shared_polling() ) {
			$wrapper_data['data-poll'] = 'shared';
		}

		// Ads need their page's own setup, so the view script never swaps such a feed in place.
		if ( $ads_enabled && Ads::is_placement_enabled() ) {
			$wrapper_data['data-ads'] = '1';
		}

		// Split sets its pinned entry beside the others, which needs the wide width wherever the block sits.
		if ( empty( $attributes['align'] ) && self::is_split_layout( $attributes ) ) {
			$wrapper_data['class'] = 'alignwide';
		}

		$wrapper_attributes = get_block_wrapper_attributes( $wrapper_data );
		$all_updates_url    = $is_capped && false !== ( $attributes['allUpdatesLink'] ?? true ) && self::holds_block( array_merge( $layout_parts['header'], $layout_parts['footer'] ), [ Entry_Bindings::class, 'is_all_updates_paragraph' ] )
			? Taxonomy::get_coverage_page_url( $coverage_id )
			: '';

		if ( self::is_coverage_page( $all_updates_url ) ) {
			$all_updates_url = '';
		}

		// Only a shared layout takes it: a detached one's link is edited in place.
		$all_updates_link_text = (int) ( $attributes['layoutId'] ?? 0 ) > 0 && is_string( $attributes['allUpdatesLinkText'] ?? null )
			? trim( $attributes['allUpdatesLinkText'] )
			: '';

		try {
			$items_html = sprintf(
				'%5$s%3$s%8$s%4$s<div class="%1$s-entries">%2$s</div>%9$s%7$s%6$s',
				self::MARKUP_PREFIX,
				$entries_html,
				self::render_coverage_blocks( $layout_parts['header'], $coverage_id, $status, $all_updates_url, $feed_layout, $checks_on_request, $all_updates_link_text, 'button' === $older_entries, $template, ! $is_capped ),
				$is_capped ? '' : self::render_new_entries_control( (bool) $shared_entry, $shared_entry ? self::count_newer_entries( $coverage_id, $shared_entry ) : 0 ),
				Taxonomy::STATUS_ARCHIVED === $status ? self::render_archived_notice( $attributes, $coverage_id ) : '',
				'scroll' === $older_entries ? sprintf( '<div class="%s-sentinel" aria-hidden="true"></div>', self::MARKUP_PREFIX ) : '',
				self::render_coverage_blocks( $layout_parts['footer'], $coverage_id, $status, $all_updates_url, $feed_layout, $checks_on_request, $all_updates_link_text, 'button' === $older_entries, $template, ! $is_capped ),
				// A capped feed can sit on every page, where announcing each new entry would be noise.
				$is_capped ? '' : sprintf( '<div class="%s-status" role="status" aria-live="polite"></div>', self::MARKUP_PREFIX ),
				'button' === $older_entries && ! $holds_load_more ? self::with_load_more_inset( self::place_beside_entries( self::render_load_more_button(), $template, $feed_layout ), $template ) : ''
			);

			return sprintf(
				'<div %s>%s</div>',
				$wrapper_attributes,
				$is_lite ? $items_html : self::render_feed( $block, $items_html )
			);
		} finally {
			self::$host_post_id   = $previous_post_id;
			self::$is_capped_feed = $previous_capped;
		}
	}

	/**
	 * The entry the page's link names: a published entry of this coverage.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return WP_Post|null The linked entry, or null when the link names none.
	 */
	private static function get_linked_entry( int $coverage_id ): ?WP_Post {
		$slug = get_query_var( Social_Sharing::ENTRY_QUERY_VAR );

		if ( ! is_string( $slug ) || '' === trim( $slug ) ) {
			return null;
		}

		$entry = Social_Sharing::resolve_entry_by_slug( $slug );

		if ( ! $entry instanceof WP_Post || ! has_term( $coverage_id, Taxonomy::TAXONOMY_SLUG, $entry ) ) {
			return null;
		}

		return $entry;
	}

	/**
	 * The linked entry, when the feed has to open at it: an unpinned entry
	 * that the normal first page does not show.
	 *
	 * @param WP_Post|null $linked_entry The entry the page's link names, from get_linked_entry().
	 * @param WP_Post[]    $first_page   Entries of the normal first page.
	 * @return WP_Post|null The shared entry, or null to keep the normal view.
	 */
	private static function get_shared_entry( ?WP_Post $linked_entry, array $first_page ): ?WP_Post {
		if ( ! $linked_entry || Post_Type::is_pinned( $linked_entry->ID ) ) {
			return null;
		}

		foreach ( $first_page as $post ) {
			if ( $post->ID === $linked_entry->ID ) {
				return null;
			}
		}

		return $linked_entry;
	}

	/**
	 * Query arguments shared by every query for a coverage's published entries.
	 *
	 * The coverage's marker is one of them, and marker_where() writes it into
	 * the SQL, so a cached result is kept per marker: by WordPress, which
	 * keys a query's result on its query vars, and by caches that key it on
	 * the SQL. A request reads what invalidates those results earlier than
	 * the marker: WordPress keeps the last-changed times from the request's
	 * first post query, which plugins often run while WordPress loads, and
	 * the Advanced Post Cache reads its cache generation as it loads. An
	 * entry published in between would otherwise reach the request as a new
	 * marker over the entries cached before the entry: the page adopts the
	 * marker, takes every later reply as unchanged, and misses the entry
	 * until the coverage changes again. Keyed on the marker, the entries are
	 * never older than the marker they go out with.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return array WP_Query arguments.
	 */
	private static function coverage_entries_args( int $coverage_id ): array {
		return [
			'post_type'                   => Post_Type::CPT_SLUG,
			'post_status'                 => 'publish',
			'tax_query'                   => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[
					'taxonomy' => Taxonomy::TAXONOMY_SLUG,
					'field'    => 'term_id',
					'terms'    => $coverage_id,
				],
			],
			'no_found_rows'               => true,
			'ignore_sticky_posts'         => true,
			Poll_Cursor::MARKER_QUERY_VAR => Poll_Cursor::get_marker( $coverage_id ),
		];
	}

	/**
	 * A coverage's latest published entries, newest first, pinned ones in
	 * their place by date, as a capped feed lists them.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @param int $count       How many entries to return.
	 * @return WP_Post[]
	 */
	public static function latest_entries( int $coverage_id, int $count ): array {
		return ( new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'orderby'                     => self::FEED_ORDER,
					'posts_per_page'              => $count,
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		) )->posts;
	}

	/**
	 * A GMT datetime as a date query bound. WP_Date_Query reads a datetime
	 * string in the site timezone, which moves a GMT value that falls in the
	 * timezone's skipped daylight-saving hour; the array form is used as is.
	 *
	 * @param string $gmt GMT datetime, `Y-m-d H:i:s`.
	 * @return array|string Date query bound, or the input when it is not a valid full datetime.
	 */
	private static function gmt_date_bound( string $gmt ): array|string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $gmt, $parts ) ) {
			return $gmt;
		}

		if ( ! wp_checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1], $gmt ) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) {
			return $gmt;
		}

		return [
			'year'   => (int) $parts[1],
			'month'  => (int) $parts[2],
			'day'    => (int) $parts[3],
			'hour'   => (int) $parts[4],
			'minute' => (int) $parts[5],
			'second' => (int) $parts[6],
		];
	}

	/**
	 * A coverage's published pinned entries, in the order the live feed
	 * shows them.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return WP_Post[]
	 */
	private static function query_pinned_entries( int $coverage_id ): array {
		$pinned_ids = Post_Type::get_pinned_ids();

		if ( empty( $pinned_ids ) ) {
			return [];
		}

		$query = new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'post__in'       => $pinned_ids,
					'orderby'        => self::FEED_ORDER,
					'posts_per_page' => count( $pinned_ids ),
				]
			)
		);

		return $query->posts;
	}

	/**
	 * Runs a date-ordered entries query and leaves pinned entries out of its
	 * result. Pinned entries sit at the top of the feed, so a page that
	 * continues below them leaves them out.
	 *
	 * @param array $args     WP_Query arguments, without posts_per_page.
	 * @param int   $per_page How many entries to return.
	 * @return array {
	 *     @type WP_Post[] $posts    Up to $per_page unpinned entries.
	 *     @type bool      $has_more Whether older unpinned entries remain.
	 * }
	 */
	private static function query_unpinned_entries( array $args, int $per_page ): array {
		$pinned_ids = Post_Type::get_pinned_ids();
		$limit      = $per_page + count( $pinned_ids ) + 1;

		$args['posts_per_page']                = $limit;
		$args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;

		$query    = new WP_Query( $args );
		$unpinned = array_values(
			array_filter(
				$query->posts,
				static function ( $post ) use ( $pinned_ids ) {
					return ! in_array( $post->ID, $pinned_ids, true );
				}
			)
		);

		return [
			'posts'    => array_slice( $unpinned, 0, $per_page ),
			'has_more' => count( $unpinned ) > $per_page,
		];
	}

	/**
	 * Poll cursor for a whole coverage: the published entries saved in the
	 * second of its most recently modified published entry, up to the
	 * `PER_PAGE_MAX` a poll makes room for. A feed that starts at a shared
	 * entry polls from here, so entries published before the page was
	 * rendered are not reported as new.
	 *
	 * The render reads it after the entries, close to where it counts the
	 * entries newer than the shared one: an entry published between the two
	 * reads is counted on the page and again by the poll, so the reads stay
	 * close together.
	 *
	 * @param int    $coverage_id Coverage term ID.
	 * @param string $marker      The coverage's change marker, read before its entries.
	 * @return Poll_Cursor
	 */
	private static function coverage_cursor( int $coverage_id, string $marker ): Poll_Cursor {
		$newest_change = self::newest_change( $coverage_id );

		if ( '' === $newest_change ) {
			return Poll_Cursor::for_entries( [], $marker );
		}

		$second = self::gmt_date_bound( $newest_change );
		$ids    = ( new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'date_query'                  => [
						[
							'column'    => 'post_modified_gmt',
							'after'     => $second,
							'before'    => $second,
							'inclusive' => true,
						],
					],
					'orderby'                     => 'modified',
					'order'                       => 'DESC',
					// The page of held entries a poll makes room for.
					'posts_per_page'              => self::PER_PAGE_MAX,
					'fields'                      => 'ids',
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		) )->posts;

		return new Poll_Cursor( $newest_change, $ids, $marker );
	}

	/**
	 * When a coverage's published entries last changed.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return string GMT `Y-m-d H:i:s` of the newest save, or '' when it has none.
	 */
	private static function newest_change( int $coverage_id ): string {
		$newest = ( new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'orderby'                     => 'modified',
					'order'                       => 'DESC',
					'posts_per_page'              => 1,
					'update_post_meta_cache'      => false,
					'update_post_term_cache'      => false,
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		) )->posts[0] ?? null;

		return $newest instanceof WP_Post ? $newest->post_modified_gmt : '';
	}

	/**
	 * Up to `$limit` entries saved in a second that load more lists after a
	 * page's bound, nearest first. The page leaves them out by design: load
	 * more brings them in, or the page never shows them. Read it right after
	 * the page's query: an entry published later isn't one the page left out,
	 * and reaches it by poll.
	 *
	 * @param int    $coverage_id Coverage term ID.
	 * @param string $second      GMT `Y-m-d H:i:s` the entries were saved in.
	 * @param string $before      The page's load-more bound.
	 * @param int    $limit       How many to return at most.
	 * @return int[]
	 */
	private static function listed_below( int $coverage_id, string $second, string $before, int $limit ): array {
		if ( $limit < 1 ) {
			return [];
		}

		$saved_in = self::gmt_date_bound( $second );
		$below    = self::load_more_args( $before );

		return ( new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				$below,
				[
					'date_query'                  => array_merge(
						[
							[
								'column'    => 'post_modified_gmt',
								'after'     => $saved_in,
								'before'    => $saved_in,
								'inclusive' => true,
							],
						],
						$below['date_query']
					),
					'posts_per_page'              => $limit,
					'fields'                      => 'ids',
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		) )->posts;
	}

	/**
	 * How many of a coverage's published entries are newer than the shared
	 * entry, up to NEWER_COUNT_CAP. Pinned entries are left out, as the
	 * shared view already shows them.
	 *
	 * @param int     $coverage_id  Coverage term ID.
	 * @param WP_Post $shared_entry The entry the feed opens at.
	 * @return int
	 */
	private static function count_newer_entries( int $coverage_id, WP_Post $shared_entry ): int {
		$pinned_ids = Post_Type::get_pinned_ids();

		$query = new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'date_query'                  => [
						[
							'column'    => 'post_date_gmt',
							'after'     => self::gmt_date_bound( self::post_date_gmt( $shared_entry ) ),
							'inclusive' => false,
						],
					],
					'fields'                      => 'ids',
					'posts_per_page'              => self::NEWER_COUNT_CAP + count( $pinned_ids ),
					'update_post_meta_cache'      => false,
					'update_post_term_cache'      => false,
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		);

		return min( self::NEWER_COUNT_CAP, count( array_diff( array_map( 'intval', $query->posts ), $pinned_ids ) ) );
	}

	/**
	 * The label of the control on a feed opened at a shared entry: the number
	 * of newer entries, exact up to ten and from there the round number it
	 * has passed, e.g. "10+ newer entries" for 11 to 50, in the site's own
	 * name for entries when it sets one. Empty when there are none, as the
	 * control then keeps its own text. The view script builds the same
	 * labels.
	 *
	 * @param int $count How many entries are newer.
	 * @return string
	 */
	public static function newer_entries_label( int $count ): string {
		if ( $count < 1 ) {
			return '';
		}

		if ( $count <= 10 ) {
			$word = Entry_Name::word( $count );

			if ( '' !== $word ) {
				/* translators: 1: number of liveblog entries newer than the one shown, from 1 to 10. 2: the site's own name for entries, singular or plural to match the number, as it reads mid-sentence. */
				return sprintf( _n( '%1$d newer %2$s', '%1$d newer %2$s', $count, 'newspack-rolling-coverage' ), $count, $word );
			}

			/* translators: %d: number of liveblog entries newer than the one shown, from 1 to 10. */
			return sprintf( _n( '%d newer entry', '%d newer entries', $count, 'newspack-rolling-coverage' ), $count );
		}

		$floor = 10;

		if ( $count > 100 ) {
			$floor = 100;
		} elseif ( $count > 50 ) {
			$floor = 50;
		}

		$word = Entry_Name::word( $floor );

		if ( '' !== $word ) {
			/* translators: 1: a round number the count of newer liveblog entries has passed: 10, 50 or 100. 2: the site's own name for entries, plural, as it reads mid-sentence. */
			return sprintf( _n( '%1$d+ newer %2$s', '%1$d+ newer %2$s', $floor, 'newspack-rolling-coverage' ), $floor, $word );
		}

		/* translators: %d: a round number the count of newer liveblog entries has passed: 10, 50 or 100. */
		return sprintf( _n( '%d+ newer entry', '%d+ newer entries', $floor, 'newspack-rolling-coverage' ), $floor );
	}

	/**
	 * The text of a feed with no entries, in the site's own name for entries
	 * when it sets one.
	 *
	 * @return string
	 */
	private static function no_entries_text(): string {
		$word = Entry_Name::word( 0 );

		if ( '' !== $word ) {
			/* translators: %s: the site's own name for liveblog entries, plural, as it reads mid-sentence; its grammatical gender is unknown. */
			return sprintf( __( 'No %s yet.', 'newspack-rolling-coverage' ), $word );
		}

		return __( 'No entries yet.', 'newspack-rolling-coverage' );
	}

	/**
	 * The URL of the live feed. On a front-end page request it is the current
	 * path alone on a lite page, the host post's permalink when that post is
	 * the page being viewed, and otherwise the current URL without the shared
	 * entry. Either current URL is kept on this site. Anywhere else
	 * (wp-admin, admin-ajax, cron, a REST request, a feed, WP-CLI) the
	 * request's URL is not a page's, so it is the host post's permalink, or
	 * the site's home URL when no host post is known.
	 *
	 * @return string
	 */
	public static function live_feed_url(): string {
		// remove_query_arg() reads the request URI unguarded, and the conditional tags need the main query.
		$is_page_request = did_action( 'wp' ) && ! is_admin() && ! empty( $_SERVER['REQUEST_URI'] ) && ! wp_is_serving_rest_request() && ! is_feed();
		$host_url        = self::$host_post_id ? (string) get_permalink( self::$host_post_id ) : '';

		if ( ! $is_page_request ) {
			return $host_url ? $host_url : home_url( '/' );
		}

		// Lite Site caches the page by its path alone, so the link can't carry
		// the query string of whoever filled the cache.
		if ( Lite_Feed::is_lite_render() ) {
			return '/' . ltrim( (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ), '/' );
		}

		if ( $host_url && self::is_on_host_page() ) {
			return $host_url;
		}

		return '/' . ltrim( esc_url_raw( remove_query_arg( Social_Sharing::ENTRY_QUERY_VAR ) ), '/' );
	}

	/**
	 * The control fixed above the feed: a button, styled as the theme styles
	 * buttons, labeled with the site's "Jump to latest" text (see
	 * Latest_Label). It links to the live feed, so it works without the view
	 * script, and its wrapper carries that URL for the script. In the normal
	 * view it is hidden until the view script reveals it when new entries
	 * wait; when the feed opens at a shared entry it shows, reading how many
	 * entries are newer when any are. A feed has none, and neither has a
	 * block inside an entry's content: a control fixed to the viewport
	 * belongs to the page's own feed.
	 *
	 * @param bool $is_shared_view Whether the feed opens at a shared entry.
	 * @param int  $newer_count    How many entries are newer than the shared entry.
	 * @return string Control HTML.
	 */
	private static function render_new_entries_control( bool $is_shared_view, int $newer_count = 0 ): string {
		if ( is_feed() || self::is_rendering_entry() ) {
			return '';
		}

		$own_label = Latest_Label::get();
		$live_url  = self::live_feed_url();
		$control   = new WP_HTML_Tag_Processor( render_block( self::latest_buttons_block( $own_label, $live_url ) ) );

		if ( ! $control->next_tag( [ 'class_name' => 'wp-block-buttons' ] ) ) {
			return '';
		}

		$control->set_attribute( 'data-live-url', esc_url_raw( $live_url ) );

		if ( ! $is_shared_view ) {
			$control->set_attribute( 'hidden', true );

			return $control->get_updated_html();
		}

		$control->set_attribute( 'data-newer-count', (string) $newer_count );

		$label = self::newer_entries_label( $newer_count );

		// The replaced label is kept on the link, for when the view script can no longer count.
		if ( '' !== $label && $control->next_tag( 'a' ) ) {
			$control->set_bookmark( 'link' );

			if ( $control->next_token() && '#text' === $control->get_token_type() && $control->set_modifiable_text( $label ) ) {
				$control->seek( 'link' );
				$control->set_attribute( 'data-label', $own_label );
			}

			$control->release_bookmark( 'link' );
		}

		return $control->get_updated_html();
	}

	/**
	 * The button that loads the next page of older entries, styled as the
	 * theme styles buttons. It renders hidden, for the view script to show
	 * while older entries remain, so a page without the script never shows a
	 * button that does nothing.
	 *
	 * @return string Rendered HTML, or an empty string in a syndication feed.
	 */
	private static function render_load_more_button(): string {
		if ( is_feed() ) {
			return '';
		}

		return sprintf(
			'<div class="%1$s-load-more" hidden><button type="button" class="wp-element-button wp-block-button__link">%2$s</button></div>',
			self::MARKUP_PREFIX,
			/* translators: Button that loads older entries at the end of a liveblog's feed. */
			esc_html__( 'Load more', 'newspack-rolling-coverage' )
		);
	}

	/**
	 * The "Jump to latest" control as a parsed Buttons block holding one
	 * button: a link to the live feed with the theme's Elevation 2 shadow,
	 * marked for the view script, and otherwise styled as the theme styles
	 * buttons.
	 *
	 * @param string $label    The button's text.
	 * @param string $live_url The live feed's URL.
	 * @return array Parsed-block-shaped array.
	 */
	private static function latest_buttons_block( string $label, string $live_url ): array {
		$class       = self::MARKUP_PREFIX . '-new-entries';
		$open        = sprintf( '<div class="%s">', esc_attr( 'wp-block-buttons ' . $class ) );
		$button_html = sprintf(
			'<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="%1$s" style="box-shadow:var(--wp--preset--shadow--elevation-2)" %2$s>%3$s</a></div>',
			esc_url( $live_url ),
			self::LATEST_ATTRIBUTE,
			esc_html( $label )
		);

		return [
			'blockName'    => 'core/buttons',
			'attrs'        => [
				'className' => $class,
				'layout'    => [
					'type'           => 'flex',
					'justifyContent' => 'center',
				],
			],
			'innerBlocks'  => [
				[
					'blockName'    => 'core/button',
					'attrs'        => [
						'style' => [ 'shadow' => 'var:preset|shadow|elevation-2' ],
					],
					'innerBlocks'  => [],
					'innerHTML'    => $button_html,
					'innerContent' => [ $button_html ],
				],
			],
			'innerHTML'    => $open . '</div>',
			'innerContent' => [ $open, null, '</div>' ],
		];
	}

	/**
	 * Enqueues the styles of every block in the layout. Core enqueues them
	 * only for blocks rendered on the page, so without this, a block that no
	 * entry on the page shows, such as the pinned card's, would arrive
	 * unstyled with an entry added by polling.
	 *
	 * @param array[] $blocks Parsed layout blocks.
	 */
	private static function enqueue_template_block_styles( array $blocks ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
				continue;
			}

			$block_type = WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] );

			foreach ( $block_type ? array_merge( $block_type->style_handles, $block_type->view_style_handles ) : [] as $style_handle ) {
				wp_enqueue_style( $style_handle );
			}

			self::enqueue_template_block_styles( $block['innerBlocks'] ?? [] );
		}
	}

	/**
	 * Stores the layout styles, the per-viewport styles and the Block
	 * Visibility styles of the template's blocks, as rendering an entry
	 * would. Core prints them only for blocks rendered on the page, so
	 * without this, entries that reach a coverage that loaded empty would
	 * arrive by polling with no layout, e.g. Share not opposite the title, or
	 * Flash's time showing on phones.
	 *
	 * @param array[] $blocks        Parsed template blocks.
	 * @param array   $parent_layout The parent block's layout, as core passes
	 *                               it to child blocks when rendering.
	 */
	private static function store_template_layout_styles( array $blocks, array $parent_layout = [] ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
				continue;
			}

			if ( $parent_layout ) {
				$block['parentLayout'] = $parent_layout;
			}

			// Dynamic blocks have no saved markup; core needs a tag to store their styles.
			$markup = trim( (string) ( $block['innerHTML'] ?? '' ) );
			wp_render_layout_support_flag( '' !== $markup ? $markup : '<div></div>', $block );
			wp_render_block_states_support( '' !== $markup ? $markup : '<div></div>', $block );
			wp_render_block_visibility_support( '' !== $markup ? $markup : '<div></div>', $block );

			self::store_template_layout_styles( $block['innerBlocks'] ?? [], (array) ( $block['attrs']['layout'] ?? [] ) );
		}
	}

	/**
	 * Stores the layout and position styles of the template's pinned cards,
	 * entry groups and Full Story Entry groups, so entries added by polling
	 * or load more are spaced and positioned even when no entry of their
	 * kind was on the page when it loaded.
	 *
	 * @param array[] $template Parsed template blocks.
	 */
	private static function store_entry_layout_styles( array $template ): void {
		foreach ( self::entry_groups( $template ) as $block ) {
			self::with_entry_layout( self::with_stable_position( $block ) );
		}
	}

	/**
	 * Stores the styles placing the template's pinned card, entry group and
	 * Full Story Entry group in a grid Feed, as placing an entry does (see place_in_grid()), so
	 * entries of a kind that wasn't on the page when it loaded are placed
	 * when they arrive by polling or load more.
	 *
	 * @param array[] $template    Parsed template blocks.
	 * @param array   $feed_layout The Feed group's layout.
	 */
	private static function store_grid_placement_styles( array $template, array $feed_layout ): void {
		if ( 'grid' !== ( $feed_layout['type'] ?? '' ) ) {
			return;
		}

		foreach ( self::template_grid_placements( $template ) as $placement ) {
			if ( $placement ) {
				self::grid_cell_class( $placement, $feed_layout );
			}
		}
	}

	/**
	 * Places an entry in a grid Feed. Each entry renders inside its own
	 * article, and in a grid Feed that article is the grid's cell, so the
	 * placement set on the template's pinned card, entry group and Full Story
	 * Entry group belongs to the article: the group the entry renders hands
	 * its placement over, and the article carries core's class for it, worked out against the
	 * Feed's layout as core would for a child of the Feed.
	 *
	 * A pinned entry takes the pinned card's placement only as the first
	 * pinned entry of the coverage it renders in; later ones take the entry
	 * group's, so they head the entries beside the card rather than stack
	 * below it. An entry placed by the entry group's placement while the
	 * card carries one of its own is marked with BESIDE_PINNED_CLASS, so it
	 * can take the full row while no pinned entry shows. A Full Story entry
	 * takes its group's placement, or the entry group's while its group sets
	 * none. Outside a grid Feed, the template is left as it is.
	 *
	 * @param array[]  $template      Parsed template blocks.
	 * @param array    $feed_layout   The Feed group's layout.
	 * @param bool     $is_pinned     Whether the entry renders as pinned.
	 * @param callable $is_lead       Whether the entry is the first pinned
	 *                                entry of the coverage it renders in,
	 *                                asked only when its placement depends on it.
	 * @param bool     $is_full_story Whether the entry renders through the
	 *                                Full Story Entry group.
	 * @return array{0: array[], 1: string[], 2: bool} The template without the placements, the article's classes, and whether the article takes the pinned card's placement.
	 */
	private static function place_in_grid( array $template, array $feed_layout, bool $is_pinned, callable $is_lead, bool $is_full_story = false ): array {
		if ( 'grid' !== ( $feed_layout['type'] ?? '' ) ) {
			return [ $template, [], false ];
		}

		$placements = self::template_grid_placements( $template );

		if ( ! $placements['card'] && ! $placements['entry'] && ! $placements['breakout'] ) {
			return [ $template, [], false ];
		}

		$leads = $is_pinned && $placements['card'] && ! self::pinned_stack( $template ) && $is_lead();

		return [
			self::without_grid_placements( $template ),
			self::grid_cell_classes( $placements, $feed_layout, $leads, $is_full_story ),
			$leads,
		];
	}

	/**
	 * The classes placing an entry's article in a grid Feed (see
	 * place_in_grid()): the pinned card's placement for the lead pinned
	 * entry, the Full Story Entry group's for a Full Story entry when it sets
	 * one, the entry group's otherwise, marked as beside the card when the
	 * card carries a placement of its own.
	 *
	 * @param array $placements    The template's placements (see template_grid_placements()).
	 * @param array $feed_layout   The Feed group's layout.
	 * @param bool  $is_lead       Whether the article takes the pinned card's placement.
	 * @param bool  $is_full_story Whether the entry renders through the Full Story Entry group.
	 * @return string[]
	 */
	private static function grid_cell_classes( array $placements, array $feed_layout, bool $is_lead, bool $is_full_story = false ): array {
		$placement  = $is_lead ? $placements['card'] : (array) ( $is_full_story && $placements['breakout'] ? $placements['breakout'] : $placements['entry'] );
		$cell_class = $placement ? self::grid_cell_class( $placement, $feed_layout ) : '';
		$classes    = '' !== $cell_class ? [ $cell_class ] : [];

		if ( $placement && ! $is_lead && $placements['card'] ) {
			$classes[] = self::BESIDE_PINNED_CLASS;
		}

		return $classes;
	}

	/**
	 * Places an ad between entries, or a Load more button, in a grid Feed as
	 * an unpinned entry is placed, so it fills the entries' columns rather
	 * than one free cell or the full row beside the pinned entries. Outside a
	 * grid Feed whose groups carry placements, the HTML is left as it is.
	 *
	 * @param string  $html        The ad's or the button's HTML.
	 * @param array[] $template    Parsed template blocks.
	 * @param array   $feed_layout The Feed group's layout.
	 * @return string
	 */
	private static function place_beside_entries( string $html, array $template, array $feed_layout ): string {
		$classes   = 'grid' === ( $feed_layout['type'] ?? '' ) ? self::grid_cell_classes( self::template_grid_placements( $template ), $feed_layout, false ) : [];
		$processor = new WP_HTML_Tag_Processor( $html );

		if ( ! $classes || ! $processor->next_tag() ) {
			return $html;
		}

		foreach ( $classes as $class ) {
			$processor->add_class( $class );
		}

		return $processor->get_updated_html();
	}

	/**
	 * How far in from the entries' columns the Load more button starts, so it
	 * lines up with the entries' text whatever the layout sets: past the
	 * first column of the entry group's first Columns block, the space
	 * between its columns, and the second column's own inline-start border
	 * and padding. Columns that all set percentage widths overflow by their
	 * gaps and shrink in proportion, so the first one ends short of its width.
	 *
	 * Null without a regular entry, a Columns block or a first column width,
	 * or for a value that isn't a plain length.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array{inset: string, stacks: bool}|null The inset as a CSS length, and whether the row stacks on phones.
	 */
	private static function load_more_inset( array $template ): ?array {
		$entry   = current( array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_regular_entry( $block ) ) );
		$row     = $entry ? self::first_block_named( $entry['innerBlocks'] ?? [], 'core/columns' ) : null;
		$columns = array_values( array_filter( (array) ( $row['innerBlocks'] ?? [] ), 'is_array' ) );
		$width   = (string) ( $columns[0]['attrs']['width'] ?? '' );

		if ( '' === $width ) {
			return null;
		}

		$gap    = $row['attrs']['style']['spacing']['blockGap'] ?? null;
		$gap    = (string) ( is_array( $gap ) ? ( $gap['left'] ?? '' ) : $gap );
		$gap    = '' !== $gap ? self::gap_css_value( $gap ) : 'var(--wp--style--block-gap, 2em)';
		$parts  = [ $width, $gap ];
		$shrink = '';
		$widths = array_map( static fn( array $column ): string => (string) ( $column['attrs']['width'] ?? '' ), $columns );

		if ( count( $widths ) > 1 && count( preg_grep( '/^\d+(\.\d+)?%$/', $widths ) ) === count( $widths ) ) {
			$total = array_sum( array_map( 'floatval', $widths ) );

			if ( $total > 0 ) {
				$shrink = ' - max(0px, ' . $total . '% - 100% + ' . ( count( $widths ) - 1 ) . ' * ' . $gap . ') * ' . round( (float) $width / $total, 4 );
			}
		}

		$text_style = (array) ( $columns[1]['attrs']['style'] ?? [] );
		$padding    = (string) ( $text_style['spacing']['padding']['left'] ?? '' );
		$border     = (string) ( $text_style['border']['left']['width'] ?? $text_style['border']['width'] ?? '' );

		foreach ( [ $border, $padding ] as $length ) {
			if ( '' !== $length ) {
				$parts[] = self::gap_css_value( $length );
			}
		}

		$inset = 'calc(' . implode( ' + ', $parts ) . $shrink . ')';

		if ( ! preg_match( '/^[\w\s.%()+*\/,-]+$/', $inset ) || false !== strpos( $inset, '/*' ) ) {
			return null;
		}

		return [
			'inset'  => $inset,
			'stacks' => false !== ( $row['attrs']['isStackedOnMobile'] ?? true ),
		];
	}

	/**
	 * The first block with the given name among parsed blocks, at any depth.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param string  $name   Block name.
	 * @return array|null
	 */
	private static function first_block_named( array $blocks, string $name ): ?array {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( $name === ( $block['blockName'] ?? '' ) ) {
				return $block;
			}

			$found = self::first_block_named( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : [], $name );

			if ( $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * The Load more button starting where the entries' text does (see
	 * load_more_inset() and style.scss): on phones too where the entry row
	 * stays side by side.
	 *
	 * @param string  $html     The button's HTML.
	 * @param array[] $template Parsed template blocks.
	 * @return string
	 */
	private static function with_load_more_inset( string $html, array $template ): string {
		$inset     = self::load_more_inset( $template );
		$processor = new WP_HTML_Tag_Processor( $html );

		if ( ! $inset || ! $processor->next_tag() ) {
			return $html;
		}

		$declarations = [ '--' . self::MARKUP_PREFIX . '-load-more-inset:' . $inset['inset'] ];

		if ( ! $inset['stacks'] ) {
			$declarations[] = '--' . self::MARKUP_PREFIX . '-load-more-inset-narrow:' . $inset['inset'];
		}

		$style = trim( (string) $processor->get_attribute( 'style' ), " \t\n\r;" );
		$processor->set_attribute( 'style', ( '' !== $style ? $style . ';' : '' ) . implode( ';', $declarations ) );

		return $processor->get_updated_html();
	}

	/**
	 * Whether a Load More block's button sits at the inline start, where the
	 * entries' text starts: it's justified left, as it is unless set
	 * otherwise.
	 *
	 * @param array $block Parsed Load More block.
	 * @return bool
	 */
	private static function starts_at_inline_start( array $block ): bool {
		$buttons = self::first_block_named( Button_Block::expand( $block )['innerBlocks'] ?? [], 'core/buttons' );

		return 'left' === ( $buttons['attrs']['layout']['justifyContent'] ?? 'left' );
	}

	/**
	 * The Pinned group around the pinned entries' articles, rendered by core
	 * so its own settings apply, placed in a grid Feed where it says, as
	 * place_in_grid() places an article, and set to stick under a stable
	 * class (see with_stable_position()). It renders even with no pinned
	 * entry to show, so an entry pinned while the page is open has a place
	 * to go; the stylesheet hides it while it's empty.
	 *
	 * @param array  $stack       Parsed Pinned group.
	 * @param array  $feed_layout The Feed group's layout.
	 * @param string $html        The pinned entries' articles.
	 * @return string
	 */
	private static function render_pinned_stack( array $stack, array $feed_layout, string $html ): string {
		$placement = 'grid' === ( $feed_layout['type'] ?? '' ) ? self::grid_placement( $stack ) : [];
		$shell     = self::with_stable_position( self::without_grid_placements( [ $stack ] )[0] );
		$content   = array_values( array_filter( $shell['innerContent'] ?? [], 'is_string' ) );
		$rendered  = null;

		if ( count( $content ) >= 2 ) {
			$shell['innerBlocks']  = [];
			$shell['innerHTML']    = $content[0] . end( $content );
			$shell['innerContent'] = [ $content[0], self::FEED_ITEMS_PLACEHOLDER, end( $content ) ];

			// Counted as coverage blocks, so the classic theme's Block spacing applies.
			++self::$coverage_render_depth;

			try {
				$rendered = self::render_around( $shell, $html );
			} finally {
				--self::$coverage_render_depth;
			}
		}

		$rendered   = $rendered ?? '<div class="' . esc_attr( self::PINNED_STACK_CLASS ) . '">' . $html . '</div>';
		$cell_class = $placement ? self::grid_cell_class( $placement, $feed_layout ) : '';
		$processor  = new WP_HTML_Tag_Processor( $rendered );

		if ( '' === $cell_class || ! $processor->next_tag() ) {
			return $rendered;
		}

		$processor->add_class( $cell_class );

		return $processor->get_updated_html();
	}

	/**
	 * The rules heading a grid Feed's columns: the pinned card's top border,
	 * which the entry heading the entries beside it carries too so the two
	 * line up, and the entry group's own, as CSS declarations for the view
	 * script to move the first onto a new head and give the old one back the
	 * second, or a Full Story entry its Full Story Entry group's own. Empty
	 * unless the Feed places the pinned card beside an entry group and the
	 * card has a top border.
	 *
	 * @param array[] $template    Parsed template blocks.
	 * @param array   $feed_layout The Feed group's layout.
	 * @return array{top?: array, column?: string, entry?: string, breakout?: string}
	 */
	private static function column_rules( array $template, array $feed_layout ): array {
		if ( 'grid' !== ( $feed_layout['type'] ?? '' ) ) {
			return [];
		}

		$placements = self::template_grid_placements( $template );

		if ( ! $placements['card'] || null === $placements['entry'] ) {
			return [];
		}

		$tops = [];

		foreach ( self::entry_groups( $template ) as $block ) {
			$kind = self::is_pinned_card( $block ) ? 'card' : ( self::is_breakout_entry( $block ) ? 'breakout' : 'entry' );

			if ( ! isset( $tops[ $kind ] ) ) {
				$tops[ $kind ] = self::top_border( $block );
			}
		}

		$column = wp_style_engine_get_styles( [ 'border' => [ 'top' => $tops['card'] ?? [] ] ] )['css'] ?? '';

		if ( '' === $column ) {
			return [];
		}

		return [
			'top'      => $tops['card'],
			'column'   => $column,
			'entry'    => wp_style_engine_get_styles( [ 'border' => [ 'top' => $tops['entry'] ?? [] ] ] )['css'] ?? '',
			'breakout' => wp_style_engine_get_styles( [ 'border' => [ 'top' => $tops['breakout'] ?? [] ] ] )['css'] ?? '',
		];
	}

	/**
	 * A group's top border settings: its top side's, or those of all its
	 * sides when they're linked, the color preset among them.
	 *
	 * @param array $group Parsed group.
	 * @return array Top border settings, as a group's style holds them.
	 */
	private static function top_border( array $group ): array {
		$border = $group['attrs']['style']['border'] ?? [];
		$border = is_array( $border ) ? $border : [];
		$top    = is_array( $border['top'] ?? null ) ? $border['top'] : [];
		$preset = $group['attrs']['borderColor'] ?? '';

		if ( ! isset( $border['color'] ) && is_string( $preset ) && '' !== $preset ) {
			$border['color'] = 'var:preset|color|' . $preset;
		}

		foreach ( [ 'color', 'width', 'style' ] as $property ) {
			if ( ! isset( $top[ $property ] ) && is_string( $border[ $property ] ?? null ) && '' !== $border[ $property ] ) {
				$top[ $property ] = $border[ $property ];
			}
		}

		return $top;
	}

	/**
	 * A group with the given top border in place of its own, in its
	 * settings and in the inline styles of its saved markup.
	 *
	 * @param array $group Parsed group.
	 * @param array $top   Top border settings, as a group's style holds them.
	 * @return array
	 */
	private static function with_top_border( array $group, array $top ): array {
		$group['attrs']['style']['border']['top'] = $top;
		$css = wp_style_engine_get_styles( [ 'border' => [ 'top' => $top ] ] )['css'] ?? '';

		return self::map_opening_style(
			$group,
			static fn( array $declarations ) => array_merge(
				array_filter( $declarations, static fn( $declaration ) => ! in_array( self::css_property( $declaration ), [ 'border-top', 'border-top-color', 'border-top-style', 'border-top-width' ], true ) ),
				array_filter( array_map( 'trim', explode( ';', $css ) ) )
			)
		);
	}

	/**
	 * The lowercase property of a CSS declaration.
	 *
	 * @param string $declaration CSS declaration.
	 * @return string
	 */
	private static function css_property( string $declaration ): string {
		return strtolower( trim( explode( ':', $declaration, 2 )[0] ) );
	}

	/**
	 * A block with the inline style of the opening tag of its saved markup
	 * mapped declaration by declaration.
	 *
	 * @param array    $block Parsed block.
	 * @param callable $map   Takes and returns the declarations, as strings.
	 * @return array
	 */
	private static function map_opening_style( array $block, callable $map ): array {
		foreach ( [ 'innerHTML', 'innerContent' ] as $key ) {
			$markup = 'innerHTML' === $key ? ( $block['innerHTML'] ?? null ) : ( $block['innerContent'][0] ?? null );

			if ( ! is_string( $markup ) ) {
				continue;
			}

			$tag = new WP_HTML_Tag_Processor( $markup );

			if ( ! $tag->next_tag() ) {
				continue;
			}

			$style        = $tag->get_attribute( 'style' );
			$declarations = $map( array_values( array_filter( array_map( 'trim', explode( ';', is_string( $style ) ? $style : '' ) ) ) ) );

			if ( $declarations ) {
				$tag->set_attribute( 'style', implode( ';', $declarations ) );
			} elseif ( is_string( $style ) ) {
				$tag->remove_attribute( 'style' );
			}

			if ( 'innerHTML' === $key ) {
				$block['innerHTML'] = $tag->get_updated_html();
			} else {
				$block['innerContent'][0] = $tag->get_updated_html();
			}
		}

		return $block;
	}

	/**
	 * The grid placements of the template's top-level pinned card, or its
	 * Pinned group where it has one, entry group and Full Story Entry group
	 * (see grid_placement()), null for a group the template doesn't hold.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array{card: array|null, entry: array|null, breakout: array|null}
	 */
	private static function template_grid_placements( array $template ): array {
		$placements = [
			'card'     => null,
			'entry'    => null,
			'breakout' => null,
		];

		foreach ( $template as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( null === $placements['card'] && ( self::is_pinned_stack( $block ) || self::is_pinned_card( $block ) ) ) {
				$placements['card'] = self::grid_placement( $block );
			} elseif ( null === $placements['entry'] && self::is_regular_entry( $block ) ) {
				$placements['entry'] = self::grid_placement( $block );
			} elseif ( null === $placements['breakout'] && self::is_breakout_entry( $block ) ) {
				$placements['breakout'] = self::grid_placement( $block );
			}
		}

		return $placements;
	}

	/**
	 * Where a group sets itself in a grid: the column and row it starts at
	 * and spans, on desktop and at each viewport, as a style attribute
	 * holding only those values. Empty when it sets none.
	 *
	 * @param array $group Parsed group.
	 * @return array
	 */
	private static function grid_placement( array $group ): array {
		$style     = is_array( $group['attrs']['style'] ?? null ) ? $group['attrs']['style'] : [];
		$keys      = array_flip( self::GRID_PLACEMENT_KEYS );
		$placement = [];
		$layout    = array_intersect_key( is_array( $style['layout'] ?? null ) ? $style['layout'] : [], $keys );

		if ( $layout ) {
			$placement['layout'] = $layout;
		}

		foreach ( array_keys( WP_Theme_JSON::get_viewport_media_queries( wp_get_global_settings( [ 'viewport' ] ) ) ) as $breakpoint ) {
			$viewport_layout = array_intersect_key( is_array( $style[ $breakpoint ]['layout'] ?? null ) ? $style[ $breakpoint ]['layout'] : [], $keys );

			if ( $viewport_layout ) {
				$placement[ $breakpoint ] = [ 'layout' => $viewport_layout ];
			}
		}

		return $placement;
	}

	/**
	 * The template with its top-level pinned card, entry group and Full Story
	 * Entry group no longer setting where they sit in a grid, so they don't
	 * place themselves inside the article that takes their placement (see
	 * place_in_grid()).
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function without_grid_placements( array $template ): array {
		$keys        = array_flip( self::GRID_PLACEMENT_KEYS );
		$breakpoints = array_keys( WP_Theme_JSON::get_viewport_media_queries( wp_get_global_settings( [ 'viewport' ] ) ) );
		$strip       = static function ( array $styles ) use ( $keys ): array {
			if ( is_array( $styles['layout'] ?? null ) ) {
				$styles['layout'] = array_diff_key( $styles['layout'], $keys );

				if ( ! $styles['layout'] ) {
					unset( $styles['layout'] );
				}
			}

			return $styles;
		};

		foreach ( $template as $index => $block ) {
			if ( ! is_array( $block ) || ! ( self::is_entry_group( $block ) || self::is_pinned_stack( $block ) ) || ! is_array( $block['attrs']['style'] ?? null ) ) {
				continue;
			}

			$style = $strip( $block['attrs']['style'] );

			foreach ( $breakpoints as $breakpoint ) {
				if ( is_array( $style[ $breakpoint ] ?? null ) ) {
					$style[ $breakpoint ] = $strip( $style[ $breakpoint ] );

					if ( ! $style[ $breakpoint ] ) {
						unset( $style[ $breakpoint ] );
					}
				}
			}

			if ( $style ) {
				$template[ $index ]['attrs']['style'] = $style;
			} else {
				unset( $template[ $index ]['attrs']['style'] );
			}
		}

		return $template;
	}

	/**
	 * The child layout class placing an article in a grid Feed as the
	 * placement says, with its styles stored alongside the page's other
	 * block styles. The class depends only on the placement and the Feed's
	 * columns, so every article with the same placement shares it, and with
	 * a fixed column count no container query resets the placement.
	 *
	 * @param array $placement   Style attribute holding the placement (see grid_placement()).
	 * @param array $feed_layout The Feed group's layout.
	 * @return string The class, or an empty string when the placement has no styles.
	 */
	private static function grid_cell_class( array $placement, array $feed_layout ): string {
		$processor = new WP_HTML_Tag_Processor(
			wp_render_layout_support_flag(
				'<div></div>',
				[
					'blockName'    => null,
					'attrs'        => [ 'style' => $placement ],
					'parentLayout' => $feed_layout,
				]
			)
		);

		if ( ! $processor->next_tag() ) {
			return '';
		}

		foreach ( $processor->class_list() as $class ) {
			if ( str_starts_with( $class, 'wp-container-content-' ) ) {
				return $class;
			}
		}

		return '';
	}

	/**
	 * The first pinned entry of a coverage shown as the pinned card, in the
	 * order the live feed shows pinned entries: most recently edited first
	 * (see Post_Type::orderby_pinned_first()). Where the template's Full Story
	 * Entry takes pinned entries (see is_full_story()), pinned entries with
	 * a published breakout post render through it and are skipped. Looked up
	 * once per request for each site, coverage, set of pinned entries and
	 * kind of template, since a poll asks for every pinned entry it renders,
	 * so an edit later in the same request doesn't change it.
	 *
	 * @param int     $coverage_id Coverage term ID.
	 * @param array[] $template    Parsed template blocks.
	 * @return int Entry ID, or 0 when no pinned entry of the coverage shows as the card.
	 */
	private static function first_pinned_entry_id( int $coverage_id, array $template = [] ): int {
		static $found = [];

		$pinned_ids = Post_Type::get_pinned_ids();

		if ( ! $coverage_id || ! $pinned_ids ) {
			return 0;
		}

		$skips_full_stories = self::full_story_takes_pinned( $template );
		$key                = get_current_blog_id() . ':' . $coverage_id . ':' . implode( ',', $pinned_ids ) . ( $skips_full_stories ? ':cards' : '' );

		if ( isset( $found[ $key ] ) ) {
			return $found[ $key ];
		}

		$query = new WP_Query(
			array_merge(
				self::coverage_entries_args( $coverage_id ),
				[
					'post__in'       => $pinned_ids,
					'orderby'        => self::FEED_ORDER,
					'posts_per_page' => $skips_full_stories ? count( $pinned_ids ) : 1,
					'fields'         => 'ids',
				]
			)
		);

		$found[ $key ] = 0;

		foreach ( $query->posts as $entry_id ) {
			if ( ! $skips_full_stories || null === Breakout::get_published_breakout_url( (int) $entry_id ) ) {
				$found[ $key ] = (int) $entry_id;
				break;
			}
		}

		return $found[ $key ];
	}

	/**
	 * A pinned card, entry group or Pinned group set to stick, or to stay fixed, with the
	 * position styles core would give it under a class that depends only on
	 * the position, in place of the class core makes unique to each render.
	 * An entry the poll renders again, such as an edited summary, then keeps
	 * styles the page printed when it loaded rather than a class whose
	 * styles it never got. The styles are scoped to the block, so a theme
	 * rule meant for sticky headers, such as one zeroing their offset,
	 * doesn't take the admin bar offset away. The top offset is added to the
	 * height of the bars the view script finds over the top of the viewport,
	 * or the admin bar's until it measures them. As with core, a position
	 * type the theme doesn't support renders nothing. Core has no
	 * per-viewport position, so this reads one: at a viewport whose own
	 * style sets a position other than sticky or fixed, such as Default
	 * (`''`), the group stays in the flow, as Split's Pinned group does where
	 * it stacks above the entries.
	 *
	 * @param array $group Parsed pinned card, entry group or Pinned group.
	 * @return array
	 */
	private static function with_stable_position( array $group ): array {
		$position = $group['attrs']['style']['position'] ?? null;
		$type     = is_array( $position ) ? ( $position['type'] ?? '' ) : '';
		$content  = $group['innerContent'] ?? [];
		$first    = array_key_first( $content );

		if ( ! in_array( $type, [ 'sticky', 'fixed' ], true ) || null === $first || ! is_string( $content[ $first ] ) ) {
			return $group;
		}

		unset( $group['attrs']['style']['position'] );

		$media_queries = WP_Theme_JSON::get_viewport_media_queries( wp_get_global_settings( [ 'viewport' ] ) );
		$in_flow       = [];

		foreach ( array_keys( $media_queries ) as $breakpoint ) {
			$viewport_position = $group['attrs']['style'][ $breakpoint ]['position'] ?? null;

			if ( ! is_array( $viewport_position ) ) {
				continue;
			}

			unset( $group['attrs']['style'][ $breakpoint ]['position'] );

			if ( ! in_array( $viewport_position['type'] ?? '', [ 'sticky', 'fixed' ], true ) ) {
				$in_flow[] = $breakpoint;
			}
		}

		$opening = new WP_HTML_Tag_Processor( $content[ $first ] );

		if ( true !== wp_get_global_settings( [ 'position', $type ] ) || ! $opening->next_tag() ) {
			return $group;
		}

		$declarations = [];

		foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$value = $position[ $side ] ?? null;

			if ( null === $value ) {
				continue;
			}

			if ( 'top' === $side ) {
				$value = 'calc(' . ( '0' === $value || 0 === $value ? '0px' : $value ) . ' + var(--' . self::MARKUP_PREFIX . '-top-bars, var(--wp-admin--admin-bar--position-offset, 0px)))';
			}

			$declarations[ $side ] = $value;
		}

		$declarations['position'] = $type;
		$declarations['z-index']  = '10';

		$class    = self::MARKUP_PREFIX . '-position-' . substr( md5( (string) wp_json_encode( $in_flow ? [ $declarations, $in_flow ] : $declarations ) ), 0, 8 );
		$selector = '.wp-block-newspack-rolling-coverage-rolling-coverage .' . $class;
		$rules    = [
			[
				'selector'     => $selector,
				'declarations' => $declarations,
			],
		];

		foreach ( $in_flow as $breakpoint ) {
			$rules[] = [
				'selector'     => $selector,
				'declarations' => [
					'position' => 'static',
					'z-index'  => 'auto',
				],
				'rules_group'  => $media_queries[ $breakpoint ],
			];
		}

		wp_style_engine_get_stylesheet_from_css_rules(
			$rules,
			[
				'context'  => 'block-supports',
				'prettify' => false,
			]
		);

		$opening->add_class( $class );
		$opening->add_class( 'is-position-' . $type );
		$group['innerContent'][ $first ] = $opening->get_updated_html();

		return $group;
	}

	/**
	 * Lays an entry group or pinned card out as a core flow layout spaced by
	 * its own Block spacing setting (`spacing-20` when unset), and returns
	 * the container class it carries. Core prints the layout's styles with
	 * the page's other block styles; the class depends only on the spacing,
	 * so entries added by polling or load more share it. On a theme without
	 * theme.json the class goes on the group's inner container, over the
	 * margins such themes give every block in a group.
	 *
	 * @param array $group Parsed entry group or pinned card.
	 * @return string Container class.
	 */
	private static function entry_layout_class( array $group ): string {
		$gap   = wp_sanitize_block_gap_value( $group['attrs']['style']['spacing']['blockGap'] ?? null );
		$gap   = is_array( $gap ) ? ( $gap['top'] ?? null ) : $gap;
		$gap   = is_string( $gap ) && '' !== $gap ? $gap : self::DEFAULT_ENTRY_GAP;
		$class = self::MARKUP_PREFIX . '-entry-layout-' . substr( md5( $gap ), 0, 8 );

		wp_get_layout_style( '.' . $class, [ 'type' => 'default' ], true, $gap );

		if ( ! wp_theme_has_theme_json() ) {
			wp_get_layout_style( '.' . self::PINNED_CARD_CLASS . ' > .wp-block-group__inner-container.' . $class, [ 'type' => 'default' ], true, $gap );
			wp_get_layout_style( '.' . self::REGULAR_ENTRY_CLASS . ' > .wp-block-group__inner-container.' . $class, [ 'type' => 'default' ], true, $gap );
			wp_get_layout_style( '.' . self::BREAKOUT_ENTRY_CLASS . ' > .wp-block-group__inner-container.' . $class, [ 'type' => 'default' ], true, $gap );
		}

		return $class;
	}

	/**
	 * Whether an entry group or pinned card is laid out as a stack.
	 *
	 * @param array $group Parsed entry group or pinned card.
	 * @return bool
	 */
	private static function is_stack( array $group ): bool {
		$layout = $group['attrs']['layout'] ?? [];

		return 'flex' === ( $layout['type'] ?? '' ) && 'vertical' === ( $layout['orientation'] ?? '' );
	}

	/**
	 * Lays an entry group or pinned card set as a stack out by its own
	 * settings, and returns the class that carries the layout. Core's
	 * container class also depends on the theme and the site's Block spacing,
	 * so an entry that arrives by polling after either changed carries one the
	 * page printed no styles for, and its blocks would sit side by side. This
	 * class depends only on the group's layout and Block spacing.
	 *
	 * @param array $group Parsed entry group or pinned card.
	 * @return string Layout class.
	 */
	private static function entry_stack_class( array $group ): string {
		$layout = $group['attrs']['layout'];
		$gap    = wp_sanitize_block_gap_value( $group['attrs']['style']['spacing']['blockGap'] ?? null );
		$class  = self::MARKUP_PREFIX . '-entry-layout-' . substr( md5( (string) wp_json_encode( [ $layout, $gap ] ) ), 0, 8 );

		wp_get_layout_style( '.' . $class, $layout, true, $gap );

		return $class;
	}

	/**
	 * Renders coverage-level blocks once, with the coverage in their context
	 * so the Follow Coverage block follows it. A Follow Coverage block that
	 * can't render, e.g. on an archived coverage, leaves nothing behind, as
	 * does a Check for Updates block in a feed that checks on its own, a
	 * Load More block in a feed that doesn't load older entries with a
	 * button, and a group left empty once they and the all-updates paragraph
	 * drop out. A top-level Load More block takes the entries' placement, and
	 * their text's inset unless its button is centered or set at the end, as
	 * the feed's own button does. The blocks render outside the Feed group,
	 * so they're handed its layout, as core hands a parent's layout to its
	 * inner blocks: core then treats a grid Feed with a column count and no
	 * minimum column width as fixed-column, and adds no container query
	 * resetting the span of a block spanning it.
	 *
	 * @param array[] $blocks          Parsed coverage-level blocks.
	 * @param int     $coverage_id     Coverage term id.
	 * @param string  $status          Coverage status.
	 * @param string  $all_updates_url Where the all-updates paragraph links; empty drops it.
	 * @param array   $parent_layout   The Feed group's layout.
	 * @param bool    $checks_on_request Whether the feed checks for new entries only when asked.
	 * @param string  $all_updates_link_text The block's own text for the all-updates link; empty keeps the layout's.
	 * @param bool    $loads_on_request Whether the feed loads older entries when a reader presses a button.
	 * @param array[] $template        Parsed template blocks, for the Load More block's placement and inset.
	 * @param bool    $shows_summary   Whether the summary card shows the Summary; a capped feed leaves it out.
	 * @return string Rendered HTML, or an empty string.
	 */
	private static function render_coverage_blocks( array $blocks, int $coverage_id, string $status, string $all_updates_url = '', array $parent_layout = [], bool $checks_on_request = false, string $all_updates_link_text = '', bool $loads_on_request = false, array $template = [], bool $shows_summary = false ): string {
		if ( ! $blocks ) {
			return '';
		}

		// The Follow button needs its own script and a push provider, neither
		// of which a lite page has. The Update Timer has nothing to follow on a
		// lite page or in a feed that checks on request. Dropping them here,
		// before they render, also collapses a group that only one of them
		// filled, which the blocks' own guards can't do.
		$can_follow = ! Lite_Feed::is_lite_render() && Coverage_Follow_Block::should_render( $status );
		$hide_timer = $checks_on_request || Lite_Feed::is_lite_render();
		$summary    = $shows_summary && self::summary_card( $blocks ) ? Summary::get_published( $coverage_id ) : null;

		$blocks = self::map_template_blocks(
			$blocks,
			static function ( array $block, array $original ) use ( $all_updates_url, $can_follow, $checks_on_request, $hide_timer, $loads_on_request, $shows_summary, $summary, $coverage_id, $status, $parent_layout ) {
				if ( self::is_summary_card( $block ) ) {
					if ( ! $shows_summary ) {
						return [];
					}

					$html = self::render_summary_card( $block, $summary, $coverage_id, $status, $parent_layout );

					return [
						[
							'blockName'    => null,
							'attrs'        => [],
							'innerBlocks'  => [],
							'innerHTML'    => $html,
							'innerContent' => [ $html ],
						],
					];
				}

				if (
					( '' === $all_updates_url && Entry_Bindings::is_all_updates_paragraph( $block ) ) ||
					( ! $can_follow && Coverage_Follow_Block::BLOCK_NAME === ( $block['blockName'] ?? '' ) ) ||
					( ! $checks_on_request && Check_Updates_Block::BLOCK_NAME === ( $block['blockName'] ?? '' ) ) ||
					( ! $loads_on_request && Load_More_Block::BLOCK_NAME === ( $block['blockName'] ?? '' ) ) ||
					( $hide_timer && Update_Timer_Block::BLOCK_NAME === ( $block['blockName'] ?? '' ) ) ||
					( 'core/group' === ( $block['blockName'] ?? '' ) && empty( $block['innerBlocks'] ) && ! empty( $original['innerBlocks'] ) )
				) {
					return [];
				}

				return [ $block ];
			}
		);

		$add_coverage_context = fn( $context ) => array_merge(
			(array) $context,
			[
				Entry_Bindings::COVERAGE_ID_CONTEXT     => $coverage_id,
				Entry_Bindings::COVERAGE_STATUS_CONTEXT => $status,
			]
		);

		$previous_all_updates_url       = self::$all_updates_url;
		$previous_all_updates_link_text = self::$all_updates_link_text;
		self::$all_updates_url          = $all_updates_url;
		self::$all_updates_link_text    = $all_updates_link_text;

		add_filter( 'render_block_context', $add_coverage_context );
		++self::$coverage_render_depth;

		try {
			return implode(
				'',
				array_map(
					static function ( array $block ) use ( $parent_layout, $template ): string {
						$html = render_block( $parent_layout ? array_merge( $block, [ 'parentLayout' => $parent_layout ] ) : $block );

						if ( Load_More_Block::BLOCK_NAME !== ( $block['blockName'] ?? '' ) || ! $template ) {
							return $html;
						}

						$html = self::place_beside_entries( $html, $template, $parent_layout );

						return self::starts_at_inline_start( $block ) ? self::with_load_more_inset( $html, $template ) : $html;
					},
					$blocks
				)
			);
		} finally {
			--self::$coverage_render_depth;
			self::$all_updates_url       = $previous_all_updates_url;
			self::$all_updates_link_text = $previous_all_updates_link_text;
			remove_filter( 'render_block_context', $add_coverage_context );
		}
	}

	/**
	 * Whether blocks hold a block matching a test, at any depth.
	 *
	 * @param array[]  $blocks   Parsed blocks.
	 * @param callable $is_match Tests a parsed block.
	 * @return bool
	 */
	private static function holds_block( array $blocks, callable $is_match ): bool {
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) && ( $is_match( $block ) || self::holds_block( $block['innerBlocks'] ?? [], $is_match ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Renders the notice that opens an archived coverage's Feed, unless the block
	 * turns it off: the block's text, or the default naming the coverage when it
	 * has none. Unless the block turns the link off, a link follows to the
	 * block's URL or, without one, to the coverage's latest breakout post.
	 *
	 * @param array $attributes  Block attributes.
	 * @param int   $coverage_id Coverage term ID.
	 * @return string Rendered HTML.
	 */
	private static function render_archived_notice( array $attributes, int $coverage_id ): string {
		if ( ! (bool) ( $attributes['archivedNoticeShow'] ?? true ) ) {
			return '';
		}

		$show_link = (bool) ( $attributes['archivedNoticeShowLink'] ?? true );
		$url       = $show_link ? trim( (string) ( $attributes['archivedNoticeLinkUrl'] ?? '' ) ) : '';

		if ( $show_link && '' === $url ) {
			$url = (string) self::latest_breakout_url( $coverage_id );
		}

		$link = '' !== $url ? esc_url( $url ) : '';

		return sprintf(
			'<p class="%s-archived-notice">%s%s</p>',
			self::MARKUP_PREFIX,
			nl2br( esc_html( self::archived_notice_text( $attributes, $coverage_id ) ), false ),
			'' !== $link
				? sprintf(
					' <a class="%s-archived-notice__link" href="%s">%s</a>',
					self::MARKUP_PREFIX,
					$link,
					esc_html( self::archived_notice_link_label( $attributes ) )
				)
				: ''
		);
	}

	/**
	 * The ended notice of a coverage that hasn't ended, as data attributes on
	 * the block's wrapper, unless the block turns the notice off. The view
	 * script builds the notice from them when a poll reports the end. Held as
	 * markup, even hidden, its text would show wherever the page is read
	 * without a browser or with attributes dropped: a syndication feed, an
	 * email, a copy cleaned to text.
	 *
	 * The link carries the block's URL, or none: the breakout post it goes to
	 * without one may be published at the end, so the poll reporting the end
	 * brings it.
	 *
	 * @param array $attributes  Block attributes.
	 * @param int   $coverage_id Coverage term ID.
	 * @return string[] Data attributes, by name.
	 */
	private static function ended_notice_data( array $attributes, int $coverage_id ): array {
		if ( ! (bool) ( $attributes['archivedNoticeShow'] ?? true ) ) {
			return [];
		}

		$data = [ 'data-ended-notice' => self::archived_notice_text( $attributes, $coverage_id ) ];

		if ( ! (bool) ( $attributes['archivedNoticeShowLink'] ?? true ) ) {
			return $data;
		}

		$url = trim( (string) ( $attributes['archivedNoticeLinkUrl'] ?? '' ) );

		if ( '' !== $url ) {
			$url = esc_url_raw( $url );

			// As on an ended coverage, a URL esc_url() rejects means no link.
			if ( '' === $url ) {
				return $data;
			}

			$data['data-ended-notice-url'] = $url;
		}

		$data['data-ended-notice-link'] = self::archived_notice_link_label( $attributes );

		return $data;
	}

	/**
	 * The ended notice's text: the block's, or the default naming the coverage.
	 *
	 * @param array $attributes  Block attributes.
	 * @param int   $coverage_id Coverage term ID.
	 * @return string
	 */
	private static function archived_notice_text( array $attributes, int $coverage_id ): string {
		$text = trim( (string) ( $attributes['archivedNotice'] ?? '' ) );

		return '' !== $text ? $text : self::default_archived_notice( $coverage_id );
	}

	/**
	 * The ended notice link's text: the block's, or "Read more".
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	private static function archived_notice_link_label( array $attributes ): string {
		$label = trim( (string) ( $attributes['archivedNoticeLinkLabel'] ?? '' ) );

		return '' !== $label ? $label : __( 'Read more', 'newspack-rolling-coverage' );
	}

	/**
	 * The notice shown above an archived coverage when the block sets none,
	 * naming the coverage.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return string
	 */
	private static function default_archived_notice( int $coverage_id ): string {
		$term = get_term( $coverage_id, Taxonomy::TAXONOMY_SLUG );
		$name = $term instanceof WP_Term ? trim( $term->name ) : '';

		if ( '' === $name ) {
			return __( 'Coverage of this news event has concluded and this feed is now archived.', 'newspack-rolling-coverage' );
		}

		/* translators: %s: Liveblog name. */
		return sprintf( __( 'Coverage of “%s” has concluded and this feed is now archived.', 'newspack-rolling-coverage' ), $name );
	}

	/**
	 * The link to the most recently published breakout post among the
	 * coverage's published entries, by the breakout post's own date.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return string|null
	 */
	private static function latest_breakout_url( int $coverage_id ): ?string {
		global $wpdb;

		$term = get_term( $coverage_id, Taxonomy::TAXONOMY_SLUG );

		if ( ! $term instanceof WP_Term ) {
			return null;
		}

		$cache_key   = sprintf( 'latest_breakout:%d:%s:%s', $term->term_taxonomy_id, wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ) );
		$breakout_id = wp_cache_get( $cache_key, self::BREAKOUT_CACHE_GROUP );

		if ( false === $breakout_id ) {
			$breakout_id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->prepare(
					"SELECT breakout.ID FROM {$wpdb->term_relationships} AS tr
					INNER JOIN {$wpdb->posts} AS entry ON entry.ID = tr.object_id
					INNER JOIN {$wpdb->postmeta} AS link ON link.post_id = entry.ID AND link.meta_key = %s
					INNER JOIN {$wpdb->posts} AS breakout ON breakout.ID = CAST( link.meta_value AS UNSIGNED )
					WHERE tr.term_taxonomy_id = %d
						AND entry.post_type = %s
						AND entry.post_status = 'publish'
						AND breakout.post_type = 'post'
						AND breakout.post_status = 'publish'
					ORDER BY breakout.post_date_gmt DESC, breakout.ID DESC
					LIMIT 1",
					Breakout::ENTRY_BREAKOUT_POST_ID_META,
					$term->term_taxonomy_id,
					Post_Type::CPT_SLUG
				)
			);

			wp_cache_set( $cache_key, $breakout_id, self::BREAKOUT_CACHE_GROUP );
		}

		return $breakout_id ? ( get_permalink( (int) $breakout_id ) ?: null ) : null; // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * Builds the per-entry inner-block template used to render every entry:
	 * the user's saved template if the block has one, otherwise a hardcoded
	 * fallback.
	 *
	 * @param WP_Block $block The parent rolling-coverage block instance.
	 * @return array[] Array of parsed-block-shaped arrays, suitable for the
	 *                  `innerBlocks` key of a WP_Block source array.
	 */
	private static function get_entry_template( WP_Block $block ) {
		if ( empty( self::layout_items( $block ) ) ) {
			return self::default_entry_template();
		}

		return self::layout_parts( $block )['template'];
	}

	/**
	 * The Bulletin layout's per-entry template: the blocks inside its Feed
	 * group, less its coverage-level blocks, such as Load More, which only
	 * render once, around the entries. It serves a block whose layout leaves
	 * the Feed empty; a block without a layout of its own gets the whole
	 * Bulletin layout (Layout::inject_layout()).
	 *
	 * @return array[] Array of parsed-block-shaped arrays.
	 */
	private static function default_entry_template(): array {
		return array_values(
			array_filter(
				self::default_layout_blocks()[0]['innerBlocks'] ?? [],
				static fn( $block ) => is_array( $block ) && ! Entry_Bindings::is_coverage_item( $block )
			)
		);
	}

	/**
	 * The Bulletin layout, which a block without a layout of its own renders:
	 * the Feed group holding the pinned card, the entry and the Full Story
	 * Entry, filled in for the site as the editor would build it.
	 *
	 * @return array[] Parsed blocks.
	 */
	public static function default_layout_blocks(): array {
		return Layout_Templates::get_blocks( 'default' ) ?? [];
	}

	/**
	 * The template as one entry renders it. A Full Story entry renders the
	 * Full Story Entry group alone, and every other entry renders the
	 * template without it. Where it holds both the pinned card and the entry
	 * group, a pinned entry renders the card and every other entry the entry
	 * group. Without an entry group, only a pinned entry keeps the card;
	 * others render its blocks without it. A pinned entry shown as a card,
	 * and the last entry once no more can load, drop the separator that
	 * closes the template, the entry group or the Full Story Entry group. A pinned card with no
	 * breakout link to show also drops any bottom margin set on its last
	 * block, and as the last entry, a card that closes the template drops any
	 * set below it, so the card's padding is even and nothing trails the list.
	 * A card or entry group set to stick takes its position under a stable
	 * class (see with_stable_position()).
	 *
	 * @param array[] $template      Parsed template blocks.
	 * @param bool    $is_pinned     Whether the entry is pinned.
	 * @param bool    $has_breakout  Whether a pinned entry has a published
	 *                               breakout; only read for pinned entries.
	 * @param bool    $is_last       Whether the entry is the last one to load.
	 * @param bool    $is_full_story Whether the entry renders through the
	 *                               Full Story Entry group (see is_full_story()).
	 * @return array[]
	 */
	public static function shape_entry_template( array $template, bool $is_pinned, bool $has_breakout, bool $is_last, bool $is_full_story = false ): array {
		$template = self::for_entry_kind( $template, $is_pinned, $is_full_story );

		if ( ( $is_pinned && self::has_pinned_card( $template ) ) || $is_last ) {
			$template = self::without_closing_separator( $template );
		}

		$closing        = end( $template );
		$is_last_closer = $is_last && is_array( $closing ) && self::is_pinned_card( $closing );

		return self::map_template_blocks(
			$template,
			static function ( array $block ) use ( $is_pinned, $has_breakout, $is_last_closer ) {
				if ( self::is_regular_entry( $block ) || self::is_breakout_entry( $block ) ) {
					return [ self::with_entry_layout( self::with_stable_position( $block ) ) ];
				}

				if ( ! self::is_pinned_card( $block ) ) {
					return [ $block ];
				}

				if ( ! $is_pinned ) {
					return $block['innerBlocks'] ?? [];
				}

				if ( ! $has_breakout ) {
					$block = self::without_breakout_link( $block );
					$count = count( $block['innerBlocks'] ?? [] );

					if ( $count ) {
						$block['innerBlocks'][ $count - 1 ] = self::without_bottom_margin( $block['innerBlocks'][ $count - 1 ] );
					}
				}

				if ( $is_last_closer ) {
					$block = self::without_bottom_margin( $block );
				}

				return [ self::with_entry_layout( self::with_stable_position( $block ) ) ];
			}
		);
	}

	/**
	 * The entry template as the block's Author name and Author avatar
	 * settings show it, each on its own: without the author's name when
	 * Author name is on Hide, and without the avatar, along with the columns
	 * that held only one, when Author avatar is. Groups left empty go too (see
	 * without_author_blocks()). Applied before the template is stored, so
	 * polls, load more and the jump to the latest entries render it the same
	 * way.
	 *
	 * @param array[] $template   Parsed template blocks.
	 * @param array   $attributes Block attributes.
	 * @return array[]
	 */
	private static function with_author_settings( array $template, array $attributes ): array {
		$hides_name   = false === ( $attributes['showAuthor'] ?? true );
		$hides_avatar = false === ( $attributes['showAvatar'] ?? true );

		if ( ! $hides_name && ! $hides_avatar ) {
			return $template;
		}

		return self::without_author_blocks( $template, $hides_name, $hides_avatar, $hides_avatar );
	}

	/**
	 * Whether layouts use newspack-plugin's Byline and Avatar blocks: both
	 * are registered, and newspack-plugin has the Byline update that renders
	 * an empty prefix as no prefix. Before it, the Byline prints "By" for an
	 * empty prefix, so a converted name would read "By Maria Lopez". That
	 * update also added `\Newspack\Blocks::enqueue_frontend_style()`, which
	 * is how it is recognized. The editor gets the answer as
	 * `newspackAuthorBlocks` in its config.
	 *
	 * @return bool
	 */
	public static function uses_newspack_author_blocks(): bool {
		$registry = WP_Block_Type_Registry::get_instance();

		return $registry->is_registered( 'newspack/byline' )
			&& $registry->is_registered( 'newspack/avatar' )
			&& is_callable( self::$newspack_byline_update );
	}

	/**
	 * Whether either of newspack-plugin's Byline and Avatar blocks is
	 * registered, which is how newspack-plugin being active shows. An older
	 * newspack-plugin registers them without the Byline update, so layouts
	 * then change nothing (see with_site_author_blocks()).
	 *
	 * @return bool
	 */
	private static function newspack_author_blocks_registered(): bool {
		$registry = WP_Block_Type_Registry::get_instance();

		return $registry->is_registered( 'newspack/byline' ) || $registry->is_registered( 'newspack/avatar' );
	}

	/**
	 * Blocks with the author name and avatar blocks the site renders: Newspack's
	 * while uses_newspack_author_blocks() says so (with_newspack_author_blocks()),
	 * core's when Newspack's blocks aren't registered (with_core_author_blocks()),
	 * so a layout saved with Newspack's blocks keeps showing names and avatars
	 * without newspack-plugin. Where they are registered but newspack-plugin
	 * lacks the Byline update, the blocks stay as they are: a publisher's own
	 * Byline keeps its prefix and Co-Authors Plus support. Applied to a
	 * layout's blocks before they are split into the header, the entry
	 * template and the footer, and to the built-in layouts. Mirrors
	 * withSiteAuthorBlocks() in the editor.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	public static function with_site_author_blocks( array $blocks ): array {
		if ( self::uses_newspack_author_blocks() ) {
			return self::with_newspack_author_blocks( $blocks );
		}

		return self::newspack_author_blocks_registered() ? $blocks : self::with_core_author_blocks( $blocks );
	}

	/**
	 * Blocks with core's author name and avatar swapped for newspack-plugin's
	 * Byline and Avatar blocks, at any depth, so every layout credits
	 * Co-Authors Plus authors and custom bylines, whether it is built in, a
	 * shared layout pattern or a story's own. Mirrors withNewspackAuthorBlocks()
	 * in the editor.
	 *
	 * The byline takes no prefix. Newspack's blocks link to the author's
	 * archive unless told not to, and core's do not, so the link follows
	 * core's setting and stays off when it is unset. An avatar without a size
	 * keeps core's default, and one without a block style of its own takes
	 * Overlapped (AVATAR_STYLE_CLASS), so co-authors' avatars stack. A name
	 * without a text color takes the entry's (BYLINE_TEXT_COLOR), as core's
	 * showed it. A linked name without link colors of its own takes its text
	 * color for its link and hover from style.scss, not from a link color
	 * here: core names a link color's class per request, so an entry that
	 * load more or a poll brings would get a class the page styles for
	 * another block, or not at all. A linked name that sets only a hover
	 * color already has such a class, so its link takes the entry's color
	 * (BYLINE_TEXT_COLOR) as a link color. Core's linked name took the site's
	 * link color; keeping the entry's color instead of the theme's link
	 * colors is a design decision.
	 * A name's text alignment saved before WordPress 7.1, as a `textAlign`
	 * attribute, moves into its style, as the editor moves it. The attributes
	 * kept are those the Newspack block can store (supported_attributes()).
	 * An avatar set to a chosen user shows that person rather than the
	 * entry's author, so it stays core's.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	public static function with_newspack_author_blocks( array $blocks ): array {
		$registry = WP_Block_Type_Registry::get_instance();

		return self::map_author_blocks(
			$blocks,
			static function ( string $name, array $attrs ) use ( $registry ): ?array {
				$newspack = self::NEWSPACK_AUTHOR_BLOCKS[ $name ] ?? null;
				$type     = $newspack ? $registry->get_registered( $newspack ) : null;

				if ( ! $type || ( 'core/avatar' === $name && isset( $attrs['userId'] ) ) ) {
					return null;
				}

				if ( 'core/avatar' === $name && ! isset( $attrs['size'] ) ) {
					$core = $registry->get_registered( $name );

					if ( $core && isset( $core->attributes['size']['default'] ) ) {
						$attrs['size'] = $core->attributes['size']['default'];
					}
				}

				if ( isset( $attrs['textAlign'] ) && ! isset( $attrs['style']['typography']['textAlign'] ) && block_has_support( $type, [ 'typography', 'textAlign' ] ) ) {
					$attrs['style']['typography']['textAlign'] = $attrs['textAlign'];
				}

				$attrs['linkToAuthorArchive'] = true === ( $attrs['isLink'] ?? false );

				if ( 'newspack/byline' === $newspack ) {
					$attrs['prefix'] = '';

					if ( ! isset( $attrs['textColor'] ) && ! isset( $attrs['style']['color']['text'] ) ) {
						$attrs['style']['color']['text'] = self::BYLINE_TEXT_COLOR;
					}

					if ( $attrs['linkToAuthorArchive'] && isset( $attrs['style']['elements']['link'][':hover']['color']['text'] ) && ! isset( $attrs['style']['elements']['link']['color']['text'] ) ) {
						$attrs['style']['elements']['link']['color']['text'] = self::BYLINE_TEXT_COLOR;
					}
				}

				if ( 'newspack/avatar' === $newspack && ! preg_match( '/(^|\s)is-style-/', (string) ( $attrs['className'] ?? '' ) ) ) {
					$attrs['className'] = trim( ( $attrs['className'] ?? '' ) . ' ' . self::AVATAR_STYLE_CLASS );
				}

				return [ $newspack, self::supported_attributes( $type, $attrs ) ];
			}
		);
	}

	/**
	 * Blocks with newspack-plugin's Byline and Avatar swapped back for core's
	 * author name and avatar, at any depth, for a site that can't render
	 * Newspack's (see uses_newspack_author_blocks()). Mirrors
	 * withCoreAuthorBlocks() in the editor.
	 *
	 * The link follows Newspack's setting, which links the byline and leaves
	 * the avatar unlinked when unset. An avatar without a size keeps
	 * Newspack's default. The prefix goes, and so do the text and link colors
	 * the swap to Newspack's gave a name, the Overlapped style it gave an
	 * avatar, and anything else core's block can't store
	 * (supported_attributes()).
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	public static function with_core_author_blocks( array $blocks ): array {
		$registry = WP_Block_Type_Registry::get_instance();

		return self::map_author_blocks(
			$blocks,
			static function ( string $name, array $attrs ) use ( $registry ): ?array {
				$core = array_search( $name, self::NEWSPACK_AUTHOR_BLOCKS, true );
				$type = false !== $core ? $registry->get_registered( $core ) : null;

				if ( ! $type ) {
					return null;
				}

				$attrs['isLink'] = isset( $attrs['linkToAuthorArchive'] ) ? true === $attrs['linkToAuthorArchive'] : 'newspack/byline' === $name;

				if ( 'newspack/avatar' === $name && ! isset( $attrs['size'] ) ) {
					$attrs['size'] = self::NEWSPACK_AVATAR_SIZE;
				}

				foreach ( [ [ 'style', 'color', 'text' ], [ 'style', 'elements', 'link', 'color', 'text' ] ] as $path ) {
					if ( self::BYLINE_TEXT_COLOR === _wp_array_get( $attrs, $path ) ) {
						$attrs = self::without_attribute_path( $attrs, $path );
					}
				}

				if ( 'newspack/avatar' === $name && isset( $attrs['className'] ) ) {
					$attrs['className'] = implode( ' ', array_diff( preg_split( '/\s+/', trim( (string) $attrs['className'] ) ), [ self::AVATAR_STYLE_CLASS ] ) );

					if ( '' === $attrs['className'] ) {
						unset( $attrs['className'] );
					}
				}

				return [ $core, self::supported_attributes( $type, $attrs ) ];
			}
		);
	}

	/**
	 * Attributes without the value at a path, and without any array on the
	 * path that it leaves empty.
	 *
	 * @param array    $attrs Attributes.
	 * @param string[] $path  Keys leading to the value.
	 * @return array
	 */
	private static function without_attribute_path( array $attrs, array $path ): array {
		$key = array_shift( $path );

		if ( ! array_key_exists( $key, $attrs ) ) {
			return $attrs;
		}

		if ( ! $path ) {
			unset( $attrs[ $key ] );
		} elseif ( is_array( $attrs[ $key ] ) ) {
			$attrs[ $key ] = self::without_attribute_path( $attrs[ $key ], $path );

			if ( [] === $attrs[ $key ] ) {
				unset( $attrs[ $key ] );
			}
		}

		return $attrs;
	}

	/**
	 * Blocks with each block `$convert` gives a new name and attributes for
	 * changed, at any depth. A synced pattern is its own content, so its
	 * blocks stay as they are. parse_blocks() gives a `core/block` only its
	 * `ref`, so this guards a pattern's blocks only where code has filled
	 * them in, as the editor does.
	 *
	 * @param array[]  $blocks  Parsed blocks.
	 * @param callable $convert Takes a block's name and attributes and gives
	 *                          its new name and attributes, or null to keep it.
	 * @return array[]
	 */
	private static function map_author_blocks( array $blocks, callable $convert ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) || 'core/block' === ( $block['blockName'] ?? '' ) ) {
				continue;
			}

			$converted = $convert( (string) ( $block['blockName'] ?? '' ), (array) ( $block['attrs'] ?? [] ) );

			if ( $converted ) {
				[ $blocks[ $index ]['blockName'], $blocks[ $index ]['attrs'] ] = $converted;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::map_author_blocks( $block['innerBlocks'], $convert );
			}
		}

		return $blocks;
	}

	/**
	 * The attributes a block type can store, as `sanitizeBlockAttributes()`
	 * keeps them in the editor: those it declares and those its block
	 * supports add.
	 *
	 * @param WP_Block_Type $type  The block type.
	 * @param array         $attrs Attributes.
	 * @return array
	 */
	private static function supported_attributes( WP_Block_Type $type, array $attrs ): array {
		return array_filter(
			$attrs,
			static fn( $key ) => isset( $type->attributes[ $key ] ) || self::supports_attribute( $type, (string) $key ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Whether a block type's supports add an attribute in the editor, as
	 * `@wordpress/block-editor`'s support hooks decide.
	 *
	 * @param WP_Block_Type $type The block type.
	 * @param string        $key  The attribute.
	 * @return bool
	 */
	private static function supports_attribute( WP_Block_Type $type, string $key ): bool {
		switch ( $key ) {
			case 'lock':
			case 'metadata':
				return true;
			case 'className':
				return block_has_support( $type, 'customClassName', true );
			case 'textColor':
			case 'backgroundColor':
				$color = $type->supports['color'] ?? false;

				return true === $color || ( is_array( $color ) && ( true === ( $color['link'] ?? null ) || true === ( $color['gradient'] ?? null ) || false !== ( $color['background'] ?? null ) || false !== ( $color['text'] ?? null ) ) );
			case 'style':
				if ( block_has_support( $type, 'customCSS', true ) ) {
					return true;
				}
		}

		foreach ( self::SUPPORT_ATTRIBUTES[ $key ] ?? [] as $feature ) {
			if ( block_has_support( $type, $feature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The template with its core Avatar blocks marked as the layout's own, so
	 * show_entry_avatars() tells them from an Avatar block in an entry's
	 * content. Applied before the template is stored, so polls, load more
	 * and the jump to the latest entries carry the same marks. Newspack's
	 * Avatar block is left unmarked: it shows a picture whatever Avatar
	 * Display says.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function with_layout_avatars_marked( array $template ): array {
		return self::map_template_blocks(
			$template,
			static function ( array $block ) {
				if ( 'core/avatar' === ( $block['blockName'] ?? '' ) ) {
					$block['attrs'][ self::LAYOUT_AVATAR_ATTR ] = true;
				}

				return [ $block ];
			}
		);
	}

	/**
	 * Loads the authors of a page of entries in one query, when the entries
	 * render a byline that reads them: a lite page renders entries as text,
	 * and a template without author blocks never looks the author up.
	 *
	 * @param WP_Post[] $posts    Entries about to render.
	 * @param array[]   $template Per-entry template.
	 * @param bool      $is_lite  Whether the entries render for a lite page.
	 */
	private static function prime_author_caches( array $posts, array $template, bool $is_lite ): void {
		if ( $is_lite || ! self::holds_block( $template, static fn( array $block ) => self::is_author_block( $block ) ) ) {
			return;
		}

		update_post_author_caches( $posts );
	}

	/**
	 * Whether a parsed block is the author's avatar or name.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_author_block( array $block ): bool {
		return in_array( $block['blockName'] ?? '', [ 'core/avatar', 'core/post-author-name', 'newspack/avatar', 'newspack/byline' ], true );
	}

	/**
	 * The template without its author names, its avatars, or both. A group
	 * they leave empty goes, since it would still take a Block spacing gap in
	 * its row; a group that was empty already stays. A column holding only an
	 * avatar goes when asked, or stays so the entry's text lines up with the
	 * other entries.
	 *
	 * @param array[] $template             Parsed template blocks.
	 * @param bool    $drops_name           Whether author names go.
	 * @param bool    $drops_avatars        Whether avatars go.
	 * @param bool    $drops_avatar_columns Whether columns holding only an
	 *                                      avatar go.
	 * @param bool    $preserves_newspack_author_blocks Whether to keep Newspack author blocks.
	 * @return array[]
	 */
	private static function without_author_blocks( array $template, bool $drops_name, bool $drops_avatars, bool $drops_avatar_columns, bool $preserves_newspack_author_blocks = false ): array {
		return self::map_template_blocks(
			$template,
			static function ( array $block, array $original ) use ( $drops_name, $drops_avatars, $drops_avatar_columns, $preserves_newspack_author_blocks ) {
				$name  = $block['blockName'] ?? '';
				$inner = $original['innerBlocks'] ?? [];

				$drop_avatar = $drops_avatars && ( 'core/avatar' === $name || ( ! $preserves_newspack_author_blocks && 'newspack/avatar' === $name ) );
				$drop_name   = $drops_name && ( 'core/post-author-name' === $name || ( ! $preserves_newspack_author_blocks && 'newspack/byline' === $name ) );

				if ( $drop_avatar || $drop_name ) {
					return [];
				}

				$is_avatar_column = 'core/column' === $name
					&& 1 === count( $inner )
					&& ( 'core/avatar' === ( $inner[0]['blockName'] ?? '' ) || ( ! $preserves_newspack_author_blocks && 'newspack/avatar' === ( $inner[0]['blockName'] ?? '' ) ) );

				if ( $drops_avatar_columns && $is_avatar_column ) {
					return [];
				}

				$is_emptied_group = 'core/group' === $name && $inner && empty( $block['innerBlocks'] );

				return $is_emptied_group ? [] : [ $block ];
			}
		);
	}

	/**
	 * The template without the separator that closes it, whether it follows
	 * the entry group or the Full Story Entry group, or ends it.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function without_closing_separator( array $template ): array {
		$index = array_key_last( $template );
		$last  = null === $index ? null : $template[ $index ];

		if ( ! is_array( $last ) ) {
			return $template;
		}

		if ( 'core/separator' === ( $last['blockName'] ?? '' ) ) {
			unset( $template[ $index ] );

			return array_values( $template );
		}

		$inner_blocks = $last['innerBlocks'] ?? [];
		$closing      = end( $inner_blocks );

		if ( ( self::is_regular_entry( $last ) || self::is_breakout_entry( $last ) ) && is_array( $closing ) && 'core/separator' === ( $closing['blockName'] ?? '' ) ) {
			array_pop( $inner_blocks );
			$template[ $index ] = self::sync_inner_content( $last, $inner_blocks );
		}

		return $template;
	}

	/**
	 * The template as an entry without a title renders it: a row holding the
	 * title, such as the header with Share opposite, centers its blocks, as
	 * the date is all that's left beside them.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	public static function with_centered_title_rows( array $template ): array {
		return self::map_template_blocks(
			$template,
			static function ( array $block ) {
				if ( self::is_title_row( $block ) ) {
					$block['attrs']['layout']['verticalAlignment'] = 'center';
				}

				return [ $block ];
			}
		);
	}

	/**
	 * An entry's title, escaped for display, when it came from its source
	 * message, or ''. A message title an editor later edits still counts. A
	 * title an editor gives an entry whose message had none stays hidden in
	 * layouts without titles, as those layouts intend. Untitled is read from
	 * the stored title, since core gives an untitled password-protected entry
	 * the title "Protected: ".
	 *
	 * @param WP_Post $entry Entry post object.
	 * @return string HTML.
	 */
	private static function message_title( WP_Post $entry ): string {
		if ( '' === trim( wp_strip_all_tags( $entry->post_title ) ) || ! get_post_meta( $entry->ID, Post_Type::META_TITLE_FROM_SOURCE, true ) ) {
			return '';
		}

		return esc_html( get_the_title( $entry ) );
	}

	/**
	 * Whether an entry has a title to show. Most Slack entries have none, and
	 * the message is the entry.
	 *
	 * @param WP_Post $entry Entry post object.
	 * @return bool
	 */
	public static function has_title( WP_Post $entry ): bool {
		return '' !== trim( wp_strip_all_tags( get_the_title( $entry ) ) );
	}

	/**
	 * Whether a parsed block is a row holding the post title: a horizontal
	 * flex group with a Post Title block anywhere inside it.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_title_row( array $block ): bool {
		$layout = $block['attrs']['layout'] ?? [];

		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			'flex' === ( $layout['type'] ?? '' ) &&
			'vertical' !== ( $layout['orientation'] ?? '' ) &&
			self::holds_post_title( $block['innerBlocks'] ?? [] );
	}

	/**
	 * Whether parsed blocks hold a Post Title block.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return bool
	 */
	public static function holds_post_title( array $blocks ): bool {
		return self::holds_block( $blocks, static fn( array $block ) => 'core/post-title' === ( $block['blockName'] ?? '' ) );
	}

	/**
	 * The rows holding the post title among parsed blocks, so the layout
	 * styles of both their forms can be stored for entries with and without
	 * a title that arrive after the page loads.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	private static function title_rows( array $blocks ): array {
		$rows = [];

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$rows = self::is_title_row( $block ) ? array_merge( $rows, [ $block ] ) : array_merge( $rows, self::title_rows( $block['innerBlocks'] ?? [] ) );
		}

		return $rows;
	}

	/**
	 * The pinned cards among parsed blocks, so their layout styles can be
	 * stored for a pinned entry that arrives after the page loads.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	private static function pinned_cards( array $blocks ): array {
		$cards = [];

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$cards = self::is_pinned_card( $block ) ? array_merge( $cards, [ $block ] ) : array_merge( $cards, self::pinned_cards( $block['innerBlocks'] ?? [] ) );
		}

		return $cards;
	}

	/**
	 * Whether parsed blocks hold the pinned card.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return bool
	 */
	private static function has_pinned_card( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) && ( self::is_pinned_card( $block ) || self::has_pinned_card( $block['innerBlocks'] ?? [] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A parsed block without its bottom margin. Static blocks render it from
	 * their saved markup, and keep it in their attributes so their layout
	 * container class, which core derives from them, stays the one whose
	 * styles the page printed; dynamic blocks render it from their
	 * attributes.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function without_bottom_margin( array $block ): array {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( (string) ( $block['blockName'] ?? '' ) );

		if ( ! $block_type || $block_type->is_dynamic() ) {
			unset( $block['attrs']['style']['spacing']['margin']['bottom'] );
		}

		return self::map_opening_style(
			$block,
			static fn( array $declarations ) => array_filter( $declarations, static fn( $declaration ) => 'margin-bottom' !== self::css_property( $declaration ) )
		);
	}

	/**
	 * The pinned card or entry group spacing its blocks by its own Block
	 * spacing, with its layout class (see entry_layout_class()) on the
	 * element that holds them. On a theme without theme.json that's the
	 * inner container core would otherwise add without it (see
	 * wp_restore_group_inner_container()). A group laid out as a stack has no
	 * inner container, so the class always goes on the group, beside core's.
	 * A group laid out as a row or grid keeps core's spacing.
	 *
	 * @param array $block Parsed pinned card or entry group.
	 * @return array
	 */
	private static function with_entry_layout( array $block ): array {
		$is_stack = self::is_stack( $block );

		if ( ! $is_stack && ! in_array( $block['attrs']['layout']['type'] ?? 'default', [ 'default', 'constrained' ], true ) ) {
			return $block;
		}

		$content = $block['innerContent'] ?? [];
		$first   = array_key_first( $content );
		$last    = array_key_last( $content );

		if ( null === $first || $first === $last || ! is_string( $content[ $first ] ) || ! is_string( $content[ $last ] ) ) {
			return $block;
		}

		$layout_class = $is_stack ? self::entry_stack_class( $block ) : self::entry_layout_class( $block );

		if ( $is_stack || wp_theme_has_theme_json() ) {
			$opening = new WP_HTML_Tag_Processor( $content[ $first ] );

			if ( ! $opening->next_tag() ) {
				return $block;
			}

			$opening->add_class( $layout_class );
			$content[ $first ] = $opening->get_updated_html();
		} else {
			$content[ $first ] .= '<div class="wp-block-group__inner-container ' . esc_attr( $layout_class ) . '">';
			$content[ $last ]   = '</div>' . $content[ $last ];
		}

		$block['innerContent'] = $content;

		return $block;
	}

	/**
	 * The template for one kind of entry. A Full Story entry keeps the
	 * template's top-level Full Story Entry groups alone; every other entry
	 * drops them. Then, where the top-level blocks hold both the pinned card
	 * and the entry group, a pinned entry keeps the card alone, every other
	 * entry the entry group alone. A template missing either is left as it
	 * is. In a template with the Pinned group, a pinned entry keeps the group
	 * the Pinned group holds for its kind instead, and every other entry
	 * leaves the Pinned group out.
	 *
	 * @param array[] $template      Parsed template blocks.
	 * @param bool    $is_pinned     Whether the entry is pinned.
	 * @param bool    $is_full_story Whether the entry renders through the
	 *                               Full Story Entry group (see is_full_story()).
	 * @return array[]
	 */
	private static function for_entry_kind( array $template, bool $is_pinned, bool $is_full_story = false ): array {
		if ( self::pinned_stack( $template ) ) {
			if ( $is_pinned ) {
				$groups    = self::pinned_stack_groups( $template );
				$breakouts = array_filter( $groups, [ __CLASS__, 'is_breakout_entry' ] );

				return array_values( $is_full_story && $breakouts ? $breakouts : array_diff_key( $groups, $breakouts ) );
			}

			$template = array_values( array_filter( $template, static fn( $block ) => ! is_array( $block ) || ! self::is_pinned_stack( $block ) ) );
		}

		$cards     = array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_pinned_card( $block ) );
		$entries   = array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_regular_entry( $block ) );
		$breakouts = array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_breakout_entry( $block ) );

		if ( $is_full_story && $breakouts ) {
			return array_values( array_diff_key( $template, $cards, $entries ) );
		}

		$template = array_values( array_diff_key( $template, $breakouts ) );
		$cards    = array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_pinned_card( $block ) );
		$entries  = array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_regular_entry( $block ) );

		if ( ! $cards || ! $entries ) {
			return $template;
		}

		return array_values( array_diff_key( $template, $is_pinned ? $entries : $cards ) );
	}

	/**
	 * Whether a parsed block is the entry group.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_regular_entry( array $block ): bool {
		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			in_array( self::REGULAR_ENTRY_CLASS, explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * Whether a parsed block is the Full Story Entry group.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_breakout_entry( array $block ): bool {
		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			in_array( self::BREAKOUT_ENTRY_CLASS, explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * Whether the template holds a Full Story Entry group among its
	 * top-level blocks.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return bool
	 */
	private static function has_breakout_entry( array $template ): bool {
		foreach ( $template as $block ) {
			if ( is_array( $block ) && self::is_breakout_entry( $block ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the template's Full Story Entry takes pinned entries too: its
	 * Pinned group holds a Full Story Entry group, or a Full Story Entry
	 * group among its top-level blocks holds the pinned row (see
	 * Entry_Bindings::has_pinned_row()).
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return bool
	 */
	private static function full_story_takes_pinned( array $template ): bool {
		foreach ( self::pinned_stack_groups( $template ) as $block ) {
			if ( is_array( $block ) && self::is_breakout_entry( $block ) ) {
				return true;
			}
		}

		foreach ( $template as $block ) {
			if ( is_array( $block ) && self::is_breakout_entry( $block ) && is_array( $block['innerBlocks'] ?? null ) && Entry_Bindings::has_pinned_row( $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an entry renders through a Full Story Entry group: its
	 * breakout post is published, and the template has a group for it. A
	 * pinned entry in a template with the Pinned group takes the Full Story
	 * Entry group the Pinned group holds; any other entry takes the
	 * template's top-level one, a pinned entry only where that group takes
	 * pinned entries too (see full_story_takes_pinned()). Every other entry
	 * renders as the pinned card or the entry group, a published breakout
	 * post's links and all.
	 *
	 * @param WP_Post $entry     Entry.
	 * @param array[] $template  Parsed template blocks.
	 * @param bool    $is_pinned Whether the entry renders as pinned.
	 * @return bool
	 */
	public static function is_full_story( WP_Post $entry, array $template, bool $is_pinned ): bool {
		if ( $is_pinned && self::pinned_stack( $template ) ) {
			$has_group = (bool) array_filter( self::pinned_stack_groups( $template ), [ __CLASS__, 'is_breakout_entry' ] );
		} else {
			$has_group = self::has_breakout_entry( $template ) && ( ! $is_pinned || self::full_story_takes_pinned( $template ) );
		}

		return $has_group && null !== Breakout::get_published_breakout_url( $entry->ID );
	}

	/**
	 * Whether a parsed block is the pinned card, the entry group or the Full
	 * Story Entry group, which render per entry.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	public static function is_entry_group( array $block ): bool {
		return self::is_pinned_card( $block ) || self::is_regular_entry( $block ) || self::is_breakout_entry( $block );
	}

	/**
	 * Whether a parsed block is the pinned card.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_pinned_card( array $block ): bool {
		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			in_array( self::PINNED_CARD_CLASS, explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * Whether a parsed block is the Pinned group.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_pinned_stack( array $block ): bool {
		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			in_array( self::PINNED_STACK_CLASS, explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * Whether a parsed block is the summary card.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	public static function is_summary_card( array $block ): bool {
		return 'core/group' === ( $block['blockName'] ?? '' ) &&
			in_array( self::SUMMARY_CARD_CLASS, explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true );
	}

	/**
	 * The first summary card among parsed blocks, at any depth.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array|null The card, or null when they hold none.
	 */
	private static function summary_card( array $blocks ): ?array {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( self::is_summary_card( $block ) ) {
				return $block;
			}

			$card = self::summary_card( $block['innerBlocks'] ?? [] );

			if ( $card ) {
				return $card;
			}
		}

		return null;
	}

	/**
	 * Renders the summary card with the coverage's Summary as its post, as an
	 * entry renders, so its Post Title, Post Content and bound "Updated" line
	 * show the Summary. The card carries SUMMARY_ATTRIBUTE and the Summary's
	 * last edit, which the view script compares with each poll's. Without a
	 * Summary it renders an empty, hidden placeholder in its place, for a
	 * Summary a poll brings to take.
	 *
	 * @param array        $card          Parsed summary card.
	 * @param WP_Post|null $summary       The published Summary, or null.
	 * @param int          $coverage_id   Coverage term ID.
	 * @param string       $status        Coverage status.
	 * @param array        $parent_layout The Feed group's layout.
	 * @return string
	 */
	public static function render_summary_card( array $card, ?WP_Post $summary, int $coverage_id, string $status, array $parent_layout = [] ): string {
		if ( ! $summary ) {
			return sprintf( '<div class="%s" %s="0" hidden></div>', esc_attr( self::SUMMARY_CARD_CLASS ), self::SUMMARY_ATTRIBUTE );
		}

		global $post;

		$previous_post = $post;
		$post          = $summary; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::setup_entry_postdata( $summary );

		try {
			$html = self::render_as_entry(
				fn() => ( new WP_Block(
					$parent_layout ? array_merge( $card, [ 'parentLayout' => $parent_layout ] ) : $card,
					[
						'postId'   => $summary->ID,
						'postType' => $summary->post_type,
						Entry_Bindings::COVERAGE_ID_CONTEXT => $coverage_id,
						Entry_Bindings::COVERAGE_STATUS_CONTEXT => $status,
					]
				) )->render()
			);
		} finally {
			$post = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $previous_post );
		}

		$card_html = new WP_HTML_Tag_Processor( $html );

		if ( ! $card_html->next_tag() ) {
			return $html;
		}

		$card_html->set_attribute( self::SUMMARY_ATTRIBUTE, (string) $summary->ID );
		$card_html->set_attribute( 'data-modified-gmt', self::post_modified_gmt( $summary ) );
		$card_html->set_attribute( self::SUMMARY_UPDATED_ATTRIBUTE, Entry_Bindings::updated_text( $summary ) );

		return $card_html->get_updated_html();
	}

	/**
	 * The coverage's Summary for a poll reply: its ID, last edit and summary
	 * card, or null while the coverage has no published Summary. Every poll
	 * URL asks for it, so the rendered card is kept in the object cache
	 * (SUMMARY_CACHE_GROUP) until the Summary, the stored card, the coverage's
	 * status, the "Updated" line's clock-time form or the host page (Share
	 * links name it) changes, or any post or term changes: a content gate,
	 * which is a post, can start covering the Summary, and the coverage can be
	 * renamed. A lite page's poll gets its own card, with the clock time. A
	 * full page's card says how long ago as of its render, which the view
	 * script brings up to date as it shows the card.
	 *
	 * @param int    $coverage_id Coverage term ID.
	 * @param array  $stored      The stored summary card and the Feed's layout (see persist_block_config()).
	 * @param string $status      Coverage status.
	 * @return array{id: int, modified: string, updated: string, html: string}|null
	 */
	private static function summary_reply( int $coverage_id, array $stored, string $status ): ?array {
		$summary = Summary::get_published( $coverage_id );

		if ( ! $summary ) {
			return null;
		}

		$parent_layout = is_array( $stored['parentLayout'] ?? null ) ? $stored['parentLayout'] : [];
		$cache_key     = md5(
			(string) wp_json_encode(
				[
					$summary->ID,
					self::post_modified_gmt( $summary ),
					$stored['block'],
					$parent_layout,
					$status,
					Entry_Bindings::updated_text( $summary ),
					self::$poll_is_lite,
					get_locale(),
					self::$host_post_id,
					wp_cache_get_last_changed( 'posts' ),
					wp_cache_get_last_changed( 'terms' ),
				]
			)
		);
		$html          = wp_cache_get( $cache_key, self::SUMMARY_CACHE_GROUP );

		if ( ! is_string( $html ) ) {
			$render = static fn() => self::render_summary_card( $stored['block'], $summary, $coverage_id, $status, $parent_layout );
			$html   = self::$poll_is_lite ? Entry_Bindings::render_with_clock_time( $render ) : $render();

			wp_reset_postdata();
			wp_cache_set( $cache_key, $html, self::SUMMARY_CACHE_GROUP, DAY_IN_SECONDS );
		}

		return [
			'id'       => $summary->ID,
			'modified' => self::post_modified_gmt( $summary ),
			'updated'  => Entry_Bindings::updated_text( $summary ),
			'html'     => $html,
		];
	}

	/**
	 * The template's Pinned group, among its top-level blocks.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array|null The group, or null when the template has none.
	 */
	private static function pinned_stack( array $template ): ?array {
		foreach ( $template as $block ) {
			if ( is_array( $block ) && self::is_pinned_stack( $block ) ) {
				return $block;
			}
		}

		return null;
	}

	/**
	 * The pinned card and Full Story Entry groups the template's Pinned group
	 * holds.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function pinned_stack_groups( array $template ): array {
		$stack = self::pinned_stack( $template );

		return array_values( array_filter( is_array( $stack['innerBlocks'] ?? null ) ? $stack['innerBlocks'] : [], static fn( $block ) => is_array( $block ) && self::is_entry_group( $block ) ) );
	}

	/**
	 * Every group of the template that renders per entry: its top-level
	 * ones, then those its Pinned group holds.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function entry_groups( array $template ): array {
		return array_merge(
			array_values( array_filter( $template, static fn( $block ) => is_array( $block ) && self::is_entry_group( $block ) ) ),
			self::pinned_stack_groups( $template )
		);
	}

	/**
	 * A parsed block without the breakout links anywhere inside it, dropping
	 * any block they leave empty, as drop_empty_entry_buttons() does for
	 * Buttons once rendered.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function without_breakout_link( array $block ): array {
		$inner_blocks = [];

		foreach ( $block['innerBlocks'] ?? [] as $inner_block ) {
			if ( ! is_array( $inner_block ) || self::is_breakout_link( $inner_block ) ) {
				continue;
			}

			if ( ! empty( $inner_block['innerBlocks'] ) ) {
				$inner_block = self::without_breakout_link( $inner_block );

				if ( empty( $inner_block['innerBlocks'] ) ) {
					continue;
				}
			}

			$inner_blocks[] = $inner_block;
		}

		return self::sync_inner_content( $block, $inner_blocks );
	}

	/**
	 * The template without its Post Featured Images, for a card whose post
	 * has no featured image, so none shows the entry's own, or the first
	 * image in its text, and a column or group they leave empty goes too,
	 * leaving no hole where the image was.
	 *
	 * @param array[] $template Parsed template blocks.
	 * @return array[]
	 */
	private static function without_featured_images( array $template ): array {
		return self::map_template_blocks(
			$template,
			static function ( array $block, array $original ) {
				if ( 'core/post-featured-image' === ( $block['blockName'] ?? '' ) ) {
					return [];
				}

				$is_container = in_array( $block['blockName'] ?? '', [ 'core/group', 'core/column', 'core/columns' ], true );

				return $is_container && empty( $block['innerBlocks'] ) && ! empty( $original['innerBlocks'] ) ? [] : [ $block ];
			}
		);
	}

	/**
	 * Whether a parsed block links to the entry's breakout post: a button
	 * whose link is bound to it, the Breakout Post Link block, or the "Read more"
	 * paragraph.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_breakout_link( array $block ): bool {
		$binding = $block['attrs']['metadata']['bindings']['url'] ?? [];

		return 'newspack-rolling-coverage/breakout-post-link' === ( $block['blockName'] ?? '' ) || Entry_Bindings::is_read_more_paragraph( $block ) || (
			'core/button' === ( $block['blockName'] ?? '' ) &&
			is_array( $binding ) &&
			Entry_Bindings::SOURCE_NAME === ( $binding['source'] ?? '' ) &&
			'breakoutUrl' === ( $binding['args']['key'] ?? '' )
		);
	}

	/**
	 * Maps parsed blocks, each to any number of replacements, keeping every
	 * parent's inner content in step with its inner blocks.
	 *
	 * Inner blocks are mapped before the block holding them.
	 *
	 * @param array[]  $blocks Parsed blocks.
	 * @param callable $map    Returns the blocks that replace the one given, which
	 *                         it gets with its inner blocks mapped, then as it was.
	 * @return array[]
	 */
	private static function map_template_blocks( array $blocks, callable $map ): array {
		$mapped = [];

		foreach ( $blocks as $original ) {
			if ( ! is_array( $original ) ) {
				continue;
			}

			$block = $original;

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block = self::sync_inner_content( $block, self::map_template_blocks( $block['innerBlocks'], $map ) );
			}

			foreach ( $map( $block, $original ) as $replacement ) {
				$mapped[] = $replacement;
			}
		}

		return $mapped;
	}

	/**
	 * A parsed block with new inner blocks, its inner content keeping one
	 * placeholder per inner block. Placeholders beyond the new count go, and
	 * extra ones are added before the closing markup.
	 *
	 * @param array   $block        Parsed block.
	 * @param array[] $inner_blocks New inner blocks.
	 * @return array
	 */
	private static function sync_inner_content( array $block, array $inner_blocks ): array {
		$content = [];
		$wanted  = count( $inner_blocks );
		$placed  = 0;

		foreach ( $block['innerContent'] ?? [] as $chunk ) {
			if ( null === $chunk ) {
				if ( $placed < $wanted ) {
					$content[] = null;
					++$placed;
				}

				continue;
			}

			$content[] = $chunk;
		}

		if ( $placed < $wanted ) {
			$closing = is_string( end( $content ) ) ? array_pop( $content ) : null;
			$content = array_merge( $content, array_fill( 0, $wanted - $placed, null ) );

			if ( null !== $closing ) {
				$content[] = $closing;
			}
		}

		$block['innerBlocks']  = array_values( $inner_blocks );
		$block['innerContent'] = $content;

		return $block;
	}

	/**
	 * Stores the entry template plus the block's ad settings in the options
	 * table and returns a hash key identifying that exact combination. A
	 * capped feed's config also holds how many entries it shows, and a grid
	 * Feed's its layout, so polled entries take their place in the grid.
	 *
	 * @param int   $coverage_id  Coverage term ID.
	 * @param array $template     Per-entry inner-block template.
	 * @param bool  $ads_enabled  The block's own Enable Ads toggle.
	 * @param int   $ads_interval Show an ad after every N entries.
	 * @param int   $latest_count How many entries a capped feed shows; 0 when not capped.
	 * @param array $feed_layout  The Feed group's layout.
	 * @param array $summary_card The layout's summary card, for polls to show the Summary in; null for none.
	 * @return string Hash key identifying this config.
	 */
	private static function persist_block_config( int $coverage_id, array $template, bool $ads_enabled, int $ads_interval, int $latest_count = 0, array $feed_layout = [], ?array $summary_card = null ): string {
		$config = [
			'template'    => $template,
			'adsEnabled'  => $ads_enabled,
			'adsInterval' => $ads_interval,
		];

		if ( $latest_count ) {
			$config['latestOnly']  = true;
			$config['latestCount'] = $latest_count;
		}

		if ( 'grid' === ( $feed_layout['type'] ?? '' ) ) {
			$config['feedLayout'] = $feed_layout;
		}

		if ( $summary_card ) {
			$config['summaryCard'] = [
				'block'        => $summary_card,
				'parentLayout' => $feed_layout,
			];
		}

		$hash       = substr( md5( wp_json_encode( $config ) ), 0, 12 );
		$option_key = self::TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $hash;

		if ( false === get_option( $option_key ) ) {
			update_option( $option_key, $config, false );
			delete_option( self::LEGACY_TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $hash );
		}

		// Pages still in the page cache poll with an older config's key, and
		// one coverage can show several layouts at once. Only the most recent
		// configs are kept so the options table stays bounded. The list is
		// written only when its membership changes or the next config to drop
		// is rendered again, since every term meta write flushes the site's
		// term query caches.
		$meta_key = 'rolling_coverage_template_hashes';
		$hashes   = get_term_meta( $coverage_id, $meta_key, true );
		$hashes   = is_array( $hashes ) ? array_values( $hashes ) : [];

		if ( ! in_array( $hash, $hashes, true ) ) {
			$hashes[] = $hash;
		} elseif ( count( $hashes ) >= self::CONFIGS_KEPT && $hashes[0] === $hash ) {
			array_shift( $hashes );
			$hashes[] = $hash;
		} else {
			return $hash;
		}

		foreach ( array_splice( $hashes, 0, max( 0, count( $hashes ) - self::CONFIGS_KEPT ) ) as $old_hash ) {
			delete_option( self::TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $old_hash );
			delete_option( self::LEGACY_TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $old_hash );
		}

		update_term_meta( $coverage_id, $meta_key, $hashes );

		return $hash;
	}

	/**
	 * Loads a persisted block config (entry template + ad settings) by
	 * coverage ID and hash key. An empty key loads the defaults. The stored
	 * template and summary card take the author blocks the site renders now
	 * (with_site_author_blocks()), so a page cached while newspack-plugin
	 * was active keeps its bylines in polls and load more after it goes, and
	 * the template's core avatars are marked as the layout's own again.
	 *
	 * @param int    $coverage_id  Coverage term ID.
	 * @param string $template_key Hash returned by persist_block_config().
	 * @return array{template: array[], adsEnabled: bool, adsInterval: int, latestOnly?: bool, latestCount?: int, feedLayout?: array, summaryCard?: array}|null Null when the key names no config stored for the coverage, pruned or never stored.
	 */
	private static function load_block_config( int $coverage_id, string $template_key ): ?array {
		$defaults = [
			'adsEnabled'  => true,
			'adsInterval' => 4,
		];

		if ( ! $template_key ) {
			return array_merge( [ 'template' => self::default_entry_template() ], $defaults );
		}

		$option_key = self::TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $template_key;
		$config     = get_option( $option_key );

		if ( false === $config ) {
			$legacy_key = self::LEGACY_TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . $template_key;
			$config     = get_option( $legacy_key );

			if ( is_array( $config ) && isset( $config['template'] ) ) {
				if ( update_option( $option_key, $config, false ) ) {
					delete_option( $legacy_key );
				}
			}
		}

		if ( ! is_array( $config ) || ! isset( $config['template'] ) ) {
			return null;
		}

		$config['template'] = self::with_layout_avatars_marked( self::with_site_author_blocks( (array) $config['template'] ) );

		if ( is_array( $config['summaryCard']['block'] ?? null ) ) {
			$config['summaryCard']['block'] = self::with_site_author_blocks( [ $config['summaryCard']['block'] ] )[0];
		}

		return wp_parse_args( $config, $defaults );
	}

	/**
	 * Whether ads are disabled for a coverage, regardless of any block's own
	 * Enable Ads toggle.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return bool Whether ads are disabled for the coverage.
	 */
	private static function is_coverage_ads_disabled( int $coverage_id ): bool {
		return (bool) get_term_meta( $coverage_id, Taxonomy::ADS_DISABLED_META_KEY, true );
	}

	/**
	 * Deletes all persisted entry-template options for a coverage when it is deleted.
	 *
	 * @param int    $term_id  Term ID of the deleted coverage.
	 * @param int    $tt_id    Term taxonomy ID (unused).
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function delete_coverage_template_options( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( Taxonomy::TAXONOMY_SLUG !== $taxonomy ) {
			return;
		}

		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( self::TEMPLATE_OPTION_PREFIX . $term_id . '_' ) . '%',
				$wpdb->esc_like( self::LEGACY_TEMPLATE_OPTION_PREFIX . $term_id . '_' ) . '%'
			)
		);
	}

	/**
	 * Set up an entry's post data the way a loop sets up its posts, so
	 * plugins that treat a post in a loop as part of a listing treat the
	 * feed's entries that way too. Callers make the entry the global post
	 * first.
	 *
	 * Newspack's content gate is why. For any post but the article being
	 * read, it puts its teaser in place of a gated post's body only when the
	 * post is set up in a loop; set up any other way, the post keeps its
	 * body. Entries reach every reader alike, through cached pages and
	 * public, cached REST replies, so a gated entry has to render as its
	 * teaser.
	 *
	 * The loop is the feed's own rather than the main query, whose loop state
	 * belongs to the page. Where the gate stands aside, loop or not,
	 * withhold_gated_entry() covers the rendered content.
	 *
	 * @param WP_Post $entry Entry post.
	 */
	public static function setup_entry_postdata( WP_Post $entry ): void {
		$loop              = new WP_Query();
		$loop->in_the_loop = true;
		$loop->setup_postdata( $entry );
	}

	/**
	 * A gated entry's teaser in place of its rendered content, wherever the
	 * block renders it.
	 *
	 * Where Newspack's content gate runs, the loop setup (see
	 * setup_entry_postdata()) is enough, and this hands back the teaser the
	 * gate already put in place. It matters where the gate stands aside for
	 * the whole request: WooCommerce's account, cart and checkout pages, which
	 * a feed placed site-wide renders on too, and syndication feeds, which the
	 * gate leaves to its feed setting. That setting judges each feed item, the
	 * host post, not the entries its feed lists, so entry_teaser() applies it
	 * to entries.
	 *
	 * The teaser is the one Newspack lists the entry with for a signed-out
	 * reader, since the feed is the same for everyone. It replaces the
	 * rendered content rather than the entry's post_content because core's
	 * Post Excerpt block reads the entry by ID, not through the post set up.
	 * Priority 999 is where Newspack swaps a gated post's content, after the
	 * content filters, so the finished teaser isn't run through them again.
	 *
	 * @param string $content The entry's rendered content.
	 * @return string
	 */
	public static function withhold_gated_entry( $content ) {
		if ( 0 === self::$entry_render_depth ) {
			return $content;
		}

		$entry = get_post();

		if ( ! $entry instanceof WP_Post || Post_Type::CPT_SLUG !== $entry->post_type ) {
			return $content;
		}

		$teaser = self::entry_teaser( $entry );

		return null === $teaser ? $content : $teaser;
	}

	/**
	 * What the feed shows of a gated entry: Newspack's listing teaser, or null
	 * for an entry no gate covers. In a syndication feed it follows the gate's
	 * feed setting too: null when the site or the feed includes restricted
	 * articles in full. A feed set to remove restricted articles keeps the
	 * host post unless a gate covers it too, so its gated entries show their
	 * teasers there. Newspack before 6.53.0 has no listing teaser, so entries
	 * stay whole.
	 *
	 * @param WP_Post $entry Entry post.
	 * @return string|null
	 */
	private static function entry_teaser( WP_Post $entry ): ?string {
		if ( ! class_exists( '\Newspack\Content_Gate' ) || ! method_exists( '\Newspack\Content_Gate', 'get_teaser_outside_article' ) ) {
			return null;
		}

		if (
			is_feed() &&
			class_exists( '\Newspack\Content_Gate_Advanced_Settings' ) &&
			method_exists( '\Newspack\Content_Gate_Advanced_Settings', 'get_feed_restriction_mode' ) &&
			'off' === \Newspack\Content_Gate_Advanced_Settings::get_feed_restriction_mode(
				[
					'query' => $GLOBALS['wp_query'] ?? null,
					'post'  => $entry,
				]
			)
		) {
			return null;
		}

		return \Newspack\Content_Gate::get_teaser_outside_article( $entry );
	}

	/**
	 * Renders a single entry against the supplied per-entry template. An
	 * entry whose breakout post is published points to that post (see
	 * Breakout_Card): through the layout's Full Story Entry group when it
	 * has one and the entry is unpinned or the group takes pinned entries
	 * (see is_full_story()), whose blocks show the post's
	 * title, summary and featured image, and whose Post Featured Images go
	 * when the post has none, along with a column or group they leave empty;
	 * in a compact layout, as the post's title and summary, titled when the
	 * post is, whether or not the entry is. Otherwise the entry shows its
	 * own text, and its links to the post. Where the post's card or summary
	 * takes the place of the entry's text, the archived entry's notice, which
	 * speaks of that text, doesn't show.
	 *
	 * The entry carries its date in GMT (data-date-gmt), the date load more
	 * pages by rather than the moment it went out
	 * (Post_Type::get_entry_published_gmt()), so the view script can put an
	 * entry unpinned while the page is open where load more lists it. A
	 * pinned entry also carries its last edit in GMT (data-modified-gmt), so
	 * the view script can keep pinned entries in the order a fresh page
	 * lists them as polls bring edits.
	 *
	 * @global WP_Post $post Global post object, temporarily swapped to the
	 *                       entry for the duration of this render and
	 *                       restored to its previous value afterwards.
	 *
	 * @param WP_Post  $entry          Entry post object.
	 * @param array[]  $template       Per-entry inner-block template, as returned
	 *                                 by get_entry_template().
	 * @param string   $arrival        How the entry first reaches the client:
	 *                                 'initial', 'poll', or 'load_more'. Stamped as
	 *                                 data-arrival for frontend entry-seen tracking.
	 * @param bool     $is_last        Whether no entry can load after this one.
	 * @param bool     $is_linked      Whether the page's link names this entry.
	 * @param bool     $is_capped      Whether the entry shows in a capped feed:
	 *                                 rendered as unpinned whatever its pinned
	 *                                 state, and with no anchor id, so links to
	 *                                 the entry land on the coverage page.
	 * @param array    $feed_layout    The Feed group's layout. In a grid Feed,
	 *                                 the entry takes the grid placement set on
	 *                                 the group it renders (see place_in_grid()).
	 * @param int      $coverage_id    The coverage the entry renders in, whose
	 *                                 first pinned entry shown as the pinned
	 *                                 card takes the card's grid placement.
	 * @param int|null $lead_pinned_id That coverage's first pinned entry shown
	 *                                 as the pinned card, 0 for none, when the
	 *                                 caller already knows it; looked up when
	 *                                 null.
	 * @param array    $column_rule    The pinned card's top border, for an
	 *                                 unpinned entry heading the entries beside
	 *                                 the card to carry in place of its own
	 *                                 (see column_rules()).
	 * @return string Rendered HTML for the entry.
	 */
	public static function render_entry( WP_Post $entry, array $template, string $arrival = 'initial', bool $is_last = false, bool $is_linked = false, bool $is_capped = false, array $feed_layout = [], int $coverage_id = 0, ?int $lead_pinned_id = null, array $column_rule = [] ): string {
		$is_pinned     = ! $is_capped && Post_Type::is_pinned( $entry->ID );
		$is_full_story = self::is_full_story( $entry, $template, $is_pinned );
		$kind          = self::for_entry_kind( $template, $is_pinned, $is_full_story );
		$shows_text    = ! $is_full_story && self::holds_block( $kind, static fn( array $block ) => 'core/post-content' === ( $block['blockName'] ?? '' ) );
		$card          = $shows_text ? null : Breakout_Card::for_entry( $entry->ID, self::holds_block( $kind, static fn( array $block ) => 'core/post-excerpt' === ( $block['blockName'] ?? '' ) ) );

		[ $template, $cell_classes, $leads_column ] = self::place_in_grid(
			$template,
			$feed_layout,
			$is_pinned && ! $is_full_story,
			static fn() => $entry->ID === ( $lead_pinned_id ?? self::first_pinned_entry_id( $coverage_id, $template ) ),
			$is_full_story
		);

		$heads_column = $column_rule && ! $is_pinned;

		if ( $heads_column ) {
			$template = array_map(
				static fn( $block ) => is_array( $block ) && ( self::is_regular_entry( $block ) || self::is_breakout_entry( $block ) ) ? self::with_top_border( $block, $column_rule ) : $block,
				$template
			);
		}

		$template = self::shape_entry_template(
			self::drop_fixed_template_dates( $template ),
			$is_pinned,
			$is_pinned && null !== Breakout::get_published_breakout_url( $entry->ID ),
			$is_last,
			$is_full_story
		);

		if ( $is_full_story && null !== $card && 0 === $card['image_id'] ) {
			$template = self::without_featured_images( $template );
		}

		// Core blocks cannot show alternative bylines; preserve Newspack's blocks only when they have one to display.
		if ( self::holds_block( $template, static fn( array $block ) => self::is_author_block( $block ) ) && self::is_bot_authored( $entry->ID ) ) {
			$template = self::without_author_blocks( $template, true, true, false, self::has_alternative_byline( $entry->ID ) );
		}

		if ( ( null === $card || '' === $card['title'] ) && ! self::has_title( $entry ) ) {
			$template = self::with_centered_title_rows( $template );
		}

		// A title from a Slack message is the first line the reporter typed,
		// so a layout without titles shows it: above the content, or as the
		// excerpt when the entry has no words of its own or its excerpt comes
		// out empty, as behind a gate with no free preview. Both filters act
		// only at this entry's own depth, so a feed placed in its content
		// isn't headed by it. The heading goes on after an archived entry's
		// notice and collapsed content wrap the content, so it sits above
		// them, where a layout's own title would.
		$message_title = null === $card && ! self::holds_post_title( $template ) ? self::message_title( $entry ) : '';
		$own_depth     = self::$entry_render_depth + 1;
		$title_heading = static fn( string $block_content ): string => self::$entry_render_depth === $own_depth
			? sprintf( '<h%1$d class="wp-block-heading">%2$s</h%1$d>', self::MESSAGE_TITLE_HEADING_LEVEL, $message_title ) . $block_content
			: $block_content;
		$title_excerpt = static fn( $excerpt, $excerpt_post = null ) => self::$entry_render_depth === $own_depth && is_string( $excerpt ) && get_post( $excerpt_post ) instanceof WP_Post && get_post( $excerpt_post )->ID === $entry->ID
			&& ( '' === trim( wp_strip_all_tags( $excerpt ) ) || ( '' === trim( $entry->post_excerpt ) && ! Entry_Bindings::has_words_of_its_own( $entry ) ) )
			? $message_title
			: $excerpt;

		if ( '' !== $message_title ) {
			add_filter( 'render_block_core/post-content', $title_heading, 11 );
			add_filter( 'get_the_excerpt', $title_excerpt, 12, 2 );
		}

		global $post;

		$previous_post          = $post;
		$was_ignoring_pinning   = self::$ignoring_pinning;
		$post                   = $entry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::$ignoring_pinning = $is_capped;
		self::setup_entry_postdata( $entry );

		$is_archived = null === $card && Archive_Mode::is_entry_archived( $entry->ID );
		if ( $is_archived ) {
			add_filter( 'render_block_core/post-content', [ __CLASS__, 'render_archived_entry_content' ] );
		}

		$render = fn() => self::render_as_entry(
			fn() => ( new WP_Block(
				[
					'blockName'    => null,
					'attrs'        => [],
					'innerBlocks'  => $template,
					'innerHTML'    => '',
					'innerContent' => array_fill( 0, count( $template ), null ),
				],
				[
					'postId'   => $entry->ID,
					'postType' => $entry->post_type,
				]
			) )->render( [ 'dynamic' => false ] )
		);

		try {
			$entry_content = null !== $card
				? Breakout_Card::render( $entry->ID, $card, self::holds_post_title( $template ), $render, ! $is_full_story )
				: $render();
		} finally {
			if ( $is_archived ) {
				remove_filter( 'render_block_core/post-content', [ __CLASS__, 'render_archived_entry_content' ] );
			}

			if ( '' !== $message_title ) {
				remove_filter( 'render_block_core/post-content', $title_heading, 11 );
				remove_filter( 'get_the_excerpt', $title_excerpt, 12 );
			}

			$post                   = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			self::$ignoring_pinning = $was_ignoring_pinning;
			setup_postdata( $previous_post );
		}

		if ( $is_pinned && ! Entry_Bindings::has_pinned_label( $template ) ) {
			$entry_content = '<span class="newspack-rolling-coverage-pinned-status">' . esc_html__( 'Pinned', 'newspack-rolling-coverage' ) . '</span>' . $entry_content;
		}

		$post_classes = implode( ' ', get_post_class( array_merge( [ self::MARKUP_PREFIX . '-entry', 'wp-block-post' ], $cell_classes ), $entry ) );

		$html = sprintf(
			'<article%1$s class="%3$s" data-entry-id="%2$d" data-entry-slug="%6$s" data-arrival="%5$s" data-date-gmt="%10$s"%7$s%8$s%9$s>%4$s</article>',
			$is_capped ? '' : sprintf( ' id="%s-entry-%d"', self::MARKUP_PREFIX, $entry->ID ),
			$entry->ID,
			esc_attr( $post_classes ),
			$entry_content,
			esc_attr( $arrival ),
			esc_attr( $entry->post_name ),
			$is_pinned ? sprintf( ' data-pinned data-modified-gmt="%s"', esc_attr( self::post_modified_gmt( $entry ) ) ) : '',
			$is_linked ? ' data-linked' : '',
			( $leads_column ? ' data-leads-column' : '' ) . ( $heads_column ? ' data-heads-column' : '' ),
			esc_attr( self::post_date_gmt( $entry ) )
		);

		return $html;
	}

	/**
	 * The notice above an individually archived entry's content, in the site's
	 * own name for entries when it sets one.
	 *
	 * @return string
	 */
	private static function archived_entry_notice_text(): string {
		$singular = Entry_Name::word( 1 );

		if ( '' !== $singular ) {
			return sprintf(
				/* translators: 1: the site's own name for one liveblog entry, as it reads mid-sentence; its grammatical gender is unknown. 2: the same name for several entries. */
				__( 'This %1$s is now out of date compared to newer %2$s, but is preserved as it originally appeared.', 'newspack-rolling-coverage' ),
				esc_html( $singular ),
				esc_html( Entry_Name::word( 2 ) )
			);
		}

		return __( 'This entry is now out of date compared to newer entries, but is preserved as it originally appeared.', 'newspack-rolling-coverage' );
	}

	/**
	 * Renders the notice shown above an individually archived entry's content.
	 *
	 * @return string Rendered HTML.
	 */
	public static function render_archived_entry_notice(): string {
		$text = apply_filters(
			'newspack_rolling_coverage_entry_archived_notice',
			self::archived_entry_notice_text()
		);

		return sprintf(
			'<p class="%s-entry-archived-notice">%s</p>',
			self::MARKUP_PREFIX,
			wp_kses_post( $text )
		);
	}

	/**
	 * Prepends the archived-entry notice and collapses the content into a
	 * `<details>` element, with a one-line summary clipped by CSS.
	 *
	 * @param string $block_content The block's rendered HTML.
	 * @return string The notice plus the (possibly collapsed) content.
	 */
	public static function render_archived_entry_content( string $block_content ): string {
		$plain_text = wp_strip_all_tags( $block_content );
		$summary    = wp_trim_words( $plain_text, self::ARCHIVED_ENTRY_SUMMARY_WORD_CAP, '' );

		$content = $summary === $plain_text
			? $block_content
			: sprintf(
				'<details class="%1$s-archived-entry-content"><summary>%2$s</summary>%3$s</details>',
				self::MARKUP_PREFIX,
				$summary,
				$block_content
			);

		return self::render_archived_entry_notice() . $content;
	}

	/**
	 * Returns the host page's post ID, captured at the start of
	 * render_block() before entry rendering swaps the global $post.
	 *
	 * @return int Host page post ID, or 0 if not in a render context.
	 */
	public static function get_host_post_id(): int {
		return self::$host_post_id;
	}

	/**
	 * Whether the feed is on its host post's own page. Elsewhere, such as in
	 * a homepage widget, the host post is one the page lists.
	 *
	 * @return bool
	 */
	private static function is_on_host_page(): bool {
		return self::$host_post_id && is_singular() && get_queried_object_id() === self::$host_post_id;
	}

	/**
	 * The key a host post's own page carries, and sends with requests for
	 * later entries, to show that its reader could open that page. It's the
	 * same for every reader, so they still share poll URLs.
	 *
	 * @param int $host_post_id The host post.
	 * @return string
	 */
	private static function host_key( int $host_post_id ): string {
		return wp_hash( 'newspack_rolling_coverage_host_page|' . $host_post_id );
	}

	/**
	 * Whether the feed rendering right now is capped.
	 *
	 * @return bool
	 */
	public static function is_rendering_capped_feed(): bool {
		return self::$is_capped_feed;
	}

	/**
	 * Raw GMT creation date string for a post (Y-m-d H:i:s).
	 *
	 * @param WP_Post $post Post object.
	 * @return string GMT timestamp in Y-m-d H:i:s format.
	 */
	private static function post_date_gmt( WP_Post $post ): string {
		return $post->post_date_gmt;
	}

	/**
	 * Raw GMT last-modified string for a post (Y-m-d H:i:s).
	 *
	 * @param WP_Post $post Post object.
	 * @return string GMT timestamp in Y-m-d H:i:s format.
	 */
	private static function post_modified_gmt( WP_Post $post ): string {
		return $post->post_modified_gmt;
	}

	/**
	 * Where load more continues after an entry: `{id}:{post_date_gmt}`.
	 *
	 * @param WP_Post $entry The last entry shown.
	 * @return string
	 */
	private static function load_more_bound( WP_Post $entry ): string {
		return $entry->ID . ':' . self::post_date_gmt( $entry );
	}

	/**
	 * Where load more starts for a page that shows only pinned entries: above
	 * every entry. The page lists its pinned entries first, so it can leave
	 * out entries dated after its last one. Load more lists them all by
	 * date, and the view script skips the pinned entries the page already
	 * shows.
	 *
	 * A bare date a minute past the render is above every published entry:
	 * WordPress schedules a post dated a minute or more ahead rather than
	 * publishing it. Taking the newest entry's date instead would pick it by
	 * the local time FEED_ORDER sorts on, which can miss the newest GMT date
	 * in the hour a DST change repeats.
	 *
	 * @return string
	 */
	private static function load_more_top_bound(): string {
		return gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS );
	}

	/**
	 * Reads a load-more bound. A bare date, with no entry, continues below
	 * the whole of its second.
	 *
	 * @param string $before Bound the page sent.
	 * @return array{0: string, 1: int} The date, and the entry ID that ties in its second continue below, or 0.
	 */
	private static function parse_load_more_bound( string $before ): array {
		if ( preg_match( '/^(\d+):(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/', $before, $parts ) ) {
			return [ $parts[2], (int) $parts[1] ];
		}

		return [ $before, 0 ];
	}

	/**
	 * Query arguments for the entries load more lists after a bound, in
	 * FEED_ORDER. The render uses them too, to hold the entries a page leaves
	 * out in its cursor, so the two agree on where a page stops.
	 *
	 * @param string $before Load-more bound.
	 * @return array WP_Query arguments.
	 */
	private static function load_more_args( string $before ): array {
		[ $before_gmt, $before_id ] = self::parse_load_more_bound( $before );

		return [
			'date_query'              => [
				[
					'column'    => 'post_date_gmt',
					'before'    => self::gmt_date_bound( $before_gmt ),
					'inclusive' => $before_id > 0,
				],
			],
			'orderby'                 => self::FEED_ORDER,
			self::LOAD_MORE_BOUND_VAR => $before_id > 0 ? [ $before_gmt, $before_id ] : null,
		];
	}

	/**
	 * Leaves out of a load-more query the entries published in its bound's
	 * second that FEED_ORDER lists at or above the bound's entry, which the
	 * page already shows.
	 *
	 * @param string   $where WHERE clause.
	 * @param WP_Query $query The query.
	 * @return string
	 */
	public static function load_more_bound_where( string $where, WP_Query $query ): string {
		$bound = $query->get( self::LOAD_MORE_BOUND_VAR );

		if ( ! is_array( $bound ) ) {
			return $where;
		}

		global $wpdb;

		return $where . $wpdb->prepare( " AND NOT ( {$wpdb->posts}.post_date_gmt = %s AND {$wpdb->posts}.ID >= %d )", $bound[0], $bound[1] );
	}

	/**
	 * Writes a coverage's marker into its entry queries' SQL, as a comment,
	 * for caches that key a query's result on its SQL alone, such as the
	 * Advanced Post Cache that WordPress.com and Atomic sites run. It reads
	 * its cache generation while WordPress loads, before the marker, so it
	 * needs the marker in the SQL to keep a result per marker (see
	 * coverage_entries_args()).
	 *
	 * @param string   $where WHERE clause.
	 * @param WP_Query $query The query.
	 * @return string
	 */
	public static function marker_where( string $where, WP_Query $query ): string {
		$marker = (string) $query->get( Poll_Cursor::MARKER_QUERY_VAR );

		if ( '' === $marker ) {
			return $where;
		}

		return $where . ' /* ' . Poll_Cursor::MARKER_QUERY_VAR . ' ' . absint( $marker ) . ' */';
	}

	/**
	 * Register the dedicated REST route used for both polling (cursor) and
	 * pagination (before), plus the lightweight editor-only preview route
	 * (see get_entries_preview()).
	 */
	public static function register_routes() {
		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<term_id>\d+)/entries',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'get_entries' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'term_id'      => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_term_id' ],
					],
					'template_key' => [
						'required' => true,
						'type'     => 'string',
					],
					'cursor'       => [
						'type' => 'string',
					],
					'before'       => [
						'type' => 'string',
					],
					'per_page'     => [
						'type' => 'integer',
					],
					'host_post_id' => [
						'type' => 'integer',
					],
					'on_host_page' => [
						'description' => __( 'Whether the feed is on the page of the post in host_post_id, so that post\'s ad settings apply.', 'newspack-rolling-coverage' ),
						'type'        => 'boolean',
						'default'     => false,
					],
					'host_key'     => [
						'description' => __( 'The key the page of the post in host_post_id carries, so ads can send that post\'s targeting.', 'newspack-rolling-coverage' ),
						'type'        => 'string',
					],
					'entry_offset' => [
						'type'    => 'integer',
						'default' => 0,
					],
					'skip_pinned'  => [
						'type'    => 'boolean',
						'default' => false,
					],
					'polled_count' => [
						'type'    => 'integer',
						'default' => 0,
					],
					'latest'       => [
						'description' => __( 'How many entries a capped feed shows, so a Lite or empty-key request stays capped without a stored config.', 'newspack-rolling-coverage' ),
						'type'        => 'integer',
						'minimum'     => 1,
					],
					'lite'         => [
						'description' => __( 'Whether a Lite Site page asks, so entries come as text, as that page renders them.', 'newspack-rolling-coverage' ),
						'type'        => 'boolean',
						'default'     => false,
					],
					'recent'       => [
						'description' => __( 'Whether a page asks for the coverage\'s recent changes rather than those after its own cursor, so every reader of the page asks the same URL.', 'newspack-rolling-coverage' ),
						'type'        => 'boolean',
						'default'     => false,
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<term_id>\d+)/entries-preview',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'get_entries_preview' ],
				'permission_callback' => [ __CLASS__, 'can_preview_entries' ],
				'args'                => [
					'term_id'     => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_term_id' ],
					],
					'per_page'    => [
						'type' => 'integer',
					],
					'latest_only' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
	}

	/**
	 * Permission check for the editor-only entries-preview route.
	 *
	 * @return bool Whether the current user can edit posts.
	 */
	public static function can_preview_entries() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * REST callback: returns the IDs (and post type) of up to `per_page` of a
	 * coverage's current published entries, newest first, for the block
	 * editor's per-entry template preview. `per_page` goes one past the
	 * largest page, so the editor can ask for a page and one more entry to
	 * tell whether more would load. Unless `latest_only` is set, the
	 * coverage's published Summary leads the list as `{ id, type, author,
	 * summary: true }`, outside `per_page`, for the summary card's preview.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entries_preview( WP_REST_Request $request ) {
		$params  = $request->get_params();
		$term_id = (int) ( $params['term_id'] ?? 0 );

		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY_SLUG ) ) {
			return new WP_Error(
				'rolling_coverage_coverage_not_found',
				__( 'Liveblog not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		$per_page    = min( max( 1, (int) ( $params['per_page'] ?? 20 ) ), self::PER_PAGE_MAX + 1 );
		$latest_only = rest_sanitize_boolean( $params['latest_only'] ?? false );

		$query_args = [
			'post_type'           => Post_Type::CPT_SLUG,
			'post_status'         => 'publish',
			'tax_query'           => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[
					'taxonomy' => Taxonomy::TAXONOMY_SLUG,
					'field'    => 'term_id',
					'terms'    => $term_id,
				],
			],
			'orderby'             => self::FEED_ORDER,
			'posts_per_page'      => $per_page,
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'fields'              => 'ids',
		];

		if ( $latest_only ) {
			$query_args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;
		}

		$query = new WP_Query( $query_args );

		update_meta_cache( 'post', $query->posts );
		_prime_post_caches( $query->posts, false, false );
		update_post_author_caches( array_map( 'get_post', $query->posts ) );
		self::prime_breakout_posts( array_filter( array_map( 'get_post', $query->posts ) ) );

		$entries = array_map( fn( $id ) => self::map_entry_preview( $id, $latest_only ), $query->posts );
		$summary = $latest_only ? null : Summary::get_published( $term_id );

		if ( $summary ) {
			array_unshift(
				$entries,
				[
					'id'      => $summary->ID,
					'type'    => Post_Type::CPT_SLUG,
					'author'  => (int) $summary->post_author,
					'summary' => true,
				] + self::read_only_authors( $summary->ID )
			);
		}

		return new WP_REST_Response( $entries );
	}

	/**
	 * Load the published breakout posts of entries, with their meta and
	 * terms, and then their featured images, in one go each, so each card's
	 * lookups hit the cache: permalinks with a category in them, and the
	 * content gate summarizing a post, read the terms. Does nothing for
	 * entries without a breakout.
	 *
	 * @param WP_Post[] $entries Entries about to render.
	 */
	public static function prime_breakout_posts( array $entries ): void {
		$ids = [];

		foreach ( $entries as $entry ) {
			$id = (int) get_post_meta( $entry->ID, Breakout::ENTRY_BREAKOUT_POST_ID_META, true );

			if ( $id ) {
				$ids[] = $id;
			}
		}

		if ( ! $ids ) {
			return;
		}

		$ids = array_unique( $ids );
		_prime_post_caches( $ids, true, true );

		$thumbnail_ids = array_filter( array_map( static fn( $id ) => (int) get_post_meta( $id, '_thumbnail_id', true ), $ids ) );

		if ( $thumbnail_ids ) {
			_prime_post_caches( array_unique( $thumbnail_ids ), false, true );
		}
	}

	/**
	 * Reduces a post ID to the bare `{ id, type, pinned, hasBreakout, hasTitle,
	 * isBotAuthored, hasAlternativeByline, fallbackTitle, author, breakout }` shape the editor preview needs,
	 * for get_entries_preview(). `author` lets the editor load the authors
	 * together with the entries, and an entry the user can't edit also carries
	 * `authorInfo` (see read_only_authors()). `fallbackTitle` holds the opening words an
	 * untitled entry shows as a title carrying Entry_Bindings::ENTRY_LINK_CLASS,
	 * and is empty for a titled one. `breakout` describes the entry's
	 * published breakout post (see breakout_preview()).
	 *
	 * @param int  $id          Entry post ID.
	 * @param bool $ignore_pins Whether to report the entry as unpinned, as a capped feed does.
	 * @return array{id: int, type: string, pinned: bool, hasBreakout: bool, hasTitle: bool, isBotAuthored: bool, hasAlternativeByline: bool, fallbackTitle: string, author: int, breakout: array|null, authorInfo?: array}
	 */
	private static function map_entry_preview( int $id, bool $ignore_pins = false ): array {
		$entry     = get_post( $id );
		$has_title = self::has_title( $entry );
		$is_bot    = self::is_bot_authored( $id );

		return [
			'id'                   => $id,
			'type'                 => Post_Type::CPT_SLUG,
			'pinned'               => ! $ignore_pins && Post_Type::is_pinned( $id ),
			'hasBreakout'          => null !== Breakout::get_published_breakout_url( $id ),
			'hasTitle'             => $has_title,
			'isBotAuthored'        => $is_bot,
			'hasAlternativeByline' => $is_bot && self::has_alternative_byline( $id ),
			'fallbackTitle'        => $has_title ? '' : Entry_Bindings::get_fallback_title( $entry ),
			'author'               => (int) $entry->post_author,
			'breakout'             => self::breakout_preview( $id ),
		] + self::read_only_authors( $id );
	}

	/**
	 * Who an entry credits, co-authors included, for the editor to preview an
	 * entry the current user can't edit. The entry's own REST response gives
	 * the Newspack author blocks this only when the user can edit it.
	 *
	 * @param int $id Entry post ID.
	 * @return array{authorInfo?: array} Empty when the user can edit the entry or Newspack isn't there.
	 */
	private static function read_only_authors( int $id ): array {
		if ( current_user_can( 'edit_post', $id ) || ! is_callable( [ '\\Newspack\\Author_Rest_Fields', 'get_author_info' ] ) ) {
			return [];
		}

		return [ 'authorInfo' => Post_Type::get_newspack_author_info( [ 'id' => $id ] ) ];
	}

	/**
	 * What the editor's Full Story Entry preview shows for an entry's
	 * published breakout post, as plain text for the editor to escape: its
	 * title, the summary every reader sees (see Breakout_Card::for_entry()),
	 * its link, its Full story label and its featured image's ID, 0 for
	 * none. Null while the entry has no published breakout post.
	 *
	 * @param int $id Entry post ID.
	 * @return array{title: string, summary: string, url: string, label: string, imageId: int}|null
	 */
	private static function breakout_preview( int $id ): ?array {
		$card = Breakout_Card::for_entry( $id );

		if ( null === $card ) {
			return null;
		}

		return [
			'title'   => $card['title'],
			'summary' => $card['summary'],
			'url'     => $card['url'],
			'label'   => Breakout_Label::for_post( (int) $card['post_id'] ),
			'imageId' => (int) $card['image_id'],
		];
	}

	/**
	 * Validates that the route's term_id parameter is numeric.
	 *
	 * @param mixed $value Parameter value to validate.
	 * @return bool Whether the value is numeric.
	 */
	public static function validate_term_id( $value ) {
		return is_numeric( $value );
	}

	/**
	 * REST callback: returns pre-rendered HTML for a poll or a page of entries,
	 * by the first of these the request sets:
	 *
	 * - `cursor` (forward/polling): the changes the page is missing (see
	 *   Poll_Cursor), new entries and edits, and entries taken down, named for
	 *   the page to drop. If the result exceeds POLL_CAP, the response is
	 *   flagged `overflow` so the client can reload. Sends a short
	 *   Cache-Control and the site's minimum poll interval; see
	 *   poll_response().
	 * - `recent` (shared polling): the same reply for every reader of the
	 *   page, the coverage's current cursor and its changes in the shared
	 *   window, for each page to apply what it is missing by the rules a
	 *   cursor poll uses; see shared_poll_response(). Cached like a cursor
	 *   poll.
	 * - `before` (backward/pagination): entries listed after the bound's
	 *   entry in FEED_ORDER, capped at the request's per_page (entriesPerPage).
	 *   Sends no Cache-Control, so it keeps the page cache's default lifetime,
	 *   the same as the page it extends: rendering a page of entries costs
	 *   more than answering an idle poll. A cached copy can predate an edit
	 *   the reader's poll has already delivered, so the view script keeps
	 *   those edits and applies them when load more brings the entry in.
	 *   With skip_pinned, pinned entries are left out, for a feed that opens at
	 *   a shared entry.
	 *
	 * A capped feed, as its stored config or a positive `latest` count says,
	 * polls entries as unpinned and without ads, and loads no more. After a
	 * removal the page doesn't hold, or a burst past POLL_CAP, its
	 * poll brings the removals and its newest entries with `replace`, for the
	 * page to swap in for its own.
	 *
	 * A `template_key` that names no config stored for the coverage, pruned
	 * or never stored, gets `staleTemplate` and no entries, for the page to
	 * reload, rather than entries in the default template. A lite page,
	 * whose entries don't use the template, and a request with no key are
	 * served as usual.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entries( WP_REST_Request $request ) {
		$params       = $request->get_params();
		$term_id      = (int) ( $params['term_id'] ?? 0 );
		$template_key = (string) ( $params['template_key'] ?? '' );
		$cursor       = $params['cursor'] ?? '';
		$before       = $params['before'] ?? '';
		$recent       = rest_sanitize_boolean( $params['recent'] ?? false );
		$per_page     = min( max( 1, (int) ( $params['per_page'] ?? 20 ) ), self::PER_PAGE_MAX );

		// Set the host post ID so share-link blocks rendered during this REST request can build correct share URLs.
		$raw_post_id = (int) ( $params['host_post_id'] ?? 0 );

		if ( $raw_post_id && get_post( $raw_post_id ) ) {
			self::$host_post_id = $raw_post_id;
		} else {
			self::$host_post_id = 0;
		}

		self::$ads_host_post_id = rest_sanitize_boolean( $params['on_host_page'] ?? false ) ? self::$host_post_id : 0;

		self::$has_host_key = self::$ads_host_post_id && hash_equals( self::host_key( self::$ads_host_post_id ), (string) ( $params['host_key'] ?? '' ) );

		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY_SLUG ) ) {
			return new WP_Error(
				'rolling_coverage_coverage_not_found',
				__( 'Liveblog not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		// Do not serve entries for a trashed coverage.
		$coverage_status = get_term_meta( $term_id, Taxonomy::STATUS_META_KEY, true );

		if ( 'trash' === $coverage_status ) {
			return new WP_Error(
				'rolling_coverage_coverage_not_found',
				__( 'Liveblog not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		if ( ! $cursor && ! $before && ! $recent ) {
			return new WP_Error(
				'rolling_coverage_missing_cursor',
				__( 'One of cursor, before or recent must be provided.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		$base_args = self::coverage_entries_args( $term_id );

		$stored_config    = self::load_block_config( $term_id, $template_key );
		$config           = $stored_config ?? self::load_block_config( $term_id, '' );
		$template         = $config['template'];
		$latest_count     = self::latest_count( $config );
		$latest_count     = $latest_count ? $latest_count : self::requested_latest_count( $params );
		$is_capped        = $latest_count > 0;
		$ads_interval     = max( 1, (int) $config['adsInterval'] );

		self::$is_capped_feed = $is_capped;

		$ads_enabled_attr = (bool) $config['adsEnabled'];
		$ads_enabled      = ! $is_capped && $ads_enabled_attr && ! self::is_coverage_ads_disabled( $term_id );
		$feed_layout      = is_array( $config['feedLayout'] ?? null ) ? $config['feedLayout'] : [];

		// A lite page asks for entries in the text-only form it renders them
		// in, and lite pages carry no ads.
		$is_lite = rest_sanitize_boolean( $params['lite'] ?? false ) && Lite_Feed::is_available();

		if ( $is_lite ) {
			// So entry bodies keep the markup the lite page keeps.
			Lite_Feed::add_feed();

			$ads_enabled = false;
		}

		// Lite entries don't use the template.
		$is_stale_template = null === $stored_config && ! $is_lite;

		self::$poll_is_lite      = $is_lite;
		self::$poll_summary_card = ! $is_capped && ! $is_stale_template && is_array( $config['summaryCard']['block'] ?? null ) ? $config['summaryCard'] : null;

		// Forward/polling branch: the changes the page is missing, newest first.
		if ( $cursor ) {
			$marker      = Poll_Cursor::get_marker( $term_id );
			$poll_cursor = Poll_Cursor::parse( (string) $cursor );

			if ( $poll_cursor->is_current( $marker ) ) {
				return self::poll_response(
					[
						'entries'     => [],
						'cursor'      => $cursor,
						'overflow'    => false,
						'polledCount' => max( 0, (int) ( $params['polled_count'] ?? 0 ) ),
					],
					$term_id
				);
			}

			if ( $is_stale_template ) {
				return self::poll_response(
					[
						'entries'       => [],
						'cursor'        => $cursor,
						'overflow'      => false,
						'staleTemplate' => true,
					],
					$term_id
				);
			}

			// One past the cap to detect overflow, plus room for the entries the page
			// holds, which are left out below; a page's worth at most, since the
			// cursor comes from the request.
			$limit   = self::POLL_CAP + 1 + min( count( $poll_cursor->ids ), self::PER_PAGE_MAX );
			$changes = array_values( array_filter( self::changes_since( $term_id, $poll_cursor->modified, $limit ), static fn( WP_Post $entry ) => ! $poll_cursor->holds( $entry ) ) );
			self::prime_author_caches( $changes, $template, $is_lite );

			$removed    = array_values( array_filter( $changes, static fn( WP_Post $entry ) => 'publish' !== $entry->post_status ) );
			$new_cursor = (string) $poll_cursor->advance( $changes, $marker );

			// Signal the client to refresh when the poll result reaches the cap.
			if ( count( $changes ) > self::POLL_CAP ) {
				if ( $is_capped ) {
					return self::capped_burst_response( $term_id, $template, $latest_count, $new_cursor, $params, $is_lite, $feed_layout, $removed );
				}

				return self::poll_response(
					[
						'entries'  => [],
						'cursor'   => $cursor,
						'overflow' => true,
					],
					$term_id
				);
			}

			// A capped feed can't load an entry to take a removed one's place.
			if ( $is_capped && $removed ) {
				return self::capped_burst_response( $term_id, $template, $latest_count, $new_cursor, $params, $is_lite, $feed_layout, $removed );
			}

			$entries         = [];
			$polled_count    = max( 0, (int) ( $params['polled_count'] ?? 0 ) );
			$new_entry_count = 0;
			$ad_entry_ids    = [];

			// The page lists new entries above its own in this order, so the
			// last one listed sits next to them and continues its count.
			foreach ( array_reverse( $changes ) as $entry ) {
				if ( 'publish' === $entry->post_status && $poll_cursor->is_new( $entry ) ) {
					++$new_entry_count;

					if ( 0 === ( $polled_count + $new_entry_count ) % $ads_interval ) {
						$ad_entry_ids[ $entry->ID ] = true;
					}
				}
			}

			self::prime_breakout_posts( $changes );

			foreach ( $changes as $entry ) {
				if ( 'publish' !== $entry->post_status ) {
					$entries[] = self::removal( $entry );

					continue;
				}

				$is_new_entry = $poll_cursor->is_new( $entry );
				$ad_slot      = null;
				$ad_html      = null;

				if ( $ads_enabled && isset( $ad_entry_ids[ $entry->ID ] ) ) {
					$placement = Ads::render_placement( self::$ads_host_post_id, self::$has_host_key );
					if ( $placement['html'] ) {
						$ad_html = self::place_beside_entries( $placement['html'], $template, $feed_layout );
						$ad_slot = $placement['slots'][0] ?? null;
					}
				}

				// For updates to entries already on the client, data-arrival is left
				// blank: the client preserves the original value across the replace.
				$entries[] = [
					'id'     => $entry->ID,
					'html'   => $is_lite ? Lite_Feed::render_entry( $entry, $is_new_entry ? 'poll' : '', $is_capped ) : self::render_entry( $entry, $template, $is_new_entry ? 'poll' : '', is_capped: $is_capped, feed_layout: $feed_layout, coverage_id: $term_id ),
					'type'   => $is_new_entry ? 'insert' : 'update',
					'adHtml' => $ad_html,
					'adSlot' => $ad_slot,
				];
			}
			wp_reset_postdata();

			return self::poll_response(
				[
					'entries'     => $entries,
					'cursor'      => $new_cursor,
					'overflow'    => false,
					'polledCount' => ( $polled_count + $new_entry_count ) % $ads_interval,
				],
				$term_id
			);
		}

		// Shared poll: one URL for every reader of the page, answered with the
		// coverage's recent changes.
		if ( $recent ) {
			return self::shared_poll_response( $term_id, $template, $is_capped, $is_lite, $ads_enabled, $ads_interval, $feed_layout, $is_stale_template );
		}

		if ( $is_capped ) {
			return new WP_REST_Response(
				[
					'html'    => '',
					'before'  => null,
					'hasMore' => false,
					'count'   => 0,
					'adSlots' => [],
				]
			);
		}

		if ( $is_stale_template ) {
			$response = new WP_REST_Response(
				[
					'html'          => '',
					'before'        => $before,
					'hasMore'       => true,
					'count'         => 0,
					'adSlots'       => [],
					'staleTemplate' => true,
				]
			);

			// The reload stores the config again, after which this same request succeeds.
			$response->set_headers( wp_get_nocache_headers() );

			return $response;
		}

		$args = array_merge( $base_args, self::load_more_args( (string) $before ) );

		$entry_offset = max( 0, (int) ( $params['entry_offset'] ?? 0 ) );

		if ( rest_sanitize_boolean( $params['skip_pinned'] ?? false ) ) {
			$page     = self::query_unpinned_entries( $args, $per_page );
			$posts    = $page['posts'];
			$has_more = $page['has_more'];
		} else {
			// Prevents duplicate pinned entries on frontend.
			$args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;
			$args['posts_per_page']                = $per_page + 1;

			$query    = new WP_Query( $args );
			$posts    = array_slice( $query->posts, 0, $per_page );
			$has_more = count( $query->posts ) > $per_page;
		}

		self::prime_author_caches( $posts, $template, $is_lite );

		$html        = '';
		$ad_slots    = [];
		$entry_index = 0;

		self::prime_breakout_posts( $posts );

		foreach ( $posts as $entry ) {
			$entry_index++;
			$html .= $is_lite ? Lite_Feed::render_entry( $entry, 'load_more' ) : self::render_entry( $entry, $template, 'load_more', is_last: ! $has_more && count( $posts ) === $entry_index, feed_layout: $feed_layout, coverage_id: $term_id );

			$position = $entry_offset + $entry_index;
			if ( $ads_enabled && Ads::is_capped_ad_position( $position, $ads_interval ) ) {
				$placement = Ads::render_placement( self::$ads_host_post_id, self::$has_host_key );
				$html     .= self::place_beside_entries( $placement['html'], $template, $feed_layout );
				$ad_slots  = array_merge( $ad_slots, $placement['slots'] );
			}
		}

		wp_reset_postdata();

		$next_before = ! empty( $posts )
			? self::load_more_bound( $posts[ count( $posts ) - 1 ] )
			: null;

		return new WP_REST_Response(
			[
				'html'    => $html,
				'before'  => $next_before,
				'hasMore' => $has_more,
				'count'   => count( $posts ),
				'adSlots' => $ad_slots,
			]
		);
	}

	/**
	 * A poll reply's entry telling the page to drop an entry taken down.
	 *
	 * @param WP_Post $entry Entry post object.
	 * @return array Poll entry with no markup.
	 */
	private static function removal( WP_Post $entry ): array {
		return [
			'id'     => $entry->ID,
			'html'   => '',
			'type'   => 'remove',
			'adHtml' => null,
			'adSlot' => null,
		];
	}

	/**
	 * The poll response for a capped feed after a burst too large to send
	 * piecemeal, or after an entry was taken down, which leaves a place only
	 * the server can fill: rather than reload the page hosting it, the
	 * removals and the newest entries by date come whole, for the page to
	 * swap in for its own, with the cursor past every change. A lite page
	 * gets the entries as text, like its other polls.
	 *
	 * @param int       $term_id      Coverage term ID.
	 * @param array[]   $template     Per-entry template.
	 * @param int       $latest_count How many entries the feed shows.
	 * @param string    $cursor       The cursor once the page holds the changes.
	 * @param array     $params       Request parameters.
	 * @param bool      $is_lite      Whether a lite page asks.
	 * @param array     $feed_layout  The Feed group's layout.
	 * @param WP_Post[] $removed      Entries taken down that the page may still show.
	 * @return WP_REST_Response
	 */
	private static function capped_burst_response( int $term_id, array $template, int $latest_count, string $cursor, array $params, bool $is_lite, array $feed_layout = [], array $removed = [] ): WP_REST_Response {
		$args = array_merge(
			self::coverage_entries_args( $term_id ),
			[
				'orderby'        => self::FEED_ORDER,
				// Twice the count, up to a page of load more. The page keeps the newest `$latest_count`, so the rest is spare.
				'posts_per_page' => min( 2 * $latest_count, self::PER_PAGE_MAX ),
			]
		);

		$args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;

		$entries = array_map( static fn( WP_Post $entry ) => self::removal( $entry ), $removed );
		$posts   = ( new WP_Query( $args ) )->posts;

		self::prime_breakout_posts( $posts );
		self::prime_author_caches( $posts, $template, $is_lite );

		foreach ( $posts as $entry ) {
			$entries[] = [
				'id'     => $entry->ID,
				'html'   => $is_lite ? Lite_Feed::render_entry( $entry, 'poll', true ) : self::render_entry( $entry, $template, 'poll', is_capped: true, feed_layout: $feed_layout, coverage_id: $term_id ),
				'type'   => 'insert',
				'adHtml' => null,
				'adSlot' => null,
			];
		}
		wp_reset_postdata();

		return self::poll_response(
			[
				'entries'     => $entries,
				'cursor'      => $cursor,
				'overflow'    => false,
				'polledCount' => max( 0, (int) ( $params['polled_count'] ?? 0 ) ),
				'replace'     => true,
			],
			$term_id
		);
	}

	/**
	 * Every change to a coverage's entries at or after a time, newest first:
	 * published entries saved since, and entries taken down since. What a
	 * poll from a cursor at that time reports, before the entries it holds
	 * are left out.
	 *
	 * @param int    $term_id Coverage term ID.
	 * @param string $since   GMT `Y-m-d H:i:s`, or '' for every change.
	 * @param int    $limit   Most entries each of the two queries returns.
	 * @return WP_Post[]
	 */
	private static function changes_since( int $term_id, string $since, int $limit ): array {
		$args = array_merge(
			self::coverage_entries_args( $term_id ),
			[
				'orderby'        => [
					'modified' => 'DESC',
					'ID'       => 'DESC',
				],
				'posts_per_page' => $limit,
			]
		);

		$args[ Post_Type::SKIP_PIN_ORDER_VAR ] = true;

		$unpublished = [
			'key'     => Post_Type::META_UNPUBLISHED_GMT,
			'compare' => 'EXISTS',
		];

		if ( '' !== $since ) {
			$args['date_query'] = [
				[
					'column'    => 'post_modified_gmt',
					'after'     => self::gmt_date_bound( $since ),
					'inclusive' => true,
				],
			];

			$unpublished = [
				'key'     => Post_Type::META_UNPUBLISHED_GMT,
				'value'   => $since,
				'compare' => '>=',
				'type'    => 'DATETIME',
			];
		}

		// Entries taken down since, which open pages may still show.
		$taken_down = ( new WP_Query(
			array_merge(
				$args,
				[
					'post_status' => array_values( array_diff( Post_Type::ALLOWED_STATUSES, [ 'publish' ] ) ),
					'meta_query'  => [ $unpublished ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				]
			)
		) )->posts;

		$changes = array_merge( ( new WP_Query( $args ) )->posts, $taken_down );
		usort( $changes, static fn( WP_Post $a, WP_Post $b ) => strcmp( self::post_modified_gmt( $b ), self::post_modified_gmt( $a ) ) ?: $b->ID <=> $a->ID ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found

		return $changes;
	}

	/**
	 * Where a shared poll's window starts: the newest change older than the
	 * cutoff, so the window always holds the change before the recent ones,
	 * and a page that saw it can apply the reply after any quiet stretch.
	 * Only published entries are looked at; a takedown after that entry is in
	 * the window anyway, which only makes it longer. The cutoff falls on the
	 * minute, which also only makes it longer, so refreshes within a minute
	 * can share this query's cached result.
	 *
	 * @param int $term_id Coverage term ID.
	 * @return string GMT `Y-m-d H:i:s`, or '' when no entry predates the cutoff.
	 */
	private static function shared_window_start( int $term_id ): string {
		$cutoff = gmdate( 'Y-m-d H:i:00', time() - max( self::SHARED_WINDOW, 4 * self::get_min_poll_interval() ) );

		$last_before = ( new WP_Query(
			array_merge(
				self::coverage_entries_args( $term_id ),
				[
					'date_query'                  => [
						[
							'column'    => 'post_modified_gmt',
							'before'    => self::gmt_date_bound( $cutoff ),
							'inclusive' => false,
						],
					],
					'orderby'                     => 'modified',
					'order'                       => 'DESC',
					'posts_per_page'              => 1,
					'update_post_meta_cache'      => false,
					'update_post_term_cache'      => false,
					Post_Type::SKIP_PIN_ORDER_VAR => true,
				]
			)
		) )->posts[0] ?? null;

		return $last_before instanceof WP_Post ? $last_before->post_modified_gmt : '';
	}

	/**
	 * The reply to a shared poll: the coverage's current cursor and every
	 * change in the window, newest first, for each page to apply what it is
	 * missing by the same rules a cursor poll uses. Every reader of a page
	 * asks the same URL, so the edge cache keeps answering right after a
	 * change instead of sending every page to a URL it has never stored.
	 *
	 * Entries carry when they were first published, for the page to tell new
	 * entries from edits, and no arrival, which the page sets.
	 *
	 * @param int   $term_id           Coverage term ID.
	 * @param array $template          Per-entry template.
	 * @param bool  $is_capped         Whether the feed shows a fixed count.
	 * @param bool  $is_lite           Whether a lite page asks.
	 * @param bool  $ads_enabled       Whether the feed shows ads.
	 * @param int   $ads_interval      Entries between ads.
	 * @param array $feed_layout       The Feed group's layout.
	 * @param bool  $is_stale_template Whether the request's key names no stored config.
	 * @return WP_REST_Response
	 */
	private static function shared_poll_response( int $term_id, array $template, bool $is_capped, bool $is_lite, bool $ads_enabled, int $ads_interval, array $feed_layout, bool $is_stale_template ): WP_REST_Response {
		$empty = [
			'since'    => '',
			'cursor'   => '',
			'changes'  => [],
			'overflow' => false,
		];

		if ( ! self::is_shared_polling() ) {
			return self::poll_response( array_merge( $empty, [ 'sharedPolling' => false ] ), $term_id );
		}

		if ( $is_stale_template ) {
			return self::poll_response( array_merge( $empty, [ 'staleTemplate' => true ] ), $term_id );
		}

		// Read before the entries, as a cursor poll does: a change landing
		// between the reads moves the marker again, so pages look once more.
		$marker  = Poll_Cursor::get_marker( $term_id );
		$since   = self::shared_window_start( $term_id );
		$changes = self::changes_since( $term_id, $since, self::POLL_CAP + 1 );
		$cursor  = (string) Poll_Cursor::for_entries( $changes, $marker, $since );

		if ( count( $changes ) > self::POLL_CAP ) {
			return self::poll_response(
				array_merge(
					$empty,
					[
						'since'    => $since,
						'cursor'   => $cursor,
						'overflow' => true,
					]
				),
				$term_id
			);
		}

		self::prime_author_caches( $changes, $template, $is_lite );

		$items = [];

		foreach ( $changes as $entry ) {
			if ( 'publish' !== $entry->post_status ) {
				$items[] = [
					'id'          => $entry->ID,
					'type'        => 'remove',
					'modified'    => $entry->post_modified_gmt,
					'unpublished' => (string) get_post_meta( $entry->ID, Post_Type::META_UNPUBLISHED_GMT, true ),
				];
				continue;
			}

			$item = [
				'id'        => $entry->ID,
				'type'      => 'entry',
				'modified'  => $entry->post_modified_gmt,
				'published' => Post_Type::get_entry_published_gmt( $entry ),
				'html'      => $is_lite ? Lite_Feed::render_entry( $entry, '', $is_capped ) : self::render_entry( $entry, $template, '', is_capped: $is_capped, feed_layout: $feed_layout, coverage_id: $term_id ),
			];

			// The page doesn't share which entries are new to it, so each one
			// that can be carries a placement, and the page uses every Nth. A
			// page applies the reply only from a position at or after `since`,
			// so an entry first published before it is an edit to every page.
			if ( $ads_enabled && $item['published'] >= $since ) {
				$placement      = Ads::render_placement( self::$ads_host_post_id, self::$has_host_key );
				$item['adHtml'] = $placement['html'] ? self::place_beside_entries( $placement['html'], $template, $feed_layout ) : null;
				$item['adSlot'] = $placement['html'] ? ( $placement['slots'][0] ?? null ) : null;
			}

			$items[] = $item;
		}
		wp_reset_postdata();

		$data = [
			'since'    => $since,
			'cursor'   => $cursor,
			'changes'  => $items,
			'overflow' => false,
		];

		if ( $ads_enabled ) {
			$data['adsInterval'] = $ads_interval;
		}

		return self::poll_response( $data, $term_id );
	}

	/**
	 * The slowest pace the site lets readers' pages poll at, in seconds.
	 *
	 * A safety valve for a site under load. Every block polls at this
	 * interval or its own, whichever is longer, and poll responses are cached
	 * for longer to match. Pages that are already open learn it from their
	 * next poll, so it takes hold, and lifts, without a reload.
	 *
	 * @return int Whole seconds; 0 when the site sets no minimum.
	 */
	public static function get_min_poll_interval(): int {
		/**
		 * Minimum seconds between a reader's polls for new entries, for every
		 * Rolling Coverage block on the site. Poll responses are cached for
		 * half this long.
		 *
		 * @constant NEWSPACK_ROLLING_COVERAGE_MIN_POLL_INTERVAL
		 * @type     int
		 * @default  No minimum; each block polls at its own interval
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ROLLING_COVERAGE_MIN_POLL_INTERVAL', 60 );
		 */
		$interval = defined( 'NEWSPACK_ROLLING_COVERAGE_MIN_POLL_INTERVAL' ) ? NEWSPACK_ROLLING_COVERAGE_MIN_POLL_INTERVAL : 0;

		/**
		 * Filters the minimum seconds between a reader's polls for new entries.
		 * Newspack Manager holds its sites to a 30-second minimum through this
		 * filter, so renaming it drops that floor.
		 *
		 * @param mixed $interval Seconds. Anything but a positive number means no minimum.
		 */
		$interval = apply_filters( 'newspack_rolling_coverage_min_poll_interval', $interval );

		return is_numeric( $interval ) ? max( 0, (int) $interval ) : 0;
	}

	/**
	 * Whether open pages poll one URL shared by every reader of the page.
	 *
	 * A shared poll URL is one the edge cache keeps answering right after a
	 * change; a page's own cursor URL is new to the cache after every change.
	 * Turned off, new pages poll their cursor and shared replies tell pages
	 * already open to switch, on their next poll.
	 *
	 * @return bool
	 */
	public static function is_shared_polling(): bool {
		/**
		 * Whether pages poll the shared URL. Define it as false to send them
		 * back to polling their own cursor; pages already open switch on
		 * their next poll. The string 'false', which `wp config set` writes
		 * without `--raw`, counts as false too.
		 *
		 * @constant NEWSPACK_ROLLING_COVERAGE_SHARED_POLLING
		 * @type     bool
		 * @default  true
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ROLLING_COVERAGE_SHARED_POLLING', false );
		 */
		$enabled = defined( 'NEWSPACK_ROLLING_COVERAGE_SHARED_POLLING' ) ? wp_validate_boolean( NEWSPACK_ROLLING_COVERAGE_SHARED_POLLING ) : true;

		/**
		 * Filters whether pages poll the shared URL. The string 'false'
		 * counts as false.
		 *
		 * @param bool $enabled Whether shared polling is on.
		 */
		return wp_validate_boolean( apply_filters( 'newspack_rolling_coverage_shared_polling', $enabled ) );
	}

	/**
	 * The coverage's status as readers see it: a status the plugin doesn't
	 * know reads as live.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return string 'active', 'paused' or 'archived'.
	 */
	public static function coverage_status( int $coverage_id ): string {
		$status = (string) get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true );

		return in_array( $status, [ Taxonomy::STATUS_ACTIVE, Taxonomy::STATUS_PAUSED, Taxonomy::STATUS_ARCHIVED ], true ) ? $status : Taxonomy::STATUS_ACTIVE;
	}

	/**
	 * Builds a poll response: how long caches may keep it, and the minimum
	 * poll interval for the pages that receive it.
	 *
	 * An idle poll's URL only changes once something new is published, so
	 * this response's cache lifetime is how long a new entry can take to
	 * reach open pages. Left unset, Batcache and the edge keep it for five
	 * minutes. Batcache adopts the max-age sent here as its own lifetime, so
	 * this one header sets both. Authenticated requests still get core's
	 * no-cache headers, which replace it.
	 *
	 * The lifetime grows to half the site's minimum poll interval and never
	 * drops below POLL_MAX_AGE.
	 *
	 * It also carries the coverage's status and newest entry date for the
	 * Coverage Status block, and its score (null without one) for the
	 * Scoreboard block. Once the coverage has ended, it carries the
	 * latest breakout post's URL too, or null, for the ended notice of a page
	 * rendered before then, which links to it. For a feed whose layout shows
	 * the summary card, it carries the coverage's Summary as `summary`, or null
	 * while it has none, so open pages show a new, edited or removed Summary
	 * (see summary_reply()).
	 *
	 * @param array $data        Poll response body.
	 * @param int   $coverage_id Coverage term ID.
	 * @return WP_REST_Response Response with a short Cache-Control header.
	 */
	private static function poll_response( array $data, int $coverage_id ): WP_REST_Response {
		$data['status']          = self::coverage_status( $coverage_id );
		$data['newestEntry']     = Newest_Entry::get_iso( $coverage_id );
		$data['score']           = Score::get( $coverage_id );
		$min_poll_interval       = self::get_min_poll_interval();
		$data['minPollInterval'] = $min_poll_interval;

		if ( Taxonomy::STATUS_ARCHIVED === $data['status'] ) {
			$data['latestBreakoutUrl'] = self::latest_breakout_url( $coverage_id );
		}

		if ( null !== self::$poll_summary_card && empty( $data['staleTemplate'] ) ) {
			$data['summary'] = self::summary_reply( $coverage_id, self::$poll_summary_card, $data['status'] );
		}

		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'public, max-age=' . self::poll_max_age( $min_poll_interval ) );

		return $response;
	}

	/**
	 * How long caches may keep a poll reply: half the site's minimum poll
	 * interval, and never less than POLL_MAX_AGE.
	 *
	 * @param int $min_poll_interval The site's minimum poll interval, in seconds.
	 * @return int Seconds.
	 */
	public static function poll_max_age( int $min_poll_interval ): int {
		return max( self::POLL_MAX_AGE, intdiv( $min_poll_interval, 2 ) );
	}
}
