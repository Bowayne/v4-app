<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';
require_once __DIR__ . '/../utils/TaskAutomation.php';

class InvoicesController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $payload;

    const FINANCIAL_FIELDS = [
        'line_items_json', 'subtotal_before_discount', 'discount_type', 'discount_amount',
        'discount_reason', 'subtotal_after_discount', 'vat_enabled', 'vat_rate', 'tax_amount', 'total_amount'
    ];

    // Delivery-status visibility -- so staff can see at a glance whether an unpaid invoice
    // has actually gone out (emailed via the app, shared via the Share button, or downloaded
    // via Print/View for manual sending elsewhere) before chasing it up again.
    const ACTIVITY_SUBQUERY = "
        (SELECT MAX(timestamp) FROM audit_log WHERE entity_type = 'Invoice' AND entity_id = i.id AND action = 'EMAIL_SENT') as last_emailed_at,
        (SELECT MAX(timestamp) FROM audit_log WHERE entity_type = 'Invoice' AND entity_id = i.id AND action = 'SHARED') as last_shared_at,
        (SELECT MAX(timestamp) FROM audit_log WHERE entity_type = 'Invoice' AND entity_id = i.id AND action = 'DOWNLOADED') as last_downloaded_at,
        (SELECT MAX(timestamp) FROM audit_log WHERE entity_type = 'Invoice' AND entity_id = i.id AND action = 'REMINDER_SENT') as last_reminded_at";

    // Who approved the quote this invoice came from, and when -- checks the invoice's own
    // quote_id first, falling back to any quote on the same job (covers a direct "Create
    // Invoice Directly" invoice that wasn't itself linked to the quote_id). Only ever a quote
    // that was actually decided on (approved or since converted), never a declined one.
    const APPROVAL_SUBQUERY = "
        (SELECT decided_by FROM quotes q WHERE (q.id = i.quote_id OR q.job_id = i.job_id) AND q.decided_by IS NOT NULL AND q.status IN ('approved', 'converted') ORDER BY q.decided_at DESC LIMIT 1) as approved_by,
        (SELECT decided_at FROM quotes q WHERE (q.id = i.quote_id OR q.job_id = i.job_id) AND q.decided_by IS NOT NULL AND q.status IN ('approved', 'converted') ORDER BY q.decided_at DESC LIMIT 1) as approved_at";

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->payload = $payload;
        $this->db = new Database($pdo, 'invoices');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        // /invoices/bulk-send doesn't fit the usual /{resource}/{id}/{action} shape since it
        // acts on many invoices at once rather than one -- reuses the id slot as a fixed
        // action name instead, checked first so it can't collide with a numeric invoice id.
        if ($method === 'POST' && $id === 'bulk-send') return $this->bulkSend();
        if ($method === 'POST' && $id && $action === 'void') return $this->voidInvoice($id);
        if ($method === 'POST' && $id && $action === 'unmark-paid') return $this->unmarkPaid($id);
        if ($method === 'POST' && $id && $action === 'send') return $this->sendEmail($id);
        if ($method === 'POST' && $id && $action === 'remind') return $this->sendReminder($id);
        if ($method === 'POST' && $id && $action === 'track') return $this->trackActivity($id);
        if ($method === 'GET' && $id && $action === 'pdf') return $this->downloadPdf($id);
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;
        $showAll = ($_GET['show_all'] ?? '') === '1';

        $where = "i.deleted_at IS NULL";
        $params = [];
        $jobId = $_GET['job_id'] ?? null;
        if ($jobId) {
            // Job-scoped lookup (e.g. JobDetailsPage checking whether this job already has an
            // invoice, so it can hide "Create Invoice Directly"/"Edit Quote" and show "Edit
            // Invoice" instead) -- always show every status for that one job, same reasoning
            // as QuotesController::list()'s job_id branch: the show_all/1-month window only
            // makes sense for the general list, and the caller needs to see paid/void ones too
            // to correctly decide whether the job is "already invoiced".
            $where .= " AND i.job_id = :job_id";
            $params[':job_id'] = $jobId;
        } else {
            if (!$showAll) {
                $where .= " AND i.status NOT IN ('paid', 'void')";
            }

            // Was silently ignored until 2026-08-11 -- the param existed in name only, so any
            // caller passing it (or written expecting it to work) got the whole company's invoices
            // back instead of one customer's. CustomerDetailPage now relies on this.
            if (!empty($_GET['customer_id'])) {
                $where .= " AND i.customer_id = :customer_id";
                $params[':customer_id'] = (int)$_GET['customer_id'];
            } else {
                // General cross-customer list -- keep the demo/mock "Test Customer" account's
                // invoices out of real staff-facing listings/dashboards.
                $where .= " AND (c.is_test IS NULL OR c.is_test = 0)";
            }
        }

        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            // line_items_json is a raw JSON text match -- deliberately not JSON_SEARCH()/a real
            // key lookup, since legacy-imported invoices use "desc" and natively-created ones
            // use "description" (see normalizeLineItem()); a plain LIKE on the whole blob finds
            // the text regardless of which key it's stored under, so "Canon ink" finds it either way.
            $clause = "(i.invoice_number LIKE :qin OR c.name LIKE :qcn OR c.phone LIKE :qcp OR j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds OR i.line_items_json LIKE :qli";
            $params[':qin'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term; $params[':qli'] = $term;
            $statusKeys = StatusLabels::matchingKeys(StatusLabels::INVOICE, $search);
            foreach ($statusKeys as $i => $key) {
                $clause .= " OR i.status = :st$i";
                $params[":st$i"] = $key;
            }
            $where .= " AND $clause)";
        }

        $stmt = $this->pdo->prepare("
            SELECT i.*, c.name as customer_name, c.phone as customer_phone,
                   d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number,
                   j.job_number, j.stock_code, j.result as job_result,
                   " . self::ACTIVITY_SUBQUERY . ",
                   " . self::APPROVAL_SUBQUERY . "
            FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN jobs j ON i.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE $where
            ORDER BY i.created_at DESC LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindParam(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*) as c
            FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN jobs j ON i.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE $where
        ");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];
        $items = PermissionFilter::redactInternalNotes($stmt->fetchAll(PDO::FETCH_ASSOC), $this->payload['permissions'] ?? []);
        echo Response::paginated($items, $total, $page, $perPage);
    }

    private function get($id) {
        $invoice = $this->getInvoiceById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }
        $invoice = PermissionFilter::redactInternalNotes($invoice, $this->payload['permissions'] ?? []);
        echo Response::success($invoice);
    }

    // Public so other controllers (e.g. QuotesController::convertToInvoice) can fetch a display-ready invoice
    public function getInvoiceById($id) {
        $stmt = $this->pdo->prepare("
            SELECT i.*,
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
                   j.customer_complaint as job_customer_complaint, j.shop_recommendation as job_shop_recommendation, j.result as job_result, j.negligence as job_negligence,
                   " . self::ACTIVITY_SUBQUERY . ",
                   " . self::APPROVAL_SUBQUERY . "
            FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN customers owner ON c.owner_customer_id = owner.id
            LEFT JOIN jobs j ON i.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE i.id = ? AND i.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice) {
            $paymentsStmt = $this->pdo->prepare("SELECT * FROM payments WHERE invoice_id = ? ORDER BY payment_date DESC");
            $paymentsStmt->execute([$id]);
            $invoice['payments'] = $paymentsStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return $invoice;
    }

    // Staff-side PDF preview/download/share -- same bytes the portal already streams to
    // customers via PortalController::invoicePdf(), just reachable directly by staff instead
    // of only ever going out as an email attachment via sendEmail().
    private function downloadPdf($id) {
        $invoice = $this->getInvoiceById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        $lineItems = json_decode($invoice['line_items_json'], true);
        $pdfBytes = DocumentRenderer::pdf($invoice, $lineItems, 'invoice');
        $filename = DocumentRenderer::pdfFilename($invoice, 'invoice');

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!isset($data['customer_id'])) {
            echo Response::error('Customer ID is required', 400);
            return;
        }

        // Historical-data import path (scripts/import_v3_invoices.py) -- see
        // QuotesController::createImported() for why this bypasses the normal
        // auto-number/hardcoded-status/recompute logic below.
        if (!empty($data['_import'])) {
            return $this->createImported($data);
        }

        $lineItems = $data['line_items_json'] ?? [];
        $jobId = $data['job_id'] ?? null;
        $lineItems = $this->appendChecklistFeeIfPending($jobId, $lineItems);
        $subtotal = $this->calculateLineItemsTotal($lineItems);
        $discountAmount = $this->calculateDiscount($subtotal, $data['discount_type'] ?? null, $data['discount_amount'] ?? 0);
        $subtotalAfter = $subtotal - $discountAmount;
        // VAT disabled — business is not yet VAT registered. Ignore any client-supplied
        // vat_enabled/vat_rate until registration completes, then remove this override.
        $vatEnabled = false;
        $vatRate = 0;
        $taxAmount = $subtotalAfter * $vatRate;
        $total = $subtotalAfter + $taxAmount;

        $invoiceId = $this->db->create([
            'invoice_number' => $this->generateInvoiceNumber(),
            'job_id' => $jobId,
            'quote_id' => $data['quote_id'] ?? null,
            'customer_id' => $data['customer_id'],
            'invoice_date' => $data['invoice_date'] ?? date('Y-m-d'),
            'due_date' => $data['due_date'] ?? ($data['invoice_date'] ?? date('Y-m-d')),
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
            'amount_paid' => 0,
            'amount_remaining' => $total,
            'payment_terms' => $data['payment_terms'] ?? null,
            'notes' => $data['notes'] ?? null,
            'subject' => $data['subject'] ?? null,
            'internal_notes' => $data['internal_notes'] ?? null,
            'status' => 'sent'
        ]);

        if ($jobId) $this->markChecklistFeeBilled($jobId);
        if ($jobId) TaskAutomation::markJobInvoiced($this->pdo, $jobId, $this->audit);

        // Any invoice created with a quote_id represents that quote being fulfilled, whether
        // it came through the dedicated QuotesController::convertToInvoice() flow or (as here)
        // a job's "Create Invoice Directly" prefilled from its linked quote -- keep both paths
        // consistent so the quote doesn't stay stuck showing "Approved" after it's actually
        // been invoiced.
        if (!empty($data['quote_id'])) {
            $quoteStmt = $this->pdo->prepare("SELECT status FROM quotes WHERE id = ? AND deleted_at IS NULL");
            $quoteStmt->execute([$data['quote_id']]);
            $quote = $quoteStmt->fetch(PDO::FETCH_ASSOC);
            if ($quote && $quote['status'] !== 'converted') {
                $this->pdo->prepare("UPDATE quotes SET status = 'converted', converted_to_invoice_id = ? WHERE id = ?")
                    ->execute([$invoiceId, $data['quote_id']]);
                $this->audit->logStatusChange('Quote', $data['quote_id'], $quote['status'], 'converted');
            }
        }

        $invoice = $this->getInvoiceById($invoiceId);
        $this->audit->logCreate('Invoice', $invoiceId, $invoice);

        http_response_code(201);
        echo Response::success($invoice, 'Invoice created', 201);
    }

    // If the job has a pending (not yet billed) checklist-fee request, append the flat R100
    // fee as its own line item -- covers both "quote approved, fee bundled into that invoice"
    // and "quote declined, fee is the only thing invoiced" (an empty/near-empty $lineItems
    // still gets this one line, so the fee is never silently dropped).
    private function appendChecklistFeeIfPending($jobId, $lineItems) {
        if (!$jobId) return $lineItems;
        $stmt = $this->pdo->prepare("SELECT checklist_fee_status FROM jobs WHERE id = ?");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || $job['checklist_fee_status'] !== 'requested') return $lineItems;

        $lineItems[] = ['desc' => 'Diagnostic Checklist Fee', 'qty' => 1, 'rate' => 100, 'amount' => 100];
        return $lineItems;
    }

    private function markChecklistFeeBilled($jobId) {
        $this->pdo->prepare("UPDATE jobs SET checklist_fee_status = 'billed' WHERE id = ? AND checklist_fee_status = 'requested'")
            ->execute([$jobId]);
    }

    private function createImported($data) {
        $lineItems = $data['line_items_json'] ?? [];
        $total = $data['total_amount'] ?? 0;
        $amountPaid = $data['amount_paid'] ?? 0;

        $fields = [
            'invoice_number' => $data['invoice_number'],
            'job_id' => $data['job_id'] ?? null,
            'quote_id' => $data['quote_id'] ?? null,
            'customer_id' => $data['customer_id'],
            'invoice_date' => $data['invoice_date'] ?? date('Y-m-d'),
            'due_date' => $data['due_date'] ?? null,
            'line_items_json' => json_encode($lineItems),
            'subtotal_before_discount' => $data['subtotal_before_discount'] ?? 0,
            'discount_type' => $data['discount_type'] ?? null,
            'discount_amount' => $data['discount_amount'] ?? 0,
            'discount_reason' => $data['discount_reason'] ?? null,
            'subtotal_after_discount' => $data['subtotal_after_discount'] ?? 0,
            'vat_enabled' => 0,
            'vat_rate' => 0,
            'tax_amount' => 0,
            'total_amount' => $total,
            'amount_paid' => $amountPaid,
            'amount_remaining' => $data['amount_remaining'] ?? ($total - $amountPaid),
            'payment_terms' => $data['payment_terms'] ?? null,
            'notes' => $data['notes'] ?? null,
            'status' => $data['status'] ?? 'draft',
            'void_reason' => $data['void_reason'] ?? null,
        ];
        foreach (['legacy_source', 'legacy_id', 'raw_json', 'created_at', 'updated_at'] as $f) {
            if (array_key_exists($f, $data)) $fields[$f] = $data[$f];
        }
        if (array_key_exists('raw_json', $fields) && $fields['raw_json'] !== null && !is_string($fields['raw_json'])) {
            $fields['raw_json'] = json_encode($fields['raw_json']);
        }

        $invoiceId = $this->db->create($fields);
        $invoice = $this->getInvoiceById($invoiceId);
        $this->audit->logCreate('Invoice', $invoiceId, $invoice);

        http_response_code(201);
        echo Response::success($invoice, 'Invoice imported', 201);
    }

    private function update($id) {
        $invoice = $this->db->getById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);

        // Financials freeze once any payment has been recorded (a real accounting safeguard,
        // kept even though the status lock below it was removed) -- non-financial fields
        // (notes, due_date, status itself, etc.) stay editable regardless.
        if ((float)$invoice['amount_paid'] > 0) {
            foreach (self::FINANCIAL_FIELDS as $field) {
                if (array_key_exists($field, $data)) {
                    http_response_code(409);
                    echo Response::error('Cannot change invoice financials after a payment has been recorded', 409);
                    return;
                }
            }
        }

        $updates = array_filter($data, function($v) { return $v !== null; });

        // Recalculate if line items / discount / vat changed
        if (isset($updates['line_items_json']) || isset($updates['discount_type']) || isset($updates['discount_amount']) || isset($updates['vat_enabled'])) {
            $lineItems = $updates['line_items_json'] ?? $invoice['line_items_json'];
            if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);
            $subtotal = $this->calculateLineItemsTotal($lineItems);
            $discountAmount = $this->calculateDiscount($subtotal, $updates['discount_type'] ?? $invoice['discount_type'], $updates['discount_amount'] ?? $invoice['discount_amount']);
            $subtotalAfter = $subtotal - $discountAmount;
            // VAT disabled — business is not yet VAT registered.
            $vatEnabled = false;
            $vatRate = 0;
            $taxAmount = $subtotalAfter * $vatRate;
            $total = $subtotalAfter + $taxAmount;

            $updates['line_items_json'] = json_encode($lineItems);
            $updates['subtotal_before_discount'] = $subtotal;
            $updates['discount_amount'] = $discountAmount;
            $updates['subtotal_after_discount'] = $subtotalAfter;
            $updates['vat_enabled'] = $vatEnabled ? 1 : 0;
            $updates['vat_rate'] = $vatRate;
            $updates['tax_amount'] = $taxAmount;
            $updates['total_amount'] = $total;
            $updates['amount_remaining'] = $total - (float)$invoice['amount_paid'];
        }

        $this->audit->logUpdate('Invoice', $id, $invoice, $updates);
        $this->db->update($id, $updates);

        $updated = $this->getInvoiceById($id);
        echo Response::success($updated, 'Invoice updated');
    }

    private function voidInvoice($id) {
        $invoice = $this->db->getById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $this->db->update($id, ['status' => 'void', 'void_reason' => $data['reason'] ?? null]);
        $this->audit->logStatusChange('Invoice', $id, $invoice['status'], 'void', $data['reason'] ?? '');

        $updated = $this->getInvoiceById($id);
        echo Response::success($updated, 'Invoice voided');
    }

    // Reverses the list-row "Paid -> Unpaid" toggle: deletes every payment recorded against
    // this invoice, rolls back any overpayment credit it generated, and resets the invoice
    // back to unpaid. A real reversal (not a soft undo) -- only reachable from the Payment
    // dropdown the user asked for so Paid/Unpaid can be flipped either direction from the list.
    private function unmarkPaid($id) {
        $invoice = $this->db->getById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }
        if ($invoice['status'] === 'void') { echo Response::error('Cannot change payment status on a voided invoice', 409); return; }

        $paymentsStmt = $this->pdo->prepare("SELECT * FROM payments WHERE invoice_id = ?");
        $paymentsStmt->execute([$id]);
        $payments = $paymentsStmt->fetchAll(PDO::FETCH_ASSOC);
        $totalReversed = array_sum(array_column($payments, 'amount'));

        if ($payments) {
            $this->pdo->prepare("DELETE FROM payments WHERE invoice_id = ?")->execute([$id]);
            foreach ($payments as $p) {
                $this->audit->logDelete('Payment', $p['id'], $p);
            }
        }

        $creditStmt = $this->pdo->prepare("SELECT * FROM customer_credits WHERE source = 'overpayment' AND source_reference = ?");
        $creditStmt->execute([$invoice['invoice_number']]);
        $credits = $creditStmt->fetchAll(PDO::FETCH_ASSOC);
        $creditTotal = array_sum(array_column($credits, 'amount'));
        if ($credits) {
            $this->pdo->prepare("DELETE FROM customer_credits WHERE source = 'overpayment' AND source_reference = ?")->execute([$invoice['invoice_number']]);
            $this->pdo->prepare("UPDATE customers SET credit_balance = GREATEST(0, credit_balance - ?) WHERE id = ?")->execute([$creditTotal, $invoice['customer_id']]);
        }

        if ($totalReversed > 0) {
            $this->pdo->prepare("UPDATE customers SET total_spent = GREATEST(0, total_spent - ?) WHERE id = ?")->execute([$totalReversed, $invoice['customer_id']]);
        }

        $this->pdo->prepare("UPDATE invoices SET amount_paid = 0, amount_remaining = total_amount, status = 'sent', updated_at = NOW() WHERE id = ?")
            ->execute([$id]);
        $this->audit->logStatusChange('Invoice', $id, $invoice['status'], 'sent', 'Payment reversed');

        echo Response::success($this->getInvoiceById($id), 'Payment reversed');
    }

    // Recipients: explicit override from the request body, else the customer's
    // active email addresses on file.
    private function resolveRecipients($customerId, $data) {
        if (!empty($data['to'])) {
            return is_array($data['to']) ? $data['to'] : [$data['to']];
        }
        $stmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
        $stmt->execute([$customerId]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'email');
    }

    // Bulk-send: staff picks several invoices (possibly across different customers) plus a
    // free-text summary message; one email per CUSTOMER goes out with all their selected
    // invoices attached (not one email per invoice) so a branch with a dozen small invoices
    // gets a single consolidated email, not a flood.
    private function bulkSend() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', (array)($data['invoice_ids'] ?? [])))));
        $message = trim((string)($data['message'] ?? ''));

        if (empty($invoiceIds)) {
            http_response_code(400);
            echo Response::error('No invoices selected', 400);
            return;
        }

        $byCustomer = [];
        foreach ($invoiceIds as $iid) {
            $invoice = $this->getInvoiceById($iid);
            if (!$invoice || $invoice['status'] === 'void') continue;
            $byCustomer[$invoice['customer_id']][] = $invoice;
        }

        $mailer = new Mailer();
        $results = [];

        foreach ($byCustomer as $customerId => $invoices) {
            $customerName = $invoices[0]['customer_name'] ?? "Customer #$customerId";
            $toAddresses = $this->resolveRecipients($customerId, []);

            if (empty($toAddresses)) {
                $results[] = [
                    'customer_id' => $customerId, 'customer_name' => $customerName,
                    'sent' => false, 'reason' => 'No email address on file for this customer',
                    'invoice_count' => count($invoices),
                ];
                continue;
            }

            $attachments = [];
            $rowsHtml = '';
            $rowsText = '';
            $total = 0.0;
            foreach ($invoices as $inv) {
                $lineItems = $inv['line_items_json'];
                if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);
                $attachments[] = [
                    'filename' => DocumentRenderer::pdfFilename($inv, 'invoice'),
                    'mime' => 'application/pdf',
                    'content' => DocumentRenderer::pdf($inv, $lineItems, 'invoice'),
                ];
                $remaining = (float)($inv['amount_remaining'] ?? $inv['total_amount']);
                $total += $remaining;
                $rowsHtml .= "<tr><td style='padding:4px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['invoice_number'])
                    . "</td><td style='padding:4px;border-bottom:1px solid #eee;text-align:right;'>R " . number_format((float)$inv['total_amount'], 2)
                    . "</td><td style='padding:4px;border-bottom:1px solid #eee;text-align:right;'>R " . number_format($remaining, 2) . "</td></tr>";
                $rowsText .= "- {$inv['invoice_number']}: Total R " . number_format((float)$inv['total_amount'], 2) . ", Remaining R " . number_format($remaining, 2) . "\n";
            }

            $count = count($invoices);
            $subject = $count === 1
                ? "Invoice {$invoices[0]['invoice_number']} from Burn Computers"
                : "$count Invoices from Burn Computers";

            $messageHtml = $message !== '' ? '<p>' . nl2br(htmlspecialchars($message)) . '</p>' : '';
            $messageText = $message !== '' ? "$message\n\n" : '';
            $customerNameSafe = htmlspecialchars($customerName);
            $totalFmt = number_format($total, 2);

            $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;'>"
                . "<p>Hi {$customerNameSafe},</p>"
                . $messageHtml
                . "<table style='border-collapse:collapse;margin-top:12px;width:100%;max-width:500px;'>"
                . "<thead><tr style='background:#f3f4f6;'><th style='padding:4px;text-align:left;'>Invoice #</th><th style='padding:4px;text-align:right;'>Total</th><th style='padding:4px;text-align:right;'>Remaining</th></tr></thead>"
                . "<tbody>$rowsHtml</tbody></table>"
                . "<p style='margin-top:12px;'><strong>Total Remaining: R $totalFmt</strong></p>"
                . "<p style='margin-top:16px;color:#666;font-size:13px;'>All $count invoice(s) are attached as PDFs. Thank you for your business.<br>Burn Computers</p>"
                . "</div>";

            $textBody = "Hi $customerName,\n\n$messageText$rowsText\nTotal Remaining: R $totalFmt\n\n"
                . "All $count invoice(s) are attached as PDFs.\nBurn Computers";

            $sent = $mailer->send($toAddresses, $subject, $htmlBody, $textBody, [], $attachments);

            if ($sent) {
                foreach ($invoices as $inv) {
                    if ($inv['status'] === 'draft') {
                        $this->db->update($inv['id'], ['status' => 'sent']);
                    }
                    $this->audit->log('EMAIL_SENT', 'Invoice', $inv['id'], null, ['to' => $toAddresses, 'bulk' => true], 'Invoice emailed to customer (bulk send)');
                }
            }

            $results[] = [
                'customer_id' => $customerId, 'customer_name' => $customerName,
                'sent' => $sent, 'reason' => $sent ? null : $mailer->getLastError(),
                'invoice_count' => $count, 'to' => $toAddresses,
            ];
        }

        echo Response::success(['results' => $results], 'Bulk send complete');
    }

    private function sendEmail($id) {
        $invoice = $this->getInvoiceById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $toAddresses = $this->resolveRecipients($invoice['customer_id'], $data);

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $lineItems = $invoice['line_items_json'];
        if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);

        $htmlBody = DocumentRenderer::html($invoice, $lineItems, 'invoice');
        $textBody = DocumentRenderer::text($invoice, $lineItems, 'invoice');
        $docLabel = empty($invoice['vat_enabled']) ? 'Non-VAT Invoice' : 'Invoice';
        $subject = "$docLabel {$invoice['invoice_number']} from Burn Computers";

        $pdfBytes = DocumentRenderer::pdf($invoice, $lineItems, 'invoice');
        $attachments = [[
            'filename' => DocumentRenderer::pdfFilename($invoice, 'invoice'),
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

        // Move draft invoices into "sent"; don't downgrade paid/partial/void invoices.
        if ($invoice['status'] === 'draft') {
            $this->db->update($id, ['status' => 'sent']);
        }
        $this->audit->log('EMAIL_SENT', 'Invoice', $id, null, ['to' => $toAddresses], 'Invoice emailed to customer');

        $updated = $this->getInvoiceById($id);
        echo Response::success(['invoice' => $updated, 'sent_to' => $toAddresses], 'Invoice emailed successfully');
    }

    // Records that staff shared or downloaded this invoice's PDF (Print/View + Share buttons
    // call this from the frontend) -- so "was this unpaid invoice actually sent to the
    // customer somehow?" is answerable without having to ask around. A share/download also
    // moves a draft into "sent" (displayed as Unpaid) the same way emailing it does, since
    // either action means it left the building.
    private function trackActivity($id) {
        $invoice = $this->getInvoiceById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $action = $data['action'] ?? '';
        $map = ['shared' => 'SHARED', 'downloaded' => 'DOWNLOADED'];
        if (!isset($map[$action])) {
            http_response_code(400);
            echo Response::error('Invalid action', 400);
            return;
        }

        if ($invoice['status'] === 'draft') {
            $this->db->update($id, ['status' => 'sent']);
        }
        $this->audit->log($map[$action], 'Invoice', $id, null, null, "Invoice PDF $action by staff");
        echo Response::success(['tracked' => true]);
    }

    private function sendReminder($id) {
        $invoice = $this->getInvoiceById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }

        if (in_array($invoice['status'], ['paid', 'void'])) {
            http_response_code(409);
            echo Response::error('This invoice is already ' . $invoice['status'] . ' — nothing to remind about', 409);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $toAddresses = $this->resolveRecipients($invoice['customer_id'], $data);

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $docLabel = empty($invoice['vat_enabled']) ? 'Non-VAT Invoice' : 'Invoice';
        $remaining = number_format((float)$invoice['amount_remaining'], 2);
        $dueDate = $invoice['due_date'] ?? null;
        $isOverdue = $dueDate && strtotime($dueDate) < strtotime('today');
        $subject = ($isOverdue ? 'Overdue: ' : 'Reminder: ') . "$docLabel {$invoice['invoice_number']} — R{$remaining} due";

        $theme = DocumentTheme::get('invoice');
        $logoUrl = DocumentTheme::logoUrl('invoice');
        $customerName = htmlspecialchars($invoice['customer_name'] ?? '');
        $number = htmlspecialchars($invoice['invoice_number']);
        $dueDateEsc = htmlspecialchars($dueDate ?? '-');
        $overdueLine = $isOverdue
            ? "<p style='color:#dc2626;font-weight:bold;'>This invoice is now overdue.</p>"
            : '';

        $htmlBody = <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;">
    <div style="border-bottom:4px solid {$theme['hex']};padding-bottom:12px;margin-bottom:16px;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$theme['hex']};margin-top:0;">Payment Reminder — {$docLabel} {$number}</h2>
    <p>Hi {$customerName},</p>
    <p>This is a friendly reminder that {$docLabel} <strong>{$number}</strong> has an outstanding balance of
       <strong>R {$remaining}</strong>, due <strong>{$dueDateEsc}</strong>.</p>
    {$overdueLine}
    <p>The original invoice is attached again for your convenience. Please let us know if you have any questions
       or have already made payment.</p>
    <p style="margin-top:24px;color:#666;font-size:13px;">Thank you.<br>Burn Computers</p>
</div>
HTML;

        $textBody = "Payment Reminder - $docLabel {$invoice['invoice_number']}\n\n"
            . "Outstanding balance: R{$remaining}, due {$dueDateEsc}.\n"
            . ($isOverdue ? "This invoice is now overdue.\n" : '')
            . "\nThank you.\nBurn Computers";

        $lineItems = $invoice['line_items_json'];
        if (is_string($lineItems)) $lineItems = json_decode($lineItems, true);
        $pdfBytes = DocumentRenderer::pdf($invoice, $lineItems, 'invoice');
        $attachments = [[
            'filename' => DocumentRenderer::pdfFilename($invoice, 'invoice'),
            'mime' => 'application/pdf',
            'content' => $pdfBytes,
        ]];

        $mailer = new Mailer();
        $sent = $mailer->send($toAddresses, $subject, $htmlBody, $textBody, [], $attachments);

        if (!$sent) {
            http_response_code(502);
            echo Response::error('Failed to send reminder: ' . $mailer->getLastError(), 502);
            return;
        }

        $this->audit->log('REMINDER_SENT', 'Invoice', $id, null, ['to' => $toAddresses], 'Payment reminder emailed to customer');
        echo Response::success(['sent_to' => $toAddresses], 'Reminder emailed successfully');
    }

    private function delete($id) {
        $invoice = $this->db->getById($id);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }
        if ((float)$invoice['amount_paid'] > 0) {
            http_response_code(409);
            echo Response::error('Cannot delete an invoice that already has a payment recorded against it — void it instead', 409);
            return;
        }
        $this->audit->logDelete('Invoice', $id, $invoice);
        $this->db->delete($id);
        echo Response::success(null, 'Invoice deleted');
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
            $total += ($item['qty'] ?? $item['quantity'] ?? 0) * ($item['rate'] ?? 0);
        }
        return $total;
    }

    private function calculateDiscount($subtotal, $discountType, $discountAmount) {
        if (!$discountType || !$discountAmount) return 0;
        if ($discountType === 'percentage') {
            return $subtotal * ($discountAmount / 100);
        }
        return (float)$discountAmount;
    }
}
?>
