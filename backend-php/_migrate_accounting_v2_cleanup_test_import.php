<?php
// One-time cleanup: removes the synthetic test import (id 5, "TEST NEW TRANSACTION
// ONE/TWO") created 2026-08-09 to verify overlapping-file dedup behavior against real
// data. Not real financial data -- safe to delete outright rather than soft-delete.
require_once __DIR__ . '/config/database.php';

$stmt = $pdo->prepare("SELECT id, filename FROM accounting_imports WHERE filename = 'fnb_overlap_test.csv'");
$stmt->execute();
$import = $stmt->fetch();

if ($import) {
    $pdo->prepare("DELETE FROM accounting_transactions WHERE import_id = ?")->execute([$import['id']]);
    $pdo->prepare("DELETE FROM accounting_imports WHERE id = ?")->execute([$import['id']]);
    echo json_encode(['success' => true, 'message' => "Removed test import id {$import['id']} and its transactions"]);
} else {
    echo json_encode(['success' => true, 'message' => 'No test import found -- already clean']);
}
