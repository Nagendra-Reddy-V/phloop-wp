const { chromium } = require('playwright');
const B = 'http://localhost:8080';
(async () => {
  const b = await chromium.launch();
  for (const [vp, opts] of [['desktop', { viewport: { width: 1440, height: 900 } }], ['mobile', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    const ctx = await b.newContext({ ...opts, deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    const errs = []; page.on('pageerror', e => errs.push(String(e)));
    await page.goto(B + '/', { waitUntil: 'load' });
    const r = await page.request.post(B + '/cart/add.js', { data: { id: 45138237423731, quantity: 10 } });
    console.log(vp, 'pre-add 10:', r.status());
    await page.reload({ waitUntil: 'load' }); await page.waitForTimeout(800);
    console.log(vp, 'badge after reload:', await page.$eval('.header__cart-count', e => e.textContent + ' ' + e.style.display));
    const btn = page.locator('[data-add-to-cart]').nth(1);
    await btn.scrollIntoViewIfNeeded();
    await btn.click();
    await page.waitForTimeout(700);
    console.log(vp, '11th add -> button text:', JSON.stringify(await btn.textContent()));
    await page.waitForTimeout(2600);
    console.log(vp, 'button after 2.5s:', JSON.stringify((await btn.textContent()).trim()), 'disabled=', await btn.isDisabled());
    // open drawer with item, screenshot
    await page.evaluate(() => scrollTo(0, 0));
    await page.click('.header__cart-btn[data-cart-open]'); await page.waitForTimeout(700);
    await page.screenshot({ path: `cart-drawer-${vp}.png` });
    console.log(vp, 'drawer lines:', await page.$$eval('#cartDrawerBody .cart-item', x => x.length), 'total', await page.textContent('#cartTotal'), 'focus', await page.evaluate(() => document.activeElement.className));
    // decrement in drawer
    await page.click('#cartDrawerBody [data-cart-dec]'); await page.waitForTimeout(900);
    console.log(vp, 'after -:', await page.textContent('#cartDrawerBody [data-qty]'), await page.textContent('#cartTotal'));
    // stale line: remove it behind the drawer's back, then press +
    const cart = await (await page.request.get(B + '/cart.js')).json();
    await page.request.post(B + '/cart/change.js', { data: { id: cart.items[0].key, quantity: 0 } });
    await page.click('#cartDrawerBody [data-cart-inc]'); await page.waitForTimeout(1500);
    console.log(vp, 'stale +: badge', JSON.stringify(await page.$eval('.header__cart-count', e => e.textContent + '/' + e.style.display)), 'drawer:', (await page.textContent('#cartDrawerBody')).trim().slice(0, 60), 'pageerrors:', errs.length ? errs : 'none');
    await page.request.post(B + '/cart/clear.js');
    await ctx.close();
  }
  await b.close();
})();
