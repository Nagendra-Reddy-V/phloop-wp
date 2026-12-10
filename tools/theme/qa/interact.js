// Interaction checks, local (default) or cached live render (offline) for comparison.
// usage: node interact.js [local|cached] [forms]
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const ROOT = '/home/user/phloop-wp';
const ASSETS = ROOT + '/wp-content/themes/phloop/assets/';
const srcmap = JSON.parse(fs.readFileSync(__dirname + '/srcmap.json', 'utf8'));
const mode = process.argv[2] || 'local';
const doForms = process.argv.includes('forms');
const BASE = mode === 'cached' ? 'https://www.phloop.com' : 'http://localhost:8080';
const MIME = { '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.js': 'application/javascript', '.mp3': 'audio/mpeg' };
const BLOCK = /(googletagmanager|news\.google|gstatic|play\.google|script\.google|googleusercontent|monorail|shopifysvc)/;
const results = [];
const ok = (area, name, pass, detail = '') => { results.push({ area, name, pass, detail }); console.log(`${pass ? 'PASS' : 'FAIL'} [${area}] ${name}${detail ? ' - ' + detail : ''}`); };

function cachedFile(p) {
  const u = new URL(p, 'https://www.phloop.com');
  const dir = u.pathname === '/' ? 'index' : u.pathname.slice(1).replace(/\//g, '__');
  const f = `${ROOT}/export/raw/html/${dir}/page.html`;
  return fs.existsSync(f) ? f : null;
}
function localForCdn(u) {
  let m = u.pathname.match(/^\/cdn\/shop\/t\/\d+\/assets\/(.+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)$/i);
  if (m && fs.existsSync(ASSETS + m[1] + m[2])) return ASSETS + m[1] + m[2];
  m = u.pathname.match(/^\/cdn\/shop\/(files|articles|products|collections)\/(.+)$/);
  if (m) {
    const name = decodeURIComponent(m[2]).replace(/_(\d+x\d*|\d*x\d+)(_crop_[a-z]+)?(?=\.[a-z]+$)/i, '');
    const f = srcmap[`https://cdn.shopify.com/s/files/1/0712/6764/7603/${m[1]}/${name}`];
    if (f && fs.existsSync(f)) return f;
  }
  return null;
}
async function newCtx(browser, mobile) {
  const ctx = await browser.newContext(mobile ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } });
  if (mode === 'cached') {
    await ctx.route('**/*', async r => {
      const u = new URL(r.request().url());
      if (r.request().isNavigationRequest() && u.hostname === 'www.phloop.com') {
        const f = cachedFile(u.pathname);
        return r.fulfill({ status: f ? 200 : 404, contentType: 'text/html; charset=utf-8', body: fs.readFileSync(f || ROOT + '/export/raw/404.html') });
      }
      if (u.hostname === 'www.phloop.com') {
        const f = localForCdn(u);
        if (f) return r.fulfill({ status: 200, contentType: MIME[path.extname(f).toLowerCase()] || 'application/octet-stream', body: fs.readFileSync(f) });
        if (u.pathname === '/cart.js') return r.fulfill({ status: 200, contentType: 'application/json', body: '{"item_count":0,"items":[],"total_price":0}' });
      }
      return r.abort();
    });
  } else {
    await ctx.route('**/*', r => BLOCK.test(r.request().url()) ? r.abort() : r.continue());
  }
  return ctx;
}
async function open(ctx, p) {
  const page = await ctx.newPage();
  page._errors = [];
  page.on('pageerror', e => page._errors.push(String(e)));
  await page.goto(BASE + p, { waitUntil: 'load' });
  await page.waitForTimeout(500);
  return page;
}
const vis = (page, sel) => page.evaluate(s => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); const cs = getComputedStyle(e); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.opacity !== '0' && r.right > 0 && r.left < innerWidth; }, sel);

(async () => {
  const browser = await chromium.launch();
  // ---------- mobile shell
  let ctx = await newCtx(browser, true);
  let page = await open(ctx, '/');
  ok('menu', 'mobile menu closed at load', !(await page.$eval('#mobileNav', e => e.classList.contains('open'))));
  await page.click('.header__menu-toggle');
  await page.waitForTimeout(500);
  ok('menu', 'menu opens (class+aria)', await page.$eval('#mobileNav', e => e.classList.contains('open') && e.getAttribute('aria-hidden') === 'false'));
  ok('menu', 'panel visible on screen', await vis(page, '.mobile-nav__panel'));
  ok('menu', 'body scroll locked', await page.evaluate(() => document.body.style.overflow === 'hidden'));
  ok('menu', '9 links in panel', (await page.$$eval('.mobile-nav__links a', a => a.length)) === 9);
  await page.click('.mobile-nav__close');
  await page.waitForTimeout(500);
  ok('menu', 'close button closes', !(await page.$eval('#mobileNav', e => e.classList.contains('open'))));
  await page.click('.header__menu-toggle'); await page.waitForTimeout(300);
  await page.keyboard.press('Escape'); await page.waitForTimeout(300);
  ok('menu', 'Escape closes', !(await page.$eval('#mobileNav', e => e.classList.contains('open'))));
  await page.click('.header__menu-toggle'); await page.waitForTimeout(400);
  await page.mouse.click(10, 400); await page.waitForTimeout(300);
  ok('menu', 'backdrop tap closes', !(await page.$eval('#mobileNav', e => e.classList.contains('open'))));
  // announcement
  ok('announce', 'bar visible', await vis(page, '#announcementBar'));
  ok('announce', 'links to product', (await page.$eval('#announcementBar', a => a.getAttribute('href'))).endsWith('/products/phloop-bracelet-phone-holder'));
  ok('announce', 'marquee animates', await page.$eval('.announcement-bar__track', e => getComputedStyle(e).animationName !== 'none' && getComputedStyle(e).animationPlayState === 'running'), await page.$eval('.announcement-bar__track', e => getComputedStyle(e).animationName));
  // ticker
  const tk = await page.$eval('.bftick__track', e => ({ a: getComputedStyle(e).animationName, link: (e.closest('a') || {}).href || '' })).catch(() => null);
  ok('ticker', 'befikar ticker present and animated', !!tk && tk.a !== 'none', JSON.stringify(tk));
  // sticky bar
  const sb0 = await page.$eval('#stickyMobileBar', e => e.className).catch(() => null);
  await page.evaluate(() => window.scrollTo(0, 1600)); await page.waitForTimeout(800);
  const sb1 = await page.$eval('#stickyMobileBar', e => ({ c: e.className, vis: e.getBoundingClientRect().top < innerHeight && getComputedStyle(e).visibility !== 'hidden' })).catch(() => null);
  ok('sticky', 'sticky bar shows after scroll (home)', !!sb1 && sb1.vis, JSON.stringify({ sb0, sb1 }));
  await page.evaluate(() => window.scrollTo(0, 0)); await page.waitForTimeout(300);
  // cart drawer
  await page.click('.header__cart-btn[data-cart-open]'); await page.waitForTimeout(500);
  ok('cart', 'drawer opens', await page.$eval('#cartDrawer', e => e.classList.contains('open')));
  ok('cart', 'drawer panel on screen', await vis(page, '.cart-drawer__content'));
  ok('cart', 'drawer aria-hidden false when open', await page.$eval('#cartDrawer', e => e.getAttribute('aria-hidden') === 'false'), await page.$eval('#cartDrawer', e => 'aria-hidden=' + e.getAttribute('aria-hidden')));
  await page.click('.cart-drawer__close'); await page.waitForTimeout(400);
  ok('cart', 'close button closes', !(await page.$eval('#cartDrawer', e => e.classList.contains('open'))));
  await page.click('.header__cart-btn[data-cart-open]'); await page.waitForTimeout(400);
  await page.mouse.click(15, 420); await page.waitForTimeout(400);
  ok('cart', 'overlay tap closes', !(await page.$eval('#cartDrawer', e => e.classList.contains('open'))));
  await page.click('.header__cart-btn[data-cart-open]'); await page.waitForTimeout(400);
  await page.keyboard.press('Escape'); await page.waitForTimeout(400);
  ok('cart', 'Escape closes', !(await page.$eval('#cartDrawer', e => e.classList.contains('open'))));
  ok('js', 'no page errors on home (mobile)', page._errors.length === 0, page._errors.join(' | '));
  await page.close();

  // product page: sticky bar, gallery, tabs, accordions
  page = await open(ctx, '/products/phloop-bracelet-phone-holder');
  await page.evaluate(() => window.scrollTo(0, 2200)); await page.waitForTimeout(800);
  ok('sticky', 'sticky bar shows after scroll (product)', await page.$eval('#stickyMobileBar', e => e.getBoundingClientRect().top < innerHeight && getComputedStyle(e).visibility !== 'hidden' && /is-visible|visible|show/.test(e.className)).catch(() => false), await page.$eval('#stickyMobileBar', e => e.className).catch(() => 'none'));
  await page.evaluate(() => window.scrollTo(0, 0)); await page.waitForTimeout(300);
  const src0 = await page.$eval('#pdpMain', i => i.currentSrc || i.src);
  await page.click('.pdp__stage-next'); await page.waitForTimeout(500);
  const src1 = await page.$eval('#pdpMain', i => i.currentSrc || i.src);
  ok('gallery', 'product next arrow changes image', src0 !== src1, src1.slice(-50));
  await page.click('.pdp__thumb >> nth=3'); await page.waitForTimeout(500);
  ok('gallery', 'thumbnail click shows that image', (await page.$eval('#pdpMain', i => i.currentSrc || i.src)).includes('phone-with-tether-tab'));
  // variant (material) pick swaps image
  const packs = await page.$$('.pdp__pack');
  ok('variant', 'pack option buttons present', packs.length >= 4, String(packs.length));
  if (packs.length > 2) {
    await page.evaluate(() => window.scrollTo(0, 400));
    await packs[2].click(); await page.waitForTimeout(400);
    const st = await page.evaluate(() => ({ sel: [...document.querySelectorAll('.pdp__pack')].map(b => b.classList.contains('active') || b.classList.contains('is-active') || b.getAttribute('aria-checked') === 'true' || b.getAttribute('aria-pressed') === 'true'), sticky: (document.querySelector('.sticky-mobile-bar__price') || {}).textContent }));
    ok('variant', 'pack click selects it', st.sel[2] === true, JSON.stringify(st));
  }
  const det = await page.$('details summary');
  if (det) { await det.click(); await page.waitForTimeout(200); ok('accordion', 'product <details> toggles open', await page.$eval('details', d => d.open)); }
  ok('js', 'no page errors on product (mobile)', page._errors.length === 0, page._errors.join(' | '));
  await page.close();
  await ctx.close();

  // ---------- desktop
  ctx = await newCtx(browser, false);
  page = await open(ctx, '/');
  ok('menu', 'desktop nav visible, toggle hidden', (await vis(page, '.header__nav')) && !(await vis(page, '.header__menu-toggle')));
  // utility tabs
  if (await page.$('.utility__tab[data-tab="tether"]')) {
    await page.click('.utility__tab[data-tab="tether"]'); await page.waitForTimeout(400);
    ok('tabs', 'utility tab switches active', await page.$eval('.utility__tab[data-tab="tether"]', e => e.classList.contains('active')));
    const panels = await page.$$eval('[data-panel], .utility__panel', ps => ps.map(p => (p.dataset.panel || p.id || '') + ':' + (p.classList.contains('active') || getComputedStyle(p).display !== 'none')));
    ok('tabs', 'tether panel active', panels.some(p => /tether:true/.test(p)), panels.join(','));
  }
  // FAQ on home
  const fq = await page.$('.faq__question');
  if (fq) { await fq.click(); await page.waitForTimeout(400); ok('faq', 'home FAQ opens', await page.$eval('.faq__question', q => q.getAttribute('aria-expanded') === 'true')); }
  // skip link + keyboard (fresh load, nothing focused)
  await page.goto(BASE + '/', { waitUntil: 'load' }); await page.waitForTimeout(300);
  await page.keyboard.press('Tab');
  const skip = await page.evaluate(() => { const a = document.activeElement; const r = a.getBoundingClientRect(); return { cls: a.className, txt: a.textContent.trim(), onScreen: r.top >= 0 && r.left >= 0 && r.width > 1 && r.height > 1 && r.top < innerHeight }; });
  ok('a11y', 'first Tab focuses visible skip link', skip.cls.includes('skip-link') && skip.onScreen, JSON.stringify(skip));
  await page.keyboard.press('Enter'); await page.waitForTimeout(300);
  ok('a11y', 'skip link moves to #main-content', await page.evaluate(() => location.hash === '#main-content' && (document.activeElement.id === 'main-content' || document.activeElement.closest('#main-content') !== null || window.scrollY > 50)), await page.evaluate(() => location.hash + ' active=' + document.activeElement.tagName + '#' + document.activeElement.id + ' y=' + scrollY));
  // focus ring on nav links
  await page.goto(BASE + '/', { waitUntil: 'load' });
  const rings = [];
  for (let i = 0; i < 6; i++) {
    await page.keyboard.press('Tab');
    rings.push(await page.evaluate(() => { const a = document.activeElement; const cs = getComputedStyle(a); return (a.className || a.tagName).toString().slice(0, 25) + ':' + (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0 ? 'outline' : (cs.boxShadow !== 'none' ? 'shadow' : 'NONE')); }));
  }
  ok('a11y', 'keyboard focus indicator on first 6 stops', rings.every(r => !r.endsWith('NONE')), rings.join(' | '));
  ok('js', 'no page errors on home (desktop)', page._errors.length === 0, page._errors.join(' | '));
  await page.close();

  // FAQ page accordions
  page = await open(ctx, '/pages/faq');
  const qs = await page.$$('.faq__question');
  await qs[2].click(); await page.waitForTimeout(500);
  const st = await page.evaluate(() => { const it = document.querySelectorAll('.faq__item')[2]; const a = it.querySelector('.faq__answer'); return { open: it.classList.contains('open'), h: a.getBoundingClientRect().height }; });
  ok('faq', 'FAQ page item opens with visible answer', st.open && st.h > 20, JSON.stringify(st));
  await qs[2].click(); await page.waitForTimeout(500);
  ok('faq', 'clicking again closes', await page.evaluate(() => !document.querySelectorAll('.faq__item')[2].classList.contains('open')));
  await qs[4].focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(400);
  ok('faq', 'keyboard Enter opens', await page.evaluate(() => document.querySelectorAll('.faq__item')[4].classList.contains('open')));
  await page.close();

  // repair page: search filter, calculator, chips, photo carousel
  page = await open(ctx, '/pages/phone-screen-repair-cost');
  const rows0 = await page.$$eval('#rcostBody tr', r => r.filter(x => x.offsetParent !== null).length);
  await page.fill('#rcostSearch', 'iPhone 15'); await page.waitForTimeout(600);
  const rows1 = await page.$$eval('#rcostBody tr', r => r.filter(x => x.offsetParent !== null).map(x => x.textContent.replace(/\s+/g, ' ').trim().slice(0, 40)));
  ok('repair', 'model search filters table', rows1.length > 0 && rows1.length < rows0 && rows1.every(t => /iphone 15/i.test(t)), `${rows0} -> ${rows1.length}: ${rows1.slice(0, 2).join(' / ')}`);
  await page.fill('#rcostSearch', 'zzzz-no-phone'); await page.waitForTimeout(500);
  ok('repair', 'no-match shows empty state', await vis(page, '#rcostEmpty'));
  await page.fill('#rcostSearch', ''); await page.waitForTimeout(300);
  const brandBtns = await page.$$('[data-brand]');
  ok('repair', 'brand filter controls present', brandBtns.length > 0, String(brandBtns.length));
  await page.click('[data-cdrop-chip="Samsung Galaxy S24 Ultra"]'); await page.waitForTimeout(800);
  const cdrop = () => page.evaluate(() => ['[data-cdrop-screen-value]', '[data-cdrop-hero]', '[data-cdrop-newphone-name]'].map(s => (document.querySelector(s) || {}).textContent || '').join(' | ').replace(/\s+/g, ' '));
  const cres = await cdrop();
  ok('repair', 'drop calculator chip gives a result', /S24 Ultra/i.test(cres) && /₹/.test(cres), cres);
  await page.fill('#cdropQuery', 'OnePlus 12'); await page.click('[data-cdrop-submit]'); await page.waitForTimeout(800);
  const cres2 = await cdrop();
  ok('repair', 'drop calculator typed query gives result', /oneplus 12/i.test(cres2) && /₹/.test(cres2), cres2);
  const ipcState = () => page.evaluate(() => { const g = document.querySelector('[data-ipc-gal]'); const sl = [...g.querySelectorAll('[data-ipc-slide]')]; return sl.findIndex(x => !x.hidden) + ' ' + ((g.querySelector('[data-ipc-count]') || {}).textContent || ''); });
  const ipc0 = await ipcState();
  if (await page.$('[data-ipc-next]')) {
    await page.click('[data-ipc-next]'); await page.waitForTimeout(600);
    const ipc1 = await ipcState();
    ok('carousel', 'repair photo carousel next', ipc0 !== ipc1, `${String(ipc0).slice(-30)} -> ${String(ipc1).slice(-30)}`);
  }
  ok('js', 'no page errors on repair', page._errors.length === 0, page._errors.join(' | '));
  await page.close();

  // brand page picker
  page = await open(ctx, '/pages/iphone-screen-repair-cost');
  const sel = await page.$$eval('select, input[type="search"], input[type="text"]', e => e.map(x => (x.id || x.name || x.className) + ':' + x.tagName));
  ok('repair', 'iPhone page has model picker/search', sel.length > 0, sel.join(','));
  ok('js', 'no page errors on iphone repair', page._errors.length === 0, page._errors.join(' | '));
  await page.close();

  // header + footer links resolve (local only)
  if (mode === 'local') {
    page = await open(ctx, '/');
    const links = await page.$$eval('#header a[href], .mobile-nav a[href], #shopify-section-footer a[href], #announcementBar', as => [...new Set(as.map(a => a.getAttribute('href')))]);
    const bad = [];
    for (const h of links) {
      if (!h.startsWith('/') || h.startsWith('//')) continue;
      const r = await page.request.get(BASE + h, { maxRedirects: 0 });
      if (r.status() !== 200) bad.push(h + ' ' + r.status() + ' ' + (r.headers()['location'] || ''));
    }
    ok('links', `header/footer internal links return 200 (${links.filter(h => h.startsWith('/')).length})`, bad.length === 0, bad.join(' | '));
    const ext = links.filter(h => /^https?:/.test(h));
    ok('links', 'external footer links', true, ext.join(' '));
    await page.close();
  }

  // forms (local only; few DB writes, tagged qa-kavya)
  if (doForms && mode === 'local') {
    const forms = [
      ['/pages/contact', 'form[action^="/contact"]:has(textarea)', 'contact_posted=true'],
      ['/', '#shopify-section-footer form[action^="/contact"]', 'customer_posted=true'],
      ['/blogs/drops', '#blog-newsletter', 'customer_posted=true'],
    ];
    for (const [p, sel, want] of forms) {
      page = await open(ctx, p);
      const f = await page.$(sel);
      if (!f) { ok('forms', `${p} form found`, false, sel); await page.close(); continue; }
      const inputs = await f.$$('input:not([type=hidden]):not([type=submit]), textarea, select');
      for (const i of inputs) {
        const t = await i.evaluate(e => e.type || e.tagName);
        const n = await i.evaluate(e => e.name);
        if (t === 'email') await i.fill('qa-kavya@example.com');
        else if (t === 'checkbox') await i.check().catch(() => {});
        else if (t === 'tel') await i.fill('9999999999');
        else if (t === 'textarea' || t === 'TEXTAREA') await i.fill('QA test from Kavya (front-end), please delete.');
        else if (t === 'select-one') {} else await i.fill('QA Kavya').catch(() => {});
        void n;
      }
      await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), f.$eval('button[type=submit], input[type=submit], button:not([type])', b => b.click())]);
      const url = page.url();
      const msg = await page.evaluate(() => { const e = document.querySelector('.form-success, .form__message, [class*="success"], .note--success'); return e && e.offsetParent !== null ? e.textContent.replace(/\s+/g, ' ').trim().slice(0, 100) : ''; });
      ok('forms', `${p} submit -> ${want}`, url.includes(want), url.replace(BASE, ''));
      ok('forms', `${p} success message visible`, !!msg, msg);
      await page.close();
    }
  }
  await ctx.close();
  await browser.close();
  fs.writeFileSync(__dirname + `/interact-${mode}.json`, JSON.stringify(results, null, 1));
  console.log(`${results.filter(r => r.pass).length}/${results.length} passed`);
})();
