<?php
/**
 * Stand-in for Newspack Ads' settings.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Ads;

if ( ! class_exists( Settings::class ) ) {
	/**
	 * Every setting is at its empty value.
	 */
	class Settings {

		/**
		 * One setting's value.
		 *
		 * @param string $section Section.
		 * @param string $key     Key.
		 * @return mixed
		 */
		public static function get_setting( $section, $key ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			return false;
		}

		/**
		 * A section's settings.
		 *
		 * @param string $section Section.
		 * @return array
		 */
		public static function get_settings( $section ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			return [];
		}
	}
}
