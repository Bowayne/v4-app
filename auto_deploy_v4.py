#!/usr/bin/env python3
"""DEPRECATED - DO NOT USE. Deploys from .v4-deploy-package, a staging copy that is not kept
in sync with backend-php/ or frontend/dist and silently overwrites live files with stale ones
(caused real regressions on 2026-08-04). Use scripts/_deploy_frontend2.py and
scripts/_deploy_backend_full.py instead, which deploy straight from live source."""

raise SystemExit(
    "auto_deploy_v4.py is disabled: it deploys from a stale .v4-deploy-package staging copy.\n"
    "Use scripts/_deploy_frontend2.py (frontend) and scripts/_deploy_backend_full.py (backend) instead."
)

import json
import os
import sys
from ftplib import FTP

CREDS_FILE = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\.secrets\cpanel_credentials.json"
LOCAL_ROOT = r"C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app\.v4-deploy-package"
REMOTE_ROOT = "/public_html"

with open(CREDS_FILE, encoding="utf-8-sig") as f:
    creds = json.load(f)

FTP_HOST = "burncomputers.co.za"
FTP_USER = creds["username"]
FTP_PASS = creds["password"]


def ensure_remote_dir(ftp, remote_dir):
    parts = remote_dir.strip("/").split("/")
    path = ""
    for part in parts:
        path += "/" + part
        try:
            ftp.mkd(path)
        except Exception:
            pass  # already exists


def upload_dir(ftp, local_dir, remote_dir):
    ensure_remote_dir(ftp, remote_dir)
    for entry in sorted(os.listdir(local_dir)):
        local_path = os.path.join(local_dir, entry)
        remote_path = remote_dir + "/" + entry
        if os.path.isdir(local_path):
            upload_dir(ftp, local_path, remote_path)
        else:
            with open(local_path, "rb") as fh:
                print(f"  UPLOAD {remote_path}")
                ftp.storbinary(f"STOR {remote_path}", fh)


def main():
    print(f"Connecting to ftp://{FTP_HOST} as {FTP_USER} ...")
    ftp = FTP(FTP_HOST, timeout=30)
    ftp.login(FTP_USER, FTP_PASS)
    print("Connected.")

    api_local = os.path.join(LOCAL_ROOT, "api", "v4")
    web_local = os.path.join(LOCAL_ROOT, "v4")

    print("\n>>> Uploading PHP backend to /public_html/api/v4 ...")
    upload_dir(ftp, api_local, f"{REMOTE_ROOT}/api/v4")

    print("\n>>> Uploading frontend to /public_html/v4 ...")
    upload_dir(ftp, web_local, f"{REMOTE_ROOT}/v4")

    ftp.quit()
    print("\n[OK] Deployment complete.")


if __name__ == "__main__":
    main()
