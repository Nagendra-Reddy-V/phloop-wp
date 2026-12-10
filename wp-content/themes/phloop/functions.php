<?php
/**
 * PHLOOP theme: the Shopify theme's look on WordPress + WooCommerce.
 *
 * The shell (announcement bar, header, ticker, footer, cart drawer, base CSS)
 * is a snapshot of the live render in parts/ (tools/theme/extract_shell.py).
 * The <head> is built here so every page keeps the title, description,
 * canonical, Open Graph and JSON-LD it has on Shopify.
 */

defined( 'ABSPATH' ) || exit;

const PHLOOP_LIVE_ORIGIN = 'https://www.phloop.com';
const PHLOOP_GTM_ID      = 'GTM-MRG3CJ9R';
const PHLOOP_PRODUCT     = 'phloop-bracelet-phone-holder';

/* ------------------------------------------------------------ helpers */

function phloop_asset( $file ) {
	$path = get_theme_file_path( "assets/$file" );
	$ver  = file_exists( $path ) ? filemtime( $path ) : null;
	return get_theme_file_uri( "assets/$file" ) . ( $ver ? "?v=$ver" : '' );
}

/** A shell part from parts/, with the {{assets}} token pointed at this theme. */
function phloop_part( $name ) {
	$file = get_theme_file_path( "parts/$name" );
	if ( ! file_exists( $file ) ) {
		return '';
	}
	return str_replace( '{{assets}}', get_theme_file_uri( 'assets' ), file_get_contents( $file ) );
}

/** Live-domain URLs captured from Shopify, pointed at whichever host is serving. */
function phloop_here( $s ) {
	return str_replace( PHLOOP_LIVE_ORIGIN, untrailingslashit( home_url() ), (string) $s );
}

/** Analytics only on the real domain, so local and staging visits are never counted. */
function phloop_is_production() {
	return 'www.phloop.com' === wp_parse_url( home_url(), PHP_URL_HOST );
}

/** Shopify's page_type for the current request (GTM dataLayer and the sticky bar use it). */
function phloop_page_type() {
	if ( is_front_page() ) {
		return 'index';
	}
	if ( function_exists( 'is_cart' ) && is_cart() ) {
		return 'cart';
	}
	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		return 'checkout';
	}
	if ( function_exists( 'is_account_page' ) && is_account_page() ) {
		return 'customers/account';
	}
	if ( is_singular( 'product' ) ) {
		return 'product';
	}
	if ( is_singular( 'post' ) ) {
		return 'article';
	}
	if ( is_home() || is_tag() ) {
		return 'blog';
	}
	if ( ( function_exists( 'is_shop' ) && is_shop() ) || is_tax( 'product_cat' ) ) {
		return 'collection';
	}
	if ( is_page() ) {
		return str_starts_with( phloop_path(), '/policies/' ) ? 'policy' : 'page';
	}
	return is_404() ? '404' : 'page';
}

function phloop_path() {
	return '/' . trim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ), '/' );
}

/** Meta on the queried post, or on the queried product category. */
function phloop_meta( $key ) {
	$o = get_queried_object();
	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return get_post_meta( wc_get_page_id( 'shop' ), $key, true );
	}
	if ( $o instanceof WP_Term ) {
		return get_term_meta( $o->term_id, $key, true );
	}
	if ( $o instanceof WP_Post ) {
		return get_post_meta( $o->ID, $key, true );
	}
	if ( is_home() ) {
		return get_post_meta( (int) get_option( 'page_for_posts' ), $key, true );
	}
	return '';
}

/**
 * The live page's rendered <main> markup, when this page shows its snapshot.
 * Pages keep it as their content; posts, the product and collections keep it
 * in _phloop_snapshot until their PHP template replaces it.
 */
function phloop_snapshot() {
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
		return null;
	}
	// Imported pages hold the live markup as their content (they carry the
	// imported SEO meta); pages written later in wp-admin go through the loop.
	if ( is_page() && ! ( function_exists( 'is_shop' ) && is_shop() ) && metadata_exists( 'post', get_the_ID(), '_phloop_seo_title' ) ) {
		return get_post()->post_content;
	}
	$snap = phloop_meta( '_phloop_snapshot' );
	return '' === $snap ? null : apply_filters( 'phloop_snapshot_html', $snap );
}

/* --------------------------------------------------------------- SEO */

function phloop_seo_title() {
	$t = phloop_meta( '_phloop_seo_title' );
	if ( $t ) {
		return $t;
	}
	if ( is_404() ) {
		return '404 Not Found | PHLOOP';
	}
	if ( is_search() ) {
		$q = trim( get_search_query( false ) );
		return ( '' === $q ? 'Search' : 'Search: ' . $q ) . ' | PHLOOP';
	}
	return wp_strip_all_tags( single_post_title( '', false ) ?: single_term_title( '', false ) ?: get_bloginfo( 'name' ) ) . ' | PHLOOP';
}

function phloop_seo_description() {
	$d = phloop_meta( '_phloop_seo_description' );
	if ( $d ) {
		return $d;
	}
	if ( is_singular() ) {
		$p = get_post();
		$d = $p->post_excerpt ?: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $p->post_content ) ), 28, '...' );
	}
	return $d ?: 'Wear Your Connection with PHLOOP - the premium bracelet phone holder, phone tether, and secure wrist strap for men and women.';
}

function phloop_canonical() {
	if ( is_404() ) {
		return '';
	}
	// Built from the object, not the request, so /Pages/About or ?utm=... never
	// becomes a second canonical URL (Shopify's canonicals are the lowercase handle).
	$origin = untrailingslashit( home_url() );
	$o      = get_queried_object();
	if ( is_front_page() ) {
		$url = "$origin/";
	} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
		$url = "$origin/collections/all";
	} elseif ( is_home() ) {
		$url = "$origin/blogs/drops";
	} elseif ( $o instanceof WP_Term ) {
		$url = untrailingslashit( get_term_link( $o ) );
	} elseif ( $o instanceof WP_Post ) {
		$url = untrailingslashit( get_permalink( $o ) );
	} else {
		$path = strtolower( phloop_path() );
		$url  = $origin . ( '/' === $path ? '/' : $path );
	}
	$page = (int) get_query_var( 'paged' );
	return ( is_home() || is_tag() ) && $page > 1 ? "$url?page=$page" : $url; // Shopify keeps ?page=N
}

add_filter( 'pre_get_document_title', 'phloop_seo_title' );

/** Everything the Shopify layout printed in <head>, in the same order. */
function phloop_head() {
	$title = phloop_seo_title();
	$desc  = phloop_seo_description();
	$canon = phloop_canonical();
	$type  = phloop_page_type();

	$og     = phloop_here( phloop_meta( '_phloop_og_image' ) ) ?: get_theme_file_uri( 'assets/product-on-hand-tether1.jpeg' );
	$og_h   = 630;
	$og_alt = 'PHLOOP bracelet phone holder worn on the wrist with its tether clipped to a phone';
	if ( is_singular() && has_post_thumbnail() ) {
		$tid  = get_post_thumbnail_id();
		$meta = wp_get_attachment_metadata( $tid );
		if ( ! empty( $meta['width'] ) ) {
			$og_h = (int) round( 1200 * $meta['height'] / $meta['width'] );
		}
		$og_alt = get_post_meta( $tid, '_wp_attachment_image_alt', true ) ?: $og_alt;
	}
	$robots = phloop_meta( '_phloop_robots' ) ?: 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
	if ( is_search() || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) ) {
		$robots = 'noindex, nofollow';
	} elseif ( is_tag() ) {
		// Owner decision: blog tag pages stay out of search results; their
		// links are still followed to the articles.
		$robots = 'noindex, follow';
	}
	$e = 'esc_attr';
	?>
	<meta name="robots" content="<?php echo $e( $robots ); ?>">
	<meta name="theme-color" content="#FF4D2E">
	<meta name="author" content="Phloop Innovations">
	<meta name="geo.region" content="IN-TG">
	<meta name="geo.placename" content="Hyderabad">
	<meta name="geo.position" content="17.385044;78.486671">
	<meta name="ICBM" content="17.385044, 78.486671">
	<title><?php echo esc_html( $title ); ?></title>
	<meta name="description" content="<?php echo $e( $desc ); ?>">
	<?php if ( $canon ) : ?>
	<link rel="canonical" href="<?php echo esc_url( $canon ); ?>">
	<?php endif; ?>
	<meta property="og:site_name" content="PHLOOP">
	<meta property="og:url" content="<?php echo esc_url( $canon ); ?>">
	<meta property="og:title" content="<?php echo $e( $title ); ?>">
	<meta property="og:type" content="<?php echo 'product' === $type ? 'product' : ( 'article' === $type ? 'article' : 'website' ); ?>">
	<meta property="og:description" content="<?php echo $e( $desc ); ?>">
	<meta property="og:image" content="<?php echo esc_url( $og ); ?>">
	<meta property="og:image:secure_url" content="<?php echo esc_url( $og ); ?>">
	<meta property="og:image:width" content="1200">
	<meta property="og:image:height" content="<?php echo (int) $og_h; ?>">
	<meta property="og:image:alt" content="<?php echo $e( $og_alt ); ?>">
	<meta property="og:locale" content="en_IN">
	<?php
	if ( 'article' === $type ) {
		$p = get_post();
		printf( '<meta property="article:published_time" content="%s">', $e( get_post_time( 'Y-m-d\TH:i:sO', false, $p ) ) );
		printf( '<meta property="article:modified_time" content="%s">', $e( get_post_modified_time( 'Y-m-d\TH:i:sO', false, $p ) ) );
		printf( '<meta property="article:author" content="%s">', $e( get_the_author_meta( 'display_name', $p->post_author ) ?: 'Nagendra R' ) );
		echo '<meta property="article:section" content="Drops">';
		foreach ( wp_get_post_tags( $p->ID, array( 'fields' => 'names' ) ) as $t ) {
			printf( '<meta property="article:tag" content="%s">', $e( $t ) );
		}
	}
	?>
	<meta name="twitter:card" content="summary_large_image">
	<meta name="twitter:site" content="@wearphloop">
	<meta name="twitter:creator" content="@wearphloop">
	<meta name="twitter:title" content="<?php echo $e( $title ); ?>">
	<meta name="twitter:description" content="<?php echo $e( $desc ); ?>">
	<meta name="twitter:image" content="<?php echo esc_url( $og ); ?>">
	<meta name="twitter:image:alt" content="<?php echo $e( $og_alt ); ?>">
	<link rel="me" href="https://www.instagram.com/wearphloop">
	<link rel="me" href="https://www.facebook.com/wearphloop">
	<link rel="me" href="https://www.youtube.com/@wearphloop">
	<link rel="me" href="https://www.linkedin.com/company/phloop">
	<link rel="me" href="https://x.com/wearphloop">
	<link rel="me" href="https://www.threads.net/@wearphloop">
	<?php
	$ld = phloop_meta( '_phloop_json_ld' );
	if ( ! $ld ) {
		$ld = file_get_contents( get_theme_file_path( 'parts/home-ld.json' ) );
		$ld = $ld ? '[' . $ld . ']' : '';
	}
	foreach ( (array) json_decode( phloop_here( $ld ), true ) as $block ) {
		echo '<script type="application/ld+json">' . wp_json_encode( $block, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . "</script>\n";
	}
	?>
	<link rel="preload" as="font" type="font/woff2" href="<?php echo esc_url( get_theme_file_uri( 'assets/plus-jakarta-sans-latin.woff2' ) ); ?>" crossorigin>
	<link rel="preload" as="font" type="font/woff2" href="<?php echo esc_url( get_theme_file_uri( 'assets/newsreader-italic-latin.woff2' ) ); ?>" crossorigin>
	<?php if ( 'index' === $type ) : ?>
	<link rel="preload" as="image" href="<?php echo esc_url( get_theme_file_uri( 'assets/scenario-creators.jpg' ) ); ?>" fetchpriority="high">
	<?php endif; ?>
	<style><?php echo phloop_part( 'fonts.css' ); ?></style>
	<style><?php echo phloop_part( 'base.css' ); ?></style>
	<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( phloop_asset( 'favicon.svg' ) ); ?>">
	<link rel="icon" type="image/png" sizes="192x192" href="<?php echo esc_url( phloop_asset( 'favicon-192.png' ) ); ?>">
	<link rel="icon" type="image/png" sizes="512x512" href="<?php echo esc_url( phloop_asset( 'favicon-512.png' ) ); ?>">
	<link rel="apple-touch-icon" href="<?php echo esc_url( phloop_asset( 'apple-touch-icon.png' ) ); ?>">
	<meta name="google-site-verification" content="nlV0-pssC0GKT8KGU6rFHFbjlehVdpsC4AmShXd6ceM">
	<?php
}
add_action( 'wp_head', 'phloop_head', 1 );

/** GTM, as the Shopify gtm-head snippet: a flat dataLayer push, then the loader. */
function phloop_gtm_head() {
	if ( ! phloop_is_production() ) {
		return;
	}
	$type = phloop_page_type();
	$data = array(
		'page_type'  => $type,
		'currency'   => 'INR',
		'logged_in'  => is_user_logged_in(), // page caches skip logged-in visitors, so this stays true to the viewer
	);
	if ( 'article' === $type ) {
		$data['content_group'] = 'blog';
		$data['article_title'] = get_the_title();
	} elseif ( in_array( $type, array( 'page', 'policy' ), true ) ) {
		$handle                = get_post_field( 'post_name' );
		$data['content_group'] = str_contains( $handle, 'repair-cost' ) ? 'repair-cost' : 'page';
		$data['page_handle']   = $handle;
	} elseif ( 'product' === $type ) {
		$p = wc_get_product( get_the_ID() );
		$v = $p && $p->is_type( 'variable' ) ? wc_get_product( $p->get_children()[0] ?? 0 ) : $p;
		if ( $v ) {
			$data['ecommerce'] = array(
				'currency' => 'INR',
				'value'    => (float) $v->get_price(),
				'items'    => array( array(
					'item_id'      => $v->get_sku() ?: (string) $p->get_id(),
					'item_name'    => $p->get_name(),
					'item_variant' => $v->is_type( 'variation' ) ? implode( ' / ', array_filter( $v->get_variation_attributes() ) ) : 'Default Title',
					'item_brand'   => 'PHLOOP',
					'price'        => (float) $v->get_price(),
					'quantity'     => 1,
				) ),
			);
		}
	}
	?>
	<script>window.dataLayer = window.dataLayer || []; window.dataLayer.push(<?php echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ); ?>);
	// Cart figures are per visitor, so they are not written into the (cacheable) HTML:
	// they are read from /cart.js and pushed as a separate event.
	fetch('/cart.js', { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (c) {
		window.dataLayer.push({ event: 'phloop_cart', cart_total: c.total_price / 100, cart_items: c.item_count });
	}).catch(function () {});</script>
	<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
	new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
	j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
	'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
	})(window,document,'script','dataLayer',<?php echo wp_json_encode( PHLOOP_GTM_ID ); ?>);</script>
	<?php
}

function phloop_gtm_body() {
	if ( phloop_is_production() ) {
		printf( '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=%s" height="0" width="0" style="display:none;visibility:hidden" title="Google Tag Manager"></iframe></noscript>', esc_attr( PHLOOP_GTM_ID ) );
	}
}

/* ------------------------------------------- WordPress head clean-up */

add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'woocommerce' );
	add_theme_support( 'html5', array( 'script', 'style', 'search-form', 'gallery', 'caption' ) );
	remove_action( 'wp_head', '_wp_render_title_tag', 1 ); // phloop_head prints the title
	remove_action( 'wp_head', 'rel_canonical' );
	remove_action( 'wp_head', 'wp_generator' );
	remove_action( 'wp_head', 'rsd_link' );
	remove_action( 'wp_head', 'wlwmanifest_link' );
	remove_action( 'wp_head', 'wp_shortlink_wp_head' );
	remove_action( 'wp_head', 'rest_output_link_wp_head' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
	remove_action( 'wp_head', 'feed_links', 2 );
	remove_action( 'wp_head', 'feed_links_extra', 3 );
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'wp_head', 'wp_robots', 1 ); // phloop_head prints robots
	remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
	remove_action( 'template_redirect', 'rest_output_link_header', 11 );
} );

/** Block and WooCommerce CSS only where WooCommerce renders its own markup. */
add_action( 'wp_enqueue_scripts', function () {
	$woo_page = function_exists( 'is_cart' ) && ( is_checkout() || is_account_page() ); // the cart is the theme's own page
	foreach ( array( 'wp-block-library', 'wp-block-library-theme', 'classic-theme-styles', 'global-styles' ) as $h ) {
		if ( ! $woo_page ) {
			wp_dequeue_style( $h );
		}
	}
	if ( ! $woo_page ) {
		foreach ( array( 'woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen', 'woocommerce-inline', 'wc-blocks-style' ) as $h ) {
			wp_dequeue_style( $h );
		}
		foreach ( array( 'wc-cart-fragments', 'woocommerce', 'wc-add-to-cart', 'sourcebuster-js', 'wc-order-attribution' ) as $h ) {
			wp_dequeue_script( $h );
		}
	}
	if ( function_exists( 'is_cart' ) && is_cart() ) {
		// parts/cart.php brings its own script (the live one); WooCommerce's
		// classic cart scripts have no markup to act on.
		foreach ( array( 'wc-cart', 'wc-country-select', 'wc-address-i18n', 'selectWoo', 'wc-jquery-blockui', 'jquery-blockui', 'wc-js-cookie', 'js-cookie', 'jquery' ) as $h ) {
			wp_dequeue_script( $h );
		}
		wp_dequeue_style( 'select2' );
	}
	wp_enqueue_script( 'phloop-theme', phloop_asset( 'theme.js' ), array(), null, array( 'in_footer' => true, 'strategy' => 'defer' ) );
}, 100 );

/** Shopify paths for the WordPress pages that hold the layout-none text pages (/pages/llms). */
add_action( 'template_redirect', function () {
	if ( is_page() && get_post_meta( get_the_ID(), '_phloop_raw', true ) ) {
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo get_post()->post_content; // phpcs:ignore -- plain text
		exit;
	}
}, 20 );

/* -------------------------------------------------------- sticky bar */

/** The mobile quick-buy bar, ported from snippets/sticky-buy-bar.liquid. */
function phloop_sticky_bar() {
	$type  = phloop_page_type();
	$mode  = 'link';
	$title = 'PHLOOP - Bracelet Phone Holder';
	$label = 'Get PHLOOP';
	if ( in_array( $type, array( 'article', 'blog', 'cart', 'checkout', 'customers/account' ), true ) ) {
		return;
	}
	if ( 'product' === $type ) {
		$mode  = 'cart';
		$label = 'Add to cart';
	} elseif ( 'page' === $type ) {
		$handle = get_post_field( 'post_name' );
		if ( str_contains( $handle, 'screen-repair-cost' ) ) {
			$title = 'The repair you never need';
			$label = 'Stop the drop';
		} elseif ( in_array( $handle, array( 'about', 'contact', 'anti-copying-policy' ), true ) ) {
			return;
		}
	}
	$post = get_page_by_path( PHLOOP_PRODUCT, OBJECT, 'product' );
	$p    = $post ? wc_get_product( $post->ID ) : null;
	if ( ! $p || ! $p->is_in_stock() ) {
		return;
	}
	$children = $p->is_type( 'variable' ) ? $p->get_children() : array();
	$v        = $children ? wc_get_product( $children[0] ) : $p;
	$min      = $p->is_type( 'variable' ) ? $p->get_variation_price( 'min' ) : $p->get_price();
	$url      = wp_make_link_relative( get_permalink( $p->get_id() ) );
	?>
	<div class="sticky-mobile-bar" id="stickyMobileBar" role="region" aria-label="Quick buy" data-sb-mode="<?php echo esc_attr( $mode ); ?>" data-product-url="<?php echo esc_attr( $url ); ?>">
		<div class="sticky-mobile-bar__content">
			<div class="sticky-mobile-bar__info">
				<span class="sticky-mobile-bar__title"><?php echo esc_html( $title ); ?></span>
				<span class="sticky-mobile-bar__price"><?php echo esc_html( phloop_money( $min ) ); ?><?php if ( $v && $v->get_regular_price() > $v->get_price() ) : ?> <span class="sticky-mobile-bar__compare"><?php echo esc_html( phloop_money( $v->get_regular_price() ) ); ?></span><?php endif; ?></span>
			</div>
			<?php if ( 'cart' === $mode ) : ?>
				<button class="btn btn--primary sticky-mobile-bar__btn" type="button" data-sticky-buy><?php echo esc_html( $label ); ?></button>
			<?php else : ?>
				<a class="btn btn--primary sticky-mobile-bar__btn" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endif; ?>
		</div>
	</div>
	<?php
}

/** Shopify's money format for INR: ₹1,269.00 -> "₹1,269" when whole. */
function phloop_money( $amount ) {
	$amount = (float) $amount;
	$dec    = floor( $amount ) == $amount ? 0 : 2;
	return '₹' . phloop_indian_number( $amount, $dec );
}

function phloop_indian_number( $n, $dec = 0 ) {
	$parts = explode( '.', number_format( $n, $dec, '.', '' ) );
	$int   = $parts[0];
	if ( strlen( $int ) > 3 ) {
		$last = substr( $int, -3 );
		$rest = substr( $int, 0, -3 );
		$int  = preg_replace( '/\B(?=(\d{2})+(?!\d))/', ',', $rest ) . ',' . $last;
	}
	return $int . ( isset( $parts[1] ) ? '.' . $parts[1] : '' );
}

/** Compare-at prices by public variant id, for the cart drawer's savings line. */
function phloop_mrp_map() {
	$map = array();
	foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => 100, 'type' => array( 'variable', 'simple' ) ) ) as $p ) {
		foreach ( $p->is_type( 'variable' ) ? $p->get_children() : array( $p->get_id() ) as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v && (float) $v->get_regular_price() > (float) $v->get_price() ) {
				$map[ (string) phloop_public_variant_id( $vid ) ] = (int) round( $v->get_regular_price() * 100 );
			}
		}
	}
	return $map;
}

/* ------------------------------------------- WooCommerce integration */

/**
 * WooCommerce swaps in its own single-product and archive templates. Pages
 * that carry the live render go through index.php like everything else.
 */
add_filter( 'template_include', function ( $template ) {
	if ( ( is_singular( 'product' ) || is_tax( 'product_cat' ) || ( function_exists( 'is_shop' ) && is_shop() ) ) && null !== phloop_snapshot() ) {
		return get_theme_file_path( 'index.php' );
	}
	return $template;
}, 99 );

/** One Product schema per page: ours (from the live page), not a second one from WooCommerce. */
add_action( 'init', function () {
	if ( function_exists( 'WC' ) && isset( WC()->structured_data ) ) {
		remove_action( 'wp_footer', array( WC()->structured_data, 'output_structured_data' ), 10 );
		remove_action( 'woocommerce_email_order_details', array( WC()->structured_data, 'output_email_structured_data' ), 30 );
	}
} );

/* Text stays exactly as written: no curly quotes or en dashes swapped in. */
add_filter( 'run_wptexturize', '__return_false' );

/* ------------------------------------------------------------- blog */

/** Liquid's strip_html: drop script/style/comments, then tags with nothing in their place. */
function phloop_strip_html( $html ) {
	$html = preg_replace( '#<(script|style)\b.*?</\1>|<!--.*?-->#is', '', (string) $html );
	return html_entity_decode( preg_replace( '/<[^>]*>/', '', $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/** Liquid's truncatewords: the first $n whitespace-separated words, "..." when cut. */
function phloop_words( $text, $n ) {
	$words = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
	return count( $words ) > $n ? implode( ' ', array_slice( $words, 0, $n ) ) . '...' : implode( ' ', $words );
}

/** excerpt_or_content | strip_html | truncatewords: $n */
function phloop_truncate_words( $post, $n ) {
	return phloop_words( phloop_strip_html( $post->post_excerpt ?: $post->post_content ), $n );
}

/** content | strip_html | split: ' ' | size | divided_by: 200 | at_least: 1 */
function phloop_read_minutes( $post ) {
	// Shopify's figure, counted on the original article body, kept from the import.
	$stored = (int) get_post_meta( $post->ID, '_phloop_read_minutes', true );
	if ( $stored && $post->post_modified_gmt <= get_post_meta( $post->ID, '_phloop_imported_gmt', true ) ) {
		return $stored;
	}
	$words = preg_split( '/\s+/u', trim( phloop_strip_html( $post->post_content ) ), -1, PREG_SPLIT_NO_EMPTY );
	return max( 1, intdiv( count( $words ), 200 ) );
}

/** Featured image at about $width px (the nearest generated size at or above it). */
function phloop_image_url( $post, $width ) {
	$id = get_post_thumbnail_id( $post );
	if ( ! $id ) {
		return '';
	}
	$size = $width <= 300 ? 'medium' : ( $width <= 768 ? 'medium_large' : ( $width <= 1024 ? 'large' : 'full' ) );
	return wp_get_attachment_image_url( $id, $size ) ?: wp_get_attachment_url( $id );
}

function phloop_image_alt( $post ) {
	$alt = get_post_meta( get_post_thumbnail_id( $post ), '_wp_attachment_image_alt', true );
	return $alt ?: get_the_title( $post );
}

/** Shopify's default pagination window: first, last, current +/- 2, "…" for each gap. */
function phloop_paginate_parts( $current, $pages, $window = 3 ) {
	$parts = array();
	$gap   = false;
	for ( $p = 1; $p <= $pages; $p++ ) {
		if ( $p === $current ) {
			$parts[] = 'current';
		} elseif ( 1 === $p || $pages === $p ) {
			$parts[] = $p;
		} elseif ( $p <= $current - $window || $p >= $current + $window ) {
			if ( ! $gap ) {
				$parts[] = '…';
			}
			$gap = true;
			continue;
		} else {
			$parts[] = $p;
		}
		$gap = false;
	}
	return $parts;
}

/** Shopify paginates with ?page=N: 13 posts a page on the blog and tag pages. */
add_action( 'pre_get_posts', function ( $q ) {
	if ( is_admin() || ! $q->is_main_query() || ! ( $q->is_home() || $q->is_tag() ) ) {
		return;
	}
	$q->set( 'posts_per_page', 13 );
} );

/**
 * WordPress reads ?page=N as "part N of a multi-page post" and 404s the
 * blog. On the blog and tag pages it means the listing page, as on Shopify.
 */
add_filter( 'request', function ( $vars ) {
	$is_blog = ( isset( $vars['pagename'] ) && 'blogs/drops' === $vars['pagename'] ) || isset( $vars['tag'] );
	if ( $is_blog && isset( $vars['page'] ) ) {
		$n = absint( $vars['page'] );
		unset( $vars['page'] );
		if ( $n > 1 ) {
			$vars['paged'] = $n;
		}
	}
	return $vars;
} );

/** The ?page=N URLs are the canonical ones; WordPress must not rewrite them to /page/N. */
add_filter( 'redirect_canonical', function ( $redirect ) {
	return ( is_home() || is_tag() ) && isset( $_GET['page'] ) ? false : $redirect;
}, 20 );

/* Fixes grouped by area (QA ownership): each file is loaded if present. */
foreach ( array( 'seo-extra', 'commerce', 'frontend', 'hardening', 'performance' ) as $phloop_inc ) {
	if ( file_exists( __DIR__ . "/inc/$phloop_inc.php" ) ) {
		require_once __DIR__ . "/inc/$phloop_inc.php";
	}
}

/*
 * Block-editor global styles (theme.json presets) are printed by their own
 * hooks, not as an ordinary enqueued style, so the dequeue above misses them.
 * Only WooCommerce's block-based checkout and account pages use them (the
 * cart page is the live theme's own, parts/cart.php).
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( function_exists( 'is_cart' ) && ( is_checkout() || is_account_page() ) ) {
		return;
	}
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_global_styles' );
	remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );
	remove_action( 'wp_body_open', 'wp_global_styles_render_svg_filters' );
}, 1 );

/* ------------------------------------------------- no platform names */

/**
 * The stored live markup still carries the old platform's section wrappers
 * (shopify-section, shopify-policy) and a few source comments that name it.
 * Owner decision: the site does not mention it, in text or in source. The
 * renames are applied to the whole page, so markup, inline CSS and inline
 * scripts change together.
 */
function phloop_unbrand_html( $html ) {
	if ( false === stripos( $html, 'shopify' ) ) {
		return $html;
	}
	$html = str_replace( array( 'shopify-section', 'shopify-policy' ), array( 'phloop-section', 'phloop-policy' ), $html );
	if ( false === stripos( $html, 'shopify' ) ) {
		return $html;
	}
	// Simple lazy patterns only: a pattern that can backtrack hits PCRE's limit on
	// large pages (checkout), and a failed preg_* returns null - never blank a page.
	$drop = function ( $m ) {
		return false === stripos( $m[0], 'shopify' ) ? $m[0] : '';
	};
	$steps = array(
		// HTML comments
		function ( $h ) use ( $drop ) {
			return preg_replace_callback( '/<!--.*?-->/s', $drop, $h );
		},
		// CSS comments, inside <style> blocks only (in scripts "/*" can be part of code)
		function ( $h ) use ( $drop ) {
			return preg_replace_callback( '#(<style\b[^>]*>)(.*?)(</style>)#is', function ( $m ) use ( $drop ) {
				$css = preg_replace_callback( '#/\*.*?\*/#s', $drop, $m[2] );
				return $m[1] . ( null === $css ? $m[2] : $css ) . $m[3];
			}, $h );
		},
		// whole-line JS comments
		function ( $h ) {
			return preg_replace( '#^[ \t]*//[^\n]*shopify[^\n]*\n#mi', '', $h );
		},
	);
	foreach ( $steps as $step ) {
		$out = $step( $html );
		if ( is_string( $out ) ) {
			$html = $out;
		}
	}
	return $html;
}

add_action( 'template_redirect', function () {
	if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	ob_start( 'phloop_unbrand_html' );
}, 0 );
