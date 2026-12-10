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

/**
 * The visitor's IP address. REMOTE_ADDR unless wp-config.php names the header a
 * trusted proxy in front of the site sets, e.g. behind Cloudflare:
 *   define( 'PHLOOP_CLIENT_IP_HEADER', 'HTTP_CF_CONNECTING_IP' );
 * Only set that when every request really comes through that proxy (the header
 * is otherwise forgeable).
 */
function phloop_client_ip() {
	$ip = $_SERVER['REMOTE_ADDR'] ?? '';
	if ( defined( 'PHLOOP_CLIENT_IP_HEADER' ) && ! empty( $_SERVER[ PHLOOP_CLIENT_IP_HEADER ] ) ) {
		$first = trim( explode( ',', (string) $_SERVER[ PHLOOP_CLIENT_IP_HEADER ] )[0] );
		$ip    = filter_var( $first, FILTER_VALIDATE_IP ) ? $first : $ip;
	}
	return (string) $ip;
}

/**
 * True when a browser says this POST came from another site (Origin header
 * present and not this site). Requests without Origin (old browsers, curl)
 * and "Origin: null" (sent by some privacy settings) are let through: this
 * stops ordinary cross-site form posts and fetches, not scripted clients.
 */
function phloop_is_cross_site_post() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || in_array( $_SERVER['HTTP_ORIGIN'] ?? '', array( '', 'null' ), true ) ) {
		return false;
	}
	$origin = strtolower( (string) wp_parse_url( (string) $_SERVER['HTTP_ORIGIN'], PHP_URL_HOST ) );
	$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	return ! in_array( $origin, array( $home, preg_replace( '/^www\./', '', $home ), 'www.' . preg_replace( '/^www\./', '', $home ) ), true );
}

add_action( 'wp_loaded', function () {
	$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
	if ( '/contact' !== untrailingslashit( (string) $path ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return;
	}
	if ( phloop_is_cross_site_post() ) {
		status_header( 403 );
		nocache_headers();
		exit( 'Forbidden' );
	}
	// Every field is a plain string from here on: arrays (contact[email][]=...) used to fatal.
	$str     = fn( $v ) => is_scalar( $v ) ? (string) $v : '';
	$type    = sanitize_key( $str( wp_unslash( $_POST['form_type'] ?? '' ) ) );
	$fields  = is_array( $_POST['contact'] ?? null ) ? wp_unslash( $_POST['contact'] ) : array();
	$email   = sanitize_email( $str( $fields['email'] ?? '' ) );
	$back    = wp_validate_redirect( wp_get_referer() ?: home_url( '/' ), home_url( '/' ) );
	$back    = remove_query_arg( array( 'contact_posted', 'customer_posted', 'form_error' ), strtok( $back, '#' ) );
	$anchor  = sanitize_html_class( $str( wp_unslash( $_POST['phloop_anchor'] ?? '' ) ) );
	$referer = (string) wp_get_referer();

	// The anchor comes from the action URL (/contact#ContactForm), which the
	// browser never sends; the theme script copies it into phloop_anchor.
	$done = function ( $arg ) use ( $back, $anchor ) {
		wp_safe_redirect( add_query_arg( $arg, 'true', $back ) . ( $anchor ? "#$anchor" : '' ), 302 );
		exit;
	};
	$thanks = 'customer' === $type ? 'customer_posted' : 'contact_posted';

	// Bots: a filled honeypot gets a quiet "thanks". Per address, the first 10
	// posts an hour are handled normally; the next 40 are still saved (so a
	// real message from a shared mobile/office IP is not lost) but flagged and
	// not emailed; beyond that they are dropped.
	$ip_key = 'phloop_form_' . md5( phloop_client_ip() );
	$count  = (int) get_transient( $ip_key );
	if ( '' !== $str( $_POST['phloop_hp'] ?? '' ) || $count >= 50 ) {
		$done( $thanks );
	}
	set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

	if ( ! in_array( $type, array( 'contact', 'customer' ), true ) || ! is_email( $email ) ) {
		wp_safe_redirect( add_query_arg( 'form_error', 'email', $back ) . ( $anchor ? "#$anchor" : '' ), 302 );
		exit;
	}

	// Real forms have a handful of short fields; cap what one post can store.
	$clean = array();
	foreach ( array_slice( $fields, 0, 20, true ) as $k => $v ) {
		$k = substr( sanitize_text_field( (string) $k ), 0, 40 );
		if ( '' !== $k ) {
			$clean[ $k ] = mb_substr( sanitize_textarea_field( $str( $v ) ), 0, 5000 );
		}
	}
	// Posts without the theme script's marker come from something that did not run the page.
	$suspect = $count >= 10 || '1' !== $str( $_POST['phloop_js'] ?? '' );
	$kind    = 'customer' === $type ? 'Newsletter' : ( sanitize_text_field( $clean['Form'] ?? '' ) ?: 'Contact' );
	$lines   = array();
	foreach ( $clean as $k => $v ) {
		$lines[] = ucfirst( $k ) . ': ' . $v;
	}
	$lines[] = 'Page: ' . $referer;

	wp_insert_post( array(
		'post_type'    => 'phloop_entry',
		'post_status'  => 'private',
		'post_title'   => ( $suspect ? '[Check] ' : '' ) . "$kind - $email",
		'post_content' => implode( "\n", $lines ),
		'meta_input'   => array(
			'form_type' => $type,
			'email'     => $email,
			'tags'      => $clean['tags'] ?? '',
			'page'      => $referer,
			'suspect'   => $suspect ? 1 : 0,
		),
	) );

	if ( ! $suspect ) {
		wp_mail(
			get_option( 'admin_email' ),
			"[PHLOOP] $kind from $email",
			implode( "\n", $lines ),
			array( 'Reply-To: ' . $email )
		);
	}

	$done( $thanks );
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
			var js = document.createElement('input'); js.type = 'hidden'; js.name = 'phloop_js'; js.value = '1'; f.appendChild(js);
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
