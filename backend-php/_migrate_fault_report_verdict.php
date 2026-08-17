<?php
// One-time, idempotent migration: adds two fully-editable fields to fault_reports needed by
// the redesigned card-style PDF template (2026-08-11) -- a free-text verdict banner (e.g.
// "FINAL ASSESSMENT: TOTAL LOSS -- NOT ECONOMICALLY REPAIRABLE") shown at the bottom of the
// report, and the signing technician's role/title line under their name. Both nullable so
// every existing fault report keeps rendering exactly as it did before (DocumentRenderer falls
// back to the old fixed strings when empty).
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM fault_reports LIKE 'verdict'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE fault_reports ADD COLUMN verdict VARCHAR(255) NULL AFTER is_netr");
}

$col = $pdo->query("SHOW COLUMNS FROM fault_reports LIKE 'technician_role'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE fault_reports ADD COLUMN technician_role VARCHAR(150) NULL AFTER technician_name");
}

echo json_encode(['success' => true, 'columns_ready' => true]);
