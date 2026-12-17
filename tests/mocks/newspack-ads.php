<?php
/**
 * Stand-in for the parts of Newspack Ads the feed placement calls.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! function_exists( 'newspack_ads_should_show_ads' ) ) {
	/**
	 * Whether ads may show on the current request. As in the real one, a
	 * post's own setting counts only on that post's page. The real one also
	 * reads the site's ad settings for categories, tags and post types.
	 *
	 * @return bool
	 */
	function newspack_ads_should_show_ads() {
		$post_id = is_singular() ? get_the_ID() : null;

		return apply_filters( 'newspack_ads_should_show_ads', ! $post_id || ! get_post_meta( $post_id, 'newspack_ads_suppress_ads', true ), $post_id );
	}
}

require_once __DIR__ . '/newspack-ads/class-gam-model.php';
require_once __DIR__ . '/newspack-ads/class-placements.php';
require_once __DIR__ . '/newspack-ads/class-providers.php';
require_once __DIR__ . '/newspack-ads/class-settings.php';
