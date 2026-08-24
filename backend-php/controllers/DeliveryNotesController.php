<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';

class DeliveryNotesController {
    protected $pdo;
    protected $db;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'delivery_notes');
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

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;

        $where = "dn.deleted_at IS NULL";
        $params = [];
        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            $where .= " AND (dn.delivery_note_number LIKE :qdn OR c.name LIKE :qcn OR c.phone LIKE :qcp OR EXISTS (
                SELECT 1 FROM delivery_note_jobs dnj
                JOIN jobs j ON dnj.job_id = j.id
                LEFT JOIN devices d ON j.device_id = d.id
                WHERE dnj.delivery_note_id = dn.id
                  AND (j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds)
            ))";
            $params[':qdn'] = $term; $params[':qcn'] = $term; $params[':qcp'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term;
        }

        $stmt = $this->pdo->prepare("
            SELECT dn.*, c.name as customer_name, c.phone as customer_phone,
                   (SELECT COUNT(*) FROM delivery_note_jobs dnj WHERE dnj.delivery_note_id = dn.id) as job_count
            FROM delivery_notes dn
            LEFT JOIN customers c ON dn.customer_id = c.id
            WHERE $where
            ORDER BY dn.created_at DESC LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindParam(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as c FROM delivery_notes dn LEFT JOIN customers c ON dn.customer_id = c.id WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];
        echo Response::paginated($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $page, $perPage);
    }

    public function getDeliveryNoteById($id) {
        $stmt = $this->pdo->prepare("
            SELECT dn.*, c.name as customer_name, c.phone as customer_phone
            FROM delivery_notes dn
            LEFT JOIN customers c ON dn.customer_id = c.id
            WHERE dn.id = ? AND dn.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $note = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$note) return null;

        $jobsStmt = $this->pdo->prepare("
            SELECT dnj.description, j.id as job_id, j.job_number, j.status as job_status,
                   d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number
            FROM delivery_note_jobs dnj
            LEFT JOIN jobs j ON dnj.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE dnj.delivery_note_id = ?
            ORDER BY dnj.id
        ");
        $jobsStmt->execute([$id]);
        $note['jobs'] = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $note;
    }

    private function get($id) {
        $note = $this->getDeliveryNoteById($id);
        if (!$note) { http_response_code(404); echo Response::error('Delivery note not found', 404); return; }
        echo Response::success($note);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data['customer_id'])) {
            echo Response::error('Customer is required', 400);
            return;
        }
        $jobIds = $data['job_ids'] ?? [];
        if (empty($jobIds) || !is_array($jobIds)) {
            echo Response::error('At least one job is required', 400);
            return;
        }

        // Enforce: every selected job must belong to the declared customer —
        // a delivery note must never mingle jobs from different customers.
        $placeholders = implode(',', array_fill(0, count($jobIds), '?'));
        $checkStmt = $this->pdo->prepare("SELECT id, customer_id, job_number FROM jobs WHERE id IN ($placeholders) AND deleted_at IS NULL");
        $checkStmt->execute($jobIds);
        $foundJobs = $checkStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($foundJobs) !== count($jobIds)) {
            echo Response::error('One or more selected jobs could not be found', 400);
            return;
        }
        foreach ($foundJobs as $job) {
            if ((int)$job['customer_id'] !== (int)$data['customer_id']) {
                http_response_code(409);
                echo Response::error("Job {$job['job_number']} belongs to a different customer — a delivery note cannot mix jobs from different customers", 409);
                return;
            }
        }

        $this->pdo->beginTransaction();
        try {
            $noteId = $this->db->create([
                'delivery_note_number' => $this->generateNumber(),
                'customer_id' => $data['customer_id'],
                'delivery_date' => $data['delivery_date'] ?? date('Y-m-d'),
                'notes' => $data['notes'] ?? null,
                'received_by' => $data['received_by'] ?? null,
                'received_at' => !empty($data['received_by']) ? date('Y-m-d H:i:s') : null,
            ]);

            $descriptions = $data['descriptions'] ?? [];
            $insertJobStmt = $this->pdo->prepare(
                "INSERT INTO delivery_note_jobs (delivery_note_id, job_id, description) VALUES (?, ?, ?)"
            );
            foreach ($jobIds as $jobId) {
                $insertJobStmt->execute([$noteId, $jobId, $descriptions[$jobId] ?? null]);
            }

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            http_response_code(500);
            echo Response::error('Failed to create delivery note: ' . $e->getMessage(), 500);
            return;
        }

        $note = $this->getDeliveryNoteById($noteId);
        $this->audit->logCreate('DeliveryNote', $noteId, $note);

        http_response_code(201);
        echo Response::success($note, 'Delivery note created', 201);
    }

    private function update($id) {
        $existing = $this->db->getById($id);
        if (!$existing) { http_response_code(404); echo Response::error('Delivery note not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);

        // job_ids is optional on update -- omit it entirely to just edit date/notes/received_by
        // without touching the job list. When present, it fully replaces the set (same
        // same-customer-only rule as create()).
        $jobIds = null;
        if (array_key_exists('job_ids', $data)) {
            $jobIds = is_array($data['job_ids']) ? $data['job_ids'] : [];
            if (empty($jobIds)) { echo Response::error('At least one job is required', 400); return; }

            $placeholders = implode(',', array_fill(0, count($jobIds), '?'));
            $checkStmt = $this->pdo->prepare("SELECT id, customer_id, job_number FROM jobs WHERE id IN ($placeholders) AND deleted_at IS NULL");
            $checkStmt->execute($jobIds);
            $foundJobs = $checkStmt->fetchAll(PDO::FETCH_ASSOC);

            if (count($foundJobs) !== count($jobIds)) {
                echo Response::error('One or more selected jobs could not be found', 400);
                return;
            }
            foreach ($foundJobs as $job) {
                if ((int)$job['customer_id'] !== (int)$existing['customer_id']) {
                    http_response_code(409);
                    echo Response::error("Job {$job['job_number']} belongs to a different customer — a delivery note cannot mix jobs from different customers", 409);
                    return;
                }
            }
        }

        $updates = [];
        foreach (['delivery_date', 'notes'] as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }
        if (array_key_exists('received_by', $data)) {
            $updates['received_by'] = $data['received_by'] ?: null;
            $updates['received_at'] = $data['received_by'] ? ($existing['received_at'] ?? date('Y-m-d H:i:s')) : null;
        }

        $this->pdo->beginTransaction();
        try {
            if (!empty($updates)) {
                $this->db->update($id, $updates);
            }
            if ($jobIds !== null) {
                $this->pdo->prepare("DELETE FROM delivery_note_jobs WHERE delivery_note_id = ?")->execute([$id]);
                $descriptions = $data['descriptions'] ?? [];
                $insertJobStmt = $this->pdo->prepare(
                    "INSERT INTO delivery_note_jobs (delivery_note_id, job_id, description) VALUES (?, ?, ?)"
                );
                foreach ($jobIds as $jobId) {
                    $insertJobStmt->execute([$id, $jobId, $descriptions[$jobId] ?? null]);
                }
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            http_response_code(500);
            echo Response::error('Failed to update delivery note: ' . $e->getMessage(), 500);
            return;
        }

        $updated = $this->getDeliveryNoteById($id);
        $this->audit->logUpdate('DeliveryNote', $id, $existing, $updated);
        echo Response::success($updated, 'Delivery note updated');
    }

    private function delete($id) {
        $note = $this->db->getById($id);
        if (!$note) { http_response_code(404); echo Response::error('Delivery note not found', 404); return; }
        $this->audit->logDelete('DeliveryNote', $id, $note);
        $this->db->delete($id);
        echo Response::success(null, 'Delivery note deleted');
    }

    private function downloadPdf($id) {
        $stmt = $this->pdo->prepare("
            SELECT dn.*, c.name as customer_name, c.billing_address as customer_billing_address,
                   c.city as customer_city, c.postal_code as customer_postal_code, c.country as customer_country,
                   c.vat_number as customer_vat_number, c.company_registration_number as customer_company_registration_number
            FROM delivery_notes dn LEFT JOIN customers c ON dn.customer_id = c.id WHERE dn.id = ? AND dn.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $note = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$note) { http_response_code(404); echo Response::error('Delivery note not found', 404); return; }

        $jobsStmt = $this->pdo->prepare("SELECT j.*, d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number FROM delivery_note_jobs dnj JOIN jobs j ON dnj.job_id = j.id LEFT JOIN devices d ON j.device_id = d.id WHERE dnj.delivery_note_id = ?");
        $jobsStmt->execute([$id]);
        $note['jobs'] = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);

        $pdfBytes = DocumentRenderer::deliveryNotePdf($note);
        $filename = DocumentRenderer::deliveryNotePdfFilename($note);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    private function sendEmail($id) {
        $note = $this->getDeliveryNoteById($id);
        if (!$note) { http_response_code(404); echo Response::error('Delivery note not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $toAddresses = [];
        if (!empty($data['to'])) {
            $toAddresses = is_array($data['to']) ? $data['to'] : [$data['to']];
        } else {
            $stmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
            $stmt->execute([$note['customer_id']]);
            $toAddresses = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        }

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $htmlBody = DocumentRenderer::deliveryNoteHtml($note);
        $textBody = DocumentRenderer::deliveryNoteText($note);
        $subject = "Delivery Note {$note['delivery_note_number']} from Burn Computers";

        $pdfBytes = DocumentRenderer::deliveryNotePdf($note);
        $attachments = [[
            'filename' => DocumentRenderer::deliveryNotePdfFilename($note),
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

        $this->audit->log('EMAIL_SENT', 'DeliveryNote', $id, null, ['to' => $toAddresses], 'Delivery note emailed to customer');
        echo Response::success(['sent_to' => $toAddresses], 'Delivery note emailed successfully');
    }

    // COUNT(*)+1 breaks the moment numbering isn't a dense gapless sequence (see
    // ChecklistsController::generateNumber() -- hit exactly this after a historical
    // renumbering pass). Hardened the same way here even though nothing renumbers
    // delivery notes today, so a future import/renumber can't silently reintroduce it.
    private function generateNumber() {
        $stmt = $this->pdo->query("
            SELECT delivery_note_number FROM delivery_notes
            WHERE delivery_note_number REGEXP '^DN-[0-9]{6}$'
            ORDER BY CAST(SUBSTRING(delivery_note_number, 4) AS UNSIGNED) DESC LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $next = $row ? ((int)substr($row['delivery_note_number'], 3) + 1) : 1;

        $candidate = 'DN-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        $check = $this->pdo->prepare("SELECT 1 FROM delivery_notes WHERE delivery_note_number = ?");
        while (true) {
            $check->execute([$candidate]);
            if (!$check->fetch()) break;
            $next++;
            $candidate = 'DN-' . str_pad($next, 6, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }
}
?>
