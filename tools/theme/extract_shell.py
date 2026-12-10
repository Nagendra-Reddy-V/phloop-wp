"""Snapshot the site shell (announcement bar, header, befikar ticker, footer,
cart drawer, base CSS) from the cached live home page into the WordPress theme.

Read-only: works on export/raw/html/index/page.html. Theme asset URLs become
the {{assets}} token, which the theme swaps for its own asset URL at render.
Usage: python3 tools/theme/extract_shell.py
"""
import re
from pathlib import Path
from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[2]
SRC = ROOT / "export/raw/html/index/page.html"
OUT = ROOT / "wp-content/themes/phloop/parts"

ASSET = re.compile(
    r"(?:https?:)?//www\.phloop\.com/cdn/shop/t/\d+/assets/"
    r"([^?\"'\s)]+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)(?:\?v=\d+)?",
    re.I,
)


# The same URLs inside JSON (JSON-LD), where every "/" is written "\/".
ASSET_JSON = re.compile(
    r"(?:https?:)?\\/\\/www\.phloop\.com\\/cdn\\/shop\\/t\\/\d+\\/assets\\/"
    r"([^?\"'\s)\\]+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)(?:\?v=\d+)?(?=[\"'\s)]|$)",
    re.I,
)


def rewrite_json(text):
    """Theme assets in JSON-LD: the theme's copy on the live origin, which
    functions.php (phloop_here) points at whichever host is serving."""
    return ASSET_JSON.sub(r"https:\/\/www.phloop.com\/wp-content\/themes\/phloop\/assets\/\1\2", text)


def rewrite(html):
    html = ASSET.sub(r"{{assets}}/\1\2", html)
    html = ASSET_JSON.sub(r"{{assets}}\/\1\2", html)
    html = html.replace('href="https://www.phloop.com/', 'href="/')
    # Shopify's sign-in page is /account/login; WooCommerce signs in at /account.
    html = html.replace('href="/account/login"', 'href="/account"')
    # Owner decision: no platform names in the site's text.
    html = html.replace("with our e-commerce platform (Shopify), payment processors", "with our hosting provider, payment processors")
    return html


def main():
    s = BeautifulSoup(SRC.read_text(), "lxml")
    OUT.mkdir(parents=True, exist_ok=True)
    parts = {
        "announcement": "shopify-section-announcement-bar",
        "header": "shopify-section-header",
        "ticker": "shopify-section-befikar-ticker",
        "footer": "shopify-section-footer",
        "cart-drawer": "cartDrawer",
    }
    for name, el_id in parts.items():
        el = s.find(id=el_id)
        (OUT / f"{name}.html").write_text(rewrite(str(el)) + "\n")
        print(name, len(str(el)))
    styles = s.head.find_all("style")
    fonts = next(x for x in styles if "@font-face" in x.text and len(x.text) < 3000)
    base = max(styles, key=lambda x: len(x.text))
    (OUT / "fonts.css").write_text(rewrite(fonts.text.strip()) + "\n")
    (OUT / "base.css").write_text(rewrite(base.text.strip()) + "\n")
    print("fonts.css", len(fonts.text), "base.css", len(base.text))
    nf = ROOT / "export/raw/404.html"  # the live 404 page, fetched once
    if nf.exists():
        m = BeautifulSoup(nf.read_text(), "lxml").find("main", id="main-content")
        (OUT / "404.html").write_text(rewrite(m.decode_contents().strip()) + "\n")
        print("404", len(str(m)))
    blog = ROOT / "export/raw/blog/page1.html"  # live /blogs/drops, fetched once
    if blog.exists():
        h = BeautifulSoup(blog.read_text(), "lxml").find("main", id="main-content").decode_contents()
        top = h[: h.index('<article class="phblog__featured">')].strip()
        (OUT / "blog-top.html").write_text(rewrite(top) + "\n")
        print("blog-top", len(top))
    ld = s.head.find("script", type="application/ld+json")
    (OUT / "home-ld.json").write_text(rewrite_json(ld.text.strip()) + "\n")
    print("home-ld.json", len(ld.text))


if __name__ == "__main__":
    main()
