<?php
// One-time migration: adds an optional contact-override to fault_reports so a report on a
// company account (e.g. Adcomp) can show a specific individual's name/address/phone/email on
// the PDF instead of the account's own -- without touching the shared customer record, which
// is used across that customer's other jobs/invoices too. Blank override fields fall back to
// the customer's own info at render time (see DocumentRenderer::faultReportContactRows()).
// Idempotent -- safe to re-run.
require_once __DIR__ . '/config/database.php';

foreach (['contact_name' => 'VARCHAR(255)', 'contact_address' => 'VARCHAR(500)', 'contact_phone' => 'VARCHAR(50)', 'contact_email' => 'VARCHAR(255)'] as $col => $type) {
    $exists = $pdo->query("SHOW COLUMNS FROM fault_reports LIKE '$col'")->fetch();
    if (!$exists) {
        $pdo->exec("ALTER TABLE fault_reports ADD COLUMN $col $type NULL");
    }
}

echo json_encode(['success' => true]);
