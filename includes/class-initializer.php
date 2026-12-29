<?php
/**
 * Newspack Rolling Coverage plugin initialization.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

defined( 'ABSPATH' ) || exit;

/**
 * Class to handle the plugin initialization.
 */
class Initializer {

	/**
	 * Runs the initialization.
	 */
	public static function init() {
		// Trigger activation/deactivation functionalities.
		register_activation_hook( NEWSPACK_ROLLING_COVERAGE_PLUGIN_FILE, [ __CLASS__, 'activation_hook' ] );
		register_deactivation_hook( NEWSPACK_ROLLING_COVERAGE_PLUGIN_FILE, [ __CLASS__, 'deactivation_hook' ] );

		self::includes();
	}

	/**
	 * Load feature classes into the WordPress lifecycle.
	 */
	private static function includes() {
		Post_Type::init();
		Summary::init();
		Taxonomy::init();
		Placements::init();
		Main_Page::init();
		Newest_Entry::init();
		Score::init();
		Slack::init();
		Breakout::init();
		Social_Sharing::init();
		Archive_Mode::init();
		Rolling_Coverage_Block::init();
		Lite_Feed::init();
		Layout::init();
		Page_Patterns::init();
		Breakout_Post_Link_Block::init();
		Entry_Bindings::init();
		Block_Category::init();
		Block_Icons::init();
		Share_Block::init();
		Ads::init();
		AI_Service::init();
		AI_Settings::init();
		Status_Labels::init();
		Latest_Label::init();
		Reader_Analytics::init();
		Breakout_Label::init();
		Readable_Accent::init();
		Entry_Name::init();
		Abilities::init();
		Schema::init();
		Updated_Date::init();
		Button_Block::init();
		Coverage_Follow_Block::init();
		Check_Updates_Block::init();
		Load_More_Block::init();
		New_Label_Block::init();
		Coverage_Status_Block::init();
		Update_Timer_Block::init();
		Scoreboard_Block::init();
		Coverage_Marquee_Block::init();
		Push_Notifications::init();
		Perfmatters::init();

		// Admin interface (only load in admin context).
		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Runs on plugin activation.
	 */
	public static function activation_hook() {
		// Register the post type and taxonomy so rewrite rules are available.
		Post_Type::register();
		Taxonomy::register();

		// Flush rewrite rules to ensure the new post type and taxonomy are available.
		flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules

		Placements::activate();

		/**
		 * Action to hook into when Rolling Coverage plugin is activated.
		 */
		do_action( 'rolling_coverage_activation' );
	}

	/**
	 * Runs on plugin deactivation.
	 */
	public static function deactivation_hook() {
		// Flush rewrite rules to ensure the new post type and taxonomy are removed.
		flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules

		// Clear any pending orphaned entry cleanup cron events.
		$timestamp = wp_next_scheduled( Post_Type::CLEANUP_CRON_HOOK );

		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, Post_Type::CLEANUP_CRON_HOOK );
		}

		wp_clear_scheduled_hook( Post_Type::CLEANUP_CRON_HOOK );

		Placements::deactivate();
		Main_Page::deactivate();

		// Clean up the Slack monitor log file and keep-alive options.
		Slack_Monitor::cleanup();

		/**
		 * Action to hook into when Rolling Coverage plugin is deactivated.
		 */
		do_action( 'rolling_coverage_deactivation' );
	}
}
