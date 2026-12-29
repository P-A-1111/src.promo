#!/usr/bin/env python3
"""Sobe JS/CSS/chunks do build para o static (R2 content-palv).

O base do Vite e https://static.palv.org/, entao todo deploy precisa
rodar isto ANTES de subir o binario Go, senao o HTML aponta para
asset que ainda nao existe no static.
Uso: python3 scripts/upload-static.py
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
