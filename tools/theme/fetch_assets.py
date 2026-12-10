"""Copy Shopify theme assets that the live pages use but the theme folder lacks.

Some images (scenario-gym.jpg, case-compatibility-types.jpg, ...) were uploaded
to the live theme in the Shopify admin and never committed to the phloop-theme
repo, so the snapshot markup points at files that 404 locally. This scans the
cached live pages (export/raw) for theme-asset URLs and downloads each missing
file once, in its original size, from cdn.shopify.com (Shopify's file CDN,
not the live store). Existing files are kept, unless --refresh: then every
raster asset is compared pixel by pixel with the version the live pages use
(their ?v=) and replaced when the picture differs (two step photos were
re-shot on Shopify after the theme repo was copied).
Usage: python3 tools/theme/fetch_assets.py [--dry-run] [--refresh]
"""
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ASSETS = ROOT / "wp-content/themes/phloop/assets"
CDN = "https://cdn.shopify.com/s/files/1/0712/6764/7603/t/{theme}/assets/{name}"
REF = re.compile(
    r"//www\.phloop\.com/cdn/shop/t/(\d+)/assets/([^?\"'\s)]+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)(?:\?v=(\d+))?",
    re.I,
)
RASTER = (".jpg", ".jpeg", ".png", ".webp", ".gif")


def download(url):
    req = urllib.request.Request(url, headers={"User-Agent": "phloop-local-build"})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read()


def same_picture(a, b):
    import io
    from PIL import Image, ImageChops
    x, y = Image.open(io.BytesIO(a)).convert("RGB"), Image.open(io.BytesIO(b)).convert("RGB")
    return x.size == y.size and ImageChops.difference(x, y).getbbox() is None


def main():
    dry = "--dry-run" in sys.argv
    raw = ROOT / "export/raw"
    wanted = {}
    for f in list(raw.glob("html/*/page.html")) + list(raw.glob("blog/*.html")) + [raw / "404.html"]:
        if f.exists():
            for theme, stem, ext, ver in REF.findall(f.read_text(errors="replace")):
                wanted[stem + ext] = (theme, ver)
    missing = sorted(n for n in wanted if not (ASSETS / n).exists())
    for name in missing:
        url = CDN.format(theme=wanted[name][0], name=name)
        if dry:
            print("missing", name, url)
            continue
        data = download(url)
        (ASSETS / name).write_bytes(data)
        print("fetched", name, len(data))
    print(len(missing), "missing of", len(wanted), "theme assets referenced")
    if "--refresh" in sys.argv:
        for name in sorted(set(wanted) - set(missing)):
            if not name.lower().endswith(RASTER):
                continue
            theme, ver = wanted[name]
            data = download(CDN.format(theme=theme, name=name) + (f"?v={ver}" if ver else ""))
            if not same_picture(data, (ASSETS / name).read_bytes()):
                print("stale" if dry else "refreshed", name)
                if not dry:
                    (ASSETS / name).write_bytes(data)


if __name__ == "__main__":
    main()
