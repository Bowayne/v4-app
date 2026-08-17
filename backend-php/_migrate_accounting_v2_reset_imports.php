<?php
// One-time cleanup: the first import run (2026-08-09) used a fingerprint formula that
// silently dropped 53 genuinely-distinct same-day transactions (fixed in
// AccountingImportController.php). Nothing has been manually classified yet against
// this data (confirmed before writing this script), so it's safe to clear the 4 imports
// and their transactions and re-import cleanly with the fixed fingerprint. Does not
// touch accounting_categories/accounting_rules/invoices/payments.
require_once __DIR__ . '/config/database.php';

$pdo->exec("DELETE FROM accounting_transactions");
$pdo->exec("DELETE FROM accounting_imports");
$pdo->exec("ALTER TABLE accounting_transactions AUTO_INCREMENT = 1");
$pdo->exec("ALTER TABLE accounting_imports AUTO_INCREMENT = 1");

echo json_encode(['success' => true, 'message' => 'accounting_transactions and accounting_imports cleared, ready for clean re-import']);
