<?php
/**
 * Plugin Name: PHLOOP content model
 * Description: Repair-cost models, and the SEO/summary/CTA fields that Shopify kept in metafields.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repair-cost data (Shopify metaobject "repair_model"): one record per phone model,
 * edited in wp-admin under "Repair models". Not public on its own; the brand pages
 * (/pages/{brand}-screen-repair-cost) and the all-brands table render it.
 */
add_action( 'init', function () {
	register_post_type( 'repair_model', array(
		'label'        => 'Repair models',
		'labels'       => array( 'singular_name' => 'Repair model', 'add_new_item' => 'Add repair model' ),
		'public'       => false,
		'show_ui'      => true,
		'show_in_rest' => true,
		'menu_icon'    => 'dashicons-smartphone',
		'supports'     => array( 'title', 'thumbnail', 'page-attributes', 'custom-fields' ),
	) );

	$text = array( 'type' => 'string', 'single' => true, 'show_in_rest' => true );
	foreach ( array( 'brand', 'brand_slug', 'model_slug', 'panel', 'new_price', 'detail', 'screen_cost', 'battery_cost',
		'back_glass_cost', 'charging_port_cost', 'camera_cost', 'motherboard_cost' ) as $key ) {
		register_post_meta( 'repair_model', $key, $text );
	}

	// SEO title/description: Shopify's global.title_tag / global.description_tag.
	foreach ( array( 'post', 'page', 'product' ) as $type ) {
		register_post_meta( $type, '_phloop_seo_title', $text );
		register_post_meta( $type, '_phloop_seo_description', $text );
	}
	// Blog post extras: custom.summary (list), custom.cta_heading / cta_heading_accent / cta_text.
	register_post_meta( 'post', '_phloop_summary', array( 'type' => 'array', 'single' => true ) );
	foreach ( array( '_phloop_cta_heading', '_phloop_cta_heading_accent', '_phloop_cta_text' ) as $key ) {
		register_post_meta( 'post', $key, $text );
	}
} );

/** All repair models, in brand order then model order. Cached per request. */
function phloop_repair_models( $brand_slug = '' ) {
	static $all = null;
	if ( null === $all ) {
		$all = array();
		$posts = get_posts( array(
			'post_type'   => 'repair_model',
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
		) );
		foreach ( $posts as $p ) {
			$row = array( 'id' => $p->ID, 'model' => $p->post_title );
			foreach ( get_post_meta( $p->ID ) as $k => $v ) {
				if ( $k[0] !== '_' ) {
					$row[ $k ] = $v[0];
				}
			}
			$row['image_id'] = get_post_thumbnail_id( $p );
			$all[]           = $row;
		}
	}
	if ( ! $brand_slug ) {
		return $all;
	}
	return array_values( array_filter( $all, fn( $m ) => ( $m['brand_slug'] ?? '' ) === $brand_slug ) );
}

/* ------------------------------------------------- wp-admin: what an edit changes on the site */

/**
 * Whether an item's page on the site is the stored copy of the live Shopify render, and
 * what kind: 'post' / 'product' (render from _phloop_snapshot), 'page' (its content IS the
 * stored HTML), 'text' (/pages/llms…, plain text), 'generated' (the blog index and the
 * shop page are built by the theme); '' for anything WordPress renders itself.
 */
function phloop_stored_layout( $post ) {
	$post = get_post( $post );
	if ( ! $post ) {
		return '';
	}
	if ( in_array( $post->post_type, array( 'post', 'product' ), true ) ) {
		return '' !== (string) get_post_meta( $post->ID, '_phloop_snapshot', true ) ? $post->post_type : '';
	}
	if ( 'page' !== $post->post_type ) {
		return '';
	}
	if ( function_exists( 'wc_get_page_id' ) ) {
		if ( in_array( $post->ID, array( wc_get_page_id( 'cart' ), wc_get_page_id( 'checkout' ), wc_get_page_id( 'myaccount' ) ), true ) ) {
			return '';
		}
		if ( wc_get_page_id( 'shop' ) === $post->ID ) {
			return 'generated';
		}
	}
	if ( (int) get_option( 'page_for_posts' ) === $post->ID ) {
		return 'generated';
	}
	if ( get_post_meta( $post->ID, '_phloop_raw', true ) ) {
		return 'text';
	}
	return '' !== (string) get_post_meta( $post->ID, '_phloop_seo_title', true ) ? 'page' : '';
}

/**
 * Stored-HTML pages open in the plain HTML editor. Saving them from the visual (classic or
 * block) editor rewrites the markup: tested on a copy of /pages/faq, one edit removed all 24
 * inline SVG icons and every itemprop/itemscope/itemtype (the FAQ structured data).
 */
add_filter( 'use_block_editor_for_post', function ( $use, $post ) {
	return in_array( phloop_stored_layout( $post ), array( 'page', 'text', 'generated' ), true ) ? false : $use;
}, 20, 2 );
add_filter( 'user_can_richedit', function ( $can ) {
	global $pagenow;
	if ( in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) && in_array( phloop_stored_layout( get_post() ), array( 'page', 'text', 'generated' ), true ) ) {
		return false;
	}
	return $can;
} );

/** One plain sentence per kind: what an edit here does, and does not, change on the site. */
function phloop_edit_notice( $kind ) {
	$seo = ' The browser title and search description are in the "PHLOOP SEO" box' . ( 'post' === $kind ? ' (under "Meta Boxes" at the bottom of the editor).' : '.' );
	$messages = array(
		'post'      => 'This article page still shows the layout copied from Shopify, so changes to the text, images, summary or call-to-action made here do not appear on it yet. The title, excerpt, featured image, date and tags made here do appear in the blog list (/blogs/drops) and on tag pages. Do not change the slug: it is the address Google knows.' . $seo,
		'product'   => 'Prices, SKUs, stock and variations edited here are what the cart and checkout charge. The product page itself still shows the layout copied from Shopify, including its prices, images and description, so it will not show a changed price until it is switched to live data. Do not change the slug.' . $seo,
		'page'      => 'This page is the HTML copied from the live Shopify page and is shown exactly as saved. It opens in the HTML editor on purpose: the visual editor strips icons and the FAQ/structured-data markup when it saves. Change only text between tags. The title above is only used inside wp-admin; the heading visitors see is in the HTML.' . $seo,
		'text'      => 'This page is plain text served as it is (for AI assistants and search tools). Edit it as text.',
		'generated' => 'This page is built by the theme. Editing its content here changes nothing on the site.',
		'repair'    => 'These records are a copy of the Shopify repair-cost data. The repair-cost pages on the site still show the tables copied from Shopify, so changes made here are not shown yet.',
	);
	return $messages[ $kind ] ?? '';
}

add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ! $screen ) {
		return;
	}
	$kind = '';
	if ( 'repair_model' === $screen->post_type && in_array( $screen->base, array( 'edit', 'post' ), true ) ) {
		$kind = 'repair';
	} elseif ( 'post' === $screen->base && ! $screen->is_block_editor() ) {
		$kind = phloop_stored_layout( get_post() );
	}
	if ( $kind && phloop_edit_notice( $kind ) ) {
		printf( '<div class="notice notice-info"><p><strong>PHLOOP:</strong> %s</p></div>', esc_html( phloop_edit_notice( $kind ) ) );
	}
} );

// The block editor (articles, repair models) does not print admin_notices: same text as an editor notice.
add_action( 'enqueue_block_editor_assets', function () {
	$post = get_post();
	$kind = $post && 'repair_model' === $post->post_type ? 'repair' : phloop_stored_layout( $post );
	if ( ! $kind || ! phloop_edit_notice( $kind ) ) {
		return;
	}
	wp_register_script( 'phloop-edit-notice', false, array( 'wp-data', 'wp-notices', 'wp-dom-ready' ), '1', true );
	wp_enqueue_script( 'phloop-edit-notice' );
	wp_add_inline_script( 'phloop-edit-notice', sprintf(
		'wp.domReady(function(){wp.data.dispatch("core/notices").createInfoNotice(%s,{id:"phloop-edit-notice",isDismissible:true});});',
		wp_json_encode( 'PHLOOP: ' . phloop_edit_notice( $kind ) )
	) );
} );

/* SEO title and description (shown in the <head> right away), editable per item. */
add_action( 'add_meta_boxes', function () {
	foreach ( array( 'post', 'page', 'product' ) as $type ) {
		add_meta_box( 'phloop-seo', 'PHLOOP SEO', 'phloop_seo_box', $type, 'normal', 'high' );
	}
} );

function phloop_seo_box( $post ) {
	wp_nonce_field( 'phloop_seo', 'phloop_seo_nonce' );
	$title = (string) get_post_meta( $post->ID, '_phloop_seo_title', true );
	$desc  = (string) get_post_meta( $post->ID, '_phloop_seo_description', true );
	?>
	<p><label for="phloop_seo_title"><strong>Browser title</strong> (the whole title, including " | PHLOOP"; empty = the item's title + " | PHLOOP")</label><br>
	<input type="text" class="widefat" id="phloop_seo_title" name="phloop_seo_title" value="<?php echo esc_attr( $title ); ?>"></p>
	<p><label for="phloop_seo_description"><strong>Search description</strong> (about 150-160 characters)</label><br>
	<textarea class="widefat" rows="3" id="phloop_seo_description" name="phloop_seo_description"><?php echo esc_textarea( $desc ); ?></textarea></p>
	<?php
}

add_action( 'save_post', function ( $post_id ) {
	if ( ! isset( $_POST['phloop_seo_nonce'], $_POST['phloop_seo_title'], $_POST['phloop_seo_description'] )
		|| ! wp_verify_nonce( sanitize_key( $_POST['phloop_seo_nonce'] ), 'phloop_seo' )
		|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id )
		|| ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	update_post_meta( $post_id, '_phloop_seo_title', sanitize_text_field( wp_unslash( $_POST['phloop_seo_title'] ) ) );
	update_post_meta( $post_id, '_phloop_seo_description', sanitize_textarea_field( wp_unslash( $_POST['phloop_seo_description'] ) ) );
} );

/* Repair models list: brand and the headline numbers next to each model. */
add_filter( 'manage_repair_model_posts_columns', function ( $cols ) {
	$date = $cols['date'] ?? null;
	unset( $cols['date'] );
	$cols += array( 'brand_slug' => 'Brand', 'panel' => 'Panel', 'new_price' => 'New price', 'screen_cost' => 'Screen cost' );
	if ( $date ) {
		$cols['date'] = $date;
	}
	return $cols;
} );
add_action( 'manage_repair_model_posts_custom_column', function ( $col, $id ) {
	if ( in_array( $col, array( 'brand_slug', 'panel', 'new_price', 'screen_cost' ), true ) ) {
		echo esc_html( (string) get_post_meta( $id, $col, true ) );
	}
}, 10, 2 );
