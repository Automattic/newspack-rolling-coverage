<?php
/**
 * Stand-in for the Super Cool Ad Inserter plugin.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! function_exists( 'scaip_maybe_insert_shortcode' ) ) {
	/**
	 * When the plugin adds ads, as of 0.7.12: to every `the_content` that runs
	 * in the main query's loop on a single post's page, judging by the page's
	 * post, unless its filter says no. The real one counts blocks to place
	 * them; this one adds a single ad to the end. The real one also skips a
	 * post set to get no inserted ads, and content that already holds an
	 * `[ad]` or `[scaip]` shortcode.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	function scaip_maybe_insert_shortcode( $content = '' ) {
		if ( ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$queried_object = get_queried_object();

		if ( ! $queried_object instanceof WP_Post || 'post' !== $queried_object->post_type ) {
			return $content;
		}

		if ( true !== apply_filters( 'scaip_whether_insert', true, $content, $queried_object ) ) {
			return $content;
		}

		return $content . '<!-- wp:html --><aside class="scaip scaip-1">Inserted ad</aside><!-- /wp:html -->';
	}
}
