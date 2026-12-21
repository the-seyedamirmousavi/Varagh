import argparse
import csv
import hashlib
import json
import os
import re
import urllib.request
from collections import Counter

LABELS = {
    "Literature": "ادبیات", "Fiction": "داستان", "History - General": "تاریخ عمومی",
    "Children & Young Adult Reading": "کودک و نوجوان", "Travel & Geography": "سفر و جغرافیا",
    "Biographies": "زندگی‌نامه", "Science-Fiction & Fantasy": "علمی‌تخیلی و فانتزی",
    "Poetry": "شعر", "Crime/Mystery": "جنایی و معمایی", "Humour": "طنز",
    "Romance": "عاشقانه", "Politics": "سیاست", "Philosophy & Ethics": "فلسفه و اخلاق",
    "Art & Photography": "هنر و عکاسی", "Science - General": "علوم عمومی",
    "Religion/Spirituality/Paranormal": "دین و معنویت", "Culture/Civilization/Society": "فرهنگ و جامعه",
    "Short Stories": "داستان کوتاه", "Drama": "نمایشنامه", "Adventure": "ماجراجویی",
    "Teaching & Education": "آموزش", "Nature/Gardening/Animals": "طبیعت و جانوران",
}


def slug(name):
    if name == "Romance":
        return "pg-romance"
    stem = re.sub(r"[^a-z0-9]+", "-", name.lower()).strip("-")[:43].rstrip("-") or "shelf"
    suffix = hashlib.sha256(name.encode()).hexdigest()[:10]
    return f"pg-{stem}-{suffix}"


def batch_payload(rows):
    names = sorted({name for _, shelves in rows for name in shelves})
    index = {name: position for position, name in enumerate(names)}
    return {
        "shelves": [{"slug": slug(name), "fa": LABELS.get(name, name)[:80], "en": name[:80]} for name in names],
        "books": [{"id": book, "shelves": [index[name] for name in shelves]} for book, shelves in rows],
    }


def main():
    parser = argparse.ArgumentParser(description="Attach Gutenberg bookshelves to existing Varagh books.")
    parser.add_argument("csv_file")
    parser.add_argument("--site", choices=["https://varagh.m-id.ir"])
    parser.add_argument("--romance-only", action="store_true", help="Refresh just the normalized Romance category.")
    args = parser.parse_args()
    with open(args.csv_file, encoding="utf-8-sig", newline="") as stream:
        rows = []
        for record in csv.DictReader(stream):
            if record["Type"] != "Text":
                continue
            shelves = {name.strip().removeprefix("Browsing: ") for name in record["Bookshelves"].split(";") if name.strip()}
            if shelves.intersection({"Category: Romance", "PT Romance"}) or any(
                re.match(r"^(love stories|romance fiction)(?:$|,| --)", subject.strip(), re.IGNORECASE)
                for subject in record["Subjects"].split(";")
            ):
                shelves.add("Romance")
            if args.romance_only:
                shelves.intersection_update({"Romance"})
            if shelves:
                rows.append((int(record["Text#"]), sorted(shelves)))
    print(f"Source: {len(rows)} books, {len({name for _, shelves in rows for name in shelves})} shelves", flush=True)
    if not args.site:
        return
    token = os.environ.get("VARAGH_MCP_TOKEN")
    if not token:
        parser.error("VARAGH_MCP_TOKEN is required")
    totals = Counter()
    for offset in range(0, len(rows), 1500):
        payload = batch_payload(rows[offset:offset + 1500])
        request = urllib.request.Request(args.site + "/v1/publish/studio-gutenberg-categories",
            data=json.dumps(payload, ensure_ascii=False).encode(), headers={
                "Content-Type": "application/json", "Accept": "application/json",
                "Authorization": "Bearer " + token,
            })
        with urllib.request.urlopen(request, timeout=70) as response:
            result = json.load(response)
        totals.update({key: result[key] for key in ("books", "newAssignments")})
        print(f"{min(offset + 1500, len(rows))}/{len(rows)}: {dict(totals)}", flush=True)


if __name__ == "__main__":
    main()
