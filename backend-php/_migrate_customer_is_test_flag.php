<?php
// One-time, idempotent migration: adds customers.is_test -- marks a customer as a demo/mock
// account (e.g. the "Test Customer" used to show prospective new clients how the client portal
// works) so its jobs/quotes/invoices/checklists can be excluded from real staff-facing listings
// without deleting the account or its demo data. Also flags the existing "Test Customer" (id 232)
// once the column exists.
require_once __DIR__ . '/config/database.php';

function isTestColumnExists($pdo) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'is_test'
    ");
    $stmt->execute();
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

$added = false;
if (!isTestColumnExists($pdo)) {
    $pdo->exec("ALTER TABLE customers ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER name");
    $added = true;
}

$stmt = $pdo->prepare("UPDATE customers SET is_test = 1 WHERE id = 232 AND is_test = 0");
$stmt->execute();
$flagged = $stmt->rowCount();

echo json_encode(['success' => true, 'column_added' => $added, 'customer_232_flagged' => $flagged]);
