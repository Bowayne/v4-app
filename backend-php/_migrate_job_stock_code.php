<?php
// One-time, idempotent migration: adds jobs.stock_code (same convention/value space as
// checklists.stock_number -- a checklist created from a job inherits this, see
// ChecklistsController::create()).
require_once __DIR__ . '/config/database.php';

function jobStockCodeColumnExists($pdo) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'stock_code'
    ");
    $stmt->execute();
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

$added = false;
if (!jobStockCodeColumnExists($pdo)) {
    $pdo->exec("ALTER TABLE jobs ADD COLUMN stock_code VARCHAR(100) NULL AFTER job_number");
    $added = true;
}

echo json_encode(['success' => true, 'column_added' => $added]);
