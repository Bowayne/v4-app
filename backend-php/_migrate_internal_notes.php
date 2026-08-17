<?php
// One-time, idempotent migration: adds internal_notes (staff/"Technical" only, never shown
// to clients or on any PDF -- see PermissionFilter::redactInternalNotes()) to jobs, quotes,
// and invoices. Independent per document, same as 'subject'.
require_once __DIR__ . '/config/database.php';

foreach (['jobs', 'quotes', 'invoices'] as $table) {
    $col = $pdo->query("SHOW COLUMNS FROM $table LIKE 'internal_notes'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN internal_notes TEXT NULL");
    }
}

echo json_encode(['success' => true]);
