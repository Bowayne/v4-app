<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/Mailer.php';

// Per-job messaging thread between staff (this controller) and the client portal
// (PortalController::messages*). Staff sees everything, including internal (staff-only)
// notes; the portal only ever sees/creates non-internal messages. New customer messages
// email a staff notification; new staff (non-internal) messages email the customer.
class JobMessagesController {
    protected $pdo;
    protected $audit;
    protected $currentUser;

    // $payload comes from JobsController, itself the verified token payload returned by
    // requireStaffAuth() at the index.php route level -- not $_SESSION, so it's safe to
    // trust directly (see currentStaffName()'s original caution about $_SESSION specifically).
    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    public function handle($jobId, $method, $messageId = null) {
        if ($method === 'GET' && !$messageId) return $this->list($jobId);
        if ($method === 'POST' && !$messageId) return $this->create($jobId);
        if ($method === 'PUT' && $messageId) return $this->update($jobId, $messageId);
        if ($method === 'DELETE' && $messageId) return $this->delete($jobId, $messageId);
        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function currentStaffName() {
        $userId = $this->currentUser['user_id'] ?? null;
        if (!$userId) return 'Staff';
        $stmt = $this->pdo->prepare("SELECT full_name, username FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return $user ? ($user['full_name'] ?: $user['username']) : 'Staff';
    }

    // Read-only messaging mode: the message list stays fully visible (including internal
    // staff notes), only compose/send/delete are blocked.
    private function requireSendAllowed() {
        $mode = $this->currentUser['permissions']['messaging']['mode'] ?? 'full';
        if ($mode === 'read_only') {
            http_response_code(403);
            echo Response::error('You have read-only access to messages', 403);
            return false;
        }
        return true;
    }

    private function list($jobId) {
        $stmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE job_id = ? AND deleted_at IS NULL ORDER BY created_at ASC");
        $stmt->execute([$jobId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Opening the thread as staff clears the staff-unread flag on any customer messages.
        $this->pdo->prepare("UPDATE job_messages SET read_by_staff = 1 WHERE job_id = ? AND sender_type = 'customer' AND read_by_staff = 0")
            ->execute([$jobId]);

        echo Response::success($messages);
    }

    private function create($jobId) {
        if (!$this->requireSendAllowed()) return;
        $jobStmt = $this->pdo->prepare("SELECT j.*, c.name as customer_name FROM jobs j LEFT JOIN customers c ON j.customer_id = c.id WHERE j.id = ? AND j.deleted_at IS NULL");
        $jobStmt->execute([$jobId]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) { http_response_code(404); echo Response::error('Job not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['message'] ?? ''))) {
            echo Response::error('Message text is required', 400);
            return;
        }
        $isInternal = !empty($data['is_internal']) ? 1 : 0;
        $senderName = $this->currentStaffName();

        $stmt = $this->pdo->prepare("
            INSERT INTO job_messages (job_id, sender_type, sender_name, message, is_internal, read_by_staff, read_by_customer)
            VALUES (?, 'staff', ?, ?, ?, 1, 0)
        ");
        $stmt->execute([$jobId, $senderName, trim($data['message']), $isInternal]);
        $messageId = $this->pdo->lastInsertId();

        $this->audit->logCreate('JobMessage', $messageId, ['job_id' => $jobId, 'is_internal' => $isInternal]);

        // Internal notes never reach the customer, so no notification for those.
        if (!$isInternal) {
            $this->notifyCustomer($job, $senderName, trim($data['message']));
        }

        $getStmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ?");
        $getStmt->execute([$messageId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Message sent', 201);
    }

    // Staff can only edit their own side of the conversation -- no time limit, but only while
    // it's unread: once the customer has opened the thread and seen it (read_by_customer),
    // it's locked, same cutoff as delete() below.
    private function update($jobId, $messageId) {
        if (!$this->requireSendAllowed()) return;
        $stmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ? AND job_id = ? AND deleted_at IS NULL");
        $stmt->execute([$messageId, $jobId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) { http_response_code(404); echo Response::error('Message not found', 404); return; }
        if ($message['sender_type'] !== 'staff') {
            http_response_code(403);
            echo Response::error('Only staff-sent messages can be edited', 403);
            return;
        }
        if (!empty($message['read_by_customer'])) {
            http_response_code(403);
            echo Response::error('This has already been read by the customer and can no longer be edited', 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['message'] ?? ''))) {
            echo Response::error('Message text is required', 400);
            return;
        }

        $this->pdo->prepare("UPDATE job_messages SET message = ?, edited_at = NOW() WHERE id = ?")
            ->execute([trim($data['message']), $messageId]);
        $this->audit->logUpdate('JobMessage', $messageId, $message, ['message' => trim($data['message'])]);

        $getStmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ?");
        $getStmt->execute([$messageId]);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Message updated');
    }

    // Staff can only delete their own side of the conversation (sender_type = 'staff') --
    // never a customer's message, so there's no way to quietly erase what a customer said.
    // No time limit on deleting -- but once the customer has opened the thread and seen it
    // (read_by_customer), it's locked, same cutoff as update() above.
    private function delete($jobId, $messageId) {
        if (!$this->requireSendAllowed()) return;
        $stmt = $this->pdo->prepare("SELECT * FROM job_messages WHERE id = ? AND job_id = ? AND deleted_at IS NULL");
        $stmt->execute([$messageId, $jobId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) { http_response_code(404); echo Response::error('Message not found', 404); return; }
        if ($message['sender_type'] !== 'staff') {
            http_response_code(403);
            echo Response::error('Only staff-sent messages can be deleted', 403);
            return;
        }
        if (!empty($message['read_by_customer'])) {
            http_response_code(403);
            echo Response::error('This has already been read by the customer and can no longer be deleted', 403);
            return;
        }

        $this->pdo->prepare("UPDATE job_messages SET deleted_at = NOW() WHERE id = ?")->execute([$messageId]);
        $this->audit->logDelete('JobMessage', $messageId, $message);
        echo Response::success(null, 'Message deleted');
    }

    private function notifyCustomer($job, $senderName, $message) {
        $emailStmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
        $emailStmt->execute([$job['customer_id']]);
        $toAddresses = array_column($emailStmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        if (empty($toAddresses)) return;

        $link = 'https://www.burncomputers.co.za/v4/portal/jobs/' . $job['id'];
        $subject = "New message on Job {$job['job_number']} from Burn Computers";
        $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;'>"
            . "<p>Hi {$job['customer_name']},</p>"
            . "<p><strong>{$senderName}</strong> sent a new message on your job <strong>{$job['job_number']}</strong>:</p>"
            . "<p style='padding:12px;background:#f3f4f6;border-radius:6px;'>" . nl2br(htmlspecialchars($message)) . "</p>"
            . "<p><a href='{$link}'>View and reply in the client portal</a></p>"
            . "<p style='color:#666;font-size:13px;'>Burn Computers</p></div>";
        $textBody = "{$senderName} sent a new message on your job {$job['job_number']}:\n\n{$message}\n\nView and reply: {$link}\n\nBurn Computers";

        $mailer = new Mailer();
        $mailer->send($toAddresses, $subject, $htmlBody, $textBody);
    }
}
?>
