<?php
// One-time fix (2026-08-09): AuditLogger::log() has always accepted a $description
// argument, and every caller passes a meaningful human-readable string, but the INSERT
// never included it -- audit_log has no description column at all, so it was silently
// discarded on every single call since the app's inception. Confirmed while
// investigating Cash Crusaders portal approvals (needed to distinguish portal vs
// staff-side actions and found the intended "via client portal by {staff}" text was
// never actually stored). Purely additive; existing rows just get description = NULL.
require_once __DIR__ . '/config/database.php';

try {
    $pdo->exec("ALTER TABLE audit_log ADD COLUMN description TEXT NULL AFTER new_values");
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'Duplicate column') === false) throw $e;
}

echo json_encode(['success' => true, 'message' => 'audit_log.description column added']);
