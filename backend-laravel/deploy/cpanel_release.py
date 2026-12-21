"""Stage the Varagh release ZIP in the private home directory through cPanel UAPI."""
import argparse
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import secrets
import sys
import zipfile

ARCHIVE = Path(__file__).resolve().parents[2] / "dist" / "varagh-release.zip"


def prepare():
    with zipfile.ZipFile(ARCHIVE) as package:
        names = set(package.namelist())
        if not {"artisan", "vendor/autoload.php", "public/index.php"} <= names:
            raise ValueError("Incomplete backend package")
        if any(n.startswith((".env", "storage/", "public/.htaccess")) for n in names):
            raise ValueError("Unexpected host-specific files")
        if package.testzip() is not None:
            raise ValueError("Damaged package")
    content = ARCHIVE.read_bytes()
    return "varagh-release-" + hashlib.sha256(content).hexdigest() + ".zip", content


def upload(host, username, token, filename, content):
    if not re.fullmatch(r"[a-zA-Z0-9.-]+", host) or not re.fullmatch(r"[a-zA-Z0-9_]+", username):
        raise ValueError("Invalid cPanel hostname or username")
    boundary = secrets.token_hex(20)
    body = (f'--{boundary}\r\nContent-Disposition: form-data; name="dir"\r\n\r\n/home/{username}\r\n'
            f'--{boundary}\r\nContent-Disposition: form-data; name="file-1"; filename="{filename}"\r\n'
            'Content-Type: application/zip\r\n\r\n').encode() + content + f'\r\n--{boundary}--\r\n'.encode()
    connection = http.client.HTTPSConnection(host, 2083, timeout=180)
    try:
        connection.request("POST", "/execute/Fileman/upload_files", body, {
            "Authorization": f"cpanel {username}:{token}",
            "Content-Type": "multipart/form-data; boundary=" + boundary})
        response = connection.getresponse()
        if response.status != 200:
            raise ValueError(f"cPanel HTTP {response.status}")
        result = json.load(response)
        result = result.get("result", result)
        if str(result.get("status")) != "1" or result.get("errors"):
            raise ValueError("cPanel rejected the upload: " + str(result.get("errors")))
    finally:
        connection.close()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--upload", action="store_true", help="Send the verified archive to cPanel")
    parser.add_argument("--host", help="Verified cPanel TLS hostname")
    parser.add_argument("--user", help="cPanel username")
    args = parser.parse_args()
    name, data = prepare()
    if args.upload:
        token = os.environ.get("VARAGH_CPANEL_TOKEN")
        if not token or not args.host or not args.user:
            parser.error("--host, --user and local VARAGH_CPANEL_TOKEN are required")
        upload(args.host, args.user, token, name, data)
        print("Staged in cPanel home:", name)
    else:
        print("Verified locally:", name, len(data), "bytes")


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, zipfile.BadZipFile) as exc:
        sys.exit(str(exc))
