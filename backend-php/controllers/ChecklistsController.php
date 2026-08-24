<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';

// Receives hardware diagnostic scans from the BurnSpec/BurnMaxSpec desktop tools
// (posted as a JSON payload) and lets staff view/email them. Matches the field-name
// fallback pattern the tools already use in the wild (e.g. refCode vs number,
// checklistData vs manual vs manualChecklist) since those names have drifted across
// tool versions — see BurnSpecs-SamplePayload.json for the reference shape.
class ChecklistsController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $currentUser;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'checklists');
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'POST' && $id && $action === 'restore') return $this->restore($id);
        if ($method === 'POST' && $id && $action === 'send') return $this->sendEmail($id);
        if ($method === 'GET' && $id && $action === 'pdf') return $this->downloadPdf($id);
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function assertOwnedOrAllScope($checklist, $action) {
        $scope = requireResourceAllowed($this->currentUser, 'checklists', $action);
        if ($scope === 'own' && (int)($checklist['created_by'] ?? 0) !== (int)($this->currentUser['user_id'] ?? -1)) {
            http_response_code(404);
            echo Response::error('Checklist not found', 404);
            return false;
        }
        return true;
    }

    private function first($data, $keys) {
        foreach ($keys as $key) {
            if (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) return $data[$key];
        }
        return null;
    }

    private function joinedSelect() {
        return "SELECT cl.*, c.name as customer_name, j.job_number, cb.full_name as created_by_name
                 FROM checklists cl
                 LEFT JOIN customers c ON cl.customer_id = c.id
                 LEFT JOIN jobs j ON cl.job_id = j.id
                 LEFT JOIN users cb ON cl.created_by = cb.id";
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;
        $jobId = $_GET['job_id'] ?? null;

        $where = "cl.deleted_at IS NULL";
        $params = [];
        $customerId = $_GET['customer_id'] ?? null;
        if ($jobId) {
            $where .= " AND cl.job_id = :job_id";
            $params[':job_id'] = $jobId;
        } elseif ($customerId) {
            // Explicit single-customer scope -- always show that customer's own checklists
            // regardless of the is_test flag below.
            $where .= " AND cl.customer_id = :customer_id";
            $params[':customer_id'] = (int)$customerId;
        } else {
            // General cross-customer list -- keep the demo/mock "Test Customer" account's
            // checklists out of real staff-facing listings.
            $where .= " AND (c.is_test IS NULL OR c.is_test = 0)";
        }

        if (requireResourceAllowed($this->currentUser, 'checklists', 'view') === 'own') {
            $where .= " AND cl.created_by = :current_user_id";
            $params[':current_user_id'] = $this->currentUser['user_id'] ?? 0;
        }

        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            $where .= " AND (cl.checklist_number LIKE :qcln OR c.name LIKE :qcn OR c.phone LIKE :qcp OR j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR cl.brand LIKE :qclb OR cl.model LIKE :qclm OR cl.serial LIKE :qcls)";
            $params[':qcln'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qclb'] = $term; $params[':qclm'] = $term; $params[':qcls'] = $term;
        }

        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE $where ORDER BY cl.created_at DESC LIMIT $perPage OFFSET $offset");
        $stmt->execute($params);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as c FROM checklists cl LEFT JOIN customers c ON cl.customer_id = c.id LEFT JOIN jobs j ON cl.job_id = j.id WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];

        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            unset($item['raw_json']); // keep list responses light
        }
        echo Response::paginated($items, $total, $page, $perPage);
    }

    public function getChecklistById($id) {
        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE cl.id = ? AND cl.deleted_at IS NULL");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $row['parsed'] = $this->parsePayload($row['raw_json'] ? json_decode($row['raw_json'], true) : []);
        return $row;
    }

    // Normalizes the BurnSpec payload's known field-name variants into one shape
    // the frontend can render without needing to know about the drift itself.
    private function parsePayload($p) {
        $specs = $p['specs'] ?? [];
        $checklistItems = $this->first($p, ['checklistData', 'manual', 'manualChecklist']) ?? [];
        $issues = $this->first($p, ['issueNotes', 'issues']) ?? [];
        $storageDevices = $this->first($p, ['storageDevices', 'storage_devices']) ?? [];
        $ramModules = $this->first($p, ['ramModules', 'ram_modules']) ?? [];
        $issues = $this->normalizeChecklistFeeIssue($issues);

        $batteryWear = $this->first($specs, ['batteryWear']);
        $batteryCycles = $this->first($specs, ['batteryCycles']);
        $rawBatteryHealth = $this->first($specs, ['batteryHealth', 'batteryHealthProfile', 'batteryHealthSummary', 'batteryCondition']);

        return [
            'cpu' => $specs['cpu'] ?? null,
            'gpu' => $specs['gpu'] ?? null,
            'ram' => $specs['ram'] ?? null,
            'os' => $specs['os'] ?? null,
            'storage' => $specs['storage'] ?? null,
            'battery_health' => $this->computeBatteryHealth($rawBatteryHealth, $batteryWear),
            'battery_wear' => $batteryWear,
            'battery_cycles' => $batteryCycles,
            'battery_design_capacity' => $this->first($specs, ['batteryDesignCapacity']),
            'battery_full_charge_capacity' => $this->first($specs, ['batteryFullChargeCapacity']),
            'battery_estimated_runtime' => $this->first($specs, ['batteryEstimatedRuntime', 'estimatedRunTime']),
            'battery_voltage' => $this->first($specs, ['batteryVoltage']),
            'battery_charge_remaining' => $this->first($specs, ['batteryChargeRemaining']),
            'bios' => $specs['bios'] ?? null,
            'tpm' => $specs['tpm'] ?? null,
            'secure_boot' => $this->first($specs, ['secureBoot']),
            'bitlocker' => $specs['bitlocker'] ?? null,
            'antivirus' => $specs['antivirus'] ?? null,
            'office' => $specs['office'] ?? null,
            'charger_watt' => $this->first($specs, ['chargerWatt']),
            'charger_pin' => $this->first($specs, ['chargerPin']),
            'storage_devices' => $storageDevices,
            'ram_modules' => $ramModules,
            'checklist_items' => $checklistItems,
            'issues' => $issues,
            'tier' => $p['tier'] ?? null,
        ];
    }

    // The standard "Checklist" line (the flat diagnostic/scan fee, distinct from any actual
    // fault found) is a fixed R100 shop-wide -- normalize it here rather than trust whatever
    // value a given scan happened to carry (older BurnSpec payloads/manual entries have used
    // R150 and other stale figures). Applies everywhere parsePayload() is used: staff view,
    // portal view, PDF, and email, so nowhere shows the fee inconsistently.
    private function normalizeChecklistFeeIssue($issues) {
        if (!is_array($issues)) return $issues;
        foreach ($issues as &$issue) {
            if (is_array($issue) && strcasecmp(trim((string)($issue['item'] ?? '')), 'Checklist') === 0) {
                $issue['price'] = 100;
            }
        }
        unset($issue);
        return $issues;
    }

    // Prefers an explicit health string (e.g. from BurnSpec's own Windows-reported
    // reading) when it's actually informative; otherwise falls back to computing a
    // rating from wear percentage so a checklist is never left with just "Unknown".
    private function computeBatteryHealth($raw, $wearPercent) {
        $normalized = null;
        if ($raw && is_string($raw)) {
            $x = strtolower($raw);
            if (strpos($x, 'excellent') !== false) $normalized = 'Excellent';
            elseif (strpos($x, 'good') !== false) $normalized = 'Good';
            elseif (strpos($x, 'usable') !== false || strpos($x, 'fair') !== false) $normalized = 'Usable';
            elseif (preg_match('/replace|bad|fail|poor/', $x)) $normalized = 'Replace';
        }
        if ($normalized) return $normalized;

        if ($wearPercent !== null && is_numeric($wearPercent)) {
            $wear = (float)$wearPercent;
            if ($wear < 20) return 'Excellent';
            if ($wear < 40) return 'Good';
            if ($wear < 60) return 'Usable';
            return 'Replace';
        }

        return $raw ?: null;
    }

    private function get($id) {
        $checklist = $this->getChecklistById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($checklist, 'view')) return;
        echo Response::success($checklist);
    }

    // Accepts either:
    //  (a) a raw BurnSpec/BurnMaxSpec scan payload (has a "specs" or "checklistData" key), or
    //  (b) a lightweight manual entry {job_id, notes} for shops without the scan tool.
    private function create() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $isScanPayload = isset($data['specs']) || isset($data['checklistData']) || isset($data['manual']);

        $refCode = $this->first($data, ['refCode', 'ref_code', 'number']);
        $stockNumber = $this->first($data, ['stockNumber', 'stock_number']);
        $technician = $data['technician'] ?? null;
        $brand = $data['brand'] ?? null;
        $model = $data['model'] ?? null;
        $serial = $data['serial'] ?? null;
        $status = $data['status'] ?? null;

        // Auto-link rule: match by device serial number first (most reliable),
        // matching the "reference number primary, else stock code" identifier
        // convention used system-wide — serial is what's actually unique/lookupable here.
        $jobId = $data['job_id'] ?? null;
        $customerId = null;
        $jobStockCode = null;
        if (!$jobId && $serial) {
            $matchStmt = $this->pdo->prepare("
                SELECT j.id as job_id, j.customer_id, j.stock_code FROM jobs j
                JOIN devices d ON j.device_id = d.id
                WHERE d.serial_number = ? AND j.deleted_at IS NULL
                ORDER BY j.created_at DESC LIMIT 1
            ");
            $matchStmt->execute([$serial]);
            $match = $matchStmt->fetch(PDO::FETCH_ASSOC);
            if ($match) {
                $jobId = $match['job_id'];
                $customerId = $match['customer_id'];
                $jobStockCode = $match['stock_code'];
            }
        } elseif ($jobId) {
            $jobStmt = $this->pdo->prepare("SELECT customer_id, stock_code FROM jobs WHERE id = ? AND deleted_at IS NULL");
            $jobStmt->execute([$jobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            $customerId = $job['customer_id'] ?? null;
            $jobStockCode = $job['stock_code'] ?? null;
        }
        // No job/serial match resolved a customer -- fall back to an explicit customer_id in
        // the payload (e.g. historical imports that know the customer but not a linked job).
        if (!$customerId && !empty($data['customer_id'])) {
            $customerId = $data['customer_id'];
        }
        // A checklist created from/linked to a job inherits that job's stock code as its own
        // stock number, unless the caller (e.g. a BurnSpec scan with its own stock field)
        // explicitly supplied one.
        if (!$stockNumber && $jobStockCode) {
            $stockNumber = $jobStockCode;
        }

        $checklistId = $this->db->create([
            'checklist_number' => $this->generateNumber($refCode),
            'job_id' => $jobId,
            'customer_id' => $customerId,
            'ref_code' => $refCode,
            'stock_number' => $stockNumber,
            'technician' => $technician,
            'brand' => $brand,
            'model' => $model,
            'serial' => $serial,
            'status' => $status,
            'raw_json' => $isScanPayload ? json_encode($data) : null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $this->currentUser['user_id'] ?? null,
        ]);

        $checklist = $this->getChecklistById($checklistId);
        $this->audit->logCreate('Checklist', $checklistId, ['checklist_number' => $checklist['checklist_number'], 'job_id' => $jobId, 'auto_linked' => (bool)$jobId]);

        http_response_code(201);
        echo Response::success($checklist, $jobId ? 'Checklist received and linked to job' : 'Checklist received (no matching job found — link it manually)', 201);
    }

    private function update($id) {
        $checklist = $this->db->getById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($checklist, 'edit')) return;

        $data = json_decode(file_get_contents('php://input'), true);
        $allowed = ['notes', 'job_id', 'customer_id', 'status', 'technician', 'brand', 'model', 'serial'];
        $updates = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }

        if (isset($updates['job_id']) && $updates['job_id']) {
            $jobStmt = $this->pdo->prepare("SELECT customer_id FROM jobs WHERE id = ? AND deleted_at IS NULL");
            $jobStmt->execute([$updates['job_id']]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) { echo Response::error('Job not found', 404); return; }
            $updates['customer_id'] = $job['customer_id'];
        }

        // Manual edits to checklist item answers and/or issues found — merged into
        // the stored payload so BurnSpec-sourced data and manual technician edits
        // live in the same place and render through the same pipeline.
        if (array_key_exists('checklist_items', $data) || array_key_exists('issues', $data)) {
            $raw = $checklist['raw_json'] ? json_decode($checklist['raw_json'], true) : [];
            if (array_key_exists('checklist_items', $data)) {
                $raw['checklistData'] = $data['checklist_items'];
                unset($raw['manual'], $raw['manualChecklist']); // avoid stale duplicate copies
            }
            if (array_key_exists('issues', $data)) {
                $raw['issueNotes'] = $data['issues'];
                unset($raw['issues']);
            }
            $updates['raw_json'] = json_encode($raw);
        }

        $this->audit->logUpdate('Checklist', $id, $checklist, $updates);
        $this->db->update($id, $updates);

        $updated = $this->getChecklistById($id);
        echo Response::success($updated, 'Checklist updated');
    }

    private function delete($id) {
        $checklist = $this->db->getById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($checklist, 'delete')) return;
        $this->audit->logDelete('Checklist', $id, $checklist);
        $this->db->delete($id, $this->currentUser['user_id'] ?? null);
        echo Response::success(null, 'Checklist deleted');
    }

    // Admin/manager review action (gated by admin.review_deleted_records at the
    // index.php route level).
    private function restore($id) {
        requireAdminCapability($this->currentUser, 'review_deleted_records');
        $stmt = $this->pdo->prepare("SELECT * FROM checklists WHERE id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id]);
        $checklist = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$checklist) { http_response_code(404); echo Response::error('Deleted checklist not found', 404); return; }
        $this->db->restore($id);
        $this->audit->log('RESTORE', 'Checklist', $id, null, null, 'Checklist restored from Recently Deleted');
        echo Response::success($this->getChecklistById($id), 'Checklist restored');
    }

    // Staff-side PDF preview/download/share -- reuses the exact bytes sendEmail() attaches,
    // just reachable directly instead of only ever going out as an email attachment.
    private function downloadPdf($id) {
        $checklist = $this->getChecklistById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($checklist, 'pdf')) return;

        $pdfBytes = DocumentRenderer::checklistPdf($checklist);
        $filename = DocumentRenderer::checklistPdfFilename($checklist);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function sendEmail($id) {
        if (!($this->currentUser['permissions']['email_sending']['enabled'] ?? true)) {
            http_response_code(403);
            echo Response::error('You do not have permission to send emails to clients', 403);
            return;
        }
        $checklist = $this->getChecklistById($id);
        if (!$checklist) { http_response_code(404); echo Response::error('Checklist not found', 404); return; }
        if (!$this->assertOwnedOrAllScope($checklist, 'edit')) return;
        if (!$checklist['customer_id']) {
            echo Response::error('This checklist is not linked to a customer yet — link it to a job first', 400);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $toAddresses = [];
        if (!empty($data['to'])) {
            $toAddresses = is_array($data['to']) ? $data['to'] : [$data['to']];
        } else {
            $stmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
            $stmt->execute([$checklist['customer_id']]);
            $toAddresses = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        }

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $htmlBody = DocumentRenderer::checklistHtml($checklist);
        $textBody = DocumentRenderer::checklistText($checklist);
        $subject = "Checklist {$checklist['checklist_number']} from Burn Computers";

        $pdfBytes = DocumentRenderer::checklistPdf($checklist);
        $attachments = [[
            'filename' => DocumentRenderer::checklistPdfFilename($checklist),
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

        $this->audit->log('EMAIL_SENT', 'Checklist', $id, null, ['to' => $toAddresses], 'Checklist emailed to customer');
        echo Response::success(['sent_to' => $toAddresses], 'Checklist emailed successfully');
    }

    // A plain COUNT(*)+1 breaks once checklist_number isn't a dense gapless sequence -- true
    // since the V3 historical import renumbered existing checklists to match their original V3
    // ref numbers, which have gaps (e.g. CL-000060 exists but CL-000005 doesn't). Find the
    // actual highest CL-NNNNNN suffix instead and increment past it, with a collision-check
    // loop as a defensive backstop.
    private function generateNumber($refCode = null) {
        // Field-technician checklists (BurnMacSpec/BurnSpec uploads) carry a clean numeric
        // ref (e.g. "069") that must produce CL-000069, matching the original V3 ref number --
        // not an unrelated global counter, which job-linked checklists (ref like "CHK-069161")
        // can otherwise push far ahead of. Only fall back to global-max+1 when there's no
        // usable numeric ref or that exact number is already taken.
        if ($refCode && preg_match('/^\d{1,6}$/', $refCode)) {
            $candidate = 'CL-' . str_pad((int)$refCode, 6, '0', STR_PAD_LEFT);
            $check = $this->pdo->prepare("SELECT 1 FROM checklists WHERE checklist_number = ?");
            $check->execute([$candidate]);
            if (!$check->fetch()) {
                return $candidate;
            }
        }

        $stmt = $this->pdo->query("
            SELECT checklist_number FROM checklists
            WHERE checklist_number REGEXP '^CL-[0-9]{6}$'
            ORDER BY CAST(SUBSTRING(checklist_number, 4) AS UNSIGNED) DESC LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $next = $row ? ((int)substr($row['checklist_number'], 3) + 1) : 1;

        $candidate = 'CL-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        $check = $this->pdo->prepare("SELECT 1 FROM checklists WHERE checklist_number = ?");
        while (true) {
            $check->execute([$candidate]);
            if (!$check->fetch()) break;
            $next++;
            $candidate = 'CL-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }
}
?>
