<?php
/**
 * Register the rolling_coverage_entry custom post type.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Handles registration of the rolling_coverage_entry custom post type,
 * its post-meta, REST endpoints for entry restore operations, and its
 * custom entries-view REST endpoint used by the admin DataViews.
 */
class Post_Type {

	const CPT_SLUG  = 'rolling_cov_entry'; // WP limits post type slugs to 20 characters.
	const REST_BASE = 'rolling-coverage-entries';

	// REST field name for the pinned boolean.
	const PINNED_REST_FIELD = 'pinned';

	// REST field name for the entry's coverage term's status.
	const COVERAGE_STATUS_REST_FIELD = 'coverageStatus';

	// Option key for the pinned entry IDs. Autoloaded array of post IDs. Isolates pinned state to this CPT, avoiding pollution of the global sticky_posts option.
	const PINNED_OPTION_KEY = 'rolling_coverage_pinned_entries';

	// Query var used to opt out of pinned-first ordering for a specific query.
	const SKIP_PIN_ORDER_VAR = 'rolling_coverage_skip_pin_order';

	// Query var hide_entries_from_main_query() sets to the terms cache version, so core's cached result of a main query for entries is renewed when coverages change.
	const COVERAGES_VERSION_VAR = 'rolling_coverage_coverages_version';

	// Source related meta key for any chat-source adapter (Slack now, others in future).
	const META_ENTRY_SOURCE = 'rolling_coverage_entry_source';

	// Set when an entry's title came from its source message, such as a Slack message's first line, so layouts without titles show it, edits included. A title an editor gives an entry whose message had none stays hidden there.
	const META_TITLE_FROM_SOURCE = '_rolling_coverage_title_from_source';

	// Slack integration post-meta keys.
	const META_SLACK_TS          = 'rolling_coverage_slack_ts';
	const META_SLACK_USER_ID     = 'rolling_coverage_slack_user_id';
	const META_SLACK_AUTHOR_NAME = 'rolling_coverage_slack_author_name';
	const META_SLACK_CHANNEL_ID  = 'rolling_coverage_slack_channel_id';
	const META_SLACK_THREAD_TS   = 'rolling_coverage_slack_thread_ts';

	// Generic chat-source post-meta key: the canonical dedup key for any chat-source adapter
	// Used by Entry_Ingestion_Service::ingest()'s add_option mutex and meta_query dedup.
	const META_SOURCE_REF = 'rolling_coverage_source_ref';

	// Protected post-meta key recording the GMT time an entry first reached 'publish'.
	const META_PUBLISHED_GMT = '_rolling_coverage_published_gmt';

	// Protected post-meta key recording the GMT time an entry last left 'publish', which readers may still have on their pages.
	const META_UNPUBLISHED_GMT = '_rolling_coverage_unpublished_gmt';

	// Protected post-meta key marking an entry whose date an editor set by hand, which its first publish keeps.
	const META_DATE_SET = '_rolling_coverage_date_set';

	// Entries-view endpoint constants.
	const PER_PAGE_MAX = 100;

	/**
	 * Statuses returned by the page-mode and sync-mode endpoints. Includes
	 * `trash` so trashed entries appear alongside other statuses.
	 *
	 * Every role may request every status. What a user actually sees is
	 * bounded by authorship, not by role: `author_scope_where()` limits
	 * non-editors to their own entries (plus other authors' published
	 * entries), so one user can never see another user's trash or drafts.
	 */
	const ALLOWED_STATUSES = [ 'publish', 'draft', 'pending', 'future', 'private', 'trash' ];

	/**
	 * Statuses that make an entry visible to every logged-in user regardless
	 * of authorship (mirrors core's public post statuses).
	 */
	const PUBLIC_STATUSES = [ 'publish', 'future' ];

	/**
	 * Capability required to see and act on every entry regardless of
	 * author. WordPress maps this to Editor and above.
	 */
	const EDIT_ENTRIES_CAP = 'edit_others_posts';

	/**
	 * Taxonomies the entries list's Reassign drawer sets, keyed by the
	 * request parameter that carries each.
	 */
	const DETAILS_TAXONOMIES = [
		'categories' => 'category',
		'tags'       => 'post_tag',
	];

	/**
	 * Query var flagging that a query must be scoped to the entries the
	 * current user may see. Value is the scope: 'author' (own entries plus
	 * others' published), 'own' (own entries only), 'editable' (own entries
	 * the user can `edit_post`, matching the core edit-context collection), or
	 * 'all' (no restriction). Absent means no author restriction.
	 */
	const AUTHOR_SCOPE_VAR = 'rolling_coverage_author_scope';

	/**
	 * How many of a coverage's entries, newest first, are read for the
	 * people the entries list's Author filter offers. Anyone credited only
	 * on older entries is still found by their name in the Author column.
	 */
	const AUTHOR_LIST_ENTRIES = 2000;

	const ALLOWED_ORDERBY = [ 'date', 'modified' ];
	const ALLOWED_ORDER   = [ 'asc', 'desc' ];

	// Cron hook for orphaned entry cleanup after coverage deletion.
	const CLEANUP_CRON_HOOK = 'rolling_coverage_cleanup_orphaned_entries';

	// Max entries to delete per cron batch.
	const CLEANUP_BATCH_SIZE = 50;

	/**
	 * Whether the entry being inserted was given a date, kept from the
	 * `wp_insert_post_data` filter until the entry has an ID.
	 *
	 * @var bool
	 */
	private static $date_set_on_insert = false;

	/**
	 * Author-scoping level for the current user's entry queries.
	 *
	 * - 'all'    Editors and above: every author's entries.
	 * - 'author' Authors: their own entries plus others' published entries.
	 * - 'own'    Contributors and below: only their own entries.
	 *
	 * @return string One of 'all', 'author', 'own'.
	 */
	private static function entry_visibility_scope(): string {
		if ( current_user_can( self::EDIT_ENTRIES_CAP ) ) {
			return 'all';
		}

		return current_user_can( 'publish_posts' ) ? 'author' : 'own';
	}

	/**
	 * Author scope for the core entries collection in the `edit` context.
	 *
	 * Core drops entries the user cannot `edit_post` from the response body
	 * but still counts them in `X-WP-Total`, so the query must be narrowed to
	 * the same set. Editors see everything; users who can `edit_published_posts`
	 * (authors) can edit all their own entries; everyone else is limited to
	 * their own non-published entries (matching core's meta-cap rule).
	 *
	 * @return string One of 'all', 'own', 'editable'.
	 */
	private static function entry_edit_scope(): string {
		if ( current_user_can( self::EDIT_ENTRIES_CAP ) ) {
			return 'all';
		}

		return current_user_can( 'edit_published_posts' ) ? 'own' : 'editable';
	}

	/**
	 * Restrict a WP_Query to the current user's visible entries.
	 *
	 * Adds an author/status WHERE clause when the query carries
	 * AUTHOR_SCOPE_VAR. No-op for Editors and above or unscoped queries.
	 *
	 * @param string   $where Current WHERE clause.
	 * @param WP_Query $query The query instance.
	 * @return string Filtered WHERE clause.
	 */
	public static function author_scope_where( string $where, WP_Query $query ): string {
		$scope = $query->get( self::AUTHOR_SCOPE_VAR );

		if ( ! in_array( $scope, [ 'own', 'author', 'editable' ], true ) ) {
			return $where;
		}

		global $wpdb;

		$user_id = get_current_user_id();

		if ( 'own' === $scope ) {
			return $where . $wpdb->prepare( " AND {$wpdb->posts}.post_author = %d", $user_id );
		}

		if ( 'editable' === $scope ) {
			// Only entries the user can edit_post: own, not published or
			// scheduled, and not trashed after being published or scheduled.
			$sql = " AND {$wpdb->posts}.post_author = %d
				AND {$wpdb->posts}.post_status NOT IN ('publish', 'future')
				AND NOT (
					{$wpdb->posts}.post_status = 'trash'
					AND EXISTS (
						SELECT 1 FROM {$wpdb->postmeta}
						WHERE {$wpdb->postmeta}.post_id = {$wpdb->posts}.ID
						AND {$wpdb->postmeta}.meta_key = '_wp_trash_meta_status'
						AND {$wpdb->postmeta}.meta_value IN ('publish', 'future')
					)
				)";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The only dynamic values are the user id placeholder and core table names.
			return $where . $wpdb->prepare( $sql, $user_id );
		}

		// Authors additionally see others' publicly visible entries.
		$statuses            = self::PUBLIC_STATUSES;
		$public_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$params              = array_merge( [ $user_id ], $statuses );

		$sql = " AND ({$wpdb->posts}.post_author = %d OR {$wpdb->posts}.post_status IN ({$public_placeholders}))";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $public_placeholders is a generated list of %s placeholders, not user input; values are passed to prepare().
		return $where . $wpdb->prepare( $sql, $params );
	}

	/**
	 * Meta keys that are sensitive and should only be exposed in the edit
	 * context. Core gates the edit context on the `edit_post` meta cap, and
	 * read access is blocked separately for the `view` context (see
	 * filter_rest_response()).
	 */
	const RESTRICTED_META = [
		self::META_SLACK_TS,
		self::META_SLACK_USER_ID,
		self::META_SLACK_AUTHOR_NAME,
		self::META_SLACK_CHANNEL_ID,
		self::META_SLACK_THREAD_TS,
		self::META_SOURCE_REF,
	];

	/**
	 * Post-meta key storing the original coverage term ID at trash time.
	 */
	const META_ORIGINAL_COVERAGE_ID = 'rolling_coverage_original_coverage_id';

	/**
	 * Post-meta key storing the original coverage name at trash time.
	 */
	const META_ORIGINAL_COVERAGE_NAME = 'rolling_coverage_original_coverage_name';

	/**
	 * Post-meta key storing the original coverage slug at trash time.
	 */
	const META_ORIGINAL_COVERAGE_SLUG = 'rolling_coverage_original_coverage_slug';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register' ] );
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'set_object_terms', [ __CLASS__, 'sync_coverage_context_meta' ], 10, 6 );
		add_action( 'rest_api_init', [ __CLASS__, 'register_pinned_rest_field' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_coverage_status_rest_field' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_newspack_author_rest_field' ], 11 );
		add_filter( 'newspack_bylines_post_types', [ __CLASS__, 'add_to_newspack_bylines' ] );
		add_filter( 'posts_orderby', [ __CLASS__, 'orderby_pinned_first' ], 10, 2 );
		add_filter( 'rest_prepare_' . self::CPT_SLUG, [ __CLASS__, 'filter_rest_response' ], 10, 3 );
		add_action( 'save_post_' . self::CPT_SLUG, [ __CLASS__, 'on_save_post' ], 10, 2 );
		add_filter( 'wp_insert_post_data', [ __CLASS__, 'normalize_entry_gmt_dates' ], 10, 2 );
		add_action( 'save_post_' . self::CPT_SLUG, [ __CLASS__, 'record_date_set_on_insert' ], 10, 3 );
		// Before stamp_publish_modified_gmt() at priority 5, so the entry's modified date is never older than its date.
		add_action( 'transition_post_status', [ __CLASS__, 'date_entry_at_first_publish' ], 4, 3 );
		// Before record_entry_published_gmt() at priority 10 and Rolling_Coverage_Block::update_coverage_last_modified() at 11, which copy the stamped date.
		add_action( 'transition_post_status', [ __CLASS__, 'stamp_publish_modified_gmt' ], 5, 3 );
		add_action( 'transition_post_status', [ __CLASS__, 'record_entry_published_gmt' ], 10, 3 );
		add_action( 'transition_post_status', [ __CLASS__, 'record_entry_unpublished' ], 10, 3 );
		add_action( 'set_object_terms', [ __CLASS__, 'on_set_object_terms' ], 10, 6 );
		add_action( 'trashed_post', [ __CLASS__, 'on_trash_post' ] );
		add_action( 'before_delete_post', [ __CLASS__, 'on_delete_post' ] );
		add_filter( 'rest_' . self::CPT_SLUG . '_query', [ __CLASS__, 'filter_rest_query' ], 10, 2 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'hide_entry_rest_record' ], 10, 3 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'hide_entry_seo_head' ], 10, 3 );
		add_filter( 'posts_where', [ __CLASS__, 'hide_entries_from_main_query' ], 10, 2 );
		add_filter( 'is_post_embeddable', [ __CLASS__, 'hide_entry_embed' ], 10, 2 );
		add_filter( 'posts_where', [ __CLASS__, 'author_scope_where' ], 10, 2 );
		add_action( self::CLEANUP_CRON_HOOK, [ __CLASS__, 'cleanup_orphaned_entries' ] );
	}

	/**
	 * Register the custom post type.
	 */
	public static function register() {
		register_post_type(
			self::CPT_SLUG,
			[
				'labels'              => [
					'name'                     => __( 'Entries', 'newspack-rolling-coverage' ),
					'singular_name'            => __( 'Entry', 'newspack-rolling-coverage' ),
					'add_new_item'             => __( 'Add Entry', 'newspack-rolling-coverage' ),
					'edit_item'                => __( 'Edit Entry', 'newspack-rolling-coverage' ),
					'new_item'                 => __( 'New Entry', 'newspack-rolling-coverage' ),
					'view_item'                => __( 'View Entry', 'newspack-rolling-coverage' ),
					'view_items'               => __( 'View Entries', 'newspack-rolling-coverage' ),
					'search_items'             => __( 'Search Entries', 'newspack-rolling-coverage' ),
					'not_found'                => __( 'No entries found.', 'newspack-rolling-coverage' ),
					'all_items'                => __( 'All Entries', 'newspack-rolling-coverage' ),
					'item_published'           => __( 'Entry published.', 'newspack-rolling-coverage' ),
					'item_published_privately' => __( 'Entry published privately.', 'newspack-rolling-coverage' ),
					'item_reverted_to_draft'   => __( 'Entry reverted to draft.', 'newspack-rolling-coverage' ),
					'item_scheduled'           => __( 'Entry scheduled.', 'newspack-rolling-coverage' ),
					'item_updated'             => __( 'Entry updated.', 'newspack-rolling-coverage' ),
					'item_trashed'             => __( 'Entry trashed.', 'newspack-rolling-coverage' ),
				],
				'description'         => __( 'Individual entries within a liveblog.', 'newspack-rolling-coverage' ),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => true,
				'show_in_rest'        => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'query_var'           => false,
				'rest_base'           => self::REST_BASE,
				'supports'            => [ 'title', 'editor', 'author', 'revisions', 'custom-fields', 'thumbnail' ],
				'taxonomies'          => [
					Taxonomy::TAXONOMY_SLUG,
					'category',
					'post_tag',
				],
				'rewrite'             => [
					'slug'       => 'rolling-cov-entry',
					'with_front' => false,
				],
				'can_export'          => true,
				'delete_with_user'    => false,
			]
		);

		// Post-meta for any chat-source adapter (Slack now, others in future).
		$source_meta = [
			// Entry origin: 'slack' for Slack-ingested entries, 'wordpress' for admin-created; drives the entries list's source marker and Source filter.
			self::META_ENTRY_SOURCE      => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
				'default'      => 'wordpress',
			],
			// Original Slack message timestamp; used to deduplicate entries on Slack webhook retries.
			self::META_SLACK_TS          => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
			// Slack user ID of the message author; provenance only (the WP post author is always the bot user).
			self::META_SLACK_USER_ID     => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
			// Display name of the Slack message author; shown via the author-display filter as "Slack: {name}".
			self::META_SLACK_AUTHOR_NAME => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
			// Slack channel ID the entry was ingested from; links an entry back to its source channel.
			self::META_SLACK_CHANNEL_ID  => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
			// Thread timestamp when the message was a threaded reply.
			self::META_SLACK_THREAD_TS   => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
			// Generic source-ref: the platform-agnostic canonical dedup key written with unique=true
			// by Entry_Ingestion_Service::ingest() — REST-exposed for REST-side filter/dedup queries.
			self::META_SOURCE_REF        => [
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			],
		];

		foreach ( $source_meta as $meta_key => $meta_args ) {
			register_post_meta( self::CPT_SLUG, $meta_key, $meta_args );
		}
	}

	/**
	 * Add the generated excerpt to edit responses, and strip sensitive
	 * Slack/source meta from the REST response for requests
	 * that are not in the edit context. The edit context requires the
	 * `edit_post` meta cap for the specific post, so requests without it
	 * (view context) will have these meta keys removed.
	 *
	 * META_ENTRY_SOURCE is left exposed because it is non-sensitive (a
	 * simple source identifier) and may be used by the frontend.
	 *
	 * @param \WP_REST_Response $response The REST response object.
	 * @param \WP_Post          $post     Post object.
	 * @param \WP_REST_Request  $request  Full details about the request.
	 * @return \WP_REST_Response Filtered response.
	 */
	public static function filter_rest_response( \WP_REST_Response $response, \WP_Post $post, \WP_REST_Request $request ): \WP_REST_Response {
		$context = $request->get_param( 'context' );

		if ( 'edit' === $context ) {
			$fields = wp_parse_list( $request->get_param( '_fields' ) ?? '' );

			if ( ! $fields || rest_is_field_included( 'excerpt', $fields ) ) {
				$data            = $response->get_data();
				$data['excerpt'] = self::get_editor_excerpt( $post );
				$response->set_data( $data );
			}

			return $response;
		}

		$data = $response->get_data();

		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			foreach ( self::RESTRICTED_META as $meta_key ) {
				unset( $data['meta'][ $meta_key ] );
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Filter the WP_Query args for the entries REST endpoint so that
	 * entries from trashed or permanently deleted coverages are not
	 * exposed in non-edit (public) context.
	 *
	 * Adds a tax_query clause that only matches entries assigned to
	 * non-trashed coverage terms, ANDed with the request's own taxonomy
	 * filters. This also excludes orphaned entries (no coverage term)
	 * since the operator is IN.
	 *
	 * Edit context (admin) is not filtered so trashed entries remain
	 * visible in the admin.
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return array Filtered query arguments.
	 */
	public static function filter_rest_query( array $args, \WP_REST_Request $request ): array {
		// The core route lists the Summary with the entries, flagged by its isSummary field.
		$args[ Summary::QUERY_VAR ] = 'include';

		if ( 'edit' === $request->get_param( 'context' ) ) {
			// Core drops uneditable entries from the body but counts them in
			// X-WP-Total, so core-data fails unless the query is scoped too.
			$args[ self::AUTHOR_SCOPE_VAR ] = self::entry_edit_scope();

			return $args;
		}

		// Get all non-trashed coverage term IDs in a single query.
		$active_term_ids = get_terms(
			[
				'taxonomy'   => Taxonomy::TAXONOMY_SLUG,
				'fields'     => 'ids',
				'hide_empty' => false,
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => Taxonomy::STATUS_META_KEY,
						'value'   => 'trash',
						'compare' => 'NOT LIKE',
					],
				],
			]
		);

		$tax_query = [
			'relation' => 'AND',
			[
				'taxonomy' => Taxonomy::TAXONOMY_SLUG,
				'field'    => 'term_id',
				'terms'    => is_array( $active_term_ids ) && ! empty( $active_term_ids ) ? $active_term_ids : [ 0 ],
				'operator' => 'IN',
			],
		];

		if ( ! empty( $args['tax_query'] ) ) {
			$tax_query[] = $args['tax_query'];
		}

		$args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query

		return $args;
	}

	/**
	 * Whether an entry is hidden from readers because none of its coverages
	 * exists outside the trash.
	 *
	 * Trashing a coverage leaves its entries published, as does deleting one
	 * until the cleanup removes them, so the ways readers reach an entry check
	 * its coverage as well as its own status. The feed and the entries list
	 * (filter_rest_query()) check it themselves, and hide_entries_from_main_query()
	 * applies this rule in SQL. The entry's REST record, its Yoast SEO head and
	 * its oEmbed data check it here.
	 *
	 * @param WP_Post $entry Entry post.
	 * @return bool
	 */
	public static function is_hidden_by_coverage( WP_Post $entry ): bool {
		$coverages = get_the_terms( $entry, Taxonomy::TAXONOMY_SLUG );

		if ( ! is_array( $coverages ) ) {
			return true;
		}

		foreach ( $coverages as $coverage ) {
			if ( 'trash' !== get_term_meta( $coverage->term_id, Taxonomy::STATUS_META_KEY, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Leave entries hidden by their coverage out of every front-end main query
	 * that can return entries. An entry's permalink then answers with a 404
	 * for every visitor, as a post in the trash does, and listings such as
	 * `?post_type=rolling_cov_entry`, alone or mixed with other post types,
	 * and their feeds leave the entries out.
	 *
	 * The clause is is_hidden_by_coverage() in SQL, so the two change
	 * together. Filtering the query rather than its results keeps a listing's
	 * pagination right, and leaves the theme, the embed template
	 * (`?embed=true`) and Social_Sharing::redirect_entry_to_canonical()
	 * nothing to show or redirect for a hidden entry's permalink.
	 *
	 * Core caches a query's result under its query vars and SQL, renewed when
	 * posts change. The clause also depends on which coverages an entry is
	 * in, so the terms cache version joins the query vars, renewing the
	 * cached result when a coverage or an entry's coverages change too.
	 *
	 * @param string   $where The query's WHERE clause.
	 * @param WP_Query $query The query.
	 * @return string Filtered WHERE clause.
	 */
	public static function hide_entries_from_main_query( string $where, WP_Query $query ): string {
		if ( is_admin() || ! $query->is_main_query() || ! in_array( self::CPT_SLUG, (array) $query->get( 'post_type' ), true ) ) {
			return $where;
		}

		$query->set( self::COVERAGES_VERSION_VAR, wp_cache_get_last_changed( 'terms' ) );

		global $wpdb;

		$trashed_ids = get_terms(
			[
				'taxonomy'   => Taxonomy::TAXONOMY_SLUG,
				'fields'     => 'ids',
				'hide_empty' => false,
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => Taxonomy::STATUS_META_KEY,
						'value' => 'trash',
					],
				],
			]
		);
		$trashed_ids = is_array( $trashed_ids ) ? array_map( 'intval', $trashed_ids ) : [];
		$not_trashed = $trashed_ids ? ' AND tt.term_id NOT IN (' . implode( ',', $trashed_ids ) . ')' : '';

		$sql = " AND ( {$wpdb->posts}.post_type <> %s OR EXISTS (
			SELECT 1 FROM {$wpdb->term_relationships} AS tr
			INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy = %s{$not_trashed}
		) )";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The only dynamic values are the placeholders, core table names and a list of integer term IDs.
		return $where . $wpdb->prepare( $sql, self::CPT_SLUG, Taxonomy::TAXONOMY_SLUG );
	}

	/**
	 * Answer a request for one entry hidden by its coverage as if the entry
	 * did not exist, outside the edit context the admin uses, matching what
	 * filter_rest_query() leaves out of the entries list.
	 *
	 * Any posts controller's single-item handler is checked, not only the
	 * entries route's: the others refuse an entry's ID anyway, and matching
	 * the entries controller by instance would stop matching if the post type
	 * were registered again. The ID is read the way core's handler reads it:
	 * a query string `id` outranks the route's, and reading only the route's
	 * would check one entry while core serves another.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result so far.
	 * @param array|mixed                                      $handler  Route handler used for the request.
	 * @param WP_REST_Request|mixed                            $request  Request.
	 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
	 */
	public static function hide_entry_rest_record( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! is_array( $handler ) || ! $request instanceof WP_REST_Request || 'edit' === $request->get_param( 'context' ) ) {
			return $response;
		}

		$callback = $handler['callback'] ?? null;

		if ( ! is_array( $callback ) || ! ( $callback[0] ?? null ) instanceof WP_REST_Posts_Controller || 'get_item' !== ( $callback[1] ?? null ) ) {
			return $response;
		}

		$entry = get_post( (int) $request->get_param( 'id' ) );

		if ( ! $entry instanceof WP_Post || self::CPT_SLUG !== $entry->post_type || ! self::is_hidden_by_coverage( $entry ) ) {
			return $response;
		}

		return new WP_Error(
			'rest_post_invalid_id',
			__( 'Invalid post ID.', 'newspack-rolling-coverage' ),
			[ 'status' => 404 ]
		);
	}

	/**
	 * Answer Yoast SEO's public head route with a 404 for the permalink of an
	 * entry hidden by its coverage. The route builds the entry's title and
	 * description from Yoast's own stored copy of the entry, which trashing
	 * the coverage doesn't change, and the description defaults to the start
	 * of the entry's text.
	 *
	 * The route is recognized by its handler, not its path, which core also
	 * dispatches with a trailing newline. The URL is read as Yoast reads it,
	 * by host and path alone: url_to_postid() would otherwise answer for a
	 * `p=` in the query string that Yoast ignores.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result so far.
	 * @param array|mixed                                      $handler  Route handler used for the request.
	 * @param WP_REST_Request|mixed                            $request  Request.
	 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
	 */
	public static function hide_entry_seo_head( $response, $handler, $request ) {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;

		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || ! is_array( $callback ) || ! is_a( $callback[0] ?? null, 'Yoast\WP\SEO\Routes\Indexables_Head_Route' ) || 'get_head' !== ( $callback[1] ?? null ) ) {
			return $response;
		}

		$url = wp_parse_url( esc_url_raw( utf8_uri_encode( (string) $request->get_param( 'url' ) ) ) );

		if ( empty( $url['host'] ) || empty( $url['path'] ) ) {
			return $response;
		}

		$entry = get_post( url_to_postid( '//' . $url['host'] . $url['path'] ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid -- Runs only for Yoast's head route.

		if ( ! $entry instanceof WP_Post || self::CPT_SLUG !== $entry->post_type || ! self::is_hidden_by_coverage( $entry ) ) {
			return $response;
		}

		return new WP_Error(
			'rest_post_invalid_id',
			__( 'Invalid post ID.', 'newspack-rolling-coverage' ),
			[ 'status' => 404 ]
		);
	}

	/**
	 * Keep an entry hidden by its coverage out of oEmbed, whose response
	 * carries the entry's title.
	 *
	 * @param bool|mixed    $is_embeddable Whether the post can be embedded.
	 * @param WP_Post|mixed $post          Post.
	 * @return bool|mixed
	 */
	public static function hide_entry_embed( $is_embeddable, $post ) {
		if ( ! $is_embeddable || ! $post instanceof WP_Post || self::CPT_SLUG !== $post->post_type ) {
			return $is_embeddable;
		}

		return ! self::is_hidden_by_coverage( $post );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<term_id>\d+)/entries-view',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'get_entries_view' ],
				'permission_callback' => [ __CLASS__, 'check_permission' ],
				'args'                => [
					'term_id'                 => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_term_id' ],
					],
					'page'                    => [
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					],
					'per_page'                => [
						'type'    => 'integer',
						'default' => self::PER_PAGE_MAX,
						'minimum' => 1,
						'maximum' => self::PER_PAGE_MAX,
					],
					'orderby'                 => [
						'type'    => 'string',
						'default' => 'date',
						'enum'    => self::ALLOWED_ORDERBY,
					],
					'order'                   => [
						'type'    => 'string',
						'default' => 'desc',
						'enum'    => self::ALLOWED_ORDER,
					],
					'search'                  => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'status'                  => [
						// CSV validated by parse_statuses().
						'type' => 'string',
					],
					'status_exclude'          => [
						// CSV validated by parse_excluded_statuses().
						'type' => 'string',
					],
					'source'                  => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'source_exclude'          => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'author'                  => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'title'                   => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'post_id'                 => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'breakout_status'         => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'breakout_status_exclude' => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'archived'                => [
						// '1' = only archived entries, '0' = only not-archived.
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'category_search'         => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'tag_search'              => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'date_filter'             => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'modified_filter'         => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'since'                   => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ __CLASS__, 'validate_since' ],
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<coverage_id>\d+)/entries',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_create_entry' ],
				'permission_callback' => [ __CLASS__, 'can_create_entries' ],
				'args'                => [
					'coverage_id' => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_numeric_id' ],
					],
					'summary'     => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/coverages/(?P<coverage_id>\d+)/generate-key-takeaways',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_generate_key_takeaways' ],
				'permission_callback' => [ __CLASS__, 'can_generate_key_takeaways' ],
				'args'                => [
					'coverage_id'   => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_numeric_id' ],
					],
					'max_takeaways' => [
						'type'              => 'integer',
						'default'           => 5,
						'minimum'           => 1,
						'maximum'           => 10,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/entries/(?P<entry_id>\d+)/pin',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_toggle_pin' ],
				'permission_callback' => [ __CLASS__, 'can_toggle_pin' ],
				'args'                => [
					'entry_id' => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_numeric_id' ],
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/entries/(?P<entry_id>\d+)/restore',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_restore_entry' ],
				'permission_callback' => [ __CLASS__, 'can_edit_entry' ],
				'args'                => [
					'entry_id' => [
						'required'          => true,
						'validate_callback' => [ __CLASS__, 'validate_numeric_id' ],
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/entries/restore',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_bulk_restore_entries' ],
				'permission_callback' => [ __CLASS__, 'can_edit_posts' ],
				'args'                => [
					'entry_ids' => [
						'required' => true,
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE,
			'/entries/details',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'handle_bulk_edit_details' ],
				'permission_callback' => [ __CLASS__, 'can_edit_details' ],
				'args'                => [
					'entry_ids'  => [
						'required' => true,
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 100,
						'items'    => [
							'type'    => 'integer',
							'minimum' => 1,
						],
					],
					'author_id'  => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'categories' => self::term_changes_schema(),
					'tags'       => self::term_changes_schema(),
					'append'     => [
						'type'    => 'boolean',
						'default' => false,
					],
					'slug'       => [
						'type'      => 'string',
						'maxLength' => 200,
					],
					'date'       => [
						'type'   => 'string',
						'format' => 'date-time',
					],
				],
			]
		);
	}

	/**
	 * Schema for the terms the Reassign request sets in one taxonomy:
	 * existing terms by ID, and terms by name, found or created.
	 *
	 * @return array
	 */
	private static function term_changes_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'ids'   => [
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => [
						'type'    => 'integer',
						'minimum' => 1,
					],
				],
				'names' => [
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => [
						'type'      => 'string',
						'maxLength' => 200,
					],
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Permission callback for the entries-view route.
	 *
	 * @return bool
	 */
	public static function check_permission() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Permission callback for starting a new entry: the post type's
	 * `create_posts` capability, which contributors have.
	 *
	 * @return bool
	 */
	public static function can_create_entries(): bool {
		$post_type = get_post_type_object( self::CPT_SLUG );

		return $post_type && current_user_can( $post_type->cap->create_posts );
	}

	/**
	 * REST handler: start a new entry in a coverage, for Quick Edit to open.
	 *
	 * The editor needs a post to work on before anything is saved, so this
	 * creates an empty auto-draft assigned to the coverage, as `post-new.php`
	 * does for a post. The first save through the core entries route turns it
	 * into a draft, or publishes it, and dates it then. An auto-draft is not
	 * an entry yet: the entries list never asks for its status, the coverage's
	 * last-modified time ignores it, and core's daily auto-draft cleanup,
	 * scheduled here as `post-new.php` schedules it, deletes it after a week
	 * if it is never saved.
	 *
	 * With `summary`, it starts an auto-draft of the coverage's Summary
	 * instead, which takes Editors and above, as pinning does. Each start is a
	 * fresh auto-draft of the user's own, so a Cancel never deletes what
	 * someone else is writing. A coverage holds one saved Summary outside the
	 * trash, so this answers 409 while it has one; a second auto-draft saved
	 * later meets Summary::check_rest_save() instead.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error The new entry's ID, or why none was made.
	 */
	public static function handle_create_entry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$coverage_id = (int) $request->get_param( 'coverage_id' );
		$is_summary  = (bool) $request->get_param( 'summary' );

		if ( $is_summary && ! current_user_can( self::EDIT_ENTRIES_CAP ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to add a summary to this liveblog.', 'newspack-rolling-coverage' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}
		$coverage = Taxonomy::get_coverage_term( $coverage_id );

		if ( is_wp_error( $coverage ) ) {
			return $coverage;
		}

		if ( Archive_Mode::is_coverage_archived( $coverage_id ) ) {
			return Archive_Mode::archived_error();
		}

		if ( 'trash' === get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true ) ) {
			return new WP_Error(
				'rolling_coverage_coverage_trashed',
				__( 'This liveblog is in the trash. Restore it before adding entries.', 'newspack-rolling-coverage' ),
				[ 'status' => 403 ]
			);
		}

		if ( $is_summary && Summary::get_current( $coverage_id ) ) {
			return Summary::exists_error();
		}

		$entry_id = self::insert_auto_draft( $coverage_id, $is_summary ? [ Summary::META_KEY => true ] : [] );

		if ( is_wp_error( $entry_id ) ) {
			return $entry_id;
		}

		if ( ! wp_next_scheduled( 'wp_scheduled_auto_draft_delete' ) ) {
			wp_schedule_event( time(), 'daily', 'wp_scheduled_auto_draft_delete' );
		}

		$entry_path = rest_get_route_for_post( $entry_id ) . '?context=edit';

		return new WP_REST_Response(
			[
				'id'      => $entry_id,
				'preload' => (object) rest_preload_api_request( [], $entry_path ),
			],
			201
		);
	}

	/**
	 * Inserts an empty auto-draft entry credited to the current user and
	 * assigned to a coverage, for the editor to open before anything is saved.
	 * The entry is deleted again when the coverage can't be assigned.
	 *
	 * @param int   $coverage_id Coverage term ID.
	 * @param array $meta_input  Post meta to store with it, such as the Summary flag.
	 * @return int|WP_Error The entry's ID, or why it wasn't made.
	 */
	private static function insert_auto_draft( int $coverage_id, array $meta_input = [] ) {
		// The auto-draft starts with nothing in it, which wp_insert_post() refuses by default.
		$allow_empty = static fn() => false;

		add_filter( 'wp_insert_post_empty_content', $allow_empty );
		try {
			$entry_id = wp_insert_post(
				[
					'post_type'    => self::CPT_SLUG,
					'post_status'  => 'auto-draft',
					'post_title'   => '',
					'post_content' => '',
					'post_author'  => get_current_user_id(),
					'meta_input'   => $meta_input,
				],
				true
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty );
		}

		if ( is_wp_error( $entry_id ) ) {
			return $entry_id;
		}

		$assigned = wp_set_object_terms( $entry_id, [ $coverage_id ], Taxonomy::TAXONOMY_SLUG );

		if ( is_wp_error( $assigned ) ) {
			wp_delete_post( $entry_id, true );

			return $assigned;
		}

		return $entry_id;
	}

	/**
	 * Register a computed `pinned` boolean REST field.
	 *
	 * Reads from the autoloaded pinned-entries option via self::is_pinned(),
	 * which uses a cached in-memory lookup. No database query is issued per post.
	 */
	public static function register_pinned_rest_field() {
		register_rest_field(
			self::CPT_SLUG,
			self::PINNED_REST_FIELD,
			[
				'get_callback' => [ __CLASS__, 'get_pinned_rest_field' ],
				'schema'       => [
					'type'    => 'boolean',
					'context' => [ 'edit', 'view' ],
				],
			]
		);
	}

	/**
	 * Returns the generated excerpt of an entry for the editor.
	 *
	 * Entries do not support excerpts, so core omits the field and the
	 * editor's Post Excerpt block would preview nothing. It is added to edit
	 * responses only and kept out of the schema, so a client sending it back
	 * cannot store it.
	 *
	 * The rendered value is core's generated excerpt. The raw value is that
	 * same excerpt at the block's maximum length with no ellipsis, as decoded
	 * plain text, so the editor can trim it to any length the block allows.
	 *
	 * @param \WP_Post $entry Entry.
	 * @return array{raw: string, rendered: string, protected: bool}
	 */
	private static function get_editor_excerpt( \WP_Post $entry ): array {
		$protected = post_password_required( $entry );
		$length    = static fn() => 101;
		$more      = static fn() => '';
		$open      = clone $entry;

		$open->post_password = '';

		add_filter( 'excerpt_length', $length, PHP_INT_MAX );
		add_filter( 'excerpt_more', $more, PHP_INT_MAX );
		try {
			$text = apply_filters( 'get_the_excerpt', $open->post_excerpt, $open ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		} finally {
			remove_filter( 'excerpt_length', $length, PHP_INT_MAX );
			remove_filter( 'excerpt_more', $more, PHP_INT_MAX );
		}

		return [
			'raw'       => trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
			'rendered'  => $protected ? '' : apply_filters( 'the_excerpt', apply_filters( 'get_the_excerpt', $entry->post_excerpt, $entry ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hooks.
			'protected' => $protected,
		];
	}

	/**
	 * REST field callback returning the pinned status of an entry.
	 *
	 * @param array $post Entry REST object data.
	 * @return bool Whether the entry is pinned.
	 */
	public static function get_pinned_rest_field( array $post ): bool {
		return self::is_pinned( (int) $post['id'] );
	}

	/**
	 * Get the pinned entry IDs.
	 *
	 * @return int[]
	 */
	public static function get_pinned_ids(): array {
		$ids = get_option( self::PINNED_OPTION_KEY, [] );
		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Register a computed `coverageStatus` field reflecting the status of
	 * the entry's assigned coverage term.
	 */
	public static function register_coverage_status_rest_field() {
		register_rest_field(
			self::CPT_SLUG,
			self::COVERAGE_STATUS_REST_FIELD,
			[
				'get_callback' => [ __CLASS__, 'get_coverage_status_rest_field' ],
				'schema'       => [
					'type'    => 'string',
					'context' => [ 'edit', 'view' ],
				],
			]
		);
	}

	/**
	 * Gives entries Newspack's custom bylines, set in the entry editor's
	 * byline panel.
	 *
	 * @param mixed $post_types Post types that support custom bylines.
	 * @return mixed
	 */
	public static function add_to_newspack_bylines( $post_types ) {
		if ( ! is_array( $post_types ) || in_array( self::CPT_SLUG, $post_types, true ) ) {
			return $post_types;
		}

		$post_types[] = self::CPT_SLUG;

		return $post_types;
	}

	/**
	 * Register Newspack's enriched author data on Rolling Coverage entries.
	 *
	 * The Newspack author blocks read this field from the post entity in the
	 * editor. Newspack registers it for posts; Rolling Coverage entries need
	 * the same field for Co-Authors Plus previews.
	 */
	public static function register_newspack_author_rest_field() {
		if ( ! is_callable( [ '\\Newspack\\Author_Rest_Fields', 'get_author_info' ] ) ) {
			return;
		}

		register_rest_field(
			self::CPT_SLUG,
			'newspack_author_info',
			[
				'get_callback' => [ __CLASS__, 'get_newspack_author_info' ],
				'schema'       => [
					'description' => __( 'Enriched author information for byline and avatar blocks.', 'newspack-rolling-coverage' ),
					'type'        => 'array',
					'context'     => [ 'edit' ],
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'id'            => [ 'type' => 'integer' ],
							'display_name'  => [ 'type' => 'string' ],
							'author_link'   => [ 'type' => 'string' ],
							'user_nicename' => [ 'type' => 'string' ],
							'is_guest'      => [ 'type' => 'boolean' ],
							'avatar_urls'   => [
								'type'                 => 'object',
								'additionalProperties' => [ 'type' => 'string' ],
							],
						],
					],
				],
			]
		);
	}

	/**
	 * REST field callback returning Newspack's author data for an entry,
	 * without the Slack bot when Co-Authors Plus credits anyone else, as
	 * the entry shows on the site.
	 *
	 * @param array $post REST API post array.
	 * @return array
	 */
	public static function get_newspack_author_info( $post ) {
		$drop_bot = static fn( $coauthors ) => is_array( $coauthors ) ? Slack_Config::without_bot_user( $coauthors ) : $coauthors;
		add_filter( 'get_coauthors', $drop_bot );

		try {
			return \Newspack\Author_Rest_Fields::get_author_info( $post );
		} finally {
			remove_filter( 'get_coauthors', $drop_bot );
		}
	}

	/**
	 * REST field callback returning the entry's coverage term's status.
	 *
	 * @param array $post Entry REST object data.
	 * @return string Coverage status, or '' if the entry has no coverage term.
	 */
	public static function get_coverage_status_rest_field( array $post ): string {
		$terms = get_the_terms( $post['id'], Taxonomy::TAXONOMY_SLUG );

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}

		$status = get_term_meta( $terms[0]->term_id, Taxonomy::STATUS_META_KEY, true );

		return $status ? $status : Taxonomy::STATUS_ACTIVE;
	}

	/**
	 * The first words of an entry's content as plain text, to name an entry
	 * that has no title.
	 *
	 * Reads the stored HTML of every block, including lists and code blocks,
	 * which `excerpt_remove_blocks()` would drop, without rendering it:
	 * rendering could recurse through an embedded Rolling Coverage block. See
	 * get_html_summary() for how the text is read. Members-only blocks are
	 * read too, so this is for text only editors see; text for readers comes
	 * from Entry_Bindings::public_summary().
	 *
	 * @param WP_Post $entry Entry post.
	 * @param int     $words Number of words to keep.
	 * @return string
	 */
	public static function get_entry_summary( WP_Post $entry, int $words = 8 ): string {
		return self::get_html_summary( $entry->post_content, $words );
	}

	/**
	 * The first words of stored HTML as plain text. Line breaks and
	 * block-level tags count as word boundaries.
	 *
	 * The result is decoded plain text, so text typed as `<b>` comes back as
	 * `<b>`: escape it for any HTML context. Shortcodes are removed after
	 * decoding, since Slack text stores them escaped and they would otherwise
	 * come back live wherever the summary is shown. Stripping repeats until
	 * nothing changes, because one pass turns `[[tag]]` into a live `[tag]`.
	 *
	 * @param string $html  Stored HTML, such as an entry's content.
	 * @param int    $words Number of words to keep.
	 * @return string
	 */
	public static function get_html_summary( string $html, int $words = 8 ): string {
		return self::decode_text( wp_trim_words( self::encoded_text( $html ), $words, '…' ) );
	}

	/**
	 * An entry's title as plain text: tags removed and entities decoded, so a
	 * title stored as `Q&amp;A` reads `Q&A`. A `<` that no `>` closes stays, as
	 * sanitize_text_field() keeps it, rather than cutting the title short.
	 * Escape the result for any HTML context.
	 *
	 * @param string $title Title as stored, or as the `the_title` filters return it.
	 * @return string
	 */
	public static function plain_title( string $title ): string {
		return html_entity_decode( wp_strip_all_tags( wp_pre_kses_less_than( $title ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The first words of stored HTML as an HTML excerpt: cut to `$words`,
	 * ending in `$more` when cut, escaped for HTML like the excerpt core
	 * generates. Read as get_html_summary() reads, so lists and the other
	 * blocks `excerpt_remove_blocks()` drops count.
	 *
	 * @param string $html  Stored HTML, such as an entry's content.
	 * @param int    $words Number of words to keep.
	 * @param string $more  HTML to end a cut excerpt with.
	 * @return string
	 */
	public static function get_html_excerpt( string $html, int $words, string $more ): string {
		$text    = self::encoded_text( $html );
		$trimmed = wp_trim_words( $text, $words, '' );
		$cut     = wp_trim_words( $text, $words + 1, '' ) !== $trimmed;

		return htmlspecialchars( self::decode_text( $trimmed ), ENT_NOQUOTES, 'UTF-8' ) . ( $cut ? $more : '' );
	}

	/**
	 * Stored HTML as still-encoded text: comments and tags gone, block-level
	 * tags and line breaks turned into word boundaries, whitespace collapsed
	 * to single spaces, non-breaking spaces included, since plain text has
	 * no lines to keep from breaking.
	 *
	 * @param string $html Stored HTML.
	 * @return string
	 */
	private static function encoded_text( string $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/s', ' ', strip_shortcodes( $html ) );
		$html = (string) preg_replace( '/<(?:br|\/?(?:p|li|ul|ol|pre|blockquote|h[1-6]|div|figure|figcaption|tr|td|th))\b[^>]*>/i', ' $0 ', $html );

		return (string) preg_replace( '/(?:\s|&nbsp;|&#0*160;|&#[xX]0*[aA]0;|\x{00A0})+/u', ' ', wp_strip_all_tags( $html ) );
	}

	/**
	 * Encoded text as decoded plain text, with the shortcodes decoding
	 * brings back removed.
	 *
	 * @param string $text Encoded text, from encoded_text().
	 * @return string
	 */
	private static function decode_text( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		do {
			$previous = $text;
			$text     = strip_shortcodes( $text );
		} while ( $text !== $previous );

		return trim( $text );
	}

	/**
	 * Whether a given entry is pinned.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return bool
	 */
	public static function is_pinned( int $entry_id ): bool {
		return in_array( $entry_id, self::get_pinned_ids(), true );
	}

	/**
	 * Add an entry ID to the pinned list.
	 *
	 * @param int $entry_id Entry post ID.
	 */
	public static function pin_entry( int $entry_id ): void {
		$ids = self::get_pinned_ids();
		if ( ! in_array( $entry_id, $ids, true ) ) {
			$ids[] = $entry_id;
			update_option( self::PINNED_OPTION_KEY, $ids );
		}
	}

	/**
	 * Remove an entry ID from the pinned list.
	 *
	 * @param int $entry_id Entry post ID.
	 */
	public static function unpin_entry( int $entry_id ): void {
		$ids = self::get_pinned_ids();
		$ids = array_values( array_diff( $ids, [ $entry_id ] ) );
		update_option( self::PINNED_OPTION_KEY, $ids );
	}

	/**
	 * Rewrites the ORDER BY clause to sort pinned entries first, the most
	 * recently edited first: a pinned entry is often a summary kept up to
	 * date, and pinning counts as an edit (see handle_toggle_pin()). Pinned
	 * entries edited in the same second, and unpinned entries, keep the
	 * query's own order. A query that sets Summary::FIRST_QUERY_VAR, the
	 * entries list's, puts the Summary ahead of them all.
	 *
	 * Registered globally on posts_orderby. Guarded by a post_type check
	 * so non-CPT queries pass through untouched. Queries that need to
	 * skip pinned ordering (e.g. forward polling) can set the
	 * rolling_coverage_skip_pin_order query var to true.
	 *
	 * @param string   $orderby Current ORDER BY clause.
	 * @param WP_Query $query   WP_Query instance.
	 * @return string
	 */
	public static function orderby_pinned_first( string $orderby, WP_Query $query ): string {
		if ( self::CPT_SLUG !== $query->get( 'post_type' ) ) {
			return $orderby;
		}

		$first      = [];
		$pinned_ids = $query->get( self::SKIP_PIN_ORDER_VAR ) ? [] : self::get_pinned_ids();

		if ( $query->get( Summary::FIRST_QUERY_VAR ) ) {
			$first[] = Summary::first_order();
		}

		if ( $pinned_ids ) {
			global $wpdb;
			$ids_list = implode( ',', array_map( 'intval', $pinned_ids ) );

			$first[] = "CASE WHEN {$wpdb->posts}.ID IN ({$ids_list}) THEN 0 ELSE 1 END, CASE WHEN {$wpdb->posts}.ID IN ({$ids_list}) THEN {$wpdb->posts}.post_modified_gmt END DESC";
		}

		if ( '' !== $orderby ) {
			$first[] = $orderby;
		}

		return implode( ', ', $first );
	}

	/**
	 * Permission check for key takeaways generation.
	 *
	 * Matches the Abilities API permission check.
	 *
	 * @return bool
	 */
	public static function can_generate_key_takeaways(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Validates the term_id route parameter is numeric.
	 *
	 * @param mixed $value Parameter value.
	 * @return bool
	 */
	public static function validate_term_id( $value ) {
		return is_numeric( $value );
	}

	/**
	 * Validates the `since` cursor parameter.
	 *
	 * Accepts "{id}:{modified_gmt}" or bare `Y-m-d H:i:s`. The timestamp
	 * portion is a raw GMT string (the verbatim post_modified_gmt column
	 * value), so it can be lexicographically compared against stored UTC
	 * cursor strings and passed directly to date_query. Rejects relative
	 * times like "yesterday" and arbitrary strings.
	 *
	 * @param mixed $value Parameter value.
	 * @return bool
	 */
	public static function validate_since( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}

		$cursor_modified = self::parse_cursor_modified( $value );

		/*
		 * Raw GMT format: `2026-08-28 12:00:00`.
		 * createFromFormat validates the structure and getLastErrors
		 * catches overflow values (month 13, hour 25, Feb 30, etc.)
		 * that createFromFormat silently rolls over. No timezone
		 * component exists — the format is inherently UTC.
		 */
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $cursor_modified );

		if ( false === $dt ) {
			return false;
		}

		$errors = DateTimeImmutable::getLastErrors();

		if ( $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Permission check for pin toggling.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public static function can_toggle_pin( WP_REST_Request $request ): bool {
		$entry_id = (int) $request->get_param( 'entry_id' );

		if ( Archive_Mode::is_entry_locked( $entry_id ) ) {
			return false;
		}

		// Pinning is a coverage-wide editorial act: Editors and above only.
		return current_user_can( self::EDIT_ENTRIES_CAP );
	}

	/**
	 * POST handler — generates key takeaways from coverage entries.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_generate_key_takeaways( WP_REST_Request $request ) {
		$coverage_id   = (int) $request->get_param( 'coverage_id' );
		$max_takeaways = (int) $request->get_param( 'max_takeaways' );

		$result = AI_Service::generate_key_takeaways(
			$coverage_id,
			$max_takeaways
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( [ 'result' => $result ], 200 );
	}

	/**
	 * POST handler — toggles the pinned status of an entry.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_toggle_pin( WP_REST_Request $request ) {
		$entry_id = (int) $request->get_param( 'entry_id' );
		$entry    = get_post( $entry_id );

		if ( ! $entry || self::CPT_SLUG !== $entry->post_type ) {
			return new WP_Error(
				'rolling_coverage_entry_not_found',
				__( 'Entry not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		if ( Summary::is_summary( $entry_id ) ) {
			return Summary::unsupported_error();
		}

		$is_pinned = self::is_pinned( $entry_id );

		if ( $is_pinned ) {
			self::unpin_entry( $entry_id );
		} else {
			self::pin_entry( $entry_id );
		}

		// Bump post_modified so live feeds re-render the entry with its pinned row, and list it first among pinned entries.
		self::touch_entry( $entry_id );

		return new WP_REST_Response( [ 'pinned' => ! $is_pinned ], 200 );
	}

	/**
	 * Bump an entry's modified date so live feeds re-render it, saving any
	 * other fields in `$changes` with it. The content isn't being edited, so
	 * it's kept as stored: save filters would strip HTML or block CSS the
	 * author could post but whoever triggers the touch (or cron) can't.
	 *
	 * The save re-applies the entry's tags. Unless `$changes` sets
	 * `tags_input`, they are passed as the IDs the entry has now, since
	 * `wp_update_post()` otherwise passes their names, which are looked up
	 * by slug first and can land on a different tag.
	 *
	 * @param int   $entry_id Entry post ID.
	 * @param bool  $wp_error Whether to return a WP_Error on failure.
	 * @param array $changes  Other post fields to save, such as `post_author`. Content fields are ignored.
	 * @return int|WP_Error The entry ID, 0 or a WP_Error on failure.
	 */
	public static function touch_entry( int $entry_id, bool $wp_error = false, array $changes = [] ) {
		$content_fields = [ 'post_content', 'post_content_filtered', 'post_title', 'post_excerpt' ];
		$changes        = array_diff_key( $changes, array_flip( $content_fields ) );

		if ( ! isset( $changes['tags_input'] ) && is_object_in_taxonomy( (string) get_post_type( $entry_id ), 'post_tag' ) ) {
			$tag_ids = wp_get_post_terms( $entry_id, 'post_tag', [ 'fields' => 'ids' ] );

			if ( ! is_wp_error( $tag_ids ) ) {
				$changes['tags_input'] = array_map( 'intval', $tag_ids );
			}
		}

		$keep_stored_content = static function ( $data, $postarr, $unsanitized_postarr ) use ( $entry_id, $content_fields, &$keep_stored_content ) {
			if ( $entry_id === (int) ( $postarr['ID'] ?? 0 ) ) {
				// One save only: a hook that edits the entry during the touch still goes through kses.
				remove_filter( 'wp_insert_post_data', $keep_stored_content, 5 );

				foreach ( $content_fields as $field ) {
					if ( isset( $unsanitized_postarr[ $field ] ) ) {
						$data[ $field ] = $unsanitized_postarr[ $field ];
					}
				}
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $keep_stored_content, 5, 3 );

		try {
			return wp_update_post( [ 'ID' => $entry_id ] + $changes, $wp_error );
		} finally {
			remove_filter( 'wp_insert_post_data', $keep_stored_content, 5 );
		}
	}

	/**
	 * REST callback: dispatches to page or sync mode based on the `since` param.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_entries_view( WP_REST_Request $request ) {
		$term_id = (int) $request->get_param( 'term_id' );

		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY_SLUG ) ) {
			return new WP_Error(
				'rolling_coverage_coverage_not_found',
				__( 'Liveblog not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		$since = $request->get_param( 'since' );

		if ( is_string( $since ) && '' !== $since ) {
			return self::run_sync_mode( $term_id, $since );
		}

		$params = [
			'page'                    => max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ),
			'per_page'                => self::clamp_per_page( (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE_MAX ) ),
			'orderby'                 => (string) $request->get_param( 'orderby' ),
			'order'                   => (string) $request->get_param( 'order' ),
			'search'                  => is_string( $request->get_param( 'search' ) ) ? $request->get_param( 'search' ) : '',
			'statuses'                => self::parse_statuses( $request->get_param( 'status' ) ),
			'excluded_statuses'       => self::parse_excluded_statuses( $request->get_param( 'status_exclude' ) ),
			'source'                  => is_string( $request->get_param( 'source' ) ) ? $request->get_param( 'source' ) : '',
			'source_exclude'          => is_string( $request->get_param( 'source_exclude' ) ) ? $request->get_param( 'source_exclude' ) : '',
			'author'                  => is_string( $request->get_param( 'author' ) ) ? $request->get_param( 'author' ) : '',
			'title'                   => is_string( $request->get_param( 'title' ) ) ? $request->get_param( 'title' ) : '',
			'post_id'                 => is_string( $request->get_param( 'post_id' ) ) ? $request->get_param( 'post_id' ) : '',
			'breakout_status'         => is_string( $request->get_param( 'breakout_status' ) ) ? $request->get_param( 'breakout_status' ) : '',
			'breakout_status_exclude' => is_string( $request->get_param( 'breakout_status_exclude' ) ) ? $request->get_param( 'breakout_status_exclude' ) : '',
			'archived'                => is_string( $request->get_param( 'archived' ) ) ? $request->get_param( 'archived' ) : '',
			'category_search'         => is_string( $request->get_param( 'category_search' ) ) ? $request->get_param( 'category_search' ) : '',
			'tag_search'              => is_string( $request->get_param( 'tag_search' ) ) ? $request->get_param( 'tag_search' ) : '',
			'date_filter'             => is_string( $request->get_param( 'date_filter' ) ) ? $request->get_param( 'date_filter' ) : '',
			'modified_filter'         => is_string( $request->get_param( 'modified_filter' ) ) ? $request->get_param( 'modified_filter' ) : '',
		];

		return self::run_page_mode( $term_id, $params );
	}

	/**
	 * Page mode: one paginated page of entries.
	 *
	 * The sync cursor is "{id}:{modified_gmt}", the most recently modified
	 * entry. Sync mode holds back another entry saved in that second until a
	 * change in a later second, and skips a re-save of the cursor's own entry
	 * within it.
	 *
	 * @param int   $term_id Coverage term ID.
	 * @param array $params  Resolved parameters.
	 * @return WP_REST_Response
	 */
	private static function run_page_mode( $term_id, array $params ) {
		$order_by_col = 'date' === $params['orderby'] ? 'date' : 'modified';

		if ( ! empty( $params['excluded_statuses'] ) ) {
			$params['statuses'] = array_values(
				array_diff( $params['statuses'], $params['excluded_statuses'] )
			);
		}

		// All statuses excluded: return empty, so WP_Query doesn't fall back to defaults.
		if ( empty( $params['statuses'] ) ) {
			return new WP_REST_Response(
				[
					'entries'    => [],
					'totalItems' => 0,
					'totalPages' => 1,
					'page'       => $params['page'],
					'cursor'     => self::coverage_sync_cursor( $term_id ),
					'summaryId'  => self::summary_id( $term_id ),
					'authors'    => self::coverage_authors( $term_id ),
				]
			);
		}

		$query_args = [
			'post_type'              => self::CPT_SLUG,
			'post_status'            => $params['statuses'],
			Summary::QUERY_VAR       => 'include',
			Summary::FIRST_QUERY_VAR => true,
			self::AUTHOR_SCOPE_VAR   => self::entry_visibility_scope(),
			'tax_query'              => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[
					'taxonomy' => Taxonomy::TAXONOMY_SLUG,
					'field'    => 'term_id',
					'terms'    => $term_id,
				],
			],
			's'                      => $params['search'],
			'orderby'                => $order_by_col,
			'order'                  => strtoupper( $params['order'] ),
			'posts_per_page'         => $params['per_page'],
			'paged'                  => $params['page'],
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
			'no_found_rows'          => false,
		];

		if ( '' !== $params['source'] || '' !== $params['source_exclude'] ) {
			$meta_query = [ 'relation' => 'AND' ];

			// The meta value is the lowercase machine slug for the WP editor source.
			$wordpress_source = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- machine meta value, not the word "WordPress".

			if ( '' !== $params['source'] ) {
				if ( $wordpress_source === $params['source'] ) {
					// Legacy entries with no meta default to WP source.
					$meta_query[] = [
						'relation' => 'OR',
						[
							'key'   => self::META_ENTRY_SOURCE,
							'value' => $wordpress_source,
						],
						[
							'key'     => self::META_ENTRY_SOURCE,
							'compare' => 'NOT EXISTS',
						],
					];
				} else {
					$meta_query[] = [
						'key'   => self::META_ENTRY_SOURCE,
						'value' => $params['source'],
					];
				}
			}

			if ( '' !== $params['source_exclude'] ) {
				if ( $wordpress_source === $params['source_exclude'] ) {
					// Exclude entries with no meta too (same default applies).
					$meta_query[] = [
						'relation' => 'AND',
						[
							'key'     => self::META_ENTRY_SOURCE,
							'compare' => 'EXISTS',
						],
						[
							'key'     => self::META_ENTRY_SOURCE,
							'value'   => $wordpress_source,
							'compare' => '!=',
						],
					];
				} else {
					// Use OR-with-NOT-EXISTS so entries with no meta row (default WP source) are kept.
					$meta_query[] = [
						'relation' => 'OR',
						[
							'key'     => self::META_ENTRY_SOURCE,
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => self::META_ENTRY_SOURCE,
							'value'   => $params['source_exclude'],
							'compare' => '!=',
						],
					];
				}
			}

			$query_args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// Author filter: one person, by nicename. `author_name` is the query
		// Co-Authors Plus rewrites to cover everyone credited for an entry,
		// guest authors included; without it WordPress matches the author.
		if ( '' !== $params['author'] ) {
			$author_slug = sanitize_title( $params['author'] );

			if ( self::author_exists( $author_slug ) ) {
				$query_args['author_name'] = $author_slug;
			} else {
				// WordPress reads a name nobody has as "no author", which
				// would list the entries without one.
				$query_args['post__in'] = [ 0 ];
			}
		}

		// Title filter: substring search on post_title.
		if ( '' !== $params['title'] ) {
			// WP_Query 's' searches title+content+excerpt; use a title-only filter for a targeted match.
			add_filter( 'posts_where', [ __CLASS__, 'title_filter_where' ], 10, 2 );
			$query_args['rolling_coverage_title_filter'] = $params['title'];
		}

		// Post ID filter: exact match on ID.
		if ( '' !== $params['post_id'] ) {
			$query_args['p'] = absint( $params['post_id'] );
		}

		// Breakout status filter: meta_query on breakout status meta.
		if ( '' !== $params['breakout_status'] || '' !== $params['breakout_status_exclude'] ) {
			$meta = isset( $query_args['meta_query'] )
				? $query_args['meta_query']
				: [ 'relation' => 'AND' ];

			if ( '' !== $params['breakout_status'] ) {
				if ( 'none' === $params['breakout_status'] ) {
					$meta[] = [
						'key'     => Breakout::BREAKOUT_STATUS_FIELD,
						'compare' => 'NOT EXISTS',
					];
				} else {
					$meta[] = [
						'key'   => Breakout::BREAKOUT_STATUS_FIELD,
						'value' => $params['breakout_status'],
					];
				}
			}

			if ( '' !== $params['breakout_status_exclude'] ) {
				if ( 'none' === $params['breakout_status_exclude'] ) {
					$meta[] = [
						'key'     => Breakout::BREAKOUT_STATUS_FIELD,
						'compare' => 'EXISTS',
					];
				} else {
					// OR-with-NOT-EXISTS so entries with no meta row are kept.
					$meta[] = [
						'relation' => 'OR',
						[
							'key'     => Breakout::BREAKOUT_STATUS_FIELD,
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => Breakout::BREAKOUT_STATUS_FIELD,
							'value'   => $params['breakout_status_exclude'],
							'compare' => '!=',
						],
					];
				}
			}

			$query_args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// Archived filter: archived entries stay published and are flagged
		// by the presence of the archive-timestamp meta. Empty means no filter.
		if ( '' !== $params['archived'] ) {
			$meta = isset( $query_args['meta_query'] )
				? $query_args['meta_query']
				: [ 'relation' => 'AND' ];

			$meta[] = '1' === $params['archived']
				? [
					'key'     => Archive_Mode::ENTRY_ARCHIVED_META_KEY,
					'compare' => 'EXISTS',
				]
				: [
					'key'     => Archive_Mode::ENTRY_ARCHIVED_META_KEY,
					'compare' => 'NOT EXISTS',
				];

			$query_args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// Category/Tag filters: resolve the DataViews name-substring filter value to matching term IDs, then add tax_query clauses.
		$tax_clauses = [];

		foreach ( [
			'category' => $params['category_search'],
			'post_tag' => $params['tag_search'],
		] as $taxonomy => $search ) {
			if ( '' === $search ) {
				continue;
			}

			$term_ids = self::search_term_ids( $taxonomy, $search );

			if ( empty( $term_ids ) ) {
				// No matching terms: force an empty result set so the filter never silently falls back to unfiltered rows.
				$term_ids = [ PHP_INT_MAX ];
			}

			$tax_clauses[] = [
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => $term_ids,
				'operator' => 'IN',
			];
		}

		if ( ! empty( $tax_clauses ) ) {
			$query_args['tax_query'] = array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[ 'relation' => 'AND' ],
				$query_args['tax_query'],
				$tax_clauses
			);
		}

		// Date/Modified filters: decode the JSON filter into a date_query clause.
		$date_clauses = [];

		foreach ( [
			'date'     => $params['date_filter'],
			'modified' => $params['modified_filter'],
		] as $column => $json ) {
			if ( '' === $json ) {
				continue;
			}

			$clause = self::build_date_query_clause( $json, $column );

			// null => invalid filter; force an empty result set.
			$date_clauses[] = null === $clause
				? [
					'column'   => 'post_' . $column . '_gmt',
					'year'     => 1,
					'monthnum' => 1,
					'day'      => 1,
				]
				: $clause;
		}

		if ( ! empty( $date_clauses ) ) {
			$query_args['date_query'] = $date_clauses; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_date_query
		}

		$query = new \WP_Query( $query_args );

		// Clean up the title filter if it was added.
		if ( '' !== $params['title'] ) {
			remove_filter( 'posts_where', [ __CLASS__, 'title_filter_where' ], 10 );
		}

		$entries = [];

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$entries[] = self::map_row( $post );
		}

		// Cursor anchored to the coverage's latest entry, not the fetched page.
		$cursor      = self::coverage_sync_cursor( $term_id );
		$per_page    = $params['per_page'];
		$total_pages = $per_page > 0 ? (int) $query->max_num_pages : 1;
		$total_pages = max( 1, $total_pages );

		return new WP_REST_Response(
			[
				'entries'    => $entries,
				'totalItems' => (int) $query->found_posts,
				'totalPages' => $total_pages,
				'page'       => $params['page'],
				'cursor'     => $cursor,
				'summaryId'  => self::summary_id( $term_id ),
				'authors'    => self::coverage_authors( $term_id ),
			]
		);
	}

	/**
	 * The coverage's Summary that the entries list shows, so it can offer Add
	 * Summary only while there is none: one outside the trash that has been
	 * saved at least once.
	 *
	 * @param int $term_id Coverage term ID.
	 * @return int The Summary's ID, 0 for none.
	 */
	private static function summary_id( int $term_id ): int {
		$summary = Summary::get_current( $term_id );

		return $summary ? $summary->ID : 0;
	}

	/**
	 * Builds a sync cursor anchored to the coverage's latest-modified entry.
	 *
	 * Returns "{id}:{modified_gmt}". Falls back to server time when the
	 * coverage has no entries.
	 *
	 * @param int $term_id Coverage term ID.
	 * @return string Cursor in "{id}:{modified_gmt}" format.
	 */
	private static function coverage_sync_cursor( int $term_id ): string {
		$last_modified = (string) get_term_meta( $term_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, true );

		if ( '' === $last_modified ) {
			return '0:' . gmdate( 'Y-m-d H:i:s' );
		}

		$latest = new \WP_Query(
			[
				'post_type'              => self::CPT_SLUG,
				'post_status'            => self::ALLOWED_STATUSES,
				Summary::QUERY_VAR       => 'include',
				self::AUTHOR_SCOPE_VAR   => self::entry_visibility_scope(),
				'tax_query'              => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => Taxonomy::TAXONOMY_SLUG,
						'field'    => 'term_id',
						'terms'    => $term_id,
					],
				],
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				self::SKIP_PIN_ORDER_VAR => true,
			]
		);

		if ( empty( $latest->posts ) || ! $latest->posts[0] instanceof WP_Post ) {
			return '0:' . gmdate( 'Y-m-d H:i:s' );
		}

		$latest_post     = $latest->posts[0];
		$latest_modified = self::post_modified_gmt( $latest_post );

		// A legacy draft may still carry a floating (zero) GMT date, which
		// would produce a cursor that fails validation. Fall back to a
		// concrete timestamp for such rows.
		if ( '' === $latest_modified || '0000-00-00 00:00:00' === $latest_modified ) {
			$latest_modified = self::effective_modified_gmt( $latest_post );
		}

		return $latest_post->ID . ':' . $latest_modified;
	}

	/**
	 * Resolve a post's GMT modified time, falling back to the local
	 * `post_modified` when the GMT column is floating (zero).
	 *
	 * @param WP_Post $post Post object.
	 * @return string GMT timestamp in Y-m-d H:i:s format.
	 */
	private static function effective_modified_gmt( WP_Post $post ): string {
		if ( '' !== $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			return $post->post_modified_gmt;
		}

		if ( '' !== $post->post_modified && '0000-00-00 00:00:00' !== $post->post_modified ) {
			return get_gmt_from_date( $post->post_modified );
		}

		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Sync mode: delta of entries modified after `since`.
	 *
	 * Uses WP_Query with a date_query on post_modified_gmt. On overflow
	 * (> PER_PAGE_MAX changed entries), signals the client to reload.
	 *
	 * @param int    $term_id Coverage term ID.
	 * @param string $since   Cursor in "{id}:{modified_gmt}" or bare Y-m-d H:i:s format.
	 * @return WP_REST_Response
	 */
	private static function run_sync_mode( $term_id, $since ) {
		$last_modified = (string) get_term_meta( $term_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, true );

		$cursor_modified = self::parse_cursor_modified( $since );

		// Short-circuit when the coverage's last-modified hasn't advanced.
		if ( $last_modified && $last_modified <= $cursor_modified ) {
			return new WP_REST_Response(
				[
					'changed'  => [],
					'cursor'   => $since,
					'overflow' => false,
				]
			);
		}

		$cursor_parts = explode( ':', $since, 2 );
		$cursor_id    = (int) ( $cursor_parts[0] ?? 0 );

		// The cursor is already a raw GMT `Y-m-d H:i:s` string, so it
		// can be passed directly to date_query without conversion.
		$query = new \WP_Query(
			[
				'post_type'              => self::CPT_SLUG,
				'post_status'            => self::ALLOWED_STATUSES,
				Summary::QUERY_VAR       => 'include',
				self::AUTHOR_SCOPE_VAR   => self::entry_visibility_scope(),
				'tax_query'              => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => Taxonomy::TAXONOMY_SLUG,
						'field'    => 'term_id',
						'terms'    => $term_id,
					],
				],
				'date_query'             => [
					'column'    => 'post_modified_gmt',
					'after'     => $cursor_modified,
					'inclusive' => true,
				],
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'posts_per_page'         => self::PER_PAGE_MAX + 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				self::SKIP_PIN_ORDER_VAR => true,
			]
		);

		// Signal the client to reload when the delta exceeds the cap.
		if ( count( $query->posts ) > self::PER_PAGE_MAX ) {
			return new WP_REST_Response(
				[
					'changed'  => [],
					'cursor'   => $since,
					'overflow' => true,
				]
			);
		}

		$posts = $query->posts;

		// Prime post, postmeta, and term caches in one call.
		$post_ids = wp_list_pluck( $posts, 'ID' );

		if ( ! empty( $post_ids ) ) {
			_prime_post_caches( $post_ids, true, true );
		}

		$changed = [];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			// Skip the cursor entry so it isn't re-reported each poll. Same-second entries are still included (inclusive date query).
			$post_modified_gmt = self::post_modified_gmt( $post );

			if ( $post->ID === $cursor_id && $post_modified_gmt === $cursor_modified ) {
				continue;
			}

			$row = self::map_row( $post );

			// Classify server-side: 'new' if first published after cursor, else 'update'.
			$row['change_type'] = self::get_entry_published_gmt( $post ) > $cursor_modified
				? 'new'
				: 'update';

			$changed[] = $row;
		}

		$cursor = $posts ? self::latest_sync_cursor( $posts ) : $since;

		return new WP_REST_Response(
			[
				'changed'  => $changed,
				'cursor'   => $cursor,
				'overflow' => false,
			]
		);
	}

	/**
	 * Builds a sync cursor from an array of posts: "{id}:{modified_gmt}".
	 *
	 * @param WP_Post[] $posts Entry post objects.
	 * @return string Cursor in "{id}:{modified_gmt}" format.
	 */
	private static function latest_sync_cursor( array $posts ): string {
		$latest_post     = null;
		$latest_modified = '';

		foreach ( $posts as $post ) {
			$modified = self::post_modified_gmt( $post );

			if ( '' === $latest_modified || $modified > $latest_modified ) {
				$latest_modified = $modified;
				$latest_post     = $post;
			}
		}

		if ( null === $latest_post ) {
			return '0:' . gmdate( 'Y-m-d H:i:s' );
		}

		return $latest_post->ID . ':' . $latest_modified;
	}

	/**
	 * Extracts the raw GMT modified timestamp from a sync cursor.
	 *
	 * Handles both "{id}:{Y-m-d H:i:s}" and bare "Y-m-d H:i:s". Only
	 * splits when the remainder starts with a 4-digit year so the
	 * time-portion colons are preserved.
	 *
	 * @param string $cursor The sync cursor.
	 * @return string GMT modified timestamp in Y-m-d H:i:s format.
	 */
	private static function parse_cursor_modified( string $cursor ): string {
		$parts = explode( ':', $cursor, 2 );

		if ( isset( $parts[1] ) && preg_match( '/^\d{4}-/', $parts[1] ) ) {
			return $parts[1];
		}

		return $cursor;
	}

	/**
	 * Raw GMT last-modified string for a post (Y-m-d H:i:s).
	 *
	 * Uses the verbatim post_modified_gmt column value, which is already
	 * UTC, lexicographically sortable, and directly comparable by
	 * date_query — no DateTime/ISO/timezone conversion needed.
	 *
	 * @param WP_Post $post Post object.
	 * @return string GMT timestamp in Y-m-d H:i:s format.
	 */
	private static function post_modified_gmt( WP_Post $post ): string {
		return $post->post_modified_gmt;
	}

	/**
	 * Whether the current user may read an entry's text in the admin list.
	 * Authors see other authors' published entries there, but a
	 * password-protected one's text is only for those who can edit it.
	 *
	 * @param WP_Post $post Entry.
	 * @return bool
	 */
	private static function can_read_entry_text( WP_Post $post ): bool {
		return '' === $post->post_password || current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Map a WP_Post into the EntryViewRow shape.
	 *
	 * The title and summary are plain text, which the list shows as text,
	 * never as HTML.
	 *
	 * @param WP_Post $post Post object.
	 * @return array
	 */
	private static function map_row( WP_Post $post ) {
		$author = get_userdata( $post->post_author );

		$breakout_id     = (int) get_post_meta( $post->ID, Breakout::ENTRY_BREAKOUT_POST_ID_META, true );
		$breakout_status = $breakout_id ? get_post_meta( $post->ID, Breakout::BREAKOUT_STATUS_FIELD, true ) : null;

		return [
			'id'               => $post->ID,
			'title'            => self::plain_title( $post->post_title ),
			'slug'             => $post->post_name,
			'summary'          => '' === trim( $post->post_title ) && self::can_read_entry_text( $post ) ? self::get_entry_summary( $post ) : '',
			'date'             => mysql2date( 'c', $post->post_date, false ),
			'modified'         => mysql2date( 'c', $post->post_modified, false ),
			'status'           => $post->post_status,
			'pinned'           => self::is_pinned( $post->ID ),
			'is_summary'       => Summary::is_summary( $post->ID ),
			'archived_at'      => Archive_Mode::get_entry_archived_at( $post->ID ),
			'coverage_status'  => self::get_coverage_status_rest_field( [ 'id' => $post->ID ] ),
			'author'           => $author ? self::map_author( $author ) : null,
			'authors'          => self::map_authors( $post, $author ),
			'source'           => (string) get_post_meta( $post->ID, self::META_ENTRY_SOURCE, true ),
			'categories'       => self::map_terms( $post, 'category' ),
			'tags'             => self::map_terms( $post, 'post_tag' ),
			'breakout_post_id' => $breakout_id,
			'breakout_status'  => ! empty( $breakout_status ) ? (string) $breakout_status : null,
			// Per-row capabilities mirror core's meta caps so the client can
			// gate actions exactly as WordPress would (author can edit/publish
			// own; contributor can edit own drafts but not publish/delete).
			'can_edit'         => current_user_can( 'edit_post', $post->ID ),
			'can_publish'      => current_user_can( 'publish_post', $post->ID ),
			'is_own'           => get_current_user_id() === (int) $post->post_author,
		];
	}

	/**
	 * Everyone credited for an entry, in byline order: its co-authors when
	 * Co-Authors Plus is on for entries, otherwise its author.
	 *
	 * @param WP_Post        $post   Entry.
	 * @param \WP_User|false $author The entry's `post_author`.
	 * @return array[] Each in the shape map_author() returns.
	 */
	private static function map_authors( WP_Post $post, $author ): array {
		if ( self::coauthors_plus() && function_exists( 'get_coauthors' ) ) {
			$authors = [];

			foreach ( (array) get_coauthors( $post->ID ) as $coauthor ) {
				if ( is_object( $coauthor ) && isset( $coauthor->ID, $coauthor->display_name ) ) {
					$authors[] = self::map_author( $coauthor );
				}
			}

			return $authors;
		}

		return $author ? [ self::map_author( $author ) ] : [];
	}

	/**
	 * Maps a user or a Co-Authors Plus guest author into the
	 * {id,slug,name,avatar_urls} shape. A guest author's ID is its profile's,
	 * not a user's, so the nicename in `slug` is what tells people apart.
	 *
	 * @param object $author A WP_User or a guest author.
	 * @return array
	 */
	private static function map_author( object $author ): array {
		$avatar_urls = [];

		if ( get_option( 'show_avatars' ) ) {
			if ( $author instanceof \WP_User ) {
				$avatar_urls = rest_get_avatar_urls( $author );
			} else {
				// A guest author's ID can match a user's, so say which it is:
				// Co-Authors Plus then answers with the guest author's picture.
				foreach ( rest_get_avatar_sizes() as $size ) {
					$avatar_urls[ $size ] = get_avatar_url(
						(int) $author->ID,
						[
							'size'      => $size,
							'user_type' => 'guest-user',
						]
					);
				}
			}
		}

		return [
			'id'          => (int) $author->ID,
			'slug'        => (string) ( $author->user_nicename ?? '' ),
			'name'        => (string) $author->display_name,
			'avatar_urls' => $avatar_urls,
		];
	}

	/**
	 * Maps post terms into the {id,name,slug,link} shape.
	 *
	 * Uses get_the_terms() (object-cache backed). Guards false/WP_Error.
	 *
	 * @param WP_Post $post     Post object.
	 * @param string  $taxonomy Taxonomy slug.
	 * @return array
	 */
	private static function map_terms( WP_Post $post, $taxonomy ) {
		$terms = get_the_terms( $post, $taxonomy );

		if ( false === $terms || is_wp_error( $terms ) ) {
			return [];
		}

		$mapped = [];

		foreach ( $terms as $term ) {
			$mapped[] = [
				'id'     => $term->term_id,
				'name'   => $term->name,
				'slug'   => $term->slug,
				'parent' => $term->parent,
				'link'   => get_term_link( $term ),
			];
		}

		return $mapped;
	}

	/**
	 * On entry save: advance the coverage's last-modified term meta for
	 * non-publish, non-trash saves (draft, pending, future, private).
	 *
	 * The block's `update_coverage_last_modified` handles publish-status
	 * saves. This hook covers the remaining statuses that the admin sync
	 * endpoint polls, including the restore-to-draft case. Publish and trash
	 * are skipped to avoid duplicating the block's writer and the trash hook
	 * respectively.
	 *
	 * @param int     $post_id Entry post ID.
	 * @param WP_Post $post    Entry post object.
	 */
	public static function on_save_post( int $post_id, WP_Post $post ): void {
		if ( 'publish' === $post->post_status || 'trash' === $post->post_status ) {
			return;
		}

		self::touch_coverage_last_modified_from_post( $post );
	}

	/**
	 * Ensure rolling coverage entries never carry a floating (zero) GMT date.
	 *
	 * WordPress stores drafts/pending posts with `post_date_gmt` and
	 * `post_modified_gmt` set to `0000-00-00 00:00:00`. Entries are an
	 * event log whose dates are always meaningful, and a zero GMT value
	 * poisons the `{id}:{modified_gmt}` sync cursor (it fails validation)
	 * as well as poll ordering. Derive concrete GMT values from the local
	 * dates so every stored entry has a usable timestamp.
	 *
	 * Core reads a zero `post_date_gmt` on a draft as "no date set yet" and
	 * dates the post when it is published. Filling the column in loses that,
	 * so META_DATE_SET records the other case, a date an editor set by hand,
	 * and date_entry_at_first_publish() dates every other entry when it first
	 * goes out.
	 *
	 * An auto-draft, which Quick Edit creates before the entry is first
	 * saved, keeps floating dates for that same reason: its date should be
	 * the moment it is saved as an entry, not the moment the editor opened,
	 * and core's `$clear_date` branch sets that on the first save.
	 *
	 * @param array $data    Sanitized, slashed, processed post data about to be saved.
	 * @param array $postarr Sanitized post data as originally passed.
	 * @return array Filtered post data.
	 */
	public static function normalize_entry_gmt_dates( array $data, array $postarr ): array {
		if ( self::CPT_SLUG !== ( $data['post_type'] ?? '' ) || 'auto-draft' === ( $data['post_status'] ?? '' ) ) {
			return $data;
		}

		$zero = '0000-00-00 00:00:00';

		self::track_date_set( $postarr, empty( $data['post_date_gmt'] ) || $zero === $data['post_date_gmt'] );

		// A draft with no date of its own is dated at each save, as core dates
		// a post's draft, so the editor shows it as publishing "Immediately".
		// The stored status is checked too: the save that takes a published
		// entry down must keep the date readers saw, and an entry created
		// straight into `publish` has no record of having been published.
		$entry_id = (int) ( $postarr['ID'] ?? 0 );
		$drafts   = [ 'draft', 'pending' ];
		if ( $entry_id
			&& in_array( $data['post_status'] ?? '', $drafts, true )
			&& in_array( get_post_status( $entry_id ), $drafts, true )
			&& self::takes_date_at_publish( $entry_id ) ) {
			$data['post_date']     = $data['post_modified'];
			$data['post_date_gmt'] = $data['post_modified_gmt'];
		}

		if ( ( empty( $data['post_date_gmt'] ) || $zero === $data['post_date_gmt'] )
			&& ! empty( $data['post_date'] ) && $zero !== $data['post_date'] ) {
			$data['post_date_gmt'] = get_gmt_from_date( $data['post_date'] );
		}

		if ( ( empty( $data['post_modified_gmt'] ) || $zero === $data['post_modified_gmt'] )
			&& ! empty( $data['post_modified'] ) && $zero !== $data['post_modified'] ) {
			$data['post_modified_gmt'] = get_gmt_from_date( $data['post_modified'] );
		}

		return $data;
	}

	/**
	 * Keep META_DATE_SET in step with a save: whether the entry's date was
	 * set by hand or is still the moment it was last left to default.
	 *
	 * Core leaves the GMT date at zero when a draft is saved without a date,
	 * or with its date cleared, and passes `edit_date` when a save changes
	 * the date. A save that does neither keeps what was recorded. A new entry
	 * has no ID yet, so record_date_set_on_insert() writes its marker.
	 *
	 * @param array $postarr  Post data as passed to wp_insert_post().
	 * @param bool  $floating Whether core left the GMT date at zero.
	 */
	private static function track_date_set( array $postarr, bool $floating ): void {
		$entry_id = (int) ( $postarr['ID'] ?? 0 );

		if ( ! $entry_id ) {
			self::$date_set_on_insert = ! $floating;
			return;
		}

		if ( $floating ) {
			delete_post_meta( $entry_id, self::META_DATE_SET );
		} elseif ( ! empty( $postarr['edit_date'] ) ) {
			update_post_meta( $entry_id, self::META_DATE_SET, '1' );
		}
	}

	/**
	 * Whether an entry is still to be dated by its first publish: no editor
	 * set its date, and it was never published, so readers saw no date.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return bool
	 */
	private static function takes_date_at_publish( int $entry_id ): bool {
		return ! get_post_meta( $entry_id, self::META_DATE_SET, true )
			&& ! metadata_exists( 'post', $entry_id, self::META_PUBLISHED_GMT )
			&& ! metadata_exists( 'post', $entry_id, self::META_UNPUBLISHED_GMT );
	}

	/**
	 * Mark a new entry that was created with a date, which track_date_set()
	 * saw before the entry had an ID.
	 *
	 * @param int     $entry_id Entry post ID.
	 * @param WP_Post $post     Entry post object.
	 * @param bool    $update   Whether the save updated an existing entry.
	 */
	public static function record_date_set_on_insert( int $entry_id, WP_Post $post, bool $update ): void {
		$date_set                 = self::$date_set_on_insert;
		self::$date_set_on_insert = false;

		if ( $date_set && ! $update ) {
			update_post_meta( $entry_id, self::META_DATE_SET, '1' );
		}
	}

	/**
	 * Date an entry at the moment it first goes out, published or private.
	 *
	 * Readers see an entry's date as the time it was published, and the feed
	 * orders by it, so an entry written ahead as a draft would otherwise show
	 * as older than it is, below entries published before it. An entry keeps
	 * its date when an editor set it by hand (META_DATE_SET), when it is
	 * scheduled, and when it was published before, since readers have seen
	 * that date.
	 *
	 * This runs on the status change rather than the save, so that it also
	 * covers wp_publish_post(), which the Slack publish emoji uses.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Entry post object, updated in place for later callbacks.
	 */
	public static function date_entry_at_first_publish( string $new_status, string $old_status, WP_Post $post ): void {
		if ( ! in_array( $new_status, [ 'publish', 'private' ], true ) || ! in_array( $old_status, [ 'draft', 'pending' ], true ) || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		if ( ! self::takes_date_at_publish( $post->ID ) ) {
			return;
		}

		$now_gmt = current_time( 'mysql', true );

		if ( $post->post_date_gmt >= $now_gmt ) {
			return;
		}

		global $wpdb;

		$post->post_date     = get_date_from_gmt( $now_gmt );
		$post->post_date_gmt = $now_gmt;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			[
				'post_date'     => $post->post_date,
				'post_date_gmt' => $post->post_date_gmt,
			],
			[ 'ID' => $post->ID ]
		);
		clean_post_cache( $post->ID );
	}

	/**
	 * Give an entry that goes out a modified date no older than that moment.
	 *
	 * Cron publishes a scheduled entry with wp_publish_post(), which changes
	 * only its status and leaves the modified date at the scheduling save.
	 * Open pages and the admin list find changes by modified date, from a
	 * cursor that may be past that save by the time the entry goes out, so
	 * neither would show it until reloaded. Saves through wp_update_post()
	 * already carry the current time and are left alone.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Entry post object, updated in place for later callbacks.
	 */
	public static function stamp_publish_modified_gmt( string $new_status, string $old_status, WP_Post $post ): void {
		// Direct inserts keep the date they were given, like a backdated import.
		if ( 'publish' !== $new_status || in_array( $old_status, [ 'publish', 'new' ], true ) || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		$now_gmt = current_time( 'mysql', true );

		if ( $post->post_modified_gmt >= $now_gmt ) {
			return;
		}

		global $wpdb;

		$post->post_modified     = get_date_from_gmt( $now_gmt );
		$post->post_modified_gmt = $now_gmt;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			[
				'post_modified'     => $post->post_modified,
				'post_modified_gmt' => $post->post_modified_gmt,
			],
			[ 'ID' => $post->ID ]
		);
		clean_post_cache( $post->ID );
	}

	/**
	 * Record the GMT time an entry first reaches 'publish'.
	 *
	 * The live feed classifies polled entries as "new" using the entry's
	 * date, which an editor can set in the past. Storing the publish moment
	 * lets the feed still treat such an entry as new when it goes out.
	 *
	 * The moment is the entry's modified date as stamp_publish_modified_gmt()
	 * left it, which poll and sync cursors take from it: a second reading of
	 * the clock can land in the next second, and the entry's next edit would
	 * then count as new for a cursor that already holds it. The clock still
	 * caps the moment, since an entry created already scheduled keeps its
	 * go-live date as its modified date when wp_publish_post() publishes it
	 * before that date.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Entry post object, as stamp_publish_modified_gmt() left it.
	 */
	public static function record_entry_published_gmt( string $new_status, string $old_status, WP_Post $post ): void {
		// Skip direct inserts, so they fall back to their own post_date_gmt.
		if ( 'publish' !== $new_status || in_array( $old_status, [ 'publish', 'new' ], true ) ) {
			return;
		}

		if ( self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		if ( get_post_meta( $post->ID, self::META_PUBLISHED_GMT, true ) ) {
			return;
		}

		update_post_meta( $post->ID, self::META_PUBLISHED_GMT, min( $post->post_modified_gmt, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Record when an entry leaves 'publish', by trash or any other status, so
	 * the reader poll can tell open pages to drop it once. Core keeps no such
	 * record outside the trash, and without it the public poll couldn't tell
	 * a withdrawn entry from a draft readers never saw, or a withdrawal from a
	 * later edit to the withdrawn entry.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Entry post object.
	 */
	public static function record_entry_unpublished( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $old_status || 'publish' === $new_status || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		update_post_meta( $post->ID, self::META_UNPUBLISHED_GMT, $post->post_modified_gmt );
	}

	/**
	 * Returns the GMT time an entry was first published, falling back to the
	 * post's created date for entries that predate the meta (or were inserted
	 * directly as published).
	 *
	 * @param WP_Post $post Entry post object.
	 * @return string GMT timestamp in Y-m-d H:i:s format.
	 */
	public static function get_entry_published_gmt( WP_Post $post ): string {
		$published = (string) get_post_meta( $post->ID, self::META_PUBLISHED_GMT, true );

		return $published ? $published : $post->post_date_gmt;
	}

	/**
	 * On trash: advance the coverage's last-modified so the sync endpoint
	 * returns the trashed entry (with `post_status = 'trash'`) in its
	 * `changed` set, letting the DataViews list remove it client-side.
	 *
	 * The block's save_post hook skips trash (publish-only), and
	 * set_object_terms does not fire on trash, so without this hook the
	 * short-circuit would never let the sync query run for a trash event.
	 *
	 * @param int $post_id Post ID being trashed.
	 */
	public static function on_trash_post( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		self::touch_coverage_last_modified_now( $post );
	}

	/**
	 * On permanent delete: advance the coverage's last-modified so the sync
	 * endpoint's query runs. The deleted entry will not appear in the
	 * `changed` set (it no longer exists), but the `last_modified` advance
	 * prevents the short-circuit from hiding concurrent changes.
	 *
	 * The reader poll can't name a permanently deleted entry either, since it
	 * finds removals by their post row. Open pages drop the entry when it's
	 * trashed, which the admin always does first; a page that didn't poll in
	 * between keeps it until reload.
	 *
	 * Fires on `before_delete_post` so term relationships are still available
	 * for lookup.
	 *
	 * @param int $post_id Post ID being deleted.
	 */
	public static function on_delete_post( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		self::touch_coverage_last_modified_now( $post );
	}

	/**
	 * Advance the coverage's last-modified term meta using the post's actual
	 * modified time. Used by save_post so the cursor matches the value the
	 * sync query's `post_modified_gmt > since` predicate compares against.
	 *
	 * @param WP_Post $post Entry post object.
	 */
	private static function touch_coverage_last_modified_from_post( WP_Post $post ): void {
		self::update_coverage_last_modified( $post->ID, $post->post_modified_gmt );
	}

	/**
	 * Advance the coverage's last-modified term meta to the current GMT time.
	 * Used by trash/delete where the post's modified time may be stale and
	 * the cursor simply needs to advance past any client's `since` value.
	 *
	 * @param WP_Post $post Entry post object.
	 */
	private static function touch_coverage_last_modified_now( WP_Post $post ): void {
		self::update_coverage_last_modified( $post->ID, gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Update the last-modified term meta for every coverage term assigned to
	 * the given entry post, and the change marker when the entry is
	 * published. Readers see published entries only, so a draft save leaves
	 * open pages polling the same URL; the block's status-change writer marks
	 * an entry that leaves publish.
	 *
	 * An auto-draft, which Quick Edit creates before the entry is first
	 * saved, is not entry activity: the list never shows one, its modified
	 * GMT date is still the zero date, and core's cleanup deleting one that
	 * was never saved changes nothing. Every hook that marks activity in a
	 * coverage funnels through here, so an auto-draft is left out once.
	 *
	 * @param int    $post_id  Entry post ID.
	 * @param string $modified GMT timestamp in Y-m-d H:i:s format to store.
	 */
	private static function update_coverage_last_modified( int $post_id, string $modified ): void {
		$status = get_post_status( $post_id );

		if ( 'auto-draft' === $status ) {
			return;
		}

		$term_ids = wp_get_post_terms( $post_id, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] );

		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return;
		}

		foreach ( $term_ids as $term_id ) {
			update_term_meta( (int) $term_id, Rolling_Coverage_Block::LAST_MODIFIED_META_KEY, $modified );

			if ( 'publish' === $status ) {
				Poll_Cursor::mark_changed( (int) $term_id );
			}
		}
	}

	/**
	 * On term assignment: update last-modified for coverage terms assigned to
	 * an entry. This catches the insert-then-assign pattern where save_post
	 * fires before wp_set_object_terms (REST API creation, Slack ingestion),
	 * so the short-circuit detects the new entry on the next sync poll.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Term IDs or slugs assigned.
	 * @param array  $tt_ids     Term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Old term taxonomy IDs.
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( Taxonomy::TAXONOMY_SLUG !== $taxonomy ) {
			return;
		}

		$post = get_post( $object_id );

		if ( ! $post || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		// Don't sync during trash — the term relationship may be gone.
		if ( 'trash' === $post->post_status ) {
			return;
		}

		self::touch_coverage_last_modified_from_post( $post );
	}

	/**
	 * Clamp per_page to [1, PER_PAGE_MAX], defaulting to PER_PAGE_MAX.
	 *
	 * @param int $per_page Raw per_page value.
	 * @return int
	 */
	private static function clamp_per_page( $per_page ) {
		if ( $per_page < 1 ) {
			return self::PER_PAGE_MAX;
		}

		return min( $per_page, self::PER_PAGE_MAX );
	}

	/**
	 * Posts_where filter for title substring matching.
	 *
	 * @param string   $where Current WHERE clause.
	 * @param WP_Query $query The query instance.
	 * @return string
	 */
	public static function title_filter_where( string $where, WP_Query $query ): string {
		$title = $query->get( 'rolling_coverage_title_filter' );

		if ( ! is_string( $title ) || '' === $title ) {
			return $where;
		}

		global $wpdb;
		// The list shows titles as plain text, but a title is stored with `&`,
		// `<`, `>` and square brackets encoded or as typed, depending on where
		// it was written: the editor's visual title field encodes `&` and `<`,
		// kses `&`, `<` and `>`, and a title from a Slack message has its
		// brackets encoded too, which kses pads to `&#091;` and `&#093;`. So
		// the filter compares the stored title with those decoded (`&amp;`
		// last, so `&amp;lt;` reads `&lt;`) against the filter text, decoded
		// too, since sanitize_text_field() encodes a `<` in it.
		$typed_like = '%' . $wpdb->esc_like( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '%';
		// Untitled entries are listed by their first words, so match those too.
		$like      = '%' . $wpdb->esc_like( $title ) . '%';
		$html_like = '%' . $wpdb->esc_like( esc_html( $title ) ) . '%';
		// The text of another author's password-protected entry is not shown
		// to users who can't edit it, so it can't be searched by them either.
		$readable = current_user_can( self::EDIT_ENTRIES_CAP )
			? ''
			: $wpdb->prepare( " AND ( {$wpdb->posts}.post_password = '' OR {$wpdb->posts}.post_author = %d )", get_current_user_id() );
		$where   .= $wpdb->prepare( " AND ( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( {$wpdb->posts}.post_title, '&lt;', '<' ), '&gt;', '>' ), '&#091;', '[' ), '&#093;', ']' ), '&amp;', '&' ) LIKE %s OR ( {$wpdb->posts}.post_title = '' AND ( {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.post_content LIKE %s ){$readable} ) )", $typed_like, $like, $html_like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $readable is prepared above.

		return $where;
	}

	/**
	 * Parse and validate the CSV `status` param.
	 *
	 * Invalid values are dropped silently; if all invalid, fall back to
	 * the default allowed list.
	 *
	 * @param mixed $raw Raw status param.
	 * @return string[]
	 */
	private static function parse_statuses( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return self::ALLOWED_STATUSES;
		}

		$values = array_map( 'trim', explode( ',', $raw ) );
		$valid  = array_values(
			array_filter(
				$values,
				static function ( $v ) {
					return in_array( $v, self::ALLOWED_STATUSES, true );
				}
			)
		);

		if ( empty( $valid ) ) {
			return self::ALLOWED_STATUSES;
		}

		return $valid;
	}

	/**
	 * Resolves a term-name substring to matching term IDs.
	 *
	 * The DataViews category/tag filters are free-text "contains" filters, so
	 * the value is a name substring, not an ID. This resolves it against the
	 * taxonomy's terms (mirroring the client-side name-contains semantics).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $search   Term name substring.
	 * @return int[] Matching term IDs.
	 */
	private static function search_term_ids( string $taxonomy, string $search ) {
		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'search'     => $search,
				'fields'     => 'ids',
				'hide_empty' => false,
				'orderby'    => 'none',
			]
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return [];
		}

		return array_map( 'absint', (array) $terms );
	}

	/**
	 * Whether a nicename belongs to someone entries can be credited to: a
	 * user, or with Co-Authors Plus on for entries a co-author, which
	 * includes guest authors.
	 *
	 * @param string $slug Nicename.
	 * @return bool
	 */
	private static function author_exists( string $slug ): bool {
		if ( '' === $slug ) {
			return false;
		}

		$coauthors_plus = self::coauthors_plus();

		return (bool) ( $coauthors_plus ? $coauthors_plus->get_coauthor_by( 'user_nicename', $slug ) : get_user_by( 'slug', $slug ) );
	}

	/**
	 * Everyone credited for an entry of a coverage, for the entries list's
	 * Author filter to offer: a list bounded by the coverage's own bylines,
	 * never the site's users.
	 *
	 * It follows the rule the Author column shows: an entry's co-authors when
	 * Co-Authors Plus is on for entries and the entry has any, otherwise its
	 * author. Trashed entries don't count, and in a coverage with more than
	 * AUTHOR_LIST_ENTRIES entries only the newest ones do.
	 *
	 * @param int $term_id Coverage term ID.
	 * @return array[] Each `{ slug, name }`, sorted by name.
	 */
	private static function coverage_authors( int $term_id ): array {
		$entry_ids = get_posts(
			[
				'post_type'              => self::CPT_SLUG,
				'post_status'            => array_values( array_diff( get_post_stati(), [ 'trash', 'auto-draft', 'inherit' ] ) ),
				'posts_per_page'         => self::AUTHOR_LIST_ENTRIES,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'tax_query'              => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => Taxonomy::TAXONOMY_SLUG,
						'field'    => 'term_id',
						'terms'    => $term_id,
					],
				],
			]
		);

		$people         = [];
		$coauthors_plus = self::coauthors_plus();
		$taxonomy       = $coauthors_plus->coauthor_taxonomy ?? '';

		if ( $coauthors_plus && is_string( $taxonomy ) && taxonomy_exists( $taxonomy ) && $entry_ids ) {
			$terms    = wp_get_object_terms( $entry_ids, $taxonomy, [ 'fields' => 'all_with_object_id' ] );
			$terms    = is_array( $terms ) ? $terms : [];
			$credited = [];

			foreach ( $terms as $term ) {
				$credited[ (int) $term->object_id ] = true;

				if ( ! isset( $people[ $term->slug ] ) ) {
					$people[ $term->slug ] = $coauthors_plus->get_coauthor_by( 'user_nicename', preg_replace( '#^cap-#', '', $term->slug ) );
				}
			}

			// Co-Authors Plus credits an entry without author terms to its
			// author, unless it is set to force guest authors.
			$entry_ids = empty( $coauthors_plus->force_guest_authors ) ? array_values( array_diff( $entry_ids, array_keys( $credited ) ) ) : [];
		}

		foreach ( self::entry_author_ids( $entry_ids ) as $user_id ) {
			$people[] = get_userdata( $user_id );
		}

		$authors = [];

		foreach ( $people as $person ) {
			if ( is_object( $person ) && isset( $person->user_nicename, $person->display_name ) ) {
				$authors[ $person->user_nicename ] = [
					'slug' => (string) $person->user_nicename,
					'name' => (string) $person->display_name,
				];
			}
		}

		$authors = array_values( $authors );
		usort(
			$authors,
			function ( $a, $b ) {
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);

		return $authors;
	}

	/**
	 * The distinct authors (`post_author`) of a set of entries.
	 *
	 * @param int[] $entry_ids Entry IDs.
	 * @return int[] User IDs.
	 */
	private static function entry_author_ids( array $entry_ids ): array {
		global $wpdb;

		$entry_ids = array_filter( array_map( 'absint', $entry_ids ) );

		if ( ! $entry_ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- The IDs are integers; WordPress has no API for distinct post authors.
		$user_ids = $wpdb->get_col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_author > 0 AND ID IN (" . implode( ',', $entry_ids ) . ')' );

		return array_map( 'absint', $user_ids );
	}

	/**
	 * Builds a WP_Date_Query clause from a JSON-encoded DataViews datetime filter.
	 *
	 * The client sends `{ operator, value }` where value is an ISO string for
	 * absolute operators or `{ value, unit }` for relative operators.
	 *
	 * Returns null on any parse failure so the caller forces an empty result.
	 *
	 * @param string $json   JSON-encoded filter.
	 * @param string $column 'date' or 'modified' (maps to post_{column}_gmt).
	 * @return array|null WP_Date_Query clause or null on failure.
	 */
	private static function build_date_query_clause( string $json, string $column ) {
		$f = json_decode( $json, true );

		if ( ! is_array( $f ) || ! isset( $f['operator'] ) ) {
			return null;
		}

		$column  = 'post_' . $column . '_gmt';
		$op      = $f['operator'];
		$value   = $f['value'] ?? null;
		$clause  = [ 'column' => $column ];

		// Relative operators: inThePast, over.
		if ( 'inThePast' === $op || 'over' === $op ) {
			if ( ! is_array( $value ) || ! isset( $value['value'], $value['unit'] ) ) {
				return null;
			}

			$units = [
				'days'   => DAY_IN_SECONDS,
				'weeks'  => WEEK_IN_SECONDS,
				'months' => MONTH_IN_SECONDS,
				'years'  => YEAR_IN_SECONDS,
			];

			if ( ! isset( $units[ $value['unit'] ] ) ) {
				return null;
			}

			$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $value['value'] * $units[ $value['unit'] ] );

			if ( 'inThePast' === $op ) {
				return [
					'column'   => $column,
					'relation' => 'AND',
					[
						'column' => $column,
						'after'  => $cutoff,
					],
					[
						'column' => $column,
						'before' => gmdate( 'Y-m-d H:i:s' ),
					],
				];
			}

			// over: older than N units.
			return [
				'column' => $column,
				'before' => $cutoff,
			];
		}

		// Absolute operators: on, notOn, before, after, beforeInc, afterInc.
		if ( ! is_string( $value ) ) {
			return null;
		}

		$ts = strtotime( $value );

		if ( false === $ts ) {
			return null;
		}

		$iso = gmdate( 'Y-m-d H:i:s', $ts );

		// The user picks a calendar date in site timezone; extract Y/m/d in
		// site time so day-boundary operators match what they see.
		$site_y = (int) wp_date( 'Y', $ts );
		$site_m = (int) wp_date( 'n', $ts );
		$site_d = (int) wp_date( 'j', $ts );

		// Site-local midnight boundaries, shifted to GMT for the _gmt column.
		$offset    = (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS;
		$day_start = gmdate( 'Y-m-d H:i:s', gmmktime( 0, 0, 0, $site_m, $site_d, $site_y ) - $offset );
		$day_end   = gmdate( 'Y-m-d H:i:s', gmmktime( 23, 59, 59, $site_m, $site_d, $site_y ) - $offset );

		switch ( $op ) {
			case 'on':
				return [
					'column'   => $column,
					'relation' => 'AND',
					[
						'column'    => $column,
						'after'     => $day_start,
						'inclusive' => true,
					],
					[
						'column'    => $column,
						'before'    => $day_end,
						'inclusive' => true,
					],
				];
			case 'notOn':
				return [
					'column'   => $column,
					'relation' => 'OR',
					[
						'column' => $column,
						'before' => $day_start,
					],
					[
						'column' => $column,
						'after'  => $day_end,
					],
				];
			case 'before':
				return [
					'column' => $column,
					'before' => $iso,
				];
			case 'after':
				return [
					'column' => $column,
					'after'  => $iso,
				];
			case 'beforeInc':
				return [
					'column'    => $column,
					'before'    => $iso,
					'inclusive' => true,
				];
			case 'afterInc':
				return [
					'column'    => $column,
					'after'     => $iso,
					'inclusive' => true,
				];
			default:
				return null;
		}
	}

	/**
	 * Parses the CSV `status_exclude` param.
	 *
	 * Unlike parse_statuses, absent/empty returns an empty array
	 * (nothing excluded).
	 *
	 * @param mixed $raw Raw status_exclude param.
	 * @return string[]
	 */
	private static function parse_excluded_statuses( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return [];
		}

		$values = array_map( 'trim', explode( ',', $raw ) );

		return array_values(
			array_filter(
				$values,
				static function ( $v ) {
					return in_array( $v, self::ALLOWED_STATUSES, true );
				}
			)
		);
	}

	/** 
	 * Register post-meta used for soft-delete context recovery.
	 *
	 * These keys store the original coverage context at the time a
	 * coverage is trashed, so entries can be recovered even if the
	 * coverage term is later permanently deleted.
	 */
	public static function register_meta() {
		$meta_keys = [
			self::META_ORIGINAL_COVERAGE_ID   => 'integer',
			self::META_ORIGINAL_COVERAGE_NAME => 'string',
			self::META_ORIGINAL_COVERAGE_SLUG => 'string',
		];

		foreach ( $meta_keys as $key => $type ) {
			register_post_meta(
				self::CPT_SLUG,
				$key,
				[
					'type'          => $type,
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => [ __CLASS__, 'can_edit_post_meta' ],
				]
			);
		}
	}

	/**
	 * Populate the recovery context meta with the entry's coverage term
	 * when terms are assigned. Fires on the set_object_terms hook, which
	 * runs after the term relationship has been written to the database,
	 * guaranteeing the terms are available.
	 *
	 * Does not overwrite existing meta — once set, the original coverage
	 * identity is preserved even if the entry is later reassigned to a
	 * recovery term.
	 *
	 * @param int    $object_id  Post ID.
	 * @param array  $terms      Term IDs being assigned.
	 * @param array  $tt_ids     Term taxonomy IDs being assigned.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether terms are being appended.
	 * @param array  $old_tt_ids Old term taxonomy IDs.
	 */
	public static function sync_coverage_context_meta( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		if ( Taxonomy::TAXONOMY_SLUG !== $taxonomy ) {
			return;
		}

		$post = get_post( $object_id );

		if ( ! $post || self::CPT_SLUG !== $post->post_type ) {
			return;
		}

		// Don't sync during trash — the term relationship may be gone.
		if ( 'trash' === $post->post_status ) {
			return;
		}
  
		// Only populate on first save — don't overwrite existing context.
		if ( get_post_meta( $object_id, self::META_ORIGINAL_COVERAGE_SLUG, true ) ) {
			return;
		}

		if ( empty( $terms ) ) {
			return;
		}

		$term = get_term( $terms[0], Taxonomy::TAXONOMY_SLUG );

		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}

		update_post_meta( $object_id, self::META_ORIGINAL_COVERAGE_ID, $term->term_id );
		update_post_meta( $object_id, self::META_ORIGINAL_COVERAGE_NAME, $term->name );
		update_post_meta( $object_id, self::META_ORIGINAL_COVERAGE_SLUG, $term->slug );
	}

	/**
	 * Validate a route parameter is a positive integer.
	 *
	 * @param mixed $value Parameter value.
	 * @return bool
	 */
	public static function validate_numeric_id( $value ): bool {
		return absint( $value ) > 0;
	}

	/**
	 * Permission check for single-entry operations: requires the per-entry
	 * `edit_post` meta cap, so authors can act on their own entries while
	 * contributors and below cannot.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public static function can_edit_entry( \WP_REST_Request $request ): bool {
		$entry_id = (int) $request->get_param( 'entry_id' );
		return current_user_can( 'edit_post', $entry_id );
	}

	/**
	 * Permission check for bulk entry operations: requires `edit_posts`.
	 * Per-entry authorization is enforced in the handler, so authors may
	 * restore their own entries and lower roles are told which they cannot.
	 *
	 * @return bool
	 */
	public static function can_edit_posts(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Permission check for changing entries' author: crediting an entry to
	 * someone else needs the same capability as editing others' entries, and
	 * Co-Authors Plus's own say on who may set bylines when it's on.
	 *
	 * @return bool
	 */
	public static function can_change_authors(): bool {
		$coauthors_plus = self::coauthors_plus();

		return current_user_can( self::EDIT_ENTRIES_CAP )
			&& ( ! $coauthors_plus || $coauthors_plus->current_user_can_set_authors() );
	}

	/**
	 * Whether the current user may set an entry's terms in a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	public static function can_assign_terms( string $taxonomy ): bool {
		$taxonomy_object = get_taxonomy( $taxonomy );

		return $taxonomy_object
			&& is_object_in_taxonomy( self::CPT_SLUG, $taxonomy )
			&& current_user_can( $taxonomy_object->cap->assign_terms );
	}

	/**
	 * Whether the current user may create terms in a taxonomy, by the rule
	 * core's REST terms controller applies: categories and other
	 * hierarchical taxonomies need `edit_terms`, tags only `assign_terms`.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	public static function can_create_terms( string $taxonomy ): bool {
		$taxonomy_object = get_taxonomy( $taxonomy );

		if ( ! $taxonomy_object ) {
			return false;
		}

		return current_user_can(
			is_taxonomy_hierarchical( $taxonomy )
				? $taxonomy_object->cap->edit_terms
				: $taxonomy_object->cap->assign_terms
		);
	}

	/**
	 * Permission check for editing entries' details: the author needs
	 * `can_change_authors()`, and each taxonomy sent needs its
	 * `assign_terms` capability. Whether the user may edit each entry is
	 * checked per entry in the handler.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public static function can_edit_details( WP_REST_Request $request ): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}

		if ( null !== $request->get_param( 'author_id' ) && ! self::can_change_authors() ) {
			return false;
		}

		foreach ( self::DETAILS_TAXONOMIES as $param => $taxonomy ) {
			if ( null !== $request->get_param( $param ) && ! self::can_assign_terms( $taxonomy ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Auth callback for post-meta registration: requires edit_post for
	 * the specific post being modified.
	 *
	 * @param bool   $allowed  Whether the user can edit the meta.
	 * @param string $meta_key Meta key being checked.
	 * @param int    $post_id   Post ID the meta belongs to.
	 * @return bool
	 */
	public static function can_edit_post_meta( $allowed, $meta_key, $post_id ): bool {
		return current_user_can( 'edit_post', $post_id );
	}

	/**
	 * REST handler: restore a single trashed entry.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_restore_entry( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$entry_id = (int) $request->get_param( 'entry_id' );

		$result = self::restore_entry( $entry_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * REST handler: bulk restore trashed entries.
	 *
	 * Processes all entries in a single request so that recovery term
	 * creation is atomic — entries from the same deleted coverage share
	 * one recovery term instead of each creating its own.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_bulk_restore_entries( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$entry_ids = (array) $request->get_param( 'entry_ids' );
		$entry_ids = array_filter( array_map( 'intval', $entry_ids ) );

		if ( empty( $entry_ids ) ) {
			return new \WP_Error(
				'rolling_coverage_no_entry_ids',
				__( 'No entry IDs provided.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		// Cache of recovery terms keyed by original coverage slug, so
		// all entries from the same deleted coverage share one term.
		$recovery_cache = [];

		$results = [];

		foreach ( $entry_ids as $entry_id ) {
			if ( ! current_user_can( 'edit_post', $entry_id ) ) {
				$results[] = [
					'entryId'  => $entry_id,
					'restored' => false,
					'error'    => __( 'You do not have permission to restore this entry.', 'newspack-rolling-coverage' ),
				];
				continue;
			}

			$result = self::restore_entry( $entry_id, $recovery_cache );

			if ( is_wp_error( $result ) ) {
				$results[] = [
					'entryId'  => $entry_id,
					'restored' => false,
					'error'    => $result->get_error_message(),
				];
			} else {
				$results[] = [
					'entryId'         => $entry_id,
					'restored'        => true,
					'coverageId'      => $result['coverageId'],
					'coverageStatus'  => $result['coverageStatus'],
					'coverageCreated' => $result['coverageCreated'],
					'entryStatus'     => $result['entryStatus'],
				];
			}
		}

		return new \WP_REST_Response(
			[
				'results' => $results,
			],
			200
		);
	}

	/**
	 * REST handler: reassign entries, setting their author, categories and
	 * tags, and for a single entry its slug and date.
	 *
	 * Only the details the request names change. The author replaces each
	 * entry's author, and with Co-Authors Plus on for entries it also becomes
	 * the only co-author. Otherwise the byline would keep the old author
	 * while the entries list and the feed, which read `post_author`, show
	 * the new one. Terms replace each entry's terms in that taxonomy, or,
	 * with `append`, are added to them.
	 *
	 * It runs in three passes. The request is checked first, then every
	 * entry (check_entry_details()), and only then is anything written: the
	 * terms named but not found are created when at least one entry passed,
	 * and only the entries that passed are changed (apply_entry_details()).
	 * A rejected request, or one where every entry is refused, writes
	 * nothing and creates no term, and a term this request created that
	 * no entry ended up with is deleted again.
	 *
	 * The slug is sanitized and made unique by WordPress, so the result
	 * reports the slug the entry ended up with. The date is the entry's
	 * local publish date.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_bulk_edit_details( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entry_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $request->get_param( 'entry_ids' ) ) ) ) );
		$author_id = $request->get_param( 'author_id' );
		$slug      = $request->get_param( 'slug' );
		$date      = $request->get_param( 'date' );

		if ( empty( $entry_ids ) ) {
			return new WP_Error(
				'rolling_coverage_no_entry_ids',
				__( 'No entry IDs provided.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		if ( ( null !== $slug || null !== $date ) && count( $entry_ids ) > 1 ) {
			return new WP_Error(
				'rolling_coverage_single_entry_only',
				__( 'The slug and date can only be changed one entry at a time.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		$details = [
			'author' => null,
			'terms'  => [],
			'append' => (bool) $request->get_param( 'append' ),
			'slug'   => null === $slug ? null : sanitize_title( (string) $slug ),
			'date'   => null,
		];

		if ( null !== $author_id ) {
			$details['author'] = get_userdata( (int) $author_id );

			if ( ! $details['author'] || ! user_can( $details['author'], 'edit_posts' ) ) {
				return new WP_Error(
					'rolling_coverage_invalid_author',
					__( 'That person can’t be the author of an entry.', 'newspack-rolling-coverage' ),
					[ 'status' => 400 ]
				);
			}
		}

		if ( null !== $date ) {
			// Read without an offset, the date is in the site's time zone, as core's REST posts endpoint reads it.
			$details['date'] = rest_get_date_with_gmt( (string) $date );

			if ( ! $details['date'] ) {
				return new WP_Error(
					'rolling_coverage_invalid_date',
					__( 'That date isn’t valid.', 'newspack-rolling-coverage' ),
					[ 'status' => 400 ]
				);
			}
		}

		$term_changes = [];

		foreach ( self::DETAILS_TAXONOMIES as $param => $taxonomy ) {
			$changes = $request->get_param( $param );

			if ( null === $changes ) {
				continue;
			}

			$prepared = self::prepare_term_changes( (array) $changes, $taxonomy );

			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}

			$term_changes[ $taxonomy ] = $prepared;
		}

		if ( ! $details['author'] && empty( $term_changes ) && null === $details['slug'] && null === $details['date'] ) {
			return new WP_Error(
				'rolling_coverage_no_details',
				__( 'Nothing to change.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		_prime_post_caches( $entry_ids, true, true );

		$results = [];
		$passed  = [];

		foreach ( $entry_ids as $entry_id ) {
			$error = self::check_entry_details( $entry_id, $details );

			if ( '' === $error ) {
				$passed[] = $entry_id;
				continue;
			}

			$results[ $entry_id ] = [
				'entryId' => $entry_id,
				'updated' => false,
				'error'   => $error,
			];
		}

		if ( $passed ) {
			$created_terms = [];

			foreach ( $term_changes as $taxonomy => $prepared ) {
				$terms = self::create_terms( $prepared['create'], $taxonomy, $created_terms );

				if ( is_wp_error( $terms ) ) {
					self::delete_unused_terms( $created_terms );
					return $terms;
				}

				$details['terms'][ $taxonomy ] = array_values( array_unique( array_merge( $prepared['ids'], $terms ) ) );
			}

			// The coverages' newest-entry times are refreshed once each after the
			// loop instead of on every save. Any save can change them: it can
			// publish a scheduled entry whose time has passed, with or without a
			// new date.
			$newest_entry_hook     = [ Newest_Entry::class, 'on_status_change' ];
			$newest_entry_priority = has_action( 'transition_post_status', $newest_entry_hook );
			$newest_entry_stale    = [];

			if ( false !== $newest_entry_priority ) {
				remove_action( 'transition_post_status', $newest_entry_hook, $newest_entry_priority );
			}

			$was_deferred = wp_defer_term_counting();

			if ( ! $was_deferred ) {
				wp_defer_term_counting( true );
			}

			try {
				foreach ( $passed as $entry_id ) {
					$status_before = get_post_status( $entry_id );

					$results[ $entry_id ] = [ 'entryId' => $entry_id ] + self::apply_entry_details( $entry_id, $details );

					if ( array_intersect( [ $status_before, get_post_status( $entry_id ) ], [ 'publish', 'future' ] ) ) {
						$coverage_ids       = wp_get_post_terms( $entry_id, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] );
						$newest_entry_stale = array_merge( $newest_entry_stale, is_wp_error( $coverage_ids ) ? [] : array_map( 'intval', $coverage_ids ) );
					}
				}
			} finally {
				if ( ! $was_deferred ) {
					wp_defer_term_counting( false );
				}

				if ( false !== $newest_entry_priority ) {
					add_action( 'transition_post_status', $newest_entry_hook, $newest_entry_priority, 3 );

					foreach ( array_unique( $newest_entry_stale ) as $coverage_id ) {
						Newest_Entry::refresh( $coverage_id );
					}
				}

				self::delete_unused_terms( $created_terms );
			}
		}

		$ordered = [];

		foreach ( $entry_ids as $entry_id ) {
			$ordered[] = $results[ $entry_id ];
		}

		return new WP_REST_Response( [ 'results' => $ordered ], 200 );
	}

	/**
	 * Checks whether a Reassign request may change one entry, without
	 * changing anything.
	 *
	 * The entry must exist and not be trashed, the user must be able to edit
	 * it, and it must not be locked by Archive Mode. Dates follow
	 * `wp_insert_post()`'s rule, which schedules an entry dated a minute or
	 * more ahead and publishes a scheduled one dated less than that, on any
	 * save: a published entry can't be moved that far ahead, since WordPress
	 * would quietly schedule it, and saving a scheduled entry dated closer
	 * than that publishes it, so it needs the right to publish. That covers a
	 * scheduled entry whose time passed without cron publishing it, even
	 * when the request sends no date.
	 *
	 * @param int   $entry_id Entry post ID.
	 * @param array $details  The changes, as prepared by handle_bulk_edit_details().
	 * @return string Why the entry is refused, or '' when it may be changed.
	 */
	private static function check_entry_details( int $entry_id, array $details ): string {
		$post = get_post( $entry_id );

		if ( ! $post || self::CPT_SLUG !== $post->post_type || 'trash' === $post->post_status ) {
			return __( 'Entry not found.', 'newspack-rolling-coverage' );
		}

		if ( ! current_user_can( 'edit_post', $entry_id ) ) {
			return __( 'You do not have permission to edit this entry.', 'newspack-rolling-coverage' );
		}

		if ( Archive_Mode::is_entry_archived( $entry_id ) ) {
			return __( 'This entry is archived, so it can’t be edited.', 'newspack-rolling-coverage' );
		}

		if ( Archive_Mode::is_entry_locked( $entry_id ) ) {
			return Archive_Mode::coverage_ended_error( 'rolling_coverage_entry_locked' )->get_error_message();
		}

		$date_gmt = $details['date'] ? $details['date'][1] : $post->post_date_gmt;
		$ahead    = strtotime( $date_gmt . ' +0000' ) - time();

		if ( $details['date'] && 'publish' === $post->post_status && $ahead >= MINUTE_IN_SECONDS ) {
			return __( 'A published entry can’t have a date in the future.', 'newspack-rolling-coverage' );
		}

		if ( 'future' === $post->post_status && $ahead < MINUTE_IN_SECONDS && ! current_user_can( 'publish_post', $entry_id ) ) {
			return __( 'Saving this entry would publish it, and you do not have permission to publish it.', 'newspack-rolling-coverage' );
		}

		return '';
	}

	/**
	 * Applies the Reassign changes to one entry that check_entry_details()
	 * passed.
	 *
	 * The co-author and the terms are written before the post is saved,
	 * because the save's hooks need them: Co-Authors Plus reads `post_author`
	 * back from its author terms on every save, and the save re-applies the
	 * entry's categories and tags. If a later step fails, what was written
	 * before it stays, and the entry is reported as failed.
	 *
	 * @param int   $entry_id Entry post ID.
	 * @param array $details  {
	 *     The changes, as prepared by handle_bulk_edit_details().
	 *
	 *     @type \WP_User|null $author The new author, or null to keep it.
	 *     @type array         $terms  Term IDs to set, keyed by taxonomy.
	 *     @type bool          $append Whether to add the terms rather than replace them.
	 *     @type string|null   $slug   The sanitized slug, or null to keep it.
	 *     @type string[]|null $date   The local and GMT dates, or null to keep them.
	 * }
	 * @return array{updated: bool, error?: string, slug?: string}
	 */
	private static function apply_entry_details( int $entry_id, array $details ): array {
		$changes = [];

		if ( $details['date'] ) {
			$changes['post_date']     = $details['date'][0];
			$changes['post_date_gmt'] = $details['date'][1];
			$changes['edit_date']     = true;
		}

		if ( null !== $details['slug'] ) {
			$changes['post_name'] = $details['slug'];
		}

		if ( $details['author'] ) {
			if ( ! self::set_coauthor( $entry_id, $details['author'] ) ) {
				return [
					'updated' => false,
					'error'   => __( 'Co-Authors Plus couldn’t credit this entry to that person.', 'newspack-rolling-coverage' ),
				];
			}

			$changes['post_author'] = $details['author']->ID;
		}

		foreach ( $details['terms'] as $taxonomy => $ids ) {
			$set = wp_set_post_terms( $entry_id, $ids, $taxonomy, $details['append'] );

			if ( is_wp_error( $set ) ) {
				return [
					'updated' => false,
					'error'   => $set->get_error_message(),
				];
			}
		}

		$updated = self::touch_entry( $entry_id, true, $changes );

		if ( is_wp_error( $updated ) ) {
			return [
				'updated' => false,
				'error'   => $updated->get_error_message(),
			];
		}

		$post = get_post( $entry_id );

		// A scheduled entry moved into the past was just published. The entries
		// route settles its push notification in `rest_after_insert_*`, which
		// this route never fires, so settle it here; it does nothing otherwise.
		if ( $post instanceof WP_Post ) {
			Push_Notifications::settle_rest_publish( $post );
		}

		$result = [ 'updated' => true ];

		if ( null !== $details['slug'] ) {
			$result['slug'] = get_post_field( 'post_name', $entry_id );
		}

		return $result;
	}

	/**
	 * Checks the terms a Reassign request sets in one taxonomy without
	 * changing anything: every ID must be a term of the taxonomy, the user
	 * must be able to assign each term found (`assign_term`), and names with
	 * no term of exactly that name need permission to create terms.
	 *
	 * Names are matched by find_term_by_name(): by name, ignoring case, never
	 * by slug.
	 *
	 * @param array  $changes  The request's `ids` and `names` for the taxonomy.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array{ids: int[], create: string[]}|WP_Error Existing term IDs and the names to create.
	 */
	private static function prepare_term_changes( array $changes, string $taxonomy ): array|WP_Error {
		$is_category = 'category' === $taxonomy;
		$ids         = [];

		foreach ( (array) ( $changes['ids'] ?? [] ) as $term_id ) {
			$term = get_term( (int) $term_id, $taxonomy );

			if ( ! $term instanceof \WP_Term ) {
				return new WP_Error(
					'rolling_coverage_invalid_term',
					$is_category
						? __( 'One of the chosen categories doesn’t exist.', 'newspack-rolling-coverage' )
						: __( 'One of the chosen tags doesn’t exist.', 'newspack-rolling-coverage' ),
					[ 'status' => 400 ]
				);
			}

			$ids[] = (int) $term->term_id;
		}

		$create = [];

		foreach ( (array) ( $changes['names'] ?? [] ) as $name ) {
			$name = sanitize_text_field( (string) $name );

			if ( '' === $name ) {
				continue;
			}

			$existing = self::find_term_by_name( $name, $taxonomy );

			if ( $existing ) {
				$ids[] = $existing;
				continue;
			}

			$create[ mb_strtolower( $name ) ] = $name;
		}

		$ids = array_values( array_unique( $ids ) );

		foreach ( $ids as $term_id ) {
			if ( ! current_user_can( 'assign_term', $term_id ) ) {
				return new WP_Error(
					'rolling_coverage_cannot_assign_term',
					$is_category
						? __( 'You don’t have permission to assign one of the chosen categories.', 'newspack-rolling-coverage' )
						: __( 'You don’t have permission to assign one of the chosen tags.', 'newspack-rolling-coverage' ),
					[ 'status' => 403 ]
				);
			}
		}

		if ( $create && ! self::can_create_terms( $taxonomy ) ) {
			return new WP_Error(
				'rolling_coverage_cannot_create_terms',
				$is_category
					? __( 'You don’t have permission to create categories.', 'newspack-rolling-coverage' )
					: __( 'You don’t have permission to create tags.', 'newspack-rolling-coverage' ),
				[ 'status' => 403 ]
			);
		}

		return [
			'ids'    => $ids,
			'create' => array_values( $create ),
		];
	}

	/**
	 * The term of a taxonomy with exactly this name, matched as
	 * `wp_insert_term()` matches names: by name, ignoring case, never by
	 * slug, so "Apple" doesn't pick up "Apple Inc." whose slug is `apple`.
	 * The database's collation also ignores accents, so candidates are
	 * compared again here and "Cafe" doesn't pick up "Café". A typed name
	 * stands for a new top-level term, so in a hierarchical taxonomy only
	 * top-level terms match; a term under a parent is picked by ID.
	 *
	 * @param string $name     Sanitized term name.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int The term's ID, or 0 when there is none.
	 */
	private static function find_term_by_name( string $name, string $taxonomy ): int {
		$query = [
			'taxonomy'               => $taxonomy,
			'name'                   => $name,
			'hide_empty'             => false,
			'number'                 => 10,
			'update_term_meta_cache' => false,
		];

		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$query['parent'] = 0;
		}

		$candidates = get_terms( $query );

		if ( is_wp_error( $candidates ) ) {
			return 0;
		}

		$stored_name = strtolower( wp_unslash( sanitize_term_field( 'name', $name, 0, $taxonomy, 'db' ) ) );

		foreach ( $candidates as $candidate ) {
			if ( $stored_name === strtolower( $candidate->name ) ) {
				return (int) $candidate->term_id;
			}
		}

		return 0;
	}

	/**
	 * Creates terms in a taxonomy, using the existing term when one by the
	 * same name turns up in the meantime.
	 *
	 * @param string[] $names    Term names.
	 * @param string   $taxonomy Taxonomy slug.
	 * @param array    $created  Collects the IDs of the terms created, by taxonomy, including before a failure.
	 * @return int[]|WP_Error The terms' IDs.
	 */
	private static function create_terms( array $names, string $taxonomy, array &$created ): array|WP_Error {
		$ids = [];

		foreach ( $names as $name ) {
			$inserted = wp_insert_term( $name, $taxonomy );

			if ( is_wp_error( $inserted ) ) {
				$existing = (int) $inserted->get_error_data( 'term_exists' );

				if ( $existing ) {
					$ids[] = $existing;
					continue;
				}

				return new WP_Error(
					'rolling_coverage_term_not_created',
					$inserted->get_error_message(),
					[ 'status' => 400 ]
				);
			}

			$ids[]                   = (int) $inserted['term_id'];
			$created[ $taxonomy ][] = (int) $inserted['term_id'];
		}

		return $ids;
	}

	/**
	 * Deletes terms a Reassign request created that no entry or other object
	 * ended up with, such as when every entry failed to save.
	 *
	 * @param array $created Term IDs, by taxonomy.
	 */
	private static function delete_unused_terms( array $created ): void {
		foreach ( $created as $taxonomy => $term_ids ) {
			foreach ( $term_ids as $term_id ) {
				$objects = get_objects_in_term( $term_id, $taxonomy );

				if ( ! is_wp_error( $objects ) && empty( $objects ) ) {
					wp_delete_term( $term_id, $taxonomy );
				}
			}
		}
	}

	/**
	 * Makes a user an entry's only co-author when Co-Authors Plus is on for
	 * entries. It runs before the `post_author` update because Co-Authors
	 * Plus re-reads `post_author` from the author terms on every save.
	 * `add_coauthors()` also writes `post_author` itself, so `post_updated`
	 * listeners see the new author on both sides of the save.
	 *
	 * Co-Authors Plus finds co-authors by nicename, and a guest author can
	 * hold the same one as a user. The nicename is looked up first, and
	 * nothing is written unless it leads to this user, so the entry is never
	 * credited to someone else.
	 *
	 * @param int      $entry_id Entry post ID.
	 * @param \WP_User $author   The new author.
	 * @return bool False when Co-Authors Plus couldn't set the user.
	 */
	private static function set_coauthor( int $entry_id, \WP_User $author ): bool {
		$coauthors_plus = self::coauthors_plus();

		if ( ! $coauthors_plus ) {
			return true;
		}

		$coauthor = $coauthors_plus->get_coauthor_by( 'user_nicename', $author->user_nicename );
		$user_id  = 0;

		if ( $coauthor instanceof \WP_User ) {
			$user_id = (int) $coauthor->ID;
		} elseif ( is_object( $coauthor ) && isset( $coauthor->wp_user ) && $coauthor->wp_user instanceof \WP_User ) {
			$user_id = (int) $coauthor->wp_user->ID;
		}

		if ( $user_id !== (int) $author->ID ) {
			return false;
		}

		return (bool) $coauthors_plus->add_coauthors( $entry_id, [ $author->user_nicename ] );
	}

	/**
	 * Co-Authors Plus, when it's active and on for entries.
	 *
	 * @return object|null The plugin's main object, or null.
	 */
	public static function coauthors_plus(): ?object {
		global $coauthors_plus;

		if (
			! is_object( $coauthors_plus )
			|| ! method_exists( $coauthors_plus, 'is_post_type_enabled' )
			|| ! method_exists( $coauthors_plus, 'current_user_can_set_authors' )
			|| ! method_exists( $coauthors_plus, 'get_coauthor_by' )
			|| ! method_exists( $coauthors_plus, 'add_coauthors' )
			|| ! $coauthors_plus->is_post_type_enabled( self::CPT_SLUG )
		) {
			return null;
		}

		return $coauthors_plus;
	}

	/**
	 * Bring an entry's trashed coverage back before the entry is restored,
	 * in the status it had (Taxonomy::restore_coverage()).
	 *
	 * A coverage that had ended stays in the trash with a WP_Error, since
	 * its entries are locked and restoring one must not reopen it; everyone
	 * gets that answer, as for an ended coverage outside the trash.
	 * Restoring any other trashed coverage is an editorial action, so a
	 * user without `manage_categories` gets a WP_Error instead.
	 *
	 * @param int $coverage_id Coverage term ID.
	 * @return bool|\WP_Error True when the coverage isn't trashed, WP_Error when it cannot be restored.
	 */
	private static function restore_trashed_coverage( int $coverage_id ): bool|\WP_Error {
		$current_status = get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true );

		if ( 'trash' !== $current_status ) {
			return true;
		}

		if ( Taxonomy::STATUS_ARCHIVED === Taxonomy::status_before_trash( $coverage_id ) ) {
			return new \WP_Error(
				'rolling_coverage_entry_locked',
				sprintf(
					/* translators: %s: The status that ends a liveblog, e.g. "Ended". */
					__( 'This entry’s liveblog is in the trash and was set to “%s”. Restore the liveblog and change its status first.', 'newspack-rolling-coverage' ),
					Status_Labels::get_all()[ Taxonomy::STATUS_ARCHIVED ]
				),
				[ 'status' => 403 ]
			);
		}

		if ( ! current_user_can( 'manage_categories' ) ) {
			return new \WP_Error(
				'rolling_coverage_coverage_trashed',
				__( 'An editor needs to restore the liveblog before this entry can be restored.', 'newspack-rolling-coverage' ),
				[ 'status' => 403 ]
			);
		}

		Taxonomy::restore_coverage( $coverage_id );

		return true;
	}

	/**
	 * Restore a single trashed entry.
	 *
	 * Priority order for finding the coverage to assign to:
	 * 1. If the entry still has a coverage term assigned (relationship
	 *    intact), use that term, bringing it back from the trash
	 *    (restore_trashed_coverage()).
	 * 2. If no term is assigned but META_ORIGINAL_COVERAGE_ID exists and
	 *    the term still exists, reassign to it, bringing it back from the
	 *    trash the same way.
	 * 3. If neither, create or reuse a "{name} - recovery" term.
	 *
	 * @param int   $entry_id       Entry post ID.
	 * @param array $recovery_cache Optional cache of recovery terms keyed by
	 *                              original coverage slug, for bulk dedup.
	 * @return array|\WP_Error Result array or error.
	 */
	private static function restore_entry( int $entry_id, array &$recovery_cache = [] ): array|\WP_Error {
		$entry = get_post( $entry_id );

		if ( ! $entry || self::CPT_SLUG !== $entry->post_type ) {
			return new \WP_Error(
				'rolling_coverage_entry_not_found',
				__( 'Entry not found.', 'newspack-rolling-coverage' ),
				[ 'status' => 404 ]
			);
		}

		if ( 'trash' !== $entry->post_status ) {
			return new \WP_Error(
				'rolling_coverage_entry_not_trashed',
				__( 'Entry is not in trash.', 'newspack-rolling-coverage' ),
				[ 'status' => 400 ]
			);
		}

		if ( Archive_Mode::is_entry_archived( $entry_id ) ) {
			return new \WP_Error(
				'rolling_coverage_entry_locked',
				__( 'This entry is archived, so it can’t be restored.', 'newspack-rolling-coverage' ),
				[ 'status' => 403 ]
			);
		}

		if ( Archive_Mode::is_entry_locked( $entry_id ) ) {
			return Archive_Mode::coverage_ended_error( 'rolling_coverage_entry_locked' );
		}

		if ( Summary::is_summary( $entry_id ) && Summary::collides( $entry_id ) ) {
			return Summary::exists_error();
		}

		$coverage_id      = 0;
		$coverage_created = false;

		// Step 1: Check if the entry still has a coverage term assigned.
		$terms = wp_get_post_terms( $entry_id, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'all' ] );

		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
			// Term relationship is intact — use the assigned coverage.
			$coverage_id = (int) $terms[0]->term_id;

			$restored = self::restore_trashed_coverage( $coverage_id );

			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
		}

		// Step 2: No term assigned — check META_ORIGINAL_COVERAGE_ID.
		if ( ! $coverage_id ) {
			$original_id = (int) get_post_meta( $entry_id, self::META_ORIGINAL_COVERAGE_ID, true );

			if ( $original_id && term_exists( $original_id, Taxonomy::TAXONOMY_SLUG ) ) {
				// Original coverage still exists — reassign the entry to it.
				$coverage_id = $original_id;

				$restored = self::restore_trashed_coverage( $coverage_id );

				if ( is_wp_error( $restored ) ) {
					return $restored;
				}

				wp_set_post_terms( $entry_id, [ $coverage_id ], Taxonomy::TAXONOMY_SLUG );
			}
		}

		// Step 3: Coverage no longer exists — create or reuse a recovery term.
		if ( ! $coverage_id ) {
			// Creating a coverage is an editorial action: a user who may edit
			// the entry but not create liveblogs (an author editing their own
			// entry) must not reach it.
			if ( ! current_user_can( get_taxonomy( Taxonomy::TAXONOMY_SLUG )->cap->edit_terms ) ) {
				return new \WP_Error(
					'rolling_coverage_coverage_deleted',
					__( 'This entry\'s liveblog was deleted. An editor needs to restore it.', 'newspack-rolling-coverage' ),
					[ 'status' => 403 ]
				);
			}

			$original_name = get_post_meta( $entry_id, self::META_ORIGINAL_COVERAGE_NAME, true );
			$original_slug = get_post_meta( $entry_id, self::META_ORIGINAL_COVERAGE_SLUG, true );

			// Build a deterministic recovery slug so all entries from the
			// same deleted coverage share one recovery term.
			if ( $original_slug ) {
				$recovery_slug = $original_slug . '-recovery';
			} elseif ( $original_name ) {
				$recovery_slug = sanitize_title( $original_name ) . '-recovery';
			} else {
				$recovery_slug = '';
			}

			// No recovery context available — keep the entry in trash.
			if ( ! $recovery_slug || ! $original_name ) {
				return new \WP_Error(
					'rolling_coverage_no_recovery_context',
					__( 'This entry has no liveblog to restore to.', 'newspack-rolling-coverage' ),
					[ 'status' => 400 ]
				);
			}

			$recovery_name = $original_name . ' - recovery';

			// Check the in-memory cache first (bulk dedup).
			if ( isset( $recovery_cache[ $recovery_slug ] ) ) {
				$coverage_id = $recovery_cache[ $recovery_slug ];
			} else {
				// Check if a recovery term already exists in the database.
				$existing = get_term_by( 'slug', $recovery_slug, Taxonomy::TAXONOMY_SLUG );

				if ( $existing ) {
					$coverage_id = (int) $existing->term_id;
				} else {
					$insert_result = wp_insert_term(
						$recovery_name,
						Taxonomy::TAXONOMY_SLUG,
						[ 'slug' => $recovery_slug ]
					);

					if ( is_wp_error( $insert_result ) ) {
						// Slug conflict — try again without a custom slug.
						$insert_result = wp_insert_term(
							$recovery_name,
							Taxonomy::TAXONOMY_SLUG
						);

						if ( is_wp_error( $insert_result ) ) {
							return $insert_result;
						}
					}

					$coverage_id      = (int) $insert_result['term_id'];
					$coverage_created = true;
				}

				// Cache for subsequent entries in the same bulk request.
				$recovery_cache[ $recovery_slug ] = $coverage_id;
			}

			// Assign entry to the coverage term.
			wp_set_post_terms( $entry_id, [ $coverage_id ], Taxonomy::TAXONOMY_SLUG );

			// Update post-meta with new coverage ID.
			update_post_meta( $entry_id, self::META_ORIGINAL_COVERAGE_ID, $coverage_id );
		}

		// Use core's wp_untrash_post to properly clean up _wp_trash_meta_status and restore to the original status.
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$untrashed = wp_untrash_post( $entry_id );
		remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );

		if ( ! $untrashed ) {
			return new \WP_Error(
				'rolling_coverage_restore_failed',
				__( 'Failed to restore entry.', 'newspack-rolling-coverage' ),
				[ 'status' => 500 ]
			);
		}

		$previous_status = get_post_status( $entry_id );

		// Core's _wp_trash_meta_status is cleaned up by wp_untrash_post, so no manual cleanup is needed.
		$coverage_status = get_term_meta( $coverage_id, Taxonomy::STATUS_META_KEY, true );

		return [
			'restored'        => true,
			'coverageId'      => $coverage_id,
			'coverageStatus'  => $coverage_status ? $coverage_status : 'active',
			'coverageCreated' => $coverage_created,
			'entryStatus'     => $previous_status,
		];
	}

	/**
	 * Cron handler: delete orphaned entries in batches.
	 *
	 * An orphaned entry is one that has no coverage term assigned but
	 * has META_ORIGINAL_COVERAGE_ID set — meaning its coverage was
	 * permanently deleted. Uses fields=ids and a fixed batch size to
	 * avoid memory or timeout issues. Reschedules itself if more
	 * orphaned entries remain.
	 */
	public static function cleanup_orphaned_entries(): void {
		$all_term_ids = get_terms(
			[
				'taxonomy'   => Taxonomy::TAXONOMY_SLUG,
				'fields'     => 'ids',
				'hide_empty' => false,
				'number'     => 0,
			]
		);

		if ( is_wp_error( $all_term_ids ) ) {
			$all_term_ids = [];
		}

		$query = new WP_Query(
			[
				'post_type'        => self::CPT_SLUG,
				'post_status'      => 'any', // excludes trash by default.
				Summary::QUERY_VAR => 'include',
				'posts_per_page'   => self::CLEANUP_BATCH_SIZE,
				'fields'           => 'ids',
				'no_found_rows'    => false,
				'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => self::META_ORIGINAL_COVERAGE_ID,
						'compare' => 'EXISTS',
					],
				],
				'tax_query'        => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => Taxonomy::TAXONOMY_SLUG,
						'field'    => 'term_id',
						'terms'    => $all_term_ids,
						'operator' => 'NOT IN',
					],
				],
			]
		);

		if ( empty( $query->posts ) ) {
			return;
		}

		foreach ( $query->posts as $entry_id ) {
			wp_delete_post( (int) $entry_id, true );
		}

		// Reschedule if more orphaned entries remain.
		if ( $query->found_posts > count( $query->posts ) ) {
			wp_schedule_single_event( time() + 60, self::CLEANUP_CRON_HOOK );
		}
	}
}
