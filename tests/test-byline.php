<?php
/**
 * Tests for the byline the Byline layout shows.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Layout;
use Newspack_Rolling_Coverage\Layout_Templates;
use Newspack_Rolling_Coverage\Post_Type;
use Newspack_Rolling_Coverage\Rolling_Coverage_Block;
use Newspack_Rolling_Coverage\Slack_Config;
use Newspack_Rolling_Coverage\Summary;

if ( ! function_exists( 'get_coauthors' ) ) {
	define( 'NEWSPACK_ROLLING_COVERAGE_TESTS_COAUTHORS_STUB', true );
	require_once __DIR__ . '/mocks/co-authors-plus.php';
}

/**
 * Entries show their author's avatar and name, except while the Slack bot
 * is the author, whatever the site's Avatar Display says.
 */
class Test_Byline extends Rolling_Coverage_TestCase {

	const BYLINE_MARKUP = '<!-- wp:avatar /--><!-- wp:post-author-name /-->';

	const ROW_MARKUP = '<!-- wp:columns {"isStackedOnMobile":false} --><div class="wp-block-columns"><!-- wp:column {"width":"40px"} --><div class="wp-block-column"><!-- wp:avatar {"size":40} /--></div><!-- /wp:column --><!-- wp:column --><div class="wp-block-column"><!-- wp:post-author-name /--><!-- wp:post-date /--></div><!-- /wp:column --></div><!-- /wp:columns -->';

	/**
	 * The attributes each stand-in Newspack author block rendered with, by block name.
	 *
	 * @var array<string, array[]>
	 */
	private static $author_block_attributes = [];

	/**
	 * The stand-in Newspack author blocks this test registered.
	 *
	 * @var string[]
	 */
	private $registered_author_blocks = [];

	/**
	 * Unregister the stand-in Newspack author blocks and forget the test's co-authors.
	 */
	public function tear_down() {
		foreach ( $this->registered_author_blocks as $name ) {
			unregister_block_type( $name );
		}

		$this->registered_author_blocks = [];
		self::$author_block_attributes  = [];
		self::set_newspack_byline_update( [ '\\Newspack\\Blocks', 'enqueue_frontend_style' ] );
		unset( $GLOBALS['newspack_rolling_coverage_test_coauthors'] );

		parent::tear_down();
	}

	/**
	 * Register stand-ins for newspack-plugin's author blocks, with the
	 * attributes and supports their block.json files declare, and load the
	 * helper newspack-plugin's Byline update added. Like the real blocks,
	 * they credit the post's Co-Authors Plus authors, or its author when it
	 * has none, and record the attributes they render with.
	 *
	 * @param string[] $names Block names to register.
	 */
	private function register_newspack_author_blocks( array $names = [ 'newspack/byline', 'newspack/avatar' ] ): void {
		$attributes = [
			'newspack/byline' => [
				'prefix'              => [
					'type'    => 'string',
					'default' => 'By',
				],
				'linkToAuthorArchive' => [
					'type'    => 'boolean',
					'default' => true,
				],
			],
			'newspack/avatar' => [
				'size'                => [
					'type'    => 'number',
					'default' => 48,
				],
				'linkToAuthorArchive' => [
					'type'    => 'boolean',
					'default' => false,
				],
			],
		];

		$supports = [
			'newspack/byline' => [
				'html'                 => false,
				'color'                => [
					'text'       => true,
					'background' => true,
					'link'       => true,
				],
				'spacing'              => [
					'margin'  => true,
					'padding' => true,
				],
				'typography'           => [
					'fontSize'                     => true,
					'lineHeight'                   => true,
					'textAlign'                    => true,
					'__experimentalFontFamily'     => true,
					'__experimentalFontWeight'     => true,
					'__experimentalFontStyle'      => true,
					'__experimentalTextTransform'  => true,
					'__experimentalTextDecoration' => true,
					'__experimentalLetterSpacing'  => true,
				],
				'__experimentalBorder' => [
					'radius' => true,
					'width'  => true,
					'color'  => true,
					'style'  => true,
				],
			],
			'newspack/avatar' => [
				'html'                 => false,
				'align'                => true,
				'alignWide'            => false,
				'spacing'              => [
					'margin'  => true,
					'padding' => true,
				],
				'__experimentalBorder' => [
					'__experimentalSkipSerialization' => true,
					'radius'                          => true,
					'width'                           => true,
					'color'                           => true,
					'style'                           => true,
				],
				'color'                => [
					'text'       => false,
					'background' => false,
				],
				'filter'               => [ 'duotone' => true ],
			],
		];

		require_once __DIR__ . '/mocks/class-blocks.php';

		foreach ( $names as $name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				$this->markTestSkipped( "$name is already registered." );
			}

			register_block_type(
				$name,
				[
					'attributes'      => $attributes[ $name ],
					'supports'        => $supports[ $name ],
					'uses_context'    => [ 'postId', 'postType' ],
					'render_callback' => static function ( $block_attributes, $content, $block ) use ( $name ) {
						self::$author_block_attributes[ $name ][] = $block_attributes;

						$post_id = (int) ( $block->context['postId'] ?? 0 );
						$authors = get_coauthors( $post_id );
						$authors = $authors ? $authors : [ get_userdata( (int) get_post_field( 'post_author', $post_id ) ) ];
						$names   = array_map( static fn( $author ) => esc_html( $author->display_name ), $authors );

						if ( 'newspack/avatar' === $name ) {
							return '<div class="wp-block-newspack-avatar">' . implode( '', array_map( static fn( $author_name ) => '<img alt="' . $author_name . '" />', $names ) ) . '</div>';
						}

						return '<div class="wp-block-newspack-byline">' . implode( ' and ', $names ) . '</div>';
					},
				]
			);
			$this->registered_author_blocks[] = $name;
		}
	}

	/**
	 * Give a post Co-Authors Plus authors.
	 *
	 * @param int      $post_id Post ID.
	 * @param object[] $authors Co-authors.
	 */
	private function set_coauthors( int $post_id, array $authors ): void {
		if ( ! defined( 'NEWSPACK_ROLLING_COVERAGE_TESTS_COAUTHORS_STUB' ) ) {
			$this->markTestSkipped( 'This test uses a Co-Authors Plus test double.' );
		}

		$GLOBALS['newspack_rolling_coverage_test_coauthors'][ $post_id ] = $authors;
	}

	/**
	 * Point the check for newspack-plugin's Byline update at another helper,
	 * as a site with or without that update has.
	 *
	 * @param callable|array $helper The helper whose presence marks the update.
	 */
	private static function set_newspack_byline_update( $helper ): void {
		$property = new ReflectionProperty( Rolling_Coverage_Block::class, 'newspack_byline_update' );
		$property->setAccessible( true );
		$property->setValue( null, $helper );
	}

	/**
	 * A Co-Authors Plus guest author.
	 *
	 * @param string $name Display name.
	 * @return object
	 */
	private static function guest_author( string $name ): object {
		return (object) [
			'ID'           => 123,
			'type'         => 'guest-author',
			'display_name' => $name,
		];
	}

	/**
	 * Render a coverage's entries through a built-in layout, as a block
	 * without a layout of its own renders the default one.
	 *
	 * @param int           $coverage_id Coverage term ID.
	 * @param string        $slug        Built-in layout slug.
	 * @param callable|null $edit        Takes the layout's blocks and gives
	 *                                   them back changed, before rendering.
	 * @return string Rendered feed.
	 */
	private static function render_built_in( int $coverage_id, string $slug = 'byline', ?callable $edit = null ): string {
		$inner      = Layout_Templates::get_blocks( $slug );
		$inner      = $edit ? $edit( $inner ) : $inner;
		$attributes = [ 'coverageId' => $coverage_id ];
		$block      = new WP_Block(
			[
				'blockName'    => Rolling_Coverage_Block::BLOCK_NAME,
				'attrs'        => $attributes,
				'innerBlocks'  => $inner,
				'innerHTML'    => '',
				'innerContent' => array_fill( 0, count( $inner ), null ),
			]
		);

		return Rolling_Coverage_Block::render_block( $attributes, '', $block );
	}

	/**
	 * Render an entry by the given author through the given template markup.
	 *
	 * @param int    $author_id Author user ID.
	 * @param string $markup    Template markup.
	 * @return string Rendered entry.
	 */
	private static function render( int $author_id, string $markup ): string {
		$entry_id = self::create_entry( self::create_coverage(), [ 'post_author' => $author_id ] );

		return self::render_existing( $entry_id, $markup );
	}

	/**
	 * Render an existing entry through the given template markup.
	 *
	 * @param int    $entry_id Entry post ID.
	 * @param string $markup   Template markup.
	 * @return string Rendered entry.
	 */
	private static function render_existing( int $entry_id, string $markup ): string {
		return Rolling_Coverage_Block::render_entry( get_post( $entry_id ), parse_blocks( $markup ) );
	}

	/**
	 * How many columns a rendered row has.
	 *
	 * @param string $html Rendered HTML.
	 * @return int
	 */
	private static function count_columns( string $html ): int {
		return preg_match_all( '/class="wp-block-column[ "]/', $html );
	}

	/**
	 * The Slack bot's entries carry no byline.
	 */
	public function test_a_slack_bot_entry_shows_no_avatar_or_name() {
		$html = self::render( Slack_Config::get_or_create_bot_user_id(), self::BYLINE_MARKUP );

		$this->assertStringNotContainsString( 'wp-block-avatar', $html );
		$this->assertStringNotContainsString( 'wp-block-post-author-name', $html );
	}

	/**
	 * The rule follows the author, not the entry's origin.
	 */
	public function test_a_slack_entry_reassigned_to_a_reporter_shows_the_reporter() {
		$entry_id = self::create_entry( self::create_coverage(), [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );
		update_post_meta( $entry_id, Post_Type::META_ENTRY_SOURCE, 'slack' );
		update_post_meta( $entry_id, Post_Type::META_SLACK_TS, '1700000000.000100' );
		$author_id = self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] );

		wp_update_post(
			[
				'ID'          => $entry_id,
				'post_author' => $author_id,
			]
		);

		$html = self::render_existing( $entry_id, self::BYLINE_MARKUP );

		$this->assertStringContainsString( 'Jane Reporter', $html );
		$this->assertStringContainsString( 'wp-block-avatar', $html );
	}

	/**
	 * A disconnect clears the stored bot ID, but the bot's entries stay hidden.
	 */
	public function test_a_slack_bot_entry_stays_hidden_after_a_disconnect() {
		$bot_id = Slack_Config::get_or_create_bot_user_id();
		delete_option( Slack_Config::OPTION_BOT_USER_ID );

		$html = self::render( $bot_id, self::BYLINE_MARKUP );

		$this->assertStringNotContainsString( 'wp-block-avatar', $html );
		$this->assertStringNotContainsString( 'wp-block-post-author-name', $html );
		$this->assertFalse( get_option( Slack_Config::OPTION_BOT_USER_ID ), 'Reading must not store the ID again.' );
	}

	/**
	 * Hiding the bot's avatar leaves its column in place.
	 */
	public function test_a_slack_bot_entry_keeps_its_avatar_column() {
		$html = self::render( Slack_Config::get_or_create_bot_user_id(), self::ROW_MARKUP );

		$this->assertSame( 2, self::count_columns( $html ), 'The empty column keeps the text aligned with other entries.' );
	}

	/**
	 * With Avatar Display off, the feed still shows the avatar in its column.
	 */
	public function test_the_feed_shows_avatars_when_avatars_are_off() {
		update_option( 'show_avatars', 0 );
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );
		$attributes = [ 'coverageId' => $coverage_id ];
		$block      = new WP_Block( parse_blocks( '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( $attributes ) . ' -->' . self::ROW_MARKUP . '<!-- /wp:newspack-rolling-coverage/rolling-coverage -->' )[0] );

		$html = Rolling_Coverage_Block::render_block( $attributes, '', $block );

		$this->assertSame( 2, self::count_columns( $html ) );
		$this->assertStringContainsString( 'wp-block-avatar__image', $html );
		$this->assertStringContainsString( 'Jane Reporter', $html );
	}

	/**
	 * The rule only applies inside Rolling Coverage entries.
	 */
	public function test_bot_authored_posts_outside_a_feed_keep_their_byline() {
		$bot_id  = Slack_Config::get_or_create_bot_user_id();
		$post_id = self::factory()->post->create( [ 'post_author' => $bot_id ] );

		$block = new WP_Block(
			parse_blocks( '<!-- wp:post-author-name /-->' )[0],
			[
				'postId'   => $post_id,
				'postType' => 'post',
			]
		);

		$this->assertStringContainsString( 'wp-block-post-author-name', $block->render() );
	}

	/**
	 * The block's own size is written onto the image, over theme avatar sizing.
	 */
	public function test_an_entry_avatar_is_sized_from_the_block_setting() {
		$author_id = self::factory()->user->create();

		$html = self::render( $author_id, '<!-- wp:avatar {"size":40,"style":{"border":{"radius":"50%"}}} /-->' );

		$this->assertMatchesRegularExpression( '/<img [^>]*style="[^"]*border-radius:50%;[^"]*width:40px;height:40px;/', $html );
	}

	/**
	 * A missing or zero size falls back to core's default rather than collapsing the image.
	 *
	 * @dataProvider unset_size_provider
	 *
	 * @param string $markup Avatar block markup.
	 */
	public function test_an_entry_avatar_without_a_usable_size_gets_the_core_default( $markup ) {
		$html = self::render( self::factory()->user->create(), $markup );

		$this->assertStringContainsString( 'width:96px;height:96px;', $html );
	}

	/**
	 * Avatar markup with no usable size.
	 *
	 * @return array[]
	 */
	public function unset_size_provider() {
		return [
			'no size'   => [ '<!-- wp:avatar /-->' ],
			'zero size' => [ '<!-- wp:avatar {"size":0} /-->' ],
		];
	}

	/**
	 * An avatar with no image, such as initials from an avatar filter, is kept.
	 */
	public function test_an_entry_keeps_an_avatar_that_has_no_image() {
		add_filter( 'pre_get_avatar', fn() => '<span class="initials">JR</span>' );

		$html = self::render( self::factory()->user->create(), self::BYLINE_MARKUP );

		$this->assertStringContainsString( '<span class="initials">JR</span>', $html );
	}

	/**
	 * Outside an entry, avatars follow Avatar Display as core renders them.
	 */
	public function test_an_avatar_outside_a_feed_follows_avatar_display() {
		update_option( 'show_avatars', 0 );
		$post_id = self::factory()->post->create( [ 'post_author' => self::factory()->user->create() ] );

		$block = new WP_Block(
			parse_blocks( '<!-- wp:avatar {"size":40} /-->' )[0],
			[
				'postId'   => $post_id,
				'postType' => 'post',
			]
		);

		$this->assertStringNotContainsString( '<img', $block->render() );
	}

	/**
	 * With Avatar Display off, only the layout's avatar shows a picture: a
	 * block in the entry's own content that shows one still follows the
	 * setting.
	 *
	 * @dataProvider entry_content_avatar_provider
	 *
	 * @param string $content Entry content holding a block that shows an avatar.
	 */
	public function test_avatars_in_entry_content_follow_avatar_display( $content ) {
		update_option( 'show_avatars', 0 );
		$coverage_id = self::create_coverage();
		self::create_entry(
			$coverage_id,
			[
				'post_author'  => self::factory()->user->create(),
				'post_content' => $content,
			]
		);
		$attributes = [ 'coverageId' => $coverage_id ];
		$block      = new WP_Block( parse_blocks( '<!-- wp:newspack-rolling-coverage/rolling-coverage ' . wp_json_encode( $attributes ) . ' --><!-- wp:avatar {"size":40} /--><!-- wp:post-content /--><!-- /wp:newspack-rolling-coverage/rolling-coverage -->' )[0] );

		$html = Rolling_Coverage_Block::render_block( $attributes, '', $block );

		$this->assertSame( 1, substr_count( $html, '<img' ), 'Only the layout avatar should show.' );
		$this->assertStringContainsString( 'avatar-40', $html );
		$this->assertSame( 1, preg_match_all( '/class="wp-block-avatar[ "]/', $html ), 'No empty avatar wrapper should be left.' );
	}

	/**
	 * Entry content holding a block that shows the author's avatar.
	 *
	 * @return array[]
	 */
	public function entry_content_avatar_provider() {
		return [
			'post author'   => [ '<!-- wp:post-author {"showAvatar":true} /-->' ],
			'avatar'        => [ '<!-- wp:avatar {"size":96} /-->' ],
			'linked avatar' => [ '<!-- wp:avatar {"size":96,"isLink":true} /-->' ],
		];
	}

	/**
	 * The editor preview knows which entries the Slack bot wrote, so it hides
	 * their byline as the site does.
	 */
	public function test_the_editor_preview_flags_bot_authored_entries() {
		$coverage_id = self::create_coverage();
		$bot_entry   = self::create_entry( $coverage_id, [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );
		$reporter    = self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create() ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/' . NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' . $coverage_id . '/entries-preview' ) );
		$flags    = wp_list_pluck( $response->get_data(), 'isBotAuthored', 'id' );

		$this->assertTrue( $flags[ $bot_entry ], "The bot's entry should be flagged." );
		$this->assertFalse( $flags[ $reporter ], "A reporter's entry should not be." );
	}

	/**
	 * The editor loads authors together with their entries, so the preview
	 * says who wrote each one. Without it, authors would load one by one.
	 */
	public function test_the_editor_preview_names_each_entrys_author() {
		$coverage_id = self::create_coverage();
		$author_id   = self::factory()->user->create();
		$entry_id    = self::create_entry( $coverage_id, [ 'post_author' => $author_id ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/' . NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' . $coverage_id . '/entries-preview' ) );

		$this->assertSame( [ $entry_id => $author_id ], wp_list_pluck( $response->get_data(), 'author', 'id' ) );
	}

	/**
	 * A single guest co-author is an alternative attribution to the Slack bot.
	 */
	public function test_the_editor_preview_preserves_a_single_guest_byline() {
		if ( ! defined( 'NEWSPACK_ROLLING_COVERAGE_TESTS_COAUTHORS_STUB' ) ) {
			$this->markTestSkipped( 'This test uses a Co-Authors Plus test double.' );
		}

		$coverage_id = self::create_coverage();
		$bot_entry   = self::create_entry( $coverage_id, [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );
		$previous    = $GLOBALS['newspack_rolling_coverage_test_coauthors'] ?? null;
		$GLOBALS['newspack_rolling_coverage_test_coauthors'][ $bot_entry ] = [
			(object) [
				'ID'   => 123,
				'type' => 'guest-author',
			],
		];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/' . NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' . $coverage_id . '/entries-preview' ) );
			$entries  = array_column( $response->get_data(), null, 'id' );

			$this->assertTrue( $entries[ $bot_entry ]['isBotAuthored'] );
			$this->assertTrue( $entries[ $bot_entry ]['hasAlternativeByline'] );
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['newspack_rolling_coverage_test_coauthors'] );
			} else {
				$GLOBALS['newspack_rolling_coverage_test_coauthors'] = $previous;
			}
		}
	}

	/**
	 * Avatars outside an entry are left as core renders them.
	 */
	public function test_an_avatar_outside_a_feed_gets_no_inline_size() {
		$post_id = self::factory()->post->create( [ 'post_author' => self::factory()->user->create() ] );

		$block = new WP_Block(
			parse_blocks( '<!-- wp:avatar {"size":40} /-->' )[0],
			[
				'postId'   => $post_id,
				'postType' => 'post',
			]
		);

		$html = $block->render();

		$this->assertStringContainsString( 'wp-block-avatar', $html );
		$this->assertStringNotContainsString( 'width:40px', $html );
	}

	/**
	 * With newspack-plugin's author blocks registered, a built-in layout
	 * shows them in place of core's, with no prefix and names left as plain
	 * text, as core's blocks show them.
	 */
	public function test_a_built_in_layout_uses_the_newspack_author_blocks() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );

		$html = self::render_built_in( $coverage_id );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Jane Reporter</div>', $html );
		$this->assertStringContainsString( '<img alt="Jane Reporter" />', $html );
		$this->assertStringNotContainsString( 'wp-block-post-author-name', $html );
		$this->assertStringNotContainsString( 'wp-block-avatar', $html );

		$this->assertNotEmpty( self::$author_block_attributes['newspack/byline'] ?? [] );
		foreach ( self::$author_block_attributes['newspack/byline'] as $attributes ) {
			$this->assertSame( '', $attributes['prefix'] );
			$this->assertSame( Rolling_Coverage_Block::BYLINE_TEXT_COLOR, $attributes['style']['color']['text'] ?? null, 'Names keep the entry text color, as core showed them.' );
			$this->assertFalse( $attributes['linkToAuthorArchive'] );
			$this->assertArrayNotHasKey( 'isLink', $attributes );
			$this->assertArrayNotHasKey( 'linkTarget', $attributes );
		}

		$this->assertNotEmpty( self::$author_block_attributes['newspack/avatar'] ?? [] );
		foreach ( self::$author_block_attributes['newspack/avatar'] as $attributes ) {
			$this->assertFalse( $attributes['linkToAuthorArchive'] );
			$this->assertSame( '50%', $attributes['style']['border']['radius'] ?? null );
			$this->assertSame( Rolling_Coverage_Block::AVATAR_STYLE_CLASS, $attributes['className'] ?? null, 'Co-authors\' avatars stack.' );
			$this->assertArrayNotHasKey( Rolling_Coverage_Block::LAYOUT_AVATAR_ATTR, $attributes );
		}
	}

	/**
	 * A converted avatar takes Newspack's Overlapped style only when it has
	 * no block style of its own, and goes back to core without it.
	 */
	public function test_a_converted_avatar_takes_the_overlapped_style_unless_it_has_one() {
		$this->register_newspack_author_blocks();

		$avatars = Rolling_Coverage_Block::with_newspack_author_blocks( parse_blocks( '<!-- wp:avatar /--><!-- wp:avatar {"className":"my-avatar"} /--><!-- wp:avatar {"className":"my-avatar is-style-rounded"} /-->' ) );

		$this->assertSame( [ 'is-style-overlapped', 'my-avatar is-style-overlapped', 'my-avatar is-style-rounded' ], array_map( static fn( $avatar ) => $avatar['attrs']['className'] ?? null, $avatars ) );

		$core = Rolling_Coverage_Block::with_core_author_blocks( $avatars );

		$this->assertSame( [ 'core/avatar', 'core/avatar', 'core/avatar' ], array_column( $core, 'blockName' ) );
		$this->assertArrayNotHasKey( 'className', $core[0]['attrs'] );
		$this->assertSame( 'my-avatar', $core[1]['attrs']['className'] );
		$this->assertSame( 'my-avatar is-style-rounded', $core[2]['attrs']['className'] );
	}

	/**
	 * A layout the site made, shared or detached into one story, shows
	 * Newspack's author blocks in place of core's as a built-in layout does,
	 * and the template polls and load more render is stored that way too. An
	 * avatar set to a chosen user stays core's.
	 *
	 * @dataProvider own_layout_provider
	 *
	 * @param bool $is_shared Whether the layout is a shared layout pattern rather than the story's own.
	 */
	public function test_a_layout_the_site_made_uses_the_newspack_author_blocks( bool $is_shared ) {
		$this->register_newspack_author_blocks();
		$chosen_id   = self::factory()->user->create( [ 'display_name' => 'Chosen Person' ] );
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );
		$layout = '<!-- wp:group --><div class="wp-block-group"><!-- wp:avatar {"size":40,"fontSize":"small","style":{"border":{"radius":"50%"}}} /--><!-- wp:post-author-name {"isLink":false,"linkTarget":"_blank","fontSize":"small","style":{"typography":{"textAlign":"center"}}} /--><!-- wp:avatar {"userId":' . $chosen_id . ',"size":32} /--></div><!-- /wp:group -->';
		$name   = Rolling_Coverage_Block::BLOCK_NAME;
		$attrs  = [ 'coverageId' => $coverage_id ];

		if ( $is_shared ) {
			$attrs['layoutId'] = self::factory()->post->create(
				[
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:' . $name . ' -->' . $layout . '<!-- /wp:' . $name . ' -->',
				]
			);
			$markup            = '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' /-->';
		} else {
			$markup = '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' -->' . $layout . '<!-- /wp:' . $name . ' -->';
		}

		$parsed = Layout::inject_layout( parse_blocks( $markup )[0] );
		$html   = Rolling_Coverage_Block::render_block( $attrs, '', new WP_Block( $parsed ) );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Jane Reporter</div>', $html );
		$this->assertStringContainsString( '<img alt="Jane Reporter" />', $html );
		$this->assertStringNotContainsString( 'wp-block-post-author-name', $html );
		$this->assertSame( 1, preg_match_all( '/class="wp-block-avatar[ "]/', $html ), 'Only the avatar set to a chosen user should stay core\'s.' );
		$this->assertStringContainsString( 'Chosen Person', $html );

		$this->assertCount( 1, self::$author_block_attributes['newspack/byline'] ?? [] );
		$byline = self::$author_block_attributes['newspack/byline'][0];
		$this->assertSame( '', $byline['prefix'] );
		$this->assertFalse( $byline['linkToAuthorArchive'] );
		$this->assertSame( 'small', $byline['fontSize'] ?? null );
		$this->assertArrayNotHasKey( 'isLink', $byline );
		$this->assertArrayNotHasKey( 'linkTarget', $byline );
		$this->assertSame( 'center', $byline['style']['typography']['textAlign'] ?? null );

		$this->assertCount( 1, self::$author_block_attributes['newspack/avatar'] ?? [] );
		$avatar = self::$author_block_attributes['newspack/avatar'][0];
		$this->assertFalse( $avatar['linkToAuthorArchive'] );
		$this->assertSame( 40, $avatar['size'] );
		$this->assertSame( '50%', $avatar['style']['border']['radius'] ?? null );
		$this->assertArrayNotHasKey( 'fontSize', $avatar );

		$hashes = get_term_meta( $coverage_id, 'rolling_coverage_template_hashes', true );
		$stored = wp_json_encode( get_option( Rolling_Coverage_Block::TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . end( $hashes ) )['template'] );
		$this->assertStringContainsString( '"blockName":"newspack\/byline"', $stored );
		$this->assertStringNotContainsString( '"blockName":"core\/post-author-name"', $stored );
	}

	/**
	 * Where a layout the site made lives.
	 *
	 * @return array[]
	 */
	public function own_layout_provider() {
		return [
			'shared layout pattern' => [ true ],
			'detached layout'       => [ false ],
		];
	}

	/**
	 * A name's text alignment saved before WordPress 7.1, as a `textAlign`
	 * attribute, moves into its style, where the editor moves it and the
	 * Newspack Byline reads it.
	 */
	public function test_a_legacy_text_alignment_moves_into_the_byline_style() {
		$this->register_newspack_author_blocks();

		$byline = Rolling_Coverage_Block::with_newspack_author_blocks( parse_blocks( '<!-- wp:post-author-name {"textAlign":"right"} /-->' ) )[0];

		$this->assertSame( 'newspack/byline', $byline['blockName'] );
		$this->assertSame( 'right', $byline['attrs']['style']['typography']['textAlign'] ?? null );
		$this->assertArrayNotHasKey( 'textAlign', $byline['attrs'] );
	}

	/**
	 * A newspack-plugin without the Byline update prints "By" for an empty
	 * prefix, so layouts keep core's author blocks there even though it
	 * registers Newspack's, and the editor is told the same.
	 */
	public function test_layouts_keep_core_author_blocks_without_the_newspack_byline_update() {
		$this->register_newspack_author_blocks();
		self::set_newspack_byline_update( [ '\\Newspack\\Blocks', 'a_helper_this_version_lacks' ] );
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );

		$html = self::render_built_in( $coverage_id );

		$this->assertFalse( Rolling_Coverage_Block::uses_newspack_author_blocks() );
		$this->assertStringContainsString( 'wp-block-post-author-name', $html );
		$this->assertStringContainsString( 'Jane Reporter', $html );
		$this->assertStringNotContainsString( 'wp-block-newspack-byline', $html );
		$this->assertStringNotContainsString( 'wp-block-newspack-avatar', $html );
	}

	/**
	 * A newspack-plugin that registers the blocks without the Byline update
	 * changes nothing in either direction: a publisher's own Newspack Byline
	 * keeps its prefix, and core's author name stays core's.
	 */
	public function test_layouts_change_no_author_blocks_where_newspack_is_registered_without_the_byline_update() {
		$this->register_newspack_author_blocks();
		self::set_newspack_byline_update( [ '\\Newspack\\Blocks', 'a_helper_this_version_lacks' ] );
		$blocks = parse_blocks( '<!-- wp:newspack/byline {"prefix":"By"} /--><!-- wp:post-author-name /--><!-- wp:newspack/avatar /--><!-- wp:avatar /-->' );

		$result = Rolling_Coverage_Block::with_site_author_blocks( $blocks );

		$this->assertSame( $blocks, $result );
		$this->assertSame( [ 'newspack/byline', 'core/post-author-name', 'newspack/avatar', 'core/avatar' ], array_column( $result, 'blockName' ) );
	}

	/**
	 * Without newspack-plugin's blocks, a layout's Newspack author blocks go
	 * back to core's.
	 */
	public function test_layouts_swap_newspack_author_blocks_back_to_core_where_they_are_not_registered() {
		$result = Rolling_Coverage_Block::with_site_author_blocks( parse_blocks( '<!-- wp:newspack/byline {"prefix":""} /--><!-- wp:newspack/avatar /-->' ) );

		$this->assertSame( [ 'core/post-author-name', 'core/avatar' ], array_column( $result, 'blockName' ) );
	}

	/**
	 * A layout saved with Newspack's author blocks keeps showing names and
	 * avatars once newspack-plugin is gone, through core's blocks: the byline
	 * links as Newspack's did unless set not to, and the avatar keeps
	 * Newspack's default size.
	 */
	public function test_a_layout_saved_with_newspack_author_blocks_shows_core_ones_without_newspack() {
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );
		$name   = Rolling_Coverage_Block::BLOCK_NAME;
		$attrs  = [ 'coverageId' => $coverage_id ];
		$layout = '<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack/avatar {"style":{"border":{"radius":"50%"}}} /--><!-- wp:newspack/byline {"prefix":"","fontSize":"small","style":{"color":{"text":"currentColor"}}} /--></div><!-- /wp:group -->';
		$markup = '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' -->' . $layout . '<!-- /wp:' . $name . ' -->';

		$html = Rolling_Coverage_Block::render_block( $attrs, '', new WP_Block( parse_blocks( $markup )[0] ) );

		$this->assertMatchesRegularExpression( '#<div class="[^"]*wp-block-post-author-name[^"]*"><a [^>]*class="wp-block-post-author-name__link">Jane Reporter</a></div>#', $html );
		$this->assertStringContainsString( 'has-small-font-size', $html );
		$this->assertMatchesRegularExpression( '/<img [^>]*style="[^"]*width:48px;height:48px;/', $html );
		$this->assertStringNotContainsString( 'newspack-byline', $html );
		$this->assertStringNotContainsString( 'currentColor', $html, 'The text color the swap to Newspack\'s gave the name goes.' );
	}

	/**
	 * A name with a text color of its own keeps it as Newspack's byline,
	 * rather than taking the entry's.
	 */
	public function test_a_byline_keeps_its_own_text_color() {
		$this->register_newspack_author_blocks();

		$bylines = Rolling_Coverage_Block::with_newspack_author_blocks( parse_blocks( '<!-- wp:post-author-name {"textColor":"primary"} /--><!-- wp:post-author-name {"style":{"color":{"text":"#123456"}}} /-->' ) );

		$this->assertSame( 'primary', $bylines[0]['attrs']['textColor'] );
		$this->assertArrayNotHasKey( 'style', $bylines[0]['attrs'] );
		$this->assertSame( '#123456', $bylines[1]['attrs']['style']['color']['text'] );
	}

	/**
	 * A linked name gets no link color, so it renders without core's
	 * per-request elements class, which an entry from load more or a poll
	 * would carry with a number the page styles for another block. One
	 * that sets only a hover color gets the entry's color on its link, and
	 * goes back to core without it.
	 */
	public function test_a_linked_byline_gets_no_link_color_unless_it_sets_only_a_hover_color() {
		$this->register_newspack_author_blocks();

		$bylines = Rolling_Coverage_Block::with_newspack_author_blocks( parse_blocks( '<!-- wp:post-author-name {"isLink":true} /--><!-- wp:post-author-name /--><!-- wp:post-author-name {"isLink":true,"style":{"elements":{"link":{"color":{"text":"var:preset|color|primary"}}}}} /--><!-- wp:post-author-name {"isLink":true,"style":{"elements":{"link":{":hover":{"color":{"text":"#000000"}}}}}} /-->' ) );

		$this->assertArrayNotHasKey( 'elements', $bylines[0]['attrs']['style'] );
		$this->assertStringNotContainsString( 'wp-elements-', ( new WP_Block( $bylines[0], [ 'postId' => self::factory()->post->create( [ 'post_author' => self::factory()->user->create() ] ) ] ) )->render() );
		$this->assertArrayNotHasKey( 'elements', $bylines[1]['attrs']['style'] );
		$this->assertSame( [ 'color' => [ 'text' => 'var:preset|color|primary' ] ], $bylines[2]['attrs']['style']['elements']['link'] ?? null );
		$this->assertSame( Rolling_Coverage_Block::BYLINE_TEXT_COLOR, $bylines[3]['attrs']['style']['elements']['link']['color']['text'] ?? null );
		$this->assertSame( '#000000', $bylines[3]['attrs']['style']['elements']['link'][':hover']['color']['text'] ?? null );

		$names = Rolling_Coverage_Block::with_core_author_blocks( $bylines );

		$this->assertTrue( $names[0]['attrs']['isLink'] );
		$this->assertArrayNotHasKey( 'style', $names[0]['attrs'], 'The text color the swap gave the name goes.' );
		$this->assertSame( 'var:preset|color|primary', $names[2]['attrs']['style']['elements']['link']['color']['text'] ?? null );
		$this->assertSame( [ 'link' => [ ':hover' => [ 'color' => [ 'text' => '#000000' ] ] ] ], $names[3]['attrs']['style']['elements'] ?? null );
	}

	/**
	 * Author blocks outside the entry template, such as in the summary card,
	 * render as Newspack's too, and the card polls render is stored that way.
	 */
	public function test_the_summary_card_uses_the_newspack_author_blocks() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id );
		self::create_entry(
			$coverage_id,
			[
				'post_author' => self::factory()->user->create( [ 'display_name' => 'Sam Summary' ] ),
				'meta_input'  => [ Summary::META_KEY => true ],
			]
		);
		$name   = Rolling_Coverage_Block::BLOCK_NAME;
		$attrs  = [ 'coverageId' => $coverage_id ];
		$layout = '<!-- wp:group {"className":"newspack-rolling-coverage-feed"} --><div class="wp-block-group newspack-rolling-coverage-feed">'
			. '<!-- wp:group {"className":"newspack-rolling-coverage-summary-card"} --><div class="wp-block-group newspack-rolling-coverage-summary-card"><!-- wp:post-author-name /--><!-- wp:post-title /--></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"newspack-rolling-coverage-regular-entry"} --><div class="wp-block-group newspack-rolling-coverage-regular-entry"><!-- wp:post-title /--></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->';
		$markup = '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' -->' . $layout . '<!-- /wp:' . $name . ' -->';

		$html = Rolling_Coverage_Block::render_block( $attrs, '', new WP_Block( parse_blocks( $markup )[0] ) );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Sam Summary</div>', $html );
		$this->assertStringNotContainsString( 'wp-block-post-author-name', $html );

		$hashes = get_term_meta( $coverage_id, 'rolling_coverage_template_hashes', true );
		$stored = wp_json_encode( get_option( Rolling_Coverage_Block::TEMPLATE_OPTION_PREFIX . $coverage_id . '_' . end( $hashes ) )['summaryCard']['block'] ?? null );
		$this->assertStringContainsString( '"blockName":"newspack\/byline"', $stored );
	}

	/**
	 * The newspack-newsletters plugin registers its own author field on every
	 * post type at the default priority, so the entries' field registers
	 * after it and replaces it.
	 */
	public function test_the_newspack_author_rest_field_registers_after_the_default_priority() {
		$this->assertSame( 11, has_action( 'rest_api_init', [ Post_Type::class, 'register_newspack_author_rest_field' ] ) );
	}

	/**
	 * A Slack entry credited to a guest author shows the guest through
	 * Newspack's blocks.
	 */
	public function test_a_slack_bot_entry_with_a_guest_author_shows_the_guest() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id, [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );
		$this->set_coauthors( $entry_id, [ self::guest_author( 'Guest Writer' ) ] );

		$html = self::render_built_in( $coverage_id );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Guest Writer</div>', $html );
		$this->assertStringContainsString( '<img alt="Guest Writer" />', $html );
		$this->assertStringNotContainsString( Slack_Config::BOT_USER_DISPLAY_NAME, $html );
	}

	/**
	 * Core's author blocks only know the post author, so a Slack entry drops
	 * them, such as an avatar set to a chosen user, even when a Newspack
	 * block beside them shows a guest author.
	 */
	public function test_a_slack_bot_entry_with_a_guest_author_drops_core_author_blocks() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id, [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );
		$this->set_coauthors( $entry_id, [ self::guest_author( 'Guest Writer' ) ] );
		$chosen_id = self::factory()->user->create( [ 'display_name' => 'Chosen Person' ] );
		$name      = Rolling_Coverage_Block::BLOCK_NAME;
		$attrs     = [ 'coverageId' => $coverage_id ];
		$markup    = '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' --><!-- wp:avatar {"userId":' . $chosen_id . ',"size":32} /--><!-- wp:post-author-name /--><!-- /wp:' . $name . ' -->';

		$html = Rolling_Coverage_Block::render_block( $attrs, '', new WP_Block( parse_blocks( $markup )[0] ) );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Guest Writer</div>', $html );
		$this->assertStringNotContainsString( 'wp-block-avatar', $html );
		$this->assertStringNotContainsString( Slack_Config::BOT_USER_DISPLAY_NAME, $html );
	}

	/**
	 * With no one else to credit, a Slack entry shows no byline, Newspack's
	 * blocks included.
	 */
	public function test_a_slack_bot_entry_without_an_alternative_byline_drops_the_newspack_blocks() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => Slack_Config::get_or_create_bot_user_id() ] );

		$html = self::render_built_in( $coverage_id );

		$this->assertStringNotContainsString( 'wp-block-newspack-byline', $html );
		$this->assertStringNotContainsString( 'wp-block-newspack-avatar', $html );
		$this->assertStringNotContainsString( Slack_Config::BOT_USER_DISPLAY_NAME, $html );
	}

	/**
	 * Credited beside a reporter, the Slack bot is left out of the byline and
	 * the avatars, whoever is the post author.
	 *
	 * @dataProvider bot_and_reporter_provider
	 *
	 * @param bool $bot_is_author Whether the bot is the post author.
	 */
	public function test_the_slack_bot_is_left_out_beside_a_reporter( bool $bot_is_author ) {
		$this->register_newspack_author_blocks();
		$bot         = get_userdata( Slack_Config::get_or_create_bot_user_id() );
		$reporter    = get_userdata( self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) );
		$coverage_id = self::create_coverage();
		$entry_id    = self::create_entry( $coverage_id, [ 'post_author' => $bot_is_author ? $bot->ID : $reporter->ID ] );
		$this->set_coauthors( $entry_id, $bot_is_author ? [ $bot, $reporter ] : [ $reporter, $bot ] );

		$html = self::render_built_in( $coverage_id );

		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Jane Reporter</div>', $html );
		$this->assertStringContainsString( '<img alt="Jane Reporter" />', $html );
		$this->assertStringNotContainsString( Slack_Config::BOT_USER_DISPLAY_NAME, $html );
	}

	/**
	 * Whether the bot or the reporter is the post author.
	 *
	 * @return array[]
	 */
	public function bot_and_reporter_provider() {
		return [
			'bot is the author'      => [ true ],
			'reporter is the author' => [ false ],
		];
	}

	/**
	 * Outside an entry, the bot stays among a post's co-authors.
	 */
	public function test_the_slack_bot_stays_a_coauthor_outside_an_entry() {
		$bot      = get_userdata( Slack_Config::get_or_create_bot_user_id() );
		$reporter = get_userdata( self::factory()->user->create() );
		$entry_id = self::create_entry( self::create_coverage(), [ 'post_author' => $bot->ID ] );
		$this->set_coauthors( $entry_id, [ $bot, $reporter ] );

		$this->assertSame( [ $bot, $reporter ], get_coauthors( $entry_id ) );
	}

	/**
	 * The editor's author data for an entry leaves the bot out beside a
	 * reporter, as the site does, and keeps it when it is the only author.
	 */
	public function test_the_editor_author_info_leaves_the_slack_bot_out_beside_a_reporter() {
		require_once __DIR__ . '/mocks/class-author-rest-fields.php';
		$bot      = get_userdata( Slack_Config::get_or_create_bot_user_id() );
		$reporter = get_userdata( self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) );
		$shared   = self::create_entry( self::create_coverage(), [ 'post_author' => $bot->ID ] );
		$alone    = self::create_entry( self::create_coverage(), [ 'post_author' => $bot->ID ] );
		$this->set_coauthors( $shared, [ $bot, $reporter ] );
		$this->set_coauthors( $alone, [ $bot ] );

		$this->assertSame( [ 'Jane Reporter' ], wp_list_pluck( Post_Type::get_newspack_author_info( [ 'id' => $shared ] ), 'display_name' ) );
		$this->assertSame( [ Slack_Config::BOT_USER_DISPLAY_NAME ], wp_list_pluck( Post_Type::get_newspack_author_info( [ 'id' => $alone ] ), 'display_name' ) );
		$this->assertSame( [ $bot, $reporter ], get_coauthors( $shared ), 'The filter should not outlast the field.' );
	}

	/**
	 * The preview names every co-author of an entry the user can't edit,
	 * since REST gives the entry's own author data only to its editors.
	 */
	public function test_the_editor_preview_names_the_coauthors_of_an_entry_the_user_cannot_edit() {
		require_once __DIR__ . '/mocks/class-author-rest-fields.php';
		$ada         = get_userdata( self::factory()->user->create( [ 'display_name' => 'Ada' ] ) );
		$grace       = get_userdata( self::factory()->user->create( [ 'display_name' => 'Grace' ] ) );
		$coverage_id = self::create_coverage();
		$this->set_coauthors( self::create_entry( $coverage_id, [ 'post_author' => $ada->ID ] ), [ $ada, $grace ] );
		$request = new WP_REST_Request( 'GET', '/' . NEWSPACK_ROLLING_COVERAGE_REST_NAMESPACE . '/coverages/' . $coverage_id . '/entries-preview' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$for_author = rest_do_request( $request )->get_data()[0];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$for_editor = rest_do_request( $request )->get_data()[0];

		$this->assertSame( [ 'Ada', 'Grace' ], wp_list_pluck( $for_author['authorInfo'], 'display_name' ) );
		$this->assertArrayNotHasKey( 'authorInfo', $for_editor, 'An editor gets it with the entry itself.' );
	}

	/**
	 * Entries join newspack-plugin's custom byline post types once, and a
	 * filter value that is not a list passes through.
	 */
	public function test_entries_are_added_to_the_newspack_bylines_post_types_once() {
		$once  = apply_filters( 'newspack_bylines_post_types', [ 'post' ] );
		$twice = apply_filters( 'newspack_bylines_post_types', $once );

		$this->assertSame( [ 'post', Post_Type::CPT_SLUG ], $once );
		$this->assertSame( $once, $twice );
		$this->assertSame( 'post', Post_Type::add_to_newspack_bylines( 'post' ) );
	}

	/**
	 * A page cached while newspack-plugin was active polls with a template
	 * stored with Newspack's author blocks. Once newspack-plugin is gone,
	 * polls render core's blocks from it, in the entries and in the summary
	 * card, with the layout's avatar still showing whatever Avatar Display
	 * says.
	 */
	public function test_polls_from_a_stored_template_keep_bylines_once_newspack_is_gone() {
		$this->register_newspack_author_blocks();
		$coverage_id = self::create_coverage();
		self::create_entry( $coverage_id, [ 'post_author' => self::factory()->user->create( [ 'display_name' => 'Jane Reporter' ] ) ] );
		self::create_entry(
			$coverage_id,
			[
				'post_author' => self::factory()->user->create( [ 'display_name' => 'Sam Summary' ] ),
				'meta_input'  => [ Summary::META_KEY => true ],
			]
		);
		$with_summary_byline = static function ( array $blocks ) use ( &$with_summary_byline ): array {
			foreach ( $blocks as &$block ) {
				if ( Rolling_Coverage_Block::is_summary_card( $block ) ) {
					array_unshift( $block['innerBlocks'], parse_blocks( '<!-- wp:post-author-name /-->' )[0] );
					array_splice( $block['innerContent'], 1, 0, [ null ] );
				} else {
					$block['innerBlocks'] = $with_summary_byline( $block['innerBlocks'] ?? [] );
				}
			}

			return $blocks;
		};
		$html = self::render_built_in( $coverage_id, 'byline', $with_summary_byline );

		foreach ( $this->registered_author_blocks as $name ) {
			unregister_block_type( $name );
		}
		$this->registered_author_blocks = [];
		update_option( 'show_avatars', 0 );

		preg_match( '/data-template-key="([^"]+)"/', $html, $key );
		$poll   = self::dispatch(
			'GET',
			'/coverages/' . $coverage_id . '/entries',
			[
				'cursor'       => '0:2000-01-01 00:00:00',
				'template_key' => $key[1] ?? '',
			]
		)->get_data();
		$polled = implode( '', wp_list_pluck( $poll['entries'], 'html' ) );

		$this->assertNotSame( '', $key[1] ?? '' );
		$this->assertStringContainsString( '<div class="wp-block-newspack-byline">Sam Summary</div>', $html );
		$this->assertMatchesRegularExpression( '#wp-block-post-author-name[^>]*>Jane Reporter<#', $polled );
		$this->assertMatchesRegularExpression( '/class="wp-block-avatar[ "][^>]*><img /', $polled );
		$this->assertStringNotContainsString( 'newspack-byline', $polled );
		$this->assertMatchesRegularExpression( '#wp-block-post-author-name[^>]*>Sam Summary<#', $poll['summary']['html'] ?? '' );
	}

	/**
	 * Newspack's block stylesheet is enqueued through the helper the check
	 * for newspack-plugin's Byline update looks for.
	 */
	public function test_the_newspack_block_stylesheet_is_enqueued_through_the_checked_helper() {
		$this->register_newspack_author_blocks();
		$calls = 0;
		self::set_newspack_byline_update(
			static function () use ( &$calls ) {
				++$calls;
			}
		);

		self::render_built_in( self::create_coverage() );

		$this->assertSame( 1, $calls );
	}

	/**
	 * Newspack's block stylesheet loads up front with its author blocks, so
	 * entries that arrive later are styled.
	 */
	public function test_the_newspack_block_stylesheet_is_enqueued_with_the_author_blocks() {
		require_once __DIR__ . '/mocks/class-blocks.php';
		\Newspack\Blocks::$enqueue_count = 0;

		self::render_built_in( self::create_coverage() );
		$this->assertSame( 0, \Newspack\Blocks::$enqueue_count, 'Core author blocks need no Newspack stylesheet.' );

		$this->register_newspack_author_blocks();
		self::render_built_in( self::create_coverage() );
		$this->assertSame( 1, \Newspack\Blocks::$enqueue_count );
	}
}
