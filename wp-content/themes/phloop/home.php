<?php
/**
 * /blogs/drops and /blogs/drops/tagged/{tag}: port of sections/main-blog.liquid.
 * 13 posts a page, the first lifted into the lead card, Shopify's ?page=N
 * pagination and the Blog JSON-LD. The hero and styles are the live render
 * (parts/blog-top.html).
 */
defined( 'ABSPATH' ) || exit;

global $wp_query;
$phloop_current = max( 1, (int) get_query_var( 'paged' ) );
$phloop_pages   = (int) $wp_query->max_num_pages;
$phloop_base    = is_tag() ? untrailingslashit( wp_make_link_relative( get_tag_link( get_queried_object_id() ) ) ) : '/blogs/drops';
$phloop_posts   = $wp_query->posts;

$phloop_book = '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>';

get_header();
echo phloop_part( 'blog-top.html' ); // phpcs:ignore -- live hero markup

if ( ! $phloop_posts ) {
	echo '<p class="phblog__empty">No articles yet. Check back soon.</p>';
} else {
	$f     = $phloop_posts[0];
	$url   = esc_url( wp_make_link_relative( get_permalink( $f ) ) );
	$tags  = wp_get_post_tags( $f->ID, array( 'fields' => 'names', 'orderby' => 'term_order' ) );
	$first = 1 === $phloop_current;
	?>
<article class="phblog__featured">
<div class="phblog__featured-media"><?php if ( has_post_thumbnail( $f ) ) : ?><a href="<?php echo $url; ?>"><img alt="<?php echo esc_attr( phloop_image_alt( $f ) ); ?>" decoding="<?php echo $first ? 'sync' : 'async'; ?>"<?php echo $first ? ' fetchpriority="high"' : ''; ?> height="619" loading="<?php echo $first ? 'eager' : 'lazy'; ?>" src="<?php echo esc_url( phloop_image_url( $f, 900 ) ); ?>" width="900"/></a><?php else : ?><a class="phblog__featured-media-fallback" href="<?php echo $url; ?>"><svg fill="none" height="64" stroke="currentColor" stroke-width="1.2" viewBox="0 0 24 24" width="64"><?php echo $phloop_book; // phpcs:ignore ?></svg></a><?php endif; ?></div>
<div class="phblog__featured-body">
<span class="phblog__featured-flag"><?php echo esc_html( $first ? 'Featured' : ( $tags[0] ?? 'Keep reading' ) ); ?></span>
<h2 class="phblog__featured-title"><a href="<?php echo $url; ?>"><?php echo esc_html( $f->post_title ); ?></a></h2>
<div class="phblog__meta">
<span><?php echo esc_html( get_the_date( 'M d, Y', $f ) ); ?></span><span><?php echo (int) phloop_read_minutes( $f ); ?> min read</span>
</div>
<p class="phblog__featured-excerpt"><?php echo esc_html( phloop_truncate_words( $f, 36 ) ); ?></p>
<a class="phblog__readmore" href="<?php echo $url; ?>">Read the guide
                <svg fill="none" height="16" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" viewBox="0 0 24 24" width="16"><line x1="5" x2="19" y1="12" y2="12"></line><polyline points="12 5 19 12 12 19"></polyline></svg>
</a>
</div>
</article>
<h2 class="phblog__grid-title"><?php echo $first ? 'Latest <em>articles</em>' : 'More <em>articles</em>'; ?></h2>
<div class="phblog__grid">
	<?php
	foreach ( array_slice( $phloop_posts, 1 ) as $a ) {
		$url  = esc_url( wp_make_link_relative( get_permalink( $a ) ) );
		$tags = wp_get_post_tags( $a->ID, array( 'fields' => 'names', 'orderby' => 'term_order' ) );
		?>
<article class="phblog__card">
<a aria-label="<?php echo esc_attr( $a->post_title ); ?>" class="phblog__card-media" href="<?php echo $url; ?>"><?php if ( has_post_thumbnail( $a ) ) : ?><img alt="<?php echo esc_attr( phloop_image_alt( $a ) ); ?>" decoding="async" height="400" loading="lazy" src="<?php echo esc_url( phloop_image_url( $a, 640 ) ); ?>" width="640"/><?php else : ?><span class="phblog__card-media-fallback"><svg fill="none" height="48" stroke="currentColor" stroke-width="1.2" viewBox="0 0 24 24" width="48"><?php echo $phloop_book; // phpcs:ignore ?></svg></span><?php endif; ?></a>
<div class="phblog__card-body"><?php if ( $tags ) : ?><span class="phblog__card-tag"><?php echo esc_html( $tags[0] ); ?></span><?php endif; ?><h3 class="phblog__card-title"><a href="<?php echo $url; ?>"><?php echo esc_html( $a->post_title ); ?></a></h3>
<p class="phblog__card-excerpt"><?php echo esc_html( phloop_truncate_words( $a, 22 ) ); ?></p>
<div class="phblog__card-foot">
<span><?php echo esc_html( get_the_date( 'M d, Y', $a ) ); ?></span><span><?php echo (int) phloop_read_minutes( $a ); ?> min read</span>
</div>
</div>
</article>
		<?php
	}
	echo "</div>\n";
}

if ( $phloop_pages > 1 ) {
	echo '<nav aria-label="Blog pagination" class="phblog__pagination">';
	foreach ( phloop_paginate_parts( $phloop_current, $phloop_pages ) as $part ) {
		if ( 'current' === $part ) {
			echo '<span class="current">' . (int) $phloop_current . '</span>';
		} elseif ( '…' === $part ) {
			echo '<span>…</span>';
		} else {
			printf( '<a href="%s?page=%d">%d</a>', esc_attr( $phloop_base ), (int) $part, (int) $part );
		}
	}
	echo '</nav>';
}
?>
<section class="phblog__news" id="subscribe">
<h2>Never miss an update</h2>
<p>Get new guides, product drops, and PHLOOP announcements straight to your inbox. No spam, ever.</p><form accept-charset="UTF-8" action="/contact#blog-newsletter" class="contact-form" id="blog-newsletter" method="post"><input name="form_type" type="hidden" value="customer"/><input name="utf8" type="hidden" value="✓"/><input name="contact[tags]" type="hidden" value="newsletter, blog-subscriber"/><div class="phblog__news-form">
<input aria-label="Email address" class="phblog__news-input" name="contact[email]" placeholder="Enter your email" required="" type="email"/>
<button class="phblog__news-btn" name="commit" type="submit">Subscribe</button>
</div>
<p class="phblog__news-note">By subscribing you agree to receive emails from PHLOOP. Unsubscribe anytime.</p></form></section></div>
</div>
</div>
<?php
// Blog schema, as the Liquid section printed it: the page's first 12 posts.
$origin = untrailingslashit( home_url() );
$ld     = array(
	'@context'    => 'https://schema.org',
	'@type'       => 'Blog',
	'@id'         => "$origin/blogs/drops#blog",
	'name'        => 'Drops',
	'url'         => "$origin/blogs/drops",
	'description' => 'Guides, comparisons, and ideas on keeping your phone safe, hands-free, and always within reach.',
	'inLanguage'  => 'en-IN',
	'publisher'   => array( '@id' => "$origin/#organization" ),
	'blogPost'    => array(),
);
foreach ( array_slice( $phloop_posts, 0, 12 ) as $a ) {
	$item = array(
		'@type'    => 'BlogPosting',
		'headline' => $a->post_title,
		'url'      => untrailingslashit( get_permalink( $a ) ),
	);
	if ( has_post_thumbnail( $a ) ) {
		$meta          = wp_get_attachment_metadata( get_post_thumbnail_id( $a ) );
		$item['image'] = array(
			'@type'   => 'ImageObject',
			'url'     => phloop_image_url( $a, 1200 ),
			'width'   => 1200,
			'height'  => ! empty( $meta['width'] ) ? (int) floor( 1200 * $meta['height'] / $meta['width'] ) : 675,
			'caption' => phloop_image_alt( $a ),
		);
	}
	$summary             = (array) get_post_meta( $a->ID, '_phloop_summary', true );
	$item['description'] = $summary && array_filter( $summary )
		? phloop_words( implode( ' ', $summary ), 50 )
		: phloop_truncate_words( $a, 40 );
	$item['datePublished'] = get_post_time( 'Y-m-d\TH:i:sO', false, $a );
	$item['dateModified']  = get_post_modified_time( 'Y-m-d\TH:i:sO', false, $a );
	$item['author']        = array( '@id' => "$origin/pages/about#founder" );
	$ld['blogPost'][]      = $item;
}
echo '<script type="application/ld+json">' . wp_json_encode( $ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PRETTY_PRINT ) . '</script>';
echo "\n</div>\n"; // closes the section wrapper opened in parts/blog-top.html

get_footer();
