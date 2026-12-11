<?php
/**
 * Social sharing: share URL generation and redirect from entry permalink
 * back to the source page where the rolling-coverage block is placed.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Handles social sharing: share URL generation, redirect from entry
 * permalink to the source page, and deep-link entry resolution.
 */
class Social_Sharing {

	// Query var used to deep-link an entry for non-JS crawlers.
	const ENTRY_QUERY_VAR = 'rolling-coverage-entry';

	// Query var carrying the source page URL (where the block is placed).
	const SOURCE_QUERY_VAR = 'rc_source';
  
	//Script handle of the client-side redirect, printed in <head>.
	const REDIRECT_SCRIPT_HANDLE = 'newspack-rolling-coverage-share-redirect';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'query_vars', [ __CLASS__, 'register_query_var' ] );
		add_action( 'wp', [ __CLASS__, 'read_entry_query_var' ] );
		add_action( 'template_redirect', [ __CLASS__, 'redirect_entry_to_canonical' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_redirect_script' ] );
	}

	/**
	 * Register the source query var so WordPress recognizes it. The entry
	 * deep-link var stays unregistered: see read_entry_query_var().
	 *
	 * @param mixed $vars Existing public query vars (array or string).
	 * @return array Filtered query vars.
	 */
	public static function register_query_var( $vars ) {
		if ( ! is_array( $vars ) ) {
			$vars = [];
		}
		$vars[] = self::SOURCE_QUERY_VAR;
		return $vars;
	}

	/**
	 * Enqueue a client-side redirect script in <head> when an entry is
	 * Make the entry deep-link var available once the main query has run.
	 *
	 * Registering it as a public query var would make WordPress show the blog
	 * posts page for a deep link to a static front page, since the front page
	 * only resolves on a request with no public query vars.
	 */
	public static function read_entry_query_var(): void {
		$slug = $_GET[ self::ENTRY_QUERY_VAR ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput

		if ( is_string( $slug ) && '' !== $slug ) {
			set_query_var( self::ENTRY_QUERY_VAR, sanitize_text_field( wp_unslash( $slug ) ) );
		}
	}

	/**
	 * Inject a client-side redirect script in <head> when an entry is
	 * visited with an `rc_source` query var.
	 *
	 * Social crawlers (Facebook, Twitter, LinkedIn, etc.) do not execute
	 * JavaScript, so they see the entry's own page with correct OG tags
	 * rendered by the active SEO plugin. Human visitors are redirected
	 * to the source page with the deep-link query var, where the feed opens
	 * at that entry.
	 */
	public static function enqueue_redirect_script(): void {
		if ( ! is_singular( Post_Type::CPT_SLUG ) ) {
			return;
		}

		$entry = get_queried_object();

		if ( ! $entry instanceof WP_Post ) {
			return;
		}

		// Mirror Core's ?p=<id> guard to prevent slug enumeration of non-published posts.
		if ( ! is_post_publicly_viewable( $entry ) ) {
			return;
		}

		$slug = $entry->post_name;

		if ( ! $slug ) {
			return;
		}

		$source_post_id = (int) get_query_var( self::SOURCE_QUERY_VAR );

		if ( ! $source_post_id ) {
			return;
		}

		// Prevent non-public source ID from being discoverable.
		if ( ! is_post_publicly_viewable( $source_post_id ) ) {
			return;
		}

		$source_url = get_permalink( $source_post_id );

		if ( ! $source_url ) {
			return;
		}

		// Carry utm_* and other campaign params on to the source page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public share link; get_forwarded_params() validates and sanitizes each name and value.
		$incoming_params = self::get_forwarded_params( wp_unslash( $_GET ) );

		// The slug is stored URL-encoded already.
		$redirect_url = esc_url_raw(
			add_query_arg(
				array_merge( [ self::ENTRY_QUERY_VAR => $slug ], $incoming_params ),
				$source_url
			) . '#' . Rolling_Coverage_Block::MARKUP_PREFIX . '-entry-' . $entry->ID
		);

		wp_register_script( self::REDIRECT_SCRIPT_HANDLE, false, [], NEWSPACK_ROLLING_COVERAGE_VERSION, false );
		wp_enqueue_script( self::REDIRECT_SCRIPT_HANDLE );
		wp_add_inline_script( self::REDIRECT_SCRIPT_HANDLE, 'window.location.replace(' . wp_json_encode( $redirect_url ) . ');' );
	}

	/**
	 * The query parameters a share link carries on to the source page, such
	 * as utm_* campaign tags, ready for add_query_arg().
	 *
	 * Only scalar parameters with a plain name (letters, digits, `_` and `-`)
	 * are kept; anything else is dropped rather than repaired. Values are
	 * sanitized as text. Both are URL-encoded, since add_query_arg() doesn't
	 * encode what it's given. The share link's own source and the entry
	 * parameter are dropped, since the redirect sets the entry itself.
	 *
	 * @param array $query Unslashed query parameters.
	 * @return array<string, string>
	 */
	public static function get_forwarded_params( array $query ): array {
		unset( $query[ self::SOURCE_QUERY_VAR ], $query[ self::ENTRY_QUERY_VAR ] );

		$params = [];

		foreach ( $query as $name => $value ) {
			if ( ! is_string( $name ) || ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $name ) ) {
				continue;
			}

			$params[ rawurlencode( $name ) ] = rawurlencode( sanitize_text_field( (string) $value ) );
		}

		return $params;
	}

	/**
	 * Redirect a plain entry permalink request to its coverage's page.
	 *
	 * When the entry's coverage has a page, the entry is not a good place to
	 * land on its own — it lacks the surrounding coverage context. In that
	 * case the reader is sent (302) to the page with
	 * the entry deep-link query var and anchor so the feed opens at that entry.
	 *
	 * When the coverage has no page, the request is left untouched and the
	 * single entry template renders as a fallback.
	 *
	 * Requests carrying `rc_source` come from the share button and are handled
	 * by the client-side {@see enqueue_redirect_script()} flow, so they are
	 * skipped here.
	 */
	public static function redirect_entry_to_canonical(): void {
		// Mirror redirect_canonical(): only GET/HEAD requests are redirectable.
		if ( isset( $_SERVER['REQUEST_METHOD'] )
			&& ! in_array( strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ), [ 'GET', 'HEAD' ], true )
		) {
			return;
		}

		// Don't hijack previews, embeds, feeds, or admin requests — editors must be able to preview the entry itself.
		if ( ! is_singular( Post_Type::CPT_SLUG ) || is_preview() || is_embed() || is_feed() ) {
			return;
		}

		$entry = get_queried_object();

		if ( ! $entry instanceof WP_Post ) {
			return;
		}

		// Mirror Core's ?p=<id> guard to prevent slug enumeration of non-published posts.
		if ( ! is_post_publicly_viewable( $entry ) ) {
			return;
		}

		// Don't redirect a password-protected entry; the reader must be able to reach the password form.
		if ( post_password_required( $entry ) ) {
			return;
		}

		// Share links (?rc_source=) use the client-side JS redirect to the
		// origin page; don't override that here.
		if ( (int) get_query_var( self::SOURCE_QUERY_VAR ) ) {
			return;
		}

		$canonical_url = self::get_entry_canonical_url( $entry );

		if ( '' === $canonical_url ) {
			return;
		}

		// The Summary shows above the feed, not in it, so it has no entry to jump to.
		$redirect_url = Summary::is_summary( $entry->ID ) ? $canonical_url : self::get_entry_deep_link( $entry, $canonical_url );

		/**
		 * Filters the URL an entry permalink redirects to.
		 *
		 * Return an empty string or false to disable the redirect and render
		 * the single entry template instead.
		 *
		 * @param string  $redirect_url The coverage's page URL with the entry deep-link.
		 * @param WP_Post $entry        Entry post object.
		 */
		$redirect_url = apply_filters( 'newspack_rolling_coverage_entry_redirect_url', $redirect_url, $entry );

		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			return;
		}

		// Avoid a redirect loop when the page resolves to the entry's own
		// permalink path (the query var/fragment would defeat a string compare).
		$current_path  = (string) wp_parse_url( get_permalink( $entry ), PHP_URL_PATH );
		$redirect_path = (string) wp_parse_url( $redirect_url, PHP_URL_PATH );

		if ( '' !== $current_path && untrailingslashit( $redirect_path ) === untrailingslashit( $current_path ) ) {
			return;
		}

		/**
		 * Filters the HTTP status used when redirecting an entry to its coverage's page.
		 *
		 * Defaults to 302 (temporary) so a page that later changes is not
		 * cached permanently by browsers.
		 *
		 * @param int     $status       HTTP redirect status.
		 * @param WP_Post $entry        Entry post object.
		 * @param string  $redirect_url Destination URL.
		 */
		$status = (int) apply_filters( 'newspack_rolling_coverage_entry_redirect_status', 302, $entry, $redirect_url );

		wp_safe_redirect( $redirect_url, $status );
		exit;
	}

	/**
	 * The link to an entry on a page showing its coverage, which opens the
	 * feed at the entry. A fragment already on the page URL is dropped, so
	 * the link carries one.
	 *
	 * @param WP_Post $entry    Entry post object.
	 * @param string  $page_url URL of the page showing the coverage.
	 * @return string
	 */
	public static function get_entry_deep_link( WP_Post $entry, string $page_url ): string {
		return add_query_arg( self::ENTRY_QUERY_VAR, $entry->post_name, explode( '#', $page_url, 2 )[0] )
			. '#' . Rolling_Coverage_Block::MARKUP_PREFIX . '-entry-' . $entry->ID;
	}

	/**
	 * The page an entry's permalink leads to: that of the first assigned
	 * coverage term that has one (see Taxonomy::get_coverage_page_url()).
	 *
	 * @param WP_Post $entry Entry post object.
	 * @return string Page URL, or empty string if none has a page.
	 */
	public static function get_entry_canonical_url( WP_Post $entry ): string {
		$term_ids = wp_get_post_terms( $entry->ID, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] );

		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return '';
		}

		foreach ( $term_ids as $term_id ) {
			$page_url = Taxonomy::get_coverage_page_url( (int) $term_id );

			if ( '' !== $page_url ) {
				return $page_url;
			}
		}

		return '';
	}

	/**
	 * The post a capped feed's share links send readers to: the one at the
	 * coverage's main page.
	 *
	 * @param WP_Post $entry Entry post object.
	 * @return int Post ID; 0 when the main page has no post behind it, or has
	 *             a query the post's permalink doesn't, or no coverage has a
	 *             main page, leaving the plain permalink to redirect there or
	 *             show the entry's own page.
	 */
	private static function get_coverage_page_source( WP_Post $entry ): int {
		$coverages = get_the_terms( $entry, Taxonomy::TAXONOMY_SLUG );

		foreach ( is_array( $coverages ) ? $coverages : [] as $coverage ) {
			$page_url = Taxonomy::get_coverage_page_url( (int) $coverage->term_id );

			if ( '' === $page_url ) {
				continue;
			}

			$post_id = Entry_Bindings::url_to_post_id( $page_url );

			// The redirect rebuilds an `rc_source` link from the permalink, which would drop the query.
			if ( $post_id && (string) wp_parse_url( $page_url, PHP_URL_QUERY ) !== (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_QUERY ) ) {
				return 0;
			}

			return $post_id;
		}

		return 0;
	}

	/**
	 * Build the shareable URL for an entry.
	 *
	 * The URL points to the entry's own permalink with an `rc_source`
	 * query var carrying the source page's post ID so social crawlers
	 * see correct OG tags on the entry's page, while human visitors
	 * are redirected to the source page. A full feed's source is the page
	 * holding it. A capped feed shows only a few entries, so its source is the
	 * coverage's page, and without one the URL is the plain permalink.
	 *
	 * @param int $entry_id Entry post ID.
	 * @return string Share URL, or empty string if no entry or source URL.
	 */
	public static function get_entry_share_url( int $entry_id ): string {
		$entry = get_post( $entry_id );

		if ( ! $entry instanceof WP_Post || Post_Type::CPT_SLUG !== $entry->post_type || 'publish' !== $entry->post_status ) {
			return '';
		}

		$entry_permalink = get_permalink( $entry );

		if ( ! $entry_permalink ) {
			return '';
		}

		$source_post_id = Rolling_Coverage_Block::is_rendering_capped_feed() ? self::get_coverage_page_source( $entry ) : Rolling_Coverage_Block::get_host_post_id();

		if ( ! $source_post_id ) {
			return $entry_permalink;
		}

		return add_query_arg( self::SOURCE_QUERY_VAR, $source_post_id, $entry_permalink );
	}

	/**
	 * Resolve an entry slug to its WP_Post.
	 *
	 * @param string $slug Entry slug (post_name).
	 * @return WP_Post|null Entry post object, or null if not found.
	 */
	public static function resolve_entry_by_slug( string $slug ): ?WP_Post {
		$slug = trim( $slug );

		if ( '' === $slug ) {
			return null;
		}

		$query = new \WP_Query(
			[
				'post_type'           => Post_Type::CPT_SLUG,
				'post_status'         => 'publish',
				'name'                => $slug,
				'posts_per_page'      => 1,
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			]
		);

		if ( ! empty( $query->posts ) && $query->posts[0] instanceof WP_Post ) {
			return $query->posts[0];
		}

		return null;
	}
}
