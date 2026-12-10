<?php
/**
 * QA fixes: seo-extra. Loaded by functions.php.
 *
 * Owner: Technical SEO (Priya). Head and header fixes found by tools/test/seo_e2e.py:
 *  - JSON-LD: the stored _phloop_json_ld holds every block of the live page, the
 *    <head> one and the ones inside <main>; the <main> ones are printed again by the
 *    snapshot (or home.php), so each FAQPage/HowTo/Blog/... appeared twice.
 *  - JSON-LD Product offers follow WooCommerce prices and stock, not the captured copy.
 *  - og:image values captured as Shopify CDN URLs point at the same file here.
 *  - The Atom feed <link rel="alternate"> the live blog pages carry.
 *  - No X-Pingback header; compact, noindexed search results.
 */

defined( 'ABSPATH' ) || exit;

/** A JSON-LD block reduced to what identifies it: URLs dropped (they differ by host/CDN). */
function phloop_ld_signature( $block ) {
	$strip = function ( $v ) use ( &$strip ) {
		if ( is_array( $v ) ) {
			return array_map( $strip, $v );
		}
		if ( ! is_string( $v ) ) {
			return $v;
		}
		// The <main> copies keep Shopify's HTML-escaped text (&amp;, &gt;), the head copy is decoded.
		return preg_match( '#^(?:https?:)?//|^/wp-content/#', $v ) ? '' : html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	};
	return md5( (string) wp_json_encode( $strip( $block ) ) );
}

/** Signatures of the ld+json blocks inside some markup. */
function phloop_ld_in_markup( $html ) {
	$sigs = array();
	if ( $html && preg_match_all( '#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', (string) $html, $m ) ) {
		foreach ( $m[1] as $json ) {
			$block = json_decode( trim( $json ), true );
			if ( is_array( $block ) ) {
				$sigs[ phloop_ld_signature( $block ) ] = true;
			}
		}
	}
	return $sigs;
}

/** The Shopify variant id an Offer URL names (…?variant=123), or ''. */
function phloop_offer_variant( $offer ) {
	return preg_match( '/[?&]variant=(\d+)/', (string) ( $offer['url'] ?? '' ), $m ) ? $m[1] : '';
}

/** Product offers from WooCommerce: price and availability per variant, low/high for an AggregateOffer. */
function phloop_ld_live_offers( $node ) {
	if ( ! is_array( $node ) ) {
		return $node;
	}
	$types = (array) ( $node['@type'] ?? array() );
	if ( in_array( 'Offer', $types, true ) ) {
		$vid = phloop_offer_variant( $node );
		$wc  = $vid && function_exists( 'phloop_variation_from_shopify_id' ) ? phloop_variation_from_shopify_id( $vid ) : 0;
		$v   = $wc && function_exists( 'wc_get_product' ) ? wc_get_product( $wc ) : null;
		if ( $v && '' !== $v->get_price() ) {
			$price                = (float) $v->get_price();
			$node['price']        = is_int( $node['price'] ?? null ) && floor( $price ) == $price ? (int) $price : $price;
			$node['availability'] = $v->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
		}
		return $node;
	}
	foreach ( $node as $k => $child ) {
		if ( is_array( $child ) ) {
			$node[ $k ] = phloop_ld_live_offers( $child );
		}
	}
	if ( in_array( 'AggregateOffer', $types, true ) && ! empty( $node['offers'] ) && is_array( $node['offers'] ) ) {
		$prices = array_filter( array_map( fn( $o ) => is_array( $o ) ? ( $o['price'] ?? null ) : null, $node['offers'] ), 'is_numeric' );
		if ( $prices ) {
			$node['lowPrice']  = min( $prices );
			$node['highPrice'] = max( $prices );
		}
	}
	return $node;
}

/**
 * A Shopify CDN theme-asset or file URL (as captured in og:image) to the same file
 * here, written on the live origin so phloop_here() points it at this host.
 */
function phloop_unshopify_url( $url ) {
	if ( ! is_string( $url ) || ! preg_match( '#^(?:https?:)?//(?:www\.)?phloop\.com(/cdn/shop/[^?\#]+)#i', $url, $m ) ) {
		return $url;
	}
	$to = function_exists( 'phloop_shopify_cdn_target' ) ? phloop_shopify_cdn_target( $m[1] ) : '';
	return $to ? PHLOOP_LIVE_ORIGIN . wp_make_link_relative( $to ) : $url;
}

/** The post or term whose head data this request prints (what phloop_meta() reads). */
function phloop_seo_head_object() {
	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return array( 'post', (int) wc_get_page_id( 'shop' ) );
	}
	if ( is_home() ) {
		return array( 'post', (int) get_option( 'page_for_posts' ) );
	}
	$o = get_queried_object();
	if ( $o instanceof WP_Term ) {
		return array( 'term', (int) $o->term_id );
	}
	return $o instanceof WP_Post ? array( 'post', (int) $o->ID ) : array( '', 0 );
}

/**
 * The page's own _phloop_json_ld without the blocks its <main> prints itself, with
 * live offers; and _phloop_og_image off the Shopify CDN. Front end only.
 */
function phloop_seo_meta_filter( $value, $object_id, $meta_key, $meta_type ) {
	static $busy = false;
	if ( $busy || ! in_array( $meta_key, array( '_phloop_json_ld', '_phloop_og_image' ), true ) || is_admin() || ! did_action( 'wp' ) ) {
		return $value;
	}
	if ( array( $meta_type, (int) $object_id ) !== phloop_seo_head_object() ) {
		return $value;
	}
	$busy = true;
	$raw  = get_metadata_raw( $meta_type, $object_id, $meta_key, true );
	$out  = $raw;
	if ( '_phloop_og_image' === $meta_key ) {
		$out = phloop_unshopify_url( $raw );
	} elseif ( $raw && is_array( $blocks = json_decode( $raw, true ) ) && $blocks ) {
		// [0] is the live <head> block; the rest were inside the live <main>.
		$in_main = ( is_home() || is_tag() ) ? array() : phloop_ld_in_markup( function_exists( 'phloop_snapshot' ) ? phloop_snapshot() : '' );
		$keep    = array();
		foreach ( array_values( $blocks ) as $i => $b ) {
			$is_blog = in_array( 'Blog', (array) ( $b['@type'] ?? array() ), true ); // home.php prints the Blog block
			if ( 0 === $i || ! ( isset( $in_main[ phloop_ld_signature( $b ) ] ) || ( $is_blog && ( is_home() || is_tag() ) ) ) ) {
				$keep[] = phloop_ld_live_offers( $b );
			}
		}
		$out = wp_json_encode( $keep, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	$busy = false;
	return array( $out );
}
add_filter( 'get_post_metadata', fn( $v, $id, $k ) => phloop_seo_meta_filter( $v, $id, $k, 'post' ), 10, 3 );
add_filter( 'get_term_metadata', fn( $v, $id, $k ) => phloop_seo_meta_filter( $v, $id, $k, 'term' ), 10, 3 );

/** The Atom feed link Shopify printed on the blog, its tag pages and every article. */
add_action( 'wp_head', function () {
	if ( is_tag() ) {
		$href = '/blogs/drops/tagged/' . get_queried_object()->slug . '.atom';
	} elseif ( is_home() || is_singular( 'post' ) ) {
		$href = '/blogs/drops.atom';
	} else {
		return;
	}
	printf( '<link rel="alternate" type="application/atom+xml" title="Feed" href="%s" />' . "\n", esc_attr( $href ) );
}, 2 );

/** WordPress sends X-Pingback on posts; Shopify had no XML-RPC and nothing should advertise it. */
add_filter( 'wp_headers', function ( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
} );
add_filter( 'pings_open', '__return_false' );

/** Search results (noindex): a short excerpt and link per result, not each full article. */
add_filter( 'the_content', function ( $content ) {
	if ( ! is_search() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$p = get_post();
	return '<p>' . esc_html( wp_trim_words( wp_strip_all_tags( $p->post_excerpt ?: strip_shortcodes( $p->post_content ) ), 30, '...' ) )
		. ' <a href="' . esc_url( wp_make_link_relative( untrailingslashit( get_permalink( $p ) ) ) ) . '">Read more</a></p>';
}, 1 );
