<?php
/**
 * Stand-in for Newspack Campaigns.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! class_exists( 'Newspack_Popups_Inserter' ) ) {
	/**
	 * How Campaigns adds prompts to a single post's page: to the first
	 * `the_content` that runs in the loop, and then no more. The real one
	 * also needs prompts picked for the page and content that still starts
	 * like the post's, and places prompts by the length of the content. This
	 * one adds a single prompt to the start.
	 */
	class Newspack_Popups_Inserter {

		/**
		 * Whether the page's prompts are in.
		 *
		 * @var bool
		 */
		private $the_content_has_rendered = false;

		/**
		 * Start adding prompts.
		 */
		public function __construct() {
			add_filter( 'the_content', [ $this, 'insert_popups_in_content' ], 1 );
		}

		/**
		 * Add the page's prompts.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function insert_popups_in_content( $content = '' ) {
			if ( $this->the_content_has_rendered || ! is_singular() || ! in_the_loop() ) {
				return $content;
			}

			$this->the_content_has_rendered = true;

			return '<!-- wp:html --><div class="newspack-popup">Prompt ' . get_the_ID() . '</div><!-- /wp:html -->' . $content;
		}
	}
}
