"""Builds dist/varagh-backend.zip: everything the server needs on a host, nothing it does not.

Run (from anywhere):  python backend-laravel/deploy/build-package.py
Needs PHP and Composer on this machine (composer installs the production dependencies into the package, so the
host needs no Composer, no SSH and no internet). Output: <repo>/dist/varagh-backend.zip
"""
import os
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
APP = os.path.dirname(HERE)
REPO = os.path.dirname(APP)
COMPOSER = next((p for p in (r"C:\Users\AMIR\tools\composer\composer.phar", "composer.phar") if os.path.exists(p)), None)
PHP = shutil.which("php") or r"C:\Users\AMIR\tools\php\php.exe"

SKIP_DIRS = {".git", "vendor", "tests", "node_modules", "deploy", ".idea", ".vscode", ".phpunit.cache"}
SKIP_FILES = {".env", "phpunit.xml", "serve-local.ps1", "stop-local.ps1", ".phpunit.result.cache", "package.json", "vite.config.js"}


def ignore(directory, names):
    rel = os.path.relpath(directory, APP).replace("\\", "/")
    out = []
    for n in names:
        if n in SKIP_DIRS and rel == ".":
            out.append(n)
        elif n in SKIP_FILES and rel == ".":
            out.append(n)
        elif n.endswith(".sqlite") or n.endswith(".log"):
            out.append(n)
        elif rel.startswith("storage") and rel != "storage" and n not in (".gitignore",) and os.path.isfile(os.path.join(directory, n)):
            out.append(n)  # no local logs, caches, uploaded books or generated secrets
        elif rel == "storage/app" and n in ("varagh", "private", "public"):
            out.append(n)
        elif rel == "bootstrap/cache" and n != ".gitignore":
            out.append(n)
    return out


SECRETS = os.path.join(HERE, "env.secrets")


def read_secrets():
    """KEY=VALUE lines of deploy/env.secrets (git-ignored: the owner's SMS token and the like); {} without the file."""
    if not os.path.exists(SECRETS):
        return {}
    out = {}
    for line in open(SECRETS, encoding="utf-8"):
        line = line.strip()
        if line and not line.startswith("#") and "=" in line:
            key, value = line.split("=", 1)
            out[key.strip()] = value.strip()
    return out


def fill_env(text, values):
    """Sets each key in the template: its "KEY=" or commented "# KEY=" line is replaced, else the line is added."""
    lines = text.split("\n")
    for key, value in values.items():
        for i, line in enumerate(lines):
            if line.lstrip("# ").startswith(key + "="):
                lines[i] = f"{key}={value}"
                break
        else:
            lines.append(f"{key}={value}")
    return "\n".join(lines)


def main():
    if COMPOSER is None:
        sys.exit("composer.phar not found")
    work = tempfile.mkdtemp(prefix="varagh-package-")
    target = os.path.join(work, "varagh-backend")
    shutil.copytree(APP, target, ignore=ignore)
    for d in ("storage/app", "storage/framework/cache/data", "storage/framework/sessions", "storage/framework/views",
              "storage/logs", "bootstrap/cache", "database"):
        os.makedirs(os.path.join(target, d), exist_ok=True)

    print("composer install --no-dev ...")
    subprocess.run([PHP, COMPOSER, "install", "--no-dev", "--optimize-autoloader", "--no-interaction", "--no-progress", "--prefer-dist"],
                   cwd=target, check=True)
    # composer's post-install scripts boot the app, and zero-config then writes secrets for *this* machine;
    # the host must generate its own, so nothing generated during the build may ship.
    for generated in ("storage/app/secrets.json", ".env"):
        p = os.path.join(target, generated)
        if os.path.exists(p):
            os.remove(p)
    for cached in os.listdir(os.path.join(target, "bootstrap", "cache")):
        if cached != ".gitignore":
            os.remove(os.path.join(target, "bootstrap", "cache", cached))
    with open(os.path.join(target, ".env.example"), "w", encoding="utf-8", newline="\n") as f:
        f.write(fill_env(open(os.path.join(HERE, "env.minimal"), encoding="utf-8").read(), read_secrets()))
    shutil.copy(os.path.join(HERE, "README-DEPLOY.md"), os.path.join(target, "README-DEPLOY.md"))
    for stale in ("composer.lock",):
        pass  # kept: it documents the exact versions in vendor/

    os.makedirs(os.path.join(REPO, "dist"), exist_ok=True)
    out = os.path.join(REPO, "dist", "varagh-backend.zip")
    if os.path.exists(out):
        os.remove(out)
    count = 0
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for root, dirs, files in os.walk(target):
            for name in files:
                full = os.path.join(root, name)
                z.write(full, os.path.relpath(full, target).replace("\\", "/"))
                count += 1
            if not files and not dirs:  # keep empty writable folders
                z.writestr(os.path.relpath(root, target).replace("\\", "/") + "/", "")
    shutil.rmtree(work, ignore_errors=True)
    print(f"ok: {out} ({count} files, {os.path.getsize(out) / 1048576:.1f} MB)")


if __name__ == "__main__":
    main()
