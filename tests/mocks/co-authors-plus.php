<?php
/**
 * Stand-in for the Co-Authors Plus template tag, for tests run without the
 * plugin.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! function_exists( 'get_coauthors' ) ) {
	/**
	 * An entry's co-authors. Where a test's stand-in for Co-Authors Plus
	 * holds bylines, they come from there and, like the real tag, fall back
	 * to the post's author. Otherwise they are the authors a test configured
	 * for the post, through the `get_coauthors` filter as Co-Authors Plus
	 * applies it.
	 *
	 * @param int $post_id Post ID.
	 * @return object[]
	 */
	function get_coauthors( $post_id = 0 ) {
		global $coauthors_plus;

		if ( isset( $coauthors_plus->bylines ) ) {
			if ( isset( $coauthors_plus->bylines[ $post_id ] ) ) {
				return $coauthors_plus->bylines[ $post_id ];
			}

			$author = get_userdata( (int) get_post_field( 'post_author', $post_id ) );

			return $author ? [ $author ] : [];
		}

		return apply_filters( 'get_coauthors', $GLOBALS['newspack_rolling_coverage_test_coauthors'][ $post_id ] ?? [], $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Co-Authors Plus's filter.
	}
}
