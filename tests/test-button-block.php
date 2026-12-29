<?php
/**
 * Tests for what the Follow Coverage, Check for Updates and Load More blocks
 * share on the server.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Button_Block;
use Newspack_Rolling_Coverage\Entry_Bindings;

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
	 * HTML with its classes and inline styles in one order, and without the
	 * IDs core derives from a block's place in the page or its saved markup.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	private static function normalize( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			$classes = array_unique( preg_split( '/\s+/', trim( (string) $processor->get_attribute( 'class' ) ) ) );
			$classes = preg_replace( [ '/^wp-custom-css-.*/', '/^(wp-container-.*|wp-elements|is-style-.*-)-[0-9a-f]+$/' ], [ 'wp-custom-css', '$1' ], $classes );
			$styles  = array_filter( array_map( 'trim', explode( ';', (string) $processor->get_attribute( 'style' ) ) ) );
			sort( $classes );
			sort( $styles );

			foreach ( [
				'class' => implode( ' ', $classes ),
				'style' => preg_replace( '/:\s+/', ':', implode( ';', $styles ) ),
			] as $name => $value ) {
				$processor->remove_attribute( $name );

				if ( '' !== $value ) {
					$processor->set_attribute( 'data-' . $name, $value );
				}
			}
		}

		return trim( $processor->get_updated_html() );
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
	 * Text from an attribute is as safe as text from saved markup.
	 */
	public function test_text_is_sanitized() {
		$html = self::render( '<!-- wp:newspack-rolling-coverage/load-more {"text":"\u003cimg src=x onerror=alert(1)\u003e\u003cscript\u003ealert(1)\u003c/script\u003eMore"} /-->', self::create_coverage() );

		$this->assertStringContainsString( 'More</button>', $html );
		$this->assertStringNotContainsString( 'onerror', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	/**
	 * Other blocks, and values that aren't blocks, pass through.
	 */
	public function test_ignores_other_blocks() {
		$paragraph = parse_blocks( '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->' )[0];

		$this->assertSame( $paragraph, Button_Block::expand( $paragraph ) );
		$this->assertNull( Button_Block::expand( null ) );
	}
}
