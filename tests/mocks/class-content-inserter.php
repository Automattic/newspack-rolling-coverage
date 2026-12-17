<?php
/**
 * Stand-in for Newspack's Collections.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack\Collections;

if ( ! class_exists( 'Newspack\Collections\Content_Inserter' ) ) {
	/**
	 * How Collections adds its notice to a post in a collection: to the first
	 * `the_content` that runs in the loop, and then no more. This one's notice
	 * also says whether Campaigns had added its prompt by then.
	 */
	class Content_Inserter {

		/**
		 * Whether the page's notice is in.
		 *
		 * @var bool
		 */
		private static $the_content_has_rendered = false;

		/**
		 * Start adding the notice, as on a new page.
		 */
		public static function start() {
			self::$the_content_has_rendered = false;
			add_filter( 'the_content', [ __CLASS__, 'maybe_insert_collection_indicators' ], 1 );
		}

		/**
		 * Add the page's notice.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public static function maybe_insert_collection_indicators( $content ) {
			if ( self::$the_content_has_rendered || ! in_the_loop() || empty( trim( $content ) ) ) {
				return $content;
			}

			self::$the_content_has_rendered = true;

			$order = false !== strpos( $content, 'Prompt ' ) ? 'after' : 'before';

			return $content . '<p>In a collection, ' . $order . ' Campaigns: ' . get_the_ID() . '</p>';
		}
	}
}
