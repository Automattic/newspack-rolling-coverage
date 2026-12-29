<?php
/**
 * Marquee bar pattern.
 *
 * @package Newspack_Rolling_Coverage
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"align":"full","className":"newspack-rolling-coverage-marquee-bar","style":{"color":{"background":"var(--wp--preset--color--accent, var(--newspack-theme-color-primary))","text":"var(--wp--preset--color--accent-contrast, var(--wp--preset--color--base, var(--newspack-theme-color-against-primary)))"},"elements":{"link":{"color":{"text":"var(--wp--preset--color--accent-contrast, var(--wp--preset--color--base, var(--newspack-theme-color-against-primary)))"}}},"spacing":{"padding":{"top":"var:preset|spacing|20","bottom":"var:preset|spacing|20","left":"var:preset|spacing|30","right":"var:preset|spacing|30"}}},"layout":{"type":"constrained"},"metadata":{"name":"<?php echo esc_attr( __( 'Bar', 'newspack-rolling-coverage' ) ); ?>"}} -->
<div class="wp-block-group alignfull newspack-rolling-coverage-marquee-bar has-text-color has-background has-link-color" style="color:var(--wp--preset--color--accent-contrast, var(--wp--preset--color--base, var(--newspack-theme-color-against-primary)));background-color:var(--wp--preset--color--accent, var(--newspack-theme-color-primary));padding-top:var(--wp--preset--spacing--20);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--20);padding-left:var(--wp--preset--spacing--30)"><!-- wp:group {"align":"wide","style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"},"metadata":{"name":"<?php echo esc_attr( __( 'Row', 'newspack-rolling-coverage' ) ); ?>"}} -->
<div class="wp-block-group alignwide"><!-- wp:newspack-rolling-coverage/coverage-status {"hideWhenEnded":true,"backgroundColors":{"active":"base"}} /-->

<!-- wp:newspack-rolling-coverage/coverage-marquee {"fontSize":"small"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
