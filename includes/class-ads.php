<?php
/**
 * Newspack Ads integration: registers the rolling coverage feed placement
 * and renders its ads across the GAM and Broadstreet providers.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

/**
 * External dependencies.
 */
use Newspack_Ads\Placements;
use Newspack_Ads\Providers;
use Newspack_Ads\Providers\GAM_Model;
use Newspack_Ads\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates rolling coverage entries with Newspack Ads placements.
 */
class Ads {

	// Placement key used for each ad position in the feed.
	const PLACEMENT_KEY = 'rolling_coverage_entry';

	// Maximum number of ads shown across the initial feed and its load-more backlog.
	const INITIAL_AD_CAP = 3;

	/**
	 * Initialize hooks.
	 * 
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_placement' ], 9 );
		add_filter( 'render_block_newspack-rolling-coverage/rolling-coverage', [ __CLASS__, 'hide_feed_paragraphs' ], PHP_INT_MAX );
		// Right after Broadstreet adds its ads, at priority 20.
		add_filter( 'the_content', [ __CLASS__, 'restore_feed_paragraphs' ], 21 );
		// Last, so a site's own callback can't turn the ads back on inside entries.
		add_filter( 'scaip_whether_insert', [ __CLASS__, 'keep_inserted_ads_out_of_entries' ], PHP_INT_MAX );
	}

	/**
	 * Keeps Broadstreet from placing the host post's own ads inside the feed.
	 *
	 * Broadstreet places its in-content ads by splitting the post's content at
	 * each `</p>`, so it would count the feed's paragraphs as the post's and
	 * could put an ad inside an entry. A space before the closing bracket keeps
	 * the tag valid HTML that Broadstreet doesn't match, until
	 * restore_feed_paragraphs() takes it out.
	 *
	 * Newspack's content gate cuts a gated post's preview at each `</p>` too,
	 * and can do it inside the content of another post that lists the gated
	 * one. The feed keeps its tags there, or the preview would show all of it.
	 *
	 * @param string $block_content Rendered feed.
	 * @return string
	 */
	public static function hide_feed_paragraphs( $block_content ) {
		if ( ! class_exists( 'Broadstreet_Core', false ) || ! is_single() || ! doing_filter( 'the_content' ) || doing_filter( 'newspack_gate_content' ) ) {
			return $block_content;
		}

		return str_replace( '</p>', '</p >', $block_content );
	}

	/**
	 * Puts back the closing tags hide_feed_paragraphs() changed.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function restore_feed_paragraphs( $content ) {
		if ( ! class_exists( 'Broadstreet_Core', false ) ) {
			return $content;
		}

		return str_replace( '</p >', '</p>', $content );
	}

	/**
	 * Keeps Super Cool Ad Inserter from adding ads inside a feed's entries.
	 *
	 * The plugin adds ads to every `the_content` that runs while a single
	 * post's page is in the loop, judging by the page's post. Entries run
	 * through `the_content` inside that post's own content, so each entry
	 * would get a post's worth of ads, whatever the feed's and the coverage's
	 * ad settings, or the post's in Newspack Ads, say. The post's own content
	 * keeps its ads.
	 *
	 * @param bool $whether_insert Whether the plugin should add its ads.
	 * @return bool False while an entry renders, the given value otherwise.
	 */
	public static function keep_inserted_ads_out_of_entries( $whether_insert ) {
		return Rolling_Coverage_Block::is_rendering_entry() ? false : $whether_insert;
	}

	/**
	 * Registers the rolling coverage feed placement in Newspack Ads.
	 *
	 * The hook name lets the placement UI assign an ad unit, even though feed
	 * ads are rendered directly at computed entry positions.
	 *
	 * @return void
	 */
	public static function register_placement() {
		if ( ! self::is_available() ) {
			return;
		}

		Placements::register_placement(
			self::PLACEMENT_KEY,
			[
				'name'        => __( 'Rolling Coverage: Entry', 'newspack-rolling-coverage' ),
				'description' => __( 'Appears after entries in a Rolling Coverage feed, at the interval set in the block’s Ads settings.', 'newspack-rolling-coverage' ),
				'show_ui'     => true,
				'hook_name'   => self::PLACEMENT_KEY . '_ad',
			]
		);
	}

	/**
	 * Checks whether Newspack Ads is active.
	 *
	 * @return bool Whether the Newspack_Ads\Placements class exists.
	 */
	public static function is_available() {
		return class_exists( Placements::class );
	}

	/**
	 * Checks whether the rolling coverage feed placement has been enabled in
	 * Newspack Ads settings.
	 *
	 * @return bool Whether the placement is enabled.
	 */
	public static function is_placement_enabled() {
		return ! empty( self::get_placement_data()['enabled'] );
	}

	/**
	 * Checks whether the placement is enabled and has an ad unit. Without both,
	 * it shows nothing.
	 *
	 * @return bool Whether the placement is ready to show ads.
	 */
	public static function is_placement_ready() {
		return self::is_placement_enabled() && ! empty( self::get_placement_data()['ad_unit'] );
	}

	/**
	 * The screen where the placement is set up, which comes with the Newspack
	 * plugin and is for administrators.
	 *
	 * @return string URL, or an empty string when the user can't open it.
	 */
	public static function get_placements_url() {
		if ( ! class_exists( 'Newspack\Wizards' ) || ! current_user_can( 'manage_options' ) ) {
			return '';
		}

		return admin_url( 'admin.php?page=newspack-ads-display-ads#/placements' );
	}

	/**
	 * Renders one instance of the rolling coverage feed placement.
	 *
	 * Delegates the ad code itself to Providers::render_placement_ad_code(),
	 * which dispatches to whichever provider (GAM, Broadstreet) is assigned
	 * and checks that provider is active before rendering anything.
	 *
	 * @param int  $host_post_id    The post whose page the feed is on, for a
	 *                              request that isn't that page, such as a
	 *                              poll. 0 to go by the current request.
	 * @param bool $sends_targeting Whether the ad may send the host post's
	 *                              details. The post's ID comes from the
	 *                              browser, so only for a request that shows
	 *                              it comes from that post's page.
	 * @return array{html: string, slots: array[]} Ad HTML and its slot data.
	 */
	public static function render_placement( int $host_post_id = 0, bool $sends_targeting = false ) {
		if ( ! self::is_available() || ! self::can_display( $host_post_id ) ) {
			return self::empty_result();
		}

		$placement_data = self::get_placement_data();
		$ad_unit_id     = $placement_data['ad_unit'] ?? '';
		$provider_id    = $placement_data['provider'] ?? Providers::get_default_provider();

		if ( ! $ad_unit_id ) {
			return self::empty_result();
		}

		$unique_id      = self::PLACEMENT_KEY . '-' . wp_generate_uuid4();
		$placement_data = array_merge( $placement_data, [ 'id' => $unique_id ] );

		ob_start();

		/**
		 * Fires before an ad is injected into a placement.
		 *
		 * @param string $placement_key  The placement key.
		 * @param string $hook_key       The placement hook key.
		 * @param array  $placement_data The placement data.
		 */
		do_action( 'newspack_ads_before_placement_ad', self::PLACEMENT_KEY, '', $placement_data );

		Providers::render_placement_ad_code(
			$ad_unit_id,
			$provider_id,
			self::PLACEMENT_KEY,
			'',
			$placement_data
		);

		/**
		 * Fires after an ad is injected into a placement.
		 *
		 * @param string $placement_key  The placement key.
		 * @param string $hook_key       The placement hook key.
		 * @param array  $placement_data The placement data.
		 */
		do_action( 'newspack_ads_after_placement_ad', self::PLACEMENT_KEY, '', $placement_data );

		$ad_code = ob_get_clean();

		if ( ! $ad_code ) {
			return self::empty_result();
		}

		$classnames = [ 'newspack_global_ad', self::PLACEMENT_KEY ];
		if ( class_exists( Settings::class ) && Settings::get_setting( 'fixed_height', 'active' ) ) {
			$classnames[] = 'fixed-height';
		}

		$html = sprintf(
			'<div class="%s">%s</div>',
			esc_attr( implode( ' ', $classnames ) ),
			$ad_code
		);

		$slots = class_exists( GAM_Model::class ) && isset( GAM_Model::$slots[ $unique_id ] )
			? self::build_slots_response( [ $unique_id ], $sends_targeting ? $host_post_id : 0 )
			: [];

		return [
			'html'  => $html,
			'slots' => $slots,
		];
	}

	/**
	 * The empty result returned when there's nothing to display.
	 *
	 * @return array{html: string, slots: array[]}
	 */
	private static function empty_result() {
		return [
			'html'  => '',
			'slots' => [],
		];
	}

	/**
	 * Checks whether the placement can display an ad.
	 *
	 * @param int $host_post_id The post whose page the feed is on, or 0 to go
	 *                          by the current request.
	 * @return bool Whether the placement can currently display an ad.
	 */
	private static function can_display( int $host_post_id = 0 ) {
		return self::is_available()
			&& self::as_on_host_page( $host_post_id, static fn() => self::is_allowed_on_page() );
	}

	/**
	 * The targeting an ad sends to Google Ad Manager.
	 *
	 * Only a post anyone can read gives its details. One that was public when
	 * the page loaded may not be now.
	 *
	 * @param array $ad_unit      The ad unit to get targeting for.
	 * @param int   $host_post_id The post whose page the feed is on, or 0 to go
	 *                            by the current request.
	 * @return array Targeting values by key.
	 */
	private static function get_targeting( array $ad_unit, int $host_post_id = 0 ): array {
		$host_post = $host_post_id ? get_post( $host_post_id ) : null;

		if ( $host_post && ( ! is_post_publicly_viewable( $host_post ) || '' !== $host_post->post_password ) ) {
			$host_post_id = 0;
		}

		return (array) self::as_on_host_page( $host_post_id, static fn() => GAM_Model::get_ad_targeting( $ad_unit ) );
	}

	/**
	 * Runs a callback as if the request were for the host post's page.
	 *
	 * Newspack Ads, and plugins that filter its answers, such as Newspack
	 * Sponsors, only read a post's ad settings and targeting when the request
	 * is for that post's page. A poll or load more request isn't, so for the
	 * callback alone, the main query, the current post and its author are the
	 * host post's.
	 *
	 * @param int      $host_post_id The post whose page the feed is on, or 0 to
	 *                               go by the current request.
	 * @param callable $callback     What to run.
	 * @return mixed What the callback returns.
	 */
	private static function as_on_host_page( int $host_post_id, callable $callback ) {
		$host_post = $host_post_id ? get_post( $host_post_id ) : null;

		if ( ! $host_post ) {
			return $callback();
		}

		global $post, $wp_query, $wp_the_query, $authordata;

		$previous_post       = $post;
		$previous_query      = $wp_query;
		$previous_main_query = $wp_the_query;
		$previous_author     = $authordata;

		// Filled in by hand, so it costs no query.
		$host_query                    = new \WP_Query();
		$host_query->is_singular       = true;
		$host_query->is_page           = 'page' === $host_post->post_type;
		$host_query->is_single         = ! $host_query->is_page;
		$host_query->post              = $host_post;
		$host_query->posts             = [ $host_post ];
		$host_query->post_count        = 1;
		$host_query->queried_object    = $host_post;
		$host_query->queried_object_id = $host_post->ID;

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back below.
		$wp_query     = $host_query;
		$wp_the_query = $host_query;
		$post         = $host_post;
		$authordata   = get_userdata( (int) $host_post->post_author );

		try {
			return $callback();
		} finally {
			$wp_query     = $previous_query;
			$wp_the_query = $previous_main_query;
			$post         = $previous_post;
			$authordata   = $previous_author;
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Checks whether Newspack Ads allows the placement on the current page.
	 *
	 * @return bool
	 */
	private static function is_allowed_on_page() {
		return \newspack_ads_should_show_ads()
			&& Placements::can_display_ad_unit( self::PLACEMENT_KEY );
	}

	/**
	 * The placement's stored config: enabled state, assigned ad unit, provider.
	 *
	 * @return array Placement data, or an empty array if not registered.
	 */
	private static function get_placement_data() {
		if ( ! self::is_available() ) {
			return [];
		}

		$placements = Placements::get_placements();

		return $placements[ self::PLACEMENT_KEY ]['data'] ?? [];
	}

	/**
	 * Builds GPT slot data for dynamically rendered GAM ads.
	 *
	 * @param string[] $slot_keys    Unique IDs of slots to serialize, as stored
	 *                               in GAM_Model::$slots.
	 * @param int      $host_post_id The post whose page the feed is on, or 0 to
	 *                               go by the current request.
	 * @return array[] Array of ad slot data arrays ready for JSON encoding.
	 */
	private static function build_slots_response( array $slot_keys, int $host_post_id = 0 ) {
		$parent_network_code = GAM_Model::get_parent_network_code();
		$network_code        = GAM_Model::get_active_network_code();
		$network_part        = $parent_network_code
			? $parent_network_code . ',' . $network_code
			: $network_code;

		$fixed_height = Settings::get_settings( 'fixed_height' );

		$slots = [];

		foreach ( $slot_keys as $unique_id ) {
			if ( ! isset( GAM_Model::$slots[ $unique_id ] ) ) {
				continue;
			}

			$ad_unit    = GAM_Model::$slots[ $unique_id ];
			$path_parts = [ $network_part ];

			foreach ( $ad_unit['path'] ?? [] as $parent ) {
				$path_parts[] = $parent['code'];
			}

			$path_parts[] = $ad_unit['code'];

			$sizes = $ad_unit['sizes'] ?? [];

			$slots[] = [
				'containerId'     => 'div-gpt-ad-' . $unique_id . '-0',
				'path'            => '/' . implode( '/', $path_parts ),
				'sizes'           => $sizes,
				'fluid'           => ! empty( $ad_unit['fluid'] ),
				'targeting'       => self::get_targeting( $ad_unit, $host_post_id ),
				'sizeMap'         => GAM_Model::get_ad_unit_size_map( $ad_unit ),
				'boundsSelectors' => apply_filters(
					'newspack_ads_gam_bounds_selectors',
					[ '.wp-block-column', '.entry-content', '.sidebar', '.widget-area' ],
					$ad_unit,
					$sizes
				),
				'boundsBleed'     => (int) apply_filters( 'newspack_ads_gam_bounds_bleed', 40, $ad_unit, $sizes ),
				'fixedHeight'     => [
					'active'       => ! empty( $fixed_height['active'] ),
					'useMaxHeight' => ! empty( $fixed_height['use_max_height'] ),
					'maxHeight'    => (int) ( $fixed_height['max_height'] ?? 100 ),
				],
			];
		}

		return $slots;
	}

	/**
	 * Checks whether an ad belongs after the entry at the given 1-indexed position,
	 * given the requested interval and the initial feed's ad cap.
	 *
	 * @param int $position     1-indexed entry position in the feed.
	 * @param int $ads_interval Show an ad after every N entries.
	 * @return bool Whether an ad belongs after this entry.
	 */
	public static function is_capped_ad_position( int $position, int $ads_interval ) {
		$is_on_interval = 0 === $position % $ads_interval;
		$is_within_cap  = $position <= $ads_interval * self::INITIAL_AD_CAP;

		return $is_on_interval && $is_within_cap;
	}
}
