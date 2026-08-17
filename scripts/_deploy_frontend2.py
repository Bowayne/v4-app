import json
import os
from ftplib import FTP

CREDS_FILE = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\.secrets\cpanel_credentials.json"
LOCAL_DIST = r"C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app\frontend\dist"
REMOTE_ROOT = "/public_html/v4"

with open(CREDS_FILE, encoding="utf-8-sig") as f:
    creds = json.load(f)

ftp = FTP("burncomputers.co.za", timeout=30)
ftp.login(creds["username"], creds["password"])


def ensure_remote_dir(remote_dir):
    parts = remote_dir.strip("/").split("/")
    path = ""
    for part in parts:
        path += "/" + part
        try:
            ftp.mkd(path)
        except Exception:
            pass


def upload_dir(local_dir, remote_dir):
    ensure_remote_dir(remote_dir)
    for entry in sorted(os.listdir(local_dir)):
        local_path = os.path.join(local_dir, entry)
        remote_path = remote_dir + "/" + entry
        if os.path.isdir(local_path):
            upload_dir(local_path, remote_path)
        else:
            with open(local_path, "rb") as fh:
                print(f"  UPLOAD {remote_path}")
                ftp.storbinary(f"STOR {remote_path}", fh)


upload_dir(LOCAL_DIST, REMOTE_ROOT)
ftp.quit()
print("Done.")
