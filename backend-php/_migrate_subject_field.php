<?php
// One-time, idempotent migration: adds an optional 'subject' line to jobs, quotes, and
// invoices -- independent per document (not shared/synced like customer_complaint/result),
// shown on that document's PDF only when actually filled in.
require_once __DIR__ . '/config/database.php';

foreach (['jobs', 'quotes', 'invoices'] as $table) {
    $col = $pdo->query("SHOW COLUMNS FROM $table LIKE 'subject'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN subject VARCHAR(255) NULL");
    }
}

echo json_encode(['success' => true]);
