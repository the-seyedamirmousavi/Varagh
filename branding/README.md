# Varagh logo — «واو سبز» (Green Vav)

A white Persian **و** on charcoal with a green dot. Colours are the app's own: charcoal `#2B2B2B`
(buttons), white (cards), green `#1FB51F` (owned / success / streak).

| File | Size | Use |
|---|---|---|
| `varagh-icon-1024.png` / `-512` / `-192` | 1:1 | rounded app icon, transparent corners (presentations, web, social) |
| `varagh-icon-square-1024.png` | 1:1 | full-bleed square, no rounding (store artwork, favicons) |
| `varagh-playstore-512.png` | 512x512 | Google Play listing icon (the store applies its own mask) |
| `varagh-icon-round-512.png` | 1:1 | circular version |
| `varagh-glyph-1024.png` | 1:1 | the mark alone, transparent (white vav, green dot) |
| `varagh-glyph-mono-1024.png` | 1:1 | one colour, for stamps and embossing |
| `varagh-glyph-dark.svg` | vector | charcoal vav + green dot, for light backgrounds |
| `*.svg` | vector | masters of all of the above |

`build_logo.py` regenerates every file from one definition of the mark (needs Chrome for the PNGs) and also writes the
legacy launcher icons into `app/src/main/res/mipmap-*`. Where else the mark lives:

- Android adaptive icon: `app/src/main/res/drawable/ic_launcher_foreground.xml` and `ic_launcher_monochrome.xml`
  (scaled to ~52 dp: the launcher shows only the middle 72 dp of the 108 dp canvas), background is the colour
  resource `ic_launcher_background`.
- Admin panel: `backend-laravel/resources/views/panel/_logo.blade.php` (inline SVG) and `backend-laravel/public/favicon.svg`.

The full set in many sizes (16 to 2048 px) plus the Android and favicon files: `python branding/export_logo_pack.py <folder>`.
A copy kept outside the repo: `C:/Users/AMIR/OneDrive/Documents/project/Varagh/Logo`.
