<?php
/**
 * Real-time Slack event monitor.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a short log of Slack integration events while someone watches the
 * Monitor tab. The tab's polling is the keep-alive signal: logging starts
 * with the first poll and stops, with the log cleared, once polls stop.
 *
 * The log lives in one option that is not autoloaded, so nothing is written
 * to the filesystem. Each entry carries a sequence number, and a poll asks
 * for the entries after the last one it saw. Two webhooks logging at the
 * same moment can each save over the other's entry; the monitor is a live
 * troubleshooting view, so it accepts that rather than locking.
 */
class Slack_Monitor {

	/**
	 * Most entries the log keeps; older ones drop first.
	 */
	const MAX_ENTRIES = 500;

	/**
	 * Option key storing the timestamp of the last logs poll. Acts as
	 * the monitor keep-alive signal: logging starts on the first poll and
	 * the log is cleared once the stamp is stale or missing.
	 */
	const LAST_SEEN_OPTION = 'rolling_coverage_slack_monitor_last_seen';

	/**
	 * Option key storing the log: the next sequence number and the entries.
	 */
	const LOG_OPTION = 'newspack_rolling_coverage_slack_monitor_log';

	/**
	 * Option key versions up to 0.3.0 kept the log file's random name
	 * under, in uploads/newspack-rolling-coverage/. cleanup_legacy_file()
	 * deletes that file.
	 */
	const LEGACY_FILENAME_OPTION = 'rolling_coverage_slack_monitor_filename';

	/**
	 * How long (seconds) after the last poll before the log is considered
	 * abandoned and cleared by a subsequent log() call.
	 */
	const KEEP_ALIVE_TIMEOUT = 120; // 2 minutes.

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'rolling_coverage_slack_channel_linked', [ __CLASS__, 'on_channel_linked' ], 10, 2 );
		add_action( 'rolling_coverage_slack_channel_unlinked', [ __CLASS__, 'on_channel_unlinked' ], 10, 1 );
		add_action( 'rolling_coverage_slack_security_event', [ __CLASS__, 'on_security_event' ], 10, 2 );
	}

	/**
	 * Clear the log and keep-alive options during plugin deactivation.
	 */
	public static function cleanup(): void {
		self::cleanup_legacy_file();
		delete_option( self::LOG_OPTION );
		delete_option( self::LAST_SEEN_OPTION );
	}

	/**
	 * Register REST routes for the monitor.
	 */
	public static function register_routes() {
		register_rest_route(
			Slack::REST_NAMESPACE,
			'/slack/monitor/logs',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'handle_get_logs' ],
				'permission_callback' => [ __CLASS__, 'can_monitor' ],
				'args'                => [
					'offset' => [
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Permission check: user must be able to manage options.
	 *
	 * @return bool
	 */
	public static function can_monitor(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Whether someone polled the monitor within the keep-alive window.
	 *
	 * @return bool
	 */
	private static function is_watched(): bool {
		$last_seen = (int) get_option( self::LAST_SEEN_OPTION, 0 );

		return $last_seen > 0 && ( time() - $last_seen ) < self::KEEP_ALIVE_TIMEOUT;
	}

	/**
	 * The stored log.
	 *
	 * @return array{next: int, entries: array<int, array{seq: int, entry: array}>}
	 */
	private static function get_log(): array {
		$log = get_option( self::LOG_OPTION );

		if ( ! is_array( $log ) || ! isset( $log['next'], $log['entries'] ) || ! is_array( $log['entries'] ) ) {
			return [
				'next'    => 1,
				'entries' => [],
			];
		}

		return $log;
	}

	/**
	 * Delete the log file versions up to 0.3.0 kept in uploads, and the
	 * option that named it.
	 */
	private static function cleanup_legacy_file(): void {
		$filename = (string) get_option( self::LEGACY_FILENAME_OPTION, '' );

		if ( '' === $filename ) {
			return;
		}

		$uploads = wp_upload_dir( null, false );

		if ( empty( $uploads['error'] ) ) {
			wp_delete_file( trailingslashit( $uploads['basedir'] ) . 'newspack-rolling-coverage/' . sanitize_file_name( $filename ) );
		}

		delete_option( self::LEGACY_FILENAME_OPTION );
	}

	/**
	 * Add an entry to the log. No-ops unless someone is watching the
	 * monitor, and clears a log left from a session nobody watches anymore.
	 *
	 * Wrapped in try/catch so monitor failures never break webhooks.
	 *
	 * @param string $level   Log level: info, warning, error, success.
	 * @param string $message Human-readable message.
	 * @param array  $context Optional key-value context.
	 */
	public static function log( string $level, string $message, array $context = [] ): void {
		try {
			if ( ! self::is_watched() ) {
				if ( false !== get_option( self::LOG_OPTION ) ) {
					delete_option( self::LOG_OPTION );
				}

				return;
			}

			$log   = self::get_log();
			$entry = [
				'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'level'     => $level,
				'message'   => $message,
				'context'   => $context,
			];

			$log['entries'][] = [
				'seq'   => $log['next'],
				'entry' => $entry,
			];
			++$log['next'];

			if ( count( $log['entries'] ) > self::MAX_ENTRIES ) {
				$log['entries'] = array_slice( $log['entries'], -self::MAX_ENTRIES );
			}

			update_option( self::LOG_OPTION, $log, false );
		} catch ( Throwable $e ) {
			error_log( 'Slack_Monitor::log failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}
	}

	/**
	 * REST: get the log entries after the last one the caller saw. Each
	 * poll doubles as the monitor keep-alive signal: the first poll of a
	 * session starts a fresh log, and every poll refreshes the last-seen
	 * stamp so log() keeps writing.
	 *
	 * @param WP_REST_Request $request Request object. Its `offset` is the
	 *                                 `offset` the previous poll returned.
	 * @return WP_REST_Response
	 */
	public static function handle_get_logs( WP_REST_Request $request ): WP_REST_Response {
		$offset = (int) $request->get_param( 'offset' );

		self::cleanup_legacy_file();

		// First poll of a session (or after a stale cleanup): start a fresh log.
		if ( ! self::is_watched() ) {
			delete_option( self::LOG_OPTION );
			update_option( self::LAST_SEEN_OPTION, time(), false );
			self::log( 'info', 'Monitor started.' );

			// The next poll reads the log from its start, "Monitor started." first.
			return new WP_REST_Response(
				[
					'lines'  => [],
					'offset' => 0,
				]
			);
		}

		// Refresh keep-alive: this poll is proof someone is watching.
		update_option( self::LAST_SEEN_OPTION, time(), false );

		$log = self::get_log();

		// A log that restarted since the caller's last poll starts over.
		if ( $offset >= $log['next'] ) {
			$offset = 0;
		}

		$lines = [];

		foreach ( $log['entries'] as $item ) {
			if ( (int) $item['seq'] > $offset ) {
				$lines[] = $item['entry'];
			}
		}

		return new WP_REST_Response(
			[
				'lines'  => $lines,
				'offset' => $log['next'] - 1,
			]
		);
	}

	/**
	 * Action: channel linked.
	 *
	 * @param string $channel_id Slack channel ID.
	 * @param int    $term_id    Coverage term ID.
	 */
	public static function on_channel_linked( $channel_id, $term_id ): void {
		self::log(
			'success',
			'Channel linked to liveblog',
			[
				'channel_id' => $channel_id,
				'term_id'    => $term_id,
			]
		);
	}

	/**
	 * Action: channel unlinked.
	 *
	 * @param string $channel_id Slack channel ID.
	 */
	public static function on_channel_unlinked( $channel_id ): void {
		self::log( 'info', 'Channel unlinked from liveblog', [ 'channel_id' => $channel_id ] );
	}

	/**
	 * Action: security event.
	 *
	 * @param string $type Event type.
	 * @param array  $data Context data.
	 */
	public static function on_security_event( $type, $data ): void {
		$level = in_array( $type, [ 'signature_mismatch', 'replay_attack_attempt' ], true ) ? 'error' : 'warning';
		self::log( $level, "Security event: {$type}", is_array( $data ) ? $data : [ 'data' => $data ] );
	}
}
