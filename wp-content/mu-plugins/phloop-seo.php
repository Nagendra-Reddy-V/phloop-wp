<?php
/**
 * Plugin Name: PHLOOP SEO files
 * Description: robots.txt and the Shopify-shaped sitemaps (/sitemap.xml and its
 * sitemap_*_1.xml children) at the same URLs Search Console already knows.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_loaded', function () {
	$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	if ( '/robots.txt' === $path ) {
		phloop_robots_txt();
	}
	if ( '/sitemap.xml' === $path ) {
		phloop_sitemap_index();
	}
	if ( preg_match( '#^/sitemap_(products|pages|collections|blogs|articles)_1\.xml$#', $path, $m ) ) {
		phloop_sitemap( $m[1] );
	}
}, 5 );

function phloop_seo_origin() {
	return untrailingslashit( home_url() );
}

/**
 * The live robots.txt rules. On Shopify a whitespace-control tag ran
 * "Disallow: /search" and "Disallow: /pages/assistant-data" together on one
 * line, so neither applied; here each is on its own line.
 */
function phloop_robots_txt() {
	header( 'Content-Type: text/plain; charset=utf-8' );
	$rules = array(
		'/admin', '/cart', '/orders', '/checkouts/', '/checkout', '/carts', '/account',
		'/collections/*+*', '/collections/*%2B*', '/collections/*%2b*',
		'/blogs/*+*', '/blogs/*%2B*', '/blogs/*%2b*',
		'/search', '/pages/assistant-data',
		'/apple-app-site-association', '/.well-known/apple-app-site-association',
		// WordPress-only paths with no Shopify equivalent.
		'/wp-admin/', '/wp-login.php', '/*?add-to-cart=', '/*?s=',
	);
	echo "# Single group applies to every crawler - search and AI (Googlebot, Bingbot,\n";
	echo "# GPTBot, ClaudeBot, PerplexityBot, Google-Extended, etc.). All are welcome to\n";
	echo "# index everything except the utility/duplicate paths disallowed below.\n";
	echo "User-agent: *\n";
	foreach ( $rules as $r ) {
		echo "Disallow: $r\n";
	}
	echo "Allow: /wp-admin/admin-ajax.php\n\n";
	echo 'Sitemap: ' . phloop_seo_origin() . "/sitemap.xml\n";
	exit;
}

function phloop_sitemap_index() {
	header( 'Content-Type: application/xml; charset=utf-8' );
	echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
	foreach ( array( 'products', 'pages', 'collections', 'blogs', 'articles' ) as $t ) {
		echo '  <sitemap>' . "\n" . '    <loc>' . esc_url( phloop_seo_origin() . "/sitemap_{$t}_1.xml" ) . "</loc>\n  </sitemap>\n";
	}
	echo "</sitemapindex>\n";
	exit;
}

/** A post counts for the sitemap unless its stored robots says noindex. */
function phloop_indexable( $id ) {
	return ! str_contains( (string) get_post_meta( $id, '_phloop_robots', true ), 'noindex' );
}

function phloop_sitemap_url( $loc, $lastmod, $freq, $image_id = 0, $image_title = '' ) {
	echo "  <url>\n    <loc>" . esc_xml( $loc ) . "</loc>\n";
	if ( $lastmod ) {
		echo "    <lastmod>$lastmod</lastmod>\n";
	}
	echo "    <changefreq>$freq</changefreq>\n";
	if ( $image_id && ( $src = wp_get_attachment_url( $image_id ) ) ) {
		$alt = get_post_meta( $image_id, '_wp_attachment_image_alt', true );
		echo "    <image:image>\n      <image:loc>" . esc_xml( $src ) . "</image:loc>\n";
		echo '      <image:title>' . esc_xml( $image_title ) . "</image:title>\n";
		if ( $alt ) {
			echo '      <image:caption>' . esc_xml( $alt ) . "</image:caption>\n";
		}
		echo "    </image:image>\n";
	}
	echo "  </url>\n";
}

function phloop_sitemap( $type ) {
	header( 'Content-Type: application/xml; charset=utf-8' );
	echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
	$o = phloop_seo_origin();
	$t = fn( $p ) => get_post_modified_time( 'c', false, $p );

	if ( 'products' === $type ) {
		phloop_sitemap_url( "$o/", '', 'daily' );
		foreach ( get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1 ) ) as $p ) {
			phloop_sitemap_url( untrailingslashit( get_permalink( $p ) ), $t( $p ), 'daily', get_post_thumbnail_id( $p ), $p->post_title );
		}
	} elseif ( 'pages' === $type ) {
		$parent = get_page_by_path( 'pages' );
		$pages  = $parent ? get_pages( array( 'parent' => $parent->ID, 'sort_column' => 'menu_order,post_date' ) ) : array();
		foreach ( $pages as $p ) {
			if ( phloop_indexable( $p->ID ) ) {
				phloop_sitemap_url( untrailingslashit( get_permalink( $p ) ), $t( $p ), 'weekly' );
			}
		}
	} elseif ( 'collections' === $type ) {
		$shop = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'shop' ) : 0;
		if ( $shop > 0 ) {
			phloop_sitemap_url( "$o/collections/all", $t( get_post( $shop ) ), 'daily' );
		}
		foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true ) ) as $term ) {
			if ( 'uncategorized' !== $term->slug ) {
				phloop_sitemap_url( untrailingslashit( get_term_link( $term ) ), (string) get_term_meta( $term->term_id, '_phloop_lastmod', true ), 'daily' );
			}
		}
	} elseif ( 'blogs' === $type ) {
		$latest = get_posts( array( 'numberposts' => 1, 'orderby' => 'modified' ) );
		phloop_sitemap_url( "$o/blogs/drops", $latest ? $t( $latest[0] ) : '', 'weekly' );
	} else {
		foreach ( get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'modified' ) ) as $p ) {
			if ( phloop_indexable( $p->ID ) ) {
				phloop_sitemap_url( untrailingslashit( get_permalink( $p ) ), $t( $p ), 'weekly', get_post_thumbnail_id( $p ), $p->post_title );
			}
		}
	}
	echo "</urlset>\n";
	exit;
}
