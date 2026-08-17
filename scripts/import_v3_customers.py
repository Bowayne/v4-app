#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) customers into V4's live customers table.

Read-only against V3's SQLite file. Writes go through the real V4 REST API
(POST/PUT /customers), never direct SQL, so validation/number-generation/audit
logging all run exactly as they do for a normal UI-driven create.

Usage:
    python import_v3_customers.py --dry-run   # preview payloads, no API calls
    python import_v3_customers.py             # real run (resumable)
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
PROGRESS_FILE = os.path.join(os.path.dirname(__file__), "import_progress.json")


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


def title_case(name):
    if not name:
        return name
    return " ".join(w.capitalize() if w.islower() or w.isupper() else w for w in name.split(" "))


def load_progress():
    if os.path.exists(PROGRESS_FILE):
        with open(PROGRESS_FILE, encoding="utf-8") as f:
            return json.load(f)
    return {}


def save_progress(progress):
    with open(PROGRESS_FILE, "w", encoding="utf-8") as f:
        json.dump(progress, f, indent=2)


def build_payload(client_row, emails):
    c = dict(client_row)

    email_rows = []
    seen = set()
    if c.get("email"):
        email_rows.append({"email": c["email"], "label": "primary", "is_active": True})
        seen.add(c["email"].strip().lower())
    for e in emails:
        addr = e["email"].strip()
        if addr.lower() in seen:
            continue
        seen.add(addr.lower())
        email_rows.append({"email": addr, "label": None, "is_active": bool(e["selected"])})

    address = c.get("address") or None

    payload = {
        "name": title_case(c["canonical_name"]),
        "customer_type": c.get("customer_type") or "individual",
        "account_number": c.get("account_number") or None,
        "phone": c.get("phone") or None,
        "billing_address": address,
        "delivery_address": address,
        "city": c.get("city") or None,
        "vat_number": c.get("vat_number") or None,
        "notes": c.get("notes") or None,
        "emails": email_rows,
        "legacy_source": c.get("legacy_source"),
        "legacy_id": c.get("legacy_id"),
        "sla_monthly_fee": c.get("sla_monthly_fee"),
        "sla_rollover_months": c.get("sla_rollover_months"),
        "raw_json": c,  # full original row, superset of V3's own raw_json field
        "created_at": (c.get("created_at") or "").split(".")[0] or None,
        "updated_at": (c.get("updated_at") or "").split(".")[0] or None,
    }
    if c.get("deleted_at"):
        payload["deleted_at"] = c["deleted_at"].split(".")[0]

    return payload


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM clients ORDER BY id")
    clients = cur.fetchall()

    progress = load_progress()
    token = None
    if not args.dry_run:
        # getpass()/input() don't reliably read from a piped/non-tty stdin in this
        # environment -- env vars avoid that entirely and are never persisted to disk.
        username = os.environ.get("V4_IMPORT_USER") or "admin"
        password = os.environ.get("V4_IMPORT_PASS")
        if not password:
            print("ERROR: set V4_IMPORT_PASS (and optionally V4_IMPORT_USER) env vars before running.", file=sys.stderr)
            sys.exit(1)
        login = api_call("POST", "/auth/login", {"username": username, "password": password})
        token = login["data"]["token"]
        print("Logged in.\n", flush=True)

    created = 0
    skipped = 0
    for client in clients:
        # Keyed by V3's own internal id (clients.id) -- this is what owner_client_id
        # actually references (a FK to clients.id, NOT legacy_id), so using the same
        # key space here is what makes pass 2's owner lookup correct.
        key = str(client["id"])
        if key in progress:
            skipped += 1
            continue

        cur.execute("SELECT * FROM client_emails WHERE client_id = ?", (client["id"],))
        emails = cur.fetchall()
        payload = build_payload(client, emails)

        if args.dry_run:
            print(f"--- {payload['name']} (v3 id={client['id']}, legacy_id={client['legacy_id']}) ---")
            print(json.dumps(payload, indent=2, default=str))
            print()
            continue

        result = api_call("POST", "/customers", payload, token=token)
        new_id = result["data"]["id"]
        progress[key] = {
            "new_customer_id": new_id,
            "owner_client_id": client["owner_client_id"],
            "name": payload["name"],
        }
        save_progress(progress)
        created += 1
        print(f"Created customer #{new_id}: {payload['name']} (v3 id={client['id']})", flush=True)

    if args.dry_run:
        print(f"\n[DRY RUN] {len(clients)} client rows would be processed.")
        conn.close()
        return

    print(f"\nPass 1 done: {created} created, {skipped} already imported (skipped).")

    # Pass 2: owner/branch links, now that every V3 client id has a new customer_id
    print("\n--- Pass 2: owner/branch links ---")
    linked = 0
    for key, info in progress.items():
        owner_v3_id = info.get("owner_client_id")
        if not owner_v3_id:
            continue
        owner_info = progress.get(str(owner_v3_id))
        if not owner_info:
            print(f"  WARNING: owner client id {owner_v3_id} not found in progress map for {info['name']}")
            continue
        api_call("PUT", f"/customers/{info['new_customer_id']}",
                  {"owner_customer_id": owner_info["new_customer_id"]}, token=token)
        print(f"  Linked {info['name']} -> owner {owner_info['name']}")
        linked += 1

    print(f"\nDone. {created} created this run, {linked} owner links set.")
    conn.close()


if __name__ == "__main__":
    main()
