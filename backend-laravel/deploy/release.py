"""Build a production backend archive and optionally publish via a configured SSH alias."""
import argparse
import hashlib
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import uuid
import zipfile

APP = Path(__file__).resolve().parents[1]
OUTPUT = APP.parent / "dist" / "varagh-release.zip"
SOURCES = ("app", "bootstrap", "config", "database/migrations", "database/seeders",
           "lang", "public", "resources", "routes", "artisan", "composer.json", "composer.lock", ".htaccess")


def build():
    with tempfile.TemporaryDirectory() as temp:
        stage = Path(temp)
        for name in SOURCES:
            source = APP / name
            target = stage / name
            target.parent.mkdir(parents=True, exist_ok=True)
            if source.is_dir():
                shutil.copytree(source, target, ignore=shutil.ignore_patterns(".htaccess", "cache", "storage", "*.log"))
            else:
                shutil.copy2(source, target)
        (stage / "bootstrap/cache").mkdir(exist_ok=True)
        composer = shutil.which("composer") or os.environ.get("COMPOSER_PHAR")
        if not composer:
            candidate = Path.home() / "tools/composer/composer.phar"
            composer = str(candidate) if candidate.is_file() else None
        if not composer:
            raise SystemExit("Configure COMPOSER_PHAR or install Composer.")
        command = ["php", composer] if composer.endswith(".phar") else [composer]
        subprocess.run(command + ["install", "--no-dev", "--prefer-dist", "--optimize-autoloader",
                                  "--no-scripts", "--no-interaction"], cwd=stage, check=True)
        OUTPUT.parent.mkdir(exist_ok=True)
        with tempfile.NamedTemporaryFile(dir=OUTPUT.parent, delete=False) as f:
            archive = Path(f.name)
        try:
            with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as bundle:
                for entry in stage.rglob("*"):
                    if entry.is_file():
                        bundle.write(entry, entry.relative_to(stage))
            os.replace(archive, OUTPUT)
        finally:
            archive.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", help="SSH config alias with a verified host key")
    parser.add_argument("--root", help="Absolute release directory with current symlink")
    parser.add_argument("--health-url", help="HTTPS URL of the public /up endpoint")
    args = parser.parse_args()
    if any((args.host, args.root, args.health_url)):
        if not (re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.-]*", args.host or "")
                and re.fullmatch(r"/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+", args.root or "")
                and re.fullmatch(r"https://[A-Za-z0-9.-]+(?::[0-9]+)?/up", args.health_url or "")):
            parser.error("Specify a host alias, absolute release root and HTTPS /up URL together.")
    build()
    print(OUTPUT, flush=True)
    if not args.host:
        return
    tag = uuid.uuid4().hex
    digest = hashlib.sha256(OUTPUT.read_bytes()).hexdigest()
    flags = ["-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes"]
    subprocess.run(["scp", *flags, str(OUTPUT), f"{args.host}:{args.root}/{tag}.zip"], check=True)
    script = Path(__file__).with_name("activate-release.sh").read_bytes().replace(b"\r\n", b"\n")
    subprocess.run(["ssh", *flags, args.host, "sh", "-s", "--", args.root, tag, digest, args.health_url],
                   input=script, check=True)


if __name__ == "__main__":
    main()
