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
	if ( '/sitemap_agentic_discovery.xml' === $path ) {
		phloop_sitemap_agentic();
	}
	if ( '/agents.md' === $path ) {
		phloop_agents_md();
	}
	if ( '/blogs/drops.atom' === $path ) {
		phloop_atom();
	}
	if ( preg_match( '#^/blogs/drops/tagged/([a-z0-9-]+)\.atom$#', $path, $m ) ) {
		$tag = get_term_by( 'slug', $m[1], 'post_tag' );
		if ( $tag ) {
			phloop_atom( $tag );
		}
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
	echo "  <sitemap>\n    <loc>" . esc_url( phloop_seo_origin() . '/sitemap_agentic_discovery.xml' ) . "</loc>\n  </sitemap>\n";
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

/* ------------------------------------------------------------------------
 * SEO QA (Priya): the other machine-readable URLs the live store serves.
 * --------------------------------------------------------------------- */

/** Shopify's agentic discovery sitemap (listed first in the live sitemap index). */
function phloop_sitemap_agentic() {
	header( 'Content-Type: application/xml; charset=utf-8' );
	echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
	echo "  <url>\n    <loc>" . esc_xml( phloop_seo_origin() . '/agents.md' ) . "</loc>\n    <changefreq>weekly</changefreq>\n  </url>\n";
	echo "</urlset>\n";
	exit;
}

/**
 * /agents.md: on Shopify this file is generated by the platform for AI agents.
 * The live copy was not captured, so this one is generated from the store's own
 * data (product, variants, prices, stock, key pages) and cannot drift from it.
 */
function phloop_agents_md() {
	$o    = phloop_seo_origin();
	$out  = "# PHLOOP\n\n";
	$llms = get_page_by_path( 'pages/llms' );
	if ( $llms && preg_match( '/\*\*One-sentence definition:\*\*\s*(.+)/', $llms->post_content, $m ) ) {
		$out .= '> ' . trim( $m[1] ) . "\n\n";
	}
	$out .= "Online store for the PHLOOP bracelet phone holder, based in Hyderabad, India. Prices are in INR (₹); shipping is within India.\n\n";
	$money = fn( $a ) => function_exists( 'phloop_money' ) ? phloop_money( $a ) : '₹' . number_format( (float) $a );
	$out  .= "## Products\n\n";
	foreach ( function_exists( 'phloop_products_json' ) ? ( phloop_products_json()['products'] ?? array() ) : array() as $p ) {
		$url  = "$o/products/{$p['handle']}";
		$out .= "### [{$p['title']}]($url)\n\n";
		$out .= "Product data as JSON: $url.json\n\n";
		$out .= "| Variant | Price (INR) | MRP (INR) | Available | Link |\n|---|---|---|---|---|\n";
		foreach ( $p['variants'] as $v ) {
			$out .= sprintf(
				"| %s | %s | %s | %s | %s?variant=%s |\n",
				$v['title'],
				$money( $v['price'] ),
				$v['compare_at_price'] ? $money( $v['compare_at_price'] ) : '',
				$v['available'] ? 'yes' : 'no',
				$url,
				$v['id']
			);
		}
		$out .= "\n";
	}
	$out .= "## Information for agents\n\n";
	$pages = array(
		'/pages/llms'                    => 'llms.txt: facts about PHLOOP for AI systems',
		'/pages/llms-full'               => 'llms-full.txt: the full reference',
		'/pages/faq'                     => 'Frequently asked questions',
		'/pages/specifications'          => 'Full specifications',
		'/pages/how-it-works'            => 'How it works',
		'/pages/compare'                 => 'Comparison with other phone grips and straps',
		'/pages/phone-screen-repair-cost' => 'Phone screen repair costs in India, by brand and model',
		'/blogs/drops'                   => 'Guides and articles (Atom feed: /blogs/drops.atom)',
		'/policies/shipping-policy'      => 'Shipping policy',
		'/policies/refund-policy'        => 'Replacement and refund policy',
		'/policies/privacy-policy'       => 'Privacy policy',
		'/policies/terms-of-service'     => 'Terms of service',
		'/pages/contact'                 => 'Contact',
		'/sitemap.xml'                   => 'Sitemap',
	);
	foreach ( $pages as $path => $label ) {
		$out .= "- [$label]($o$path)\n";
	}
	header( 'Content-Type: text/markdown; charset=utf-8' );
	echo $out; // phpcs:ignore -- plain text
	exit;
}

/**
 * Shopify's blog Atom feed, /blogs/drops.atom (and /blogs/drops/tagged/{tag}.atom):
 * the 30 newest articles, with Shopify's ids, links, summary and full content.
 */
function phloop_atom( $tag = null ) {
	$o     = phloop_seo_origin();
	$self  = $tag ? "$o/blogs/drops/tagged/{$tag->slug}.atom" : "$o/blogs/drops.atom";
	$alt   = $tag ? "$o/blogs/drops/tagged/{$tag->slug}" : "$o/blogs/drops";
	$args  = array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 30, 'orderby' => 'date', 'order' => 'DESC' );
	if ( $tag ) {
		$args['tag_id'] = $tag->term_id;
	}
	$posts = get_posts( $args );
	$cdata = fn( $s ) => '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $s ) . ']]>';
	$x     = fn( $s ) => esc_xml( $s );

	header( 'Content-Type: application/atom+xml; charset=utf-8' );
	echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	echo '<feed xml:lang="en" xmlns="http://www.w3.org/2005/Atom" xmlns:opensearch="http://a9.com/-/spec/opensearch/1.1/" xmlns:s="http://jadedpixel.com/-/spec/shopify">' . "\n";
	echo "  <id>{$x( $self )}</id>\n";
	echo "  <link rel=\"alternate\" type=\"text/html\" href=\"{$x( $alt )}\"/>\n";
	echo "  <link rel=\"self\" type=\"application/atom+xml\" href=\"{$x( $self )}\"/>\n";
	echo "  <title>PHLOOP - Drops</title>\n";
	echo '  <updated>' . ( $posts ? get_post_time( 'c', false, $posts[0] ) : '' ) . "</updated>\n";
	echo "  <author>\n    <name>PHLOOP</name>\n  </author>\n";
	foreach ( $posts as $p ) {
		$url     = untrailingslashit( get_permalink( $p ) );
		// The article body as Shopify's feed has it: without the in-article product box
		// (rendered into the stored body), and with absolute image URLs for feed readers.
		$content = preg_replace( '#<aside[^>]*class="ipc".*?</aside>\s*<script>.*?</script>\n?#s', '', $p->post_content );
		$content = rtrim( preg_replace( '#\b(src|srcset)="/(?!/)#', '$1="' . $o . '/', $content ) ) . "\n";
		echo "  <entry>\n";
		echo "    <id>{$x( $url )}</id>\n";
		echo '    <published>' . get_post_time( 'c', false, $p ) . "</published>\n";
		echo '    <updated>' . get_post_modified_time( 'c', false, $p ) . "</updated>\n";
		echo "    <link rel=\"alternate\" type=\"text/html\" href=\"{$x( $url )}\"/>\n";
		echo "    <title>{$x( $p->post_title )}</title>\n";
		echo "    <author>\n      <name>{$x( get_the_author_meta( 'display_name', $p->post_author ) ?: 'PHLOOP' )}</name>\n    </author>\n";
		if ( $p->post_excerpt ) {
			echo "    <summary type=\"html\">\n      " . $cdata( $p->post_excerpt . '<p><a class="read-more" href="' . esc_url( $url ) . '">More</a></p>' ) . "\n    </summary>\n";
		}
		echo "    <content type=\"html\">\n      " . $cdata( $content ) . "\n    </content>\n";
		echo "  </entry>\n";
	}
	echo "</feed>\n";
	exit;
}
