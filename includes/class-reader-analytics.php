<?php
/**
 * Site-wide opt-in for reader analytics events.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the feed reports what readers do, such as which entries they
 * see, to the site's analytics. Off until a site turns it on, so the plugin
 * never adds tracking a site didn't choose.
 */
class Reader_Analytics {

	/**
	 * Option holding the site's choice.
	 */
	const OPTION_KEY = 'newspack_rolling_coverage_reader_analytics';

	/**
	 * REST route for reading and saving the choice.
	 */
	const REST_ROUTE = '/settings/reader-analytics';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register REST routes for the choice.
	 */
	public static function register_routes(): void {
		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			self::REST_ROUTE,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'get_settings' ],
					'permission_callback' => [ __CLASS__, 'can_manage' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'update_settings' ],
					'permission_callback' => [ __CLASS__, 'can_manage' ],
					'args'                => [
						'enabled' => [
							'type'     => 'boolean',
							'required' => true,
						],
					],
				],
			]
		);
	}

	/**
	 * Permission check: the same as the site's other liveblog settings.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return Status_Labels::can_manage();
	}

	/**
	 * Whether the site has turned reader analytics on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) get_option( self::OPTION_KEY, false );
	}

	/**
	 * REST handler: get the site's choice.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_settings(): WP_REST_Response {
		return new WP_REST_Response( [ 'enabled' => self::is_enabled() ], 200 );
	}

	/**
	 * REST handler: save the site's choice.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function update_settings( WP_REST_Request $request ): WP_REST_Response {
		if ( $request->get_param( 'enabled' ) ) {
			update_option( self::OPTION_KEY, true, true );
		} else {
			delete_option( self::OPTION_KEY );
		}

		return self::get_settings();
	}
}
