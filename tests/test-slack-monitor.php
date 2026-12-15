<?php
/**
 * Tests for the Slack monitor's log.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Slack_Monitor;

/**
 * The monitor logs only while someone polls it, keeps the log in the
 * database, and hands each poll only the events it hasn't seen.
 */
class Test_Slack_Monitor extends Rolling_Coverage_TestCase {

	/**
	 * Poll the monitor as the Monitor tab does.
	 *
	 * @param int $offset The offset the previous poll returned.
	 * @return array{lines: array[], offset: int}
	 */
	private static function poll( int $offset ): array {
		$request = new WP_REST_Request( 'GET', '/' );
		$request->set_param( 'offset', $offset );

		return Slack_Monitor::handle_get_logs( $request )->get_data();
	}

	/**
	 * Messages from the log lines a poll returned.
	 *
	 * @param array{lines: array[]} $response Poll response.
	 * @return string[]
	 */
	private static function messages( array $response ): array {
		return array_column( $response['lines'], 'message' );
	}

	/**
	 * Nothing is stored while nobody watches the monitor.
	 */
	public function test_logs_nothing_while_nobody_watches() {
		Slack_Monitor::log( 'info', 'Webhook event received: message' );

		$this->assertFalse( get_option( Slack_Monitor::LOG_OPTION ) );
	}

	/**
	 * Each poll returns the events logged since the one before it, starting
	 * with the event that opens the session.
	 */
	public function test_each_poll_returns_only_new_events() {
		$first = self::poll( 0 );
		$this->assertSame( [], $first['lines'] );

		Slack_Monitor::log( 'info', 'Webhook event received: message' );
		$second = self::poll( $first['offset'] );
		$this->assertSame( [ 'Monitor started.', 'Webhook event received: message' ], self::messages( $second ) );

		Slack_Monitor::log( 'success', 'Credentials verified' );
		$third = self::poll( $second['offset'] );
		$this->assertSame( [ 'Credentials verified' ], self::messages( $third ) );
	}

	/**
	 * A log nobody polled within the keep-alive window is cleared, and the
	 * next poll starts a new session from the first event.
	 */
	public function test_abandoned_log_is_cleared() {
		$first = self::poll( 0 );
		Slack_Monitor::log( 'info', 'Before the viewer left' );
		$second = self::poll( $first['offset'] );

		update_option( Slack_Monitor::LAST_SEEN_OPTION, time() - Slack_Monitor::KEEP_ALIVE_TIMEOUT - 1, false );
		Slack_Monitor::log( 'info', 'After the viewer left' );
		$this->assertFalse( get_option( Slack_Monitor::LOG_OPTION ) );

		self::poll( $second['offset'] );
		$this->assertSame( [ 'Monitor started.' ], self::messages( self::poll( $second['offset'] ) ) );
	}

	/**
	 * The log file earlier versions kept in uploads is deleted.
	 */
	public function test_deletes_the_legacy_log_file() {
		$dir  = trailingslashit( wp_upload_dir()['basedir'] ) . 'newspack-rolling-coverage';
		$file = $dir . '/legacyLogName.php';
		wp_mkdir_p( $dir );
		file_put_contents( $file, "<?php exit; ?>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- A stand-in for the old log file.
		update_option( Slack_Monitor::LEGACY_FILENAME_OPTION, 'legacyLogName.php', false );

		self::poll( 0 );

		$this->assertFileDoesNotExist( $file );
		$this->assertFalse( get_option( Slack_Monitor::LEGACY_FILENAME_OPTION ) );
	}
}
