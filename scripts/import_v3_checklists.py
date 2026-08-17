#!/usr/bin/env python3
"""Import V3 (Burn_Portal_v3) checklists into V4.

V3's checklists are NOT BurnSpec auto-scan payloads -- they're manual technician
inspection forms (WordPress custom fields, "chk_*" keys) with pass/fail/issue/na-style
answers, pricing/upgrade data, and free-text specs. This is structurally different from
what V4's ChecklistsController::parsePayload() expects (BurnSpec's specs.*/checklistData
shape), so this script translates rather than passes the payload through unchanged.

Mapping approach (see CHK_QUESTION_MAP below):
  - Fields with a clear 1:1 match to one of V4's canonical checklist questions (screen,
    keyboard, wifi, ports, etc.) are translated into that exact question text with a
    normalized Pass/Fail/N/A answer, so they render through V4's existing grouped display
    (ChecklistGroups.php) exactly like a BurnSpec-sourced checklist would.
  - Every other non-empty chk_* field (pricing, upgrades, verdict, detailed specs, cosmetic
    sub-fields) is still added to checklistData under a readable label -- it won't match one
    of the 9 canonical groups, so it surfaces in the "Other" bucket, but nothing is silently
    dropped. The complete original row is also preserved in raw_json regardless.

Usage:
    python import_v3_checklists.py --dry-run
    python import_v3_checklists.py
"""
import argparse
import json
import os
import re
import sqlite3
import sys
import urllib.error
import urllib.request

V3_DB = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\burn_portal_v3.sqlite3"
API_BASE = "https://www.burncomputers.co.za/api/v4"
SCRIPT_DIR = os.path.dirname(__file__)
CUSTOMER_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress.json")
JOBS_PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_jobs.json")
PROGRESS_FILE = os.path.join(SCRIPT_DIR, "import_progress_checklists.json")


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


def pass_fail(value, pass_words=("pass",), fail_words=("fail", "issue"), na_words=("na", "")):
    v = (value or "").strip().lower()
    if v in fail_words:
        return "Fail"
    if v in pass_words:
        return "Pass"
    if v in na_words:
        return "N/A"
    return "Pass"  # anything else non-empty and not explicitly fail/na is treated as OK


def yes_no(value, equipped_semantics=False):
    """equipped_semantics=True: 'no' means 'not equipped' (N/A), not 'broken' (Fail) --
    matches V4 question wording like 'Keyboard backlight working (if equipped)'."""
    v = (value or "").strip().lower()
    if v in ("yes", "included", "not_locked"):
        return "Pass"
    if v in ("no", "not_included", "locked"):
        return "N/A" if equipped_semantics else "Fail"
    if v in ("", "na"):
        return "N/A"
    return "Pass"


def inverted(value):
    """For fields where V3's value describes a PROBLEM being present (e.g. chk_screen_marks
    = 'issue' means marks WERE found) but V4's question is phrased as the good/clean state
    ('Screen free of marks') -- 'issue'/truthy-problem -> Fail, blank/na -> Pass."""
    v = (value or "").strip().lower()
    if v in ("issue", "fail", "yes"):
        return "Fail"
    return "Pass"


# (chk_field, V4 canonical question text, normalizer)
CHK_QUESTION_MAP = [
    ("chk_screen", "Screen working and displaying correctly", pass_fail),
    ("chk_screen_marks", "Screen free of pressure spots, backlight bleeding, mura, or keyboard imprints", inverted),
    ("chk_keyboard", "All keyboard keys working", pass_fail),
    ("chk_keyboard_bl", "Keyboard backlight working (if equipped)", lambda v: yes_no(v, True)),
    ("chk_trackpad", "Trackpad working smoothly", pass_fail),
    ("chk_fingerprint", "Fingerprint reader working (if equipped)", lambda v: yes_no(v, True)),
    ("chk_wifi", "Is Wi-Fi working", pass_fail),
    ("chk_bluetooth", "Is Bluetooth working", pass_fail),
    ("chk_usb_a_count_pfn", "Do all USB-A ports work", pass_fail),
    ("chk_usb_c_count_pfn", "Do all USB-C ports work (if any)", pass_fail),
    ("chk_ethernet", "Ethernet port working (if any)", pass_fail),
    ("chk_cardreader", "Does SD card reader work", pass_fail),
    ("chk_kensington", "Kensington lock slot present (if equipped)", lambda v: yes_no(v, True)),
    ("chk_speakers", "Are speakers working and clear", pass_fail),
    ("chk_earphone_pfn", "Is headphone jack working", pass_fail),
    ("chk_mic", "Is microphone working", pass_fail),
    ("chk_webcam", "Is webcam working", pass_fail),
    ("chk_dvd", "Does DVD drive work (if any)", pass_fail),
    ("chk_fan", "Is CPU fan spinning and quiet", pass_fail),
    ("chk_cpu_stability", "CPU stability tested for errors and heating issues", pass_fail),
    ("chk_gpu_stability", "Discrete GPU (dGPU) stability tested (if any)", pass_fail),
    ("chk_bios_lock", "BIOS password unlocked (no lock set)", yes_no),
    ("chk_drivers_installed", "Are all drivers installed", yes_no),
    ("chk_free_office", "Basic software installed (office suite, PDF reader, VLC, 7-Zip)", yes_no),
    ("chk_hinge", "Are hinges tight and smooth", pass_fail),
    ("chk_missing_rubbers", "All screws and rubber feet present", inverted),
    ("chk_liquid_damage", "No visible liquid damage or corrosion (if opened)", inverted),
    ("chk_burnt", "No burnt components or black markings on/around motherboard (if opened)", inverted),
    ("chk_prev_repair", "No signs of previous repair attempts (if opened)", inverted),
    ("chk_charging", "Laptop charging (even if battery is bad)", yes_no),
    ("chk_power_btn", "Power button working and in good shape", pass_fail),
    ("chk_charger", "Charger included", yes_no),
    ("chk_ram_gb_pfn", "RAM tested and stable (no errors)", pass_fail),
]

STORAGE_HEALTH_QUESTION = "Storage/Disk tested and healthy (SMART check)"
HDMI_QUESTION = "HDMI / VGA / other display outputs working"


def build_checklist_data(meta):
    data = {}
    used_keys = set()

    for chk_field, question, normalizer in CHK_QUESTION_MAP:
        if chk_field in meta:
            data[question] = normalizer(meta.get(chk_field))
            used_keys.add(chk_field)

    # Combine the three video-output checks into one canonical question.
    video_vals = [meta.get(k) for k in ("chk_hdmi_pfn", "chk_vga_pfn", "chk_dp_pfn") if meta.get(k)]
    used_keys.update({"chk_hdmi_pfn", "chk_vga_pfn", "chk_dp_pfn", "chk_hdmi", "chk_vga", "chk_dp"})
    if video_vals:
        data[HDMI_QUESTION] = "Fail" if any((v or "").strip().lower() in ("fail", "issue", "no") for v in video_vals) else "Pass"

    # Storage health, from whichever drive bay has data.
    for bay in ("chk_stor1", "chk_stor2"):
        health = meta.get(f"{bay}_health")
        used_keys.update({bay, f"{bay}_size", f"{bay}_health", f"{bay}_note"})
        if health:
            h = health.strip().lower()
            data[STORAGE_HEALTH_QUESTION] = "Fail" if h in ("fail", "bad", "poor") else "Pass"
            break

    # Everything else non-empty: keep visible (readable label) rather than silently dropped.
    # *_note fields on a genuine-problem base value are folded into issueNotes instead (see
    # build_issues); *_note fields on a non-problem base value (e.g. a note attached to a
    # "pass") are kept here so they're still visible, without misrepresenting them as defects
    # in the customer-facing "Issues Found" PDF section.
    for key, value in meta.items():
        if key in used_keys or not value or key == "checklist_access_key":
            continue
        if key.endswith("_note"):
            base_val = (meta.get(key[: -len("_note")]) or "").strip().lower()
            if base_val in PROBLEM_VALUES:
                continue  # goes into issueNotes instead
        label = "V3: " + key.replace("chk_", "").replace("_", " ").strip().title()
        data[label] = str(value)

    return data


PROBLEM_VALUES = {"issue", "fail"}


def build_issues(meta):
    # Only notes attached to an actual problem value render here -- this list becomes the
    # customer-facing "Issues Found" section on the PDF (DocumentRenderer.php), so a note on
    # a "pass"/"na"/"no" (often just "not equipped", not "broken") field must NOT land here.
    # Non-problem notes are still preserved, just under checklistData (see build_checklist_data).
    issues = []
    for key, value in meta.items():
        if not key.endswith("_note") or not value:
            continue
        base = key[: -len("_note")]
        base_val = (meta.get(base) or "").strip().lower()
        if base_val in PROBLEM_VALUES:
            label = base.replace("chk_", "").replace("_", " ").strip().title()
            issues.append({"item": label, "note": value, "price": None})
    return issues


def build_storage_devices(meta):
    devices = []
    for bay in ("chk_stor1", "chk_stor2"):
        dtype = meta.get(bay)
        size = meta.get(f"{bay}_size")
        health = meta.get(f"{bay}_health")
        if not (dtype or size or health):
            continue
        devices.append({
            "type": (dtype or "").upper() or None,
            "size": f"{size}GB" if size else None,
            "health": (health or "").title() or None,
            "name": None,
        })
    return devices


def clean_date(s):
    if not s or not s.strip():
        return None
    return s.split(".")[0]


def build_payload(row, meta, customer_id, job_id):
    checklist_data = build_checklist_data(meta)
    issues = build_issues(meta)
    storage_devices = build_storage_devices(meta)

    battery_wear = meta.get("chk_battery_wear")
    battery_raw = meta.get("chk_battery")  # pass/fail from the manual test

    specs = {
        "cpu": meta.get("chk_spec_cpu") or None,
        "ram": meta.get("chk_spec_ram") or None,
        "storage": meta.get("chk_spec_storage") or None,
        "os": meta.get("chk_spec_os") or None,
        "batteryWear": battery_wear or None,
        "batteryHealth": ("Excellent" if (battery_raw or "").lower() == "pass" else "Replace") if battery_raw else None,
        "chargerWatt": meta.get("chk_charger_watt") or None,
        "chargerPin": meta.get("chk_charger_pin") or None,
        "bitlocker": meta.get("chk_bitlocker") or None,
        "tpm": meta.get("chk_tpm") or None,
        "secureBoot": meta.get("chk_secure_boot") or None,
        "antivirus": meta.get("chk_antivirus") or None,
        "office": meta.get("chk_free_office") or meta.get("chk_ms_office") or None,
    }

    payload = {
        "refCode": row["ref_code"] or row["number"] or None,
        "stockNumber": row["stock_number"] or None,
        "technician": row["technician"] or None,
        "brand": row["brand"] or None,
        "model": row["model"] or None,
        "serial": row["serial"] or None,
        "status": "draft",
        "job_id": job_id,
        "specs": specs,
        "checklistData": checklist_data,
        "issueNotes": issues,
        "storageDevices": storage_devices,
        "tier": meta.get("chk_laptop_tier") or None,
        "legacy_source": "burn_portal_v3_checklists",
        "legacy_id": row["legacy_id"],
        "created_at": clean_date(row["created_at"]),
        "updated_at": clean_date(row["updated_at"]),
    }
    if customer_id:
        payload["customer_id"] = customer_id
    return payload


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    customer_progress = load_json(CUSTOMER_PROGRESS_FILE, {})
    jobs_progress = load_json(JOBS_PROGRESS_FILE, {})
    if not customer_progress:
        print("ERROR: run import_v3_customers.py first.", file=sys.stderr)
        sys.exit(1)

    conn = sqlite3.connect(f"file:{V3_DB}?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    cur = conn.cursor()
    cur.execute("SELECT * FROM checklists ORDER BY created_at")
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

        raw = json.loads(row["raw_json"]) if row["raw_json"] else {}
        meta_raw = raw.get("meta_json") or row["meta_json"]
        meta = json.loads(meta_raw) if isinstance(meta_raw, str) and meta_raw else (meta_raw or {})

        customer_id = None
        if row["client_id"] is not None:
            info = customer_progress.get(str(row["client_id"]))
            if info:
                customer_id = info["new_customer_id"]

        job_id = None
        if row["repair_id"] is not None:
            job_info = jobs_progress.get(str(row["repair_id"]))
            if job_info:
                job_id = job_info["new_job_id"]

        payload = build_payload(row, meta, customer_id, job_id)
        # Full original row preserved regardless of how the fields above were interpreted.
        payload["raw_json"] = dict(row)
        payload["raw_json"]["meta_json_parsed"] = meta

        if args.dry_run:
            print(f"--- checklist id={row['id']} legacy_id={row['legacy_id']} ref={row['ref_code']} -> customer_id={customer_id} job_id={job_id} ---")
            print(json.dumps({k: v for k, v in payload.items() if k != "raw_json"}, indent=2, default=str))
            print()
            continue

        result = api_call("POST", "/checklists", payload, token=token)
        new_id = result["data"]["id"]
        progress[key] = {"new_checklist_id": new_id, "customer_id": customer_id, "job_id": job_id}
        save_progress(progress)
        created += 1
        print(f"Created checklist #{new_id} (ref={row['ref_code']}, customer_id={customer_id}, job_id={job_id})", flush=True)

    if args.dry_run:
        print(f"\n[DRY RUN] {len(rows)} checklist rows inspected.")
        conn.close()
        return

    print(f"\nDone. {created} created, {skipped_done} already imported.")
    conn.close()


if __name__ == "__main__":
    main()
