#!/usr/bin/env python3
"""Upload the build's JS/CSS/chunks to static (R2 content-palv).

Vite's base is https://static.palv.org/, so every deploy must
run this BEFORE uploading the Go binary, otherwise the HTML points to
an asset that does not exist on static yet.
Usage: python3 scripts/upload-static.py
"""
import os
import pathlib
import subprocess
import sys

CF = os.path.expanduser(
    "~/workspace/custom-connectors/custom.cloudflare-api/bin/cloudflare.py"
)
ROOT = pathlib.Path(__file__).resolve().parents[2]
JOBS = []
for rel, prefix in [("go/dist-deals/deals-assets", "deals-assets"),
                    ("react/dist/assets", "assets")]:
    d = ROOT / rel
    if d.is_dir():
        JOBS += [(f, f"{prefix}/{f.name}") for f in sorted(d.iterdir()) if f.is_file()]

CT = {".js": "text/javascript", ".css": "text/css", ".wasm": "application/wasm"}
for f, key in JOBS:
    r = subprocess.run(
        ["python3", CF, "r2-put", "content-palv", key, str(f),
         CT.get(f.suffix, "application/octet-stream")],
        capture_output=True, text=True)
    ok = '"success": true' in r.stdout
    print(key, f.stat().st_size, "OK" if ok else r.stdout[:200])
    if not ok:
        sys.exit(1)
print(f"{len(JOBS)} arquivos no static")
