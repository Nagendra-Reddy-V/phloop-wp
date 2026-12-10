<?php
/**
 * Cart page: a PHP port of the live theme's sections/main-cart.liquid, fed
 * from the WooCommerce cart through the same Shopify cart JSON that /cart.js
 * returns (money in paise). The CSS and script are copied unchanged; the
 * form posts updates[] and checkout to /cart, as on Shopify.
 */
defined( 'ABSPATH' ) || exit;

$phcart      = phloop_cart_json();
$phcart_m    = function ( $paise ) { return phloop_money_whole( $paise / 100 ); };
$phcart_tick = '<svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>';
$phcart_n    = (int) $phcart['item_count'];
$phcart_from = '₹499';
$phcart_prod = get_page_by_path( 'phloop-bracelet-phone-holder', OBJECT, 'product' );
if ( $phcart_prod && ( $p = wc_get_product( $phcart_prod ) ) ) {
	$phcart_from = phloop_money_whole( $p->is_type( 'variable' ) ? $p->get_variation_price( 'min', true ) : $p->get_price() );
}
?>
<section class="phcart">
  <style>
    .phcart { padding: var(--space-3xl) 0 var(--space-4xl); background: var(--color-bg-dark); }
    .phcart__inner { max-width: 1080px; margin: 0 auto; padding: 0 var(--space-xl); }
    .phcart__head { text-align: center; margin-bottom: var(--space-2xl); }
    .phcart__title { font-family: var(--font-display); font-size: clamp(1.9rem, 4vw, 2.6rem); font-weight: var(--fw-heading); letter-spacing: -0.02em; margin: 0; }
    .phcart__title em { font-family: var(--font-accent); font-style: italic; font-weight: var(--fw-accent); color: var(--color-primary); }
    .phcart__count { display: block; margin-top: 6px; font-size: var(--font-size-sm); color: var(--color-text-muted); }

    /* ── Two-column layout: items + sticky summary ── */
    .phcart__grid { display: grid; grid-template-columns: 1fr 360px; gap: clamp(1.25rem, 3vw, 2.5rem); align-items: start; }
    @media (max-width: 820px) { .phcart__grid { grid-template-columns: 1fr; } }

    .phcart__items { background: var(--color-card-dark); border: 1px solid var(--hairline); border-radius: var(--radius-2xl); padding: clamp(0.5rem, 2vw, 1rem) clamp(1rem, 2.4vw, 1.75rem); box-shadow: 0 24px 60px -34px rgba(80,50,20,0.35); }

    .phcart__item { display: grid; grid-template-columns: 88px 1fr auto; gap: clamp(0.9rem, 2.4vw, 1.4rem); align-items: center; padding: var(--space-lg) 0; border-bottom: 1px solid var(--hairline-soft); }
    .phcart__item:last-child { border-bottom: none; }
    .phcart__item.is-busy { opacity: 0.5; pointer-events: none; transition: opacity 0.15s; }
    .phcart__thumb { width: 88px; height: 88px; border-radius: var(--radius-lg); object-fit: cover; background: var(--color-bg-light); display: block; }
    .phcart__thumb--ph { display: flex; align-items: center; justify-content: center; color: var(--color-text-muted); font-size: var(--font-size-xs); }

    .phcart__info { min-width: 0; }
    .phcart__name { font-family: var(--font-display); font-size: var(--font-size-md); font-weight: var(--fw-semibold); line-height: 1.25; margin: 0; }
    .phcart__name a { color: var(--color-text-dark); }
    .phcart__variant { font-size: var(--font-size-sm); color: var(--color-text-muted); margin: 3px 0 0; }
    .phcart__unit { font-size: var(--font-size-sm); color: var(--color-text-muted); margin: 6px 0 0; }
    .phcart__right { display: flex; flex-direction: column; align-items: flex-end; gap: var(--space-md); }
    .phcart__controls { display: flex; align-items: center; gap: 10px; }
    .phcart__stepper { display: inline-flex; align-items: center; border: 1px solid var(--hairline-strong); border-radius: var(--radius-pill); overflow: hidden; background: var(--color-bg-white); }
    .phcart__step { width: 38px; height: 38px; display: flex; align-items: center; justify-content: center; border: none; background: none; cursor: pointer; font-size: 1.25rem; line-height: 1; color: var(--color-text-dark); transition: background 0.15s, color 0.15s; }
    .phcart__step:hover { background: var(--surface-veil); color: var(--color-primary); }
    .phcart__step:disabled { opacity: 0.35; cursor: not-allowed; }
    .phcart__qty { width: 42px; height: 38px; line-height: 38px; padding: 0; text-align: center; border: none; background: none; font-family: var(--font-family); font-size: 16px; font-weight: var(--fw-bold); color: var(--color-text-dark); -moz-appearance: textfield; }
    .phcart__qty::-webkit-outer-spin-button, .phcart__qty::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    .phcart__trash { width: 38px; height: 38px; display: flex; align-items: center; justify-content: center; border: 1px solid var(--hairline-strong); border-radius: 50%; background: none; cursor: pointer; color: var(--color-text-muted); transition: color 0.18s, border-color 0.18s, background 0.18s; }
    .phcart__trash svg { width: 17px; height: 17px; }
    .phcart__trash:hover { color: var(--color-primary); border-color: rgba(255,77,46,0.4); background: var(--surface-veil); }
    .phcart__prices { display: flex; flex-direction: column; align-items: flex-end; line-height: 1.15; }
    .phcart__mrp { font-size: var(--font-size-xs); color: var(--color-text-muted); text-decoration: line-through; }
    .phcart__line { font-family: var(--font-display); font-size: var(--font-size-lg); font-weight: var(--fw-bold); color: var(--color-text-dark); white-space: nowrap; }
    .phcart__row--save { color: var(--color-success); font-weight: var(--fw-semibold); }
    .phcart__sub-mrp { color: var(--color-text-muted); text-decoration: line-through; font-weight: var(--fw-regular); margin-right: 5px; }

    /* ── Order summary ── */
    .phcart__summary { position: sticky; top: calc(var(--header-height, 64px) + 1.25rem); background: var(--color-card-dark); border: 1px solid var(--hairline); border-radius: var(--radius-2xl); padding: clamp(1.35rem, 2.5vw, 1.85rem); box-shadow: 0 24px 60px -34px rgba(80,50,20,0.35); }
    .phcart__summary-title { font-family: var(--font-display); font-size: var(--font-size-lg); font-weight: var(--fw-bold); margin: 0 0 var(--space-lg); }
    .phcart__row { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: var(--space-md); font-size: var(--font-size-base); color: var(--color-text-muted); }
    .phcart__row--free { color: var(--color-success); font-weight: var(--fw-semibold); }
    .phcart__total { display: flex; justify-content: space-between; align-items: baseline; padding-top: var(--space-md); margin: var(--space-md) 0 var(--space-lg); border-top: 1px solid var(--hairline); }
    .phcart__total-label { font-size: var(--font-size-lg); font-weight: var(--fw-bold); color: var(--color-text-dark); }
    .phcart__total-val { font-family: var(--font-display); font-size: var(--font-size-2xl); font-weight: var(--fw-extrabold); color: var(--color-text-dark); }
    .phcart__checkout { width: 100%; }
    .phcart__trust { list-style: none; margin: var(--space-lg) 0 0; padding: 0; display: grid; gap: 9px; }
    .phcart__trust li { display: flex; align-items: center; gap: 9px; font-size: var(--font-size-sm); color: var(--color-text-muted); }
    .phcart__trust svg { width: 15px; height: 15px; color: var(--color-success); flex-shrink: 0; }
    .phcart__cont { display: block; text-align: center; margin-top: var(--space-md); font-size: var(--font-size-sm); color: var(--color-text-muted); }
    .phcart__cont:hover { color: var(--color-primary); }

    /* ── Empty state ── */
    .phcart__empty { text-align: center; padding: var(--space-4xl) var(--space-lg); }
    .phcart__empty svg { margin: 0 auto var(--space-lg); color: var(--color-text-muted); }
    .phcart__empty p { font-size: var(--font-size-lg); color: var(--color-text-muted); margin: 0 0 var(--space-xl); }

    @media (max-width: 480px) {
      .phcart__item { grid-template-columns: 68px 1fr; grid-template-areas: "thumb info" "right right"; row-gap: var(--space-md); }
      .phcart__thumb { width: 68px; height: 68px; grid-area: thumb; }
      .phcart__info { grid-area: info; }
      .phcart__right { grid-area: right; flex-direction: row; align-items: center; justify-content: space-between; width: 100%; }
    }
  </style>
  <div class="phcart__inner">
    <div class="phcart__head">
      <h1 class="phcart__title">Your <em>cart</em></h1>
      <span class="phcart__count" id="phcartCount">
        <?php echo $phcart_n . ( 1 === $phcart_n ? ' item' : ' items' ); ?>
      </span>
    </div>
<?php if ( 0 === $phcart_n ) : ?>
      <div class="phcart__empty" id="phcartEmpty">
        <svg width="60" height="60" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4"><path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 01-8 0"></path></svg>
        <p>Your cart is empty - and your phone is still living dangerously.</p>
        <a href="/products/phloop-bracelet-phone-holder" class="btn btn--primary btn--lg">Shop PHLOOP - <?php echo esc_html( $phcart_from ); ?></a>
      </div>
<?php else : ?>
      <form action="/cart" method="post" id="phcartForm" class="phcart__grid">
        <div class="phcart__items" id="phcartItems">
<?php
	$phcart_mrp_total = 0;
	foreach ( $phcart['items'] as $it ) :
		$title   = $it['title'];
		$url     = $it['url'];
		$mrp     = ( $it['compare_at_price'] && $it['compare_at_price'] > $it['final_price'] ) ? $it['compare_at_price'] * $it['quantity'] : 0;
		$phcart_mrp_total += $mrp ? $mrp : $it['final_price'] * $it['quantity'];
?>
            <div class="phcart__item" data-key="<?php echo esc_attr( $it['key'] ); ?>">
<?php if ( $it['image'] ) : ?>
                <a href="<?php echo esc_url( $url ); ?>"><img class="phcart__thumb" src="<?php echo esc_url( $it['image'] ); ?>" alt="<?php echo esc_attr( $title ); ?>" width="88" height="88" loading="lazy" decoding="async"></a>
<?php else : ?>
                <span class="phcart__thumb phcart__thumb--ph">No image</span>
<?php endif; ?>

              <div class="phcart__info">
                <h3 class="phcart__name"><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $it['product_title'] ); ?></a></h3>
<?php if ( $it['variant_title'] ) : ?>
                  <p class="phcart__variant"><?php echo esc_html( $it['variant_title'] ); ?></p>
<?php endif; ?>
                <p class="phcart__unit"><?php echo esc_html( $phcart_m( $it['final_price'] ) ); ?> each</p>
              </div>

              <div class="phcart__right">
                <div class="phcart__controls">
                  <div class="phcart__stepper">
                    <button type="button" class="phcart__step" data-dec aria-label="Decrease quantity">&minus;</button>
                    <input type="number" name="updates[]" class="phcart__qty" value="<?php echo (int) $it['quantity']; ?>" min="0" inputmode="numeric" aria-label="Quantity for <?php echo esc_attr( $title ); ?>">
                    <button type="button" class="phcart__step" data-inc aria-label="Increase quantity">+</button>
                  </div>
                  <button type="button" class="phcart__trash" data-remove aria-label="Remove <?php echo esc_attr( $title ); ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                  </button>
                </div>
<?php if ( $mrp ) : ?>
                  <span class="phcart__prices">
                    <s class="phcart__mrp" data-mrp><?php echo esc_html( $phcart_m( $mrp ) ); ?></s>
                    <span class="phcart__line" data-line><?php echo esc_html( $phcart_m( $it['final_line_price'] ) ); ?></span>
                  </span>
<?php else : ?>
                  <span class="phcart__line" data-line><?php echo esc_html( $phcart_m( $it['final_line_price'] ) ); ?></span>
<?php endif; ?>
              </div>
            </div>
<?php endforeach; ?>
        </div>
<?php
	$phcart_save = $phcart_mrp_total - $phcart['total_price'];
	$phcart_pct  = $phcart_mrp_total > 0 ? intdiv( $phcart_save * 100, $phcart_mrp_total ) : 0;
?>

        <aside class="phcart__summary">
          <h2 class="phcart__summary-title">Order summary</h2>
          <div class="phcart__row"><span>Subtotal</span><span><?php if ( $phcart_save > 0 ) : ?><s class="phcart__sub-mrp" data-sub-mrp><?php echo esc_html( $phcart_m( $phcart_mrp_total ) ); ?></s> <?php endif; ?><span data-subtotal><?php echo esc_html( $phcart_m( $phcart['total_price'] ) ); ?></span></span></div>
          <div class="phcart__row phcart__row--save" data-savings-row <?php if ( $phcart_save <= 0 ) { echo 'style="display:none;"'; } ?>><span>You save</span><span data-savings><?php echo esc_html( $phcart_m( $phcart_save ) . ' (' . $phcart_pct . '% off)' ); ?></span></div>
          <div class="phcart__row phcart__row--free"><span>Shipping</span><span>FREE</span></div>
          <div class="phcart__total">
            <span class="phcart__total-label">Total</span>
            <span class="phcart__total-val" data-total><?php echo esc_html( $phcart_m( $phcart['total_price'] ) ); ?></span>
          </div>
          <button type="submit" name="checkout" class="btn btn--primary btn--full btn--lg phcart__checkout">
            Secure checkout
          </button>
          <ul class="phcart__trust">
            <li><?php echo $phcart_tick; ?>Free shipping across India</li>
            <li><?php echo $phcart_tick; ?>10-day easy replacement</li>
            <li><?php echo $phcart_tick; ?>Secure, encrypted checkout</li>
          </ul>
          <a href="/products/phloop-bracelet-phone-holder" class="phcart__cont">&larr; Continue shopping</a>
        </aside>
      </form>
<?php endif; ?>
  </div>

  <script>
  (function () {
    var form = document.getElementById('phcartForm');
    if (!form) return;
    var itemsEl = document.getElementById('phcartItems');
    var countEl = document.getElementById('phcartCount');

    // Money formatter tuned for the shop's format (INR, no decimals unless present)
    function money(cents) {
      var v = cents / 100;
      var s = (v % 1 === 0) ? v.toLocaleString('en-IN') : v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return '₹' + s;
    }

    function setBusy(row, on) { row.classList.toggle('is-busy', on); }

    // Per-line MRP (compare-at) from the map rendered by Liquid
    function lineMrp(it) {
      var m = window.PHLOOP_MRP || {};
      var unit = m[it.variant_id] || m[it.id] || 0;
      return unit > it.final_price ? unit * it.quantity : 0;
    }

    function syncSavings(cart) {
      var totalMrp = 0;
      cart.items.forEach(function (it) { var lm = lineMrp(it); totalMrp += lm ? lm : it.final_line_price; });
      var saved = totalMrp - cart.total_price;
      var subMrp = form.querySelector('[data-sub-mrp]');
      var savingsEl = form.querySelector('[data-savings]');
      var savingsRow = form.querySelector('[data-savings-row]');
      if (saved > 0) {
        if (subMrp) { subMrp.textContent = money(totalMrp); subMrp.style.display = ''; }
        if (savingsEl) { var pct = Math.round(saved / totalMrp * 100); savingsEl.textContent = money(saved) + ' (' + pct + '% off)'; }
        if (savingsRow) savingsRow.style.display = '';
      } else {
        if (subMrp) subMrp.style.display = 'none';
        if (savingsRow) savingsRow.style.display = 'none';
      }
    }

    function syncCartTotals(cart) {
      form.querySelectorAll('[data-subtotal], [data-total]').forEach(function (el) { el.textContent = money(cart.total_price); });
      if (countEl) countEl.textContent = cart.item_count + (cart.item_count === 1 ? ' item' : ' items');
      syncSavings(cart);
      var badge = document.querySelector('.header__cart-count');
      if (badge) {
        badge.textContent = cart.item_count;
        badge.style.display = cart.item_count > 0 ? 'flex' : 'none';
        badge.classList.remove('bump'); void badge.offsetWidth; badge.classList.add('bump');
      }
    }

    // Map returned cart items by key for quick line lookups
    function indexItems(cart) {
      var map = {};
      cart.items.forEach(function (it) { map[it.key] = it; });
      return map;
    }

    function change(key, quantity, row) {
      setBusy(row, true);
      return fetch('/cart/change.js', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ id: key, quantity: quantity })
      })
      .then(function (r) { return r.json(); })
      .then(function (cart) {
        if (quantity === 0) {
          row.style.height = row.offsetHeight + 'px';
          row.remove();
          if (cart.item_count === 0) { location.reload(); return; }
        } else {
          var map = indexItems(cart);
          var it = map[key];
          if (it) {
            row.querySelector('.phcart__qty').value = it.quantity;
            row.querySelector('[data-line]').textContent = money(it.final_line_price);
            var mrpEl = row.querySelector('[data-mrp]');
            var lm = lineMrp(it);
            if (mrpEl && lm) mrpEl.textContent = money(lm);
            setBusy(row, false);
          }
        }
        syncCartTotals(cart);
      })
      .catch(function (err) { console.error('Cart update failed:', err); setBusy(row, false); });
    }

    // Debounce typing into the number field
    var typeTimer = null;

    itemsEl.addEventListener('click', function (e) {
      var row = e.target.closest('.phcart__item');
      if (!row) return;
      var key = row.getAttribute('data-key');
      var input = row.querySelector('.phcart__qty');
      var current = parseInt(input.value, 10) || 0;

      if (e.target.closest('[data-inc]')) { change(key, current + 1, row); }
      else if (e.target.closest('[data-dec]')) { change(key, Math.max(0, current - 1), row); }
      else if (e.target.closest('[data-remove]')) { change(key, 0, row); }
    });

    itemsEl.addEventListener('input', function (e) {
      if (!e.target.classList.contains('phcart__qty')) return;
      var row = e.target.closest('.phcart__item');
      var key = row.getAttribute('data-key');
      clearTimeout(typeTimer);
      typeTimer = setTimeout(function () {
        var q = Math.max(0, parseInt(e.target.value, 10) || 0);
        change(key, q, row);
      }, 550);
    });
  })();
  </script>
</section>
