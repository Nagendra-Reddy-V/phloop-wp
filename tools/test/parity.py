"""Compare every local page with its cached live Shopify render.

Offline for the live side (export/raw/html, filled by export.py); requests go
only to the local site. Checks status, <title>, meta description, canonical
path, robots, H1, JSON-LD @types and how much of the live <main> text survives.
Usage: python3 tools/test/parity.py [http://localhost:8080]
"""
import difflib
import json
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[2]
ARGS = [a for a in sys.argv[1:] if not a.startswith("--")]
LOCAL = (ARGS[0] if ARGS else "http://localhost:8080").rstrip("/")


def facts(html):
    s = BeautifulSoup(html, "lxml")
    meta = lambda **a: (s.find("meta", attrs=a) or {}).get("content", "").strip()  # noqa: E731
    canon = s.find("link", rel="canonical")
    types = set()
    for t in s.find_all("script", type="application/ld+json"):
        try:
            data = json.loads(t.string or "")
        except Exception:
            types.add("INVALID")
            continue
        stack = [data]
        while stack:
            d = stack.pop()
            if isinstance(d, list):
                stack += d
            elif isinstance(d, dict):
                ty = d.get("@type")
                if ty:
                    types.add(ty if isinstance(ty, str) else ",".join(ty))
                stack += [v for v in d.values() if isinstance(v, (dict, list))]
    # <main> cut at the server's own </main>, as a browser closes it (and as
    # tools/export/snapshots.py stores it): lxml would carry an unclosed tag inside
    # <main> past </main> and count the footer as page text.
    m = re.search(r'<main\b[^>]*\bid="main-content"[^>]*>', html)
    end = html.find("</main>", m.end()) if m else -1
    main = BeautifulSoup(html[m.start():end + 7], "lxml").find("main", id="main-content") if end > 0 else s.find("main", id="main-content")
    h1 = s.find("h1")
    return {
        "title": s.title.get_text(strip=True) if s.title else "",
        "description": meta(name="description"),
        "canonical": re.sub(r"^https?://[^/]+", "", canon["href"]) if canon else "",
        "cards": [a.get("href") for a in s.select("main .phblog__featured-title a, main .phblog__card-title a")],
        "excerpts": [re.sub(r"\s+", " ", p.get_text(" ", strip=True)) for p in s.select("main .phblog__featured-excerpt, main .phblog__card-excerpt, main .phblog__meta, main .phblog__card-foot")],
        "robots": meta(name="robots"),
        "h1": re.sub(r"\s+", " ", h1.get_text(" ", strip=True)) if h1 else "",
        "ld": sorted(types),
        "text": re.sub(r"\s+", " ", main.get_text(" ", strip=True)) if main else "",
    }


def get(url):
    try:
        with urllib.request.urlopen(url, timeout=60) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def main():
    raw = ROOT / "export/raw/html"
    problems = 0
    rows = 0
    pages = []
    for d in sorted(raw.iterdir()):
        pages.append(("/" if d.name == "index" else "/" + d.name.replace("__", "/"), d / "page.html"))
    for n in range(2, 7):  # blog pagination, fetched by hand into export/raw/blog
        f = ROOT / f"export/raw/blog/page{n}.html"
        if f.exists():
            pages.append((f"/blogs/drops?page={n}", f))
    for path, f in pages:
        live_html = f.read_text()
        status, local_html = get(LOCAL + path)
        rows += 1
        issues = []
        if status != 200:
            issues.append(f"status {status}")
        if live_html.lstrip().startswith("<"):
            a, b = facts(live_html), facts(local_html)
            for k in ("title", "description", "canonical", "robots", "h1", "ld", "cards", "excerpts"):
                if a[k] != b[k]:
                    issues.append(f"{k}: live={a[k]!r} local={b[k]!r}")
            ratio = difflib.SequenceMatcher(None, a["text"], b["text"], autojunk=False).quick_ratio()
            if ratio < 0.98:
                issues.append(f"main text match {ratio:.2f}")
        elif live_html.strip() != local_html.strip():
            issues.append("raw text differs")
        if issues:
            problems += 1
            print(path)
            for i in issues:
                print("   ", i[:300])
    print(f"\n{rows} pages compared, {problems} with differences")


if __name__ == "__main__" and "--sitemaps" not in sys.argv:
    main()


def sitemap_check():
    """Same URLs and lastmod in the local sitemaps as in the live ones."""
    import re as _re
    seo = ROOT / "export/raw/seo"
    live, local = {}, {}
    for f in seo.glob("sitemap_*_1.xml"):
        for loc, rest in _re.findall(r"<loc>https://www\.phloop\.com([^<]*)</loc>(.*?)</url>", f.read_text(), _re.S):
            m = _re.search(r"<lastmod>([^<]+)", rest)
            live[loc or "/"] = m.group(1) if m else ""
        _, body = get(f"{LOCAL}/{f.name}")
        for loc, rest in _re.findall(r"<loc>https?://[^/<]+([^<]*)</loc>(.*?)</url>", body, _re.S):
            m = _re.search(r"<lastmod>([^<]+)", rest)
            local[loc or "/"] = m.group(1) if m else ""
    print(f"\nsitemaps: live {len(live)} URLs, local {len(local)} URLs")
    for p in sorted(set(live) - set(local)):
        print("   missing locally:", p)
    for p in sorted(set(local) - set(live)):
        print("   only local:", p)
    for p in sorted(set(live) & set(local)):
        if live[p] and live[p] != local[p] and "/products/" not in p:
            print(f"   lastmod {p}: live={live[p]} local={local[p]}")


if __name__ == "__main__" and "--sitemaps" in sys.argv:
    sitemap_check()
