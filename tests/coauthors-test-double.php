<?php
/**
 * Co-Authors Plus test double for environments where the optional plugin is absent.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * Return configured Co-Authors Plus test authors, through the `get_coauthors`
 * filter as Co-Authors Plus does.
 *
 * @param int $post_id Post ID.
 * @return object[] Configured co-authors.
 */
function get_coauthors( $post_id ) {
	return apply_filters( 'get_coauthors', $GLOBALS['newspack_rolling_coverage_test_coauthors'][ $post_id ] ?? [], $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Co-Authors Plus's filter.
}
