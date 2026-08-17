<?php
// One-time migration: adds tasks.busy_by (who last marked the task 'in_progress' via the
// "Mark As Busy" toggle in TaskSidebar.tsx) so admins can see who's actively working on a
// task, not just that it's in progress. Idempotent -- safe to re-run.
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'busy_by'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE tasks ADD COLUMN busy_by INT NULL");
    $pdo->exec("ALTER TABLE tasks ADD FOREIGN KEY (busy_by) REFERENCES users(id) ON DELETE SET NULL");
}

echo json_encode(['success' => true]);
