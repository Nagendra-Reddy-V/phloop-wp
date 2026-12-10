#!/usr/bin/env node
/**
 * Page-weight and Core Web Vitals lab run for the local copy (Playwright + Chromium).
 *
 *   node tools/perf/measure.js [--base http://localhost:8080] [--out file.json]
 *        [--profile mobile|desktop|both] [--no-gzip] [--pages /,/products/x] [--runs 3]
 *
 * Profiles (close to Lighthouse's presets, applied with DevTools throttling):
 *   mobile : 390x844 @2x, 4x CPU slowdown, 150 ms RTT, 1.6 Mbps down / 750 kbps up
 *   desktop: 1350x940 @1x, no CPU slowdown, 40 ms RTT, 10 Mbps down
 *
 * PHP's built-in server sends everything uncompressed; production (LiteSpeed on
 * Hostinger, like Shopify's CDN) compresses text. By default requests go through
 * a small local proxy that gzips text responses so byte counts and timings are
 * production-like; --no-gzip measures the raw local server.
 *
 * For each page it records: requests, transferred bytes by type, the largest
 * resources, 4xx responses, render-blocking resources (Resource Timing
 * renderBlockingStatus), FCP, LCP (time + element), CLS, and the bytes a
 * visitor downloads after scrolling to the bottom (lazy images included).
 * Requests to phloop.com / Shopify are blocked (never loaded) and listed as
 * liveRequestsBlocked: the local copy must not depend on the live store.
 * Timings are lab numbers on a shared dev box: use them to compare runs, not as
 * field data.
 */
'use strict';
const http = require('http');
const zlib = require('zlib');
const fs = require('fs');
const { chromium } = require('playwright');

const args = process.argv.slice(2);
const opt = (name, def) => {
	const i = args.indexOf('--' + name);
	return i >= 0 ? args[i + 1] : def;
};
const BASE = opt('base', 'http://localhost:8080').replace(/\/$/, '');
const OUT = opt('out', '');
const GZIP = !args.includes('--no-gzip');
const PROFILE = opt('profile', 'both');
const RUNS = Math.max(1, parseInt(opt('runs', '1'), 10));
const PAGES = (opt('pages', '') || [
	'/',
	'/products/phloop-bracelet-phone-holder',
	'/blogs/drops/how-to-stop-dropping-your-phone',
	'/blogs/drops',
	'/pages/phone-screen-repair-cost',
	'/pages/iphone-screen-repair-cost',
	'/collections/all',
].join(',')).split(',');

const PROFILES = {
	mobile: {
		viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true,
		userAgent: 'Mozilla/5.0 (Linux; Android 11; moto g power (2022)) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36',
		cpu: 4, net: { latency: 150, downloadThroughput: 1.6e6 / 8, uploadThroughput: 750e3 / 8 },
	},
	desktop: {
		viewport: { width: 1350, height: 940 }, deviceScaleFactor: 1, isMobile: false, hasTouch: false,
		cpu: 1, net: { latency: 40, downloadThroughput: 10e6 / 8, uploadThroughput: 10e6 / 8 },
	},
};

/** Forward proxy that gzips text responses, like the production web server. */
function startProxy() {
	const TEXT = /^(text\/|application\/(javascript|json|ld\+json|xml)|image\/svg)/;
	const server = http.createServer((req, res) => {
		const target = new URL(req.url.startsWith('http') ? req.url : BASE + req.url);
		const up = http.request({
			host: target.hostname, port: target.port || 80, path: target.pathname + target.search,
			method: req.method, headers: { ...req.headers, 'accept-encoding': 'identity' },
		}, (r) => {
			const type = r.headers['content-type'] || '';
			const gz = TEXT.test(type) && /gzip/.test(req.headers['accept-encoding'] || '');
			const headers = { ...r.headers };
			if (gz) {
				delete headers['content-length'];
				headers['content-encoding'] = 'gzip';
				headers.vary = 'Accept-Encoding';
				res.writeHead(r.statusCode, headers);
				r.pipe(zlib.createGzip({ level: 6 })).pipe(res);
			} else {
				res.writeHead(r.statusCode, headers);
				r.pipe(res);
			}
		});
		up.on('error', (e) => { res.writeHead(502); res.end(String(e)); });
		req.pipe(up);
	});
	return new Promise((ok) => server.listen(0, '127.0.0.1', () => ok(server)));
}

const kind = (type, url) => {
	if (/image\//.test(type) || /\.(jpe?g|png|webp|avif|gif|svg)(\?|$)/i.test(url)) return 'image';
	if (/font|woff2?/.test(type + url)) return 'font';
	if (/javascript/.test(type)) return 'script';
	if (/css/.test(type)) return 'css';
	if (/html/.test(type)) return 'html';
	return 'other';
};

async function measure(browser, path, name) {
	const p = PROFILES[name];
	const ctx = await browser.newContext({
		viewport: p.viewport, deviceScaleFactor: p.deviceScaleFactor, isMobile: p.isMobile,
		hasTouch: p.hasTouch, userAgent: p.userAgent,
	});
	// Never load anything from the live store or Shopify's CDN (QA rule): block and count it.
	const live = [];
	await ctx.route(/^https?:\/\/([^/]*\.)?(phloop\.com|shopify\.com|shopifycdn\.net)\//, (route) => {
		live.push(route.request().url());
		return route.abort('blockedbyclient');
	});
	const page = await ctx.newPage();
	const cdp = await ctx.newCDPSession(page);
	await cdp.send('Network.enable');
	await cdp.send('Network.setCacheDisabled', { cacheDisabled: true });
	await cdp.send('Network.emulateNetworkConditions', { offline: false, ...p.net });
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: p.cpu });

	const reqs = new Map();
	cdp.on('Network.responseReceived', (e) => {
		reqs.set(e.requestId, { url: e.response.url, status: e.response.status, type: e.response.mimeType, enc: (e.response.headers['content-encoding'] || e.response.headers['Content-Encoding'] || ''), bytes: 0, phase: phase });
	});
	cdp.on('Network.loadingFinished', (e) => {
		const r = reqs.get(e.requestId);
		if (r) r.bytes = e.encodedDataLength;
	});
	let phase = 'initial';

	await page.addInitScript(() => {
		window.__lcp = null; window.__cls = 0; window.__fcp = null;
		new PerformanceObserver((l) => {
			for (const e of l.getEntries()) {
				const el = e.element;
				window.__lcp = {
					t: Math.round(e.startTime), size: e.size, url: e.url || '',
					el: el ? (el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '')
						+ (el.tagName === 'IMG' ? '' : ' "' + (el.textContent || '').trim().slice(0, 50) + '"')) : '',
				};
			}
		}).observe({ type: 'largest-contentful-paint', buffered: true });
		new PerformanceObserver((l) => {
			for (const e of l.getEntries()) if (!e.hadRecentInput) window.__cls += e.value;
		}).observe({ type: 'layout-shift', buffered: true });
		new PerformanceObserver((l) => {
			for (const e of l.getEntries()) if (e.name === 'first-contentful-paint') window.__fcp = Math.round(e.startTime);
		}).observe({ type: 'paint', buffered: true });
	});

	const t0 = Date.now();
	const resp = await page.goto(BASE + path, { waitUntil: 'load', timeout: 180000 });
	const loadMs = Date.now() - t0;
	await page.waitForTimeout(1500);
	const vitals = await page.evaluate(() => {
		const nav = performance.getEntriesByType('navigation')[0];
		return {
			ttfb: Math.round(nav.responseStart), dcl: Math.round(nav.domContentLoadedEventEnd), load: Math.round(nav.loadEventEnd),
			fcp: window.__fcp, lcp: window.__lcp, cls: Math.round(window.__cls * 1000) / 1000,
			blocking: performance.getEntriesByType('resource').filter((e) => e.renderBlockingStatus === 'blocking').map((e) => e.name),
			lcpImg: (() => {
				const l = window.__lcp;
				if (!l || !l.url) return null;
				const img = [...document.images].find((i) => i.currentSrc === l.url);
				return img ? { loading: img.loading, fetchpriority: img.getAttribute('fetchpriority'), natural: img.naturalWidth + 'x' + img.naturalHeight, shown: img.clientWidth + 'x' + img.clientHeight } : null;
			})(),
			// When Chrome reports no LCP entry (seen on the product page: its gallery script
			// scrolls the thumbnail strip, which ends LCP recording), estimate it: the later of
			// FCP and the moment the largest image in the first viewport finished downloading.
			lcpEstimate: (() => {
				let best = null;
				for (const i of document.images) {
					const r = i.getBoundingClientRect();
					const vis = Math.max(0, Math.min(r.right, innerWidth) - Math.max(r.left, 0)) * Math.max(0, Math.min(r.bottom, innerHeight) - Math.max(r.top, 0));
					if (vis > 0 && i.currentSrc && (!best || vis > best.vis)) best = { vis, src: i.currentSrc };
				}
				const res = best && performance.getEntriesByName(best.src)[0];
				return res ? { t: Math.round(Math.max(window.__fcp || 0, res.responseEnd)), url: best.src } : null;
			})(),
			preloads: [...document.querySelectorAll('link[rel=preload][as=image]')].map((l) => l.href + (l.imageSrcset ? ' [srcset]' : '')),
		};
	});
	const initial = [...reqs.values()];

	// Scroll to the bottom, as a reader would, to count lazy-loaded bytes too.
	phase = 'scroll';
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
	await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
	await page.evaluate(async () => {
		for (let y = 0; y < document.body.scrollHeight; y += 400) { window.scrollTo(0, y); await new Promise((r) => setTimeout(r, 60)); }
	});
	await page.waitForTimeout(2000);
	const all = [...reqs.values()];
	// Intrinsic size of what was actually downloaded (naturalWidth is density-corrected under srcset).
	const oversized = await page.evaluate(async (dpr) => {
		const out = [];
		for (const i of [...document.images].filter((x) => x.complete && x.naturalWidth && x.clientWidth)) {
			const probe = new Image();
			probe.src = i.currentSrc;
			try { await probe.decode(); } catch (e) { continue; }
			const ratio = Math.round(10 * probe.naturalWidth / (i.clientWidth * dpr)) / 10;
			if (ratio > 1.5) out.push({ src: i.currentSrc.replace(location.origin, ''), file: probe.naturalWidth, shown: i.clientWidth, ratio });
		}
		return out;
	}, p.deviceScaleFactor);
	await ctx.close();

	const sum = (list) => {
		const by = {};
		for (const r of list) by[kind(r.type, r.url)] = (by[kind(r.type, r.url)] || 0) + r.bytes;
		return { requests: list.length, bytes: list.reduce((a, r) => a + r.bytes, 0), by };
	};
	const seen = new Set();
	return {
		path, profile: name, status: resp.status(), wallLoadMs: loadMs, ...vitals,
		initial: sum(initial), afterScroll: sum(all),
		errors: all.filter((r) => r.status >= 400).map((r) => `${r.status} ${r.url.replace(BASE, '')} (${r.bytes} B${r.enc ? ' ' + r.enc : ''})`),
		largest: all.slice().sort((a, b) => b.bytes - a.bytes).filter((r) => !seen.has(r.url) && seen.add(r.url)).slice(0, 8)
			.map((r) => `${Math.round(r.bytes / 1024)} KB ${r.url.replace(BASE, '')} [${r.phase}]`),
		oversized: oversized.slice(0, 12), oversizedCount: oversized.length,
		liveRequestsBlocked: [...new Set(live)],
	};
}

(async () => {
	const proxy = GZIP ? await startProxy() : null;
	const browser = await chromium.launch({
		proxy: proxy ? { server: 'http://127.0.0.1:' + proxy.address().port, bypass: '<-loopback>' } : undefined,
	});
	const results = [];
	const names = PROFILE === 'both' ? ['mobile', 'desktop'] : [PROFILE];
	for (const path of PAGES) {
		for (const n of names) {
			// Several runs: keep the one with the median LCP (timings on a shared box are noisy).
			const runs = [];
			for (let i = 0; i < RUNS; i++) runs.push(await measure(browser, path, n));
			const lcpOf = (x) => (x.lcp ? x.lcp.t : x.lcpEstimate ? x.lcpEstimate.t : 0);
			runs.sort((a, b) => lcpOf(a) - lcpOf(b));
			const r = runs[Math.floor(runs.length / 2)];
			r.runs = runs.map((x) => ({ fcp: x.fcp, lcp: lcpOf(x), ttfb: x.ttfb }));
			results.push(r);
			const kb = (b) => Math.round(b / 1024);
			console.log(`${n.padEnd(7)} ${path.padEnd(48)} req ${r.initial.requests}/${r.afterScroll.requests}  ${kb(r.initial.bytes)}/${kb(r.afterScroll.bytes)} KB  img ${kb(r.initial.by.image || 0)}/${kb(r.afterScroll.by.image || 0)} KB  FCP ${r.fcp}  LCP ${r.lcp ? r.lcp.t : (r.lcpEstimate ? '~' + r.lcpEstimate.t : '-')} (${(r.lcp ? (r.lcp.url || r.lcp.el) : r.lcpEstimate ? 'est. ' + r.lcpEstimate.url : '').replace(BASE, '').slice(-70)})  CLS ${r.cls}  blocking ${r.blocking.length}  4xx ${r.errors.length}  oversized ${r.oversizedCount}  live-blocked ${r.liveRequestsBlocked.length}`);
		}
	}
	await browser.close();
	if (proxy) proxy.close();
	if (OUT) fs.writeFileSync(OUT, JSON.stringify({ base: BASE, gzip: GZIP, when: new Date().toISOString(), results }, null, 1));
})().catch((e) => { console.error(e); process.exit(1); });
