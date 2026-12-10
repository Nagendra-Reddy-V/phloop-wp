<?php
/**
 * Plugin Name: PHLOOP forms
 * Description: Takes the Shopify-style form posts to /contact (contact form,
 * moment stories, newsletter and repair-page sign-ups), keeps each one under
 * Form entries in the admin, emails the shop, and sends the visitor back the
 * way Shopify did (?contact_posted=true or ?customer_posted=true, plus the
 * form's #anchor) so the page can show its thank-you line.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	register_post_type( 'phloop_entry', array(
		'labels'          => array( 'name' => 'Form entries', 'singular_name' => 'Form entry' ),
		'public'          => false,
		'show_ui'         => true,
		'menu_icon'       => 'dashicons-email-alt',
		'supports'        => array( 'title', 'editor', 'custom-fields' ),
		'capability_type' => 'post',
		'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
		'map_meta_cap'    => true,
	) );
} );

add_action( 'wp_loaded', function () {
	$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	if ( '/contact' !== untrailingslashit( $path ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return;
	}
	$type    = sanitize_key( wp_unslash( $_POST['form_type'] ?? '' ) );
	$fields  = is_array( $_POST['contact'] ?? null ) ? wp_unslash( $_POST['contact'] ) : array();
	$email   = sanitize_email( $fields['email'] ?? '' );
	$back    = wp_validate_redirect( wp_get_referer() ?: home_url( '/' ), home_url( '/' ) );
	$back    = remove_query_arg( array( 'contact_posted', 'customer_posted', 'form_error' ), strtok( $back, '#' ) );
	$anchor  = sanitize_html_class( wp_unslash( $_POST['phloop_anchor'] ?? '' ) );
	$referer = wp_get_referer();

	// The anchor comes from the action URL (/contact#ContactForm), which the
	// browser never sends; the theme script copies it into phloop_anchor.
	$done = function ( $arg ) use ( $back, $anchor ) {
		wp_safe_redirect( add_query_arg( $arg, 'true', $back ) . ( $anchor ? "#$anchor" : '' ), 302 );
		exit;
	};

	// Bots: a filled honeypot or a burst from one address gets a quiet "thanks".
	$ip_key = 'phloop_form_' . md5( $_SERVER['REMOTE_ADDR'] ?? '' );
	$count  = (int) get_transient( $ip_key );
	if ( ! empty( $_POST['phloop_hp'] ) || $count >= 10 ) {
		$done( 'customer' === $type ? 'customer_posted' : 'contact_posted' );
	}
	set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

	if ( ! in_array( $type, array( 'contact', 'customer' ), true ) || ! is_email( $email ) ) {
		wp_safe_redirect( add_query_arg( 'form_error', 'email', $back ) . ( $anchor ? "#$anchor" : '' ), 302 );
		exit;
	}

	$clean = array();
	foreach ( $fields as $k => $v ) {
		$clean[ sanitize_text_field( $k ) ] = is_array( $v ) ? '' : sanitize_textarea_field( $v );
	}
	$kind  = 'customer' === $type ? 'Newsletter' : ( $clean['Form'] ?? 'Contact' );
	$lines = array();
	foreach ( $clean as $k => $v ) {
		$lines[] = ucfirst( $k ) . ': ' . $v;
	}
	$lines[] = 'Page: ' . $referer;

	wp_insert_post( array(
		'post_type'    => 'phloop_entry',
		'post_status'  => 'private',
		'post_title'   => "$kind - $email",
		'post_content' => implode( "\n", $lines ),
		'meta_input'   => array(
			'form_type' => $type,
			'email'     => $email,
			'tags'      => $clean['tags'] ?? '',
			'page'      => $referer,
		),
	) );

	wp_mail(
		get_option( 'admin_email' ),
		"[PHLOOP] $kind from $email",
		implode( "\n", $lines ),
		array( 'Reply-To: ' . $email )
	);

	$done( 'customer' === $type ? 'customer_posted' : 'contact_posted' );
}, 1 );

/**
 * Thank-you lines, as each Liquid form printed them after a successful post,
 * and the bits of plumbing the static markup needs: the #anchor carried into
 * the post, and a hidden honeypot field.
 */
add_action( 'wp_footer', function () {
	?>
	<script>
	(function () {
		var forms = document.querySelectorAll('form[action^="/contact"]');
		forms.forEach(function (f) {
			var a = (f.getAttribute('action').split('#')[1] || f.id || '');
			var h = document.createElement('input'); h.type = 'hidden'; h.name = 'phloop_anchor'; h.value = a; f.appendChild(h);
			var hp = document.createElement('input'); hp.type = 'text'; hp.name = 'phloop_hp'; hp.tabIndex = -1; hp.autocomplete = 'off';
			hp.setAttribute('aria-hidden', 'true'); hp.style.cssText = 'position:absolute;left:-9999px;width:1px;height:1px;opacity:0'; f.appendChild(hp);
		});
		var q = location.search, id = location.hash.slice(1);
		if (!id || !/(contact|customer)_posted=true/.test(q)) return;
		var f = document.getElementById(id);
		if (!f) return;
		var msgs = {
			'ContactForm': ['div', '', "Thanks for reaching out! We'll get back to you as soon as possible.", 'background:#022b17;border:1px solid #10b981;padding:var(--space-md);border-radius:var(--radius-md);color:#10b981;text-align:center;margin-bottom:var(--space-lg);'],
			'MomentForm': ['p', '', 'Thanks for sharing your moment!', 'background:#022b17;border:1px solid #10b981;padding:var(--space-md);border-radius:var(--radius-md);color:#10b981;text-align:center;'],
			'blog-newsletter': ['span', 'phblog__news-success', 'You are in. Thanks for subscribing!'],
			'article-newsletter': ['span', 'phart__news-success', 'You are in. Thanks for subscribing!'],
			'article-newsletter-rail': ['span', 'phart__news-success', 'You are in. Thanks!'],
			'rbrand-capture': ['span', 'rbrand__capture-ok', 'Done. One note, nothing more.']
		};
		var m = msgs[id] || ['p', '', 'Thank you!'];
		var el = document.createElement(m[0]);
		if (m[1]) el.className = m[1];
		if (m[3]) el.style.cssText = m[3];
		el.setAttribute('role', 'status');
		el.textContent = m[2];
		if (id === 'ContactForm') { f.insertBefore(el, f.firstChild); f.querySelectorAll('input:not([type=hidden]),textarea,button').forEach(function (x) { x.disabled = true; }); }
		else { Array.prototype.slice.call(f.children).forEach(function (c) { if (c.type !== 'hidden') c.remove(); }); f.appendChild(el); }
	})();
	</script>
	<?php
}, 30 );
