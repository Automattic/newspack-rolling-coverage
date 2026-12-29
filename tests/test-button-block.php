<?php
/**
 * Tests for what the Follow Coverage, Check for Updates and Load More blocks
 * share on the server.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Button_Block;
use Newspack_Rolling_Coverage\Check_Updates_Block;
use Newspack_Rolling_Coverage\Coverage_Follow_Block;
use Newspack_Rolling_Coverage\Entry_Bindings;
use Newspack_Rolling_Coverage\Load_More_Block;

/**
 * A button block that saves its attributes renders the HTML the block
 * rendered while it held a core Buttons > Button with the same settings, and
 * content saved that way still renders.
 */
class Test_Button_Block extends Rolling_Coverage_TestCase {

	/**
	 * Register the blocks when the build isn't there, and stand in a
	 * configured OneSignal.
	 */
	public function set_up() {
		parent::set_up();

		$this->register_follow_block();
		$this->register_check_updates_block();
		$this->register_load_more_block();
		self::configure_onesignal();
	}

	/**
	 * Render markup inside a coverage.
	 *
	 * @param string $markup      Block markup.
	 * @param int    $coverage_id Coverage term ID.
	 * @return string
	 */
	private static function render( string $markup, int $coverage_id ): string {
		$add_coverage = static fn( $context ) => array_merge( $context, [ Entry_Bindings::COVERAGE_ID_CONTEXT => $coverage_id ] );

		add_filter( 'render_block_context', $add_coverage );
		$html = do_blocks( $markup );
		remove_filter( 'render_block_context', $add_coverage );

		return $html;
	}

	/**
	 * HTML as a list of its tags and texts, with each tag's attributes,
	 * classes and inline styles in one order, and without the IDs core derives
	 * from a block's place in the page or its saved markup.
	 *
	 * @param string $html Rendered HTML.
	 * @return string[]
	 */
	private static function normalize( string $html ): array {
		$processor = new WP_HTML_Tag_Processor( $html );
		$tokens    = [];

		while ( $processor->next_token() ) {
			if ( '#tag' !== $processor->get_token_type() ) {
				$tokens[] = $processor->get_modifiable_text();
				continue;
			}

			$attributes = [];

			foreach ( $processor->is_tag_closer() ? [] : $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$value = $processor->get_attribute( $name );

				if ( 'class' === $name ) {
					$value = array_unique( preg_split( '/\s+/', trim( $value ) ) );
					$value = preg_replace( [ '/^wp-custom-css-.*/', '/^(wp-container-.*|wp-elements|is-style-.*-)-[0-9a-f]+$/' ], [ 'wp-custom-css', '$1' ], $value );
					sort( $value );
				} elseif ( 'style' === $name ) {
					$value = preg_replace( '/:\s+/', ':', array_filter( array_map( 'trim', explode( ';', $value ) ) ) );
					sort( $value );
				}

				$attributes[ $name ] = $value;
			}

			ksort( $attributes );
			$tokens[] = ( $processor->is_tag_closer() ? '/' : '' ) . $processor->get_tag() . ' ' . wp_json_encode( $attributes );
		}

		return $tokens;
	}

	/**
	 * Each saved block, before and after the editor turned it into a single
	 * block, as `tests/js/button-block-migration.test.ts` checks it does.
	 *
	 * @return array[]
	 */
	public function data_cases(): array {
		$cases = [];

		foreach ( wp_json_file_decode( __DIR__ . '/fixtures/button-block-cases.json', [ 'associative' => true ] ) as $case ) {
			$cases[ $case['name'] ] = [ $case['saved'], $case['current'] ];
		}

		return $cases;
	}

	/**
	 * The HTML stays as it was, whatever was set on the button.
	 *
	 * @dataProvider data_cases
	 *
	 * @param string $saved   The block holding core blocks.
	 * @param string $current The single block.
	 */
	public function test_renders_what_the_nested_button_did( string $saved, string $current ) {
		$coverage_id = self::create_coverage();
		$html        = self::render( $current, $coverage_id );

		$this->assertStringContainsString( 'wp-block-buttons', $html );
		$this->assertSame( self::normalize( self::render( $saved, $coverage_id ) ), self::normalize( $html ) );
	}

	/**
	 * Content that still holds the core blocks isn't touched.
	 *
	 * @dataProvider data_cases
	 *
	 * @param string $saved The block holding core blocks.
	 */
	public function test_leaves_nested_buttons_alone( string $saved ) {
		$block = parse_blocks( $saved )[0];

		$this->assertSame( $block, Button_Block::expand( $block ) );
	}

	/**
	 * A block with no settings of its own shows its default text.
	 */
	public function test_default_text() {
		$coverage_id = self::create_coverage();

		foreach ( [
			'coverage-follow' => 'Get alerts',
			'check-updates'   => 'Check for updates',
			'load-more'       => 'Load more',
		] as $slug => $label ) {
			$this->assertStringContainsString( $label, self::render( '<!-- wp:newspack-rolling-coverage/' . $slug . ' /-->', $coverage_id ), $slug );
		}
	}

	/**
	 * Styles for a button's hover, focus and active states reach the page.
	 */
	public function test_state_styles_reach_the_page() {
		if ( ! function_exists( 'wp_render_block_states_support' ) ) {
			$this->markTestSkipped( 'Buttons have no state styles before WordPress 7.2.' );
		}

		$html = self::render( '<!-- wp:newspack-rolling-coverage/load-more {"style":{":hover":{"color":{"background":"#00aa00"}},":active":{"color":{"text":"#fefefe"}}}} /-->', self::create_coverage() );

		$this->assertMatchesRegularExpression( '/<div class="wp-block-button [^"]*\bwp-states-/', $html );

		$css = wp_style_engine_get_stylesheet_from_context( 'block-supports', [ 'prettify' => false ] );

		$this->assertMatchesRegularExpression( '/:hover\{[^}]*background-color:#00aa00/', $css );
		$this->assertMatchesRegularExpression( '/:active\{[^}]*color:#fefefe/', $css );
	}

	/**
	 * The button's colors, dark ones included, go to the core Button, where
	 * the theme reads them, and other settings stay with the block.
	 */
	public function test_hands_the_button_its_own_settings() {
		$dark  = [ 'background' => '#101010' ];
		$block = Button_Block::expand(
			parse_blocks(
				'<!-- wp:newspack-rolling-coverage/coverage-follow ' . wp_json_encode(
					[
						'coverageId'       => 3,
						'backgroundColor'  => 'accent',
						'newspackDark'     => $dark,
						'fromAPlugin'      => 'yes',
						'buttonAttributes' => [ 'title' => 'Alerts' ],
					]
				) . ' /-->'
			)[0]
		);

		$button = $block['innerBlocks'][0]['innerBlocks'][0];

		$this->assertSame(
			[
				'coverageId'  => 3,
				'fromAPlugin' => 'yes',
			],
			$block['attrs']
		);
		$this->assertSame( 'core/button', $button['blockName'] );
		$this->assertSame( $dark, $button['attrs']['newspackDark'] );
		$this->assertSame( 'accent', $button['attrs']['backgroundColor'] );
		$this->assertStringContainsString( 'has-accent-background-color', $button['innerHTML'] );
		$this->assertStringContainsString( 'title="Alerts"', $button['innerHTML'] );
	}

	/**
	 * The size and place a parent layout gives a block land on the element
	 * that is the parent's child, not on the button inside it.
	 *
	 * @dataProvider data_parent_layouts
	 *
	 * @param string $parent_layout The parent's layout, as JSON.
	 * @param string $child_layout  What the parent gives its child, as JSON.
	 * @param string $css           A declaration it should print.
	 */
	public function test_parent_layout_applies_to_the_parents_child( string $parent_layout, string $child_layout, string $css ) {
		$coverage_id = self::create_coverage();

		foreach ( [ 'coverage-follow', 'check-updates', 'load-more' ] as $slug ) {
			$html = self::render(
				'<!-- wp:group {"layout":' . $parent_layout . '} --><div class="wp-block-group"><!-- wp:newspack-rolling-coverage/' . $slug . ' {"backgroundColor":"black","style":{"layout":' . $child_layout . '}} /--></div><!-- /wp:group -->',
				$coverage_id
			);

			preg_match( '/<div class="wp-block-group[^>]*>\s*<div ([^>]*)>/', $html, $child );

			$this->assertMatchesRegularExpression( '/\bwp-container-content-[0-9a-f]+/', $child[1] ?? '', $slug );
			$this->assertSame( 1, preg_match_all( '/\bwp-container-content-/', $html ), $slug );
			$this->assertStringContainsString( 'coverage-follow' === $slug ? 'wp-block-buttons' : 'newspack-rolling-coverage-' . $slug, $child[1], $slug );
		}

		$this->assertStringContainsString( $css, wp_style_engine_get_stylesheet_from_context( 'block-supports', [ 'prettify' => false ] ) );
	}

	/**
	 * Parent layouts and what they give a child.
	 *
	 * @return array[]
	 */
	public function data_parent_layouts(): array {
		return [
			'Row'   => [ '{"type":"flex","flexWrap":"nowrap"}', '{"selfStretch":"fixed","flexSize":"213px"}', 'flex-basis:213px' ],
			'Stack' => [ '{"type":"flex","orientation":"vertical"}', '{"selfStretch":"fill"}', 'flex-grow:1' ],
			'Grid'  => [ '{"type":"grid","columnCount":3}', '{"columnStart":2,"columnSpan":2}', 'grid-column:2 / span 2' ],
		];
	}

	/**
	 * A page using a synced pattern keeps the text it set for the button,
	 * before and after the pattern is saved with single blocks.
	 *
	 * @dataProvider data_overridden_patterns
	 *
	 * @param string $button The block in the pattern.
	 */
	public function test_pattern_overrides_reach_the_button( string $button ) {
		$pattern_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_content' => wp_slash( $button ),
			]
		);
		$html       = self::render( '<!-- wp:block {"ref":' . $pattern_id . ',"content":{"Follow":{"text":"Follow the \u003cem\u003eflood\u003c/em\u003e"}}} /-->', self::create_coverage() );

		$this->assertStringContainsString( 'data-rc-label="off">Follow the <em>flood</em></span>', $html );
		$this->assertStringNotContainsString( 'Get alerts', $html );
		$this->assertSame( 1, substr_count( $html, 'Follow the' ) );
		$this->assertStringContainsString( 'data-tag="coverage_', $html );
	}

	/**
	 * The overridden button, before and after migration.
	 *
	 * @return array[]
	 */
	public function data_overridden_patterns(): array {
		$case = $this->data_cases()['text overridden per page'];

		return [
			'nested' => [ $case[0] ],
			'single' => [ $case[1] ],
		];
	}

	/**
	 * Global Styles for a block reach its button on the site: the button's
	 * width and margin have elements of their own, which carry no class for
	 * the Follow Coverage block.
	 */
	public function test_global_styles_selectors_match_the_site() {
		foreach ( [ 'coverage-follow', 'check-updates', 'load-more' ] as $slug ) {
			$selectors = wp_json_file_decode( NEWSPACK_ROLLING_COVERAGE_PLUGIN_DIR . 'src/blocks/' . $slug . '/block.json', [ 'associative' => true ] )['selectors'];
			$site      = 'coverage-follow' === $slug ? ':has(' : '.wp-block-newspack-rolling-coverage-' . $slug . ' ';

			foreach ( [ $selectors['dimensions']['width'], $selectors['spacing']['margin'], $selectors['typography']['writingMode'] ] as $selector ) {
				$this->assertStringContainsString( $site, $selector, $slug );
			}
		}
	}

	/**
	 * Attributes of the wrong type, as a hand-edited post can hold, don't
	 * break the page.
	 */
	public function test_malformed_attributes_still_render() {
		$coverage_id = self::create_coverage();

		foreach ( [
			'{"metadata":"x"}',
			'{"metadata":{"bindings":"x","name":["x"]}}',
			'{"style":"x"}',
			'{"style":{"spacing":"x","typography":"x","border":"x","color":"x","elements":"x","layout":"x","dimensions":"x","background":"x","shadow":["x"]}}',
			'{"style":{"@mobile":"x"}}',
			'{"style":{"@mobile":{"spacing":"x","typography":"x"}}}',
			'{"className":["x"],"anchor":["x"],"fontSize":["x"],"backgroundColor":5,"text":["x"],"layout":"x","newspackDark":"x"}',
			'{"buttonsAttributes":"x","buttonAttributes":"x"}',
			'{"buttonsAttributes":{"style":"x","align":["x"],"className":5},"buttonAttributes":{"style":"x","title":["x"]}}',
		] as $attributes ) {
			foreach ( [ 'coverage-follow', 'check-updates', 'load-more' ] as $slug ) {
				$this->assertStringContainsString( '</button>', self::render( '<!-- wp:newspack-rolling-coverage/' . $slug . ' ' . $attributes . ' /-->', $coverage_id ), $slug . ' ' . $attributes );
			}
		}
	}

	/**
	 * Text from an attribute holds the markup of the editor's formats and
	 * simple icons, and nothing that runs or loads something else.
	 *
	 * @dataProvider data_hostile_text
	 *
	 * @param string   $text      The text.
	 * @param string[] $forbidden What must not reach the page.
	 */
	public function test_text_is_sanitized( string $text, array $forbidden ) {
		$html = self::render( '<!-- wp:newspack-rolling-coverage/load-more ' . serialize_block_attributes( [ 'text' => $text . 'More' ] ) . ' /-->', self::create_coverage() );

		$this->assertStringContainsString( 'ore</button>', $html );

		foreach ( $forbidden as $string ) {
			$this->assertStringNotContainsStringIgnoringCase( $string, $html );
		}
	}

	/**
	 * Hostile markup.
	 *
	 * @return array[]
	 */
	public function data_hostile_text(): array {
		return [
			'script and event handler'   => [ '<img src=x onerror=alert(1)><script>alert(1)</script>', [ 'onerror', '<script' ] ],
			'script in an SVG'           => [ '<svg onload="alert(1)"><script>alert(1)</script><path d="M0 0" onclick="alert(1)"/></svg>', [ 'onload', 'onclick', '<script' ] ],
			'external use'               => [ '<svg><use href="https://evil.example/a.svg#x" xlink:href="https://evil.example/a.svg#x"/></svg>', [ '<use', 'evil.example' ] ],
			'foreignObject and image'    => [ '<svg><foreignObject><iframe src="https://evil.example"></iframe></foreignObject><image href="https://evil.example/a.png"/></svg>', [ 'foreignobject', '<iframe', '<image', 'evil.example' ] ],
			'animation and link'         => [ '<svg><animate attributeName="href" values="javascript:alert(1)"/><set attributeName="onclick" to="alert(1)"/></svg>', [ '<animate', '<set', 'javascript' ] ],
			'style element'              => [ '<svg><style>@import url(https://evil.example/a.css)</style></svg>', [ '<style', '<svg style' ] ],
			'reference in paint'         => [ '<svg fill="url(https://evil.example/a.svg#x)"><path d="M0 0" stroke="url( https://evil.example/b.svg#x )" style="fill:url(https://evil.example/c.svg)"/></svg>', [ 'evil.example' ] ],
			'encoded reference in paint' => [ '<svg><path d="M0 0" fill="u&#114;l(https://evil.example/a.svg)" stroke="\\75rl(//evil.example)"/></svg>', [ 'evil.example' ] ],
			'reference beside a color'   => [ '<mark style="background-color:rgba(0, 0, 0, 0) url(https://evil.example);color:expression(alert(1))">x</mark>', [ 'evil.example', 'expression' ] ],
		];
	}

	/**
	 * Other blocks, and values that aren't blocks, pass through.
	 */
	public function test_ignores_other_blocks() {
		$paragraph = parse_blocks( '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->' )[0];

		$this->assertSame( $paragraph, Button_Block::expand( $paragraph ) );
		$this->assertNull( Button_Block::expand( null ) );
	}

	/**
	 * The editor offers bindings and overrides for the text, and expanding a
	 * block leaves its bindings to the core Button alone, so they apply once.
	 *
	 * @dataProvider block_names
	 *
	 * @param string $block_name Block name.
	 */
	public function test_text_binds_once( string $block_name ) {
		$this->assertContains( 'text', get_block_bindings_supported_attributes( $block_name ) );

		$bindings = [ 'text' => [ 'source' => 'core/post-meta' ] ];
		$expanded = Button_Block::expand(
			[
				'blockName'    => $block_name,
				'attrs'        => [ 'metadata' => [ 'bindings' => $bindings ] ],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);

		$this->assertArrayNotHasKey( 'bindings', $expanded['attrs']['metadata'] ?? [] );
		$this->assertSame( $bindings['text'], $expanded['innerBlocks'][0]['innerBlocks'][0]['attrs']['metadata']['bindings']['text'] );
	}

	/**
	 * The three button blocks.
	 *
	 * @return array[]
	 */
	public static function block_names(): array {
		return [
			[ Coverage_Follow_Block::BLOCK_NAME ],
			[ Check_Updates_Block::BLOCK_NAME ],
			[ Load_More_Block::BLOCK_NAME ],
		];
	}
}
