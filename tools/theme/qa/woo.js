const { chromium } = require('playwright');
const B = 'http://localhost:8080';
const out = process.argv[2] || 'woo';
require('fs').mkdirSync(out, { recursive: true });
(async () => {
  const b = await chromium.launch();
  for (const [vp, o] of [['desktop', { viewport: { width: 1440, height: 900 } }], ['mobile', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    const ctx = await b.newContext({ ...o, deviceScaleFactor: 1, reducedMotion: 'reduce' });
    const page = await ctx.newPage();
    const errs = []; page.on('pageerror', e => errs.push(String(e))); page.on('console', m => { if (m.type() === 'error') errs.push(m.text().slice(0, 150)); });
    const shot = async (name) => { await page.waitForTimeout(1800); await page.screenshot({ path: `${out}/${name}__${vp}__local.png`, fullPage: true }); const sw = await page.evaluate(() => document.documentElement.scrollWidth); console.log(vp, name, 'scrollW', sw, 'h1', await page.$$eval('h1', h => h.map(x => x.textContent.trim()).join('|')), errs.splice(0).join(' || ')); };
    await page.goto(B + '/cart', { waitUntil: 'load' }); await shot('cart-empty');
    await page.request.post(B + '/cart/add.js', { data: { id: 45138237423731, quantity: 1 } });
    await page.goto(B + '/cart', { waitUntil: 'load' }); await shot('cart');
    await page.goto(B + '/checkout', { waitUntil: 'load' }); await shot('checkout');
    await page.request.post(B + '/cart/clear.js');
    await page.goto(B + '/account', { waitUntil: 'load' }); await shot('account');
    await page.goto(B + '/search?q=bracelet', { waitUntil: 'load' }); await shot('search');
    await ctx.close();
  }
  await b.close();
})();
