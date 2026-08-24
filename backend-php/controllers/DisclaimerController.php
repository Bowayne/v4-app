<?php
require_once __DIR__ . '/../utils/DocumentRenderer.php';

// Standalone intake disclaimer/consent PDF -- printed for a walk-in, posted, or regular
// client to sign when a device is handed in. Deliberately separate from JobsController's job
// card PDF: this is a signed consent document, not an operational record, and per explicit
// instruction (2026-08-13) must never be folded into the quote/invoice/job card documents.
class DisclaimerController {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function handle($method, $jobId = null) {
        if ($method !== 'GET') { http_response_code(404); echo Response::error('Not found', 404); return; }
        $this->downloadPdf($jobId);
    }

    private function downloadPdf($jobId) {
        $context = [];
        if ($jobId) {
            $stmt = $this->pdo->prepare("
                SELECT j.job_number, j.stock_code, c.name as customer_name,
                       c.billing_address as customer_billing_address, c.city as customer_city,
                       c.postal_code as customer_postal_code, c.country as customer_country,
                       c.vat_number as customer_vat_number, c.company_registration_number as customer_company_registration_number,
                       d.brand as device_brand, d.model as device_model
                FROM jobs j
                LEFT JOIN customers c ON j.customer_id = c.id
                LEFT JOIN devices d ON j.device_id = d.id
                WHERE j.id = ? AND j.deleted_at IS NULL
            ");
            $stmt->execute([$jobId]);
            $context = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        $settingsStmt = $this->pdo->prepare("
            SELECT setting_key, setting_value FROM app_settings
            WHERE setting_key IN ('unclaimed_days_threshold', 'unclaimed_storage_fee_daily')
        ");
        $settingsStmt->execute();
        $settings = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $daysThreshold = (int)($settings['unclaimed_days_threshold'] ?? 90);
        $dailyRate = (float)($settings['unclaimed_storage_fee_daily'] ?? 15);

        $pdfBytes = DocumentRenderer::disclaimerPdf($context, $daysThreshold, $dailyRate);
        $filename = DocumentRenderer::disclaimerPdfFilename($context);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }
}
?>
