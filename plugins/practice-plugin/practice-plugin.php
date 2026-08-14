<?php
/*
Plugin Name: Simple Header Pattern Shortcode
Description: Provides a shortcode [simple_header] that displays the Gutenberg "Simple header" pattern.
Version: 1.0
Author: Your Name
*/

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shortcode to display the Simple Header pattern
 */
function shp_simple_header_shortcode() {

    // The exact block markup from the Gutenberg pattern
    $header_pattern = '<!-- wp:group {"metadata":{"categories":["header","wireframe"],"patternName":"core/simple-header","name":"Simple header"},"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull" style="padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">
    <!-- wp:group {"align":"wide","layout":{"type":"flex","justifyContent":"space-between","flexWrap":"wrap"}} -->
    <div class="wp-block-group alignwide">
        <!-- wp:group {"style":{"spacing":{"blockGap":"24px"}},"layout":{"type":"flex"}} -->
        <div class="wp-block-group">
            <!-- wp:site-logo /-->
            <!-- wp:group {"layout":{"type":"flex","orientation":"vertical"}} -->
            <div class="wp-block-group">
                <!-- wp:site-title {"style":{"elements":{"link":{"color":{"text":"var:preset|color|contrast"}}}}} /-->
                <!-- wp:site-tagline /-->
            </div>
            <!-- /wp:group -->
        </div>
        <!-- /wp:group -->

        <!-- wp:navigation {"ref":4,"layout":{"type":"flex","setCascadingProperties":true,"justifyContent":"right"}} /-->
    </div>
    <!-- /wp:group -->
</div>
<!-- /wp:group -->';

    // Render the block markup properly
    return do_blocks( $header_pattern );
}
add_shortcode( 'simple_header', 'shp_simple_header_shortcode' );
