# Burn Portal V4 — Architecture Audit (Phase 1 Discovery)

Read-only audit performed 2026-08-08 in preparation for an Accounting AI + Admin AI module
(bank-statement reconciliation, admin AI assistant). No application code, migrations, or
database rows were modified. Project root: `C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app`.

---

## 1. Framework & Stack

- **Live backend is raw PHP** (no framework/Composer/vendor dir) at `backend-php/`. Confirmed
  live by the deploy script: `scripts/_deploy_backend_full.py:6` sets
  `LOCAL_ROOT = r"...\v4-app\backend-php"`.
- **`backend/` is a dead Django attempt** — `backend/manage.py`, `backend/config/settings.py`,
  `backend/db.sqlite3`, `backend/venv/`, DRF `api/` app. Not referenced by any deploy script,
  not referenced by `backend-php/` or `frontend/`. Root `CLAUDE.md` in this directory still
  describes the stack as "Django 4.2 + React" — **that file is stale**; per user's own global
  memory note this was corrected 2026-08-02 to PHP+MySQL. Trust `backend-php/` as ground truth.
- **Single entry point / dispatcher**: `backend-php/index.php`. All requests are rewritten to
  it via `backend-php/.htaccess:14-16` (`mod_rewrite` → `index.php?/$1`). It parses
  `/api/v4/{resource}/{id}/{action}` (`index.php:27-37`) and dispatches on `$resource` via a
  single `switch` statement (`index.php:40-207`) — one `case` per resource, each requiring its
  controller file inline and calling `->handle(...)`.
- **DB connection**: `backend-php/config/database.php:5-24`. PDO/MySQL (`mysql:host=...`),
  hardcoded credentials for database `burncisn_Burn_Portal_V4_Central` on Afrihost shared
  hosting (`db_host = 'localhost'`). `PDO::ATTR_ERRMODE => EXCEPTION`,
  `PDO::ATTR_EMULATE_PREPARES => false`. Single global `$pdo` object passed into every
  controller constructor.
- No ORM. A thin generic `Database` helper class (`backend-php/utils/Database.php`) wraps
  common CRUD (`create`/`update`/`getById`/`delete`(soft)/`restore`/`hardDelete`/`search`/raw
  `query`) against one table per instance (`new Database($pdo, 'invoices')` etc). Controllers
  otherwise write raw SQL/PDO directly for anything more complex (joins, aggregates).
- There is no `models/` content despite the directory existing (empty) — "model" logic lives
  inside each controller.

## 2. Auth & Admin Permission System

- **Token format**: custom, not real JWT. `backend-php/config/auth.php:10-24` —
  `base64(json_payload) + '.' + HMAC-SHA256(json_payload, AUTH_SECRET_KEY)`. Payload contains
  `user_id, username, role, customer_id, issued_at, expires_at` (24h expiry,
  `config/auth.php:6`). `verifyToken()` (`config/auth.php:27-55`) checks signature via
  `hash_equals` then expiry. No true JWT/JWK, no refresh-token flow — client just re-logs-in.
- **`role` is a plain string column** on `users` (`administrator|manager|technician|viewer|client`,
  schema comment at `database_schema.sql:11`). There is no separate roles table for staff roles
  (client accounts are just `users` rows with `role='client'`).
- **Middleware** (`backend-php/middleware/auth.php`):
  - `requireAuth()` (line 26) — verifies a bearer token exists and is validly signed. Does
    **not** check role.
  - `requireStaffAuth()` (line 72) — calls `requireAuth()`, then 403s if `role === 'client'`;
    also resolves and attaches `$payload['permissions']` fresh from DB on every call (line 85)
    so a permission edit takes effect without re-login.
  - `requireClientAuth($pdo)` (line 94) — calls `requireAuth()` directly (not
    `requireStaffAuth()`), 403s unless `role === 'client'`, and computes a `customer_scope`
    array (own id + any branch customers whose `owner_customer_id` points at them).
  - There is an explicit code comment (lines 65-71) documenting the **exact historical bug**
    the user described: a leftover client token given full staff API access because a route
    used bare `requireAuth()`. **That bug pattern is NOT present today** — grepped every
    `requireAuth()` call site (`middleware/auth.php` internal use only) and confirmed
    `index.php` uses `requireStaffAuth()` for every non-`auth`/non-`portal` case in the
    dispatch switch (lines 52-185), and `requireClientAuth($pdo)` only for `portal` (line 194).
    No controller calls `requireAuth()` directly either. Worth a periodic re-check on this
    pattern as new routes are added, but nothing to fix right now.
- **Fine-grained permission layer**: `backend-php/middleware/permissions.php`. Second gate on
  top of staff/client. `getPermissionRegistry()` (line 17) is the single source of truth for:
  per-tab visibility (`tabs`, including `dashboard, jobs, checklists, quotes, invoices,
  customers, delivery_notes, fault_reports, price_lists, stock, payments, backups, settings,
  recently_deleted`), per-resource view/edit/delete/print/pdf scoped `all|own|none`
  (`resources`), customer PII visibility, messaging mode, email-sending toggle, and two named
  `admin` capabilities (`manage_staff_permissions`, `review_deleted_records`).
  `resolvePermissions($pdo, $role, $userId)` (line 88): `administrator` role is **hardcoded to
  full access and never touches the DB** (no-lockout guarantee) — this is the important detail
  for admin-gating the new AI tab: administrator can never be locked out by a bad permissions
  row. Other roles read `role_permissions` then a per-user `user_permissions` override, deep
  merged over the full-access template (fails open if no row exists yet). Route-level helpers:
  `requireTabAccess($payload, $tabKey)` and `requireAdminCapability($payload, $capabilityKey)`,
  both used directly in `index.php`'s switch (e.g. `users` and `permissions` resources require
  `manage_staff_permissions`, `index.php:171,179`).
  - **Note**: `role_permissions` and `user_permissions` tables are **not** in
    `database_schema.sql` — they were added later via `backend-php/_migrate_permissions.php`
    (see Section 6/7 on migration convention below). `database_schema.sql` is the original seed
    script only; the live schema has diverged from it via numbered `_migrate_*.php` one-off
    scripts run directly against production.
- **Frontend mirrors this**: `frontend/src/components/PermissionGate.tsx` gates rendering by
  `tab` or `resource+action`, explicitly commented as "UI convenience, not the security
  boundary" (line 17-18) — backend re-checks independently. `frontend/src/App.tsx` has a
  `TabGate` wrapper (lines 53-61) and a `FALLBACK_TAB_ORDER` array (lines 65-78) mapping tab key
  → route path → label, used for both routing gates and the landing-page picker.

## 3. Existing Invoice / Payment / Customer / Job Schema

Read from `backend-php/database_schema.sql` (436 lines, 20 `CREATE TABLE` statements) — this is
the **original seed script**; treat as approximately but not exactly current (see migration
files, Section 6). Key tables:

- **`invoices`** (`database_schema.sql:155-192`): `invoice_number` (unique), `job_id`,
  `quote_id`, `customer_id`, `invoice_date`, `due_date`, `line_items_json` (JSON),
  `subtotal_before_discount`, `discount_type/amount/reason`, `subtotal_after_discount`,
  **VAT fields present but currently disabled at the application layer**: `vat_enabled`
  (BOOLEAN), `vat_rate` (DECIMAL 5,4), `tax_amount`. `InvoicesController.php` hardcodes
  `$vatEnabled = false; $vatRate = 0;` on both create (line 176-177) and update (line 307-308)
  with the comment "business is not yet VAT registered... remove this override" once
  registered — so the schema is VAT-ready but the code path currently zeroes it every time,
  regardless of client input. `total_amount`, `amount_paid`, `amount_remaining`, and a free-text
  **`status` column, no DB-level ENUM** — observed values in code: `draft`, `sent`, `partial`,
  `paid`, `void` (no CHECK constraint; entirely convention-enforced in PHP).
  Also `legacy_source`/`legacy_id` (for V3 import provenance), `raw_json`, soft-delete
  `deleted_at`.
- **`payments`** (`database_schema.sql:231-245`): simple table — `invoice_id`, `amount`,
  `payment_method`, `payment_date`, `reference`, `notes`. **No bank/transaction linkage columns
  at all** — payments are entered manually by staff via `PaymentsController::create()`
  (`backend-php/controllers/PaymentsController.php:76-162`), there is no existing bank feed or
  reconciliation concept.
  - **Invoice-paid-status logic lives entirely in `PaymentsController::create()`**, not in the
    `invoices` table or a trigger. On each payment insert it: recomputes `amount_paid`/
    `amount_remaining` (lines 90-146); overpayment (beyond a `ROUNDING_TOLERANCE = 0.50`,
    line 7) is capped at the invoice total and the overage is banked as a `customer_credits`
    row plus added to `customers.credit_balance` (lines 110-134); a payment that closes the
    balance within the same 0.50 rounding tolerance sets `status = 'paid'`
    (lines 138-141), otherwise `status = 'partial'` (lines 142-145); it then does a raw
    UPDATE on `invoices` (lines 148-149) and bumps `customers.total_spent` (lines 152-153).
    **This whole block is the exact hook point a payment-matching/reconciliation engine would
    need to call into or replicate** — see Open Questions.
  - `InvoicesController::update()` (lines 278-328) **freezes financial fields once
    `amount_paid > 0`** (lines 284-295, `FINANCIAL_FIELDS` const at line 11-14) — a real
    accounting safeguard already in place. `delete()` (lines 604-615) refuses to delete an
    invoice with any payment recorded, directing staff to void instead.
- **`customers`** (`database_schema.sql:21-53`): `name`, `customer_type`, `account_number`,
  contact fields, `vat_number`, `company_registration_number`, `owner_customer_id`
  (self-referencing FK for branch/franchise structures), `credit_balance`, `total_spent`,
  `sla_monthly_fee`/`sla_rollover_months`, `legacy_source`/`legacy_id`, soft delete. Separate
  `customer_emails` table (multiple emails per customer) and `customer_credits` table
  (credit ledger, sourced from overpayments per above).
- **`jobs`** (`database_schema.sql:89-124`) and **`checklists`** (`database_schema.sql:247-269`)
  are the core repair-workflow tables; `quotes` (`database_schema.sql:194-227`) can convert to
  an invoice (`converted_to_invoice_id`). `repairs`, `fault_reports`, `delivery_notes` round out
  the job lifecycle documents.
- **No bank/transaction/accounting tables exist** — confirmed by full table list (`grep
  "^CREATE TABLE"` over the schema file returned exactly the 20 tables above; nothing named
  `bank_*`, `transaction*`, `reconcil*`, `ledger*`, `account*` besides `customer_credits` and
  `customers.account_number`). This is a genuinely greenfield area for the new module.
- `audit_log` table (`database_schema.sql:375-386`) already exists and is actively used
  (`backend-php/utils/AuditLogger.php`, invoked from every controller that mutates data) —
  worth reusing for the new module rather than inventing a parallel log.

## 4. Existing APIs (Controllers)

All in `backend-php/controllers/`, one class per resource, each wired into `index.php`'s
switch:

| Controller | Purpose |
|---|---|
| `AuthController` | login / logout / me (current user + resolved permissions) |
| `CustomersController` | customer CRUD; plain list is available to any staff (name picker), everything else needs `customers` tab |
| `CustomerStatementController` | generates a customer account statement (PDF/HTML) |
| `DevicesController` | devices attached to customers (make/model/serial) |
| `JobsController` | core repair job lifecycle |
| `RepairsController` | individual repair line items under a job |
| **`InvoicesController`** | invoice CRUD, void, PDF, email send/reminder/bulk-send, activity tracking — see Section 3 |
| **`PaymentsController`** | payment recording against an invoice — see Section 3 |
| `QuotesController` | quote CRUD, approve/decline, convert-to-invoice |
| `FaultReportsController` | fault/diagnosis report documents |
| `DeliveryNotesController` | delivery notes + linked jobs |
| `ChecklistsController` | intake/diagnostic checklists |
| `PriceListsController` | two endpoints in one class: price list CRUD (`handleLists`) and the decision-tree price estimator nodes (`handleNodes`) |
| `StockController` | stock/inventory items |
| `ReportsController` | dashboard/revenue/jobs summary reports, unread-messages badge, turnaround stats, recently-deleted review |
| `UsersController` | staff account management (admin-only, protects the `administrator` role itself from being minted/demoted by a lesser admin capability — comment at top of file) |
| `PermissionsController` | schema + role/user permission editing (Settings > Staff & Permissions), admin-only |
| `PortalController` | all client-portal-facing endpoints, scoped by `customer_scope` from `requireClientAuth()` |
| `PortalStaffController` | portal sub-accounts (branch staff PINs) |

Invoice/payment-relevant: `InvoicesController`, `PaymentsController`, and indirectly
`QuotesController` (quote→invoice conversion) and `CustomerStatementController`.

## 5. Existing "AI" or Automation Code

**Nothing found.** Grepped `backend-php/` (case-insensitive) for
`openai|anthropic|OPENAI_API_KEY|ANTHROPIC_API_KEY|gemini|GPT|claude|chatgpt|ai_provider|
AIProvider|assistant` — zero matches. Grepped `frontend/src` for
`openai|anthropic|gemini|assistant|chat` — the only hit was
`frontend/src/components/DocumentActions.tsx:260`, which is unrelated UI copy ("attach it in
the WhatsApp **chat** that opens"), not an AI feature. There is no existing AI provider
wrapper, no API key config, no partially-built assistant/chat UI anywhere in the live codebase.
This is a fully greenfield build.

## 6. File Structure Conventions (for adding the new module)

Observed pattern for adding a new resource, generalized from existing controllers:

1. **New controller**: `backend-php/controllers/{Name}Controller.php`, class `{Name}Controller`
   with constructor `__construct($pdo, $payload = null)` and a single dispatcher method
   `handle($action, $method, $id = null, ...)` that does its own if-chain routing by
   method+action (see `InvoicesController::handle()` lines 30-48 or `PaymentsController::handle()`
   lines 15-22 for the simplest examples). No base controller class/interface — it's
   convention only.
2. **Register in `index.php`**: add a new `case '{resource}':` in the big switch
   (`index.php:40-207`), following the existing shape:
   ```php
   case 'newthing':
       $payload = requireStaffAuth();
       requireTabAccess($payload, 'newthing');   // or requireAdminCapability(...) for admin-only
       require 'controllers/NewThingController.php';
       $controller = new NewThingController($pdo);
       $controller->handle($action, $method, $id);
       break;
   ```
3. **New DB tables**: no migration framework/tool exists. Convention is a one-off top-level
   script named `backend-php/_migrate_{description}.php` (e.g. `_migrate_permissions.php`,
   `_migrate_stock_items.php`, `_migrate_invoices_no_draft.php` — 13 such files currently sit
   in `backend-php/` root, prefixed `_` to visually separate them from the live app files) run
   once by hand against production, then left in place as a historical record (not re-run,
   not part of the deploy pipeline). `database_schema.sql` itself is **not** kept in sync with
   these — it documents the original seed only. Any new accounting tables should follow this
   same `_migrate_*.php` one-off-script pattern, and the audit report author recommends (for
   the actual build phase, not now) also updating `database_schema.sql` or a changelog so the
   schema doesn't keep drifting undocumented.
4. **Admin-only gating for a new tab**: add the tab key to `getPermissionRegistry()['tabs']`
   in `backend-php/middleware/permissions.php:19-34` (this alone makes it configurable per
   role/user in the existing Settings > Staff & Permissions UI with zero extra backend work),
   gate the route with `requireTabAccess($payload, 'new_tab_key')` in `index.php`, then on the
   frontend add it to `FALLBACK_TAB_ORDER` in `frontend/src/App.tsx:65-78` and wrap the page's
   route in the existing `TabGate` component. If it should be *stricter* than tab-visibility
   (e.g. true admin-only, not just "a role that was granted this tab"), use
   `requireAdminCapability($payload, 'new_capability_key')` instead/in addition — same registry
   file, `admin` section (`permissions.php:50-54`), following the existing
   `manage_staff_permissions`/`review_deleted_records` pattern used by `UsersController` and
   `PermissionsController`.
5. **Frontend**: new page component in `frontend/src/pages/`, imported and added as a
   `<Route>` in `frontend/src/App.tsx` (see the long import list at lines 2-42 and the
   `FALLBACK_TAB_ORDER` array), nav entry in `frontend/src/components/Layout.tsx` (not read in
   full during this audit — inspect before wiring nav).

## 7. V3 Dependency Check

**No live runtime dependency.** `backend-php/config/database.php` opens exactly one PDO
connection, to `burncisn_Burn_Portal_V4_Central` (V4's own MySQL DB) — no second DB connection,
no SQLite driver usage, anywhere in `backend-php/`.

What *does* reference "V3" is a set of **offline, one-time Python migration scripts** in
`scripts/import_v3_*.py` (`import_v3_checklists.py`, `import_v3_customers.py`,
`import_v3_delivery_notes.py`, `import_v3_invoices.py`, `import_v3_jobs.py`,
`import_v3_quotes.py`, `import_v3_staff.py`). Example, `scripts/import_v3_invoices.py:22`:
`V3_DB = r"C:\Users\Burn_Computers\OneDrive\ai\projects\Burn_Portal_v3\burn_portal_v3.sqlite3"`
— opened **read-only** via `sqlite3` (confirmed by the file's own docstring: "Read-only against
V3's SQLite file"), and it writes into V4 exclusively through V4's own public REST API
(`API_BASE = "https://www.burncomputers.co.za/api/v4"`) using a special `_import` bypass flag
that `InvoicesController::create()` (line 164-166) and the equivalent in `QuotesController`,
`CustomersController`, `JobsController` check for. These scripts are run manually, standalone,
outside of any request cycle, deploy step, or cron — `backend-php/` itself has zero code path
that opens or queries the V3 database. The only permanent trace left in V4's own schema is the
`legacy_source`/`legacy_id` columns (present on `customers`, `jobs`, `invoices`, `quotes`, etc.)
recording where an imported row originally came from — provenance metadata only, not a live
foreign dependency.

**Conclusion: safe.** The new Accounting AI module has no risk of touching V3 data as long as
it doesn't call these `scripts/import_v3_*.py` files itself.

---

## Open Questions / Risks for the Accounting AI Build

**(a) Adding new tables without disturbing existing invoice/payment logic**
- No migration framework exists — schema changes are one-off `_migrate_*.php` scripts run by
  hand against production (Section 6). This is workable but fragile: there's no rollback, no
  version tracking, and `database_schema.sql` is already stale relative to production (it's
  missing `role_permissions`, `user_permissions`, and likely other columns added via later
  `_migrate_*` scripts, e.g. `stock_items`, `price_list_bookings`, `manual_override`,
  `quote_draft_publish`, `shop_recommendation_repair_link`, `supplemental`, per the file names
  present in `backend-php/`). Before writing new bank/transaction/reconciliation tables, the
  actual current production schema should be pulled live (not just read from
  `database_schema.sql`) to avoid colliding with a column/table that already exists there but
  isn't in the seed file.
- New tables (bank statement lines, matched transactions, reconciliation runs, AI
  suggestions/audit) are pure additions — nothing in `invoices`/`payments` needs to change
  structurally for a matching engine to consume them read-only and write `payments` rows
  through the existing `PaymentsController` create path (see (c) below), which is the lower-risk
  integration option.

**(b) Wiring in a new admin-only AI tab safely**
- The tab/permission system (Section 2) is well-factored for this: adding one registry key
  (`middleware/permissions.php`) plus one `requireTabAccess`/`requireAdminCapability` call in
  `index.php` is the full backend gating story, and it's automatically exposed in the existing
  Settings > Staff & Permissions UI with no extra frontend work for the permission-editing side.
  Genuine admin-only (not just "a role that happens to have the tab") should use
  `requireAdminCapability()`, not `requireTabAccess()`, given `administrator`'s special
  never-touches-DB hardcoded-full-access status (`resolvePermissions()`,
  `middleware/permissions.php:88-90`) — this guarantees the AI tab can never be locked out via a
  bad permissions save, same guarantee every other admin-only feature already has.
- The known historical bug (bare `requireAuth()` used where `requireStaffAuth()` was needed)
  is **not currently present** anywhere in the codebase (verified by grep, Section 2), but the
  new module's route(s) must follow the same `requireStaffAuth()` → `requireTabAccess()`/
  `requireAdminCapability()` sequence used everywhere else, not reinvent it.
- If the AI module needs an LLM provider API key, there is no existing convention for secret
  storage beyond hardcoding directly into a `config/*.php` file (see `config/database.php` and
  `config/auth.php`, both hardcoded, committed-looking constants) — worth deciding deliberately
  whether the new key follows that same low-security-but-consistent pattern or introduces
  something better (env var, gitignored config), since this is a public-facing shared-hosting
  deployment with no visible env-var mechanism currently in use.

**(c) Existing invoice-paid-status logic a payment-matching engine would need to hook into**
- The authoritative status transition logic is **entirely inside**
  `PaymentsController::create()` (`backend-php/controllers/PaymentsController.php:76-162`), not
  a model method or a DB trigger — there is no reusable "apply a payment to an invoice" function
  to call; the logic (overpayment → customer credit, rounding-tolerance-aware paid/partial
  status, `customers.total_spent` bump, audit log) is inlined in that one method. A
  reconciliation engine has two realistic integration choices: (1) call the existing
  `POST /payments` API endpoint per matched transaction (cleanest — reuses all existing
  business rules, gets audit logging for free, no duplicate logic to maintain), or
  (2) refactor that logic out into a shared function first so both the manual-entry UI and the
  new auto-matcher call the same code path — recommended if the matcher needs to do anything
  the API doesn't already support (e.g. batch-apply, dry-run/preview before committing, partial
  auto-match with manual confirm). Option (2) is the safer long-term choice given "confirm
  before applying" is almost certainly a requirement for an AI-driven matcher, but it's a real
  refactor of production financial code, not just an addition — flag for explicit
  design/sign-off before touching `PaymentsController.php`.
- `ROUNDING_TOLERANCE = 0.50` (`PaymentsController.php:7`) is a business rule baked into the
  matching itself (a payment within 50c of the remaining balance is treated as "paid in full").
  Any new matching engine must replicate or reuse this exact tolerance, or reconciliation will
  disagree with the manual-entry UI about whether an invoice is settled.
- `InvoicesController`'s financial-field freeze once `amount_paid > 0`
  (`InvoicesController.php:284-295`) will reject any attempt by the new module to edit
  `line_items_json`/discount/VAT fields on an invoice that already has a matched payment against
  it — by design, and the new module should respect this rather than work around it.
- Status is a free-text VARCHAR column with values enforced only by convention in PHP
  (`draft|sent|partial|paid|void`, no DB CHECK/ENUM) — a bank-reconciliation feature that reads
  invoice status should treat this defensively (unrecognized/future status values shouldn't
  crash the matcher).
