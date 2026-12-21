# -*- coding: utf-8 -*-
"""Builds Varagh's sample pack: books in several languages with covers and English audio.

Run:  python backend-laravel/deploy/demo/build_demo.py      (Windows: needs Chrome and the built-in speech voices)
Writes backend-laravel/resources/demo/ (PDFs, covers, WAV tracks and demo.json). The panel's
"add sample books" button (App\\Services\\Admin\\DemoContentService) installs them from there.
"""
import html
import json
import os
import shutil
import subprocess
import sys
import tempfile
import wave

HERE = os.path.dirname(os.path.abspath(__file__))
APP = os.path.dirname(os.path.dirname(HERE))
REPO = os.path.dirname(APP)
OUT = os.path.join(APP, "resources", "demo")
FONTS = os.path.join(REPO, "core", "designsystem", "src", "main", "res", "font").replace("\\", "/")
CHROME = next((p for p in (r"C:\Program Files\Google\Chrome\Application\chrome.exe",
                           r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe") if os.path.exists(p)), None)
sys.path.insert(0, HERE)
from content import BOOKS  # noqa: E402

RTL = {"fa", "ar"}
FONT_FACE = (f'@font-face{{font-family:V;src:url("file:///{FONTS}/vazirmatn_regular.ttf")}}'
             f'@font-face{{font-family:V;font-weight:700;src:url("file:///{FONTS}/vazirmatn_bold.ttf")}}')

# ---------------------------------------------------------------------------------------------------- covers

COVERS = {
    # night sky, a gold crescent and stars
    "rubaiyat": ("linear-gradient(160deg,#1b1446 0%,#2e1f6b 55%,#5a2d6e 100%)", "#F6D98B", """
      <div style="position:absolute;top:150px;left:50%;width:170px;height:170px;margin-left:-85px;border-radius:50%;
        box-shadow:-34px 18px 0 0 #F6D98B;transform:rotate(-20deg)"></div>
      """ + "".join(f'<div style="position:absolute;left:{x}px;top:{y}px;width:{s}px;height:{s}px;border-radius:50%;background:#fff;opacity:.8"></div>'
                    for x, y, s in [(90, 120, 4), (560, 90, 5), (610, 300, 3), (130, 380, 3), (470, 210, 4), (300, 80, 3), (80, 520, 4), (600, 540, 3)])),
    # a big pale moon over a teal night, with white flowers
    "moon": ("linear-gradient(180deg,#0f3b4c 0%,#16596a 60%,#1f7a6f 100%)", "#FFFFFF", """
      <div style="position:absolute;top:110px;left:50%;width:300px;height:300px;margin-left:-150px;border-radius:50%;
        background:radial-gradient(circle at 40% 38%,#fffbe8,#f3e7b9 60%,#e2d08d);box-shadow:0 0 120px 30px rgba(255,244,200,.35)"></div>
      """ + "".join(f'<div style="position:absolute;left:{x}px;bottom:{y}px;width:{s}px;height:{s}px;border-radius:50%;background:#fff;opacity:.92;'
                    f'box-shadow:{s//2}px 0 0 -2px #fff,-{s//2}px 0 0 -2px #fff,0 {s//2}px 0 -2px #fff,0 -{s//2}px 0 -2px #fff"></div>'
                    for x, y, s in [(140, 70, 26), (230, 40, 22), (450, 80, 28), (540, 45, 24), (80, 30, 18), (610, 80, 20)])),
    # warm paper with a green leaf
    "slow": ("linear-gradient(160deg,#fff4e3 0%,#ffe6c7 60%,#f9d3a6 100%)", "#2B2B2B", """
      <div style="position:absolute;top:150px;left:50%;width:220px;height:320px;margin-left:-110px;border-radius:0 160px 0 160px;
        background:linear-gradient(135deg,#2cc22c,#12A594);transform:rotate(18deg);box-shadow:0 30px 60px -20px rgba(18,120,80,.5)"></div>
      <div style="position:absolute;top:175px;left:50%;width:4px;height:290px;margin-left:-2px;background:rgba(255,255,255,.7);transform:rotate(18deg)"></div>
      """),
}


def cover_html(book, lang="fa", title=None, author=None):
    bg, ink, art = COVERS[book["cover"]]
    fa = book["fa"]
    title, author = title or fa["title"], author if title else fa["author"]
    mark = "ورق" if lang in RTL else "Varagh"
    return f"""<!doctype html><html lang="{lang}" dir="{'rtl' if lang in RTL else 'ltr'}"><meta charset="utf-8"><style>{FONT_FACE}
      html,body{{margin:0;width:700px;height:1000px;overflow:hidden}}
      body{{position:relative;font-family:V,"Segoe UI",sans-serif;background:{bg};color:{ink};-webkit-print-color-adjust:exact}}
      .t{{position:absolute;left:40px;right:40px;bottom:200px;text-align:center;font-weight:700;font-size:76px;line-height:1.35}}
      .a{{position:absolute;left:40px;right:40px;bottom:130px;text-align:center;font-size:30px;opacity:.85}}
      .m{{position:absolute;left:0;right:0;bottom:46px;text-align:center;font-size:22px;letter-spacing:2px;opacity:.7}}
    </style><body>{art}<div class="t" style="font-size:{76 if len(title) < 16 else 60}px">{html.escape(title)}</div><div class="a">{html.escape(author or "")}</div><div class="m">{mark}</div></body></html>"""


# ---------------------------------------------------------------------------------------------------- posters

POSTER_BADGE = {  # (free, paid)
    "fa": ("رایگان در ورق", "در ورق"),
    "en": ("Free on Varagh", "On Varagh"),
    "ru": ("Бесплатно в Varagh", "В Varagh"),
}
POSTER_AUDIO = {"fa": "با کتاب صوتی", "en": "With audiobook", "ru": "С аудиокнигой"}


def poster_html(book, lang, cover_png):
    """A 1200x600 banner: the book's own colours, its cover tilted on one side, title and one line on the other."""
    bg, ink, art = COVERS[book["cover"]]
    title, line = book["posters"][lang]
    rtl = lang in RTL
    badge = POSTER_BADGE[lang][0 if book["price"] == 0 else 1]
    audio = f'<span class="chip">{html.escape(POSTER_AUDIO[lang])}</span>' if book["audio"] else ""
    light = ink.upper() in ("#2B2B2B",)  # dark ink: a light cover
    return f"""<!doctype html><html lang="{lang}" dir="{'rtl' if rtl else 'ltr'}"><meta charset="utf-8"><style>{FONT_FACE}
      html,body{{margin:0;width:1200px;height:600px;overflow:hidden}}
      body{{position:relative;font-family:V,"Segoe UI",sans-serif;background:{bg};color:{ink}}}
      .art{{position:absolute;top:-80px;{'left' if rtl else 'right'}:-60px;width:700px;height:1000px;opacity:.4}}
      .glow{{position:absolute;inset:0;background:linear-gradient({'270deg' if rtl else '90deg'},{'rgba(255,255,255,.45)' if light else 'rgba(0,0,0,.28)'},rgba(0,0,0,0) 62%)}}
      .book{{position:absolute;top:70px;{'left' if rtl else 'right'}:110px;width:322px;height:460px;border-radius:10px;
        background:url("file:///{cover_png.replace(os.sep, '/')}") center/cover;transform:rotate({'-6' if rtl else '6'}deg);
        box-shadow:0 40px 80px -20px rgba(0,0,0,.55),0 0 0 1px rgba(255,255,255,.15)}}
      .text{{position:absolute;top:0;bottom:0;{'right' if rtl else 'left'}:80px;width:620px;display:flex;flex-direction:column;justify-content:center;gap:22px}}
      h1{{margin:0;font-size:{68 if len(title) < 22 else 56}px;line-height:1.25;font-weight:700}}
      p{{margin:0;font-size:30px;line-height:1.5;opacity:.88}}
      .row{{display:flex;gap:14px;margin-top:10px}}
      .chip{{padding:12px 26px;border-radius:999px;font-size:24px;font-weight:700;background:rgba(255,255,255,.18);border:1px solid {'rgba(0,0,0,.18)' if light else 'rgba(255,255,255,.35)'}}}
      .main{{background:{ink};color:{'#fff' if light else '#1b1446'};border-color:transparent}}
    </style><body><div class="art">{art}</div><div class="glow"></div><div class="book"></div>
      <div class="text"><h1>{html.escape(title)}</h1><p>{html.escape(line)}</p>
      <div class="row"><span class="chip main">{html.escape(badge)}</span>{audio}</div></div></body></html>"""


def make_posters(book, folder, work):
    """Renders the book's posters next to its cover; returns their manifest entries."""
    entries = []
    for lang in book["posters"]:
        # the cover on the poster speaks the poster's language too
        cover = os.path.join(work, f"cover-{book['slug']}-{lang}.png")
        title = book["posters"][lang][0]
        author = book["editions"].get(lang, {}).get("author") if lang != "fa" else book["fa"]["author"]
        chrome(["--window-size=700,1000", f"--screenshot={cover}"], cover_html(book, lang, title, author), work)
        out = os.path.join(folder, f"poster-{lang}.png")
        chrome(["--window-size=1200,600", f"--screenshot={out}"], poster_html(book, lang, cover), work)
        entries.append({"language": lang, "file": f"{book['slug']}/poster-{lang}.png"})
    return entries


def posters_only():
    """Adds (or redraws) the posters of a pack that is already built, keeping its PDFs and audio as they are."""
    path = os.path.join(OUT, "demo.json")
    with open(path, encoding="utf-8") as f:
        manifest = json.load(f)
    work = tempfile.mkdtemp(prefix="varagh-demo-")
    by_slug = {b["slug"]: b for b in BOOKS}
    for entry in manifest["books"]:
        entry["posters"] = make_posters(by_slug[entry["slug"]], os.path.join(OUT, entry["slug"]), work)
        print("ok", entry["slug"], len(entry["posters"]), "posters")
    with open(path, "w", encoding="utf-8") as f:
        json.dump(manifest, f, ensure_ascii=False, indent=2)
    shutil.rmtree(work, ignore_errors=True)


# ---------------------------------------------------------------------------------------------------- books

def book_html(book, lang, edition, cover_png):
    rtl = lang in RTL
    is_poem = book["slug"] == "rubaiyat"
    sections = edition["sections"]
    body = []
    for heading, text in sections:
        if is_poem:
            lines = "".join(f"<div>{html.escape(l)}</div>" for l in text.split("\n"))
            body.append(f'<section class="poem"><div class="n">{html.escape(heading)}</div>{lines}</section>')
        else:
            body.append(f'<section class="ch"><h2>{html.escape(heading)}</h2><p>{html.escape(text)}</p></section>')
    per_page = 2 if is_poem else 1
    pages = [body[i:i + per_page] for i in range(0, len(body), per_page)]
    page_html = "".join(f'<div class="page">{"".join(p)}</div>' for p in pages)
    return f"""<!doctype html><html lang="{lang}" dir="{'rtl' if rtl else 'ltr'}"><meta charset="utf-8"><style>{FONT_FACE}
      @page{{size:A5;margin:0}}
      html,body{{margin:0;font-family:V;color:#1e2329;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
      .cover{{width:148mm;height:210mm;page-break-after:always;background:url("file:///{cover_png.replace(os.sep, '/')}") center/cover no-repeat}}
      .title{{width:148mm;height:210mm;page-break-after:always;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;box-sizing:border-box;padding:20mm}}
      .title h1{{font-size:26pt;margin:0 0 6mm}} .title p{{font-size:13pt;color:#5a636e;margin:0}}
      .page{{width:148mm;height:210mm;box-sizing:border-box;padding:22mm 18mm;page-break-after:always;display:flex;flex-direction:column;justify-content:center;gap:16mm}}
      .page:last-child{{page-break-after:auto}}
      .poem{{text-align:center;font-size:15pt;line-height:2.1}} .poem .n{{color:#12861a;font-weight:700;font-size:12pt;margin-bottom:3mm}}
      .ch h2{{font-size:19pt;margin:0 0 6mm;color:#12861a}} .ch p{{font-size:13.5pt;line-height:2.15;margin:0;text-align:justify}}
    </style><body>
      <div class="cover"></div>
      <div class="title"><h1>{html.escape(edition["title"])}</h1><p>{html.escape(edition["author"])}</p></div>
      {page_html}
    </body></html>"""


def chrome(args, html_text, workdir):
    path = os.path.join(workdir, "page.html")
    with open(path, "w", encoding="utf-8") as f:
        f.write(html_text)
    subprocess.run([CHROME, "--headless=new", "--disable-gpu", "--hide-scrollbars", "--allow-file-access-from-files",
                    "--default-background-color=00000000", *args, "file:///" + path.replace(os.sep, "/")],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def pdf_pages(path):
    with open(path, "rb") as f:
        data = f.read()
    return data.count(b"/Type /Page") - data.count(b"/Type /Pages") or data.count(b"/Type/Page") - data.count(b"/Type/Pages")


# ---------------------------------------------------------------------------------------------------- audio

def speak(pieces, workdir):
    """Speaks every (voice, text, out.wav) with the Windows speech engine, 16 kHz mono."""
    jobs = os.path.join(workdir, "speech.json")
    with open(jobs, "w", encoding="utf-8") as f:
        json.dump([{"voice": v, "text": t, "out": o} for v, t, o in pieces], f, ensure_ascii=False)
    script = os.path.join(workdir, "speak.ps1")
    with open(script, "w", encoding="utf-8-sig") as f:
        f.write(r"""
Add-Type -AssemblyName System.Speech
$jobs = Get-Content -Raw -Encoding UTF8 $args[0] | ConvertFrom-Json
$fmt = New-Object System.Speech.AudioFormat.SpeechAudioFormatInfo(16000, [System.Speech.AudioFormat.AudioBitsPerSample]::Sixteen, [System.Speech.AudioFormat.AudioChannel]::Mono)
foreach ($j in $jobs) {
  $s = New-Object System.Speech.Synthesis.SpeechSynthesizer
  $s.SelectVoice($j.voice)
  $s.Rate = -2
  $s.SetOutputToWaveFile($j.out, $fmt)
  $s.Speak($j.text)
  $s.Dispose()
}
""")
    subprocess.run(["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", script, jobs], check=True)


def join_wavs(parts, out, gap_ms=900):
    """Joins WAV files with a little silence between them; returns the start (ms) of each part and the total."""
    starts, frames_total = [], 0
    with wave.open(out, "wb") as w:
        params = None
        for i, p in enumerate(parts):
            with wave.open(p, "rb") as r:
                if params is None:
                    params = r.getparams()
                    w.setparams(params)
                if i > 0:
                    silence = int(params.framerate * gap_ms / 1000)
                    w.writeframes(b"\x00\x00" * silence)
                    frames_total += silence
                starts.append(round(frames_total * 1000 / params.framerate))
                frames = r.readframes(r.getnframes())
                w.writeframes(frames)
                frames_total += r.getnframes()
        return starts, round(frames_total * 1000 / params.framerate)


# ---------------------------------------------------------------------------------------------------- main

def main():
    if CHROME is None:
        sys.exit("Chrome or Edge is needed")
    shutil.rmtree(OUT, ignore_errors=True)
    os.makedirs(OUT)
    work = tempfile.mkdtemp(prefix="varagh-demo-")
    manifest = {"tag": "varagh-demo", "books": []}
    for book in BOOKS:
        slug = book["slug"]
        folder = os.path.join(OUT, slug)
        os.makedirs(folder)
        cover = os.path.join(folder, "cover.png")
        chrome(["--window-size=700,1000", f"--screenshot={cover}"], cover_html(book), work)

        def make_pdf(lang, edition):
            out = os.path.join(folder, f"{lang}.pdf")
            chrome(["--no-pdf-header-footer", f"--print-to-pdf={out}"], book_html(book, lang, edition, cover), work)
            return out

        fa_pdf = make_pdf("fa", book["fa"])
        entry = {
            "slug": slug, "title": book["fa"]["title"], "author": book["fa"]["author"], "description": book["fa"]["description"],
            "language": "fa", "price": book["price"], "featured": book["featured"],
            "cover": f"{slug}/cover.png", "pdf": f"{slug}/fa.pdf", "pageCount": pdf_pages(fa_pdf),
            "editions": [], "tracks": [], "posters": make_posters(book, folder, work),
        }
        for lang, edition in book["editions"].items():
            make_pdf(lang, edition)
            entry["editions"].append({"language": lang, "title": edition["title"], "file": f"{slug}/{lang}.pdf"})

        if book["audio"]:
            voice = book["audio"]["voice"]
            jobs, plan = [], []
            for t, track in enumerate(book["audio"]["tracks"], start=1):
                parts = []
                for p, (label, lang, index) in enumerate(track["pieces"]):
                    heading, text = book["editions"][lang]["sections"][index]
                    spoken = (heading + ". " + text.replace("\n", ", ")).replace("Rubáiyát", "Rubaiyat").replace("Sultán", "Sultan")
                    if t == 1 and p == 0:
                        intro = book["editions"][lang]["title"].replace("Rubáiyát", "Rubaiyat")
                        spoken = f"{intro}. {book['editions'][lang]['author']}. " + spoken
                    wav = os.path.join(work, f"{slug}-{t}-{p}.wav")
                    jobs.append((voice, spoken, wav))
                    parts.append((label, wav))
                plan.append((t, track, parts))
            speak(jobs, work)
            for t, track, parts in plan:
                name = f"{slug}/track{t}.wav"
                starts, total = join_wavs([w for _, w in parts], os.path.join(OUT, name))
                chapters = [{"title": label, "startMs": s} for (label, _), s in zip(parts, starts)] if track["marks"] else []
                entry["tracks"].append({"title": track["title"], "file": name, "durationMs": total, "chapters": chapters})
        manifest["books"].append(entry)
        print("ok", slug, entry["pageCount"], "pages,", len(entry["editions"]), "editions,", len(entry["tracks"]), "tracks")
    with open(os.path.join(OUT, "demo.json"), "w", encoding="utf-8") as f:
        json.dump(manifest, f, ensure_ascii=False, indent=2)
    shutil.rmtree(work, ignore_errors=True)
    size = sum(os.path.getsize(os.path.join(r, n)) for r, _, fs in os.walk(OUT) for n in fs)
    print(f"done: {OUT} ({size / 1048576:.1f} MB)")


if __name__ == "__main__":
    if CHROME is None:
        sys.exit("Chrome or Edge is needed")
    posters_only() if "--posters" in sys.argv else main()
