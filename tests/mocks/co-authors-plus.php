<?php
/**
 * Stand-in for the Co-Authors Plus template tag the entries list reads.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! function_exists( 'get_coauthors' ) ) {
	/**
	 * An entry's co-authors, as the test's stand-in for Co-Authors Plus
	 * holds them. Like the real one, it falls back to the post's author.
	 *
	 * @param int $post_id Post ID.
	 * @return object[]
	 */
	function get_coauthors( $post_id = 0 ) {
		global $coauthors_plus;

		if ( isset( $coauthors_plus->bylines[ $post_id ] ) ) {
			return $coauthors_plus->bylines[ $post_id ];
		}

		$author = get_userdata( (int) get_post_field( 'post_author', $post_id ) );

		return $author ? [ $author ] : [];
	}
}
