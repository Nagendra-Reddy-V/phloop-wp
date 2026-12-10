<?php
/**
 * Imports data/*.json (the read-only Shopify export) into the local WordPress.
 * Idempotent: records are matched by their Shopify handle/path, so re-running
 * updates in place instead of duplicating.
 *
 *   php local/wp-cli.phar --allow-root --path=local/site eval-file tools/import/import.php [step ...]
 *
 * Steps: structure redirects product articles pages policies collections repair snapshots lastmod fixes cleanup  (default: all)
 */

if ( ! defined( 'WP_CLI' ) ) {
	exit( "Run through wp-cli eval-file.\n" );
}

require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

// Shopify's file store for this shop (shop id 71267647603).
const PHLOOP_SHOPIFY_FILES = 'https://cdn.shopify.com/s/files/1/0712/6764/7603/';

// Importing is not editing: no revision per run (they piled up with every re-run and
// kept the pre-import Shopify URLs), and no pingback/enclosure jobs for the imported posts.
add_filter( 'wp_revisions_to_keep', '__return_zero' );
remove_action( 'publish_post', '_publish_post_hook', 5 );

function phloop_data( $name ) {
	// eval-file runs this file inside a function, so no globals: the root comes from run.sh.
	$file = ( getenv( 'PHLOOP_ROOT' ) ?: getcwd() ) . "/data/$name.json";
	if ( ! file_exists( $file ) ) {
		WP_CLI::warning( "data/$name.json not found, skipping" );
		return null;
	}
	return json_decode( file_get_contents( $file ), true );
}

/** Shopify CDN image URL without size/version parameters: the original file. */
function phloop_original_src( $src ) {
	if ( ! $src ) {
		return '';
	}
	if ( str_starts_with( $src, '//' ) ) {
		$src = 'https:' . $src;
	}
	$src = preg_replace( '/\?.*$/', '', $src );
	// Shopify's storefront CDN path on our own domain; the same files live on
	// cdn.shopify.com, which avoids loading the live store while importing.
	$src = preg_replace( '#^https?://(?:www\.)?phloop\.com/cdn/shop/(files|articles|products|collections)/#', PHLOOP_SHOPIFY_FILES . '$1/', $src );
	// Shopify size suffixes like _600x or _1200x630_crop_center before the extension.
	return preg_replace( '/_(\d+x\d*|\d*x\d+)(_crop_[a-z]+)?(?=\.[a-z]+$)/i', '', $src );
}

/**
 * The key an imported file is remembered by: its path in Shopify's file store
 * ("files/x.png", "articles/y.jpg"), so no Shopify CDN address stays in the database.
 */
function phloop_source_key( $src ) {
	return str_starts_with( $src, PHLOOP_SHOPIFY_FILES ) ? substr( $src, strlen( PHLOOP_SHOPIFY_FILES ) ) : $src;
}

/** Download an image once (matched by its Shopify file) and return the attachment id. */
function phloop_media( $src, $alt = '', $parent = 0 ) {
	$src = phloop_original_src( $src );
	if ( ! $src ) {
		return 0;
	}
	$key      = phloop_source_key( $src );
	$existing = array();
	foreach ( array_unique( array( $key, $src ) ) as $value ) { // $src: records from before the key was shortened
		$existing = get_posts( array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'fields'      => 'ids',
			'numberposts' => 1,
			'meta_key'    => '_phloop_source',
			'meta_value'  => $value,
		) );
		if ( $existing ) {
			break;
		}
	}
	if ( $existing ) {
		$id = (int) $existing[0];
		if ( get_post_meta( $id, '_phloop_source', true ) !== $key ) {
			update_post_meta( $id, '_phloop_source', $key );
		}
	} else {
		if ( preg_match( '/\.svg$/i', $src ) ) {
			// media_sideload_image() only takes raster images; our own logos are SVG.
			add_filter( 'upload_mimes', fn( $m ) => $m + array( 'svg' => 'image/svg+xml' ) );
			$tmp = download_url( $src );
			$id  = is_wp_error( $tmp ) ? $tmp : media_handle_sideload( array( 'name' => basename( $src ), 'tmp_name' => $tmp ), $parent, null, array( 'test_form' => false, 'test_type' => false ) );
		} else {
			$id = media_sideload_image( $src, $parent, null, 'id' );
		}
		if ( is_wp_error( $id ) ) {
			WP_CLI::warning( "image failed: $src (" . $id->get_error_message() . ')' );
			return 0;
		}
		update_post_meta( $id, '_phloop_source', $key );
	}
	delete_post_meta( $id, '_source_url' ); // set by media_sideload_image(); the Shopify CDN address
	if ( $alt !== '' && get_post_meta( $id, '_wp_attachment_image_alt', true ) !== $alt ) {
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	}
	return $id;
}

/** alt text of every <img> in some markup, keyed by the original file URL. */
function phloop_img_alts( $html ) {
	$alts = array();
	preg_match_all( '#<img\b[^>]*>#i', $html, $tags );
	foreach ( $tags[0] as $tag ) {
		if ( preg_match( '#\balt="([^"]+)"#i', $tag, $alt ) && preg_match( '#\bsrc="([^"]+)"#i', $tag, $src ) ) {
			$alts[ phloop_original_src( html_entity_decode( $src[1] ) ) ] = html_entity_decode( $alt[1], ENT_QUOTES );
		}
	}
	return $alts;
}

/**
 * Point Shopify-hosted URLs inside markup (or a JSON string) at this site:
 * media is copied into the library, theme assets map to the theme folder.
 * Root-relative by default so the content moves between hosts unchanged;
 * $absolute writes https://www.phloop.com/... for JSON-LD, which the theme
 * swaps for the running site's address at render time.
 */
function phloop_localize( $html, $parent = 0, $absolute = false ) {
	$prefix = $absolute ? 'https://www.phloop.com' : '';
	// URLs inside inline JSON (variant pickers, JSON-LD) are written with escaped
	// slashes and \u0026, which the patterns below would miss: unescape, localize,
	// escape again.
	$html = preg_replace_callback(
		'#(?:https?:)?\\\\/\\\\/(?:(?:www\.)?phloop\.com\\\\/cdn\\\\/shop|cdn\.shopify\.com\\\\/s\\\\/files\\\\/1\\\\/0712\\\\/6764\\\\/7603)\\\\/[^"\s]+#i',
		function ( $m ) use ( $parent, $absolute ) {
			$plain = str_replace( array( '\\/', '\\u0026' ), array( '/', '&' ), $m[0] );
			$local = phloop_localize( $plain, $parent, $absolute );
			return str_replace( array( '/', '&' ), array( '\\/', '\\u0026' ), $local );
		},
		$html
	);
	$alts   = phloop_img_alts( $html );
	$html   = preg_replace_callback(
		// The lookahead also allows the end of the string: og:image values are a bare URL.
		'#(?:https?:)?//(?:www\.)?phloop\.com/cdn/shop/t/\d+/assets/([^?"\'\s)]+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)(?:\?[^"\'\s)]*)?(?=["\'\s)]|$)#i',
		fn( $m ) => $prefix . '/wp-content/themes/phloop/assets/' . $m[1] . $m[2],
		$html
	);
	return preg_replace_callback(
		'#(?:https?:)?//(?:(?:www\.)?phloop\.com/cdn/shop|cdn\.shopify\.com/s/files/1/0712/6764/7603)/(?:files|articles|products|collections)/[^"\'\s)]+#i',
		function ( $m ) use ( $parent, $prefix, $alts ) {
			$url = html_entity_decode( $m[0] );
			$id  = phloop_media( $url, '', $parent );
			if ( ! $id ) {
				return $m[0];
			}
			// Content images keep the alt text the page gives them, in the media library too.
			$alt = $alts[ phloop_original_src( $url ) ] ?? '';
			if ( '' !== $alt && '' === (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
				update_post_meta( $id, '_wp_attachment_image_alt', $alt );
			}
			$size = 'full';
			if ( preg_match( '/[?&]width=(\d+)/', $url, $w ) ) {
				$w    = (int) $w[1];
				$size = $w <= 300 ? 'medium' : ( $w <= 768 ? 'medium_large' : ( $w <= 1024 ? 'large' : 'full' ) );
			}
			$src = wp_get_attachment_image_url( $id, $size ) ?: wp_get_attachment_url( $id );
			return $prefix . wp_make_link_relative( $src );
		},
		$html
	);
}

/**
 * JSON-LD is plain text, but Shopify filled some of it from HTML-escaped strings
 * ("Buyer&#39;s Guide", "iPhone &amp; Android", "&quot;PHLOOP&quot;"), which search
 * engines show literally. Decode every string value; the structure stays as captured.
 */
function phloop_ld_clean( $ld ) {
	if ( is_array( $ld ) ) {
		return array_map( 'phloop_ld_clean', $ld );
	}
	return is_string( $ld ) ? html_entity_decode( $ld, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $ld;
}

/** JSON-LD as stored in _phloop_json_ld: cleaned, Shopify URLs pointed here (absolute). */
function phloop_ld_json( $ld, $parent = 0 ) {
	return $ld ? phloop_localize( wp_json_encode( phloop_ld_clean( $ld ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $parent, true ) : '';
}

/** Head data captured from the live page: canonical, robots, og:image, JSON-LD. */
function phloop_import_head( $id, $row ) {
	update_post_meta( $id, '_phloop_robots', $row['robots'] ?? '' );
	update_post_meta( $id, '_phloop_og_image', phloop_localize( $row['og_image'] ?? '', $id, true ) );
	update_post_meta( $id, '_phloop_json_ld', wp_slash( phloop_ld_json( $row['json_ld'] ?? array(), $id ) ) );
}

/** Find or create a page at a path like "pages/faq"; returns its id. */
function phloop_page( $path, $title, $args = array() ) {
	$path   = trim( $path, '/' );
	$parts  = explode( '/', $path );
	$slug   = array_pop( $parts );
	$parent = $parts ? phloop_page( implode( '/', $parts ), ucfirst( end( $parts ) ) ) : 0;
	$page   = get_page_by_path( $path, OBJECT, 'page' );
	$data   = array_merge( array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => $slug,
		'post_title'  => $title,
		'post_parent' => $parent,
	), $args );
	if ( $page ) {
		$data['ID'] = $page->ID;
		if ( ! isset( $args['post_title'] ) && $page->post_title ) {
			unset( $data['post_title'] ); // keep an edited title
		}
		return wp_update_post( wp_slash( $data ) );
	}
	return wp_insert_post( wp_slash( $data ) );
}

function phloop_seo( $id, $row ) {
	// The full <title> exactly as the live page renders it, suffix included.
	update_post_meta( $id, '_phloop_seo_title', $row['seo_title'] ?? '' );
	update_post_meta( $id, '_phloop_seo_description', $row['seo_description'] ?? '' );
	phloop_import_head( $id, $row );
}

/** Shopify ISO time to the local/GMT pair WordPress stores. */
function phloop_dates( $iso ) {
	if ( ! $iso ) {
		return array();
	}
	$ts = strtotime( $iso );
	return array(
		'post_date'     => wp_date( 'Y-m-d H:i:s', $ts ),
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
	);
}

/* ---------------------------------------------------------------- steps */

function phloop_step_structure() {
	foreach ( array( 'pages' => 'Pages', 'policies' => 'Policies', 'blogs' => 'Blogs' ) as $slug => $title ) {
		phloop_page( $slug, $title, array( 'post_status' => 'publish' ) );
	}
	$drops = phloop_page( 'blogs/drops', 'Drops' );
	$all   = phloop_page( 'collections/all', 'Shop PHLOOP' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', phloop_page( 'home', 'Home' ) );
	update_option( 'page_for_posts', $drops );
	update_option( 'woocommerce_shop_page_id', $all );
	foreach ( array( 'cart' => 'Cart', 'checkout' => 'Checkout', 'account' => 'Account' ) as $slug => $title ) {
		$id = phloop_page( $slug, $title );
		update_option( "woocommerce_{$slug}_page_id" === 'woocommerce_account_page_id' ? 'woocommerce_myaccount_page_id' : "woocommerce_{$slug}_page_id", $id );
	}
	// Remove WordPress's and WooCommerce's sample content and their default pages
	// (the policies come from the Shopify export instead).
	foreach ( array( 'hello-world' => 'post', 'sample-page' => 'page', 'shop' => 'page', 'my-account' => 'page',
		'refund_returns' => 'page', 'privacy-policy' => 'page' ) as $slug => $type ) {
		$p = get_page_by_path( $slug, OBJECT, $type );
		if ( $p ) {
			wp_delete_post( $p->ID, true );
		}
	}
	// Shopify articles have no categories, but WordPress files every post under its default
	// one: call it after the blog instead of "Uncategorized".
	$cat = get_term( (int) get_option( 'default_category' ), 'category' );
	if ( $cat && ! is_wp_error( $cat ) && 'uncategorized' === $cat->slug ) {
		wp_update_term( $cat->term_id, 'category', array( 'name' => 'Drops', 'slug' => 'drops' ) );
	}
	// WordPress's privacy page and WooCommerce's returns page point at the Shopify policies.
	foreach ( array( 'wp_page_for_privacy_policy' => 'policies/privacy-policy', 'woocommerce_refund_returns_page_id' => 'policies/refund-policy' ) as $option => $path ) {
		$p = get_page_by_path( $path );
		if ( $p ) {
			update_option( $option, $p->ID );
		}
	}
	flush_rewrite_rules( false );
	WP_CLI::success( 'structure' );
}

function phloop_step_redirects() {
	$rows = phloop_data( 'redirects' );
	if ( null !== $rows ) {
		update_option( 'phloop_redirects', $rows, false );
		WP_CLI::success( count( $rows ) . ' redirects' );
	}
}

function phloop_step_product() {
	foreach ( (array) phloop_data( 'products' ) as $p ) {
		$existing = get_page_by_path( $p['handle'], OBJECT, 'product' );
		$product  = $existing ? wc_get_product( $existing->ID ) : new WC_Product_Variable();
		if ( ! $product instanceof WC_Product_Variable ) {
			$product = new WC_Product_Variable( $existing ? $existing->ID : 0 );
		}
		$product->set_name( $p['title'] );
		$product->set_slug( $p['handle'] );
		$product->set_description( phloop_localize( $p['body_html'] ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		// Its collections (product categories), so WooCommerce does not file it under "Uncategorized".
		$cats = array();
		foreach ( (array) phloop_data( 'collections' ) as $c ) {
			$t = 'all' === $c['handle'] ? null : get_term_by( 'slug', $c['handle'], 'product_cat' );
			if ( $t ) {
				$cats[] = $t->term_id;
			}
		}
		if ( $cats ) {
			$product->set_category_ids( $cats );
		}

		// Attributes from Shopify options (e.g. Material, Pack).
		$attrs = array();
		foreach ( $p['options'] as $i => $opt ) {
			$a = new WC_Product_Attribute();
			$a->set_name( $opt['name'] );
			$a->set_options( $opt['values'] );
			$a->set_position( $i );
			$a->set_visible( true );
			$a->set_variation( true );
			$attrs[] = $a;
		}
		$product->set_attributes( $attrs );
		$id = $product->save();

		// Images: first is the featured image, the rest the gallery.
		$img_ids = array();
		$by_shopify_image = array();
		foreach ( $p['images'] as $img ) {
			$aid = phloop_media( $img['src'], (string) ( $img['alt'] ?? '' ), $id );
			if ( $aid ) {
				$img_ids[]                       = $aid;
				$by_shopify_image[ $img['id'] ] = $aid;
			}
		}
		if ( $img_ids ) {
			$product->set_image_id( array_shift( $img_ids ) );
			$product->set_gallery_image_ids( $img_ids );
		}
		$product->save();

		// Variations, matched on their Shopify variant id.
		foreach ( $p['variants'] as $v ) {
			$found = get_posts( array(
				'post_type' => 'product_variation', 'post_parent' => $id, 'fields' => 'ids', 'numberposts' => 1,
				'post_status' => 'any', 'meta_key' => '_shopify_variant_id', 'meta_value' => (string) $v['id'],
			) );
			$var = new WC_Product_Variation( $found ? $found[0] : 0 );
			$var->set_parent_id( $id );
			$attributes = array();
			foreach ( $p['options'] as $i => $opt ) {
				$val = $v[ 'option' . ( $i + 1 ) ] ?? '';
				$attributes[ sanitize_title( $opt['name'] ) ] = $val;
			}
			$var->set_attributes( $attributes );
			$var->set_regular_price( (string) ( $v['compare_at_price'] ?: $v['price'] ) );
			if ( $v['compare_at_price'] && (float) $v['compare_at_price'] > (float) $v['price'] ) {
				$var->set_sale_price( (string) $v['price'] );
			} else {
				$var->set_sale_price( '' );
			}
			$var->set_sku( $v['sku'] ?: '' );
			$var->set_menu_order( (int) ( $v['position'] ?? 0 ) ); // Shopify's variant order, also in wp-admin
			$var->set_status( 'publish' );
			$var->set_manage_stock( false );
			$var->set_stock_status( 'instock' );
			if ( ! empty( $v['image_id'] ) && isset( $by_shopify_image[ $v['image_id'] ] ) ) {
				$var->set_image_id( $by_shopify_image[ $v['image_id'] ] );
			}
			if ( ! empty( $v['weight'] ) ) {
				$var->set_weight( (string) $v['weight'] );
			}
			$vid = $var->save();
			update_post_meta( $vid, '_shopify_variant_id', (string) $v['id'] );
		}
		WC_Product_Variable::sync( $id );
		update_post_meta( $id, '_shopify_product_id', (string) $p['id'] );
		phloop_seo( $id, $p );
		WP_CLI::success( "product {$p['handle']}: " . count( $p['variants'] ) . ' variants' );
	}
}

function phloop_step_articles() {
	$n        = 0;
	$excerpts = (array) phloop_data( 'excerpts' ); // Shopify article summaries (Admin API, read-only)
	foreach ( (array) phloop_data( 'articles' ) as $a ) {
		$existing = get_page_by_path( $a['handle'], OBJECT, 'post' );
		$data     = array_merge( array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'post_name'      => $a['handle'],
			'post_title'     => $a['title'],
			'post_excerpt'   => $excerpts[ $a['handle'] ] ?? ( $a['excerpt'] ?? '' ),
			'post_author'    => phloop_author( $a['author'] ?? '' ),
			'comment_status' => 'closed', // the Shopify blog has no comments
			'ping_status'    => 'closed',
		), phloop_dates( $a['published_at'] ?? '' ) );
		if ( $existing ) {
			$data['ID'] = $existing->ID;
		} else {
			$id = wp_insert_post( wp_slash( $data ), true ); // the id first: the body's images attach to it
			if ( is_wp_error( $id ) ) {
				WP_CLI::warning( "{$a['handle']}: " . $id->get_error_message() );
				continue;
			}
			$data['ID'] = $id;
		}
		// Never store the body with Shopify CDN addresses, not even for a moment.
		$data['post_content'] = phloop_localize( $a['body_html'], $data['ID'] );
		$id                   = wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			WP_CLI::warning( "{$a['handle']}: " . $id->get_error_message() );
			continue;
		}
		wp_set_post_tags( $id, $a['tags'] ?? array(), false );
		if ( ! empty( $a['image']['src'] ) ) {
			$aid = phloop_media( $a['image']['src'], $a['image']['alt'] ?? '', $id );
			if ( $aid ) {
				set_post_thumbnail( $id, $aid );
			}
		}
		phloop_seo( $id, $a );
		$minutes = (array) phloop_data( 'read_minutes' ); // "N min read" from the live blog listing
		if ( isset( $minutes[ $a['handle'] ] ) ) {
			update_post_meta( $id, '_phloop_read_minutes', (int) $minutes[ $a['handle'] ] );
		}
		update_post_meta( $id, '_phloop_summary', $a['summary_points'] ?? array() );
		foreach ( array( 'heading', 'heading_accent', 'text' ) as $k ) {
			update_post_meta( $id, "_phloop_cta_$k", $a['cta'][ $k ] ?? '' );
		}
		if ( ! empty( $a['updated_at'] ) ) {
			global $wpdb;
			$ts = strtotime( $a['updated_at'] );
			$wpdb->update( $wpdb->posts, array(
				'post_modified'     => wp_date( 'Y-m-d H:i:s', $ts ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
			), array( 'ID' => $id ) );
		}
		$n++;
	}
	WP_CLI::success( "$n articles" );
}

function phloop_author( $name ) {
	$name = $name ?: 'Nagendra R';
	$user = get_user_by( 'login', sanitize_user( strtolower( str_replace( ' ', '', $name ) ) ) );
	if ( ! $user ) {
		$id = wp_insert_user( array(
			'user_login'   => sanitize_user( strtolower( str_replace( ' ', '', $name ) ) ),
			'user_pass'    => wp_generate_password( 24 ),
			'display_name' => $name,
			'role'         => 'author',
		) );
		return is_wp_error( $id ) ? 1 : $id;
	}
	return $user->ID;
}

/** Marketing pages: their rendered Shopify markup, shown through the "Shopify markup" template. */
function phloop_step_pages() {
	$n = 0;
	foreach ( (array) phloop_data( 'pages' ) as $row ) {
		$id = phloop_page( ltrim( $row['path'], '/' ), $row['h1'] ?: ucwords( str_replace( '-', ' ', $row['handle'] ) ), array(
			'post_content'  => phloop_localize( $row['main_html'] ),
		) );
		phloop_seo( $id, $row );
		$n++;
	}
	$home = phloop_data( 'home' );
	if ( $home ) {
		$id = phloop_page( 'home', 'Home', array(
			'post_content'  => phloop_localize( $home['main_html'] ),
		) );
		phloop_seo( $id, $home );
	}
	WP_CLI::success( "$n pages + home" );
}

function phloop_step_policies() {
	foreach ( (array) phloop_data( 'policies' ) as $row ) {
		$id = phloop_page( ltrim( $row['path'], '/' ), $row['h1'] ?: ucwords( str_replace( '-', ' ', $row['handle'] ) ), array(
			'post_content'  => phloop_localize( $row['main_html'] ),
		) );
		phloop_seo( $id, $row );
	}
	WP_CLI::success( 'policies' );
}

/** Collections become WooCommerce product categories (except "all", which is the shop page). */
function phloop_step_collections() {
	$product = get_page_by_path( 'phloop-bracelet-phone-holder', OBJECT, 'product' );
	$tids    = array();
	foreach ( (array) phloop_data( 'collections' ) as $c ) {
		if ( 'all' === $c['handle'] ) {
			continue;
		}
		$term   = get_term_by( 'slug', $c['handle'], 'product_cat' );
		$tid    = $term ? $term->term_id : wp_insert_term( $c['h1'] ?: $c['handle'], 'product_cat', array( 'slug' => $c['handle'] ) )['term_id'];
		$tids[] = (int) $tid;
		update_term_meta( $tid, '_phloop_seo_title', $c['seo_title'] ?? '' );
		update_term_meta( $tid, '_phloop_seo_description', $c['seo_description'] ?? '' );
	}
	if ( $product && $tids ) {
		// Exactly the Shopify collections: replaces WooCommerce's default "Uncategorized".
		wp_set_object_terms( $product->ID, $tids, 'product_cat', false );
	}
	// New products go to the store's own collection; WooCommerce's empty "Uncategorized"
	// category (and its /collections/uncategorized archive, not a Shopify URL) goes.
	$uncat = get_term_by( 'slug', 'uncategorized', 'product_cat' );
	if ( $tids && $uncat ) {
		update_option( 'default_product_cat', $tids[0] );
		if ( 0 === (int) $uncat->count ) {
			wp_delete_term( $uncat->term_id, 'product_cat' );
		}
	}
	WP_CLI::success( 'collections' );
}

/** The WordPress post id (or product category term) behind a Shopify path. */
function phloop_object_for_path( $path ) {
	$slug = basename( $path );
	if ( '/' === $path ) {
		return array( (int) get_option( 'page_on_front' ), null );
	}
	if ( str_starts_with( $path, '/products/' ) ) {
		return array( (int) ( get_page_by_path( $slug, OBJECT, 'product' )->ID ?? 0 ), null );
	}
	if ( str_starts_with( $path, '/blogs/drops/' ) ) {
		return array( (int) ( get_page_by_path( $slug, OBJECT, 'post' )->ID ?? 0 ), null );
	}
	if ( '/blogs/drops' === $path ) {
		return array( (int) get_option( 'page_for_posts' ), null );
	}
	if ( '/collections/all' === $path ) {
		return array( (int) wc_get_page_id( 'shop' ), null );
	}
	if ( str_starts_with( $path, '/collections/' ) ) {
		return array( 0, get_term_by( 'slug', $slug, 'product_cat' ) ?: null );
	}
	return array( (int) ( get_page_by_path( ltrim( $path, '/' ) )->ID ?? 0 ), null );
}

/** Last-modified dates from the live sitemaps, so launch does not mark every page as changed. */
function phloop_step_lastmod() {
	global $wpdb;
	$n = 0;
	foreach ( (array) phloop_data( 'lastmod' ) as $path => $iso ) {
		list( $id, $term ) = phloop_object_for_path( $path );
		if ( $term ) {
			update_term_meta( $term->term_id, '_phloop_lastmod', $iso ); // terms have no modified date
			$n++;
			continue;
		}
		if ( ! $id ) {
			continue;
		}
		$ts = strtotime( $iso );
		$wpdb->update( $wpdb->posts, array(
			'post_modified'     => wp_date( 'Y-m-d H:i:s', $ts ),
			'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
		), array( 'ID' => $id ) );
		update_post_meta( $id, '_phloop_imported_gmt', gmdate( 'Y-m-d H:i:s', $ts ) ); // later edits recompute derived values
		clean_post_cache( $id );
		$n++;
	}
	WP_CLI::success( "$n last-modified dates" );
}

/**
 * The rendered live <main> of every page (data/snapshots.json). Pages,
 * policies and home keep it as their content; posts, the product and
 * collections keep it as a baseline layer the theme shows until their PHP
 * template is switched on.
 */
function phloop_step_snapshots() {
	$snaps = (array) phloop_data( 'snapshots' );
	$n     = 0;
	foreach ( $snaps as $path => $row ) {
		list( $id, $term ) = phloop_object_for_path( $path );
		if ( $term ) {
			update_term_meta( $term->term_id, '_phloop_snapshot', wp_slash( phloop_localize( $row['main_html'] ) ) );
			update_term_meta( $term->term_id, '_phloop_json_ld', wp_slash( phloop_ld_json( $row['json_ld'] ?? array() ) ) );
			update_term_meta( $term->term_id, '_phloop_robots', $row['robots'] ?? '' );
			$n++;
			continue;
		}
		if ( ! $id ) {
			WP_CLI::warning( "no WordPress object for $path" );
			continue;
		}
		if ( isset( $row['raw'] ) ) {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $row['raw'] ) ) );
			update_post_meta( $id, '_phloop_raw', 1 );
			$n++;
			continue;
		}
		$html = phloop_localize( $row['main_html'], $id );
		if ( in_array( get_post_type( $id ), array( 'page' ), true ) && (int) wc_get_page_id( 'shop' ) !== $id ) {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $html ) ) );
		} else {
			update_post_meta( $id, '_phloop_snapshot', wp_slash( $html ) );
		}
		phloop_seo( $id, $row );
		$n++;
	}
	WP_CLI::success( "$n snapshots" );
}

function phloop_step_repair() {
	$brands = (array) phloop_data( 'repair_brands' );
	$models = (array) phloop_data( 'repair_models' );
	// The brand rows keep their head data too: point its Shopify URLs here like everywhere else.
	update_option( 'phloop_repair_brands', array_map( function ( $b ) {
		$b['og_image'] = phloop_localize( $b['og_image'] ?? '', 0, true );
		$b['json_ld']  = json_decode( phloop_ld_json( $b['json_ld'] ?? array() ) ?: '[]', true );
		return $b;
	}, $brands ), false );
	foreach ( $brands as $b ) {
		$id = phloop_page( ltrim( $b['path'], '/' ), $b['h1'] );
		update_post_meta( $id, '_repair_brand_slug', $b['slug'] );
	}
	$order = 0;
	foreach ( $models as $m ) {
		$found = get_posts( array(
			'post_type' => 'repair_model', 'fields' => 'ids', 'numberposts' => 1, 'post_status' => 'any',
			'meta_key' => 'model_slug', 'meta_value' => $m['model_slug'],
		) );
		$id = wp_insert_post( array(
			'ID'          => $found ? $found[0] : 0,
			'post_type'   => 'repair_model',
			'post_status' => 'publish',
			'post_title'  => $m['model'],
			'menu_order'  => $order++,
		) );
		foreach ( array( 'brand_slug', 'model_slug', 'panel', 'new_price', 'detail', 'screen_cost', 'battery_cost',
			'back_glass_cost', 'charging_port_cost', 'camera_cost', 'motherboard_cost' ) as $k ) {
			update_post_meta( $id, $k, $m[ $k ] ?? '' );
		}
		if ( ! empty( $m['image']['src'] ) ) {
			$aid = phloop_media( $m['image']['src'], $m['image']['alt'] ?? $m['model'], $id );
			if ( $aid ) {
				set_post_thumbnail( $id, $aid );
			}
		}
	}
	WP_CLI::success( count( $brands ) . ' repair brands, ' . count( $models ) . ' models' );
}

/**
 * Revisions the importer itself made (author 0 = WP-CLI) before it stopped making them:
 * hundreds of copies of every post and page, holding the pre-import Shopify URLs.
 * Revisions saved by a person in wp-admin have an author and are kept.
 */
function phloop_step_cleanup() {
	global $wpdb;
	$ids = $wpdb->get_col( "SELECT r.ID FROM {$wpdb->posts} r JOIN {$wpdb->posts} p ON p.ID = r.post_parent
		WHERE r.post_type = 'revision' AND r.post_author = 0 AND p.post_type IN ('post', 'page')" );
	foreach ( $ids as $id ) {
		wp_delete_post_revision( (int) $id );
	}
	WP_CLI::success( count( $ids ) . ' import revisions removed' );
}

/**
 * Owner-approved text changes on top of the export (data/content_fixes.json):
 * ₹ for prices, no platform names, the rewritten privacy-policy sections.
 * Applied to page/post content, the stored live render, SEO meta and schema,
 * and collection renders. Dates are left alone. Re-running changes nothing.
 */
function phloop_fix_rupees( $n ) {
	$int = number_format( $n, 0, '.', '' );
	return '₹' . ( strlen( $int ) > 3 ? preg_replace( '/\B(?=(\d{2})+(?!\d))/', ',', substr( $int, 0, -3 ) ) . ',' . substr( $int, -3 ) : $int );
}

function phloop_apply_fix( $rule, $text ) {
	if ( empty( $rule['regex'] ) ) {
		return str_replace( $rule['find'], $rule['replace'], $text );
	}
	if ( 'rupee' === $rule['replace'] ) {
		return preg_replace_callback( $rule['find'], function ( $m ) {
			return phloop_fix_rupees( (float) str_replace( ',', '', $m[1] ) );
		}, $text );
	}
	return preg_replace( $rule['find'], $rule['replace'], $text );
}

function phloop_apply_fixes( $rules, $slug, $text ) {
	foreach ( $rules as $r ) {
		if ( empty( $r['only'] ) || in_array( $slug, $r['only'], true ) ) {
			$text = phloop_apply_fix( $r, $text );
		}
	}
	return $text;
}

function phloop_step_fixes() {
	global $wpdb;
	$rules   = phloop_data( 'content_fixes' )['rules'] ?? array();
	$keys    = array( '_phloop_snapshot', '_phloop_json_ld', '_phloop_seo_description', '_phloop_seo_title' );
	$changed = 0;
	$posts   = $wpdb->get_results( "SELECT ID, post_name, post_content FROM {$wpdb->posts} WHERE post_type IN ('post','page','product') AND post_status IN ('publish','private','draft')" );
	foreach ( $posts as $p ) {
		$new = phloop_apply_fixes( $rules, $p->post_name, $p->post_content );
		if ( $new !== $p->post_content ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $p->ID ) );
			clean_post_cache( $p->ID );
			WP_CLI::log( "fixed content: $p->post_name" );
			++$changed;
		}
		foreach ( $keys as $k ) {
			$old = get_post_meta( $p->ID, $k, true );
			if ( is_string( $old ) && '' !== $old && ( $val = phloop_apply_fixes( $rules, $p->post_name, $old ) ) !== $old ) {
				update_post_meta( $p->ID, $k, wp_slash( $val ) );
				WP_CLI::log( "fixed $k: $p->post_name" );
				++$changed;
			}
		}
	}
	foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ) as $t ) {
		foreach ( $keys as $k ) {
			$old = get_term_meta( $t->term_id, $k, true );
			if ( is_string( $old ) && '' !== $old && ( $val = phloop_apply_fixes( $rules, $t->slug, $old ) ) !== $old ) {
				update_term_meta( $t->term_id, $k, wp_slash( $val ) );
				WP_CLI::log( "fixed $k: collection $t->slug" );
				++$changed;
			}
		}
	}
	WP_CLI::success( "$changed fields changed by " . count( $rules ) . ' content rules' );
}

/* ---------------------------------------------------------------- run */

$steps = $args ?: array( 'structure', 'redirects', 'product', 'articles', 'pages', 'policies', 'collections', 'repair', 'snapshots', 'lastmod', 'fixes', 'cleanup' );
foreach ( $steps as $step ) {
	$fn = "phloop_step_$step";
	if ( ! function_exists( $fn ) ) {
		WP_CLI::error( "unknown step: $step" );
	}
	$fn();
}
