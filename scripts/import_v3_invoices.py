#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) invoices into V4, then back-fill quotes.converted_to_invoice_id.

Read-only against V3's SQLite file. Writes go through the real V4 REST API using
InvoicesController's '_import' bypass. Depends on import_progress.json (customers),
import_progress_jobs.json (jobs) and import_progress_quotes.json (quotes) all being
complete -- job-less "Sale" invoices fall out naturally: their repair was intentionally
skipped in the jobs import, so the job lookup here finds nothing and job_id stays null.

Usage:
    python import_v3_invoices.py --dry-run
    python import_v3_invoices.py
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
QUOTES_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_quotes.json")
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_invoices.json")
LEGACY_SOURCE = "burn_portal_v3_invoices"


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


def map_status_and_amounts(invoice):
    status_raw = (invoice["status"] or "").strip().lower()
    payment_raw = (invoice["payment_status"] or "").strip().lower()
    total = invoice["total"] or 0
    # V3's own amount_paid is reasonably trustworthy (spot-checked against payment_status
    # buckets) -- trust it directly rather than re-deriving a value from status alone.
    amount_paid = invoice["amount_paid"] or 0

    if payment_raw == "void" or status_raw == "void":
        return "void", amount_paid, 0
    if payment_raw == "paid":
        return "paid", amount_paid, max(total - amount_paid, 0)
    if payment_raw == "partial":
        return "partial", amount_paid, max(total - amount_paid, 0)
    # unpaid / no / null payment_status
    status = "sent" if invoice["sent_at"] else "draft"
    return status, amount_paid, max(total - amount_paid, 0)


def build_invoice_payload(invoice, customer_id, job_id, quote_id, number):
    status, amount_paid, amount_remaining = map_status_and_amounts(invoice)
    payload = {
        "_import": True,
        "invoice_number": number,
        "job_id": job_id,
        "quote_id": quote_id,
        "customer_id": customer_id,
        "invoice_date": clean_date(invoice["invoice_date"]) or clean_date(invoice["created_at"]) or "1970-01-01",
        "due_date": clean_date(invoice["due_date"]),
        "line_items_json": parse_line_items(invoice["line_items_json"], invoice["subject"], invoice["total"]),
        "subtotal_before_discount": invoice["subtotal"] or 0,
        "subtotal_after_discount": invoice["subtotal"] or 0,
        "total_amount": invoice["total"] or 0,
        "amount_paid": amount_paid,
        "amount_remaining": amount_remaining,
        "notes": invoice["notes"] or None,
        "status": status,
        "legacy_source": LEGACY_SOURCE,
        "legacy_id": invoice["legacy_id"],
        "raw_json": dict(invoice),
        "created_at": clean_date(invoice["created_at"]) and invoice["created_at"].split(".")[0],
        "updated_at": clean_date(invoice["updated_at"]) and invoice["updated_at"].split(".")[0],
    }
    if status == "void":
        payload["void_reason"] = "Imported as Void from V3"
    return payload


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    customer_progress = load_json(CUSTOMER_PROGRESS_FILE, {})
    jobs_progress = load_json(JOBS_PROGRESS_FILE, {})
    quotes_progress = load_json(QUOTES_PROGRESS_FILE, {})
    if not customer_progress or not jobs_progress or not quotes_progress:
        print("ERROR: run import_v3_customers.py, import_v3_jobs.py and import_v3_quotes.py first.", file=sys.stderr)
        sys.exit(1)

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM invoices ORDER BY created_at")
    invoices = cur.fetchall()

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

    next_num = 1
    for info in progress.values():
        n = info.get("seq")
        if n and n >= next_num:
            next_num = n + 1

    created = 0
    skipped_no_client = 0
    skipped_done = 0
    jobless_count = 0

    for invoice in invoices:
        key = str(invoice["id"])
        if key in progress:
            skipped_done += 1
            continue

        client_key = str(invoice["client_id"]) if invoice["client_id"] is not None else None
        customer_info = customer_progress.get(client_key) if client_key else None
        if not customer_info:
            print(f"WARNING: invoice id={invoice['id']} (legacy_id={invoice['legacy_id']}) has no resolvable customer -- skipped.", flush=True)
            skipped_no_client += 1
            continue
        customer_id = customer_info["new_customer_id"]

        job_id = None
        if invoice["repair_id"] is not None:
            job_info = jobs_progress.get(str(invoice["repair_id"]))
            if job_info:
                job_id = job_info["new_job_id"]
        if job_id is None:
            jobless_count += 1

        quote_id = None
        if invoice["quote_id"] is not None:
            quote_info = quotes_progress.get(str(invoice["quote_id"]))
            if quote_info:
                quote_id = quote_info["new_quote_id"]

        number = f"INV-{next_num:06d}"
        payload = build_invoice_payload(invoice, customer_id, job_id, quote_id, number)

        if args.dry_run:
            print(f"--- invoice id={invoice['id']} legacy_id={invoice['legacy_id']} -> {number} (job_id={job_id}) ---")
            print(json.dumps(payload, indent=2, default=str))
            print()
            next_num += 1
            continue

        result = api_call("POST", "/invoices", payload, token=token)
        new_id = result["data"]["id"]
        progress[key] = {
            "new_invoice_id": new_id, "seq": next_num,
            "v3_quote_id": invoice["quote_id"],
        }
        save_progress(progress)
        created += 1
        print(f"Created invoice #{new_id} ({number}) from invoice id={invoice['id']} (job_id={job_id})", flush=True)
        next_num += 1

    if args.dry_run:
        print(f"\n[DRY RUN] {len(invoices)} invoice rows inspected "
              f"({skipped_no_client} would skip for missing customer, {jobless_count} would be job-less).")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_no_client} skipped (no customer), "
          f"{skipped_done} already imported, {jobless_count} job-less.")

    # Back-fill: for every quote that has a matching invoice (via that invoice's own
    # quote_id back-reference), set quotes.converted_to_invoice_id.
    print("\n--- Back-filling quote -> invoice conversion links ---")
    linked = 0
    for inv_key, inv_info in progress.items():
        v3_quote_id = inv_info.get("v3_quote_id")
        if not v3_quote_id:
            continue
        quote_info = quotes_progress.get(str(v3_quote_id))
        if not quote_info:
            continue
        api_call("PUT", f"/quotes/{quote_info['new_quote_id']}",
                  {"converted_to_invoice_id": inv_info["new_invoice_id"]}, token=token)
        print(f"  Linked quote #{quote_info['new_quote_id']} -> invoice #{inv_info['new_invoice_id']}")
        linked += 1

    print(f"\nDone. {linked} quote->invoice links back-filled.")
    conn.close()


if __name__ == "__main__":
    main()
