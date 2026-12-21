"""Builds dist/varagh-backend-update.zip: only the server's code files changed since the last deployment.

Run:  python backend-laravel/deploy/build-update.py [--since 2026-10-29T18:08]
      (without --since: the time in deploy/last-deploy.txt)

Extract it over the server's folder: it replaces changed code and adds new code, and never contains what lives on the
server only — storage/ (uploaded books, voices, covers, secrets.json, logs), .env, bootstrap/cache, database files,
public/.htaccess (cPanel writes its own lines there). The libraries in vendor/ are left alone (only Composer's list
of classes is refreshed), so composer.lock must not have changed since the deployment; the script stops if it did.
After a successful deployment, write its date into deploy/last-deploy.txt.
"""
import argparse
import datetime
import os
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
APP = os.path.dirname(HERE)
REPO = os.path.dirname(APP)
import importlib.util  # build-package.py has a dash in its name

spec = importlib.util.spec_from_file_location("build_package", os.path.join(HERE, "build-package.py"))
package = importlib.util.module_from_spec(spec)
spec.loader.exec_module(package)

CODE = ["app", "bootstrap", "config", "database/migrations", "database/seeders", "database/factories", "public", "resources", "routes", "artisan"]
NEVER = ("storage/", "bootstrap/cache/", ".env", "public/.htaccess", "public/storage")


def changed_since(cutoff: float) -> list[str]:
    out = []
    for item in CODE:
        path = os.path.join(APP, item)
        if os.path.isfile(path):
            candidates = [path]
        elif os.path.isdir(path):
            candidates = [os.path.join(r, f) for r, _, fs in os.walk(path) for f in fs]
        else:
            continue
        for full in candidates:
            rel = os.path.relpath(full, APP).replace("\\", "/")
            if rel.startswith(NEVER) or rel.endswith((".sqlite", ".log")) or os.path.getmtime(full) <= cutoff:
                continue
            out.append(rel)
    return sorted(out)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--since", help="ISO time of the last deployment")
    a = ap.parse_args()
    since = a.since or open(os.path.join(HERE, "last-deploy.txt"), encoding="utf-8").read().strip()
    cutoff = datetime.datetime.fromisoformat(since).timestamp()
    if os.path.getmtime(os.path.join(APP, "composer.lock")) > cutoff:
        sys.exit("composer.lock changed since the deployment: the libraries changed too, use the full package (build-package.py)")
    files = changed_since(cutoff)
    if not files:
        sys.exit("Nothing changed since " + since)

    # Composer's list of classes, made for the code as it is now (new classes included)
    work = tempfile.mkdtemp(prefix="varagh-update-")
    target = os.path.join(work, "app")
    shutil.copytree(APP, target, ignore=package.ignore)
    subprocess.run([package.PHP, package.COMPOSER, "install", "--no-dev", "--optimize-autoloader", "--no-interaction", "--no-progress", "--prefer-dist", "--no-scripts"],
                   cwd=target, check=True)
    autoload = ["vendor/autoload.php"] + ["vendor/composer/" + f for f in sorted(os.listdir(os.path.join(target, "vendor", "composer")))
                                          if os.path.isfile(os.path.join(target, "vendor", "composer", f)) and f.startswith(("autoload_", "ClassLoader", "platform_check"))]

    os.makedirs(os.path.join(REPO, "dist"), exist_ok=True)
    out = os.path.join(REPO, "dist", "varagh-backend-update.zip")
    if os.path.exists(out):
        os.remove(out)
    readme = ["Varagh server update (" + datetime.datetime.now().strftime("%Y-%m-%d %H:%M") + "), changes since " + since, "",
              "Extract over the server folder and allow it to replace files. Nothing in storage/, .env or public/.htaccess",
              "is in this archive, so uploaded books, voices, covers, keys and settings stay as they are.",
              "New database tables are made by themselves on the next request.", "", "Files:"] + ["  " + f for f in files + autoload]
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for rel in files:
            z.write(os.path.join(APP, rel), rel)
        for rel in autoload:
            z.write(os.path.join(target, rel), rel)
        z.writestr("UPDATE-README.txt", "\n".join(readme) + "\n")
    shutil.rmtree(work, ignore_errors=True)
    print(f"ok: {out} ({len(files)} code files + {len(autoload)} autoload files, {os.path.getsize(out) / 1024:.0f} KB)")
    for f in files:
        print("  " + f)


if __name__ == "__main__":
    main()
