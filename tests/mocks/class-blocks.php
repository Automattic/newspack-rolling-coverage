<?php
/**
 * Stand-in for newspack-plugin's block helpers.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack;

if ( ! class_exists( Blocks::class ) ) {
	/**
	 * Counts the calls that enqueue the front-end stylesheet.
	 */
	class Blocks {

		/**
		 * How many times the stylesheet was enqueued.
		 *
		 * @var int
		 */
		public static $enqueue_count = 0;

		/**
		 * Record the enqueue.
		 */
		public static function enqueue_frontend_style() {
			++self::$enqueue_count;
		}
	}
}
