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
} elseif ( function_exists( 'is_cart' ) && is_cart() ) {
	get_template_part( 'parts/cart' ); // the live theme's cart page
} else {
	$phloop_woo = function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() );
	echo '<section class="section"><div class="container phwp-content">';
	if ( is_search() ) {
		// One heading for the page; each result is a linked h2 with its excerpt.
		printf( '<h1 class="phwp-title">Search results for <em>%s</em></h1>', esc_html( get_search_query() ) );
		if ( ! have_posts() ) {
			echo '<p>No results. Try another word, or <a href="/blogs/drops">browse the blog</a>.</p>';
		}
		while ( have_posts() ) {
			the_post();
			echo '<article class="phwp-result">';
			the_title( '<h2><a href="' . esc_url( wp_make_link_relative( untrailingslashit( get_permalink() ) ) ) . '">', '</a></h2>' );
			the_content();
			echo '</article>';
		}
	} else {
		while ( have_posts() ) {
			the_post();
			if ( $phloop_woo && is_cart() ) {
				echo '<h1 class="phwp-title">Your <em>cart</em></h1>'; // as the Shopify cart page
			} else {
				the_title( '<h1 class="phwp-title">', '</h1>' );
			}
			the_content();
		}
	}
	echo '</div></section>';
}

get_footer();
