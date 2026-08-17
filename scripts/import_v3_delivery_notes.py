#!/usr/bin/env python3
"""Import V3 delivery_notes into V4.

V3's delivery_notes.repair_ids is a comma-separated list of repairs.legacy_id values (NOT
repairs.id) -- resolve legacy_id -> repairs.id -> V4 job_id via import_progress_jobs.json.
Only 12 rows total in V3, none soft-deleted.

Usage:
    python import_v3_delivery_notes.py --dry-run
    python import_v3_delivery_notes.py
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
JOBS_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_jobs.json")
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_delivery_notes.json")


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
    jobs_progress = load_json(JOBS_PROGRESS_FILE, {})
    if not customer_progress or not jobs_progress:
        print("ERROR: run import_v3_customers.py and import_v3_jobs.py first.", file=sys.stderr)
        sys.exit(1)

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM delivery_notes ORDER BY created_at")
    rows = cur.fetchall()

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
    skipped_done = 0

    for row in rows:
        key = str(row["id"])
        if key in progress:
            skipped_done += 1
            continue

        cust_info = customer_progress.get(str(row["client_id"]))
        if not cust_info:
            print(f"SKIP note {row['number']} (id={row['id']}): no V4 customer for client_id={row['client_id']}")
            continue
        customer_id = cust_info["new_customer_id"]

        legacy_ids = [x.strip() for x in (row["repair_ids"] or "").split(",") if x.strip()]
        job_ids = []
        for lid in legacy_ids:
            cur.execute("SELECT id FROM repairs WHERE legacy_id = ?", (lid,))
            repair_row = cur.fetchone()
            if not repair_row:
                print(f"  WARNING: note {row['number']}: repair legacy_id={lid} not found in V3, skipping this job")
                continue
            job_info = jobs_progress.get(str(repair_row["id"]))
            if not job_info:
                print(f"  WARNING: note {row['number']}: repair id={repair_row['id']} (legacy_id={lid}) has no V4 job, skipping this job")
                continue
            job_ids.append(job_info["new_job_id"])

        if not job_ids:
            print(f"SKIP note {row['number']} (id={row['id']}): no resolvable jobs")
            continue

        payload = {
            "customer_id": customer_id,
            "job_ids": job_ids,
            "delivery_date": row["date"] or None,
            "notes": row["notes"] or None,
            "received_by": row["signed_name"] or None,
        }

        if args.dry_run:
            print(f"--- note id={row['id']} {row['number']} -> customer_id={customer_id} job_ids={job_ids} ---")
            print(json.dumps(payload, indent=2, default=str))
            print()
            continue

        result = api_call("POST", "/delivery_notes", payload, token=token)
        new_id = result["data"]["id"]
        progress[key] = {"new_delivery_note_id": new_id, "customer_id": customer_id, "job_ids": job_ids}
        save_progress(progress)
        created += 1
        print(f"Created delivery note #{new_id} ({row['number']} -> customer_id={customer_id}, jobs={job_ids})", flush=True)

    if args.dry_run:
        print(f"\n[DRY RUN] {len(rows)} delivery note rows inspected.")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_done} already imported.")
    conn.close()


if __name__ == "__main__":
    main()
