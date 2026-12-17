<?php
/**
 * Stand-in for the Newspack plugin's wizards.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack;

if ( ! class_exists( 'Newspack\Wizards' ) ) {
	/**
	 * Present when the Newspack plugin is active.
	 */
	class Wizards {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile
}
