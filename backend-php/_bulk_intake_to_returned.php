<?php
require_once __DIR__ . '/config/database.php';

$jobs = $pdo->query("SELECT id, status FROM jobs WHERE status = 'intake' AND deleted_at IS NULL")->fetchAll();

$updateStmt = $pdo->prepare("UPDATE jobs SET status = 'returned', updated_at = NOW() WHERE id = ?");
$historyStmt = $pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, 'returned')");
$auditStmt = $pdo->prepare("
    INSERT INTO audit_log (user_id, action, entity_type, entity_id, old_values, new_values, timestamp)
    VALUES (1, 'STATUS_CHANGE', 'Job', ?, ?, ?, NOW())
");

$count = 0;
foreach ($jobs as $job) {
    $updateStmt->execute([$job['id']]);
    $historyStmt->execute([$job['id'], $job['status']]);
    $auditStmt->execute([
        $job['id'],
        json_encode(['status' => $job['status']]),
        json_encode(['status' => 'returned', 'reason' => 'Bulk correction: intake jobs marked returned']),
    ]);
    $count++;
}

echo json_encode(['updated_count' => $count]);
