<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';

class FaultReportsController {
    protected $pdo;
    protected $db;
    protected $audit;

    const CAUSE_OPTIONS = [
        'accidental_damage', 'manufacturing_defect', 'wear_and_tear',
        'liquid_damage', 'power_surge', 'misuse', 'undetermined', 'other',
    ];

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'fault_reports');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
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

    private function joinedSelect() {
        return "SELECT fr.*, c.name as customer_name, c.phone as customer_phone,
                        c.billing_address as customer_address, c.city as customer_city, c.postal_code as customer_postal_code,
                        c.vat_number as customer_vat_number, c.company_registration_number as customer_company_registration_number,
                        j.job_number, j.stock_code, d.type as device_type, d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number
                 FROM fault_reports fr
                 LEFT JOIN customers c ON fr.customer_id = c.id
                 LEFT JOIN jobs j ON fr.job_id = j.id
                 LEFT JOIN devices d ON j.device_id = d.id";
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;

        $where = "fr.deleted_at IS NULL";
        $params = [];
        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            $where .= " AND (fr.report_number LIKE :qfrn OR c.name LIKE :qcn OR c.phone LIKE :qcp OR j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds)";
            $params[':qfrn'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term;
        }

        $stmt = $this->pdo->prepare(
            $this->joinedSelect() . " WHERE $where ORDER BY fr.created_at DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindParam(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as c FROM fault_reports fr LEFT JOIN customers c ON fr.customer_id = c.id LEFT JOIN jobs j ON fr.job_id = j.id LEFT JOIN devices d ON j.device_id = d.id WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];
        echo Response::paginated($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $page, $perPage);
    }

    public function getReportById($id) {
        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE fr.id = ? AND fr.deleted_at IS NULL");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function get($id) {
        $report = $this->getReportById($id);
        if (!$report) { http_response_code(404); echo Response::error('Fault report not found', 404); return; }
        echo Response::success($report);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data['job_id'])) {
            echo Response::error('Job is required — a fault report is always tied to a job/device inspection', 400);
            return;
        }

        $jobStmt = $this->pdo->prepare("SELECT customer_id FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $jobStmt->execute([$data['job_id']]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            echo Response::error('Job not found', 404);
            return;
        }

        $deviceValue = isset($data['device_value']) ? (float)$data['device_value'] : null;
        $repairCost = isset($data['estimated_repair_cost']) ? (float)$data['estimated_repair_cost'] : null;
        $isNetr = ($deviceValue && $repairCost && $repairCost >= $deviceValue * 0.8) ? 1 : 0;

        $cause = $data['cause_assessment'] ?? null;
        if ($cause && !in_array($cause, self::CAUSE_OPTIONS)) {
            echo Response::error('Invalid cause_assessment value', 400);
            return;
        }

        // Free-text verdict banner shown at the bottom of the PDF -- if staff don't type their
        // own wording, fall back to the standard NETR phrasing when the value/cost ratio already
        // flagged this as not economically repairable, otherwise leave it unset (no banner).
        $verdict = $data['verdict'] ?? ($isNetr ? 'FINAL ASSESSMENT: TOTAL LOSS — NOT ECONOMICALLY REPAIRABLE' : null);

        $reportId = $this->db->create([
            'report_number' => $this->generateNumber(),
            'job_id' => $data['job_id'],
            'customer_id' => $job['customer_id'],
            'report_date' => $data['report_date'] ?? date('Y-m-d'),
            'fault_description' => $data['fault_description'] ?? null,
            'diagnosis' => $data['diagnosis'] ?? null,
            'cause_assessment' => $cause,
            'cause_notes' => $data['cause_notes'] ?? null,
            'recommendation' => $data['recommendation'] ?? null,
            'device_value' => $deviceValue,
            'estimated_repair_cost' => $repairCost,
            'is_netr' => $isNetr,
            'verdict' => $verdict,
            'technician_name' => $data['technician_name'] ?? null,
            'technician_role' => $data['technician_role'] ?? null,
            'contact_name' => $data['contact_name'] ?? null,
            'contact_address' => $data['contact_address'] ?? null,
            'contact_phone' => $data['contact_phone'] ?? null,
            'contact_email' => $data['contact_email'] ?? null,
        ]);

        $report = $this->getReportById($reportId);
        $this->audit->logCreate('FaultReport', $reportId, $report);

        http_response_code(201);
        echo Response::success($report, 'Fault report created', 201);
    }

    private function update($id) {
        $report = $this->db->getById($id);
        if (!$report) { http_response_code(404); echo Response::error('Fault report not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $updates = array_filter($data, function($v) { return $v !== null; });
        unset($updates['job_id'], $updates['customer_id']); // immutable once created

        if (isset($updates['cause_assessment']) && !in_array($updates['cause_assessment'], self::CAUSE_OPTIONS)) {
            echo Response::error('Invalid cause_assessment value', 400);
            return;
        }

        if (isset($updates['device_value']) || isset($updates['estimated_repair_cost'])) {
            $deviceValue = (float)($updates['device_value'] ?? $report['device_value']);
            $repairCost = (float)($updates['estimated_repair_cost'] ?? $report['estimated_repair_cost']);
            $updates['is_netr'] = ($deviceValue && $repairCost && $repairCost >= $deviceValue * 0.8) ? 1 : 0;
        }

        $this->audit->logUpdate('FaultReport', $id, $report, $updates);
        $this->db->update($id, $updates);

        $updated = $this->getReportById($id);
        echo Response::success($updated, 'Fault report updated');
    }

    private function delete($id) {
        $report = $this->db->getById($id);
        if (!$report) { http_response_code(404); echo Response::error('Fault report not found', 404); return; }
        $this->audit->logDelete('FaultReport', $id, $report);
        $this->db->delete($id);
        echo Response::success(null, 'Fault report deleted');
    }

    private function downloadPdf($id) {
        $report = $this->getReportById($id);
        if (!$report) { http_response_code(404); echo Response::error('Fault report not found', 404); return; }

        $pdfBytes = DocumentRenderer::faultReportPdf($report);
        $filename = DocumentRenderer::faultReportPdfFilename($report);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function sendEmail($id) {
        $report = $this->getReportById($id);
        if (!$report) { http_response_code(404); echo Response::error('Fault report not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $toAddresses = [];
        if (!empty($data['to'])) {
            $toAddresses = is_array($data['to']) ? $data['to'] : [$data['to']];
        } else {
            $stmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
            $stmt->execute([$report['customer_id']]);
            $toAddresses = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        }

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $htmlBody = DocumentRenderer::faultReportHtml($report);
        $textBody = DocumentRenderer::faultReportText($report);
        $subject = "Fault Report {$report['report_number']} from Burn Computers";

        $pdfBytes = DocumentRenderer::faultReportPdf($report);
        $attachments = [[
            'filename' => DocumentRenderer::faultReportPdfFilename($report),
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

        $this->audit->log('EMAIL_SENT', 'FaultReport', $id, null, ['to' => $toAddresses], 'Fault report emailed');
        echo Response::success(['sent_to' => $toAddresses], 'Fault report emailed successfully');
    }

    // COUNT(*)+1 breaks the moment numbering isn't a dense gapless sequence (see
    // ChecklistsController::generateNumber() -- hit exactly this after a historical
    // renumbering pass). Hardened the same way here even though nothing renumbers
    // fault reports today, so a future import/renumber can't silently reintroduce it.
    private function generateNumber() {
        $stmt = $this->pdo->query("
            SELECT report_number FROM fault_reports
            WHERE report_number REGEXP '^FR-[0-9]{6}$'
            ORDER BY CAST(SUBSTRING(report_number, 4) AS UNSIGNED) DESC LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $next = $row ? ((int)substr($row['report_number'], 3) + 1) : 1;

        $candidate = 'FR-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        $check = $this->pdo->prepare("SELECT 1 FROM fault_reports WHERE report_number = ?");
        while (true) {
            $check->execute([$candidate]);
            if (!$check->fetch()) break;
            $next++;
            $candidate = 'FR-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }
}
?>
