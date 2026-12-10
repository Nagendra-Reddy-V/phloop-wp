"""Pixel-compare reference vs local full-page screenshots.
usage: python3 -I compare.py <dir> <refmode> [outdir]
Writes <name>__<vp>__sbs.png (reference | local | diff) and prints stats."""
import sys
from pathlib import Path
import numpy as np
from PIL import Image

Image.MAX_IMAGE_PIXELS = None
d = Path(sys.argv[1]); ref = sys.argv[2]; out = Path(sys.argv[3]) if len(sys.argv) > 3 else d
out.mkdir(parents=True, exist_ok=True)
for a in sorted(d.glob(f"*__{ref}.png")):
    name, vp, _ = a.name.split("__")
    b = d / f"{name}__{vp}__local.png"
    if not b.exists():
        continue
    A = np.asarray(Image.open(a).convert("RGB")).astype(np.int16)
    B = np.asarray(Image.open(b).convert("RGB")).astype(np.int16)
    h = min(A.shape[0], B.shape[0]); w = min(A.shape[1], B.shape[1])
    diff = np.abs(A[:h, :w] - B[:h, :w]).max(axis=2) > 24
    pct = diff.mean() * 100
    rows = diff.mean(axis=1)
    bad = np.where(rows > 0.02)[0]
    first = int(bad[0]) if len(bad) else -1
    # bands of differing rows
    bands = []
    if len(bad):
        s = p = bad[0]
        for r in bad[1:]:
            if r - p > 40:
                bands.append((int(s), int(p))); s = r
            p = r
        bands.append((int(s), int(p)))
    print(f"{name:14} {vp:7} ref={A.shape[1]}x{A.shape[0]} local={B.shape[1]}x{B.shape[0]} dh={B.shape[0]-A.shape[0]:+d} diff={pct:5.2f}% first_row={first} bands={bands[:6]}{'...' if len(bands) > 6 else ''}")
    H = max(A.shape[0], B.shape[0]); W = A.shape[1]
    canvas = np.full((H, W * 3 + 20, 3), 255, np.uint8)
    canvas[: A.shape[0], :W] = A[:, :W]
    canvas[: B.shape[0], W + 10: W + 10 + B.shape[1]] = B[:, :W]
    dv = np.zeros((h, w, 3), np.uint8) + 235
    dv[diff] = (230, 0, 40)
    canvas[:h, 2 * W + 20: 2 * W + 20 + w] = dv
    img = Image.fromarray(canvas)
    if img.height > 30000:  # keep files openable
        img = img.resize((img.width * 30000 // img.height, 30000))
    img.save(out / f"{name}__{vp}__sbs-{ref}.png", optimize=True)
