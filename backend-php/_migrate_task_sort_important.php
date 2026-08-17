<?php
// One-time migration: adds tasks.is_important (manager-only "flag as urgent" toggle) and
// tasks.sort_order (persists drag-and-drop manual ordering on the Tasks page). Idempotent --
// safe to re-run. sort_order is seeded from existing creation order so "Manual" mode starts
// out matching what staff already see today (newest first) rather than an arbitrary DB order.
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'is_important'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE tasks ADD COLUMN is_important TINYINT(1) NOT NULL DEFAULT 0");
}

$col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'sort_order'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE tasks ADD COLUMN sort_order INT NOT NULL DEFAULT 0");

    $ids = $pdo->query("SELECT id FROM tasks WHERE deleted_at IS NULL ORDER BY created_at DESC")->fetchAll(PDO::FETCH_COLUMN);
    $update = $pdo->prepare("UPDATE tasks SET sort_order = ? WHERE id = ?");
    $order = 0;
    foreach ($ids as $id) {
        $update->execute([$order, $id]);
        $order += 10;
    }
}

echo json_encode(['success' => true]);
