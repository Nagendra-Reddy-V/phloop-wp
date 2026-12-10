<?php
/**
 * Imports data/*.json (the read-only Shopify export) into the local WordPress.
 * Idempotent: records are matched by their Shopify handle/path, so re-running
 * updates in place instead of duplicating.
 *
 *   php local/wp-cli.phar --allow-root --path=local/site eval-file tools/import/import.php [step ...]
 *
 * Steps: structure redirects product articles pages policies repair  (default: all)
 */

if ( ! defined( 'WP_CLI' ) ) {
	exit( "Run through wp-cli eval-file.\n" );
}

require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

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
	// Shopify size suffixes like _600x or _1200x630_crop_center before the extension.
	return preg_replace( '/_(\d+x\d*|\d*x\d+)(_crop_[a-z]+)?(?=\.[a-z]+$)/i', '', $src );
}

/** Download an image once (matched by source URL) and return the attachment id. */
function phloop_media( $src, $alt = '', $parent = 0 ) {
	$src = phloop_original_src( $src );
	if ( ! $src ) {
		return 0;
	}
	$existing = get_posts( array(
		'post_type'   => 'attachment',
		'post_status' => 'inherit',
		'fields'      => 'ids',
		'numberposts' => 1,
		'meta_key'    => '_phloop_source',
		'meta_value'  => $src,
	) );
	if ( $existing ) {
		$id = (int) $existing[0];
	} else {
		$id = media_sideload_image( $src, $parent, null, 'id' );
		if ( is_wp_error( $id ) ) {
			WP_CLI::warning( "image failed: $src (" . $id->get_error_message() . ')' );
			return 0;
		}
		update_post_meta( $id, '_phloop_source', $src );
	}
	if ( $alt !== '' ) {
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	}
	return $id;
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
	// Shopify <title> carries the " | PHLOOP"-style suffix the theme adds; store the bare title.
	$title = preg_replace( '/\s*[|–-]\s*PHLOOP\s*$/u', '', $row['seo_title'] ?? '' );
	update_post_meta( $id, '_phloop_seo_title', $title );
	update_post_meta( $id, '_phloop_seo_description', $row['seo_description'] ?? '' );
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
		$product->set_description( $p['body_html'] );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );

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
	$n = 0;
	foreach ( (array) phloop_data( 'articles' ) as $a ) {
		$existing = get_page_by_path( $a['handle'], OBJECT, 'post' );
		$data     = array_merge( array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => $a['handle'],
			'post_title'   => $a['title'],
			'post_content' => $a['body_html'],
			'post_excerpt' => $a['excerpt'] ?? '',
			'post_author'  => phloop_author( $a['author'] ?? '' ),
		), phloop_dates( $a['published_at'] ?? '' ) );
		if ( $existing ) {
			$data['ID'] = $existing->ID;
		}
		$id = wp_insert_post( wp_slash( $data ), true );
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
		if ( preg_match( '#-screen-repair-cost$#', $row['handle'] ) ) {
			continue; // built from repair data by the repair step
		}
		$id = phloop_page( ltrim( $row['path'], '/' ), $row['h1'] ?: ucwords( str_replace( '-', ' ', $row['handle'] ) ), array(
			'post_content'  => $row['main_html'],
			'page_template' => 'templates/shopify-markup.php',
		) );
		phloop_seo( $id, $row );
		$n++;
	}
	$home = phloop_data( 'home' );
	if ( $home ) {
		$id = phloop_page( 'home', 'Home', array(
			'post_content'  => $home['main_html'],
			'page_template' => 'templates/shopify-markup.php',
		) );
		phloop_seo( $id, $home );
	}
	WP_CLI::success( "$n pages + home" );
}

function phloop_step_policies() {
	foreach ( (array) phloop_data( 'policies' ) as $row ) {
		$id = phloop_page( ltrim( $row['path'], '/' ), $row['h1'] ?: ucwords( str_replace( '-', ' ', $row['handle'] ) ), array(
			'post_content'  => $row['main_html'],
			'page_template' => 'templates/shopify-markup.php',
		) );
		phloop_seo( $id, $row );
	}
	WP_CLI::success( 'policies' );
}

function phloop_step_repair() {
	$brands = (array) phloop_data( 'repair_brands' );
	$models = (array) phloop_data( 'repair_models' );
	update_option( 'phloop_repair_brands', $brands, false );
	foreach ( $brands as $b ) {
		$id = phloop_page( ltrim( $b['path'], '/' ), $b['h1'], array( 'page_template' => 'templates/repair-brand.php' ) );
		update_post_meta( $id, '_repair_brand_slug', $b['slug'] );
		phloop_seo( $id, $b );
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

/* ---------------------------------------------------------------- run */

$steps = $args ?: array( 'structure', 'redirects', 'product', 'articles', 'pages', 'policies', 'repair' );
foreach ( $steps as $step ) {
	$fn = "phloop_step_$step";
	if ( ! function_exists( $fn ) ) {
		WP_CLI::error( "unknown step: $step" );
	}
	$fn();
}
