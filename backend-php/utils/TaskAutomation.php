<?php
// Auto-populates the staff Tasks worklist from jobs in active work -- quote.status becomes
// 'approved' (staff-side QuotesController::approveQuote() or portal-side
// PortalController::decideQuote()), or job.status becomes 'diagnosis', 'approved_admin',
// 'in-progress', or 're_quote_pending' -- puts a task on the job's own technician's worklist;
// the task completes itself once the job reaches a "the repair is done" status, or leaves
// 'in-progress' for anything other than another trigger status (JobsController::update()).
// Idempotent against any OPEN task (checked before insert) so re-triggering never creates a
// second active one -- but a job can pick up a fresh task after its previous one completed and
// it re-enters a trigger status later (e.g. sent back to Diagnosis for a re-check), so job_id
// is NOT unique across all tasks, only across non-completed ones.
class TaskAutomation {
    // Same "no longer active work" status set JobsController::list() already hides by
    // default -- once a job lands here the repair itself is done, so its worklist item
    // should auto-complete too. Staff can still manually reopen or re-complete either way.
    const FINISHED_STATUSES = ['ready_for_collection', 'unclaimed', 'returned', 'completed', 'invoiced', 'paid', 'void', 'cancelled_please_return', 'cancelled_shop'];

    public static function ensureJobApprovedTask($pdo, $jobId) {
        if (!$jobId) return;

        $existing = $pdo->prepare("SELECT id FROM tasks WHERE job_id = ? AND status != 'completed' AND deleted_at IS NULL");
        $existing->execute([$jobId]);
        if ($existing->fetch()) return; // already has an open one -- idempotent

        $stmt = $pdo->prepare("
            SELECT j.job_number, j.stock_code, j.created_by, d.brand, d.model
            FROM jobs j LEFT JOIN devices d ON j.device_id = d.id
            WHERE j.id = ? AND j.deleted_at IS NULL
        ");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return;

        $device = trim(($job['brand'] ?? '') . ' ' . ($job['model'] ?? ''));
        $label = $job['stock_code'] ?: $job['job_number'];
        $title = "Repair: $label" . ($device !== '' ? " -- $device" : '');

        // Falls back to the administrator account (id 1) on the rare legacy job with no
        // recorded creator -- tasks.assigned_to/created_by have no "system" user to use instead.
        $assignedTo = $job['created_by'] ?: 1;

        $pdo->prepare("
            INSERT INTO tasks (title, status, priority, assigned_to, visibility, created_by, job_id, status_changed_at)
            VALUES (?, 'pending', 'normal', ?, 'private', ?, ?, NOW())
        ")->execute([$title, $assignedTo, $assignedTo, $jobId]);
    }

    public static function completeJobTasks($pdo, $jobId) {
        if (!$jobId) return;
        $pdo->prepare("
            UPDATE tasks SET status = 'completed', completed_at = NOW(), status_changed_at = NOW()
            WHERE job_id = ? AND status != 'completed' AND deleted_at IS NULL
        ")->execute([$jobId]);
    }

    // Called right after an invoice is created for a job (InvoicesController::create() and
    // QuotesController::convertToInvoice() both bypass each other with their own raw INSERT,
    // so each calls this separately) -- staff kept finding the job still showing its old
    // pre-invoice status (e.g. "Repair In Progress") after billing it, since nothing set
    // job.status = 'invoiced' automatically; it only ever moved via the manual status dropdown.
    // No-ops if the job's already 'paid' or 'void' -- those are further along / terminal, and
    // a later invoice on the same job (e.g. a top-up) shouldn't regress that state back down.
    public static function markJobInvoiced($pdo, $jobId, $audit = null) {
        if (!$jobId) return;
        $stmt = $pdo->prepare("SELECT status FROM jobs WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || in_array($job['status'], ['invoiced', 'paid', 'void'], true)) return;

        $oldStatus = $job['status'];
        $pdo->prepare("UPDATE jobs SET status = 'invoiced' WHERE id = ?")->execute([$jobId]);
        $pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, ?, 'invoiced')")
            ->execute([$jobId, $oldStatus]);
        if ($audit) $audit->logStatusChange('Job', $jobId, $oldStatus, 'invoiced', 'Auto-set when invoice created');
        self::completeJobTasks($pdo, $jobId);
    }
}
?>
