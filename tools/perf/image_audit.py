"""Compare the images each local page ships with what the live Shopify page requested.

Offline for the live side (export/raw/html); only the local site is fetched.
Images are paired in document order (the local <main> is the live snapshot, so
the order matches). For each pair it prints the width the live page asked the
Shopify CDN for (`width=N` / `_Nx`, largest srcset candidate), and the pixel
width and bytes of the file the local page now references.

Usage: python3 tools/perf/image_audit.py [--base http://localhost:8080] [--all] [path ...]
  --all   list every image, not only the ones that are much larger than live
"""
import re
import sys
import urllib.request
from io import BytesIO
from pathlib import Path

from bs4 import BeautifulSoup
from PIL import Image

ROOT = Path(__file__).resolve().parents[2]
SITE = ROOT / "local" / "site"
args = sys.argv[1:]
BASE = "http://localhost:8080"
if "--base" in args:
    BASE = args[args.index("--base") + 1].rstrip("/")
    del args[args.index("--base"):args.index("--base") + 2]
SHOW_ALL = "--all" in args
PATHS = [a for a in args if not a.startswith("--")] or [
    "/", "/products/phloop-bracelet-phone-holder", "/blogs/drops/how-to-stop-dropping-your-phone",
    "/blogs/drops", "/pages/phone-screen-repair-cost", "/pages/iphone-screen-repair-cost", "/collections/all",
]
_dim = {}


def live_file(path):
    key = "index" if path == "/" else path.strip("/").replace("/", "__")
    f = ROOT / "export" / "raw" / "html" / key / "page.html"
    if f.exists():
        return f.read_text(errors="replace")
    if path == "/blogs/drops":
        return (ROOT / "export" / "raw" / "blog" / "page1.html").read_text(errors="replace")
    return ""


def live_width(url):
    m = re.search(r"[?&]width=(\d+)", url) or re.search(r"_(\d+)x\d*(?:_crop_\w+)?\.\w+(?:\?|$)", url)
    return int(m.group(1)) if m else None


def candidates(img):
    out = []
    for part in (img.get("srcset") or "").split(","):
        bits = part.strip().split()
        if bits:
            out.append((bits[0], bits[1] if len(bits) > 1 else "1x"))
    return out


def local_info(url):
    """(pixel width, bytes) of a local image URL, read from disk when possible."""
    if url in _dim:
        return _dim[url]
    path = re.sub(r"^https?://[^/]+", "", url).split("?")[0]
    f = SITE / path.lstrip("/")
    try:
        data = f.read_bytes() if f.is_file() else urllib.request.urlopen(BASE + path, timeout=30).read()
        w = Image.open(BytesIO(data)).size[0] if not path.endswith(".svg") else None
        _dim[url] = (w, len(data))
    except Exception:
        _dim[url] = (None, None)  # missing (404) or not an image
    return _dim[url]


def mains(html):
    s = BeautifulSoup(html, "lxml")
    return s, s.find_all("img")


grand = {"local": 0, "live_est": 0}
for path in PATHS:
    live_html = live_file(path)
    local_html = urllib.request.urlopen(BASE + path, timeout=60).read().decode("utf-8", "replace")
    ls, live_imgs = mains(live_html)
    os_, local_imgs = mains(local_html)
    print(f"\n=== {path}   live imgs {len(live_imgs)}   local imgs {len(local_imgs)}")
    for tag in os_.find_all("link", rel="preload"):
        if tag.get("as") == "image":
            print(f"  local preload: {tag.get('href')} srcset={'yes' if tag.get('imagesrcset') else 'no'}")
    for tag in ls.find_all("link", rel="preload"):
        if tag.get("as") == "image":
            print(f"  live  preload: {tag.get('href')[:90]} srcset={'yes' if tag.get('imagesrcset') else 'no'}")
    missing = set()
    seen = {}
    rows = []
    for i, lo in enumerate(local_imgs):
        li = live_imgs[i] if i < len(live_imgs) else None
        src = lo.get("src") or ""
        if src.startswith("data:") or not src or (re.match(r"^(https?:)?//", src) and not src.startswith(BASE)):
            continue  # inline, empty (JS fills it) or another host (not ours to size)
        w, b = local_info(src)
        if w is None and b is None:
            missing.add(src)
            continue
        want = None
        if li is not None:
            ws = [live_width(u) for u, _ in candidates(li)] + [live_width(li.get("src") or "")]
            ws = [x for x in ws if x]
            want = max(ws) if ws else None
        big = want and w and w > want * 1.5
        if SHOW_ALL or big:
            key = (src, want, lo.get("width"))
            if key in seen:
                rows[seen[key]][1] += 1
                continue
            seen[key] = len(rows)
            flag = "BIG " if big else "    "
            rows.append([f"  {flag}#{i:<3} live asked {str(want or '-'):>5}px  local file {str(w):>5}px {b // 1024 if b else 0:>4} KB  "
                         f"attr {lo.get('width')}x{lo.get('height')} {lo.get('loading') or ''} {lo.get('fetchpriority') or ''}  {src[-70:]}", 1])
    for line, n in rows:
        print(line + (f"  (x{n})" if n > 1 else ""))
    for m in sorted(missing):
        print(f"  MISSING (404): {m}")
