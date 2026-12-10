// Crawl every local page (live sitemap + policies + extras) at mobile and desktop.
// Collects console errors, page errors, failed/4xx requests, off-site requests,
// broken images, horizontal overflow. Output: audit.json
const { chromium } = require('playwright');
const fs = require('fs');
const DIR = __dirname;
const BASE = 'http://localhost:8080';
const urls = fs.readFileSync(DIR + '/urls.txt', 'utf8').split('\n').filter(Boolean)
  .filter(u => !u.endsWith('.md') && !/\/pages\/llms/.test(u))
  .concat(['/policies/privacy-policy', '/policies/refund-policy', '/policies/shipping-policy',
    '/policies/terms-of-service', '/blogs/drops?page=2', '/blogs/drops/tagged/phone-safety', '/this-page-does-not-exist',
    '/cart', '/checkout', '/account']);
const only = process.argv[2] ? new RegExp(process.argv[2]) : null;
const VPS = { mobile: { width: 390, height: 844, isMobile: true, hasTouch: true }, desktop: { width: 1440, height: 900 } };

async function auditPage(ctx, path) {
  const page = await ctx.newPage();
  const r = { path, console: [], pageerrors: [], failed: [], bad: [], offsite: new Set(), brokenImgs: [], overflow: null };
  page.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') r.console.push(m.type() + ': ' + m.text().slice(0, 300)); });
  page.on('pageerror', e => r.pageerrors.push(String(e).slice(0, 300)));
  page.on('requestfailed', q => { const f = q.failure(); if (!/ERR_ABORTED/.test(f && f.errorText || '') || !/\.(js|css)/.test(q.url())) r.failed.push(q.url() + ' ' + (f && f.errorText)); });
  page.on('response', s => { if (s.status() >= 400) r.bad.push(s.status() + ' ' + s.url()); });
  page.on('request', q => { const u = new URL(q.url()); if (!['localhost', '127.0.0.1'].includes(u.hostname) && u.protocol !== 'data:') r.offsite.add(u.protocol + '//' + u.hostname + u.pathname.slice(0, 60)); });
  let status = 0;
  try {
    const resp = await page.goto(BASE + path, { waitUntil: 'load', timeout: 60000 });
    status = resp.status();
    await page.evaluate(async () => { const h = document.body.scrollHeight; for (let y = 0; y < h; y += 500) { window.scrollTo(0, y); await new Promise(z => setTimeout(z, 60)); } window.scrollTo(0, 0); });
    await page.waitForTimeout(800);
    Object.assign(r, await page.evaluate(() => {
      const vw = document.documentElement.clientWidth;
      const imgs = [...document.images].filter(i => i.complete && i.naturalWidth === 0 && i.getAttribute('src')).map(i => i.currentSrc || i.src);
      const wide = [];
      document.querySelectorAll('body *').forEach(el => {
        const b = el.getBoundingClientRect();
        if (b.width > 0 && b.right > vw + 1 && getComputedStyle(el).position !== 'fixed') {
          // ignore if an ancestor clips overflow
          let p = el.parentElement, clipped = false;
          while (p && p !== document.body) { const o = getComputedStyle(p); if (/(hidden|clip|auto|scroll)/.test(o.overflowX)) { clipped = true; break; } p = p.parentElement; }
          if (!clipped) wide.push((el.tagName + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).join('.') : '')).slice(0, 80) + ' r=' + Math.round(b.right));
        }
      });
      return { brokenImgs: imgs, overflow: { scrollW: document.documentElement.scrollWidth, vw, wide: wide.slice(0, 8) },
        httpRefs: [...document.querySelectorAll('[src^="http:"],[href^="http:"],[srcset*="http:"]')].map(e => e.getAttribute('src') || e.getAttribute('href') || e.getAttribute('srcset')).filter(u => !/^http:\/\/localhost/.test(u)).slice(0, 5),
        liveRefs: [...document.querySelectorAll('[src*="phloop.com/cdn"],[srcset*="phloop.com/cdn"],link[href*="phloop.com/cdn"],[src*="cdn.shopify.com"]')].length,
        title: document.title };
    }));
  } catch (e) { r.pageerrors.push('NAV ' + e.message.slice(0, 200)); }
  r.status = status;
  r.offsite = [...r.offsite];
  await page.close();
  return r;
}

(async () => {
  const browser = await chromium.launch();
  const out = {};
  for (const [name, vp] of Object.entries(VPS)) {
    const ctx = await browser.newContext({ viewport: { width: vp.width, height: vp.height }, isMobile: !!vp.isMobile, hasTouch: !!vp.hasTouch, deviceScaleFactor: 1 });
    const list = urls.filter(u => !only || only.test(u));
    const res = [];
    for (let i = 0; i < list.length; i += 2) {
      res.push(...await Promise.all(list.slice(i, i + 2).map(u => auditPage(ctx, u))));
    }
    out[name] = res;
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(DIR + '/audit' + (only ? '-partial' : '') + '.json', JSON.stringify(out, null, 1));
  for (const [name, res] of Object.entries(out)) {
    for (const r of res) {
      const issues = [];
      if (r.status !== 200) issues.push('status ' + r.status);
      if (r.console.length) issues.push('console: ' + r.console.join(' | '));
      if (r.pageerrors.length) issues.push('pageerror: ' + r.pageerrors.join(' | '));
      if (r.failed.length) issues.push('failed: ' + r.failed.join(' | '));
      if (r.bad.length) issues.push('bad: ' + r.bad.join(' | '));
      if (r.offsite.length) issues.push('offsite: ' + r.offsite.join(' | '));
      if (r.brokenImgs && r.brokenImgs.length) issues.push('brokenImgs: ' + r.brokenImgs.join(' | '));
      if (r.overflow && r.overflow.scrollW > r.overflow.vw) issues.push('hscroll ' + r.overflow.scrollW + '>' + r.overflow.vw + ' ' + r.overflow.wide.join(', '));
      if (r.httpRefs && r.httpRefs.length) issues.push('http refs: ' + r.httpRefs.join(' | '));
      if (r.liveRefs) issues.push('live CDN refs: ' + r.liveRefs);
      if (issues.length) console.log(`[${name}] ${r.path}\n   ` + issues.join('\n   '));
    }
    console.log(`[${name}] ${res.length} pages audited`);
  }
})();
