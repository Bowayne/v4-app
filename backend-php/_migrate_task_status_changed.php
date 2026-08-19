<?php
// One-time migration: adds tasks.status_changed_at so the UI can show how long a task has
// sat in its current status (pending/in_progress/completed) -- updated_at doesn't work for
// this since it bumps on ANY edit (title, due date, etc), not just a status change.
// Idempotent -- safe to re-run.
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'status_changed_at'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE tasks ADD COLUMN status_changed_at DATETIME NULL");
    // Backfill: updated_at is the closest available proxy for existing rows -- we don't know
    // their real last-status-change time, but it's a better guess than leaving them NULL
    // (which would show no age badge at all for every task that predates this column).
    $pdo->exec("UPDATE tasks SET status_changed_at = COALESCE(updated_at, created_at) WHERE status_changed_at IS NULL");
}

echo json_encode(['success' => true]);
