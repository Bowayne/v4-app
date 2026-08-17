#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) quotes into V4.

Read-only against V3's SQLite file. Writes go through the real V4 REST API
using the QuotesController '_import' bypass (preserves original numbers/status/
totals instead of recomputing). Depends on import_progress.json (customers) and
import_progress_jobs.json (jobs) already being complete.

Usage:
    python import_v3_quotes.py --dry-run
    python import_v3_quotes.py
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
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_quotes.json")
LEGACY_SOURCE = "burn_portal_v3_quotes"

STATUS_MAP = {
    "void": "declined",
    "invoiced": "converted",
    "converted": "converted",
    "sent": "sent",
    "accepted": "approved",
    "imported": "sent",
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


def map_status(v3_status, repair=None):
    base = STATUS_MAP.get((v3_status or "").strip().lower(), "sent")
    if base == "converted":
        return base  # already implies approved + invoiced -- never downgrade this

    # V3's quotes.status is not reliable on its own -- a real production import surfaced 13
    # quotes marked 'Void'/'sent' whose linked repair's own `approval` field (or, failing
    # that, `paid_status`) clearly showed the repair was actually approved (some even paid).
    # 'Void' at the quote level seems to mean "this quote document isn't the operative record"
    # (repair approval was tracked on the repair itself instead), not "customer declined" --
    # so the repair's approval/paid_status wins over `base` whenever it gives a clear signal.
    if repair:
        approval = (repair["approval"] or "").strip().lower()
        paid = (repair["paid_status"] or "").strip().lower()
        if approval in ("approved", "accepted"):
            return "approved"
        if approval in ("denied", "no_fix", "cancelled"):
            return "declined"
        if paid in ("paid", "yes"):
            return "approved"
    return base


def clean_date(s):
    if not s or not s.strip() or s.startswith("0000-00-00"):
        return None
    return s.split(".")[0].split(" ")[0]


def parse_line_items(raw, fallback_desc, fallback_total):
    try:
        items = json.loads(raw) if raw else []
        if isinstance(items, list) and items:
            return items
    except (json.JSONDecodeError, TypeError):
        pass
    return [{"desc": fallback_desc or "Imported from V3", "qty": 1, "rate": fallback_total or 0, "amount": fallback_total or 0}]


def build_quote_payload(quote, customer_id, job_id, number, repair=None):
    v4_status = map_status(quote["status"], repair)
    payload = {
        "_import": True,
        "quote_number": number,
        "customer_id": customer_id,
        "job_id": job_id,
        "description": quote["subject"] or None,
        "line_items_json": parse_line_items(quote["line_items_json"], quote["subject"], quote["total"]),
        "subtotal_before_discount": quote["subtotal"] or 0,
        "subtotal_after_discount": quote["subtotal"] or 0,
        "total_amount": quote["total"] or 0,
        "validity_days": 30,
        "status": v4_status,
        "legacy_source": LEGACY_SOURCE,
        "legacy_id": quote["legacy_id"],
        "raw_json": dict(quote),
        "created_at": clean_date(quote["created_at"]) and quote["created_at"].split(".")[0],
        "updated_at": clean_date(quote["updated_at"]) and quote["updated_at"].split(".")[0],
    }
    if v4_status == "declined":
        payload["declined_reason"] = "Imported as Void from V3"
    return payload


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
    cur.execute("SELECT * FROM quotes ORDER BY created_at")
    quotes = cur.fetchall()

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

    # Sequential V4-native numbering, continuing across a resumed run.
    next_num = 1
    for info in progress.values():
        n = info.get("seq")
        if n and n >= next_num:
            next_num = n + 1

    created = 0
    skipped_no_client = 0
    skipped_done = 0

    for quote in quotes:
        key = str(quote["id"])
        if key in progress:
            skipped_done += 1
            continue

        client_key = str(quote["client_id"]) if quote["client_id"] is not None else None
        customer_info = customer_progress.get(client_key) if client_key else None
        if not customer_info:
            print(f"WARNING: quote id={quote['id']} (legacy_id={quote['legacy_id']}) has no resolvable customer -- skipped.", flush=True)
            skipped_no_client += 1
            continue
        customer_id = customer_info["new_customer_id"]

        job_id = None
        repair = None
        if quote["repair_id"] is not None:
            job_info = jobs_progress.get(str(quote["repair_id"]))
            if job_info:
                job_id = job_info["new_job_id"]
            cur.execute("SELECT approval, paid_status FROM repairs WHERE id = ?", (quote["repair_id"],))
            repair = cur.fetchone()

        number = f"QT-{next_num:06d}"
        payload = build_quote_payload(quote, customer_id, job_id, number, repair)

        if args.dry_run:
            print(f"--- quote id={quote['id']} legacy_id={quote['legacy_id']} -> {number} ---")
            print(json.dumps(payload, indent=2, default=str))
            print()
            next_num += 1
            continue

        result = api_call("POST", "/quotes", payload, token=token)
        new_id = result["data"]["id"]
        progress[key] = {"new_quote_id": new_id, "seq": next_num, "v3_status": quote["status"]}
        save_progress(progress)
        created += 1
        print(f"Created quote #{new_id} ({number}) from quote id={quote['id']}", flush=True)
        next_num += 1

    if args.dry_run:
        print(f"\n[DRY RUN] {len(quotes)} quote rows inspected ({skipped_no_client} would skip for missing customer).")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_no_client} skipped (no customer), {skipped_done} already imported.")
    conn.close()


if __name__ == "__main__":
    main()
