<?php
require_once __DIR__ . '/../utils/TaskAutomation.php';

class JobsController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $currentUser;

    // Latest quote decision on this job, whatever the outcome (approved/converted/declined) --
    // previously only ever looked at status='approved', so a declined quote left approved_by/
    // approved_at both null with nothing to show staff who decided what.
    const DECISION_SUBQUERY = "
        (SELECT decided_by FROM quotes q WHERE q.job_id = j.id AND q.decided_by IS NOT NULL AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_by,
        (SELECT decided_at FROM quotes q WHERE q.job_id = j.id AND q.decided_by IS NOT NULL AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as approved_at,
        (SELECT status FROM quotes q WHERE q.job_id = j.id AND q.decided_by IS NOT NULL AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as decision_status,
        (SELECT declined_reason FROM quotes q WHERE q.job_id = j.id AND q.decided_by IS NOT NULL AND q.deleted_at IS NULL ORDER BY q.decided_at DESC LIMIT 1) as decision_declined_reason";

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'jobs');
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null, $subId = null) {
        if ($id && $action === 'messages') {
            require_once __DIR__ . '/JobMessagesController.php';
            return (new JobMessagesController($this->pdo, $this->currentUser))->handle($id, $method, $subId);
        }

        if ($method === 'POST' && $id && $action === 'restore') return $this->restore($id);
        if ($method === 'GET' && $id && $action === 'pdf') return $this->downloadPdf($id);
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    // 'own' scope: the job must belong to the current user, or it's treated as not found
    // (never leaks existence of another technician's job via a distinguishable 403).
    private function assertOwnedOrAllScope($job, $action) {
        $scope = requireResourceAllowed($this->currentUser, 'jobs', $action);
        if ($scope === 'own' && (int)($job['created_by'] ?? 0) !== (int)($this->currentUser['user_id'] ?? -1)) {
            http_response_code(404);
            echo Response::error('Job not found', 404);
            return false;
        }
        return true;
    }

    // Used by list() -- the staff operational table always shows the real branch name/phone,
    // never the owner substitution (staff need to know which branch actually has the device).
    private function joinedSelect() {
        return "SELECT j.*, c.name as customer_name, c.phone as customer_phone,
                        d.type as device_type, d.brand as device_brand, d.model as device_model,
                        d.serial_number as device_serial_number, d.as_is_value as device_as_is_value,
                        cb.full_name as created_by_name,
                        (SELECT COUNT(*) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'customer' AND jm.read_by_staff = 0 AND jm.deleted_at IS NULL) as unread_messages,
                        (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'in-progress') as in_progress_since,
                        (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id) as status_changed_at,
                        " . self::DECISION_SUBQUERY . ",
                        (SELECT id FROM invoices i WHERE i.job_id = j.id AND i.status != 'void' AND i.deleted_at IS NULL ORDER BY i.created_at DESC LIMIT 1) as invoice_id,
                        (SELECT status FROM invoices i WHERE i.job_id = j.id AND i.status != 'void' AND i.deleted_at IS NULL ORDER BY i.created_at DESC LIMIT 1) as invoice_status,
                        (SELECT amount_paid FROM invoices i WHERE i.job_id = j.id AND i.status != 'void' AND i.deleted_at IS NULL ORDER BY i.created_at DESC LIMIT 1) as invoice_amount_paid,
                        (SELECT total_amount FROM invoices i WHERE i.job_id = j.id AND i.status != 'void' AND i.deleted_at IS NULL ORDER BY i.created_at DESC LIMIT 1) as invoice_total_amount
                 FROM jobs j
                 LEFT JOIN customers c ON j.customer_id = c.id
                 LEFT JOIN devices d ON j.device_id = d.id
                 LEFT JOIN users cb ON j.created_by = cb.id";
    }

    // Used by get() and the job-card PDF -- these represent the document/detail view itself,
    // so they honor the owner/branch info toggle.
    private function joinedSelectForDocument() {
        return "SELECT j.*,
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
                        d.type as device_type, d.brand as device_brand, d.model as device_model,
                        d.serial_number as device_serial_number, d.as_is_value as device_as_is_value,
                        cb.full_name as created_by_name,
                        (SELECT COUNT(*) FROM job_messages jm WHERE jm.job_id = j.id AND jm.sender_type = 'customer' AND jm.read_by_staff = 0 AND jm.deleted_at IS NULL) as unread_messages,
                        (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'in-progress') as in_progress_since,
                        " . self::DECISION_SUBQUERY . "
                 FROM jobs j
                 LEFT JOIN customers c ON j.customer_id = c.id
                 LEFT JOIN customers owner ON c.owner_customer_id = owner.id
                 LEFT JOIN devices d ON j.device_id = d.id
                 LEFT JOIN users cb ON j.created_by = cb.id";
    }

    private function list() {
        require_once __DIR__ . '/../utils/BookingConverter.php';
        BookingConverter::convertDue($this->pdo);

        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;
        $statusFilter = $_GET['status'] ?? null;
        $showAll = ($_GET['show_all'] ?? '') === '1';

        $where = "j.deleted_at IS NULL";
        $params = [];

        $customerId = $_GET['customer_id'] ?? null;
        if ($customerId) {
            // Explicit single-customer scope (e.g. CustomerDetailPage) -- always show that
            // customer's own jobs regardless of the is_test flag below, same precedent as the
            // job_id/customer_id branches in InvoicesController/QuotesController.
            $where .= " AND j.customer_id = :customer_id";
            $params[':customer_id'] = (int)$customerId;
        } else {
            // General cross-customer list -- keep the demo/mock "Test Customer" account's jobs
            // out of real staff-facing listings/dashboards.
            $where .= " AND (c.is_test IS NULL OR c.is_test = 0)";
        }

        if ($statusFilter) {
            $where .= " AND j.status = :status";
            $params[':status'] = $statusFilter;
        } elseif (!$showAll) {
            $where .= " AND j.status NOT IN ('completed', 'invoiced', 'paid', 'void', 'returned')";
        }

        if (requireResourceAllowed($this->currentUser, 'jobs', 'view') === 'own') {
            $where .= " AND j.created_by = :current_user_id";
            $params[':current_user_id'] = $this->currentUser['user_id'] ?? 0;
        }

        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            $clause = "(j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR c.name LIKE :qcn OR c.phone LIKE :qcp OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds";
            $params[':qjn'] = $term; $params[':qsc'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term;
            $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term;
            // Also match a typed status word/phrase against the status label (e.g. "pending
            // approval" or "repairing" surfaces jobs with status pending_approval / in-progress)
            // -- not just the literal fields above.
            $statusKeys = StatusLabels::matchingKeys(StatusLabels::JOB, $search);
            foreach ($statusKeys as $i => $key) {
                $clause .= " OR j.status = :st$i";
                $params[":st$i"] = $key;
            }
            $where .= " AND $clause)";
        }

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) as c FROM jobs j
             LEFT JOIN customers c ON j.customer_id = c.id
             LEFT JOIN devices d ON j.device_id = d.id
             WHERE $where"
        );
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];

        $sql = $this->joinedSelect() . " WHERE $where ORDER BY j.intake_date DESC, j.id DESC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $items = PermissionFilter::redactCustomerPII($stmt->fetchAll(PDO::FETCH_ASSOC), $this->currentUser['permissions'] ?? []);
        $items = PermissionFilter::redactInternalNotes($items, $this->currentUser['permissions'] ?? []);
        echo Response::paginated($items, $total, $page, $perPage);
    }

    private function get($id) {
        $stmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE j.id = ? AND j.deleted_at IS NULL");
        $stmt->execute([$id]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($job, 'view')) return;
        require_once __DIR__ . '/../utils/Turnaround.php';
        $job['turnaround'] = Turnaround::forJob($this->pdo, $job);
        $job = PermissionFilter::redactCustomerPII($job, $this->currentUser['permissions'] ?? []);
        $job = PermissionFilter::redactInternalNotes($job, $this->currentUser['permissions'] ?? []);
        echo Response::success($job);
    }

    // Staff-side job card PDF preview/download/share.
    private function downloadPdf($id) {
        $stmt = $this->pdo->prepare($this->joinedSelectForDocument() . " WHERE j.id = ? AND j.deleted_at IS NULL");
        $stmt->execute([$id]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($job, 'pdf')) return;

        $repairsStmt = $this->pdo->prepare("SELECT * FROM repairs WHERE job_id = ? AND deleted_at IS NULL ORDER BY created_at DESC");
        $repairsStmt->execute([$id]);
        $repairs = $repairsStmt->fetchAll(PDO::FETCH_ASSOC);

        require_once __DIR__ . '/../utils/DocumentRenderer.php';
        $pdfBytes = DocumentRenderer::jobCardPdf($job, $repairs);
        $filename = DocumentRenderer::jobCardPdfFilename($job);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!isset($data['customer_id'])) {
            echo Response::error('Customer ID required', 400);
            return;
        }

        // Staff can type in their own job number (e.g. matching a physical tag already on the
        // device); an empty/omitted one still auto-generates as before. Stock code likewise
        // accepts a typed-in value, but when left blank it defaults to the job number itself
        // rather than staying empty -- every job gets *some* stock reference this way.
        $jobNumber = $data['job_number'] ?? $this->generateJobNumber();
        $fields = [
            'job_number' => $jobNumber,
            'stock_code' => $data['stock_code'] ?? $jobNumber,
            'customer_id' => $data['customer_id'],
            'device_id' => $data['device_id'] ?? null,
            'status' => $data['status'] ?? 'diagnosis',
            'intake_date' => $data['intake_date'] ?? date('Y-m-d'),
            'intake_notes' => $data['intake_notes'] ?? null,
            'customer_complaint' => $data['customer_complaint'] ?? null,
            'subject' => $data['subject'] ?? null,
            'internal_notes' => $data['internal_notes'] ?? null,
            'technician' => $data['technician'] ?? null,
            'priority' => $data['priority'] ?? 'medium',
            // Set for every job regardless of role -- attribution ("Created by X") is
            // shown to all staff, not just restricted ones.
            'created_by' => $this->currentUser['user_id'] ?? null,
        ];

        // Optional fields used by the V3 historical data import (scripts/import_v3_jobs.py) —
        // absent/null for every normal UI-driven create.
        foreach (['legacy_source', 'legacy_id', 'legacy_status', 'negligence', 'extras', 'raw_json',
                  'created_at', 'updated_at'] as $importField) {
            if (array_key_exists($importField, $data)) $fields[$importField] = $data[$importField];
        }
        foreach (['extras', 'raw_json'] as $jsonField) {
            if (array_key_exists($jsonField, $fields) && $fields[$jsonField] !== null && !is_string($fields[$jsonField])) {
                $fields[$jsonField] = json_encode($fields[$jsonField]);
            }
        }

        $jobId = $this->db->create($fields);

        $job = $this->db->getById($jobId);
        $this->audit->logCreate('Job', $jobId, $job);

        http_response_code(201);
        echo Response::success($job, 'Job created', 201);
    }

    private function update($id) {
        $job = $this->db->getById($id);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($job, 'edit')) return;

        $data = json_decode(file_get_contents('php://input'), true);
        $updates = array_filter($data, function($v) { return $v !== null; });

        // JSON columns -- PDO can't bind a raw PHP array as a column value ("Array to string
        // conversion", surfaced as a blank 500 with display_errors off), so re-encode any
        // caller-supplied array/object before it reaches Database::update().
        foreach (['extras', 'raw_json'] as $jsonField) {
            if (array_key_exists($jsonField, $updates) && !is_string($updates[$jsonField])) {
                $updates[$jsonField] = json_encode($updates[$jsonField]);
            }
        }

        // "Please re-approve" is a client-facing nudge -- staff found an extra fault after the
        // client already approved, and needs them to sign off again. Technicians can only pick
        // it if the shop has explicitly allowed that via Settings; administrators always can.
        if (isset($updates['status']) && $updates['status'] === 're_quote_pending' && $updates['status'] !== $job['status']) {
            $role = $this->currentUser['role'] ?? '';
            if ($role !== 'administrator') {
                $settingStmt = $this->pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'technicians_can_request_reapproval'");
                $settingStmt->execute();
                $allowed = $settingStmt->fetchColumn();
                if ($allowed !== '1') {
                    http_response_code(403);
                    echo Response::error('You do not have permission to request a re-approval', 403);
                    return;
                }
            }
        }

        if (isset($updates['status']) && $updates['status'] !== $job['status']) {
            $this->audit->logStatusChange('Job', $id, $job['status'], $updates['status'], $data['reason'] ?? '');
            // Structured, queryable log for turnaround-time computation (audit_log's JSON
            // old/new values aren't practical to aggregate durations from at scale).
            $this->pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, ?)")
                ->execute([$id, $job['status'], $updates['status']]);

            // Reopen the job's already-approved quote so staff can add the newly-found fault
            // via the normal Identified Repairs / Edit Quote flow -- same quote number, not a
            // new one, and the client will see it as "please re-approve" once staff publishes
            // it again (see QuotesController::syncFromRepairs() and EditQuotePage's draft toggle).
            // Includes 'converted' quotes -- by the time an extra fault is found the original
            // quote has often already been turned into an invoice, and without this the job
            // flips to re_quote_pending with no draft/pending/sent quote left for the client to
            // act on, leaving the portal with nothing clickable (bug found 2026-08-11).
            if ($updates['status'] === 're_quote_pending') {
                $reopenStmt = $this->pdo->prepare("SELECT id FROM quotes WHERE job_id = ? AND status IN ('approved', 'converted') AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 1");
                $reopenStmt->execute([$id]);
                $quoteId = $reopenStmt->fetchColumn();
                if ($quoteId) {
                    $this->pdo->prepare("UPDATE quotes SET status = 'draft', is_draft = 1, publish_at = NULL, decided_at = NULL, decided_by = NULL, selected_option_number = NULL WHERE id = ?")
                        ->execute([$quoteId]);
                    $this->audit->log('REOPENED_FOR_REQUOTE', 'Quote', $quoteId, null, null, 'Reopened for re-approval after job marked ' . $updates['status']);
                }
            }

            if ($updates['status'] === 'approved_admin' || $updates['status'] === 'approved') {
                $qStmt = $this->pdo->prepare("SELECT id FROM quotes WHERE job_id = ? AND status IN ('draft', 'pending_approval', 'sent') AND deleted_at IS NULL");
                $qStmt->execute([$id]);
                $quotesToApprove = $qStmt->fetchAll(PDO::FETCH_COLUMN);
                foreach ($quotesToApprove as $qId) {
                    $adminName = $this->currentUser['full_name'] ?? $this->currentUser['username'] ?? 'Admin';
                    $this->pdo->prepare("UPDATE quotes SET status = 'approved', is_draft = 0, publish_at = NOW(), approved_at = NOW(), approved_by = ? WHERE id = ?")
                        ->execute(['Approved by Admin (' . $adminName . ')', $qId]);
                }
            }

            // Worklist automation: an admin-approved job goes on the assigned technician's
            // Tasks list until the repair is actually done; a job that just reached a finished
            // status, or left "Being Repaired" for anything other than Approved/Re-Approved
            // (both just other worklist-trigger flavors of "still needs work"), clears whatever
            // task is still open for it -- e.g. moving straight to Ready for Collection, or back
            // to Diagnosis for a re-check.
            // This completion check must run BEFORE the ensureJobApprovedTask() creation check
            // below, not after -- otherwise it would immediately complete the fresh task that
            // call just opened for the new status (found while testing 2026-08-13: in-progress
            // -> diagnosis left the job with zero open tasks because completion ran second and
            // caught the just-created one too).
            if ($job['status'] === 'in-progress' && !in_array($updates['status'], ['approved_admin', 're_quote_pending', 'in-progress'], true)) {
                TaskAutomation::completeJobTasks($this->pdo, $id);
            }
            // Covers 'in-progress' too -- not just quote approvals (which already call this
            // themselves) but also a job manually dragged straight to "Repair In Progress"
            // from the status dropdown, which used to skip task creation entirely (found
            // 2026-08-12: jobs sitting in Repair In Progress with no task on My Tasks).
            // Covers 'diagnosis' and 're_quote_pending' too (2026-08-13) -- techs want jobs on
            // their worklist as soon as diagnosis starts or a re-approval is requested, not
            // just once a quote's approved or repair begins.
            if (in_array($updates['status'], ['approved_admin', 'in-progress', 'diagnosis', 're_quote_pending'], true)) {
                TaskAutomation::ensureJobApprovedTask($this->pdo, $id);
            }
            if (in_array($updates['status'], TaskAutomation::FINISHED_STATUSES, true)) {
                TaskAutomation::completeJobTasks($this->pdo, $id);
            }
        } else {
            $this->audit->logUpdate('Job', $id, $job, $updates);
        }

        $this->db->update($id, $updates);

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Job updated');
    }


    private function delete($id) {
        $job = $this->db->getById($id);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($job, 'delete')) return;
        $this->audit->logDelete('Job', $id, $job);
        $this->db->delete($id, $this->currentUser['user_id'] ?? null);
        echo Response::success(null, 'Job deleted');
    }

    // Admin/manager review action (gated by admin.review_deleted_records at the
    // index.php route level) -- restoring a job is independent of the deleter's own
    // scope, i.e. it's not technician self-service.
    private function restore($id) {
        requireAdminCapability($this->currentUser, 'review_deleted_records');
        $stmt = $this->pdo->prepare("SELECT * FROM jobs WHERE id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) { http_response_code(404); echo Response::error('Deleted job not found', 404); return; }
        $this->db->restore($id);
        $this->audit->log('RESTORE', 'Job', $id, null, null, 'Job restored from Recently Deleted');
        echo Response::success($this->db->getById($id), 'Job restored');
    }

    private function generateJobNumber() {
        $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM jobs WHERE job_number LIKE 'JB-%'");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $nextNum = ($result['count'] + 1);
        return 'JB-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
    }
}
?>
