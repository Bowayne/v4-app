<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/../utils/DocumentRenderer.php';
require_once __DIR__ . '/../utils/Mailer.php';

// Statement of account for one customer: every issued (non-void, non-draft) invoice with a
// paid/outstanding summary. GET returns the JSON data the frontend renders on-screen; POST
// emails a PDF copy, same pattern as every other document type in this app.
class CustomerStatementController {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function handle($customerId, $method) {
        if ($method === 'GET') return $this->get($customerId);
        if ($method === 'POST') return $this->sendEmail($customerId);
        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function fetchStatement($customerId, $allStatuses = false) {
        $custStmt = $this->pdo->prepare("SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL");
        $custStmt->execute([$customerId]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) return [null, null, null];

        // An owner customer's statement always includes every branch's invoices too (explicit
        // business rule, 2026-08-11) -- e.g. Cool_Ninja's statement must show Heidedal/Maseru/
        // Queenstown's invoices alongside its own, not just invoices booked directly under the
        // owner's own customer_id. A branch's own statement stays scoped to itself.
        $branchStmt = $this->pdo->prepare("SELECT id, name FROM customers WHERE owner_customer_id = ? AND deleted_at IS NULL");
        $branchStmt->execute([$customerId]);
        $branches = $branchStmt->fetchAll(PDO::FETCH_ASSOC);
        $customerIds = array_merge([$customerId], array_column($branches, 'id'));
        $branchNames = array_column($branches, 'name', 'id');

        // Default view mirrors what's actually billed (drafts aren't real yet, voids were
        // cancelled) -- but a "full" statement, requested one-off via ?all_statuses=1, includes
        // every non-deleted invoice regardless of status for a complete historical record.
        $statusFilter = $allStatuses ? '' : "AND i.status IN ('sent', 'partial', 'paid')";
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $stmt = $this->pdo->prepare("
            SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.amount_paid, i.amount_remaining, i.status, i.customer_id,
                   d.brand as device_brand, d.model as device_model, j.job_number, j.stock_code
            FROM invoices i
            LEFT JOIN jobs j ON i.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE i.customer_id IN ($ph) AND i.deleted_at IS NULL $statusFilter
            ORDER BY i.invoice_date ASC, i.id ASC
        ");
        $stmt->execute($customerIds);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $invoiced = 0; $paid = 0; $outstanding = 0;
        foreach ($invoices as &$inv) {
            $device = trim(($inv['device_brand'] ?? '') . ' ' . ($inv['device_model'] ?? ''));
            $device = trim($device, "* \t\n\r"); // V3 import placeholder for unknown brand/model
            $inv['description'] = $device ?: null;
            // Only set for a branch's invoice on an owner's combined statement -- null for the
            // owner's own invoices and always on a branch's own (non-combined) statement, so
            // renderers can show a "Branch" column only when it's actually meaningful.
            $inv['branch_name'] = ((int)$inv['customer_id'] !== (int)$customerId) ? ($branchNames[$inv['customer_id']] ?? null) : null;
            unset($inv['device_brand'], $inv['device_model']);
            $invoiced += (float)$inv['total_amount'];
            $paid += (float)$inv['amount_paid'];
            $outstanding += (float)$inv['amount_remaining'];
        }
        unset($inv);

        $totals = [
            'invoiced' => number_format($invoiced, 2),
            'paid' => number_format($paid, 2),
            'outstanding' => number_format($outstanding, 2),
        ];

        return [$customer, $invoices, $totals];
    }

    private function get($customerId) {
        $allStatuses = ($_GET['all_statuses'] ?? '') === '1';
        [$customer, $invoices, $totals] = $this->fetchStatement($customerId, $allStatuses);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        if (($_GET['format'] ?? '') === 'pdf') {
            $asOf = date('Y-m-d');
            $pdfBytes = DocumentRenderer::statementPdf($customer, $invoices, $totals, $asOf);
            $filename = DocumentRenderer::statementPdfFilename($customer);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfBytes));
            echo $pdfBytes;
            exit;
        }

        echo Response::success([
            'customer' => ['id' => $customer['id'], 'name' => $customer['name'], 'phone' => $customer['phone']],
            'invoices' => $invoices,
            'totals' => $totals,
            'as_of' => date('Y-m-d'),
        ]);
    }

    private function sendEmail($customerId) {
        [$customer, $invoices, $totals] = $this->fetchStatement($customerId);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $toAddresses = [];
        if (!empty($data['to'])) {
            $toAddresses = is_array($data['to']) ? $data['to'] : [$data['to']];
        } else {
            $stmt = $this->pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
            $stmt->execute([$customerId]);
            $toAddresses = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'email');
        }

        if (empty($toAddresses)) {
            http_response_code(400);
            echo Response::error('No email address on file for this customer. Add one or specify a recipient.', 400);
            return;
        }

        $asOf = date('Y-m-d');
        $htmlBody = DocumentRenderer::statementHtml($customer, $invoices, $totals, $asOf);
        $textBody = DocumentRenderer::statementText($customer, $invoices, $totals, $asOf);
        $subject = "Statement of Account from Burn Computers — {$customer['name']}";

        $pdfBytes = DocumentRenderer::statementPdf($customer, $invoices, $totals, $asOf);
        $attachments = [[
            'filename' => DocumentRenderer::statementPdfFilename($customer),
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

        echo Response::success(['sent_to' => $toAddresses], 'Statement emailed successfully');
    }
}
?>
