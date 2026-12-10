"""Extract the rendered <main> of every cached live page into data/snapshots.json.

Read-only and offline: it reads export/raw/html (filled by export.py) and makes
no requests. The theme shows a snapshot for any page that has one, which gives
a pixel-for-pixel baseline to compare the PHP ports against.
Usage: python3 tools/export/snapshots.py
"""
import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from export import RAW, ROOT, head_meta  # noqa: E402
from bs4 import BeautifulSoup  # noqa: E402


def main():
    out = {}
    for d in sorted((RAW / "html").iterdir()):
        f = d / "page.html"
        if not f.exists():
            continue
        path = "/" if d.name == "index" else "/" + d.name.replace("__", "/")
        raw = f.read_text()
        if not raw.lstrip().startswith("<"):
            out[path] = {"raw": raw}  # layout-none pages such as /pages/llms
            continue
        s = BeautifulSoup(raw, "lxml")
        # Parse <main> on its own, cut at the server's own </main>: when the page has an
        # unclosed tag inside it, lxml carries <main> past </main> and swallows the footer,
        # cart drawer and scripts (live article delivery-mobile-girne-se-kaise-bachaye).
        # A browser closes <main> there, so this matches what visitors see.
        m = re.search(r'<main\b[^>]*\bid="main-content"[^>]*>', raw)
        end = raw.find("</main>", m.end()) if m else -1
        main_el = BeautifulSoup(raw[m.start():end + 7], "lxml").find("main", id="main-content") if end > 0 else None
        if not main_el:
            print("no <main>:", path)
            continue
        out[path] = {"main_html": main_el.decode_contents().strip(), **head_meta(s)}
    (ROOT / "data/snapshots.json").write_text(json.dumps(out, ensure_ascii=False, indent=1))
    print(len(out), "snapshots")

    # lastmod per path from the live sitemaps (saved by export.py under export/raw/seo)
    lastmod = {}
    for f in (RAW / "seo").glob("sitemap_*.xml"):
        for loc, lm in re.findall(r"<loc>https://www\.phloop\.com([^<]*)</loc>\s*<lastmod>([^<]+)</lastmod>", f.read_text()):
            lastmod[loc or "/"] = lm
    if lastmod:
        (ROOT / "data/lastmod.json").write_text(json.dumps(lastmod, indent=1, sort_keys=True))
        print(len(lastmod), "lastmod dates")


if __name__ == "__main__":
    main()
