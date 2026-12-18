<?php
/**
 * Stand-in for newspack-plugin's author REST fields.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack;

if ( ! class_exists( Author_Rest_Fields::class ) ) {
	/**
	 * Like the real class, reads Co-Authors Plus first and falls back to the
	 * post author, if any, giving each author's ID and name.
	 */
	class Author_Rest_Fields {

		/**
		 * Author data for a post.
		 *
		 * @param array $post REST API post array.
		 * @return array[]
		 */
		public static function get_author_info( $post ) {
			$authors = function_exists( 'get_coauthors' ) ? get_coauthors( $post['id'] ) : [];

			if ( empty( $authors ) ) {
				$author  = get_userdata( (int) get_post_field( 'post_author', $post['id'] ) );
				$authors = $author ? [ $author ] : [];
			}

			return array_map(
				static fn( $author ) => [
					'id'           => (int) $author->ID,
					'display_name' => $author->display_name,
				],
				$authors
			);
		}
	}
}
