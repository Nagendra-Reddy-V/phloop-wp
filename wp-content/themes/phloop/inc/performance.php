<?php
/**
 * QA fixes: performance. Loaded by functions.php.
 *
 * - Right-sized images. The importer copied the full-size originals (theme
 *   assets and library images), while the live pages asked Shopify's CDN for
 *   resized copies (`_760x`, `&width=320`) and the CDN sent WebP. Here every
 *   <img> src/srcset, image preload and product-gallery URL that points at a
 *   theme asset or an upload is rewritten at output time to a resized WebP copy
 *   (made once with the WordPress image editor, kept in uploads/phloop-img/,
 *   named with a hash of the source so it can be cached for a year). Width,
 *   height, alt, loading, fetchpriority and sizes stay exactly as on live.
 *     srcset "url 760w" -> a 760 px copy        srcset "url 2x" -> 2 x width attr
 *     src               -> width attr x2 below 150 px, x1.5 below 400 px, else x1
 *   (about the widths the live Liquid asked for: logo 99 -> 200, avatars 36 -> 72,
 *   related posts 320 -> 480, cards 640 -> 640, product image 1100 -> 1100).
 *   Never upscaled.
 * - The LCP image is preloaded: the home hero preload gets the resized href plus
 *   imagesrcset/imagesizes (as on live); a page whose <main> has a
 *   fetchpriority="high" image gets a preload for it (live preloaded the product
 *   image); on collection pages the first product image is eager + high priority
 *   (live lazy-loaded it although it is the LCP element on mobile).
 * - The product page's variant data (#pdpData) still pointed at the live store's
 *   CDN (JSON-escaped URLs the importer did not localise), so the page loaded its
 *   main image from www.phloop.com and hid it until that loaded; those URLs now
 *   point at the local copy.
 * - WooCommerce's single-product script (and with it render-blocking jQuery +
 *   jquery-migrate) is not loaded on the product page: the page is the live
 *   snapshot, which has no WooCommerce gallery, tabs or review form.
 * - A missing file under /wp-content/ or /wp-includes/ gets a tiny 404 instead of
 *   a full WordPress 404 page (~165 KB of HTML per broken image).
 * - Speculative prefetch skips /cart, /checkout and /account (session pages).
 *
 * Switch off the image rewriting: add_filter( 'phloop_perf_images', '__return_false' );
 * Keep JPEG/PNG instead of WebP:  add_filter( 'phloop_perf_webp', '__return_false' );
 */

defined( 'ABSPATH' ) || exit;

/* ------------------------------------------------ static-file 404s */

/**
 * PHP's built-in server (and Hostinger's WordPress .htaccess) send a request for
 * a file that does not exist to WordPress, which renders the whole 404 page for
 * every broken <img>. Answer those with a few bytes instead.
 */
add_action( 'after_setup_theme', function () {
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( preg_match( '#^/wp-(?:content|includes)/.+\.(?:jpe?g|png|gif|webp|avif|svg|ico|css|js|map|woff2?|ttf|otf|eot|mp3|mp4|webm|pdf)$#i', $path ) ) {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'Not found';
		exit;
	}
}, 0 );

/* ------------------------------------------------ scripts */

/** The product page is the live snapshot: no WooCommerce gallery/tabs/reviews, so no jQuery. */
add_action( 'wp_enqueue_scripts', function () {
	if ( is_singular( 'product' ) && function_exists( 'phloop_snapshot' ) && null !== phloop_snapshot() ) {
		foreach ( array( 'wc-single-product', 'zoom', 'flexslider', 'photoswipe', 'photoswipe-ui-default', 'wc-zoom', 'wc-flexslider', 'wc-photoswipe', 'wc-photoswipe-ui-default', 'wc-add-to-cart-variation' ) as $h ) {
			wp_dequeue_script( $h );
		}
		foreach ( array( 'photoswipe', 'photoswipe-default-skin', 'wc-photoswipe', 'wc-photoswipe-default-skin' ) as $h ) {
			wp_dequeue_style( $h );
		}
	}
}, 110 );

/* WooCommerce's <noscript> gallery style has nothing to act on outside its own pages. */
add_action( 'wp', function () {
	if ( ! ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) ) {
		remove_action( 'wp_head', 'wc_gallery_noscript' );
	}
} );

/** No speculative prefetch of pages that depend on the session and are never cached. */
add_filter( 'wp_speculation_rules_href_exclude_paths', function ( $paths ) {
	return array_merge( (array) $paths, array( '/cart*', '/checkout*', '/account*', '/*.js', '/*.json' ) );
} );

/* ------------------------------------------------ right-sized images */

/** Front-end HTML pages whose images we rewrite (not WooCommerce's cart/checkout/account). */
function phloop_perf_should_buffer() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return false;
	}
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
		return false;
	}
	return (bool) apply_filters( 'phloop_perf_images', true );
}

add_action( 'template_redirect', function () {
	if ( phloop_perf_should_buffer() ) {
		ob_start( 'phloop_perf_filter_html' );
	}
}, 1000 );

/** Where resized copies live: uploads/phloop-img/ (writable on every host, not in git). */
function phloop_perf_dir() {
	static $dir = null;
	if ( null === $dir ) {
		$u   = wp_get_upload_dir();
		$dir = array( 'path' => $u['basedir'] . '/phloop-img', 'url' => $u['baseurl'] . '/phloop-img' );
	}
	return $dir;
}

/**
 * The source file behind a local image URL, or null: theme assets and uploads
 * only. For a WordPress intermediate size (name-768x432.jpg), the original upload.
 */
function phloop_perf_source( $url ) {
	$url  = html_entity_decode( (string) $url );
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( $host && wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) {
		return null;
	}
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( ! preg_match( '#^/wp-content/((?:themes/phloop/assets|uploads)/.+\.(?:jpe?g|png|webp))$#i', $path, $m )
		|| str_starts_with( $m[1], 'uploads/phloop-img/' ) ) {
		return null;
	}
	$rel  = rawurldecode( $m[1] );
	$file = WP_CONTENT_DIR . '/' . $rel;
	if ( str_starts_with( $rel, 'uploads/' ) ) {
		foreach ( array( '/-\d+x\d+(?=\.\w+$)/', '/-scaled(?=\.\w+$)/' ) as $suffix ) {
			$orig = preg_replace( $suffix, '', $file );
			if ( $orig !== $file && is_file( $orig ) ) {
				$file = $orig;
				$rel  = preg_replace( $suffix, '', $rel );
				break;
			}
		}
	}
	return is_file( $file ) ? array( 'file' => $file, 'rel' => $rel ) : null;
}

/** Pixel width of an image file (header read only, memoised). */
function phloop_perf_width( $file ) {
	static $cache = array();
	if ( ! isset( $cache[ $file ] ) ) {
		$size           = @getimagesize( $file ); // phpcs:ignore -- unreadable file -> 0
		$cache[ $file ] = $size ? (int) $size[0] : 0;
	}
	return $cache[ $file ];
}

/**
 * URL of a copy of the image at $url, $width px wide (never wider than the
 * source), made on first use. Falls back to $url when the image is not ours,
 * cannot be read, or this request already spent its resize budget.
 */
function phloop_perf_sized_url( $url, $width ) {
	static $made = 0, $started = null;
	$width = (int) $width;
	$src   = phloop_perf_source( $url );
	if ( ! $src || $width < 1 ) {
		return $url;
	}
	$full = phloop_perf_width( $src['file'] );
	if ( ! $full ) {
		return $url;
	}
	$ext  = strtolower( pathinfo( $src['file'], PATHINFO_EXTENSION ) );
	$webp = (bool) apply_filters( 'phloop_perf_webp', true ) && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	if ( $width >= $full * 0.92 ) {
		$width = $full; // within 8% of the original: not worth a resize, still worth WebP
		if ( ! $webp || 'webp' === $ext ) {
			return $url;
		}
	}
	$out_ext = $webp ? 'webp' : ( 'jpeg' === $ext ? 'jpg' : $ext );
	$hash    = substr( md5( filesize( $src['file'] ) . '|' . filemtime( $src['file'] ) ), 0, 8 );
	$rel     = str_starts_with( $src['rel'], 'uploads/' ) ? 'u/' . substr( $src['rel'], 8 ) : 't/' . basename( $src['rel'] );
	$rel     = preg_replace( '/\.\w+$/', '', $rel ) . "-{$width}w-$hash.$out_ext";
	$dir     = phloop_perf_dir();
	$dest    = $dir['path'] . '/' . $rel;

	if ( ! is_file( $dest ) ) {
		// Bounded work per request; anything left over is made on the next view.
		$started = $started ?? microtime( true );
		if ( $made >= 80 || microtime( true ) - $started > 10 ) {
			return $url;
		}
		$made++;
		if ( ! phloop_perf_make( $src['file'], $dest, $width, $full, $out_ext, $ext ) ) {
			return $url;
		}
	}
	$new = $dir['url'] . '/' . $rel;
	// Same form as the input: a root-relative URL stays root-relative.
	return str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? wp_make_link_relative( $new ) : $new;
}

/** Resize $file to $width px into $dest (written atomically). */
function phloop_perf_make( $file, $dest, $width, $full, $out_ext, $in_ext ) {
	if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
		return false;
	}
	$editor = wp_get_image_editor( $file );
	if ( is_wp_error( $editor ) ) {
		return false;
	}
	if ( $width < $full && is_wp_error( $editor->resize( $width, null, false ) ) ) {
		return false;
	}
	// Photos at 80 (about what Shopify's CDN sends); flat PNG artwork (logos) a little higher.
	$editor->set_quality( 'png' === $in_ext ? 88 : 80 );
	$mime  = array( 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png' )[ $out_ext ];
	$tmp   = preg_replace( '/\.\w+$/', '', $dest ) . '.tmp' . wp_rand( 100000, 999999 ) . '.' . $out_ext;
	$saved = $editor->save( $tmp, $mime );
	if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
		return false;
	}
	if ( ! @rename( $saved['path'], $dest ) ) { // phpcs:ignore -- another request may have won the race
		@unlink( $saved['path'] ); // phpcs:ignore
	}
	return is_file( $dest );
}

/** Width the live theme asked the CDN for, given the <img> width attribute. */
function phloop_perf_src_width( $attr_width ) {
	$w = (int) $attr_width;
	return $w < 150 ? 2 * $w : ( $w < 400 ? (int) round( 1.5 * $w ) : $w );
}

function phloop_perf_attr( $tag, $name ) {
	return preg_match( '/\s' . preg_quote( $name, '/' ) . '="([^"]*)"/i', $tag, $m ) ? $m[1] : null;
}

function phloop_perf_set_attr( $tag, $name, $value ) {
	$value = esc_attr( html_entity_decode( $value, ENT_QUOTES ) );
	if ( null !== phloop_perf_attr( $tag, $name ) ) {
		return preg_replace_callback( '/(\s' . preg_quote( $name, '/' ) . '=")[^"]*(")/i', fn( $m ) => $m[1] . $value . $m[2], $tag, 1 );
	}
	return preg_replace( '#\s*/?>$#', ' ' . $name . '="' . $value . '"$0', $tag, 1 );
}

/** A srcset with every local candidate swapped for its sized copy. */
function phloop_perf_srcset( $srcset, $attr_width ) {
	$out = array();
	foreach ( explode( ',', html_entity_decode( $srcset ) ) as $cand ) {
		$bits = preg_split( '/\s+/', trim( $cand ) );
		if ( ! $bits || '' === $bits[0] ) {
			continue;
		}
		$d = $bits[1] ?? '1x';
		if ( preg_match( '/^(\d+)w$/', $d, $m ) ) {
			$bits[0] = phloop_perf_sized_url( $bits[0], (int) $m[1] );
		} elseif ( preg_match( '/^([\d.]+)x$/', $d, $m ) && $attr_width > 0 ) {
			$bits[0] = phloop_perf_sized_url( $bits[0], (int) round( $attr_width * (float) $m[1] ) );
		}
		$out[] = implode( ' ', $bits );
	}
	return implode( ', ', $out );
}

/** The library image (by its Shopify source) behind a live-CDN URL left in the markup. */
function phloop_perf_live_to_local( $live_url ) {
	static $cache = array();
	$u = str_replace( array( '\\/', '\\u0026' ), array( '/', '&' ), $live_url );
	if ( ! preg_match( '#phloop\.com/cdn/shop/(files|articles|products|collections)/([^?"\s]+)#', $u, $m ) ) {
		return null;
	}
	$source = $m[1] . '/' . $m[2];
	if ( ! array_key_exists( $source, $cache ) ) {
		// The importer keys library images by their Shopify file: "files/x.png" (older imports: the full CDN URL).
		$ids              = get_posts( array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'fields'      => 'ids',
			'numberposts' => 1,
			'meta_query'  => array( array( // phpcs:ignore -- one lookup per image, product page only
				'key'     => '_phloop_source',
				'value'   => array( $source, 'https://cdn.shopify.com/s/files/1/0712/6764/7603/' . $source ),
				'compare' => 'IN',
			) ),
		) );
		$cache[ $source ] = $ids ? wp_make_link_relative( wp_get_attachment_url( $ids[0] ) ) : null;
	}
	if ( ! $cache[ $source ] ) {
		return null;
	}
	$width = preg_match( '/[?&]width=(\d+)/', $u, $w ) ? (int) $w[1] : 0;
	return $width ? phloop_perf_sized_url( $cache[ $source ], $width ) : $cache[ $source ];
}

/** Output-buffer callback: right-size images and preload the LCP image. */
function phloop_perf_filter_html( $html ) {
	if ( ! is_string( $html ) || false === stripos( $html, '<html' ) || false === stripos( $html, '</head>' ) ) {
		return $html;
	}
	try {
		return phloop_perf_rewrite( $html );
	} catch ( Throwable $e ) {
		return $html; // never break a page over an optimisation
	}
}

function phloop_perf_rewrite( $html ) {
	$main_at = strpos( $html, 'id="main-content"' );
	$lcp     = null;    // the first high-priority image inside <main>
	$by_src  = array(); // original src -> rewritten tag, to match preloads

	// Collection pages: the first product image is the LCP element on mobile.
	$is_collection = ( function_exists( 'is_shop' ) && is_shop() ) || is_tax( 'product_cat' );
	$eager_left    = $is_collection ? 1 : 0;

	// Script bodies are matched too, and handed back untouched: a JS template
	// such as '<img src="' + esc(logo) + '">' is not an image tag.
	$html = preg_replace_callback( '/<script\b[^>]*>.*?<\/script>|<img\b[^>]*>/is', function ( $m ) use ( $main_at, &$lcp, &$by_src, &$eager_left ) {
		$tag   = $m[0][0];
		if ( 0 === strncasecmp( $tag, '<script', 7 ) ) {
			return $tag;
		}
		$in    = false !== $main_at && $m[0][1] > $main_at;
		$src   = phloop_perf_attr( $tag, 'src' );
		$width = (int) phloop_perf_attr( $tag, 'width' );
		if ( $src && $width > 0 ) {
			$tag = phloop_perf_set_attr( $tag, 'src', phloop_perf_sized_url( $src, phloop_perf_src_width( $width ) ) );
		}
		$srcset = phloop_perf_attr( $tag, 'srcset' );
		if ( $srcset ) {
			$tag = phloop_perf_set_attr( $tag, 'srcset', phloop_perf_srcset( $srcset, $width ) );
		}
		if ( $in && $eager_left > 0 && 'lazy' === phloop_perf_attr( $tag, 'loading' ) ) {
			$eager_left--;
			$tag = phloop_perf_set_attr( $tag, 'loading', 'eager' );
			$tag = phloop_perf_set_attr( $tag, 'fetchpriority', 'high' );
		}
		if ( $in && ! $lcp && 'high' === phloop_perf_attr( $tag, 'fetchpriority' ) ) {
			$lcp = $tag;
		}
		if ( $src && ! isset( $by_src[ $src ] ) ) {
			$by_src[ $src ] = $tag;
		}
		return $tag;
	}, $html, -1, $count, PREG_OFFSET_CAPTURE );

	// Product gallery thumbnails: the main-image URL (live: &width=1100), the same copy as #pdpMain.
	$html = preg_replace_callback( '/\sdata-full="([^"]+)"/', function ( $m ) {
		return ' data-full="' . esc_attr( phloop_perf_sized_url( html_entity_decode( $m[1] ), 1100 ) ) . '"';
	}, $html );

	// Product variant data: live-CDN URLs (JSON-escaped) -> the local copy at the same width.
	$html = preg_replace_callback( '#(<script[^>]*\bid="pdpData"[^>]*>)(.*?)(</script>)#s', function ( $m ) {
		$json = preg_replace_callback( '#"((?:https?:)?\\\\?/\\\\?/(?:www\.)?phloop\.com\\\\?/cdn\\\\?/shop\\\\?/[^"]+)"#', function ( $u ) {
			$local = phloop_perf_live_to_local( $u[1] );
			return $local ? wp_json_encode( $local ) : $u[0];
		}, $m[2] );
		return $m[1] . $json . $m[3];
	}, $html );

	// Image preloads: the same URL and candidates as the image they preload.
	$preloaded = false;
	$html      = preg_replace_callback( '/<link\b[^>]*\brel="preload"[^>]*>/i', function ( $m ) use ( $by_src, &$preloaded ) {
		$tag = $m[0];
		if ( 'image' !== phloop_perf_attr( $tag, 'as' ) ) {
			return $tag;
		}
		$preloaded = true;
		$href      = wp_make_link_relative( html_entity_decode( (string) phloop_perf_attr( $tag, 'href' ) ) );
		foreach ( $by_src as $orig => $img ) {
			if ( wp_make_link_relative( html_entity_decode( $orig ) ) === $href ) {
				return phloop_perf_preload_tag( $img );
			}
		}
		return $tag;
	}, $html );

	if ( ! $preloaded && $lcp ) {
		// Next to the font preloads, ahead of the 89 KB of inline CSS.
		$head = substr( $html, 0, (int) stripos( $html, '</head>' ) );
		$font = preg_match_all( '/<link\b[^>]*\bas="font"[^>]*>/i', $head, $f, PREG_OFFSET_CAPTURE ) ? end( $f[0] ) : null;
		$at   = $font ? $font[1] + strlen( $font[0] ) : strlen( $head );
		$html = substr_replace( $html, "\n\t" . phloop_perf_preload_tag( $lcp ), $at, 0 );
	}
	return $html;
}

/** <link rel="preload" as="image"> for an <img> tag: its src, srcset and sizes. */
function phloop_perf_preload_tag( $img ) {
	$out    = '<link rel="preload" as="image" href="' . phloop_perf_attr( $img, 'src' ) . '"';
	$srcset = phloop_perf_attr( $img, 'srcset' );
	if ( $srcset ) {
		$out  .= ' imagesrcset="' . $srcset . '"';
		$sizes = phloop_perf_attr( $img, 'sizes' );
		$out  .= $sizes ? ' imagesizes="' . $sizes . '"' : '';
	}
	return $out . ' fetchpriority="high">';
}
