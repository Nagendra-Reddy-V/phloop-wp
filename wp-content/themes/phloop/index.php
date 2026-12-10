<?php
/**
 * Every page goes through here. A page that has the live Shopify render
 * (phloop_snapshot) shows it unchanged; everything else - WooCommerce's cart,
 * checkout and account pages, new content - renders through the loop.
 */
defined( 'ABSPATH' ) || exit;

get_header();

$phloop_snapshot = phloop_snapshot();
if ( null !== $phloop_snapshot ) {
	echo $phloop_snapshot; // phpcs:ignore -- stored markup from our own store
} elseif ( is_404() ) {
	get_template_part( 'parts/404' );
} else {
	echo '<section class="section"><div class="container phwp-content">';
	while ( have_posts() ) {
		the_post();
		if ( ! function_exists( 'is_cart' ) || ! ( is_cart() || is_checkout() || is_account_page() ) ) {
			the_title( '<h1>', '</h1>' );
		}
		the_content();
	}
	echo '</div></section>';
}

get_footer();
