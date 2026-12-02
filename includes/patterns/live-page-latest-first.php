<?php
/**
 * Live page, latest first pattern.
 *
 * @package Newspack_Rolling_Coverage
 */

use Newspack_Rolling_Coverage\Page_Patterns;

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between","verticalAlignment":"center"}} -->
<div class="wp-block-group"><?php echo wp_kses_post( Page_Patterns::status( [ 'medium' ] ) ); ?>

<?php echo wp_kses_post( Page_Patterns::follow() ); ?></div>
<!-- /wp:group -->

<?php echo wp_kses_post( Page_Patterns::feed( 'stream' ) ); ?>
