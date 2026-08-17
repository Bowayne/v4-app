<?php
// One-time addition (2026-08-10): tracks who decided a quote (approved/declined) and
// when, on the quote itself -- requested after investigating Cash Crusaders portal
// approvals, where this info only lived in the audit log (and wasn't even queryable by
// admin/client name specifically). Purely additive.
require_once __DIR__ . '/config/database.php';

foreach ([
    "ALTER TABLE quotes ADD COLUMN decided_at DATETIME NULL AFTER declined_reason",
    "ALTER TABLE quotes ADD COLUMN decided_by VARCHAR(255) NULL AFTER decided_at",
] as $sql) {
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate column') === false) throw $e;
    }
}

echo json_encode(['success' => true, 'message' => 'quotes.decided_at / decided_by columns added']);
