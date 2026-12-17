<?php
/**
 * Stand-in for Newspack Ads' Google Ad Manager model.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Ads\Providers;

if ( ! class_exists( GAM_Model::class ) ) {
	/**
	 * Holds the ad slots rendered in the request, and their targeting.
	 */
	class GAM_Model {

		/**
		 * Slots by the unique ID of the ad.
		 *
		 * @var array
		 */
		public static $slots = [];

		/**
		 * The network code of the parent network.
		 *
		 * @return string
		 */
		public static function get_parent_network_code() {
			return '';
		}

		/**
		 * The active network code.
		 *
		 * @return string
		 */
		public static function get_active_network_code() {
			return '12345';
		}

		/**
		 * The ad unit's sizes by viewport width.
		 *
		 * @param array $ad_unit Ad unit.
		 * @return array
		 */
		public static function get_ad_unit_size_map( $ad_unit ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			return [];
		}

		/**
		 * The ad's targeting. As in the real one, a post's details are in it
		 * only on that post's page, and come from the globals the loop sets.
		 *
		 * @param array $ad_unit Ad unit.
		 * @return array
		 */
		public static function get_ad_targeting( $ad_unit ) {
			$targeting = [ 'site' => 'example' ];

			if ( is_singular() ) {
				$categories = get_the_terms( get_the_ID(), 'category' );

				$targeting['slug']     = get_post_field( 'post_name' );
				$targeting['category'] = is_array( $categories ) ? wp_list_pluck( $categories, 'slug' ) : [];
				$targeting['author']   = [ get_the_author_meta( 'user_login' ) ];
				$targeting['ID']       = get_the_ID();
			}

			return apply_filters( 'newspack_ads_ad_targeting', $targeting, $ad_unit );
		}
	}
}
