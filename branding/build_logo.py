"""Builds every logo file from one definition of the "واو سبز" (Green Vav) mark.

Run:  python branding/build_logo.py
Needs Google Chrome (headless) only to rasterise the SVGs to PNG.
Outputs go next to this script; Android launcher icons are written into app/src/main/res.
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
RES = os.path.join(ROOT, "app", "src", "main", "res")
CHROME = next((p for p in (
    r"C:\Program Files\Google\Chrome\Application\chrome.exe",
    r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
) if os.path.exists(p)), None)

CHARCOAL = "#2B2B2B"
GREEN = "#1FB51F"
WHITE = "#FFFFFF"

# The mark in a 180x180 box: loop, tail and dot. Its bounding box is x 27.5..152, y 39.5..156.5,
# so (CX, CY) is where its centre sits before it is moved to the middle of a canvas.
CX, CY = 89.75, 98.0


def glyph(fill=WHITE, dot=GREEN, extra=""):
    return (
        f'<g fill="none" stroke="{fill}" stroke-width="13" stroke-linecap="round"{extra}>'
        '<circle cx="110" cy="66" r="20"/>'
        '<path d="M130 66C130 118 120 150 78 150C58 150 44 144 34 134"/></g>'
        f'<circle cx="142" cy="134" r="10" fill="{dot}"/>'
    )


def placed(scale=1.0, **kw):
    """The glyph centred in a 180 box, optionally scaled about the centre."""
    tx, ty = 90 - CX * scale, 90 - CY * scale
    return f'<g transform="translate({tx:.3f} {ty:.3f}) scale({scale})">{glyph(**kw)}</g>'


def svg(body, size=1024, vb=180):
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {vb} {vb}" width="{size}" height="{size}">{body}</svg>\n')


FILES = {
    # rounded app icon (previews, web, stores' marketing material)
    "varagh-icon.svg": svg(f'<rect width="180" height="180" rx="40" fill="{CHARCOAL}"/>{placed()}'),
    # full-bleed square: Play Store listing icon, adaptive-icon artwork (the OS applies its own mask)
    "varagh-icon-square.svg": svg(f'<rect width="180" height="180" fill="{CHARCOAL}"/>{placed(0.85)}'),
    # the mark alone on transparent
    "varagh-glyph.svg": svg(placed()),
    # one colour (Android 13 themed icons, stamps, embossing)
    # charcoal vav + green dot, for light backgrounds
    "varagh-glyph-dark.svg": svg(placed(fill=CHARCOAL)),
    "varagh-glyph-mono.svg": svg(placed(dot=CHARCOAL, fill=CHARCOAL)),
    "varagh-icon-round.svg": svg(f'<circle cx="90" cy="90" r="90" fill="{CHARCOAL}"/>{placed(0.8)}'),
}

# What gets rasterised: (svg, png name, pixel size, transparent background)
PNGS = [
    ("varagh-icon.svg", "varagh-icon-1024.png", 1024),
    ("varagh-icon.svg", "varagh-icon-512.png", 512),
    ("varagh-icon.svg", "varagh-icon-192.png", 192),
    ("varagh-icon-square.svg", "varagh-icon-square-1024.png", 1024),
    ("varagh-icon-square.svg", "varagh-playstore-512.png", 512),
    ("varagh-glyph.svg", "varagh-glyph-1024.png", 1024),
    ("varagh-glyph-mono.svg", "varagh-glyph-mono-1024.png", 1024),
    ("varagh-icon-round.svg", "varagh-icon-round-512.png", 512),
]
LEGACY = {"mdpi": 48, "hdpi": 72, "xhdpi": 96, "xxhdpi": 144, "xxxhdpi": 192}


def render(svg_path, out_png, size):
    html = os.path.join(tempfile.mkdtemp(), "r.html")
    with open(html, "w", encoding="utf-8") as f:
        f.write(f'<!doctype html><meta charset="utf-8"><style>html,body{{margin:0;background:transparent}}img{{display:block}}</style>'
                f'<img src="file:///{svg_path.replace(os.sep, "/")}" width="{size}" height="{size}">')
    subprocess.run([CHROME, "--headless=new", "--disable-gpu", "--hide-scrollbars", "--default-background-color=00000000",
                    f"--window-size={size},{size}", f"--screenshot={out_png}", f"file:///{html.replace(os.sep, '/')}"],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def png_size(path):
    with open(path, "rb") as f:
        head = f.read(24)
    return int.from_bytes(head[16:20], "big"), int.from_bytes(head[20:24], "big")


def main():
    if CHROME is None:
        sys.exit("Chrome/Edge not found")
    for name, content in FILES.items():
        with open(os.path.join(HERE, name), "w", encoding="utf-8") as f:
            f.write(content)
    for src, out, size in PNGS:
        target = os.path.join(HERE, out)
        render(os.path.join(HERE, src), target, size)
        assert png_size(target) == (size, size), (out, png_size(target))
        print("ok", out, size)

    # Android legacy launcher icons (API 24-25 do not read the adaptive icon): rounded square and round
    for density, px in LEGACY.items():
        folder = os.path.join(RES, f"mipmap-{density}")
        for old in ("ic_launcher.webp", "ic_launcher_round.webp"):
            p = os.path.join(folder, old)
            if os.path.exists(p):
                os.remove(p)
        render(os.path.join(HERE, "varagh-icon.svg"), os.path.join(folder, "ic_launcher.png"), px)
        render(os.path.join(HERE, "varagh-icon-round.svg"), os.path.join(folder, "ic_launcher_round.png"), px)
        assert png_size(os.path.join(folder, "ic_launcher.png")) == (px, px)
        print("ok mipmap", density, px)


if __name__ == "__main__":
    main()
