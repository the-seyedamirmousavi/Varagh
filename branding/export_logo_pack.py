"""Exports the whole «واو سبز» logo set, in many sizes, into one tidy folder.

Run:  python branding/export_logo_pack.py "C:\\path\\to\\Logo"
Needs build_logo.py next to it (same definition of the mark) and Chrome for the PNGs.
"""
import os
import shutil
import struct
import sys

import build_logo as b

SIZES = [16, 32, 48, 64, 72, 96, 128, 144, 192, 256, 384, 512, 1024, 2048]
# folder name -> (svg master, what it is)
VARIANTS = {
    "icon-rounded": ("varagh-icon.svg", "App icon with rounded corners, transparent outside"),
    "icon-square": ("varagh-icon-square.svg", "Full-bleed square, no rounding (store art, favicons)"),
    "icon-round": ("varagh-icon-round.svg", "Circular icon"),
    "mark-transparent": ("varagh-glyph.svg", "The mark alone (white vav + green dot), transparent background (for dark backgrounds)"),
    "mark-dark": ("varagh-glyph-dark.svg", "The mark with a charcoal vav + green dot, transparent background (for light backgrounds)"),
    "mark-mono": ("varagh-glyph-mono.svg", "The mark in one colour (charcoal), transparent background"),
}


def ico(png_paths, out):
    """A multi-size .ico built from PNGs (PNG-compressed entries, supported by Windows Vista+ and every browser)."""
    images = [open(p, "rb").read() for p in png_paths]
    sizes = [struct.unpack(">II", img[16:24])[0] for img in images]
    head = struct.pack("<HHH", 0, 1, len(images))
    offset = 6 + 16 * len(images)
    entries = b""
    for img, s in zip(images, sizes):
        entries += struct.pack("<BBBBHHII", s % 256, s % 256, 0, 0, 1, 32, len(img), offset)
        offset += len(img)
    with open(out, "wb") as f:
        f.write(head + entries + b"".join(images))


def main(dest):
    if b.CHROME is None:
        sys.exit("Chrome/Edge not found")
    for name, content in b.FILES.items():  # make sure the SVG masters are current
        with open(os.path.join(b.HERE, name), "w", encoding="utf-8") as f:
            f.write(content)
    os.makedirs(dest, exist_ok=True)
    readme = ["# Varagh logo pack — «واو سبز» (Green Vav)", "",
              "White Persian و on charcoal #2B2B2B with a green #1FB51F dot. Every PNG is exactly square (1:1).", "",
              "| Folder | What it is |", "|---|---|"]

    svg_dir = os.path.join(dest, "svg")
    os.makedirs(svg_dir, exist_ok=True)
    for folder, (svg_name, what) in VARIANTS.items():
        src = os.path.join(b.HERE, svg_name)
        shutil.copy(src, os.path.join(svg_dir, folder + ".svg"))
        out_dir = os.path.join(dest, "png", folder)
        os.makedirs(out_dir, exist_ok=True)
        for size in SIZES:
            target = os.path.join(out_dir, f"{folder}-{size}x{size}.png")
            b.render(src, target, size)
            assert b.png_size(target) == (size, size), target
        readme.append(f"| `png/{folder}/` | {what}; sizes {SIZES[0]} to {SIZES[-1]} px |")
        print("ok", folder)
    readme.append("| `svg/` | Vector masters of all of the above |")

    # Android launcher icons exactly as shipped in the app
    android_dir = os.path.join(dest, "android")
    for density in b.LEGACY:
        for name in ("ic_launcher.png", "ic_launcher_round.png"):
            d = os.path.join(android_dir, f"mipmap-{density}")
            os.makedirs(d, exist_ok=True)
            shutil.copy(os.path.join(b.RES, f"mipmap-{density}", name), d)
    for name in ("ic_launcher_foreground.xml", "ic_launcher_monochrome.xml"):
        os.makedirs(os.path.join(android_dir, "adaptive-icon"), exist_ok=True)
        shutil.copy(os.path.join(b.RES, "drawable", name), os.path.join(android_dir, "adaptive-icon", name))
    shutil.copy(os.path.join(b.HERE, "varagh-playstore-512.png"), os.path.join(android_dir, "play-store-icon-512x512.png"))
    readme.append("| `android/` | Launcher icons as used in the app (mipmap-*), the adaptive-icon vectors, and the Play Store 512 icon |")

    # Web: favicons
    web_dir = os.path.join(dest, "web")
    os.makedirs(web_dir, exist_ok=True)
    sq = os.path.join(dest, "png", "icon-square")
    for size, name in ((180, "apple-touch-icon.png"), (192, "android-chrome-192x192.png"), (512, "android-chrome-512x512.png")):
        b.render(os.path.join(b.HERE, "varagh-icon-square.svg"), os.path.join(web_dir, name), size)
    shutil.copy(os.path.join(b.HERE, "varagh-icon.svg"), os.path.join(web_dir, "favicon.svg"))
    ico([os.path.join(sq, f"icon-square-{s}x{s}.png") for s in (16, 32, 48, 64, 128, 256)], os.path.join(web_dir, "favicon.ico"))
    readme.append("| `web/` | favicon.svg, favicon.ico (16-256), apple-touch-icon (180), android-chrome 192 and 512 |")

    if os.path.isdir(os.path.join(dest, "concepts")):
        readme.append("| `concepts/` | HTML previews of the chosen logo and the 15 other ideas that were explored (open in a browser) |")
    readme += ["", "Regenerate with `python branding/export_logo_pack.py <folder>` inside the Varagh project (needs Chrome)."]
    with open(os.path.join(dest, "README.md"), "w", encoding="utf-8") as f:
        f.write("\n".join(readme) + "\n")
    print("done ->", dest)


if __name__ == "__main__":
    main(sys.argv[1])
