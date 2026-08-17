#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) repairs into V4 as jobs + one child repair (fault) record.

Read-only against V3's SQLite file. Writes go through the real V4 REST API.
Depends on scripts/import_progress.json (customers) already being complete.

Usage:
    python import_v3_jobs.py --dry-run
    python import_v3_jobs.py             # real run (resumable)
"""
import argparse
import json
import os
import re
import sqlite3
import sys
import urllib.error
import urllib.parse
import urllib.request

V3_DB = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\burn_portal_v3.sqlite3"
API_BASE = "https://www.burncomputers.co.za/api/v4"
SCRIPT_DIR = os.path.dirname(__file__)
CUSTOMER_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress.json")
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_jobs.json")
LEGACY_SOURCE = "burn_portal_v3_repairs"

# V3 repairs.status -> V4 jobs.status. 'returned' is its own distinct V4 status (added after
# the first import round, when it was still lumped into 'completed') -- physically handed back
# to the customer, as opposed to 'completed' (repair work done, not necessarily collected yet).
RETURNED_STATUSES = {"returned"}
COMPLETED_STATUSES = {"delivered", "finished", "invoiced", "converted"}
READY_STATUSES = {"ready to be returned"}
# everything else (draft/sent/booked in/busy/accepted/waiting for parts/repairing/
# pending_decision/imported) falls through to 'intake'

EXTRAS_LABELS = {
    "charger": "charger", "Charger": "charger",
    "bag": "bag_sleeve", "bag_sleeve": "bag_sleeve",
    "power_cord": "power_cord",
    "controller": "controller",
    "hdmi_cable": "hdmi_cable",
    "other": "other",
    "no_extras": "no_extras", "No-Extras": "no_extras",
}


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


def decode_extras(raw):
    if not raw or not raw.strip():
        return []
    raw = raw.strip()
    if raw.startswith("a:"):
        tokens = re.findall(r's:\d+:"([^"]*)"', raw)
    else:
        tokens = [t.strip() for t in raw.split(",") if t.strip()]
    return [EXTRAS_LABELS.get(t, t) for t in tokens]


def map_status(v3_status):
    s = (v3_status or "").strip().lower()
    if s in RETURNED_STATUSES:
        return "returned"
    if s in COMPLETED_STATUSES:
        return "completed"
    if s in READY_STATUSES:
        return "ready_for_collection"
    return "intake"


def clean_date(s):
    if not s:
        return None
    return s.split(".")[0] or None


def find_or_create_device(customer_id, serial, item_type, brand_model, token, device_cache):
    serial = (serial or "").strip()
    if not serial or serial == "*":
        serial = None

    if serial and serial in device_cache:
        return device_cache[serial]

    if serial:
        found = api_call("GET", f"/devices?search={urllib.parse.quote(serial)}", token=token)
        for d in found.get("data", []):
            if (d.get("serial_number") or "").strip().upper() == serial.upper():
                device_cache[serial] = d["id"]
                return d["id"]

    payload = {
        "customer_id": customer_id,
        "type": item_type or None,
        "model": brand_model or None,
        "serial_number": serial,
    }
    created = api_call("POST", "/devices", payload, token=token)
    device_id = created["data"]["id"]
    if serial:
        device_cache[serial] = device_id
    return device_id


def build_job_payload(repair, customer_id, device_id):
    v4_status = map_status(repair["status"])
    return {
        "customer_id": customer_id,
        "device_id": device_id,
        "status": v4_status,
        "intake_date": (clean_date(repair["created_at"]) or "1970-01-01 00:00:00").split(" ")[0],
        "intake_notes": repair["notes"] or repair["internal_notes"] or None,
        "technician": None,
        "priority": "medium",
        "actual_completion": (clean_date(repair["returned_at"]) or "").split(" ")[0] or None,
        "legacy_source": LEGACY_SOURCE,
        "legacy_id": repair["legacy_id"],
        "legacy_status": repair["status"],
        "negligence": (repair["negligence"] or "").strip() or None,
        "extras": decode_extras(repair["extras"]),
        "raw_json": dict(repair),
        "created_at": clean_date(repair["created_at"]),
        "updated_at": clean_date(repair["updated_at"]),
    }


def build_repair_payload(job_id, repair, v4_status):
    repair_status = "completed" if v4_status == "completed" else (
        "in_progress" if (repair["status"] or "").strip().lower() in
        {"repairing", "waiting for parts", "busy"} else "identified"
    )
    return {
        "job_id": job_id,
        "fault_description": repair["fault"] or "",
        "repair_status": repair_status,
        "estimated_cost": repair["quote_amount"] or 0,
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    customer_progress = load_json(CUSTOMER_PROGRESS_FILE, {})
    if not customer_progress:
        print("ERROR: customer import progress file missing/empty -- run import_v3_customers.py first.", file=sys.stderr)
        sys.exit(1)

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM repairs ORDER BY created_at")
    repairs = cur.fetchall()

    progress = load_json(PROGRESS_FILE, {})
    token = None
    device_cache = {}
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
    skipped_sale = 0
    skipped_no_client = 0
    skipped_done = 0

    for repair in repairs:
        key = str(repair["id"])
        if key in progress:
            skipped_done += 1
            continue

        if (repair["item_type"] or "").strip().lower() == "sale":
            skipped_sale += 1
            continue

        if repair["client_id"] is None:
            print(f"WARNING: repair id={repair['id']} (legacy_id={repair['legacy_id']}) has no client_id -- skipped.", flush=True)
            skipped_no_client += 1
            continue

        customer_info = customer_progress.get(str(repair["client_id"]))
        if not customer_info:
            print(f"WARNING: repair id={repair['id']} references client_id={repair['client_id']} not found in customer progress -- skipped.", flush=True)
            skipped_no_client += 1
            continue
        customer_id = customer_info["new_customer_id"]

        if args.dry_run:
            device_id = None
        else:
            device_id = find_or_create_device(
                customer_id, repair["serial"], repair["item_type"], repair["brand_model"], token, device_cache
            )

        job_payload = build_job_payload(repair, customer_id, device_id)

        if args.dry_run:
            print(f"--- repair id={repair['id']} legacy_id={repair['legacy_id']} -> job ---")
            print(json.dumps(job_payload, indent=2, default=str))
            print()
            continue

        job_result = api_call("POST", "/jobs", job_payload, token=token)
        job_id = job_result["data"]["id"]

        repair_payload = build_repair_payload(job_id, repair, job_payload["status"])
        repair_result = api_call("POST", "/repairs", repair_payload, token=token)
        repair_child_id = repair_result["data"]["id"]

        progress[key] = {"new_job_id": job_id, "new_repair_child_id": repair_child_id}
        save_progress(progress)
        created += 1
        print(f"Created job #{job_id} (repair child #{repair_child_id}) from repair id={repair['id']}", flush=True)

    if args.dry_run:
        print(f"\n[DRY RUN] {len(repairs)} repair rows inspected "
              f"({skipped_sale} would skip as Sale, {skipped_no_client} would skip for missing customer).")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_sale} skipped (Sale), "
          f"{skipped_no_client} skipped (no customer), {skipped_done} already imported.")
    conn.close()


if __name__ == "__main__":
    main()
