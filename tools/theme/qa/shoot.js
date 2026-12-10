// Full-page screenshots, deviceScaleFactor 1, mobile 390x844 and desktop 1440x900.
// mode local : http://localhost:8080
// mode cached: cached live HTML (export/raw) served offline as https://www.phloop.com,
//              Shopify CDN images mapped to the same files in local uploads/theme assets
// mode live  : real https://www.phloop.com, ONE page load per URL (desktop shot, then
//              the same page resized to 390 wide for the mobile shot). Stops on challenge/429.
// usage: node shoot.js <mode> <outdir> [name ...]
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const ROOT = '/home/user/phloop-wp';
const ASSETS = ROOT + '/wp-content/themes/phloop/assets/';
const srcmap = JSON.parse(fs.readFileSync(__dirname + '/srcmap.json', 'utf8'));
const [mode, outdir, ...only] = process.argv.slice(2);
fs.mkdirSync(outdir, { recursive: true });

const PAGES = {
  home: ['/', 'index'],
  product: ['/products/phloop-bracelet-phone-holder', 'products__phloop-bracelet-phone-holder'],
  article: ['/blogs/drops/phone-theft-india', 'blogs__drops__phone-theft-india'],
  blog: ['/blogs/drops', 'blogs__drops'],
  'phone-repair': ['/pages/phone-screen-repair-cost', 'pages__phone-screen-repair-cost'],
  'iphone-repair': ['/pages/iphone-screen-repair-cost', 'pages__iphone-screen-repair-cost'],
  collection: ['/collections/all', 'collections__all'],
  faq: ['/pages/faq', 'pages__faq'],
  contact: ['/pages/contact', 'pages__contact'],
  refund: ['/policies/refund-policy', 'policies__refund-policy'],
  '404': ['/pages/this-page-does-not-exist', null],
};
const VPS = { desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844, isMobile: true, hasTouch: true } };
const FREEZE = `*,*::before,*::after{animation-duration:0s!important;animation-delay:0s!important;animation-iteration-count:1!important;transition:none!important;caret-color:transparent!important}`;
// Third-party widgets identical on both sides; blocked everywhere so shots are deterministic and offline.
const BLOCK = /(googletagmanager|google-analytics|news\.google|gstatic|play\.google|script\.google|googleusercontent|monorail|facebook\.net|connect\.facebook|shopifysvc|doubleclick|clarity\.ms|hotjar)/;

function cachedFile(p) {
  const u = new URL(p, 'https://www.phloop.com');
  if (u.pathname === '/blogs/drops') return ROOT + '/export/raw/html/blogs__drops/page.html';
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
    const key = `https://cdn.shopify.com/s/files/1/0712/6764/7603/${m[1]}/${name}`;
    if (srcmap[key] && fs.existsSync(srcmap[key])) return srcmap[key];
  }
  return null;
}
const MIME = { '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.js': 'application/javascript', '.mp3': 'audio/mpeg', '.gif': 'image/gif', '.avif': 'image/avif' };

async function settle(page) {
  await page.evaluate(() => document.querySelectorAll('img[loading="lazy"]').forEach(i => { i.loading = 'eager'; }));
  await page.evaluate(async () => {
    for (let y = 0; y < document.body.scrollHeight; y += 400) { window.scrollTo(0, y); await new Promise(r => setTimeout(r, 80)); }
    window.scrollTo(0, 0);
  });
  await page.waitForTimeout(1200);
  await page.addStyleTag({ content: FREEZE }).catch(() => {});
  await page.evaluate(async () => { await Promise.all([...document.images].filter(i => !i.complete).map(i => new Promise(r => { i.onload = i.onerror = r; setTimeout(r, 4000); }))); });
  await page.waitForTimeout(400);
}

(async () => {
  const browser = await chromium.launch();
  const names = only.length ? only : Object.keys(PAGES);
  const log = [];
  for (const name of names) {
    const [p, cache] = PAGES[name];
    if (mode === 'live') {
      const ctx = await browser.newContext({ viewport: VPS.desktop, deviceScaleFactor: 1, reducedMotion: 'reduce', locale: 'en-IN' });
      await ctx.route('**/*', r => BLOCK.test(r.request().url()) ? r.abort() : r.continue());
      const page = await ctx.newPage();
      const resp = await page.goto('https://www.phloop.com' + p, { waitUntil: 'load', timeout: 90000 });
      const st = resp ? resp.status() : 0;
      const html = await page.content();
      const challenged = st === 429 || st === 403 || /cf-chl|challenge-platform|Just a moment|Attention Required/i.test(html.slice(0, 20000));
      log.push({ name, url: p, status: st, challenged, at: new Date().toISOString() });
      console.log('LIVE', name, st, challenged ? 'CHALLENGE' : 'ok');
      if (challenged) { await page.screenshot({ path: `${outdir}/${name}__challenge.png` }); break; }
      fs.writeFileSync(`${outdir}/${name}__live.html`, html);
      await settle(page);
      await page.screenshot({ path: `${outdir}/${name}__desktop__live.png`, fullPage: true });
      await page.setViewportSize({ width: 390, height: 844 });
      await page.waitForTimeout(800);
      await settle(page);
      await page.screenshot({ path: `${outdir}/${name}__mobile__live.png`, fullPage: true });
      await ctx.close();
      if (name !== names[names.length - 1]) await new Promise(r => setTimeout(r, 12000));
      continue;
    }
    for (const [vp, v] of Object.entries(VPS)) {
      const ctx = await browser.newContext({ viewport: { width: v.width, height: v.height }, isMobile: !!v.isMobile, hasTouch: !!v.hasTouch, deviceScaleFactor: 1, reducedMotion: 'reduce', locale: 'en-IN' });
      if (mode === 'cached') {
        await ctx.route('**/*', async r => {
          const u = new URL(r.request().url());
          if (r.request().isNavigationRequest() && u.hostname === 'www.phloop.com') {
            const f = cache ? cachedFile(p) : null;
            return r.fulfill({ status: f ? 200 : 404, contentType: 'text/html; charset=utf-8', body: fs.readFileSync(f || ROOT + '/export/raw/404.html') });
          }
          if (u.hostname === 'www.phloop.com' || u.hostname === 'phloop.com') {
            const f = localForCdn(u);
            if (f) return r.fulfill({ status: 200, contentType: MIME[path.extname(f).toLowerCase()] || 'application/octet-stream', body: fs.readFileSync(f) });
            if (u.pathname === '/cart.js') return r.fulfill({ status: 200, contentType: 'application/json', body: '{"token":"x","note":null,"attributes":{},"total_price":0,"item_count":0,"items":[],"currency":"INR","items_subtotal_price":0,"cart_level_discount_applications":[]}' });
            if (/\/cdn\/shop\//.test(u.pathname)) console.log('  unmapped', u.pathname.slice(0, 120));
            return r.abort();
          }
          return r.abort(); // offline: nothing else leaves the machine
        });
      } else {
        await ctx.route('**/*', r => BLOCK.test(r.request().url()) ? r.abort() : r.continue());
      }
      const page = await ctx.newPage();
      const base = mode === 'cached' ? 'https://www.phloop.com' : 'http://localhost:8080';
      await page.goto(base + p, { waitUntil: 'load', timeout: 90000 }).catch(e => console.log('nav', e.message));
      await settle(page);
      await page.screenshot({ path: `${outdir}/${name}__${vp}__${mode}.png`, fullPage: true });
      console.log(mode, name, vp);
      await ctx.close();
    }
  }
  if (mode === 'live') fs.writeFileSync(`${outdir}/live-log-${Date.now()}.json`, JSON.stringify(log, null, 1));
  await browser.close();
})();
