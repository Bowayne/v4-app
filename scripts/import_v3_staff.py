#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) named staff into V4's portal_staff table.

Every customer already got a universal 'HR'/159753 row seeded directly by the schema
migration -- this script only imports V3's *named* individual staff (Samantha, Shannon,
etc). V3 only ever stored a recoverable plaintext PIN for the universal HR rows; named
staff only have a one-way pin_hash, so there is no real PIN value to carry over -- these
rows import with pin=NULL and the admin UI treats that as "needs a PIN set".

Usage:
    python import_v3_staff.py --dry-run
    python import_v3_staff.py
"""
import argparse
import json
import os
import sqlite3
import sys
import urllib.error
import urllib.request

V3_DB = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\burn_portal_v3.sqlite3"
API_BASE = "https://www.burncomputers.co.za/api/v4"
SCRIPT_DIR = os.path.dirname(__file__)
CUSTOMER_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress.json")
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_staff.json")


def api_call(method, path, body=None, token=None):
    url = API_BASE + path
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", f"Bearer {token}")
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return json.loads(resp.read())
    except urllib.error.HTTPError as e:
        body_text = e.read().decode(errors="replace")
        raise RuntimeError(f"HTTP {e.code} on {method} {path}: {body_text}")


def load_json(path, default):
    if os.path.exists(path):
        with open(path, encoding="utf-8") as f:
            return json.load(f)
    return default


def save_progress(progress):
    with open(PROGRESS_FILE, "w", encoding="utf-8") as f:
        json.dump(progress, f, indent=2)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    customer_progress = load_json(CUSTOMER_PROGRESS_FILE, {})
    if not customer_progress:
        print("ERROR: run import_v3_customers.py first.", file=sys.stderr)
        sys.exit(1)

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM staff WHERE lower(name) != 'hr' AND deleted_at IS NULL ORDER BY client_id")
    staff_rows = cur.fetchall()

    progress = load_json(PROGRESS_FILE, {})
    token = None
    if not args.dry_run:
        username = os.environ.get("V4_IMPORT_USER") or "admin"
        password = os.environ.get("V4_IMPORT_PASS")
        if not password:
            print("ERROR: set V4_IMPORT_PASS env var before running.", file=sys.stderr)
            sys.exit(1)
        login = api_call("POST", "/auth/login", {"username": username, "password": password})
        token = login["data"]["token"]
        print("Logged in.\n", flush=True)

    created = 0
    skipped_no_customer = 0
    skipped_done = 0

    for staff in staff_rows:
        key = str(staff["id"])
        if key in progress:
            skipped_done += 1
            continue

        customer_info = customer_progress.get(str(staff["client_id"]))
        if not customer_info:
            print(f"WARNING: staff id={staff['id']} ({staff['name']}) references client_id={staff['client_id']} not found -- skipped.", flush=True)
            skipped_no_customer += 1
            continue
        customer_id = customer_info["new_customer_id"]

        if args.dry_run:
            print(f"--- staff id={staff['id']} '{staff['name']}' -> customer #{customer_id} ---")
            continue

        result = api_call("POST", f"/customers/{customer_id}/staff", {"name": staff["name"]}, token=token)
        new_id = result["data"]["id"]
        progress[key] = {"new_staff_id": new_id, "customer_id": customer_id}
        save_progress(progress)
        created += 1
        print(f"Created staff #{new_id} '{staff['name']}' under customer #{customer_id}", flush=True)

    if args.dry_run:
        print(f"\n[DRY RUN] {len(staff_rows)} named-staff rows inspected ({skipped_no_customer} would skip for missing customer).")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_no_customer} skipped (no customer), {skipped_done} already imported.")
    conn.close()


if __name__ == "__main__":
    main()
