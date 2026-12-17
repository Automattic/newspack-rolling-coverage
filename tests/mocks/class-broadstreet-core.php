<?php
/**
 * Stand-in for the Broadstreet plugin.
 *
 * @package Newspack_Rolling_Coverage
 */

if ( ! class_exists( 'Broadstreet_Core' ) ) {
	/**
	 * How the plugin adds ads to content, as of Broadstreet 1.53.4: on a
	 * single post's page, every `the_content` the request runs gets an ad
	 * above it, one below it, and one after its second paragraph. Content
	 * that already holds an ad gets none between its paragraphs. On a
	 * sponsored post or page, each also gets the sponsor's ad. The real one
	 * takes the positions from its settings.
	 */
	class Broadstreet_Core {

		/**
		 * Start adding ads, as the plugin does when it loads.
		 */
		public function execute() {
			add_filter( 'the_content', [ $this, 'addAdsContent' ], 20 );
		}

		// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

		/**
		 * Fill in the timestamp macro, which the plugin does in RSS feeds.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function addRSSMacros( $content ) {
			return str_replace( '%%timestamp%%', '1700000000', $content );
		}

		/**
		 * Add the ads, and fill in the timestamp macro on any page.
		 *
		 * @param string $content Content.
		 * @return string
		 */
		public function addAdsContent( $content ) {
			$content = str_replace( '%%timestamp%%', '1700000000', $content );
			$sponsor = is_singular() && is_main_query() && get_post_meta( get_queried_object_id(), 'bs_sponsor_is_sponsored', true ) ? '<div street-address="sponsor"></div>' : '';

			if ( ! is_single() ) {
				return $content . $sponsor;
			}

			if ( false === stripos( $content, '<broadstreet-zone' ) ) {
				$pieces = preg_split( '#(?<!<p>)</p>(?!\s*</div>)#', $content );

				if ( count( $pieces ) > 2 ) {
					array_splice( $pieces, 2, 0, '</p><broadstreet-zone zone-id="in"></broadstreet-zone>' );
				}

				$content = implode( "\n\n", $pieces );
			}

			return '<broadstreet-zone zone-id="above"></broadstreet-zone>' . $content . '<broadstreet-zone zone-id="below"></broadstreet-zone>' . $sponsor;
		}

		// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
	}
}
