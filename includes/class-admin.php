<?php
/**
 * Admin interface for Rolling Coverage management.
 *
 * @package Newspack_Rolling_Coverage
 */

namespace Newspack_Rolling_Coverage;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the admin menu page and asset enqueuing.
 */
class Admin {

	const MENU_SLUG            = 'rolling-coverage';
	const SETTINGS_MENU_SLUG   = 'rolling-coverage-settings';
	const CONNECTION_MENU_SLUG = 'rolling-coverage-connection';
	const SCREEN_BODY_CLASS    = 'newspack-rolling-coverage-admin-screen';

	/**
	 * Slug of the AI page that the Settings page's AI tab replaced. Requests
	 * for it are redirected to that tab.
	 */
	const LEGACY_AI_MENU_SLUG = 'rolling-coverage-ai';

	/**
	 * Menu icon: the `liveStreaming` glyph from newspack-icons.
	 */
	const MENU_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M18.364 5.636A9 9 0 0 1 18.364 18.364L17.3033 17.3033A7.5 7.5 0 0 0 17.3033 6.6967ZM5.636 18.364A9 9 0 0 1 5.636 5.636L6.6967 6.6967A7.5 7.5 0 0 0 6.6967 17.3033ZM15.7123 8.2877A5.25 5.25 0 0 1 15.7123 15.7123L14.6517 14.6517A3.75 3.75 0 0 0 14.6517 9.3483ZM8.2877 15.7123A5.25 5.25 0 0 1 8.2877 8.2877L9.3483 9.3483A3.75 3.75 0 0 0 9.3483 14.6517ZM12 10.5A1.5 1.5 0 1 1 12 13.5A1.5 1.5 0 1 1 12 10.5Z"/></svg>';

	/**
	 * Top-level menu item this plugin's menu sits directly below.
	 */
	const MENU_ANCHOR = 'edit.php?post_type=newspack_nl_cpt';

	/**
	 * Hook suffixes for plugin admin pages, keyed by SPA route.
	 *
	 * Captured from add_menu_page()/add_submenu_page() return values
	 * so comparisons use the actual runtime value, not a reconstructed
	 * (language-sensitive) string.
	 *
	 * @var string[]
	 */
	private static $page_hooks = [];

	/**
	 * What WordPress appends to the page title in the admin tab, e.g.
	 * " ‹ Site — WordPress". The admin script prefixes it with the current
	 * view's label, so the tab follows the hash route.
	 *
	 * @var string
	 */
	private static $admin_title_suffix = '';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'add_body_class' ) );
		add_filter( 'admin_title', array( __CLASS__, 'capture_admin_title_suffix' ), PHP_INT_MAX, 2 );
		add_action( 'load-edit.php', array( __CLASS__, 'redirect_entry_list' ) );
		// The old page is no longer registered, so WordPress denies access to it before admin_init.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_legacy_ai_page' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_entry_editor' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_breakout_editor' ) );
		add_filter( 'custom_menu_order', '__return_true' );
		// After Newspack's own wizard ordering, which runs at 11.
		add_filter( 'menu_order', array( __CLASS__, 'menu_order' ), 12 );
		add_filter(
			'should_load_block_editor_scripts_and_styles',
			array( __CLASS__, 'filter_should_load_block_editor_scripts' )
		);
	}

	/**
	 * Register admin menu pages, capturing each hook suffix.
	 */
	public static function add_menu_page(): void {
		self::$page_hooks['coverages'] = add_menu_page(
			__( 'Rolling Coverage', 'newspack-rolling-coverage' ),
			__( 'Rolling Coverage', 'newspack-rolling-coverage' ),
			'edit_posts',
			self::MENU_SLUG,
			[ __CLASS__, 'render_page' ],
			'data:image/svg+xml;base64,' . base64_encode( self::MENU_ICON_SVG ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			30
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'All Liveblogs', 'newspack-rolling-coverage' ),
			__( 'All Liveblogs', 'newspack-rolling-coverage' ),
			'edit_posts',
			self::MENU_SLUG,
			[ __CLASS__, 'render_page' ]
		);

		self::$page_hooks['connection'] = add_submenu_page(
			self::MENU_SLUG,
			__( 'Slack Connection', 'newspack-rolling-coverage' ),
			__( 'Slack Connection', 'newspack-rolling-coverage' ),
			'manage_options',
			self::CONNECTION_MENU_SLUG,
			[ __CLASS__, 'render_page' ]
		);

		self::$page_hooks['settings'] = add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'newspack-rolling-coverage' ),
			__( 'Settings', 'newspack-rolling-coverage' ),
			self::get_settings_capability(),
			self::SETTINGS_MENU_SLUG,
			[ __CLASS__, 'render_page' ]
		);
	}

	/**
	 * Capability for the Settings page: the one for the General tab
	 * (`edit_others_posts`) when the user has it, else the one for the Slack
	 * and AI tabs (`manage_options`), so anyone who can open a tab sees the
	 * page.
	 *
	 * @return string Capability name.
	 */
	public static function get_settings_capability(): string {
		return Status_Labels::can_manage() ? 'edit_others_posts' : 'manage_options';
	}

	/**
	 * URL of the Settings page, on the given tab.
	 *
	 * @param string $tab Tab name: `general`, `slack` or `ai`.
	 * @return string
	 */
	public static function get_settings_url( string $tab = 'general' ): string {
		return admin_url( 'admin.php?page=' . self::SETTINGS_MENU_SLUG ) . '#/settings/' . $tab;
	}

	/**
	 * Where to send a request for the old AI page, or null to leave the
	 * request alone.
	 *
	 * @param array $query Request query args.
	 * @return string|null
	 */
	public static function get_legacy_ai_redirect( array $query ): ?string {
		if ( ! isset( $query['page'] ) || self::LEGACY_AI_MENU_SLUG !== $query['page'] ) {
			return null;
		}

		return self::get_settings_url( 'ai' );
	}

	/**
	 * The named query parameters of the current request, unslashed and
	 * sanitized as text. Parameters that are missing or not a single value
	 * are left out.
	 *
	 * The admin redirects only compare these values or cast them to IDs, and
	 * change nothing, so no nonce is needed.
	 *
	 * @param string[] $names Parameter names.
	 * @return array<string, string>
	 */
	private static function get_query_params( array $names ): array {
		$params = [];

		foreach ( $names as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; see above.
			if ( isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; see above.
				$params[ $name ] = sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) );
			}
		}

		return $params;
	}

	/**
	 * Send the old AI page to the Settings page's AI tab, so existing links
	 * and bookmarks keep working.
	 */
	public static function redirect_legacy_ai_page(): void {
		$target = self::get_legacy_ai_redirect( self::get_query_params( [ 'page' ] ) );

		if ( $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Place the menu directly below Newsletters when it is present.
	 *
	 * @param string[] $menu_order Ordered top-level menu slugs.
	 * @return string[]
	 */
	public static function menu_order( $menu_order ): array {
		$anchor = array_search( self::MENU_ANCHOR, $menu_order, true );
		$own    = array_search( self::MENU_SLUG, $menu_order, true );
		if ( false === $anchor || false === $own ) {
			return $menu_order;
		}
		array_splice( $menu_order, $own, 1 );
		$anchor = array_search( self::MENU_ANCHOR, $menu_order, true );
		array_splice( $menu_order, $anchor + 1, 0, self::MENU_SLUG );
		return $menu_order;
	}

	/**
	 * Record the admin title's suffix, which follows the screen title.
	 *
	 * @param string $admin_title Full admin title.
	 * @param string $title       Screen title.
	 * @return string Unchanged admin title.
	 */
	public static function capture_admin_title_suffix( $admin_title, $title ) {
		$screen_title = wp_strip_all_tags( (string) $title );
		if ( '' !== $screen_title && str_starts_with( (string) $admin_title, $screen_title ) ) {
			self::$admin_title_suffix = html_entity_decode( substr( $admin_title, strlen( $screen_title ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
		}
		return $admin_title;
	}

	/**
	 * Flag the plugin's admin screens, and whether they run alongside
	 * newspack-plugin, which brings the Newspack branding with it.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public static function add_body_class( string $classes ): string {
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->id, self::$page_hooks, true ) ) {
			$classes .= ' ' . self::SCREEN_BODY_CLASS;
			if ( class_exists( '\Newspack\Newspack' ) ) {
				$classes .= ' ' . self::SCREEN_BODY_CLASS . '--bundled';
			}
		}
		return $classes;
	}

	/**
	 * Mark our admin page as a block editor screen.
	 *
	 * @param bool $is_block_editor Whether the current screen is a block editor.
	 * @return bool
	 */
	public static function filter_should_load_block_editor_scripts( $is_block_editor ) {
		$screen = get_current_screen();

		if ( $screen && isset( self::$page_hooks['coverages'] ) && self::$page_hooks['coverages'] === $screen->id ) {
			return true;
		}

		return $is_block_editor;
	}

	/**
	 * URL of the coverages screen, on a coverage's entries when given one.
	 *
	 * @param int      $coverage_id Coverage term ID, or 0 for All Liveblogs.
	 * @param string[] $args        Query args for the page, before the route.
	 * @return string
	 */
	public static function get_coverages_url( int $coverage_id = 0, array $args = [] ): string {
		$url = add_query_arg( $args, admin_url( 'admin.php?page=' . self::MENU_SLUG ) );

		return $url . '#/coverages' . ( $coverage_id > 0 ? '/' . $coverage_id : '' );
	}

	/**
	 * URL of the screen to return to from an entry: its first coverage's
	 * entries, or All Liveblogs when it has none.
	 *
	 * @param int      $post_id Entry ID.
	 * @param string[] $args    Query args for the page, before the route.
	 * @return string
	 */
	public static function get_entry_return_url( int $post_id, array $args = [] ): string {
		$term_ids = wp_get_post_terms( $post_id, Taxonomy::TAXONOMY_SLUG, [ 'fields' => 'ids' ] );

		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return self::get_coverages_url( 0, $args );
		}

		return self::get_coverages_url( (int) $term_ids[0], $args );
	}

	/**
	 * Where to send a request for the entries list that core hides, or null
	 * to leave the request alone.
	 *
	 * The editor links back to that list, and sends the user there after
	 * trashing an entry, with the trashed ID in `ids`. Requests that carry an
	 * `action` are list actions and are left alone.
	 *
	 * @param array $query Request query args.
	 * @return string|null
	 */
	public static function get_entry_list_redirect( array $query ): ?string {
		if ( ! isset( $query['post_type'] ) || Post_Type::CPT_SLUG !== $query['post_type'] ) {
			return null;
		}

		foreach ( [ 'action', 'action2' ] as $key ) {
			if ( isset( $query[ $key ] ) && '' !== $query[ $key ] && '-1' !== $query[ $key ] ) {
				return null;
			}
		}

		$ids  = isset( $query['ids'] ) && is_string( $query['ids'] ) ? absint( strtok( $query['ids'], ',' ) ) : 0;
		$args = ! empty( $query['trashed'] ) ? [ 'rolling_coverage_trashed' => '1' ] : [];

		return $ids > 0 ? self::get_entry_return_url( $ids, $args ) : self::get_coverages_url( 0, $args );
	}

	/**
	 * Send the entries list that core hides to the coverages screen.
	 */
	public static function redirect_entry_list(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			return;
		}

		$target = self::get_entry_list_redirect( self::get_query_params( [ 'post_type', 'action', 'action2', 'ids', 'trashed' ] ) );

		if ( $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Preload the REST responses the block editor waits on before Quick Edit
	 * can show it, as the post editor's screen does in
	 * `wp-admin/edit-form-blocks.php`. Without them `EditorProvider` asks for
	 * the post type, the active theme and the site's settings in chained
	 * requests after the entry has loaded, each of which boots WordPress again.
	 */
	private static function preload_editor_data(): void {
		$active_theme     = get_stylesheet();
		$global_styles_id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$global_styles    = current_user_can( 'edit_theme_options' ) ? 'edit' : 'view';

		$preload_paths = [
			'/wp/v2/types?context=view',
			sprintf( '/wp/v2/types/%s?context=edit', Post_Type::CPT_SLUG ),
			[ rest_get_route_for_post_type_items( 'attachment' ), 'OPTIONS' ],
			[ rest_get_route_for_post_type_items( 'page' ), 'OPTIONS' ],
			'/wp/v2/settings',
			[ '/wp/v2/settings', 'OPTIONS' ],
			'/wp/v2/global-styles/themes/' . $active_theme . '?context=view',
			'/wp/v2/themes?context=edit&status=active',
			[ '/wp/v2/global-styles/' . $global_styles_id, 'OPTIONS' ],
			'/wp/v2/global-styles/' . $global_styles_id . '?context=' . $global_styles,
			'/wp/v2/block-patterns/categories',
			'/wp/v2/taxonomies?context=edit',
			// Must match core-data's request for the site's base data, field order included.
			'/?_fields=' . implode(
				',',
				[
					'description',
					'gmt_offset',
					'home',
					'image_max_bit_depth',
					'image_sizes',
					'image_size_threshold',
					'image_strip_meta',
					'name',
					'site_icon',
					'site_icon_url',
					'site_logo',
					'timezone_string',
					'url',
					'page_for_posts',
					'page_on_front',
					'show_on_front',
				]
			),
		];

		block_editor_rest_api_preload( $preload_paths, new \WP_Block_Editor_Context() );
	}

	/**
	 * Load Co-Authors Plus's Authors panel for Quick Edit. Co-Authors Plus
	 * only loads it on the edit screens of the post types it supports, and
	 * an admin page isn't one.
	 */
	private static function enqueue_coauthors_panel(): void {
		$coauthors_plus = Post_Type::coauthors_plus();

		if ( ! $coauthors_plus || ! defined( 'COAUTHORS_PLUS_FILE' ) || ! $coauthors_plus->current_user_can_set_authors( Post_Type::CPT_SLUG ) ) {
			return;
		}

		$asset_file = dirname( COAUTHORS_PLUS_FILE ) . '/build/index.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'coauthors-sidebar-js',
			plugins_url( 'build/index.js', COAUTHORS_PLUS_FILE ),
			array_merge( $asset['dependencies'] ?? [], [ 'wp-editor' ] ),
			$asset['version'] ?? false,
			true
		);

		wp_set_script_translations(
			'coauthors-sidebar-js',
			'co-authors-plus',
			dirname( COAUTHORS_PLUS_FILE ) . '/languages'
		);

		wp_enqueue_style(
			'coauthors-sidebar-css',
			plugins_url( 'build/style-index.css', COAUTHORS_PLUS_FILE ),
			[],
			$asset['version'] ?? false
		);
	}

	/**
	 * Load the breakout editor script when the post being edited is a
	 * breakout post (it links back to the entry it was broken out from), for
	 * its Rolling Coverage panel. The panel's placeholder is the label every
	 * other card shows (Breakout_Label::get()).
	 */
	public static function enqueue_breakout_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();

		if ( ! $screen || 'post' !== $screen->post_type || ! $post instanceof \WP_Post || 'post' !== $post->post_type ) {
			return;
		}

		if ( ! (int) get_post_meta( $post->ID, Breakout::BREAKOUT_SOURCE_ENTRY_META, true ) ) {
			return;
		}

		$asset_file = NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'dist/breakout-editor.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'newspack-rolling-coverage-breakout-editor',
			NEWSPACK_ROLLING_COVERAGE_URL . 'dist/breakout-editor.js',
			$asset['dependencies'] ?? [],
			$asset['version'],
			[ 'in_footer' => true ]
		);

		wp_add_inline_script(
			'newspack-rolling-coverage-breakout-editor',
			'window.newspackRollingCoverageBreakoutEditor = ' . wp_json_encode(
				[
					'metaKey'   => Breakout_Label::POST_META_KEY,
					'siteLabel' => Breakout_Label::get(),
					'maxLength' => Breakout_Label::MAX_LENGTH,
				]
			) . ';',
			'before'
		);

		wp_set_script_translations(
			'newspack-rolling-coverage-breakout-editor',
			'newspack-rolling-coverage',
			NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'languages'
		);
	}

	/**
	 * Load the entry editor script on the entry edit screen.
	 */
	public static function enqueue_entry_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || Post_Type::CPT_SLUG !== $screen->post_type ) {
			return;
		}

		$asset_file = NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'dist/entry-editor.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'newspack-rolling-coverage-entry-editor',
			NEWSPACK_ROLLING_COVERAGE_URL . 'dist/entry-editor.js',
			$asset['dependencies'] ?? [],
			$asset['version'],
			[ 'in_footer' => true ]
		);

		wp_add_inline_script(
			'newspack-rolling-coverage-entry-editor',
			'window.newspackRollingCoverageEntryEditor = ' . wp_json_encode(
				[
					'coveragesUrl'      => self::get_coverages_url(),
					'coverageRestBase'  => Taxonomy::REST_BASE,
					'pushNotifications' => Push_Notifications::is_onesignal_configured(),
				]
			) . ';',
			'before'
		);

		wp_set_script_translations(
			'newspack-rolling-coverage-entry-editor',
			'newspack-rolling-coverage',
			NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'languages'
		);
	}

	/**
	 * Render the admin page container.
	 */
	public static function render_page(): void {
		printf(
			'<div id="%s"></div>',
			esc_attr( 'newspack-rolling-coverage-root' )
		);
	}

	/**
	 * Enqueue admin scripts and styles.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, self::$page_hooks, true ) ) {
			return;
		}

		$asset_file = NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'dist/admin.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'newspack-rolling-coverage-admin',
			NEWSPACK_ROLLING_COVERAGE_URL . 'dist/admin.js',
			$asset['dependencies'] ?? [],
			$asset['version'],
			[ 'in_footer' => true ]
		);

		wp_set_script_translations(
			'newspack-rolling-coverage-admin',
			'newspack-rolling-coverage',
			NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'languages'
		);

		wp_enqueue_style(
			'newspack-rolling-coverage-admin',
			NEWSPACK_ROLLING_COVERAGE_URL . 'dist/admin.css',
			[ 'wp-components' ],
			$asset['version']
		);
		wp_style_add_data( 'newspack-rolling-coverage-admin', 'rtl', 'replace' );

		wp_enqueue_script( 'wp-edit-post' );
		wp_enqueue_style( 'wp-edit-post' );

		// Load editor scripts for all registered blocks for third-party blocks.
		wp_enqueue_registered_block_scripts_and_styles();

		// Bootstrap server-side block definitions into the JS block store.
		wp_add_inline_script(
			'wp-blocks',
			'wp.blocks.unstable__bootstrapServerSideBlockDefinitions('
			. wp_json_encode( get_block_editor_server_block_settings() )
			. ');'
		);

		// Prevent newspack-plugin's editor UI scripts from loading in our
		// custom EditorProvider context, where they cause a forwardRef crash.
		remove_action(
			'enqueue_block_editor_assets',
			[ 'Newspack\Blocks', 'enqueue_block_editor_assets' ]
		);

		do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		// Re-add newspack-plugin's editor UI scripts.
		add_action(
			'enqueue_block_editor_assets',
			[ 'Newspack\Blocks', 'enqueue_block_editor_assets' ]
		);

		if ( isset( self::$page_hooks['coverages'] ) && self::$page_hooks['coverages'] === $hook_suffix ) {
			self::enqueue_coauthors_panel();
			self::preload_editor_data();
		}

		// Media library for Image/Gallery blocks.
		wp_enqueue_media();

		// Classic editor (TinyMCE) for the Freeform/Classic block.
		wp_enqueue_editor();
		wp_tinymce_inline_scripts();

		wp_localize_script(
			'newspack-rolling-coverage-admin',
			'newspackRollingCoverageAdmin',
			self::get_script_data( $hook_suffix )
		);
	}

	/**
	 * Where the current user gets the WordPress AI plugin: the plugin
	 * installer when they can install plugins, the Plugins screen when they
	 * can only activate them, or '' when they can do neither.
	 *
	 * @return string Admin URL, or ''.
	 */
	private static function get_ai_plugin_url(): string {
		if ( current_user_can( 'install_plugins' ) ) {
			return self_admin_url( 'plugin-install.php?tab=search&type=term&s=' . rawurlencode( 'WordPress AI' ) );
		}

		return current_user_can( 'activate_plugins' ) ? admin_url( 'plugins.php' ) : '';
	}

	/**
	 * Get localized script data.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return array<string, mixed> Script data array.
	 */
	private static function get_script_data( string $hook_suffix = '' ): array {
		$route = array_search( $hook_suffix, self::$page_hooks, true );
		$page  = $route ? '/' . $route : '/coverages';

		$block_editor_settings = get_block_editor_settings(
			array( 'supportsLayout' => wp_theme_has_theme_json() ),
			new \WP_Block_Editor_Context()
		);

		return array(
			'page'                   => $page,
			'adminTitleSuffix'       => self::$admin_title_suffix,
			'supportsHandoff'        => class_exists( '\Newspack\Handoff_Banner' ),
			'usesSummaryFields'      => function_exists( 'wp_register_entity_fields' ),
			'hasCoauthorsPlus'       => (bool) Post_Type::coauthors_plus(),
			'restBase'               => array(
				'entries' => Post_Type::REST_BASE,
				'slack'   => Slack::REST_NAMESPACE,
			),
			'restBaseUrls'           => array(
				'coverages'       => esc_url_raw( rest_url( 'wp/v2/' . Taxonomy::REST_BASE ) ),
				'slack'           => esc_url_raw( rest_url( Slack::REST_NAMESPACE . '/' ) ),
				'breakout'        => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/entries' ) ),
				'entriesView'     => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages' ) ),
				'aiSettings'      => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . AI_Settings::REST_ROUTE ) ),
				'statusLabels'    => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . Status_Labels::REST_ROUTE ) ),
				'latestLabel'     => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . Latest_Label::REST_ROUTE ) ),
				'readerAnalytics' => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . Reader_Analytics::REST_ROUTE ) ),
				'breakoutLabel'   => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . Breakout_Label::REST_ROUTE ) ),
				'entryName'       => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . Entry_Name::REST_ROUTE ) ),
				'restNamespace'   => esc_url_raw( rest_url( NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/' ) ),
				'posts'           => esc_url_raw( rest_url( 'wp/v2/posts' ) ),
			),
			'nonce'                  => wp_create_nonce( 'wp_rest' ),
			'capabilities'           => array(
				'canEditPosts'        => current_user_can( 'edit_posts' ),
				'canEditEntries'      => current_user_can( Post_Type::EDIT_ENTRIES_CAP ),
				'canChangeAuthors'    => Post_Type::can_change_authors(),
				'canAssignCategories' => Post_Type::can_assign_terms( 'category' ),
				'canCreateCategories' => Post_Type::can_create_terms( 'category' ),
				'canAssignTags'       => Post_Type::can_assign_terms( 'post_tag' ),
				'canCreateTags'       => Post_Type::can_create_terms( 'post_tag' ),
				'canManageTerms'      => current_user_can( 'manage_categories' ),
				'canManageOptions'    => current_user_can( 'manage_options' ),
				'canManageSettings'   => Status_Labels::can_manage(),
			),
			'adminUrls'              => array(
				'coverages'          => admin_url( 'admin.php?page=' . self::MENU_SLUG ),
				'settings'           => admin_url( 'admin.php?page=' . self::SETTINGS_MENU_SLUG ),
				'slackConnection'    => admin_url( 'admin.php?page=' . self::CONNECTION_MENU_SLUG ),
				'editEntry'          => admin_url( 'post.php?action=edit' ),
				'editTerm'           => admin_url( 'term.php?taxonomy=' . Taxonomy::TAXONOMY_SLUG ),
				'editUser'           => admin_url( 'user-edit.php' ),
				'connectorApprovals' => AI_Service::get_connector_approvals_url(),
				'aiSettings'         => AI_Service::get_settings_url(),
				'aiPlugin'           => self::get_ai_plugin_url(),
			),
			'postType'               => Post_Type::CPT_SLUG,
			'taxonomy'               => Taxonomy::TAXONOMY_SLUG,
			'taxMeta'                => array(
				'statusKey'       => Taxonomy::STATUS_META_KEY,
				'lastModifiedKey' => Rolling_Coverage_Block::LAST_MODIFIED_META_KEY,
				'canonicalUrlKey' => Taxonomy::CANONICAL_URL_META_KEY,
				'adsDisabledKey'  => Taxonomy::ADS_DISABLED_META_KEY,
			),
			'slack'                  => array(
				'isConfigured' => Slack_Config::is_configured(),
			),
			'pushNotifications'      => array(
				'isConfigured' => Push_Notifications::is_onesignal_configured(),
			),
			'availableAdapters'      => array(
				'slack' => __( 'Slack', 'newspack-rolling-coverage' ),
			),
			'blockEditorSettings'    => $block_editor_settings,
			'aiSettings'             => AI_Settings::can_manage_settings() ? AI_Settings::get_all() : null,
			'aiDefaultSettings'      => AI_Settings::get_defaults(),
			'aiAvailable'            => AI_Service::is_available(),
			'aiNeedsApproval'        => AI_Service::needs_connector_approval(),
			'aiPluginActive'         => AI_Service::is_ai_plugin_active(),
			'aiMaxPromptLength'      => AI_Service::MAX_PROMPT_LENGTH,
			'statusLabels'           => Status_Labels::get_all(),
			'statusLabelDefaults'    => Status_Labels::get_defaults(),
			'statusLabelMaxLength'   => Status_Labels::MAX_LENGTH,
			'latestLabelDefault'     => Latest_Label::get_default(),
			'latestLabelMaxLength'   => Latest_Label::MAX_LENGTH,
			'breakoutLabelDefault'   => Breakout_Label::get_default(),
			'breakoutLabelMaxLength' => Breakout_Label::MAX_LENGTH,
			'entryNameDefaults'      => Entry_Name::get_defaults(),
			'entryNameMaxLength'     => Entry_Name::MAX_LENGTH,
		);
	}
}
