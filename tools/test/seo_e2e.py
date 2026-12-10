"""End-to-end SEO checks for the local WordPress copy (requests go only to localhost).

What it checks, against the cached live data in export/raw:
  urls       every URL in the live sitemaps answers 200 at the same path (no redirect)
  variants   trailing slash, uppercase, ?variant=, ?page=N, /collections/*/products/*,
             .json/.js, feeds, tag pages, search, account, old WordPress-style URLs:
             each must be a 200 with a canonical to the right URL, a 301 to it, or a
             404/noindex - never a second indexable copy
  redirects  the 10 Shopify redirects (data/redirects.json) are 301s to the right target
  head       per page: one title/description/canonical/robots, canonical = own URL,
             noindex where it must be, JSON-LD parses, no duplicate Product/Organization,
             top-level JSON-LD blocks no more than live, BreadcrumbList where live has it,
             Product offers = WooCommerce prices/stock, og:image resolves
  crawl      every internal link and image/script/style/og/JSON-LD URL on every crawled
             page: 404s, Shopify CDN references, absolute http://localhost in stored content
  http       X-Robots-Tag, no Link: wp-json / shortlink / X-Pingback headers, 404 = live design

Usage: python3 tools/test/seo_e2e.py [--only=urls,variants,...] [http://localhost:8080]
Exit code 1 when any FAIL is printed.
"""
import collections
import html
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

import warnings

from bs4 import BeautifulSoup, XMLParsedAsHTMLWarning

warnings.filterwarnings("ignore", category=XMLParsedAsHTMLWarning)

ROOT = Path(__file__).resolve().parents[2]
ARGS = [a for a in sys.argv[1:] if not a.startswith("--")]
LOCAL = (ARGS[0] if ARGS else "http://localhost:8080").rstrip("/")
ONLY = next((a.split("=", 1)[1].split(",") for a in sys.argv if a.startswith("--only=")), None)
HOST = urllib.parse.urlparse(LOCAL).netloc
LIVE = "https://www.phloop.com"
FAILS = []
WARNS = []


def fail(section, msg):
    FAILS.append((section, msg))
    print(f"  FAIL [{section}] {msg}")


def warn(section, msg):
    WARNS.append((section, msg))
    print(f"  warn [{section}] {msg}")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


OPENER = urllib.request.build_opener(NoRedirect)
_cache = {}


def fetch(path_or_url, method="GET"):
    """(status, headers, body, location) without following redirects."""
    url = path_or_url if path_or_url.startswith("http") else LOCAL + path_or_url
    key = (method, url)
    if key in _cache:
        return _cache[key]
    req = urllib.request.Request(url, method=method, headers={"User-Agent": "phloop-seo-qa"})
    try:
        with OPENER.open(req, timeout=60) as r:
            res = (r.status, r.headers, r.read().decode("utf-8", "replace") if method == "GET" else "", None)
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace") if method == "GET" else ""
        res = (e.code, e.headers, body, e.headers.get("Location"))
    except Exception as e:  # noqa: BLE001
        res = (0, {}, str(e), None)
    _cache[key] = res
    return res


def rel(url):
    """Path+query of a local/live absolute URL, or None if it is another host."""
    u = urllib.parse.urlparse(urllib.parse.urljoin(LOCAL + "/", url))
    if u.netloc not in (HOST, "www.phloop.com", "phloop.com"):
        return None
    return (u.path or "/") + (f"?{u.query}" if u.query else "")


def head_facts(body):
    s = BeautifulSoup(body, "lxml")
    h = s.head or s
    return s, {
        "title": h.find_all("title"),
        "description": h.find_all("meta", attrs={"name": "description"}),
        "canonical": h.find_all("link", rel="canonical"),
        "robots": h.find_all("meta", attrs={"name": "robots"}),
        "og_image": [m.get("content", "") for m in h.find_all("meta", property="og:image")],
    }


def canonical_of(body):
    _, f = head_facts(body)
    return rel(f["canonical"][0]["href"]) if f["canonical"] else None


def robots_of(body):
    _, f = head_facts(body)
    return f["robots"][0].get("content", "") if f["robots"] else ""


def ld_blocks(soup):
    out = []
    for t in soup.find_all("script", type="application/ld+json"):
        try:
            out.append((json.loads(t.string or ""), t.find_parent("head") is not None))
        except Exception as e:  # noqa: BLE001
            out.append((e, t.find_parent("head") is not None))
    return out


def walk(x):
    if isinstance(x, list):
        for y in x:
            yield from walk(y)
    elif isinstance(x, dict):
        yield x
        for v in x.values():
            yield from walk(v)


def top_nodes(block):
    """The top-level entities of a JSON-LD block (a @graph's members, or the block itself)."""
    if isinstance(block, list):
        return [n for b in block for n in top_nodes(b)]
    if isinstance(block, dict) and "@graph" in block:
        return [n for n in block["@graph"] if isinstance(n, dict)]
    return [block] if isinstance(block, dict) else []


def types_of(node):
    t = node.get("@type", "")
    return t if isinstance(t, list) else [t]


# ------------------------------------------------------------------ inputs

def live_sitemap_paths():
    paths = []
    for f in sorted((ROOT / "export/raw/seo").glob("sitemap_*.xml")):
        for loc in re.findall(r"<loc>https://www\.phloop\.com([^<]*)</loc>", f.read_text()):
            paths.append(loc or "/")
    return paths


def live_html(path):
    if path.startswith("/blogs/drops?page="):
        f = ROOT / f"export/raw/blog/page{path.split('=')[1]}.html"
    else:
        name = "index" if path == "/" else path.strip("/").replace("/", "__")
        f = ROOT / "export/raw/html" / name / "page.html"
    return f.read_text() if f.exists() else None


def woo_variants():
    """Shopify variant id -> (price, in_stock) straight from WooCommerce, via WP-CLI."""
    code = (
        "$o=[];foreach(wc_get_products(['limit'=>-1,'type'=>['variable','simple']]) as $p){"
        "foreach(($p->is_type('variable')?$p->get_children():[$p->get_id()]) as $v){$x=wc_get_product($v);"
        "$o[(string)phloop_public_variant_id($v)]=[(float)$x->get_price(),$x->is_in_stock(),(float)$x->get_regular_price()];}}"
        "echo json_encode($o);"
    )
    cmd = ["php", "-d", "memory_limit=512M", "-d", "error_reporting=0", str(ROOT / "local/wp-cli.phar"), "--allow-root",
           f"--path={ROOT / 'local/site'}", "eval", code]
    try:
        out = subprocess.run(cmd, capture_output=True, text=True, timeout=120).stdout
        return json.loads(out[out.index("{"):])
    except Exception as e:  # noqa: BLE001
        warn("head", f"could not read WooCommerce prices via WP-CLI: {e}")
        return {}


# ------------------------------------------------------------------ sections

def check_urls(paths):
    print("\n== urls: every live sitemap URL answers 200 at the same path")
    ok = 0
    for p in paths:
        st, hd, body, loc = fetch(p)
        if st != 200:
            fail("urls", f"{p} -> {st} {loc or ''}")
            continue
        if "text/html" not in (hd.get("Content-Type") or ""):
            ok += 1
            continue
        c = canonical_of(body)
        if c != p:
            fail("urls", f"{p} canonical is {c}")
            continue
        ok += 1
    print(f"  {ok}/{len(paths)} OK")


def expect(path, *, status=None, location=None, canonical=None, noindex=None, ctype=None, gone_ok=False):
    """One variant-URL expectation. location/canonical are local paths."""
    st, hd, body, loc = fetch(path)
    got = f"{st}" + (f" -> {rel(loc)}" if loc else "")
    problems = []
    if gone_ok and st in (404, 410):
        print(f"  ok   {path}  ({st})")
        return
    if status is not None and st not in (status if isinstance(status, tuple) else (status,)):
        problems.append(f"status {got}, want {status}")
    if location is not None and (not loc or rel(loc) != location):
        problems.append(f"redirect {got}, want -> {location}")
    if st == 200 and canonical is not None and (hd.get("Content-Type") or "").startswith("text/html"):
        c = canonical_of(body)
        if c != canonical:
            problems.append(f"canonical {c}, want {canonical}")
    if st == 200 and noindex is not None:
        ni = "noindex" in robots_of(body).lower() or "noindex" in (hd.get("X-Robots-Tag") or "").lower()
        if ni != noindex:
            problems.append(f"noindex={ni}, want {noindex}")
    if ctype and st == 200 and ctype not in (hd.get("Content-Type") or ""):
        problems.append(f"content-type {hd.get('Content-Type')}, want {ctype}")
    if problems:
        fail("variants", f"{path}: " + "; ".join(problems))
    else:
        print(f"  ok   {path}  ({got})")


def check_variants():
    print("\n== variants: no URL variant exposes a second indexable copy")
    prod = "/products/phloop-bracelet-phone-holder"
    art = "/blogs/drops/what-is-phloop"
    # trailing slash, case, /index
    for p in (prod, "/pages/faq", "/blogs/drops", art, "/collections/all", "/policies/refund-policy"):
        expect(p + "/", status=301, location=p)
        # owner decision: uppercase paths 301 to lowercase
        expect(p.upper(), status=301, location=p)
    expect("/Pages/Faq", status=301, location="/pages/faq")
    expect("/blogs/drops/tagged/CEIR", status=301, location="/blogs/drops/tagged/ceir")
    expect("/COLLECTIONS/ALL" + prod.upper(), status=200, canonical=prod, noindex=False)
    for p in ("/index", prod + "/index", "/pages/faq/index"):
        expect(p, status=(301, 404), gone_ok=True)
    # Shopify variant links
    for vid in ("45138237423731", "45214919950451", "1"):
        expect(f"{prod}?variant={vid}", status=200, canonical=prod, noindex=False)
    # collection-scoped product URLs (Shopify serves them with a canonical to /products/...)
    for c in ("/collections/all", "/collections/bracelet-phone-holder"):
        expect(f"{c}{prod}", status=200, canonical=prod, noindex=False)
        expect(f"{c}{prod}?variant=45138237423731", status=200, canonical=prod, noindex=False)
    # product JSON endpoints (not HTML, must not be indexable)
    for ext in (".json", ".js"):
        expect(prod + ext, status=200, noindex=True, ctype="application/json")
    expect(prod + ".oembed", status=(200, 404), gone_ok=True)
    # blog pagination: ?page=N is the canonical form, WordPress's /page/N is not a second copy
    expect("/blogs/drops?page=1", status=(200, 301), canonical="/blogs/drops")
    expect("/blogs/drops?page=2", status=200, canonical="/blogs/drops?page=2", noindex=False)
    expect("/blogs/drops/page/2", status=301, location="/blogs/drops?page=2")
    expect("/blogs/drops?page=999", status=(200, 404), gone_ok=True)
    # owner decision: tag pages are noindex, follow
    expect("/blogs/drops/tagged/anti-theft", status=200, canonical="/blogs/drops/tagged/anti-theft", noindex=True)
    expect("/blogs/drops/tagged/anti-theft/page/2", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/tagged/anti-theft+ceir", status=(200, 404), gone_ok=True)
    # live cache has /tagged/phone-theft, a tag no article carries (Shopify showed the unfiltered blog)
    expect("/blogs/drops/tagged/phone-theft", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/tagged/no-such-tag-xyz", status=404)
    # feeds
    expect("/blogs/drops.atom", status=200, ctype="application/atom+xml", noindex=False)
    expect("/blogs/drops/tagged/anti-theft.atom", status=200, ctype="application/atom+xml")
    for p in ("/feed", "/feed/atom", "/feed/rss2", "/blogs/drops/feed", "/rss"):
        expect(p, status=301, location="/blogs/drops.atom")
    expect("/comments/feed", status=(301, 404), gone_ok=True)
    expect(art + "/feed", status=301, location=art)
    expect("/blogs/drops/tagged/anti-theft/feed", status=301, location="/blogs/drops/tagged/anti-theft.atom")
    # search, account (noindex; Shopify paths)
    expect("/search", status=200, noindex=True)
    expect("/search?q=phone", status=200, noindex=True)
    expect("/?s=phone", status=(200, 301), noindex=True)
    expect("/account", status=200, noindex=True)
    expect("/account/login", status=(200, 301, 302), noindex=True)
    expect("/account/register", status=(200, 301, 302), noindex=True)
    expect("/cart", status=200, noindex=True)
    expect("/checkout", status=(200, 302), noindex=True)
    # machine-readable pages
    # the assistant is switched off on live; its data URL is robots-disallowed: 404 or noindex JSON
    expect("/pages/assistant-data", status=(200, 404), gone_ok=True, noindex=True)
    expect("/llms.txt", status=301, location="/pages/llms")
    expect("/pages/llms", status=200, ctype="text/plain")
    expect("/agents.md", status=200)
    expect("/sitemap_agentic_discovery.xml", status=200, ctype="xml")
    expect("/sitemap_products_1.xml?from=8304371499123&to=8304371499123", status=200, ctype="xml")
    expect("/robots.txt", status=200, ctype="text/plain")
    # WordPress-only URL kinds
    expect("/?p=1", status=(301, 404), gone_ok=True)
    expect("/?page_id=2", status=(301, 404), gone_ok=True)
    expect("/?attachment_id=1", status=(301, 404), gone_ok=True)
    expect("/page/2", status=(301, 404), gone_ok=True)
    expect("/wp-sitemap.xml", status=(301, 404), gone_ok=True)
    expect("/category/uncategorized", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/category/uncategorized", status=(301, 404), gone_ok=True)
    expect("/author/admin", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/author/admin", status=301, location="/blogs/drops")
    expect("/?author=1", status=301, location="/blogs/drops")
    expect("/2026/10", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/2026", status=(301, 404), gone_ok=True)
    expect(art + "/embed", status=301, location=art)
    expect(art + "/amp", status=(301, 404), gone_ok=True)
    expect(art + "?replytocom=1", status=(200, 301), canonical=art)
    expect(art + "?page=2", status=200, canonical=art)
    expect(prod + "?page=2", status=200, canonical=prod)
    expect(prod + "?utm_source=x", status=200, canonical=prod)
    expect("/?p=213", status=(301, 404), gone_ok=True)
    expect("/?product=phloop-bracelet-phone-holder", status=(200, 301), canonical=prod)
    expect("/?post_type=product", status=(200, 301), canonical="/collections/all")
    expect("/?pagename=pages/faq", status=(200, 301), canonical="/pages/faq")
    expect("/index.php/products/phloop-bracelet-phone-holder", status=301, location=prod)
    expect("/?feed=rss2", status=301, location="/blogs/drops.atom")
    expect("/cdn/shop/t/4/assets/product-on-hand-tether1.jpeg?v=1", status=301, location="/wp-content/themes/phloop/assets/product-on-hand-tether1.jpeg")
    expect("/cdn/shop/files/Nagendra_R_Phloop_Founder.png?v=1&width=800", status=301)
    expect("/collections/all?page=2", status=200, canonical="/collections/all")
    expect("/collections/all/page/2", status=(301, 404), gone_ok=True)
    expect("/collections/all?sort_by=price-ascending", status=200, canonical="/collections/all")
    expect("/shop", status=(301, 404), gone_ok=True)
    expect("/product/phloop-bracelet-phone-holder", status=(301, 404), gone_ok=True)
    expect("/product-tag/x", status=(301, 404), gone_ok=True)
    expect("/blogs/drops/what-is-phloop/attachment-xyz", status=(301, 404), gone_ok=True)
    expect("/collections", status=301)
    expect("/pages", status=301)
    expect("/policies", status=301)
    expect("/blogs", status=301)
    expect("/404", status=404)
    expect("/no-such-page-xyz", status=404)
    # attachment pages for real attachments
    st, _, body, _ = fetch("/wp-json/wp/v2/media?per_page=3&_fields=id,link")
    try:
        for m in json.loads(body):
            expect(f"/?attachment_id={m['id']}", status=(301, 404), gone_ok=True)
            lp = rel(m["link"])
            if lp:
                expect(lp, status=(301, 404), gone_ok=True)
    except Exception:  # noqa: BLE001
        print("  (media REST listing unavailable; attachment pages checked by id only)")
        for i in (20, 50, 100):
            expect(f"/?attachment_id={i}", status=(301, 404), gone_ok=True)


def check_redirects():
    print("\n== redirects: the 10 Shopify redirects")
    for r in json.loads((ROOT / "data/redirects.json").read_text()):
        st, _, _, loc = fetch(r["path"])
        if st != 301 or rel(loc or "") != r["target"]:
            fail("redirects", f"{r['path']} -> {st} {loc}, want 301 {r['target']}")
        else:
            # and the target itself must be a 200
            t = r["target"]
            st2, _, _, loc2 = fetch(t)
            if st2 != 200:
                fail("redirects", f"{r['path']} target {t} answers {st2} {loc2 or ''}")
            else:
                print(f"  ok   {r['path']} -> 301 {t}")


def check_head(pages, prices):
    print("\n== head: one title/description/canonical/robots, JSON-LD, offers, og:image")
    og_seen = {}
    for p in pages:
        st, hd, body, _ = fetch(p)
        if st != 200 or "text/html" not in (hd.get("Content-Type") or ""):
            continue
        soup, f = head_facts(body)
        for k in ("title", "description", "canonical", "robots"):
            if len(f[k]) != 1:
                fail("head", f"{p}: {len(f[k])} <{k}> tags")
        body_titles = [t for t in soup.find_all("title") if not t.find_parent("head") and not t.find_parent("svg")]
        if body_titles:
            fail("head", f"{p}: <title> outside <head>")
        blocks = ld_blocks(soup)
        nodes = []
        for b, _inhead in blocks:
            if isinstance(b, Exception):
                fail("head", f"{p}: JSON-LD does not parse: {b}")
                continue
            nodes += top_nodes(b)
        tcount = collections.Counter(t for n in nodes for t in types_of(n))
        for t in ("Product", "Organization", "WebSite"):  # never more than one, whatever live does
            if tcount[t] > 1:
                fail("head", f"{p}: {tcount[t]} top-level {t} entities")
        lh = live_html(p)
        if lh:
            lsoup = BeautifulSoup(lh, "lxml")
            lnodes = [n for b, _ in ld_blocks(lsoup) if not isinstance(b, Exception) for n in top_nodes(b)]
            lcount = collections.Counter(t for n in lnodes for t in types_of(n))
            for t in sorted(set(lcount) | set(tcount)):
                if tcount[t] != lcount[t]:
                    fail("head", f"{p}: {tcount[t]} top-level {t} JSON-LD entities, live has {lcount[t]}")
            lb = any("BreadcrumbList" in types_of(n) for b, _ in ld_blocks(lsoup) if not isinstance(b, Exception) for n in walk(b))
            bb = any("BreadcrumbList" in types_of(n) for n in walk(nodes))
            if lb and not bb:
                fail("head", f"{p}: BreadcrumbList missing (live has it)")
        # Product offers = WooCommerce
        for n in walk(nodes):
            if "Product" not in types_of(n) or not prices:
                continue
            offers = n.get("offers") or []
            offers = offers if isinstance(offers, list) else [offers]
            for o in walk(offers):
                if "Offer" not in types_of(o):
                    continue
                m = re.search(r"variant=(\d+)", o.get("url", ""))
                if not m:
                    continue
                w = prices.get(m.group(1))
                if not w:
                    fail("head", f"{p}: offer for variant {m.group(1)} has no WooCommerce variation")
                    continue
                if abs(float(o.get("price", -1)) - w[0]) > 0.001:
                    fail("head", f"{p}: offer {o.get('name')} price {o.get('price')} != WooCommerce {w[0]}")
                avail = "InStock" in str(o.get("availability", ""))
                if avail != bool(w[1]):
                    fail("head", f"{p}: offer {o.get('name')} availability {o.get('availability')} != Woo in_stock={w[1]}")
            lo = n.get("offers")
            if isinstance(lo, dict) and lo.get("@type") == "AggregateOffer":
                lows = [v[0] for v in prices.values()]
                if float(lo.get("lowPrice", -1)) != min(lows):
                    fail("head", f"{p}: AggregateOffer lowPrice {lo.get('lowPrice')} != {min(lows)}")
        # og:image resolves
        for og in f["og_image"]:
            if og not in og_seen:
                r = rel(og)
                og_seen[og] = fetch(r, "HEAD")[0] if r else 0
            if og_seen[og] != 200:
                fail("head", f"{p}: og:image {og} -> {og_seen[og]}")
        # response headers
        for h in ("Link", "X-Pingback"):
            v = hd.get(h) or ""
            if "wp-json" in v or "shortlink" in v or (h == "X-Pingback" and v):
                fail("http", f"{p}: header {h}: {v}")
        if "noindex" in (hd.get("X-Robots-Tag") or ""):
            fail("http", f"{p}: X-Robots-Tag {hd.get('X-Robots-Tag')} on an indexable page")
        if "noindex" in robots_of(body):
            fail("head", f"{p}: robots meta is noindex on a sitemap page")
    print(f"  {len(pages)} pages checked")


URL_ATTRS = (("a", "href"), ("link", "href"), ("img", "src"), ("img", "srcset"), ("img", "data-src"),
             ("source", "srcset"), ("source", "src"), ("script", "src"), ("video", "src"), ("video", "poster"),
             ("iframe", "src"), ("meta", "content"))  # form actions are POST endpoints, not crawled


def urls_in(soup):
    found = []
    for tag, attr in URL_ATTRS:
        for t in soup.find_all(tag):
            v = t.get(attr)
            if not v:
                continue
            if tag == "meta" and not (t.get("property") in ("og:image", "og:image:secure_url", "og:url") or t.get("name") == "twitter:image"):
                continue
            if attr == "srcset":
                found += [(tag, attr, c.strip().split(" ")[0]) for c in v.split(",") if c.strip()]
            else:
                found.append((tag, attr, v))
    for t in soup.find_all(style=True):
        found += [("style", "url", u) for u in re.findall(r"url\(['\"]?([^'\")]+)", t["style"])]
    for b, _ in ld_blocks(soup):
        if isinstance(b, Exception):
            continue
        for n in walk(b):
            for k, v in n.items():
                for s in (v if isinstance(v, list) else [v]):
                    if isinstance(s, str) and re.match(r"^(https?:)?//", s) and k not in ("@context", "@type", "sameAs", "availability", "itemCondition", "returnPolicyCategory", "returnMethod", "returnFees", "refundType"):
                        found.append(("ld+json", k, s))
    return found


def check_crawl(seed):
    print("\n== crawl: internal links and assets on every reachable page")
    queue, seen_pages, assets = list(seed), set(), collections.defaultdict(set)
    cdn = collections.defaultdict(set)
    while queue and len(seen_pages) < 800:
        p = queue.pop(0)
        if p in seen_pages:
            continue
        seen_pages.add(p)
        st, hd, body, _ = fetch(p)
        if st != 200 or "text/html" not in (hd.get("Content-Type") or ""):
            continue
        soup = BeautifulSoup(body, "lxml")
        raw = body
        for m in re.findall(r"""(?:https?:)?(?:\\?/\\?/)(?:cdn\.shopify\.com|www\.phloop\.com\\?/cdn\\?/shop)[^"'\s)<>]*""", raw):
            cdn[m.replace("\\/", "/").replace("\\u0026", "&")].add(p)
        for tag, attr, u in urls_in(soup):
            u = html.unescape(u)
            if u.startswith(("mailto:", "tel:", "javascript:", "#", "data:", "sms:", "whatsapp:")):
                continue
            r = rel(u)
            if r is None:
                continue
            if re.search(r"(^|/)cdn/shop/", r):
                cdn[u].add(p)
            path = r.split("#")[0]
            if not path:
                continue
            assets[path].add(p)
            if tag == "a" and not re.search(r"\.(jpe?g|png|webp|gif|svg|pdf|xml|txt|json|js|css|atom)(\?|$)", path):
                q = urllib.parse.urlparse(path)
                keep = "?" + q.query if q.query and re.match(r"^page=\d+$", q.query) else ""
                nxt = q.path + keep
                if nxt not in seen_pages and not q.path.startswith(("/wp-", "/cart", "/checkout", "/account")):
                    queue.append(nxt)
    print(f"  crawled {len(seen_pages)} pages, {len(assets)} distinct local URLs referenced")
    bad = 0
    for path, refs in sorted(assets.items()):
        st, _, _, loc = fetch(path, "HEAD") if re.search(r"\.\w{2,5}(\?|$)", path) and "/wp-content/" in path else fetch(path)
        if st == 404 or st == 0 or st >= 500:
            bad += 1
            fail("crawl", f"{path} -> {st} (linked from {len(refs)} pages, e.g. {sorted(refs)[0]})")
        elif st in (301, 302) and not path.startswith(("/cart", "/checkout", "/account")):
            warn("crawl", f"{path} -> {st} {rel(loc or '')} (internal link to a redirect, {len(refs)} pages, e.g. {sorted(refs)[0]})")
    for u, refs in sorted(cdn.items()):
        fail("crawl", f"Shopify CDN reference {u[:140]} on {len(refs)} pages, e.g. {sorted(refs)[0]}")
    # Absolute URLs that PHP builds from home_url() at request time are portable; what
    # must not hold this host is what is stored (posts, pages, meta): checked in the database.
    check_stored_content()
    return seen_pages


def check_stored_content():
    """Stored content (posts, pages, products, their meta) must not hold this host's absolute URLs."""
    import glob
    import sqlite3
    base = ROOT / "local/site/wp-content/database"
    dbs = glob.glob(str(base / ".ht*/.ht.sqlite")) + glob.glob(str(base / "*/.ht.sqlite"))
    if not dbs:
        warn("crawl", "no SQLite database found; stored-content check skipped")
        return
    c = sqlite3.connect(f"file:{dbs[0]}?mode=ro", uri=True)
    like = f"%{HOST}%"
    rows = c.execute(
        "SELECT post_type, post_name FROM wp_posts WHERE post_status IN ('publish','private','inherit') "
        "AND post_type NOT IN ('revision','phloop_entry','shop_order','shop_order_placehold') AND post_content LIKE ?", (like,)).fetchall()
    rows += c.execute(
        "SELECT p.post_type, p.post_name || ' meta ' || m.meta_key FROM wp_postmeta m JOIN wp_posts p ON p.ID = m.post_id "
        "WHERE p.post_type NOT IN ('revision','phloop_entry','shop_order','shop_order_placehold') AND m.meta_value LIKE ?", (like,)).fetchall()
    rows += c.execute("SELECT 'term', meta_key FROM wp_termmeta WHERE meta_value LIKE ?", (like,)).fetchall()
    for t, n in rows:
        fail("crawl", f"stored {t} {n} contains an absolute {HOST} URL")
    print(f"  stored content: {len(rows)} rows with absolute {HOST} URLs")


def check_http():
    print("\n== http: headers and the 404 page")
    st, hd, body, _ = fetch("/no-such-page-xyz")
    if st != 404:
        fail("http", f"404 page answers {st}")
    live = (ROOT / "export/raw/404.html").read_text()

    def main_text(h):
        m = BeautifulSoup(h, "lxml").find("main")
        return re.sub(r"\s+", " ", m.get_text(" ", strip=True)) if m else ""
    a, b = main_text(live), main_text(body)
    if a != b:
        fail("http", f"404 <main> text differs from live: live={a[:120]!r} local={b[:120]!r}")
    else:
        print("  ok   404 status and live 404 <main>")
    if BeautifulSoup(body, "lxml").find("link", rel="canonical"):
        warn("http", "404 page carries a canonical")
    for p in ("/", "/products/phloop-bracelet-phone-holder", "/blogs/drops/what-is-phloop", "/pages/faq", "/blogs/drops"):
        _, hd, _, _ = fetch(p)
        for k, v in hd.items():
            if k.lower() == "link" and ("wp-json" in v or "shortlink" in v):
                fail("http", f"{p}: Link header leaks {v}")
            if k.lower() == "x-pingback":
                fail("http", f"{p}: X-Pingback header {v}")
    for p in ("/cart", "/checkout", "/account", "/search", "/pages/assistant-data", "/products/phloop-bracelet-phone-holder.json", "/wp-json/"):
        st, hd, body, loc = fetch(p)
        if st == 200:
            xr = hd.get("X-Robots-Tag") or ""
            meta_ni = "noindex" in robots_of(body)
            if "noindex" not in xr and not meta_ni:
                fail("http", f"{p}: 200 without noindex (meta or X-Robots-Tag)")
            else:
                print(f"  ok   {p} noindex ({'header' if 'noindex' in xr else 'meta'})")


def main():
    want = lambda s: ONLY is None or s in ONLY  # noqa: E731
    paths = live_sitemap_paths()
    pages = paths + [f"/blogs/drops?page={n}" for n in range(2, 7)]
    if want("urls"):
        check_urls(paths)
    if want("variants"):
        check_variants()
    if want("redirects"):
        check_redirects()
    if want("head"):
        check_head(pages, woo_variants())
    if want("crawl"):
        crawled = check_crawl(pages)
        if want("head"):
            extra = [p for p in crawled if p not in pages and fetch(p)[0] == 200 and "text/html" in (fetch(p)[1].get("Content-Type") or "")
                     and "noindex" not in robots_of(fetch(p)[2])]
            if extra:
                print(f"\n== head (pages found by the crawl, not in the sitemaps: {len(extra)})")
                check_head(sorted(extra), {})
    if want("http"):
        check_http()
    print(f"\n{len(FAILS)} FAIL, {len(WARNS)} warn")
    by = collections.Counter(s for s, _ in FAILS)
    if by:
        print("  by section: " + ", ".join(f"{k} {v}" for k, v in by.items()))
    sys.exit(1 if FAILS else 0)


if __name__ == "__main__":
    main()
