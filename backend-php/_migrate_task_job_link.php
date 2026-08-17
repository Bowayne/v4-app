<?php
// One-time migration: adds tasks.job_id (links an auto-generated worklist item back to its
// job -- see utils/TaskAutomation.php) and backfills a task for every job that's currently
// approved (job.status = 'approved_admin', or has a quote with status = 'approved') but not
// yet finished, so existing work shows up on the worklist immediately, not just new approvals
// going forward. Idempotent -- safe to re-run.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/TaskAutomation.php';

$col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'job_id'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE tasks ADD COLUMN job_id INT NULL");
    $pdo->exec("ALTER TABLE tasks ADD FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL");
    $pdo->exec("ALTER TABLE tasks ADD INDEX (job_id)");
}

$finished = TaskAutomation::FINISHED_STATUSES;
$placeholders = implode(',', array_fill(0, count($finished), '?'));

$stmt = $pdo->prepare("
    SELECT DISTINCT j.id
    FROM jobs j
    WHERE j.deleted_at IS NULL
      AND j.status NOT IN ($placeholders)
      AND (
        j.status = 'approved_admin'
        OR j.status = 'in-progress'
        OR EXISTS (SELECT 1 FROM quotes q WHERE q.job_id = j.id AND q.status = 'approved' AND q.deleted_at IS NULL)
      )
");
$stmt->execute($finished);
$jobIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

foreach ($jobIds as $jobId) {
    TaskAutomation::ensureJobApprovedTask($pdo, (int)$jobId);
}

echo json_encode(['success' => true, 'backfilled_jobs' => count($jobIds)]);
