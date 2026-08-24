<?php
require_once __DIR__ . '/InvoicesController.php';
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';
require_once __DIR__ . '/../utils/TaskAutomation.php';

class QuotesController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $payload;

    // Re-quote workflow: JobsController reopens the client's already-approved quote back to
    // draft when a job is marked 're_quote_pending', so staff can add the newly-found fault via
    // the normal Identified Repairs flow (syncFromRepairs() still only updates line items on
    // DRAFT or PENDING_APPROVAL quotes -- see below; a re-quote is deliberately reopened to
    // DRAFT specifically, unlike a brand new quote which now publishes immediately, since the
    // client already agreed to something once and staff should get a real look before it goes
    // out again). That leaves a manual "untick Draft Quote and save" step to actually show it to
    // the client, which is easy to forget (real incident 2026-08-11: a job sat re_quote_pending
    // with the client portal showing the status badge but no quote to act on, because staff added
    // the repair option but never published it). Rather than publish instantly on the status flip
    // (which would freeze syncFromRepairs before staff finish adding the fault, silently dropping
    // their edit), this lazily auto-publishes any such draft that's gone untouched for 15+ minutes
    // -- same review window already used for normal quotes' Draft toggle, and safe to re-run
    // since it only ever moves rows out of the window, never back in. Called from the portal read
    // paths (same lazy-sweep pattern as BookingConverter::convertDue()) so no separate cron is
    // needed.
    public static function autoPublishOverdueRequotes($pdo) {
        $pdo->exec("
            UPDATE quotes q
            JOIN jobs j ON j.id = q.job_id
            SET q.is_draft = 0, q.status = 'sent', q.publish_at = NOW()
            WHERE j.status = 're_quote_pending'
              AND q.status = 'draft'
              AND q.is_draft = 1
              AND q.updated_at <= (NOW() - INTERVAL 15 MINUTE)
              AND q.deleted_at IS NULL
              AND j.deleted_at IS NULL
        ");
    }

    // $payload optional (default null) so existing call sites that only ever passed $pdo
    // (e.g. QuotesController instantiated internally by other controllers for
    // quote-to-invoice conversion) keep working unchanged.
    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->payload = $payload;
        $this->db = new Database($pdo, 'quotes');
        // Confirmed 2026-08-10: index.php already computes $payload (token-derived, reliable)
        // but was never passing it in here, leaving this on the known-unreliable
        // $_SESSION fallback. Now prefers the real payload when available.
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    // Best available human-readable identifier for "who did this". The shared 'admin'
    // account's users.full_name is just a generic placeholder ("Administrator"), not a real
    // person's name, so the administrator role always shows the fixed "Burn Admin" label
    // instead -- confirmed with the user 2026-08-10. Other staff roles (manager/technician/
    // viewer) show their actual full_name, since those accounts belong to one real person.
    private function currentStaffName() {
        if (($this->payload['role'] ?? '') === 'administrator') {
            return 'Burn Admin';
        }
        $userId = $this->payload['user_id'] ?? null;
        $name = $this->payload['username'] ?? 'Staff';
        if ($userId) {
            $stmt = $this->pdo->prepare('SELECT full_name FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $fullName = $stmt->fetchColumn();
            if ($fullName) $name = $fullName;
        }
        return "$name (staff)";
    }

    public function handle($action, $method, $id = null) {
        // Route custom actions
        if ($method === 'POST' && $id && $action === 'convert_to_invoice') {
            $this->convertToInvoice($id);
        } else if ($method === 'POST' && $id && $action === 'approve') {
            $this->approveQuote($id);
        } else if ($method === 'POST' && $id && $action === 'decline') {
            $this->declineQuote($id);
        } else if ($method === 'POST' && $id && $action === 'send') {
            $this->sendEmail($id);
        } else if ($method === 'GET' && $id && $action === 'pdf') {
            $this->downloadPdf($id);
        } else if ($method === 'GET' && $id && $action === 'history') {
            $this->history($id);
        } else if ($method === 'GET' && !$id) {
            $this->list();
        } else if ($method === 'GET' && $id) {
            $this->get($id);
        } else if ($method === 'POST' && !$id) {
            $this->create();
        } else if ($method === 'PUT' && $id) {
            $this->update($id);
        } else if ($method === 'DELETE' && $id) {
            $this->delete($id);
        } else {
            http_response_code(404);
            echo Response::error('Not found', 404);
        }
    }

    // Used by list() -- the staff operational table always shows the real branch name/phone,
    // never the owner substitution (staff need to know which branch this quote is actually for).
    private function joinedSelect() {
        return "SELECT q.*, c.name as customer_name, c.phone as customer_phone,
                        d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number,
                        j.stock_code,
                        j.customer_complaint as job_customer_complaint, j.shop_recommendation as job_shop_recommendation
                 FROM quotes q
                 LEFT JOIN customers c ON q.customer_id = c.id
                 LEFT JOIN jobs j ON q.job_id = j.id
                 LEFT JOIN devices d ON j.device_id = d.id";
    }

    // Used by get() and the quote PDF -- these represent the document/detail view itself,
    // so they honor the owner/branch info toggle.
    private function joinedSelectForDocument() {
        return "SELECT q.*,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN CONCAT(owner.name, ' (Branch: ', c.name, ')') ELSE c.name END as customer_name,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.phone ELSE c.phone END as customer_phone,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.billing_address ELSE c.billing_address END as customer_billing_address,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.city ELSE c.city END as customer_city,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.postal_code ELSE c.postal_code END as customer_postal_code,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.country ELSE c.country END as customer_country,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.vat_number ELSE c.vat_number END as customer_vat_number,
                        CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.company_registration_number ELSE c.company_registration_number END as customer_company_registration_number,
                        c.name as branch_customer_name,
                        c.owner_customer_id as customer_owner_customer_id,
                        c.use_owner_info_on_documents as customer_use_owner_info_on_documents,
                        owner.name as owner_name,
                        d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number,
                        j.stock_code,
                        j.customer_complaint as job_customer_complaint, j.shop_recommendation as job_shop_recommendation,
                        j.result as job_result, j.negligence as job_negligence
                 FROM quotes q
                 LEFT JOIN customers c ON q.customer_id = c.id
                 LEFT JOIN customers owner ON c.owner_customer_id = owner.id
                 LEFT JOIN jobs j ON q.job_id = j.id
                 LEFT JOIN devices d ON j.device_id = d.id";
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;
        $showAll = ($_GET['show_all'] ?? '') === '1';
        $jobId = $_GET['job_id'] ?? null;

        $params = [];
        $customerId = $_GET['customer_id'] ?? null;
        if ($jobId) {
            // Job-scoped lookup (e.g. Job Details page checking for its linked quote) --
            // always show every status for that one job, ignoring the show_all/1-month window
            // which only makes sense for the general quotes list.
            $where = "q.deleted_at IS NULL AND q.job_id = :job_id";
            $params[':job_id'] = $jobId;
        } elseif ($customerId) {
            // Explicit single-customer scope (e.g. CustomerDetailPage) -- always show that
            // customer's own quotes regardless of status/age or the is_test flag below.
            $where = "q.deleted_at IS NULL AND q.customer_id = :customer_id";
            $params[':customer_id'] = (int)$customerId;
        } else {
            // General cross-customer list -- keep the demo/mock "Test Customer" account's
            // quotes out of real staff-facing listings/dashboards.
            $where = "q.deleted_at IS NULL AND (c.is_test IS NULL OR c.is_test = 0)";
            if (!$showAll) {
                $where .= " AND q.status != 'converted' AND q.created_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)";
            }
        }

        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            // line_items_json is a raw JSON text match, same reasoning as InvoicesController::
            // list() -- legacy "desc" vs native "description" keys both just fall out of a plain
            // LIKE on the whole blob.
            $clause = "(q.quote_number LIKE :qqn OR c.name LIKE :qcn OR c.phone LIKE :qcp OR j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds OR q.line_items_json LIKE :qli";
            $params[':qqn'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term; $params[':qli'] = $term;
            $statusKeys = StatusLabels::matchingKeys(StatusLabels::QUOTE, $search);
            foreach ($statusKeys as $i => $key) {
                $clause .= " OR q.status = :st$i";
                $params[":st$i"] = $key;
            }
            $where .= " AND $clause)";
        }

        $stmt = $this->pdo->prepare(
            $this->joinedSelect() . " WHERE $where ORDER BY q.created_at DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindParam(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) as count FROM quotes q
             LEFT JOIN customers c ON q.customer_id = c.id
             LEFT JOIN jobs j ON q.job_id = j.id
             LEFT JOIN devices d ON j.device_id = d.id
             WHERE $where"
        );
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['count'];

        $items = PermissionFilter::redactInternalNotes($stmt->fetchAll(PDO::FETCH_ASSOC), $this->payload['permissions'] ?? []);
        echo Response::paginated($items, $total, $page, $perPage);
    }

    private function get($id) {
        $stmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE q.id = :id AND q.deleted_at IS NULL");
        $stmt->execute([':id' => $id]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }
        $quote = PermissionFilter::redactInternalNotes($quote, $this->payload['permissions'] ?? []);
        echo Response::success($quote);
    }

    // Staff-side PDF preview/download/share -- mirrors PortalController::quotePdf(), just
    // reachable directly by staff instead of only ever going out as an email attachment.
    private function downloadPdf($id) {
        $stmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE q.id = :id AND q.deleted_at IS NULL");
        $stmt->execute([':id' => $id]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) { http_response_code(404); echo Response::error('Quote not found', 404); return; }

        $lineItems = json_decode($quote['line_items_json'], true);
        $pdfBytes = DocumentRenderer::pdf($quote, $lineItems, 'quote');
        $filename = DocumentRenderer::pdfFilename($quote, 'quote');

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);

        // Historical-data import path (scripts/import_v3_quotes.py): replays a V3 quote
        // verbatim instead of computing a fresh one, since the normal path below always
        // hardcodes 'draft' status and recomputes totals from line items -- neither is
        // appropriate when the point is to preserve exactly what V3 recorded.
        if (!empty($data['_import'])) {
            return $this->createImported($data);
        }

        // Auto-generate quote number
        $quoteNumber = $this->generateQuoteNumber();

        // Calculate totals
        $lineItems = $data['line_items_json'] ?? [];
        // VAT disabled — business is not yet VAT registered. Ignore any client-supplied
        // vat_enabled/vat_rate until registration completes, then remove this override.
        $vatEnabled = false;
        $vatRate = 0;

        // A quote spanning 2+ option bundles (see LineItemsEditor/EditQuotePage's "+ Add
        // Another Option") has no single total until the client picks one -- same rule as
        // update()'s multi-option branch and syncFromRepairs()/resolveSelectedOption().
        $optionNumbers = array_unique(array_map(function ($item) { return (int)($item['option_number'] ?? 1); }, (array)$lineItems));
        if (count($optionNumbers) > 1) {
            $subtotal = null;
            $discountAmount = $data['discount_amount'] ?? 0; // quote-level setting staff can still set up front
            $subtotalAfter = null;
            $taxAmount = null;
            $total = null;
        } else {
            $subtotal = $this->calculateLineItemsTotal($lineItems);
            $discountAmount = $this->calculateDiscount($subtotal, $data['discount_type'] ?? null, $data['discount_amount'] ?? 0);
            $subtotalAfter = $subtotal - $discountAmount;
            $taxAmount = $subtotalAfter * $vatRate;
            $total = $subtotalAfter + $taxAmount;
        }

        $userRole = $this->currentUser['role'] ?? 'technician';
        $isDraft = array_key_exists('is_draft', $data)
            ? ($data['is_draft'] ? 1 : 0)
            : ($userRole === 'technician' ? 1 : 0);

        $status = $data['status'] ?? ($isDraft ? 'draft' : 'pending_approval');
        if ($isDraft) {
            $status = 'draft';
            $publishAt = null;
        } else {
            if ($status === 'draft') $status = 'pending_approval';
            $publishAt = date('Y-m-d H:i:s', time() + 15 * 60);
        }

        $quoteId = $this->db->create([
            'quote_number' => $quoteNumber,
            'customer_id' => $data['customer_id'],
            'job_id' => $data['job_id'] ?? null,
            'description' => $data['description'] ?? null,
            'subject' => $data['subject'] ?? null,
            'internal_notes' => $data['internal_notes'] ?? null,
            'line_items_json' => json_encode($lineItems),
            'subtotal_before_discount' => $subtotal,
            'discount_type' => $data['discount_type'] ?? null,
            'discount_amount' => $discountAmount,
            'discount_reason' => $data['discount_reason'] ?? null,
            'subtotal_after_discount' => $subtotalAfter,
            'vat_enabled' => $vatEnabled ? 1 : 0,
            'vat_rate' => $vatRate,
            'tax_amount' => $taxAmount,
            'total_amount' => $total,
            'validity_days' => $data['validity_days'] ?? 30,
            'status' => $status,
            'is_draft' => $isDraft,
            'publish_at' => $publishAt,
        ]);

        $quote = $this->db->getById($quoteId);
        $this->audit->logCreate('Quote', $quoteId, $quote);

        // Sync linked job status to pending_approval when a real (non-draft) quote is created
        if (!$isDraft && !empty($data['job_id'])) {
            $this->syncJobStatus((int)$data['job_id'], 'pending_approval');
        }

        // Check NETR if job is linked -- skipped for a multi-option quote, which has no total
        // yet to compare against the device's as-is value.
        if ($quote['job_id'] && $total !== null) {
            $this->checkNETR($quote['job_id'], $total);
        }

        http_response_code(201);
        echo Response::success($quote, 'Quote created', 201);
    }

    private function createImported($data) {
        $lineItems = $data['line_items_json'] ?? [];

        $fields = [
            'quote_number' => $data['quote_number'],
            'customer_id' => $data['customer_id'],
            'job_id' => $data['job_id'] ?? null,
            'description' => $data['description'] ?? null,
            'line_items_json' => json_encode($lineItems),
            'subtotal_before_discount' => $data['subtotal_before_discount'] ?? 0,
            'discount_type' => $data['discount_type'] ?? null,
            'discount_amount' => $data['discount_amount'] ?? 0,
            'discount_reason' => $data['discount_reason'] ?? null,
            'subtotal_after_discount' => $data['subtotal_after_discount'] ?? 0,
            'vat_enabled' => 0,
            'vat_rate' => 0,
            'tax_amount' => 0,
            'total_amount' => $data['total_amount'] ?? 0,
            'validity_days' => $data['validity_days'] ?? 30,
            'status' => $data['status'] ?? 'draft',
            'is_draft' => ($data['status'] ?? 'draft') === 'draft' ? 1 : 0,
            'publish_at' => ($data['status'] ?? 'draft') === 'draft' ? null : date('Y-m-d H:i:s'),
            'declined_reason' => $data['declined_reason'] ?? null,
        ];
        foreach (['legacy_source', 'legacy_id', 'raw_json', 'created_at', 'updated_at'] as $f) {
            if (array_key_exists($f, $data)) $fields[$f] = $data[$f];
        }
        if (array_key_exists('raw_json', $fields) && $fields['raw_json'] !== null && !is_string($fields['raw_json'])) {
            $fields['raw_json'] = json_encode($fields['raw_json']);
        }

        $quoteId = $this->db->create($fields);
        $quote = $this->db->getById($quoteId);
        $this->audit->logCreate('Quote', $quoteId, $quote);

        http_response_code(201);
        echo Response::success($quote, 'Quote imported', 201);
    }

    private function update($id) {
        $quote = $this->db->getById($id);
        if (!$quote || $quote['deleted_at']) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);

        $updates = array_filter($data, function($v) { return $v !== null; });

        if (array_key_exists('is_draft', $data)) {
            $isDraft = $data['is_draft'] ? 1 : 0;
            $updates['is_draft'] = $isDraft;
            if ($isDraft) {
                $updates['status'] = 'draft';
                $updates['publish_at'] = null;
            } else {
                if ($quote['is_draft'] || $quote['status'] === 'draft' || empty($quote['publish_at'])) {
                    $updates['status'] = 'pending_approval';
                    $updates['publish_at'] = date('Y-m-d H:i:s', time() + 15 * 60);
                }
            }
        } else if (isset($updates['status'])) {
            if ($updates['status'] === 'draft') {
                $updates['is_draft'] = 1;
                $updates['publish_at'] = null;
            } else {
                $updates['is_draft'] = 0;
                if (empty($quote['publish_at']) || $quote['is_draft'] || $quote['status'] === 'draft') {
                    $updates['publish_at'] = date('Y-m-d H:i:s', time() + 15 * 60);
                }
            }
        }

        // Recalculate totals if line items or discount changed
        if (isset($updates['line_items_json']) || isset($updates['discount_type']) || isset($updates['discount_amount'])) {
            $lineItems = $updates['line_items_json'] ?? $quote['line_items_json'];
            if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);

            if (isset($updates['line_items_json'])) $updates['line_items_json'] = json_encode($lineItems);

            // A quote spanning 2+ repair-option bundles has no single total until the client
            // picks one -- but discount_type/discount_amount are quote-level settings staff can
            // still set up front (e.g. "10% off"), which resolveSelectedOption() then applies to
            // whichever bundle actually gets chosen. Only the option-dependent figures
            // (subtotal/tax/total) stay null pre-choice -- matches QuotesController::
            // syncFromRepairs() and resolveSelectedOption().
            $optionNumbers = array_unique(array_map(function ($item) { return (int)($item['option_number'] ?? 1); }, (array)$lineItems));
            if (count($optionNumbers) > 1) {
                $updates['subtotal_before_discount'] = null;
                $updates['subtotal_after_discount'] = null;
                $updates['tax_amount'] = null;
                $updates['total_amount'] = null;
                $updates['selected_option_number'] = null;
            } else {
                $subtotal = $this->calculateLineItemsTotal($lineItems);
                $discountAmount = $this->calculateDiscount($subtotal, $updates['discount_type'] ?? $quote['discount_type'], $updates['discount_amount'] ?? $quote['discount_amount']);
                $subtotalAfter = $subtotal - $discountAmount;
                $vatRate = $quote['vat_rate'] ?? 0;
                $taxAmount = $subtotalAfter * $vatRate;
                $total = $subtotalAfter + $taxAmount;

                $updates['subtotal_before_discount'] = $subtotal;
                $updates['discount_amount'] = $discountAmount;
                $updates['subtotal_after_discount'] = $subtotalAfter;
                $updates['tax_amount'] = $taxAmount;
                $updates['total_amount'] = $total;
            }
        }

        $this->audit->logUpdate('Quote', $id, $quote, $updates);
        $this->db->update($id, $updates);

        // Sync linked job status based on new quote status
        if (isset($updates['status']) && !empty($quote['job_id'])) {
            $newStatus = $updates['status'];
            if ($newStatus === 'pending_approval') {
                $this->syncJobStatus((int)$quote['job_id'], 'pending_approval');
            } elseif ($newStatus === 'waiting_for_parts') {
                $this->syncJobStatus((int)$quote['job_id'], 'waiting_for_parts');
            }
        }

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Quote updated');
    }

    private function delete($id) {
        $quote = $this->db->getById($id);
        if (!$quote || $quote['deleted_at']) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }
        if ($quote['status'] === 'converted') {
            http_response_code(409);
            echo Response::error('Cannot delete a quote that has already been converted to an invoice', 409);
            return;
        }
        $this->audit->logDelete('Quote', $id, $quote);
        $this->db->delete($id);
        echo Response::success(null, 'Quote deleted');
    }

    private function convertToInvoice($quoteId) {
        $quote = $this->db->getById($quoteId);
        if (!$quote || $quote['deleted_at']) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }

        if ($quote['status'] !== 'approved') {
            http_response_code(409);
            echo Response::error('Only approved quotes can be converted to invoices', 409);
            return;
        }

        // If the job has a pending (not yet billed) checklist-fee request, fold the flat R100
        // fee into the converted invoice too -- same rule as InvoicesController's own create()
        // path (this method bypasses that one with its own raw INSERT, so it needs the same
        // check applied here rather than shared automatically).
        $lineItems = json_decode($quote['line_items_json'], true) ?? [];
        $subtotalBefore = $quote['subtotal_before_discount'];
        $subtotalAfter = $quote['subtotal_after_discount'];
        $total = $quote['total_amount'];
        $checklistFeePending = false;
        if ($quote['job_id']) {
            $jobStmt = $this->pdo->prepare("SELECT checklist_fee_status FROM jobs WHERE id = ?");
            $jobStmt->execute([$quote['job_id']]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            $checklistFeePending = $job && $job['checklist_fee_status'] === 'requested';
        }
        if ($checklistFeePending) {
            $lineItems[] = ['desc' => 'Diagnostic Checklist Fee', 'qty' => 1, 'rate' => 100, 'amount' => 100];
            $subtotalBefore += 100;
            $subtotalAfter += 100;
            $total += 100;
        }

        // Create invoice from quote
        $stmt = $this->pdo->prepare("
            INSERT INTO invoices (
                invoice_number, quote_id, job_id, customer_id, invoice_date, due_date,
                line_items_json, subtotal_before_discount, discount_type, discount_amount,
                discount_reason, subtotal_after_discount, vat_enabled, vat_rate, tax_amount, total_amount,
                amount_paid, amount_remaining, status, subject
            ) VALUES (
                :invoice_number, :quote_id, :job_id, :customer_id, CURDATE(), CURDATE(),
                :line_items_json, :subtotal_before_discount, :discount_type, :discount_amount,
                :discount_reason, :subtotal_after_discount, :vat_enabled, :vat_rate, :tax_amount, :total_amount,
                0, :amount_remaining, 'sent', :subject
            )
        ");

        $invoiceNumber = $this->generateInvoiceNumber();

        $stmt->execute([
            ':invoice_number' => $invoiceNumber,
            ':quote_id' => $quoteId,
            ':job_id' => $quote['job_id'],
            ':customer_id' => $quote['customer_id'],
            ':subject' => $quote['subject'] ?? null,
            ':line_items_json' => json_encode($lineItems),
            ':subtotal_before_discount' => $subtotalBefore,
            ':discount_type' => $quote['discount_type'],
            ':discount_amount' => $quote['discount_amount'],
            ':discount_reason' => $quote['discount_reason'],
            ':subtotal_after_discount' => $subtotalAfter,
            ':vat_enabled' => $quote['vat_enabled'],
            ':vat_rate' => $quote['vat_rate'],
            ':tax_amount' => $quote['tax_amount'],
            ':total_amount' => $total,
            ':amount_remaining' => $total,
        ]);

        $invoiceId = $this->pdo->lastInsertId();

        if ($checklistFeePending) {
            $this->pdo->prepare("UPDATE jobs SET checklist_fee_status = 'billed' WHERE id = ?")->execute([$quote['job_id']]);
        }
        TaskAutomation::markJobInvoiced($this->pdo, $quote['job_id'], $this->audit);

        // Mark quote as converted. is_draft forced to 0 here too (not just relied on from
        // an earlier transition) -- a stale is_draft=1 surviving into 'converted' would make
        // the next Edit Quote save silently revert status back to 'draft' (see update()'s
        // is_draft branch above), which happened for at least one already-converted quote.
        $this->db->update($quoteId, ['status' => 'converted', 'converted_to_invoice_id' => $invoiceId, 'is_draft' => 0]);
        $this->audit->logStatusChange('Quote', $quoteId, 'approved', 'converted');

        $invoice = (new InvoicesController($this->pdo))->getInvoiceById($invoiceId);
        echo Response::success($invoice, 'Quote converted to invoice', 201);
    }

    // Read-only activity feed for a quote -- every audit_log row against it (status changes,
    // failed portal-PIN attempts, etc.), newest first. Unlike
    // CustomersController::history()/restore(), this has no restore action -- a quote's past
    // states aren't meaningfully "revertible" the way a customer's contact fields are.
    private function history($id) {
        $stmt = $this->pdo->prepare("
            SELECT al.id, al.action, al.old_values, al.new_values, al.description, al.timestamp,
                   u.full_name as changed_by_name
            FROM audit_log al
            LEFT JOIN users u ON u.id = al.user_id
            WHERE al.entity_type = 'Quote' AND al.entity_id = ?
            ORDER BY al.timestamp DESC LIMIT 50
        ");
        $stmt->execute([$id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['old_values'] = $row['old_values'] ? json_decode($row['old_values'], true) : null;
            $row['new_values'] = $row['new_values'] ? json_decode($row['new_values'], true) : null;
        }
        unset($row);
        echo Response::success($rows);
    }

    private function approveQuote($id) {
        $quote = $this->db->getById($id);
        if (!$quote || $quote['deleted_at']) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }

        // Multi-option quote (2+ repair bundles) has no total until one is picked -- staff
        // approving on the customer's behalf (e.g. a phone approval) must say which.
        if ($quote['total_amount'] === null) {
            $data = json_decode(file_get_contents('php://input'), true) ?? [];
            if (empty($data['selected_option_number'])) {
                echo Response::error('This quote has multiple options -- select which one was approved', 400);
                return;
            }
            $error = $this->resolveSelectedOption($id, $data['selected_option_number']);
            if ($error) { echo Response::error($error, 400); return; }
            $quote = $this->db->getById($id);
        }

        $staffName = $this->currentStaffName();
        // is_draft forced to 0 here (same reasoning as the convert-to-invoice update below) --
        // an approval must not leave a stale is_draft=1 behind for a later Edit Quote save to
        // silently bounce the status back to 'draft'.
        $this->db->update($id, ['status' => 'approved', 'decided_at' => date('Y-m-d H:i:s'), 'decided_by' => $staffName, 'is_draft' => 0]);
        $this->audit->logStatusChange('Quote', $id, $quote['status'], 'approved');

        // Goes straight to 'in-progress', not the older intermediate 'approved_admin' --
        // user's call 2026-08-10: once a quote is approved, repair effectively starts the
        // next day regardless, so the day counter (job_status_history.changed_at for this
        // transition) should start counting immediately rather than waiting on a separate
        // manual "start repair" step.
        if (!empty($quote['job_id'])) {
            $this->syncJobStatus((int)$quote['job_id'], 'in-progress');
            TaskAutomation::ensureJobApprovedTask($this->pdo, (int)$quote['job_id']);
        }

        $this->notifyDecisionByEmail($id, 'approved', $staffName);

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Quote approved');
    }

    private function declineQuote($id) {
        $data = json_decode(file_get_contents('php://input'), true);
        $quote = $this->db->getById($id);
        if (!$quote || $quote['deleted_at']) {
            http_response_code(404);
            echo Response::error('Quote not found', 404);
            return;
        }

        $staffName = $this->currentStaffName();
        $this->db->update($id, [
            'status' => 'declined', 'declined_reason' => $data['reason'] ?? null,
            'decided_at' => date('Y-m-d H:i:s'), 'decided_by' => $staffName,
        ]);
        $this->audit->logStatusChange('Quote', $id, $quote['status'], 'declined', $data['reason'] ?? '');

        // A decline needs to move the job off "please re-approve" too -- otherwise the client
        // portal's re-approval popup (which fires on that exact status) would never stop
        // appearing even though they already said no. That's a narrower case than a full
        // decline (client saying no to one newly-found extra item on an already-approved,
        // in-progress job), so it goes back to 'diagnosis'. Any other decline -- staff
        // recording that the client said no to the job itself, e.g. over the phone -- moves
        // the job to "Cancelled -- Please Return" (2026-08-13), same as a portal decline.
        if (!empty($quote['job_id'])) {
            $jobStmt = $this->pdo->prepare("SELECT status FROM jobs WHERE id = ? AND deleted_at IS NULL");
            $jobStmt->execute([$quote['job_id']]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if ($job && $job['status'] === 're_quote_pending') {
                $this->syncJobStatus((int)$quote['job_id'], 'diagnosis');
            } elseif ($job) {
                $this->syncJobStatus((int)$quote['job_id'], 'cancelled_please_return');
                TaskAutomation::completeJobTasks($this->pdo, (int)$quote['job_id']);
            }
        }

        $this->notifyDecisionByEmail($id, 'declined', $staffName, $data['reason'] ?? null);

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Quote declined');
    }

    private function notifyDecisionByEmail($quoteId, $decision, $performerName, $reason = null) {
        try {
            $stmt = $this->pdo->prepare("
                SELECT q.*, c.name as customer_name, c.phone as customer_phone,
                       j.job_number, j.stock_code, j.customer_complaint, j.shop_recommendation,
                       d.type as device_type, d.brand as device_brand, d.model as device_model
                FROM quotes q
                LEFT JOIN customers c ON q.customer_id = c.id
                LEFT JOIN jobs j ON q.job_id = j.id
                LEFT JOIN devices d ON j.device_id = d.id
                WHERE q.id = ?
            ");
            $stmt->execute([$quoteId]);
            $info = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$info) return;

            $decisionUpper = strtoupper($decision);
            // Stock code, not job number, is the primary identifier Cash Crusaders (and
            // other pawn-shop customers) actually use to look a device up -- shown large
            // above the table, per the user's explicit call 2026-08-10, so it's the first
            // thing visible when scanning the inbox/email.
            $stockCode = $info['stock_code'] ?: '—';
            $subject = "[$decisionUpper] Stock {$stockCode} - Quote {$info['quote_number']} - {$info['customer_name']}";
            // total_amount is NULL on a multi-option quote (no option chosen yet -- see
            // "Awaiting Option Choice" in the staff/portal UI); casting NULL to float used to
            // silently render "R 0.00" here, which reads as a real R0 quote rather than "no
            // single total exists". Show the per-option breakdown from line_items_json instead
            // so staff can see exactly what was offered without opening the quote itself.
            $totalFmt = $info['total_amount'] === null ? null : 'R ' . number_format((float)$info['total_amount'], 2);
            $statusColor = $decision === 'approved' ? '#16a34a' : '#dc2626';

            $lineItems = [];
            if (!empty($info['line_items_json'])) {
                $decoded = json_decode($info['line_items_json'], true);
                if (is_array($decoded)) $lineItems = $decoded;
            }
            $optionGroups = [];
            foreach ($lineItems as $item) {
                $optNum = (int)($item['option_number'] ?? 1);
                $optionGroups[$optNum][] = $item;
            }
            ksort($optionGroups);
            $multiOption = count($optionGroups) > 1;
            $optionsHtmlRows = '';
            $optionsTextRows = '';
            foreach ($optionGroups as $optNum => $items) {
                $optSubtotal = 0;
                $itemLines = '';
                $itemTextLines = '';
                foreach ($items as $item) {
                    $desc = htmlspecialchars($item['description'] ?? $item['desc'] ?? '');
                    $qty = (float)($item['qty'] ?? $item['quantity'] ?? 1);
                    $rate = (float)($item['rate'] ?? 0);
                    $amount = $qty * $rate;
                    $optSubtotal += $amount;
                    $itemLines .= "<div style='display:flex;justify-content:space-between;padding:2px 0;'><span>{$desc}" . ($qty != 1 ? " x{$qty}" : '') . "</span><span>R " . number_format($amount, 2) . "</span></div>";
                    $itemTextLines .= "    - {$item['description']}" . ($qty != 1 ? " x{$qty}" : '') . ": R " . number_format($amount, 2) . "\n";
                }
                $optLabel = $multiOption ? "Option {$optNum}" : "Repair Offered";
                $optionsHtmlRows .= "<div style='margin-top:10px;padding:10px;background:#f9fafb;border-radius:6px;'><div style='font-weight:bold;margin-bottom:4px;'>{$optLabel} — R " . number_format($optSubtotal, 2) . "</div>{$itemLines}</div>";
                $optionsTextRows .= "{$optLabel} (R " . number_format($optSubtotal, 2) . "):\n{$itemTextLines}";
            }
            $totalRowHtml = $totalFmt !== null
                ? "<tr><td style='padding: 6px 0; color: #666;'><strong>Quote Total:</strong></td><td style='padding: 6px 0; font-weight: bold; color: #111827;'>{$totalFmt}</td></tr>"
                : "<tr><td style='padding: 6px 0; color: #666;'><strong>Quote Total:</strong></td><td style='padding: 6px 0; font-weight: bold; color: #d97706;'>Customer had not chosen an option yet — see repair options below</td></tr>";
            $totalTextLine = "Quote Total: " . ($totalFmt !== null ? $totalFmt : "no single total -- customer had not chosen an option yet, see options below") . "\n";
            $deviceLine = trim("{$info['device_brand']} {$info['device_model']}") ?: ($info['device_type'] ?: '—');

            $reasonRow = ($decision === 'declined' && !empty($reason))
                ? "<p style='margin-top: 12px;'><strong>Reason for Declining:</strong> " . htmlspecialchars($reason) . "</p>"
                : "";
            $complaintRow = !empty($info['customer_complaint'])
                ? "<p style='margin-top: 12px;'><strong>Complaint:</strong> " . nl2br(htmlspecialchars($info['customer_complaint'])) . "</p>"
                : "";
            $recommendationRow = !empty($info['shop_recommendation'])
                ? "<p style='margin-top: 12px;'><strong>Repair Recommendation:</strong> " . nl2br(htmlspecialchars($info['shop_recommendation'])) . "</p>"
                : "";

            $htmlBody = <<<HTML
<div style="font-family: Arial, sans-serif; color: #222; max-width: 600px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px; background-color: #ffffff;">
    <h2 style="color: {$statusColor}; margin-top: 0; border-bottom: 2px solid {$statusColor}; padding-bottom: 8px;">
        Quote {$decisionUpper}
    </h2>
    <div style="font-size: 24px; font-weight: bold; color: #111827; margin-bottom: 2px;">
        Stock Code: {$stockCode}
    </div>
    <div style="font-size: 14px; color: #666; margin-bottom: 16px;">
        {$deviceLine}
    </div>
    <p style="font-size: 15px; margin-bottom: 16px;">
        Quote status changed to <strong>{$decision}</strong>.
    </p>
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 14px;">
        <tr><td style="padding: 6px 0; color: #666; width: 140px;"><strong>Stock Code:</strong></td><td style="padding: 6px 0; font-weight: bold;">{$stockCode}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Job Number:</strong></td><td style="padding: 6px 0;">{$info['job_number']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Quote Number:</strong></td><td style="padding: 6px 0;">{$info['quote_number']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Device:</strong></td><td style="padding: 6px 0;">{$deviceLine}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Customer Name:</strong></td><td style="padding: 6px 0;">{$info['customer_name']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Customer Phone:</strong></td><td style="padding: 6px 0;">{$info['customer_phone']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Action Performed By:</strong></td><td style="padding: 6px 0;">{$performerName}</td></tr>
        {$totalRowHtml}
    </table>
    {$complaintRow}
    {$recommendationRow}
    {$reasonRow}
    <div style="margin-top: 16px;">
        <p style="font-weight: bold; margin-bottom: 4px;">Repair Offered:</p>
        {$optionsHtmlRows}
    </div>
    <p style="font-size: 12px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 12px; margin-top: 20px;">
        Burn Computers V4 Notification • Direct Mail to bow@burncomputers.co.za
    </p>
</div>
HTML;

            $textBody = "Quote {$decisionUpper}\n\n"
                . "Stock Code: {$stockCode}\n"
                . "Job Number: {$info['job_number']}\n"
                . "Quote Number: {$info['quote_number']}\n"
                . "Device: {$deviceLine}\n"
                . "Customer: {$info['customer_name']}\n"
                . "Phone: {$info['customer_phone']}\n"
                . "Action By: {$performerName}\n"
                . $totalTextLine
                . (!empty($info['customer_complaint']) ? "Complaint: {$info['customer_complaint']}\n" : "")
                . (!empty($info['shop_recommendation']) ? "Repair Recommendation: {$info['shop_recommendation']}\n" : "")
                . ($reason ? "Reason: {$reason}\n" : "")
                . "\nRepair Offered:\n" . $optionsTextRows;

            $mailer = new Mailer();
            $mailer->send(['bow@burncomputers.co.za'], $subject, $htmlBody, $textBody);
        } catch (\Throwable $e) {
            error_log("Failed to send decision notification email to bow@burncomputers.co.za: " . $e->getMessage());
        }
    }

    private function sendEmail($id) {
        $stmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE q.id = :id AND q.deleted_at IS NULL");
        $stmt->execute([':id' => $id]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) { http_response_code(404); echo Response::error('Quote not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $toAddresses = [];
        if (!empty($data['to'])) {
            $toAddresses = is_array($data['to']) ? $data['to'] : [$data['to']];
        } else {
            $emailStmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
            $emailStmt->execute([$quote['customer_id']]);
            $toAddresses = array_column($emailStmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        }

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $lineItems = $quote['line_items_json'];
        if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);

        $htmlBody = DocumentRenderer::html($quote, $lineItems, 'quote');
        $textBody = DocumentRenderer::text($quote, $lineItems, 'quote');
        $docLabel = empty($quote['vat_enabled']) ? 'Non-VAT Quote' : 'Quote';
        $subject = "$docLabel {$quote['quote_number']} from Burn Computers";

        $pdfBytes = DocumentRenderer::pdf($quote, $lineItems, 'quote');
        $attachments = [[
            'filename' => DocumentRenderer::pdfFilename($quote, 'quote'),
            'mime' => 'application/pdf',
            'content' => $pdfBytes,
        ]];

        $mailer = new Mailer();
        $sent = $mailer->send($toAddresses, $subject, $htmlBody, $textBody, [], $attachments);

        if (!$sent) {
            http_response_code(502);
            echo Response::error('Failed to send email: ' . $mailer->getLastError(), 502);
            return;
        }

        if ($quote['status'] === 'draft') {
            $this->db->update($id, ['status' => 'sent']);
        }
        $this->audit->log('EMAIL_SENT', 'Quote', $id, null, ['to' => $toAddresses], 'Quote emailed to customer');

        $updatedStmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE q.id = :id AND q.deleted_at IS NULL");
        $updatedStmt->execute([':id' => $id]);
        $updated = $updatedStmt->fetch(PDO::FETCH_ASSOC);

        echo Response::success(['quote' => $updated, 'sent_to' => $toAddresses], 'Quote emailed successfully');
    }

    // Called by RepairsController after every repair create/update/delete on a job. Keeps at
    // most one auto-generated 'draft' quote per job in lockstep with the identified-repairs
    // list, so staff never have to retype issue/amount into a separate quote form. Only ever
    // touches a quote that is STILL in 'draft' -- the instant staff move it off draft (see
    // EditQuotePage, which defaults a loaded draft to 'pending_approval' so a plain Save
    // promotes it) it's a real customer-facing document, and further repair edits must never
    // silently rewrite it. If a job already has a non-draft quote, this is a no-op: never
    // creates a duplicate.
    public function syncFromRepairs($jobId) {
        $jobStmt = $this->pdo->prepare("SELECT customer_id FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $jobStmt->execute([$jobId]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || !$job['customer_id']) return;

        $repairsStmt = $this->pdo->prepare("SELECT fault_description, estimated_cost, option_number FROM repairs WHERE job_id = ? AND deleted_at IS NULL ORDER BY option_number ASC, created_at ASC");
        $repairsStmt->execute([$jobId]);
        $lineItems = array_map(function ($r) {
            $rate = (float)($r['estimated_cost'] ?? 0);
            return ['description' => $r['fault_description'], 'qty' => 1, 'rate' => $rate, 'amount' => $rate, 'option_number' => (int)($r['option_number'] ?? 1)];
        }, $repairsStmt->fetchAll(PDO::FETCH_ASSOC));

        // A repair set with only one distinct option bundle isn't really offering a choice --
        // behaves exactly as a normal quote always has (one summed total, no "Option" label
        // anywhere downstream). 2+ distinct bundles makes this a genuine multi-choice quote:
        // the total is undetermined until the client (or staff) picks one -- see
        // resolveSelectedOption() below, called from approveQuote()/PortalController::decideQuote().
        $optionNumbers = array_unique(array_column($lineItems, 'option_number'));
        $isMultiOption = count($optionNumbers) > 1;
        $subtotal = $isMultiOption ? null : array_sum(array_column($lineItems, 'amount'));

        $existingStmt = $this->pdo->prepare("SELECT id, status FROM quotes WHERE job_id = ? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 1");
        $existingStmt->execute([$jobId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        // Once a real decision has been made (approved/declined/converted/etc.) the quote is
        // frozen -- identifying more repairs on the job no longer touches it. 'pending_approval'
        // is included alongside 'draft' (2026-08-13 change: auto-synced quotes publish
        // immediately instead of sitting as draft -- see below) so staff can still add repairs
        // one at a time right after the first one publishes, without them getting silently
        // dropped.
        if ($existing && !in_array($existing['status'], ['draft', 'pending_approval'], true)) return;

        if ($existing) {
            if (empty($lineItems)) {
                $this->db->delete($existing['id']);
                return;
            }
            $this->db->update($existing['id'], [
                'line_items_json' => json_encode($lineItems),
                'subtotal_before_discount' => $subtotal,
                'subtotal_after_discount' => $subtotal,
                'total_amount' => $subtotal,
                // The repair set just changed -- any prior choice no longer necessarily
                // applies (a bundle may have gained/lost an item or been removed entirely).
                'selected_option_number' => null,
            ]);
            return;
        }

        if (empty($lineItems)) return;

        // Publishes immediately (15-minute grace window before it's client-visible, same as a
        // manually created quote) instead of sitting as an unpublished draft -- staff no longer
        // have to remember to un-draft it. Use the Draft toggle on Edit Quote for the rare case
        // a quote genuinely needs to be held back.
        $quoteId = $this->db->create([
            'quote_number' => $this->generateQuoteNumber(),
            'customer_id' => $job['customer_id'],
            'job_id' => $jobId,
            'line_items_json' => json_encode($lineItems),
            'subtotal_before_discount' => $subtotal,
            'subtotal_after_discount' => $subtotal,
            'vat_enabled' => 0,
            'vat_rate' => 0,
            'tax_amount' => 0,
            'total_amount' => $subtotal,
            'selected_option_number' => null,
            'validity_days' => 30,
            'status' => 'pending_approval',
            'is_draft' => 0,
            'publish_at' => date('Y-m-d H:i:s', time() + 15 * 60),
        ]);
        $created = $this->db->getById($quoteId);
        $this->audit->logCreate('Quote', $quoteId, $created);
        $this->syncJobStatus($jobId, 'pending_approval');
    }

    // Given a quote whose repairs span 2+ option bundles (total_amount NULL), resolves the
    // client's/staff's choice: recomputes totals from just that bundle's items, and rewrites
    // line_items_json to drop every other bundle so the resulting PDF/invoice only ever shows
    // what was actually agreed to. Returns an error string on failure, null on success.
    public function resolveSelectedOption($quoteId, $selectedOptionNumber) {
        $quote = $this->db->getById($quoteId);
        if (!$quote) return 'Quote not found';

        $lineItems = json_decode($quote['line_items_json'], true) ?? [];
        $optionNumbers = array_unique(array_column($lineItems, 'option_number'));
        if (count($optionNumbers) <= 1) return null; // nothing to resolve, not a multi-option quote

        $selectedOptionNumber = (int)$selectedOptionNumber;
        if (!in_array($selectedOptionNumber, $optionNumbers, true)) {
            return 'Invalid option selected';
        }

        $chosenItems = array_values(array_filter($lineItems, function ($item) use ($selectedOptionNumber) {
            return (int)($item['option_number'] ?? 1) === $selectedOptionNumber;
        }));
        $subtotal = array_sum(array_column($chosenItems, 'amount'));

        // Any discount staff set up front (see QuotesController::update()'s multi-option branch)
        // applies to whichever bundle the client actually picks -- it was necessarily entered
        // before the choice was known, so it's a quote-level policy, not per-option.
        $discountAmount = $this->calculateDiscount($subtotal, $quote['discount_type'], $quote['discount_amount']);
        $subtotalAfter = $subtotal - $discountAmount;
        $vatRate = $quote['vat_rate'] ?? 0;
        $taxAmount = $subtotalAfter * $vatRate;
        $total = $subtotalAfter + $taxAmount;

        $this->db->update($quoteId, [
            'line_items_json' => json_encode($chosenItems),
            'subtotal_before_discount' => $subtotal,
            'discount_amount' => $discountAmount,
            'subtotal_after_discount' => $subtotalAfter,
            'tax_amount' => $taxAmount,
            'total_amount' => $total,
            'selected_option_number' => $selectedOptionNumber,
        ]);
        return null;
    }

    // Syncs the linked job's status when the quote's status changes.
    // Only updates if the job is still in a quote-driven status -- never overrides a technician
    // who has already moved it forward to a bench/repair status.
    private function syncJobStatus(int $jobId, string $newStatus) {
        $nonOverridableStatuses = ['preparing_checklist', 'ready_for_collection', 'unclaimed', 'returned', 'completed', 'invoiced', 'paid', 'void', 'cancelled_please_return', 'cancelled_shop'];
        $stmt = $this->pdo->prepare("SELECT status FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return;
        if (in_array($job['status'], $nonOverridableStatuses, true)) return;
        // A re-quote pending job is already a (more specific) flavor of "pending approval" --
        // publishing the reopened quote (is_draft unticked / status saved as pending_approval)
        // must not silently downgrade it back to plain pending_approval, or the client-facing
        // "please re-approve" badge/popup and the portal's Re-Approve button both disappear
        // even though the client still hasn't actually decided anything (real incident
        // 2026-08-11, job JB-000834 -- publishing the re-quote wiped its re_quote_pending status).
        if ($job['status'] === 're_quote_pending' && $newStatus === 'pending_approval') return;
        $this->pdo->prepare("UPDATE jobs SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, $jobId]);
        // Log the status change into the history table for turnaround reporting
        $this->pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, ?)")
            ->execute([$jobId, $job['status'], $newStatus]);
    }

    private function generateQuoteNumber() {
        $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM quotes WHERE quote_number LIKE 'QT-%'");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $nextNum = ($result['count'] + 1);
        return 'QT-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
    }

    private function generateInvoiceNumber() {
        $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM invoices WHERE invoice_number LIKE 'INV-%'");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $nextNum = ($result['count'] + 1);
        return 'INV-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
    }

    private function calculateLineItemsTotal($lineItems) {
        if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);
        $total = 0;
        foreach ((array)$lineItems as $item) {
            $total += ($item['qty'] ?? 0) * ($item['rate'] ?? 0);
        }
        return $total;
    }

    private function calculateDiscount($subtotal, $discountType, $discountAmount) {
        if (!$discountType || !$discountAmount) return 0;
        if ($discountType === 'percentage') {
            return $subtotal * ($discountAmount / 100);
        }
        return $discountAmount;
    }

    private function checkNETR($jobId, $quoteTotal) {
        $stmt = $this->pdo->prepare("SELECT d.as_is_value FROM jobs j LEFT JOIN devices d ON j.device_id = d.id WHERE j.id = :job_id");
        $stmt->execute([':job_id' => $jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($job && $job['as_is_value']) {
            if ($quoteTotal >= ($job['as_is_value'] * 0.8)) {
                error_log("NETR Warning: Quote $quoteTotal is 80%+ of device value " . $job['as_is_value']);
            }
        }
    }
}
?>
