#!/usr/bin/env python3
"""Read-only export of the live Shopify store (www.phloop.com) for the
WordPress/WooCommerce rebuild.

Only public URLs are read: the sitemap, the blog Atom feed, product .json
endpoints and rendered pages. Nothing is written to Shopify.

Usage:  python3 tools/export/export.py            (from the repo root)
Output: data/*.json (committed) and export/raw/ (cached HTML + images, ignored)
"""
import json
import pathlib
import re
import sys
import time
import urllib.error
import urllib.request

from bs4 import BeautifulSoup

BASE = "https://www.phloop.com"
ROOT = pathlib.Path(__file__).resolve().parents[2]
DATA = ROOT / "data"
RAW = ROOT / "export" / "raw"
UA = "phloop-migration-export/1.0"
POLICIES = ["privacy-policy", "refund-policy", "shipping-policy", "terms-of-service"]


def fetch(url, binary=False, tries=12):
    for i in range(tries):
        try:
            req = urllib.request.Request(url, headers={"User-Agent": UA})
            with urllib.request.urlopen(req, timeout=60) as r:
                body = r.read()
                time.sleep(5)  # stay well under Shopify's storefront rate limit
                return body if binary else body.decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            if e.code == 404 or i == tries - 1:
                raise
            wait = int(e.headers.get("Retry-After") or 0) or 120
            time.sleep(wait)  # 429 or 5xx: wait it out, then retry
        except Exception:
            if i == tries - 1:
                raise
            time.sleep(5 * (i + 1))
    return None


def page(path):
    """Fetch a rendered page once and cache it under export/raw/html."""
    path = path.split("#")[0]
    f = RAW / "html" / (path.strip("/").replace("/", "__") or "index") / "page.html"
    if not f.exists():
        f.parent.mkdir(parents=True, exist_ok=True)
        f.write_text(fetch(BASE + path))
    return BeautifulSoup(f.read_text(), "lxml")


def text(el):
    return re.sub(r"\s+", " ", el.get_text(" ", strip=True)).strip() if el else ""


def head_meta(s):
    def meta(attr, val):
        m = s.find("meta", attrs={attr: val})
        return m.get("content", "").strip() if m else ""
    canon = s.find("link", rel="canonical")
    ld = []
    for tag in s.find_all("script", type="application/ld+json"):
        try:
            ld.append(json.loads(tag.string or ""))
        except Exception:
            pass
    return {
        "seo_title": text(s.title),
        "seo_description": meta("name", "description"),
        "canonical": canon.get("href", "") if canon else "",
        "og_image": meta("property", "og:image"),
        "robots": meta("name", "robots"),
        "json_ld": ld,
    }


def sitemap_urls():
    idx = fetch(BASE + "/sitemap.xml")
    urls = []
    for sm in re.findall(r"<loc>([^<]+)</loc>", idx):
        for u in re.findall(r"<loc>([^<]+)</loc>", fetch(sm.replace("&amp;", "&"))):
            u = u.replace("&amp;", "&")
            if u.startswith(BASE) and "cdn.shopify.com" not in u:
                urls.append(u[len(BASE):] or "/")
    return sorted(set(urls))


def kind(path):
    for k in ("products", "collections", "pages", "policies"):
        if path.startswith(f"/{k}/"):
            return k[:-1] if k != "policies" else "policy"
    if path.startswith("/blogs/"):
        return "article" if path.count("/") >= 3 else "blog"
    return "other"


def ld_find(blocks, typ):
    """First JSON-LD object of the given @type, searching @graph lists too."""
    stack = list(blocks)
    while stack:
        b = stack.pop(0)
        if isinstance(b, list):
            stack += b
        elif isinstance(b, dict):
            t = b.get("@type")
            if t == typ or (isinstance(t, list) and typ in t):
                return b
            stack += [v for v in b.values() if isinstance(v, (list, dict))]
    return {}


def export_articles(paths):
    """One record per blog post, read from its rendered page. (The Atom feed
    only ever returns the newest 30 posts, so it can't be used for all of them.)"""
    out = []
    for path in paths:
        s = page(path)
        meta = head_meta(s)
        post = ld_find(meta["json_ld"], "BlogPosting")
        body = s.select_one(".phart__body")
        hero = s.select_one(".phart__hero-img img") or s.select_one(".phart__hero-img")
        asum = s.select_one(".asum")
        cta = None
        h3 = s.select_one(".phart__rail h3")
        if h3:
            em = h3.find("em")
            accent = text(em)
            heading = text(h3).replace(accent, "").strip() if em else text(h3)
            p = h3.find_next_sibling("p")
            cta = {"heading": heading, "heading_accent": accent, "text": text(p)}
        author = post.get("author") or {}
        if isinstance(author, list):
            author = author[0] if author else {}
        out.append({
            "handle": path.rsplit("/", 1)[-1],
            "path": path,
            "title": text(s.select_one(".phart__title") or s.find("h1")),
            "author": author.get("name", "") if isinstance(author, dict) else str(author),
            "published_at": post.get("datePublished", ""),
            "updated_at": post.get("dateModified", ""),
            "excerpt": text(asum.select_one(".asum__excerpt")) if asum and asum.select_one(".asum__excerpt") else "",
            "body_html": body.decode_contents().strip() if body else "",
            "tags": [text(t) for t in s.select(".phart__tag")],
            "image": {
                "src": (hero.get("src") if hero and hero.name == "img" else "") or "",
                "alt": (hero.get("alt") if hero and hero.name == "img" else "") or "",
            },
            "summary_points": [text(li) for li in asum.select(".asum__list li")] if asum else [],
            "cta": cta,
            **meta,
        })
    return out


def export_product(path):
    handle = path.rsplit("/", 1)[-1]
    data = json.loads(fetch(f"{BASE}/products/{handle}.json"))["product"]
    data["path"] = path
    data.update(head_meta(page(path)))
    return data


def export_repair():
    hub = page("/pages/phone-screen-repair-cost")
    brands, models, order = [], [], []
    for a in hub.select(".rcost__brands a[href*='-screen-repair-cost']"):
        slug = a["href"].rsplit("/", 1)[-1].replace("-screen-repair-cost", "")
        if slug not in order:
            order.append(slug)
    for i, slug in enumerate(order):
        path = f"/pages/{slug}-screen-repair-cost"
        s = page(path)
        h1 = s.find("h1")
        brands.append({"slug": slug, "sort_order": i, "path": path, "h1": text(h1),
                       "intro": [text(p) for p in s.select(".rbrand__intro p, .rbrand__lede")],
                       **head_meta(s)})
        for j, m in enumerate(s.select("article.rbrand__model")):
            costs = {text(tr.th): text(tr.td) for tr in m.select("table.rbrand__costs tr")}
            meta = text(m.select_one(".rbrand__meta"))
            panel, _, newp = meta.partition(" · New from ")
            img = m.select_one(".rbrand__shot img")
            models.append({
                "brand_slug": slug, "sort_order": j,
                "model": m.get("data-model"), "model_slug": m.get("id"),
                "panel": panel.strip(), "new_price": ("₹" + newp.lstrip("₹").strip()) if newp else "",
                "detail": text(m.select_one(".rbrand__detail")),
                "screen_cost": costs.get("Screen / display replacement", ""),
                "battery_cost": costs.get("Battery replacement", ""),
                "back_glass_cost": costs.get("Back glass / rear panel", ""),
                "charging_port_cost": costs.get("Charging port repair", ""),
                "camera_cost": costs.get("Rear camera repair", ""),
                "motherboard_cost": costs.get("Motherboard / logic board", ""),
                "image": {"src": img.get("src", ""), "alt": img.get("alt", "")} if img else None,
            })
    return brands, models


def export_simple(path):
    s = page(path)
    main = s.find("main") or s.body
    return {"path": path, "handle": path.rsplit("/", 1)[-1], "h1": text(s.find("h1")),
            "main_html": str(main), **head_meta(s)}


def main():
    DATA.mkdir(exist_ok=True)
    RAW.mkdir(parents=True, exist_ok=True)
    urls = sitemap_urls() + [f"/policies/{p}" for p in POLICIES]
    index = [{"path": u, "type": kind(u)} for u in urls]
    (DATA / "urls.json").write_text(json.dumps(index, indent=1))
    print("urls", len(index))

    arts = export_articles([u["path"] for u in index if u["type"] == "article"])
    (DATA / "articles.json").write_text(json.dumps(arts, indent=1, ensure_ascii=False))
    print("articles", len(arts))

    prods = [export_product(u["path"]) for u in index if u["type"] == "product"]
    (DATA / "products.json").write_text(json.dumps(prods, indent=1, ensure_ascii=False))
    print("products", len(prods))

    brands, models = export_repair()
    (DATA / "repair_brands.json").write_text(json.dumps(brands, indent=1, ensure_ascii=False))
    (DATA / "repair_models.json").write_text(json.dumps(models, indent=1, ensure_ascii=False))
    print("repair brands", len(brands), "models", len(models))

    for t, name in (("page", "pages"), ("collection", "collections"), ("policy", "policies")):
        rows = [export_simple(u["path"]) for u in index if u["type"] == t]
        (DATA / f"{name}.json").write_text(json.dumps(rows, indent=1, ensure_ascii=False))
        print(name, len(rows))
    (DATA / "home.json").write_text(json.dumps(export_simple("/"), indent=1, ensure_ascii=False))


if __name__ == "__main__":
    sys.exit(main())
