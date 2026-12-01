<?php
/**
 * Tests for the reader analytics opt-in.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Reader_Analytics;
use Newspack_Rolling_Coverage\Rolling_Coverage_Block;

/**
 * The feed reports reader events only once the site opts in, and never for
 * users who can write posts.
 */
class Test_Reader_Analytics extends Rolling_Coverage_TestCase {

	/**
	 * The block's view script handle. Without the build, the block is
	 * registered from its arguments, with a stand-in view script.
	 *
	 * @return string
	 */
	private function view_script_handle(): string {
		$this->register_feed_block();

		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( Rolling_Coverage_Block::BLOCK_NAME );

		if ( empty( $block_type->view_script_handles ) ) {
			wp_register_script( 'newspack-rolling-coverage-test-view', false, [], '1', true );
			$block_type->view_script_handles = [ 'newspack-rolling-coverage-test-view' ];
		}

		return $block_type->view_script_handles[0];
	}

	/**
	 * Whether the frontend config the block's view script gets turns
	 * reader tracking on.
	 *
	 * @return bool
	 */
	private function is_tracking_on(): bool {
		$handle = $this->view_script_handle();

		// wp_localize_script() appends, so read only this call's config.
		wp_scripts()->add_data( $handle, 'data', '' );
		Rolling_Coverage_Block::localize_frontend_config();

		return str_contains( (string) wp_scripts()->get_data( $handle, 'data' ), '"readerAnalyticsEnabled":"1"' );
	}

	/**
	 * Roles and whether the opt-in tracks them.
	 *
	 * @return array[]
	 */
	public function readers(): array {
		return [
			'signed-out reader' => [ null, true ],
			'subscriber'        => [ 'subscriber', true ],
			'contributor'       => [ 'contributor', false ],
			'editor'            => [ 'editor', false ],
		];
	}

	/**
	 * Without the opt-in no one is tracked; with it, readers are and users
	 * who can write posts are not.
	 *
	 * @dataProvider readers
	 *
	 * @param string|null $role       Signed-in role, or null for a visitor.
	 * @param bool        $is_tracked Whether the opt-in tracks this user.
	 */
	public function test_tracks_readers_only_after_the_site_opts_in( ?string $role, bool $is_tracked ) {
		if ( $role ) {
			self::log_in_as( $role );
		}

		$this->assertFalse( $this->is_tracking_on(), 'Tracking is off until the site opts in.' );

		update_option( Reader_Analytics::OPTION_KEY, true );

		$this->assertSame( $is_tracked, $this->is_tracking_on() );
	}

	/**
	 * The opt-in saves through its route, for users who manage the site's
	 * liveblog settings only.
	 */
	public function test_opt_in_saves_for_settings_managers_only() {
		self::log_in_as( 'author' );
		$this->assertSame( 403, self::dispatch( 'POST', Reader_Analytics::REST_ROUTE, [ 'enabled' => true ] )->get_status() );
		$this->assertFalse( Reader_Analytics::is_enabled() );

		self::log_in_as( 'editor' );
		$this->assertSame( [ 'enabled' => true ], self::dispatch( 'POST', Reader_Analytics::REST_ROUTE, [ 'enabled' => true ] )->get_data() );
		$this->assertTrue( Reader_Analytics::is_enabled() );

		$this->assertSame( [ 'enabled' => false ], self::dispatch( 'POST', Reader_Analytics::REST_ROUTE, [ 'enabled' => false ] )->get_data() );
		$this->assertFalse( Reader_Analytics::is_enabled() );
	}
}
