import argparse
import base64
import json
import re
import subprocess
import time
import urllib.request
import uuid
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def main():
    parser = argparse.ArgumentParser(description="Send a signed Varagh PHP update over HTTPS.")
    parser.add_argument("site")
    parser.add_argument("--key", required=True, type=Path)
    parser.add_argument("files", nargs="+")
    args = parser.parse_intermixed_args()
    if not re.fullmatch(r"https://[A-Za-z0-9.-]+(?::[0-9]+)?/?", args.site):
        parser.error("Use the HTTPS origin of the Varagh server.")
    files = []
    for name in args.files:
        if not re.fullmatch(r"(?:app|routes|database/migrations)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+[.]php", name):
            parser.error("Unsupported PHP path: " + name)
        files.append({"path": name, "content": base64.b64encode((ROOT / name).read_bytes()).decode()})
    body = json.dumps({"issuedAt": int(time.time()), "nonce": str(uuid.uuid4()), "files": files}).encode()
    signature = subprocess.run(["openssl", "dgst", "-sha256", "-sign", str(args.key)], input=body,
                               capture_output=True, check=True).stdout
    request = urllib.request.Request(args.site.rstrip("/") + "/v1/deployment/code", data=body, headers={
        "Content-Type": "application/json", "Accept": "application/json",
        "X-Deploy-Signature": base64.b64encode(signature).decode(),
    })

    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *args, **kwargs):
            return None

    with urllib.request.build_opener(NoRedirect).open(request, timeout=45) as response:
        print(response.read().decode())


if __name__ == "__main__":
    main()
