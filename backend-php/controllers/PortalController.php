<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';
require_once __DIR__ . '/../utils/Turnaround.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/PortalStaffController.php';
require_once __DIR__ . '/QuotesController.php';
require_once __DIR__ . '/../utils/BookingConverter.php';
require_once __DIR__ . '/../utils/OneDriveClient.php';
require_once __DIR__ . '/../utils/TaskAutomation.php';

// Client-portal endpoints -- everything here is scoped to $scope (the caller's
// customer_scope from requireClientAuth(), computed server-side, never trusted from the
// request). Covers: job list/detail with turnaround summary, quote/invoice PDF download,
// quote approve/decline with named-staff PIN verification and the checklist-fee upsell,
// and cancelling a checklist-fee request within its 15-minute window.
class PortalController {
    protected $pdo;
    protected $audit;
    protected $scope;

    public function __construct($pdo, $scope) {
        $this->pdo = $pdo;
        // Intentionally not $payload['user_id'] like the staff controllers: every caller here
        // is a client-portal session, which has no Burn Computers staff user_id to log -- this
        // will always evaluate to null, correctly. Who actually acted is captured in each
        // log() call's human-readable description (customer name / verified portal-staff PIN
        // holder), not this numeric column. See AuditLogger's user_id column semantics.
        $this->audit = new AuditLogger($pdo, $_SESSION['user_id'] ?? null);
        $this->scope = $scope;
    }

    // Fields a portal customer may self-edit -- deliberately excludes name, account_number,
    // customer_type, owner_customer_id, price_list_id, and notes, which stay staff-only.
    const ACCOUNT_EDITABLE_FIELDS = ['vat_number', 'company_registration_number', 'phone', 'billing_address', 'delivery_address'];
    const ACCOUNT_FIELD_LABELS = [
        'vat_number' => 'VAT Number',
        'company_registration_number' => 'Company Registration Number',
        'phone' => 'Phone',
        'billing_address' => 'Billing Address',
        'delivery_address' => 'Delivery Address',
    ];

    const MESSAGE_EDIT_WINDOW_SECONDS = 300;

    public function handle($sub, $id, $action, $method, $subId = null) {
        if ($sub === 'account' && !$id && $method === 'GET') return $this->getAccount();
        if ($sub === 'account' && !$id && $method === 'PUT') return $this->updateAccount();

        if ($sub === 'account-emails' && !$id && $method === 'GET') return $this->listAccountEmails();
        if ($sub === 'account-emails' && !$id && $method === 'POST') return $this->addAccountEmail();
        if ($sub === 'account-emails' && $id && $method === 'PUT') return $this->toggleAccountEmail($id);

        if ($sub === 'jobs' && !$id && $method === 'GET') return $this->listJobs();
        if ($sub === 'jobs' && $id && !$action && $method === 'GET') return $this->getJob($id);
        if ($sub === 'jobs' && $id && $action === 'checklist-fee-cancel' && $method === 'POST') return $this->cancelChecklistFee($id);
        if ($sub === 'jobs' && $id && $action === 'messages' && !$subId && $method === 'GET') return $this->listMessages($id);
        if ($sub === 'jobs' && $id && $action === 'messages' && !$subId && $method === 'POST') return $this->createMessage($id);
        if ($sub === 'jobs' && $id && $action === 'messages' && $subId && $method === 'PUT') return $this->updateMessage($id, $subId);

        if ($sub === 'staff' && !$id && $method === 'GET') return $this->listStaff();
        if ($sub === 'verify-staff' && !$id && $method === 'POST') return $this->verifyStaff();

        if ($sub === 'checklists' && !$id && $method === 'GET') return $this->listChecklists();
        if ($sub === 'checklists' && $id && $method === 'GET') return $this->getChecklist($id);

        if ($sub === 'invoices' && !$id && $method === 'GET') return $this->listInvoices();

        if ($sub === 'documents' && !$id && $method === 'GET') return $this->listDocuments();
        if ($sub === 'documents' && $id && $action === 'download' && $method === 'GET') return $this->downloadDocument($id);

        if ($sub === 'checklist-extras' && !$id && $method === 'GET') return $this->listChecklistExtras();
        if ($sub === 'checklist-extras' && !$id && $method === 'POST') return $this->createChecklistExtra();
        if ($sub === 'checklist-extras' && $id && $method === 'PUT') return $this->updateChecklistExtra($id);
        if ($sub === 'checklist-extras' && $id && $method === 'DELETE') return $this->deleteChecklistExtra($id);

        if ($sub === 'price-list' && !$id && $method === 'GET') return $this->getPriceList();

        if ($sub === 'bookings' && !$id && $method === 'GET') return $this->listBookings();
        if ($sub === 'bookings' && !$id && $method === 'POST') return $this->createBooking();
        if ($sub === 'bookings' && $id && $method === 'DELETE') return $this->cancelBooking($id);

        if ($sub === 'quotes' && !$id && $method === 'GET') return $this->listQuotes();
        if ($sub === 'quotes' && $id && $action === 'pdf' && $method === 'GET') return $this->quotePdf($id);
        if ($sub === 'quotes' && $id && $action === 'approve' && $method === 'POST') return $this->decideQuote($id, 'approved');
        if ($sub === 'quotes' && $id && $action === 'decline' && $method === 'POST') return $this->decideQuote($id, 'declined');

        if ($sub === 'invoices' && $id && $action === 'pdf' && $method === 'GET') return $this->invoicePdf($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function resolveAccountCustomerId($data) {
        $customerId = (int)(($data['customer_id'] ?? null) ?: $this->scope[0]);
        return in_array($customerId, $this->scope, true) ? $customerId : null;
    }

    private function getAccount() {
        $customerId = (int)($_GET['customer_id'] ?? $this->scope[0]);
        if (!in_array($customerId, $this->scope, true)) { http_response_code(403); echo Response::error('Not authorized', 403); return; }

        $stmt = $this->pdo->prepare("
            SELECT id, name, customer_type, vat_number, company_registration_number, phone, billing_address, delivery_address
            FROM customers WHERE id = ? AND deleted_at IS NULL
        ");
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) { http_response_code(404); echo Response::error('Not found', 404); return; }

        $emailStmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE customer_id = ? ORDER BY id");
        $emailStmt->execute([$customerId]);
        $customer['emails'] = $emailStmt->fetchAll(PDO::FETCH_ASSOC);

        echo Response::success($customer);
    }

    // Every change here notifies staff (audit_log already records the full pre-change row as
    // old_values via AuditLogger, which is also what CustomersController::restore() reads to
    // undo a mistake -- no separate history table needed).
    private function updateAccount() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $customerId = $this->resolveAccountCustomerId($data);
        if (!$customerId) { http_response_code(403); echo Response::error('Not authorized', 403); return; }

        $beforeStmt = $this->pdo->prepare("SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL");
        $beforeStmt->execute([$customerId]);
        $before = $beforeStmt->fetch(PDO::FETCH_ASSOC);
        if (!$before) { http_response_code(404); echo Response::error('Not found', 404); return; }

        $updates = [];
        foreach (self::ACCOUNT_EDITABLE_FIELDS as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field] === '' ? null : $data[$field];
        }
        if (!$updates) { echo Response::error('No fields to update', 400); return; }

        $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($updates)));
        $stmt = $this->pdo->prepare("UPDATE customers SET $set, updated_at = NOW() WHERE id = ?");
        $stmt->execute([...array_values($updates), $customerId]);

        $senderName = $this->currentPortalName();
        $this->audit->log('UPDATE', 'Customer', $customerId, $before, $updates, "Company details updated via client portal by {$senderName}");
        $this->notifyStaffOfAccountChange($before['name'], $senderName, $updates);

        $after = $this->pdo->prepare("
            SELECT id, name, customer_type, vat_number, company_registration_number, phone, billing_address, delivery_address
            FROM customers WHERE id = ?
        ");
        $after->execute([$customerId]);
        echo Response::success($after->fetch(PDO::FETCH_ASSOC), 'Details updated');
    }

    private function notifyStaffOfAccountChange($customerName, $senderName, $changeDescriptions) {
        $stmt = $this->pdo->prepare("SELECT email FROM users WHERE role = 'administrator' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute();
        $adminEmail = $stmt->fetch(PDO::FETCH_ASSOC)['email'] ?? null;
        if (!$adminEmail) return;

        $lines = [];
        foreach ($changeDescriptions as $field => $value) {
            $label = self::ACCOUNT_FIELD_LABELS[$field] ?? $field;
            $lines[] = $label . ': ' . ($value !== null && $value !== '' ? $value : '(cleared)');
        }
        $changesText = implode("\n", $lines);
        $changesHtml = implode('', array_map(fn($l) => '<li>' . htmlspecialchars($l) . '</li>', $lines));

        $subject = "Client portal: {$customerName} updated their company details";
        $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;'>"
            . "<p><strong>{$senderName}</strong> ({$customerName}) updated their company details via the client portal:</p>"
            . "<ul>{$changesHtml}</ul>"
            . "<p style='color:#666;font-size:13px;'>Previous values are saved -- see the customer's edit history in the staff app if this needs to be undone.</p></div>";
        $textBody = "{$senderName} ({$customerName}) updated their company details via the client portal:\n\n{$changesText}";

        $mailer = new Mailer();
        $mailer->send([$adminEmail], $subject, $htmlBody, $textBody);
    }

    private function listAccountEmails() {
        $customerId = (int)($_GET['customer_id'] ?? $this->scope[0]);
        if (!in_array($customerId, $this->scope, true)) { http_response_code(403); echo Response::error('Not authorized', 403); return; }
        $stmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE customer_id = ? ORDER BY id");
        $stmt->execute([$customerId]);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function addAccountEmail() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $customerId = $this->resolveAccountCustomerId($data);
        if (!$customerId) { http_response_code(403); echo Response::error('Not authorized', 403); return; }
        if (empty($data['email'])) { echo Response::error('Email is required', 400); return; }

        $stmt = $this->pdo->prepare("INSERT INTO customer_emails (customer_id, email, label, is_active) VALUES (?, ?, ?, 1)");
        $stmt->execute([$customerId, $data['email'], $data['label'] ?? null]);
        $emailId = $this->pdo->lastInsertId();

        $senderName = $this->currentPortalName();
        $this->audit->log('CREATE', 'CustomerEmail', $emailId, null, ['email' => $data['email']], "Email added via client portal by {$senderName}");
        $custStmt = $this->pdo->prepare("SELECT name FROM customers WHERE id = ?");
        $custStmt->execute([$customerId]);
        $this->notifyStaffOfAccountChange($custStmt->fetch(PDO::FETCH_ASSOC)['name'] ?? 'Customer', $senderName, ['email' => $data['email'] . ' (added)']);

        $getStmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE id = ?");
        $getStmt->execute([$emailId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Email added', 201);
    }

    private function toggleAccountEmail($emailId) {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $stmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE id = ?");
        $stmt->execute([$emailId]);
        $email = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$email || !in_array((int)$email['customer_id'], $this->scope, true)) {
            http_response_code(403); echo Response::error('Not authorized', 403); return;
        }
        $isActive = !empty($data['is_active']) ? 1 : 0;
        $this->pdo->prepare("UPDATE customer_emails SET is_active = ? WHERE id = ?")->execute([$isActive, $emailId]);

        $senderName = $this->currentPortalName();
        $this->audit->log('UPDATE', 'CustomerEmail', $emailId, ['is_active' => $email['is_active']], ['is_active' => $isActive],
            "Email " . ($isActive ? 'reactivated' : 'deactivated') . " via client portal by {$senderName}");
        $custStmt = $this->pdo->prepare("SELECT name FROM customers WHERE id = ?");
        $custStmt->execute([$email['customer_id']]);
        $this->notifyStaffOfAccountChange($custStmt->fetch(PDO::FETCH_ASSOC)['name'] ?? 'Customer', $senderName, [
            'email' => $email['email'] . ' (' . ($isActive ? 'reactivated' : 'deactivated') . ')'
        ]);

        echo Response::success(null, 'Email updated');
    }

    private function scopedPlaceholders() {
        return implode(',', array_fill(0, count($this->scope), '?'));
    }

    private function listJobs() {
        BookingConverter::convertDue($this->pdo);
        QuotesController::autoPublishOverdueRequotes($this->pdo);
        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("
            SELECT j.*, c.name as customer_name, d.brand as device_brand, d.model as device_model,
                   d.serial_number as device_serial_number,
                   (SELECT COUNT(*) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'staff' AND jm.is_internal = 0 AND jm.read_by_customer = 0 AND jm.deleted_at IS NULL) as unread_messages,
                   (SELECT MIN(id) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'staff' AND jm.is_internal = 0 AND jm.read_by_customer = 0 AND jm.deleted_at IS NULL) as first_unread_message_id,
                   (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'in-progress') as in_progress_since,
                   (SELECT decided_by FROM quotes q WHERE q.job_id = j.id AND q.status = 'approved' AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_by,
                   (SELECT decided_at FROM quotes q WHERE q.job_id = j.id AND q.status = 'approved' AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_at
            FROM jobs j
            LEFT JOIN customers c ON j.customer_id = c.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE j.customer_id IN ($ph) AND j.deleted_at IS NULL
            ORDER BY j.intake_date DESC, j.id DESC
        ");
        $stmt->execute($this->scope);
        echo Response::success(PermissionFilter::redactInternalNotes($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    // Returns the job row (with customer_id) if it's in scope, else null (and already
    // echoes a 403/404 response) -- callers should `return` immediately when this is null.
    private function loadScopedJob($jobId) {
        $stmt = $this->pdo->prepare("SELECT * FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return null; }
        if (!in_array((int)$job['customer_id'], $this->scope, true)) {
            http_response_code(403);
            echo Response::error('Not authorized to view this job', 403);
            return null;
        }
        return $job;
    }

    private function getJob($jobId) {
        $job = $this->loadScopedJob($jobId);
        if (!$job) return;
        QuotesController::autoPublishOverdueRequotes($this->pdo);

        $dStmt = $this->pdo->prepare("
            SELECT j.*, c.name as customer_name, d.brand as device_brand, d.model as device_model,
                   d.serial_number as device_serial_number,
                   (SELECT COUNT(*) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'staff' AND jm.is_internal = 0 AND jm.read_by_customer = 0 AND jm.deleted_at IS NULL) as unread_messages,
                   (SELECT MIN(id) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'staff' AND jm.is_internal = 0 AND jm.read_by_customer = 0 AND jm.deleted_at IS NULL) as first_unread_message_id,
                   (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'in-progress') as in_progress_since,
                   (SELECT decided_by FROM quotes q WHERE q.job_id = j.id AND q.status = 'approved' AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_by,
                   (SELECT decided_at FROM quotes q WHERE q.job_id = j.id AND q.status = 'approved' AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_at
            FROM jobs j LEFT JOIN customers c ON j.customer_id = c.id LEFT JOIN devices d ON j.device_id = d.id
            WHERE j.id = ?
        ");
        $dStmt->execute([$jobId]);
        $job = $dStmt->fetch(PDO::FETCH_ASSOC);
        $job['turnaround'] = Turnaround::forJob($this->pdo, $job);

        // Quotes are only visible to client if they are NOT draft (is_draft = 0 / status != 'draft')
        // AND 15 minutes have passed since saved (publish_at <= NOW()).
        $qStmt = $this->pdo->prepare("
            SELECT * FROM quotes
            WHERE job_id = ?
              AND (is_draft = 0 OR is_draft IS NULL)
              AND status != 'draft'
              AND (publish_at IS NULL OR publish_at <= NOW())
              AND deleted_at IS NULL
            ORDER BY created_at DESC
        ");
        $qStmt->execute([$jobId]);
        $quotes = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        // Ensure status displays as pending_approval for any published quote
        foreach ($quotes as &$q) {
            if ($q['status'] === 'draft' || empty($q['status'])) {
                $q['status'] = 'pending_approval';
            }
        }
        unset($q);
        $job['quotes'] = PermissionFilter::redactInternalNotes($quotes);

        $iStmt = $this->pdo->prepare("SELECT * FROM invoices WHERE job_id = ? AND deleted_at IS NULL ORDER BY created_at DESC");
        $iStmt->execute([$jobId]);
        $job['invoices'] = PermissionFilter::redactInternalNotes($iStmt->fetchAll(PDO::FETCH_ASSOC));

        $job = PermissionFilter::redactInternalNotes($job);
        echo Response::success($job);
    }

    private function listStaff() {
        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("SELECT id, customer_id, name, is_admin FROM portal_staff WHERE customer_id IN ($ph) AND deleted_at IS NULL ORDER BY name");
        $stmt->execute($this->scope);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function verifyStaff() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $name = trim($data['name'] ?? '');
        $pin = trim($data['pin'] ?? '');

        if (!$name || !$pin) {
            echo Response::error('Staff name and PIN are required', 400);
            return;
        }

        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("SELECT id, customer_id, name, is_admin FROM portal_staff WHERE customer_id IN ($ph) AND name = ? AND pin = ? AND deleted_at IS NULL");
        $stmt->execute([...$this->scope, $name, $pin]);
        $staff = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$staff) {
            http_response_code(401);
            echo Response::error('Incorrect PIN for selected staff member', 401);
            return;
        }

        echo Response::success($staff, 'Staff PIN verified');
    }

    private function listQuotes() {
        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("
            SELECT q.*, j.job_number, j.stock_code, d.brand as device_brand, d.model as device_model
            FROM quotes q
            LEFT JOIN jobs j ON q.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE q.customer_id IN ($ph)
              AND (q.is_draft = 0 OR q.is_draft IS NULL)
              AND q.status != 'draft'
              AND (q.publish_at IS NULL OR q.publish_at <= NOW())
              AND q.deleted_at IS NULL
            ORDER BY q.created_at DESC, q.id DESC
        ");
        $stmt->execute($this->scope);
        $quotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($quotes as &$q) {
            if ($q['status'] === 'draft' || empty($q['status'])) {
                $q['status'] = 'pending_approval';
            }
        }
        unset($q);

        echo Response::success(PermissionFilter::redactInternalNotes($quotes));
    }

    private function listChecklists() {
        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("
            SELECT cl.id, cl.checklist_number, cl.ref_code, cl.stock_number, cl.brand, cl.model,
                   cl.serial, cl.status, cl.created_at, cl.job_id, j.job_number, cl.raw_json
            FROM checklists cl
            LEFT JOIN jobs j ON cl.job_id = j.id
            WHERE cl.customer_id IN ($ph) AND cl.deleted_at IS NULL
            ORDER BY cl.created_at DESC
        ");
        $stmt->execute($this->scope);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Summarize issues found (excluding the standard checklist diagnostic fee line) so the
        // portal can show a quick "issues found" indicator without exposing full raw scan data.
        foreach ($rows as &$row) {
            $issueCount = 0;
            if ($row['raw_json']) {
                $raw = json_decode($row['raw_json'], true);
                $notes = $raw['issueNotes'] ?? $raw['issues'] ?? [];
                foreach ($notes as $note) {
                    if (($note['item'] ?? '') !== 'Checklist') $issueCount++;
                }
            }
            $row['issues_found'] = $issueCount;
            unset($row['raw_json']);
        }
        unset($row);

        echo Response::success($rows);
    }

    // Full test detail for one checklist (specs, pass/fail items, issues, storage/RAM tables) --
    // reuses ChecklistsController's own parsing (BurnSpec field-name normalization) rather than
    // duplicating it, since the shape the portal needs to render is identical to the staff view.
    private function getChecklist($id) {
        require_once __DIR__ . '/ChecklistsController.php';
        require_once __DIR__ . '/../utils/IssueTranslator.php';
        $checklist = (new ChecklistsController($this->pdo))->getChecklistById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!in_array((int)$checklist['customer_id'], $this->scope, true)) {
            http_response_code(403);
            echo Response::error('Not authorized to view this checklist', 403);
            return;
        }
        unset($checklist['created_by_name']); // internal staff attribution, not customer-facing

        // See IssueTranslator::shouldApply() -- adds a short customer_label per issue without
        // touching the underlying item/note, which the staff edit form still reads/writes as-is.
        if (IssueTranslator::shouldApply($checklist['customer_id'], $checklist['checklist_number'])) {
            if (!empty($checklist['parsed']['issues'])) {
                foreach ($checklist['parsed']['issues'] as &$issue) {
                    if (is_array($issue) && strcasecmp(trim((string)($issue['item'] ?? '')), 'Checklist') !== 0) {
                        $issue['customer_label'] = IssueTranslator::translate($issue['item'] ?? '', $issue['note'] ?? '');
                    }
                }
                unset($issue);
            }

            // Strips raw "V3: ..." internal fields out of the customer-visible checklist item
            // list; a genuine "Not Economical to Repair" verdict among them is promoted into
            // the issues list instead, as a proper Rough Estimated Quotes line.
            $filtered = IssueTranslator::filterChecklistDataForCustomer($checklist['parsed']['checklist_items'] ?? []);
            $checklist['parsed']['checklist_items'] = $filtered['items'];
            if ($filtered['extra_issues']) {
                $checklist['parsed']['issues'] = array_merge($checklist['parsed']['issues'] ?? [], $filtered['extra_issues']);
            }
        }

        echo Response::success($checklist);
    }

    // "Page 2 / Page 3" supplemental checklist data (Non-Repairs / Presumed Returned) --
    // fully editable by the portal customer, scoped to their own customer_id like everything
    // else here. Currently only Cool_Ninja has data (one-time import from their existing
    // paper/HTML tracking), but the mechanism itself isn't customer-specific.
    private function listChecklistExtras() {
        $category = $_GET['category'] ?? null;
        $ph = $this->scopedPlaceholders();
        $sql = "SELECT * FROM checklist_supplemental_items WHERE customer_id IN ($ph) AND deleted_at IS NULL";
        $params = $this->scope;
        if ($category) {
            $sql .= " AND category = ?";
            $params[] = $category;
        }
        $sql .= " ORDER BY created_at DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function createChecklistExtra() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $category = $data['category'] ?? null;
        if (!in_array($category, ['non_repair', 'presumed_returned'], true)) {
            echo Response::error('category must be non_repair or presumed_returned', 400);
            return;
        }
        // A portal account with multiple linked customers (e.g. Cool_Ninja's branches) must
        // pick which of their own customer_ids this entry belongs to -- default to the first
        // (their own account) if not specified, but never trust an out-of-scope id.
        $customerId = (int)($data['customer_id'] ?? $this->scope[0]);
        if (!in_array($customerId, $this->scope, true)) {
            echo Response::error('Not authorized for that customer', 403);
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO checklist_supplemental_items
                (customer_id, category, ref_code, stock_code, description, serial, issue, quote)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $customerId, $category,
            $data['ref_code'] ?? null, $data['stock_code'] ?? null, $data['description'] ?? null,
            $data['serial'] ?? null, $data['issue'] ?? null,
            ($data['quote'] === '' || $data['quote'] === null) ? null : $data['quote'],
        ]);

        $id = $this->pdo->lastInsertId();
        $row = $this->pdo->prepare("SELECT * FROM checklist_supplemental_items WHERE id = ?");
        $row->execute([$id]);
        http_response_code(201);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Created', 201);
    }

    private function loadScopedExtra($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM checklist_supplemental_items WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); echo Response::error('Not found', 404); return null; }
        if (!in_array((int)$row['customer_id'], $this->scope, true)) {
            http_response_code(403);
            echo Response::error('Not authorized', 403);
            return null;
        }
        return $row;
    }

    private function updateChecklistExtra($id) {
        if (!$this->loadScopedExtra($id)) return;
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $allowed = ['ref_code', 'stock_code', 'description', 'serial', 'issue', 'quote'];
        $updates = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (!$updates) { echo Response::error('No fields to update', 400); return; }

        $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($updates)));
        $stmt = $this->pdo->prepare("UPDATE checklist_supplemental_items SET $set, updated_at = NOW() WHERE id = ?");
        $stmt->execute([...array_values($updates), $id]);

        $row = $this->pdo->prepare("SELECT * FROM checklist_supplemental_items WHERE id = ?");
        $row->execute([$id]);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Updated');
    }

    private function deleteChecklistExtra($id) {
        if (!$this->loadScopedExtra($id)) return;
        $this->pdo->prepare("UPDATE checklist_supplemental_items SET deleted_at = NOW() WHERE id = ?")->execute([$id]);
        echo Response::success(null, 'Deleted');
    }

    // Resolves the effective price list for this portal account's primary customer (scope[0])
    // -- falls back to the default list if that customer has none explicitly assigned -- and
    // returns the same nested tree shape the admin tree editor uses, read-only.
    private function getPriceList() {
        require_once __DIR__ . '/PriceListsController.php';

        $custStmt = $this->pdo->prepare("SELECT price_list_id FROM customers WHERE id = ?");
        $custStmt->execute([$this->scope[0]]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC);

        $priceListId = $customer['price_list_id'] ?? null;
        if (!$priceListId) {
            $defaultStmt = $this->pdo->query("SELECT id FROM price_lists WHERE is_default = 1 AND deleted_at IS NULL LIMIT 1");
            $default = $defaultStmt->fetch(PDO::FETCH_ASSOC);
            $priceListId = $default['id'] ?? null;
        }

        if (!$priceListId) {
            echo Response::success(['name' => null, 'tree' => []]);
            return;
        }

        $nameStmt = $this->pdo->prepare("SELECT name FROM price_lists WHERE id = ? AND deleted_at IS NULL");
        $nameStmt->execute([$priceListId]);
        $list = $nameStmt->fetch(PDO::FETCH_ASSOC);

        echo Response::success([
            'name' => $list['name'] ?? null,
            'tree' => PriceListsController::buildTree($this->pdo, $priceListId),
        ]);
    }

    // Active (still-pending, cancellable) bookings for this portal account -- also the entry
    // point that converts any booking whose 1-hour hold already expired, so the countdown row
    // disappears and (once staff or the customer next loads jobs) the new job shows up.
    private function listBookings() {
        BookingConverter::convertDue($this->pdo);
        $ph = $this->scopedPlaceholders();
        // seconds_remaining is computed server-side (TIMESTAMPDIFF against the DB's own NOW())
        // rather than sent as a raw convert_at timestamp for the frontend to parse -- avoids
        // any ambiguity from server/DB timezone when the browser turns it back into a Date.
        $stmt = $this->pdo->prepare("
            SELECT *, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), convert_at)) as seconds_remaining
            FROM price_list_bookings
            WHERE customer_id IN ($ph) AND status = 'pending'
            ORDER BY created_at DESC
        ");
        $stmt->execute($this->scope);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // "Please Collect for Repair" -- starts the 1-hour hold. item_type/stock_code are
    // customer-entered (Cash Crusaders and similar pawn-shop accounts track their own stock
    // codes); price_min/max/notes are carried over from the questionnaire outcome node the
    // customer was looking at, purely for display on the pending-booking row and the job's
    // auto-generated intake note -- not re-validated against price_tree_nodes server-side,
    // since it's only ever a rough estimate anyway.
    private function createBooking() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $itemType = trim($data['item_type'] ?? '');
        $stockCode = trim($data['stock_code'] ?? '');
        if ($itemType === '' || $stockCode === '') {
            echo Response::error('Item type and stock code are required', 400);
            return;
        }
        $customerId = (int)($data['customer_id'] ?? $this->scope[0]);
        if (!in_array($customerId, $this->scope, true)) {
            echo Response::error('Not authorized for that customer', 403);
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO price_list_bookings
                (customer_id, item_type, stock_code, price_min, price_max, outcome_notes, status, convert_at)
            VALUES (?, ?, ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 1 HOUR))
        ");
        $stmt->execute([
            $customerId, $itemType, $stockCode,
            ($data['price_min'] ?? '') === '' ? null : $data['price_min'],
            ($data['price_max'] ?? '') === '' ? null : $data['price_max'],
            $data['outcome_notes'] ?? null,
        ]);
        $id = $this->pdo->lastInsertId();

        $senderName = $this->currentPortalName();
        $this->audit->log('CREATE', 'PriceListBooking', $id, null,
            ['item_type' => $itemType, 'stock_code' => $stockCode],
            "Collection booking started via client portal by {$senderName}");

        $row = $this->pdo->prepare("SELECT * FROM price_list_bookings WHERE id = ?");
        $row->execute([$id]);
        http_response_code(201);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Booking started', 201);
    }

    // Only while still pending -- once BookingConverter has turned it into a job (the 1-hour
    // window passed), there's nothing left here to cancel; the customer cancels/declines the
    // job or quote itself instead, same as any other job.
    private function cancelBooking($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM price_list_bookings WHERE id = ?");
        $stmt->execute([$id]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking || !in_array((int)$booking['customer_id'], $this->scope, true)) {
            http_response_code(404); echo Response::error('Booking not found', 404); return;
        }
        if ($booking['status'] !== 'pending') {
            echo Response::error('This booking can no longer be cancelled', 409);
            return;
        }

        $this->pdo->prepare("UPDATE price_list_bookings SET status = 'cancelled' WHERE id = ?")->execute([$id]);
        $senderName = $this->currentPortalName();
        $this->audit->log('CANCEL', 'PriceListBooking', $id, null, null, "Collection booking cancelled via client portal by {$senderName}");
        echo Response::success(null, 'Booking cancelled');
    }

    private function loadScopedQuote($quoteId) {
        $stmt = $this->pdo->prepare("SELECT * FROM quotes WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) { http_response_code(404); echo Response::error('Quote not found', 404); return null; }
        if (!in_array((int)$quote['customer_id'], $this->scope, true)) {
            http_response_code(403);
            echo Response::error('Not authorized to view this quote', 403);
            return null;
        }
        return $quote;
    }

    private function quotePdf($quoteId) {
        $quote = $this->loadScopedQuote($quoteId);
        if (!$quote) return;
        $stmt = $this->pdo->prepare("
            SELECT q.*,
                   CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN CONCAT(owner.name, ' (Branch: ', c.name, ')') ELSE c.name END as customer_name,
                   CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.phone ELSE c.phone END as customer_phone,
                   d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number,
                   j.stock_code,
                   j.customer_complaint as job_customer_complaint, j.shop_recommendation as job_shop_recommendation, j.result as job_result
            FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id
            LEFT JOIN customers owner ON c.owner_customer_id = owner.id
            LEFT JOIN jobs j ON q.job_id = j.id LEFT JOIN devices d ON j.device_id = d.id
            WHERE q.id = ?
        ");
        $stmt->execute([$quoteId]);
        $full = $stmt->fetch(PDO::FETCH_ASSOC);
        $lineItems = json_decode($full['line_items_json'], true);
        $pdfBytes = DocumentRenderer::pdf($full, $lineItems, 'quote');
        $this->streamPdf($pdfBytes, DocumentRenderer::pdfFilename($full, 'quote'));
    }

    // Excludes nothing by status (unlike quotes, which hide 'draft') -- an invoice only ever
    // exists once staff have actually issued it, so every row here is already customer-facing.
    private function listInvoices() {
        $ph = $this->scopedPlaceholders();
        $stmt = $this->pdo->prepare("
            SELECT i.*, j.job_number, j.stock_code
            FROM invoices i
            LEFT JOIN jobs j ON i.job_id = j.id
            WHERE i.customer_id IN ($ph) AND i.deleted_at IS NULL
            ORDER BY i.invoice_date DESC, i.id DESC
        ");
        $stmt->execute($this->scope);
        echo Response::success(PermissionFilter::redactInternalNotes($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    // Scoped strictly to $this->scope (server-computed customer_scope, never trusted from
    // the request) -- this IS the client-portal sandbox for documents. No OneDrive link or
    // browsing UI is ever exposed to the client; they only ever see this flat, filtered list.
    private function listDocuments() {
        $ph = $this->scopedPlaceholders();
        $params = $this->scope;
        $jobFilter = '';
        if (!empty($_GET['job_id'])) {
            $jobFilter = ' AND d.job_id = ?';
            $params[] = $_GET['job_id'];
        }
        $stmt = $this->pdo->prepare("
            SELECT d.id, d.job_id, d.original_filename, d.category, d.uploaded_at, j.job_number
            FROM documents d
            LEFT JOIN jobs j ON d.job_id = j.id
            WHERE d.customer_id IN ($ph) AND d.deleted_at IS NULL $jobFilter
            ORDER BY d.uploaded_at DESC
        ");
        $stmt->execute($params);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // 404s (not 403) for a document outside scope -- matches loadScopedJob/loadScopedQuote
    // elsewhere in this file, so a guessed document ID can't be distinguished from one that
    // doesn't exist at all.
    private function downloadDocument($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM documents WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !in_array((int)$doc['customer_id'], $this->scope, true)) {
            http_response_code(404);
            echo Response::error('Document not found', 404);
            return;
        }

        try {
            $bytes = (new OneDriveClient($this->pdo))->downloadFile($doc['onedrive_item_id']);
        } catch (Exception $e) {
            http_response_code(502);
            echo Response::error('OneDrive error: ' . $e->getMessage(), 502);
            return;
        }

        header('Content-Type: ' . ($doc['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $doc['original_filename']) . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
    }

    private function invoicePdf($invoiceId) {
        $stmt = $this->pdo->prepare("SELECT * FROM invoices WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) { http_response_code(404); echo Response::error('Invoice not found', 404); return; }
        if (!in_array((int)$invoice['customer_id'], $this->scope, true)) {
            http_response_code(403);
            echo Response::error('Not authorized to view this invoice', 403);
            return;
        }
        $stmt = $this->pdo->prepare("
            SELECT i.*,
                   CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN CONCAT(owner.name, ' (Branch: ', c.name, ')') ELSE c.name END as customer_name,
                   CASE WHEN c.use_owner_info_on_documents = 1 AND owner.id IS NOT NULL THEN owner.phone ELSE c.phone END as customer_phone,
                   d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number,
                   j.stock_code,
                   j.customer_complaint as job_customer_complaint, j.shop_recommendation as job_shop_recommendation, j.result as job_result
            FROM invoices i LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN customers owner ON c.owner_customer_id = owner.id
            LEFT JOIN jobs j ON i.job_id = j.id LEFT JOIN devices d ON j.device_id = d.id
            WHERE i.id = ?
        ");
        $stmt->execute([$invoiceId]);
        $full = $stmt->fetch(PDO::FETCH_ASSOC);
        $lineItems = json_decode($full['line_items_json'], true);
        $pdfBytes = DocumentRenderer::pdf($full, $lineItems, 'invoice');
        $this->streamPdf($pdfBytes, DocumentRenderer::pdfFilename($full, 'invoice'));
    }

    private function streamPdf($bytes, $filename) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    // Approve/decline a quote. Requires the named staff member (from that customer's
    // portal_staff) + their PIN -- wrong PIN blocks the change and nothing is logged as a
    // decision; correct PIN records who approved/declined into audit_log. Also handles the
    // optional checklist-fee upsell in the same request (see plan: the fee is independent of
    // whether the *repair* quote itself is approved).
    private function decideQuote($quoteId, $decision) {
        $quote = $this->loadScopedQuote($quoteId);
        if (!$quote) return;

        // 'draft' deliberately excluded -- staff hasn't reviewed/sent it yet, so it must never
        // be decidable even via a direct API call with a guessed/leaked quote id.
        if (!in_array($quote['status'], ['pending_approval', 'sent'])) {
            http_response_code(409);
            echo Response::error($quote['status'] === 'draft' ? 'This quote is not ready yet' : 'This quote has already been ' . $quote['status'], 409);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty($data['staff_name']) || empty($data['pin'])) {
            echo Response::error('Staff name and PIN are required', 400);
            return;
        }

        $staffController = new PortalStaffController($this->pdo);
        $staff = $staffController->verifyPin($quote['customer_id'], $data['staff_name'], $data['pin']);
        if (!$staff) {
            // Previously a wrong PIN left zero trace anywhere -- from staff's side this was
            // indistinguishable from the client never having attempted a decision at all
            // (found 2026-08-12 while checking why a Cash Crusaders Fichardtpark re-quote
            // still showed unapproved). Log the attempt so it at least shows up against the
            // quote, even though it can't be treated as an actual decision.
            $this->audit->log(
                'DECISION_PIN_FAILED', 'Quote', $quoteId, null,
                ['attempted_name' => $data['staff_name'], 'attempted_decision' => $decision],
                "Failed {$decision} attempt on quote {$quote['quote_number']} via client portal -- incorrect PIN for \"{$data['staff_name']}\" (customer #{$quote['customer_id']})"
            );
            http_response_code(401);
            echo Response::error('Incorrect PIN for that staff member', 401);
            return;
        }

        // Multi-option quote (2+ repair bundles) has no total until one is picked.
        if ($decision === 'approved' && $quote['total_amount'] === null) {
            if (empty($data['selected_option_number'])) {
                echo Response::error('This quote has multiple options -- please choose one before approving', 400);
                return;
            }
            $error = (new QuotesController($this->pdo))->resolveSelectedOption($quoteId, $data['selected_option_number']);
            if ($error) { echo Response::error($error, 400); return; }
            $quote = $this->loadScopedQuote($quoteId);
        }

        $updates = ['status' => $decision];
        if ($decision === 'declined') $updates['declined_reason'] = $data['reason'] ?? null;
        // Just name + role, no customer name -- the customer is already shown elsewhere on
        // the same row/card wherever this is displayed, so repeating it here is redundant
        // (user's call 2026-08-10, e.g. "Pieter (admin)" not "Acme Corp (client portal)").
        $decidedBy = "{$staff['name']} (" . (!empty($staff['is_admin']) ? 'admin' : 'staff') . ")";
        // is_draft forced to 0 -- mirrors QuotesController::approveQuote()/convertToInvoice().
        // This gate only reaches here from 'pending_approval'/'sent' (never 'draft'), so
        // is_draft should already be 0, but forcing it removes any dependency on that holding
        // true upstream and matches the staff-side approval, which does the same defensively.
        $this->pdo->prepare("UPDATE quotes SET status = ?, declined_reason = ?, decided_at = NOW(), decided_by = ?, is_draft = 0 WHERE id = ?")
            ->execute([$decision, $updates['declined_reason'] ?? null, $decidedBy, $quoteId]);

        $this->audit->log(
            strtoupper($decision), 'Quote', $quoteId, ['status' => $quote['status']], ['status' => $decision],
            "Quote {$decision} via client portal by {$staff['name']} (customer #{$quote['customer_id']})"
        );

        // Sync linked job status, same as QuotesController::approveQuote() does for a
        // staff-side approval -- confirmed missing here 2026-08-10: a portal approval
        // updated the quote but left the job stuck at its old status (e.g.
        // pending_approval) indefinitely, with nothing in the UI showing the customer had
        // actually approved. Only on 'approved' -- a decline shouldn't advance the job.
        // Goes straight to 'in-progress' (not 'approved_admin') so the day counter starts
        // immediately -- user's call 2026-08-10.
        if ($decision === 'approved' && !empty($quote['job_id'])) {
            $this->syncJobStatus((int)$quote['job_id'], 'in-progress');
            TaskAutomation::ensureJobApprovedTask($this->pdo, (int)$quote['job_id']);
        }

        // A decline needs to move the job off "please re-approve" too -- otherwise the
        // re-approval popup on the portal dashboard (which fires on that exact status) would
        // never stop appearing even though the client already said no. That's a narrower case
        // than a full decline though -- it's the client saying no to one newly-found extra
        // item on a job whose original scope they already approved and is under way, so it
        // goes back to 'diagnosis' for staff to reassess, not to a cancelled state. Any other
        // decline (the client saying no to the job itself) moves the job to "Cancelled --
        // Please Return" (2026-08-13) so it's visibly off the active-work list until the
        // device is actually collected.
        if ($decision === 'declined' && !empty($quote['job_id'])) {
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

        // Checklist-fee upsell -- independent of the repair-quote decision itself.
        $checklistFeeRequested = false;
        if (!empty($data['checklist_fee_requested']) && $quote['job_id']) {
            $checklistFeeRequested = true;
            $preFeeStmt = $this->pdo->prepare("SELECT status FROM jobs WHERE id = ?");
            $preFeeStmt->execute([$quote['job_id']]);
            $statusBeforeFee = $preFeeStmt->fetchColumn();
            $feeUpdateStmt = $this->pdo->prepare("UPDATE jobs SET checklist_fee_status = 'requested', checklist_fee_requested_at = NOW(), status = 'preparing_checklist' WHERE id = ? AND checklist_fee_status IS NULL");
            $feeUpdateStmt->execute([$quote['job_id']]);
            // Keep job_status_history (and therefore "time in current status") accurate --
            // only log a transition if the status actually changed (guarded by the AND
            // checklist_fee_status IS NULL above, so a re-request doesn't double-log).
            if ($feeUpdateStmt->rowCount() > 0 && $statusBeforeFee !== 'preparing_checklist') {
                $this->pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, 'preparing_checklist')")
                    ->execute([$quote['job_id'], $statusBeforeFee]);
            }
            $this->audit->log('CHECKLIST_FEE_REQUESTED', 'Job', $quote['job_id'], null, null,
                "Diagnostic checklist fee requested via portal by {$staff['name']}");
        }

        // Send email notification to bow@burncomputers.co.za
        $this->notifyDecisionByEmail($quoteId, $decision, $staff['name'], $updates['declined_reason'] ?? null, $checklistFeeRequested);

        $updated = $this->pdo->prepare("SELECT * FROM quotes WHERE id = ?");
        $updated->execute([$quoteId]);
        echo Response::success(PermissionFilter::redactInternalNotes($updated->fetch(PDO::FETCH_ASSOC)), "Quote {$decision}");
    }

    // Mirrors QuotesController::syncJobStatus() -- duplicated rather than shared, matching
    // this codebase's existing convention (notifyDecisionByEmail() is likewise duplicated
    // between the two controllers rather than extracted).
    private function syncJobStatus(int $jobId, string $newStatus) {
        $nonOverridableStatuses = ['preparing_checklist', 'ready_for_collection', 'unclaimed', 'returned', 'completed', 'invoiced', 'paid', 'void', 'cancelled_please_return', 'cancelled_shop'];
        $stmt = $this->pdo->prepare("SELECT status FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return;
        if (in_array($job['status'], $nonOverridableStatuses, true)) return;
        $this->pdo->prepare("UPDATE jobs SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, $jobId]);
        $this->pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, ?)")
            ->execute([$jobId, $job['status'], $newStatus]);
    }

    private function notifyDecisionByEmail($quoteId, $decision, $staffName, $reason = null, $checklistFeeRequested = false) {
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
            $totalFmt = 'R ' . number_format((float)$info['total_amount'], 2);
            $statusColor = $decision === 'approved' ? '#16a34a' : '#dc2626';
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

            $checklistFeeRow = $checklistFeeRequested
                ? "<p style='color:#2563eb;font-weight:bold;margin-top: 12px;'>✓ Diagnostic Checklist Fee (R100) Requested</p>"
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
        A quote has been <strong>{$decision}</strong> via the Client Portal.
    </p>
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 14px;">
        <tr><td style="padding: 6px 0; color: #666; width: 140px;"><strong>Stock Code:</strong></td><td style="padding: 6px 0; font-weight: bold;">{$stockCode}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Job Number:</strong></td><td style="padding: 6px 0;">{$info['job_number']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Quote Number:</strong></td><td style="padding: 6px 0;">{$info['quote_number']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Device:</strong></td><td style="padding: 6px 0;">{$deviceLine}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Customer Name:</strong></td><td style="padding: 6px 0;">{$info['customer_name']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Customer Phone:</strong></td><td style="padding: 6px 0;">{$info['customer_phone']}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Action Performed By:</strong></td><td style="padding: 6px 0;">{$staffName}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;"><strong>Quote Total:</strong></td><td style="padding: 6px 0; font-weight: bold; color: #111827;">{$totalFmt}</td></tr>
    </table>
    {$complaintRow}
    {$recommendationRow}
    {$reasonRow}
    {$checklistFeeRow}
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
                . "Action By: {$staffName}\n"
                . "Quote Total: {$totalFmt}\n"
                . (!empty($info['customer_complaint']) ? "Complaint: {$info['customer_complaint']}\n" : "")
                . (!empty($info['shop_recommendation']) ? "Repair Recommendation: {$info['shop_recommendation']}\n" : "")
                . ($reason ? "Reason: {$reason}\n" : "")
                . ($checklistFeeRequested ? "Diagnostic Checklist Fee Requested\n" : "");

            $mailer = new Mailer();
            $mailer->send(['bow@burncomputers.co.za'], $subject, $htmlBody, $textBody);
        } catch (\Throwable $e) {
            error_log("Failed to send decision notification email to bow@burncomputers.co.za: " . $e->getMessage());
        }
    }

    // Only allowed within 15 minutes of the original request -- after that the fee is
    // locked in (no cron/background job needed; this is enforced statelessly at write-time
    // on the cancel action itself, not by anything that has to "fire" at the deadline).
    private function cancelChecklistFee($jobId) {
        $job = $this->loadScopedJob($jobId);
        if (!$job) return;

        if ($job['checklist_fee_status'] !== 'requested') {
            echo Response::error('No pending checklist-fee request on this job', 400);
            return;
        }

        $requestedAt = strtotime($job['checklist_fee_requested_at']);
        if (time() - $requestedAt > 15 * 60) {
            http_response_code(409);
            echo Response::error('The 15-minute cancellation window has passed', 409);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty($data['staff_name']) || empty($data['pin'])) {
            echo Response::error('Staff name and PIN are required', 400);
            return;
        }
        $staffController = new PortalStaffController($this->pdo);
        $staff = $staffController->verifyPin($job['customer_id'], $data['staff_name'], $data['pin']);
        if (!$staff) {
            http_response_code(401);
            echo Response::error('Incorrect PIN for that staff member', 401);
            return;
        }

        // Reverts to 'diagnosis' (not the old 'intake') -- Being Diagnosed is the first step a
        // job sits in now, so that's the correct "back to square one" state once the checklist
        // fee request that had moved it along is cancelled.
        $this->pdo->prepare("UPDATE jobs SET checklist_fee_status = 'cancelled', status = 'diagnosis' WHERE id = ?")->execute([$jobId]);
        if ($job['status'] !== 'diagnosis') {
            $this->pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, 'diagnosis')")
                ->execute([$jobId, $job['status']]);
        }
        $this->audit->log('CHECKLIST_FEE_CANCELLED', 'Job', $jobId, null, null,
            "Diagnostic checklist fee request cancelled via portal by {$staff['name']}");

        echo Response::success(null, 'Checklist fee request cancelled');
    }

    // The logged-in portal account's own customer name (scope[0] is always the account's own
    // customer_id -- branches get appended after it in requireClientAuth()) -- used as the
    // message sender's display name.
    private function currentPortalName() {
        $stmt = $this->pdo->prepare("SELECT name FROM customers WHERE id = ?");
        $stmt->execute([$this->scope[0]]);
        return $stmt->fetch(PDO::FETCH_ASSOC)['name'] ?? 'Customer';
    }

    // Portal never sees internal (staff-only) notes.
    private function listMessages($jobId) {
        $job = $this->loadScopedJob($jobId);
        if (!$job) return;

        $stmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE job_id = ? AND is_internal = 0 AND deleted_at IS NULL ORDER BY created_at ASC");
        $stmt->execute([$jobId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->pdo->prepare("UPDATE job_messages SET read_by_customer = 1 WHERE job_id = ? AND sender_type = 'staff' AND read_by_customer = 0")
            ->execute([$jobId]);

        echo Response::success($messages);
    }

    private function createMessage($jobId) {
        $job = $this->loadScopedJob($jobId);
        if (!$job) return;

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['message'] ?? ''))) {
            echo Response::error('Message text is required', 400);
            return;
        }
        $senderName = $this->currentPortalName();

        $stmt = $this->pdo->prepare("
            INSERT INTO job_messages (job_id, sender_type, sender_name, message, is_internal, read_by_staff, read_by_customer)
            VALUES (?, 'customer', ?, ?, 0, 0, 1)
        ");
        $stmt->execute([$jobId, $senderName, trim($data['message'])]);
        $messageId = $this->pdo->lastInsertId();

        $this->audit->log('MESSAGE_SENT', 'Job', $jobId, null, null, "Message sent via client portal by {$senderName}");
        $this->notifyStaff($job, $senderName, trim($data['message']));

        $getStmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ?");
        $getStmt->execute([$messageId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Message sent', 201);
    }

    // Mirrors JobMessagesController::update() on the staff side -- same 5-minute window,
    // same "only your own side of the conversation" restriction.
    private function updateMessage($jobId, $messageId) {
        $job = $this->loadScopedJob($jobId);
        if (!$job) return;

        $stmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ? AND job_id = ? AND deleted_at IS NULL");
        $stmt->execute([$messageId, $jobId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) { http_response_code(404); echo Response::error('Message not found', 404); return; }
        if ($message['sender_type'] !== 'customer') {
            http_response_code(403);
            echo Response::error('Only your own messages can be edited', 403);
            return;
        }
        if (time() - strtotime($message['created_at']) > self::MESSAGE_EDIT_WINDOW_SECONDS) {
            http_response_code(403);
            echo Response::error('Messages can only be edited within 5 minutes of sending', 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['message'] ?? ''))) {
            echo Response::error('Message text is required', 400);
            return;
        }

        $this->pdo->prepare("UPDATE job_messages SET message = ?, edited_at = NOW() WHERE id = ?")
            ->execute([trim($data['message']), $messageId]);
        $this->audit->log('MESSAGE_EDITED', 'Job', $jobId, ['message' => $message['message']], ['message' => trim($data['message'])], "Message edited via client portal");

        $getStmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ?");
        $getStmt->execute([$messageId]);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Message updated');
    }

    private function notifyStaff($job, $senderName, $message) {
        $stmt = $this->pdo->prepare("SELECT email FROM users WHERE role = 'administrator' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute();
        $adminEmail = $stmt->fetch(PDO::FETCH_ASSOC)['email'] ?? null;
        if (!$adminEmail) return;

        $link = 'https://www.burncomputers.co.za/v4/jobs/' . $job['id'];
        $subject = "New portal message on Job {$job['job_number']} from {$senderName}";
        $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;'>"
            . "<p><strong>{$senderName}</strong> sent a new message on job <strong>{$job['job_number']}</strong>:</p>"
            . "<p style='padding:12px;background:#f3f4f6;border-radius:6px;'>" . nl2br(htmlspecialchars($message)) . "</p>"
            . "<p><a href='{$link}'>View and reply</a></p></div>";
        $textBody = "{$senderName} sent a new message on job {$job['job_number']}:\n\n{$message}\n\nView and reply: {$link}";

        $mailer = new Mailer();
        $mailer->send([$adminEmail], $subject, $htmlBody, $textBody);
    }
}
?>
