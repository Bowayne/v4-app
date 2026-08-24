import json
import os
from ftplib import FTP

CREDS_FILE = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\.secrets\cpanel_credentials.json"
LOCAL_ROOT = r"C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app\backend-php"
REMOTE_ROOT = "/public_html/api/v4"

# Temp one-off migration/fix scripts that live in backend-php/ during development but were
# never meant to be deployed (or already deleted remotely after use).
SKIP_FILES = {"_bulk_intake_to_returned.php", "_migrate_supplemental.php", "_lookup_cash_crusaders.php", "_fix_checklist_066_061.php", "_setup_cash_crusaders_pricelist.php", "_migrate_accounting_tables.php", "_migrate_accounting_v2.php", "_migrate_accounting_v2_reset_imports.php", "_migrate_accounting_v2_cleanup_test_import.php", "_migrate_accounting_v2_transfer_direction.php", "_migrate_onedrive_documents.php", "_migrate_task_job_link.php", "_migrate_accounting_v4_dedupe_whitespace.php", "_migrate_customer_is_test_flag.php"}
SKIP_DIRS = {"models"}  # not used by index.php routing; avoid uploading dead code paths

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
        if entry in SKIP_FILES or entry in SKIP_DIRS:
            continue
        local_path = os.path.join(local_dir, entry)
        remote_path = remote_dir + "/" + entry
        if os.path.isdir(local_path):
            upload_dir(local_path, remote_path)
        else:
            with open(local_path, "rb") as fh:
                print(f"  UPLOAD {remote_path}")
                ftp.storbinary(f"STOR {remote_path}", fh)


upload_dir(LOCAL_ROOT, REMOTE_ROOT)
ftp.quit()
print("Done.")
