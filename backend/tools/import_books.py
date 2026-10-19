#!/usr/bin/env python3
"""Imports books from a folder of per-book directories into a running Varagh server.

Layout read (one directory per book, e.g. the "Output" folder of the conversion pipeline):
    NN_Slug/NN_Slug.pdf            the book (required, directories without a PDF are skipped)
    NN_Slug/assets/cover.jpg       the cover (optional)
    NN_Slug/quality_report.txt     title, author and statistics (optional but used for metadata)

It talks to the admin API only (no database access), is idempotent (re-running updates nothing that
is already identical) and creates every book as an unpublished DRAFT. A book becomes visible to
readers only if you pass its slug to --publish. Standard library only.

    python import_books.py --source "C:/Users/me/Documents/Book/Output" --api http://localhost:8080/v1 \
        --email admin@example.com --password '...'            # import as drafts
    python import_books.py ... --publish 02_Great_Expectations,05_Poor_Folk   # also publish these
"""
import argparse
import hashlib
import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid

CATEGORIES = {
    "novel": ("رمان", "Novels", 10),
    "self-help": ("توسعه فردی", "Self-development", 20),
    "psychology": ("روانشناسی", "Psychology", 30),
    "technology": ("فناوری", "Technology", 40),
}

# Folder name -> category slug. Anything not listed gets no category.
CATEGORY_OF = {
    "01_Tuesdays_with_Morrie": "self-help",
    "02_Great_Expectations": "novel",
    "03_Atlas_of_the_Heart": "psychology",
    "04_Avval_Asheq_Khodet_Bash": "self-help",
    "05_Poor_Folk": "novel",
    "06_Full_Catastrophe_Living": "psychology",
    "12_Compound_Effect": "self-help",
    "13_Multimedia_Fundamentals": "technology",
    "14_Bakhsh_Edamiha": "novel",
    "15_Animal_Farm": "novel",
    "16_The_Gambler": "novel",
    "17_LabVIEW_Tutorial": "technology",
    "18_Deep_Work": "self-help",
}


class Api:
    def __init__(self, base, dry_run):
        self.base = base.rstrip("/")
        self.token = None
        self.dry_run = dry_run

    def request(self, method, path, body=None, headers=None, raw=None):
        data = raw if raw is not None else (json.dumps(body).encode("utf-8") if body is not None else None)
        h = {"Accept": "application/json"}
        if body is not None:
            h["Content-Type"] = "application/json"
        if self.token:
            h["Authorization"] = "Bearer " + self.token
        h.update(headers or {})
        req = urllib.request.Request(self.base + path, data=data, method=method, headers=h)
        try:
            with urllib.request.urlopen(req, timeout=300) as resp:
                text = resp.read().decode("utf-8")
                return json.loads(text) if text else None
        except urllib.error.HTTPError as e:
            detail = e.read().decode("utf-8", "replace")[:300]
            raise SystemExit("HTTP %d on %s %s: %s" % (e.code, method, path, detail))
        except urllib.error.URLError as e:
            raise SystemExit("Cannot reach %s: %s" % (self.base, e.reason))

    def login(self, email, password):
        res = self.request("POST", "/auth/login", {"email": email, "password": password})
        self.token = res["accessToken"]

    def upload(self, path, filename, content, content_type, fields=None):
        boundary = uuid.uuid4().hex
        parts = []
        for k, v in (fields or {}).items():
            parts.append(("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n" % (boundary, k, v)).encode("utf-8"))
        parts.append(("--%s\r\nContent-Disposition: form-data; name=\"file\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n"
                      % (boundary, filename, content_type)).encode("utf-8"))
        parts.append(content)
        parts.append(("\r\n--%s--\r\n" % boundary).encode("utf-8"))
        return self.request("POST", path, raw=b"".join(parts),
                            headers={"Content-Type": "multipart/form-data; boundary=" + boundary})


def read_report(folder):
    """Metadata from quality_report.txt; every field is optional."""
    info = {"title": None, "author": None, "translator": None, "pages": None, "lang": "fa", "warnings": []}
    path = os.path.join(folder, "quality_report.txt")
    if not os.path.isfile(path):
        return info
    text = open(path, encoding="utf-8", errors="replace").read()
    m = re.search(r"^QUALITY REPORT:\s*(.+)$", text, re.M)
    if m:
        info["title"] = m.group(1).strip()
    m = re.search(r"^Author:\s*(.+)$", text, re.M)
    if m:
        author = m.group(1).split("| Translator:")[0].strip()
        info["author"] = None if author.startswith("(not confirmed)") else author
        if "| Translator:" in m.group(1):
            info["translator"] = m.group(1).split("| Translator:")[1].strip()
    m = re.search(r"^PDF pages:\s*(\d+)", text, re.M)
    if m:
        info["pages"] = int(m.group(1))
    m = re.search(r"Persian chars (\d+), Latin chars (\d+)", text)
    if m and int(m.group(2)) > 3 * int(m.group(1)):  # mostly Latin script; mixed text stays Persian
        info["lang"] = "en"
    if re.search(r"Automated result:\s*FAIL", text):
        info["warnings"].append("its own validation FAILED (page counts do not match)")
    return info


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--source", required=True)
    ap.add_argument("--api", default=os.environ.get("VARAGH_API", "http://localhost:8080/v1"))
    ap.add_argument("--email", default=os.environ.get("VARAGH_ADMIN_EMAIL"))
    ap.add_argument("--password", default=os.environ.get("VARAGH_ADMIN_PASSWORD"))
    ap.add_argument("--price", type=int, default=0, help="price in the catalog currency's smallest unit (default 0 = free)")
    ap.add_argument("--currency", default="IRR")
    ap.add_argument("--publish", default="", help="comma separated folder names to publish (default: none, all stay drafts)")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")

    if not args.dry_run and not (args.email and args.password):
        raise SystemExit("Provide --email/--password (or VARAGH_ADMIN_EMAIL / VARAGH_ADMIN_PASSWORD)")
    publish = {s.strip() for s in args.publish.split(",") if s.strip()}

    folders = sorted(d for d in os.listdir(args.source) if os.path.isdir(os.path.join(args.source, d)))
    plan = []
    for name in folders:
        folder = os.path.join(args.source, name)
        pdfs = [f for f in os.listdir(folder) if f.lower().endswith(".pdf")]
        if not pdfs:
            print("SKIP  %-30s no PDF in the folder" % name)
            continue
        info = read_report(folder)
        if info["title"] is None:
            info["title"] = name.split("_", 1)[-1].replace("_", " ")
        cover = os.path.join(folder, "assets", "cover.jpg")
        plan.append((name, os.path.join(folder, pdfs[0]), cover if os.path.isfile(cover) else None, info))
    unknown = publish - {p[0] for p in plan}
    if unknown:
        raise SystemExit("--publish names no importable folder: " + ", ".join(sorted(unknown)))

    api = Api(args.api, args.dry_run)
    existing_categories = set()
    if not args.dry_run:
        api.login(args.email, args.password)
        existing_categories = {c["slug"] for c in api.request("GET", "/categories")}
        for slug, (fa, en, order) in CATEGORIES.items():
            if slug not in existing_categories:
                api.request("POST", "/admin/categories", {"slug": slug, "nameFa": fa, "nameEn": en, "sortOrder": order})

    for name, pdf_path, cover_path, info in plan:
        pdf = open(pdf_path, "rb").read()
        sha = hashlib.sha256(pdf).hexdigest()
        notes = "; ".join(info["warnings"])
        if args.dry_run:
            print("PLAN  %-30s %-8s pages=%s lang=%s size=%dKB %s%s" % (
                name, "PUBLISH" if name in publish else "draft", info["pages"], info["lang"], len(pdf) // 1024,
                "cover " if cover_path else "no-cover ", ("WARNING: " + notes) if notes else ""))
            continue
        request = {
            "title": info["title"], "author": info["author"], "language": info["lang"], "pageCount": info["pages"],
            "description": ("مترجم: " + info["translator"]) if info["translator"] else None,
            "priceAmount": args.price, "priceCurrency": args.currency,
            "categories": [CATEGORY_OF[name]] if name in CATEGORY_OF else [], "tags": [],
        }
        found = api.request("GET", "/admin/books?" + urllib.parse.urlencode({"q": info["title"], "size": 50}))["items"]
        match = next((b for b in found if b["title"] == info["title"]), None)
        if match is None:
            match = api.request("POST", "/admin/books", request)
            action = "created"
        else:
            match = api.request("PUT", "/admin/books/" + match["id"], request)
            action = "updated"
        book_id = match["id"]
        if not (match.get("pdf") and match["pdf"]["sha256"] == sha):
            match = api.upload("/admin/books/%s/content" % book_id, os.path.basename(pdf_path), pdf, "application/pdf")
        if cover_path and not match["hasCover"]:
            match = api.upload("/admin/books/%s/cover" % book_id, "cover.jpg", open(cover_path, "rb").read(), "image/jpeg")
        status = match["status"]
        if name in publish and status != "PUBLISHED":
            status = api.request("POST", "/admin/books/%s/publish" % book_id)["status"]
        print("%-8s %-30s id=%s status=%s %s" % (action.upper(), name, book_id, status, ("WARNING: " + notes) if notes else ""))


if __name__ == "__main__":
    main()
