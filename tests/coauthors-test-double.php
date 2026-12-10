<?php
/**
 * Co-Authors Plus test double for environments where the optional plugin is absent.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * Return configured Co-Authors Plus test authors.
 *
 * @param int $post_id Post ID.
 * @return object[] Configured co-authors.
 */
function get_coauthors( $post_id ) {
	return $GLOBALS['newspack_rolling_coverage_test_coauthors'][ $post_id ] ?? [];
}
