<?php
// Computes per-job turnaround-time stage durations from job_status_history, for both the
// customer-facing portal (per job) and the admin-only aggregate report. Historical V3-imported
// jobs (807 of them) have no status_history rows -- they were created directly with their
// final imported status, and V3 itself never tracked stage-by-stage timestamps to backfill
// from -- so turnaround numbers are only available for jobs whose status has changed at least
// once since living in V4. That's a real, known gap for old data, not a bug.
//
// "Time to approval/decline" is approximated from the linked quote's updated_at (the closest
// timestamp available) rather than a true quote-decision history log, since quotes don't have
// their own status_history table -- good enough for a first version, flagged here rather than
// silently presented as exact.
class Turnaround {
    // Returns null fields where the relevant transition never happened for this job.
    public static function forJob($pdo, $job) {
        $stmt = $pdo->prepare("SELECT * FROM job_status_history WHERE job_id = ? ORDER BY changed_at ASC");
        $stmt->execute([$job['id']]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $intakeAt = $job['created_at'];
        $result = [
            'intake_to_decision_hours' => null,
            'decision_to_ready_hours' => null,
            'waiting_for_parts_hours' => null,
            'ready_to_returned_hours' => null,
            'total_hours' => null,
        ];

        // Approval/decline proxy: most recent quote linked to this job.
        $qStmt = $pdo->prepare("SELECT status, updated_at FROM quotes WHERE job_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 1");
        $qStmt->execute([$job['id']]);
        $quote = $qStmt->fetch(PDO::FETCH_ASSOC);
        $decisionAt = null;
        if ($quote && in_array($quote['status'], ['approved', 'declined', 'converted'])) {
            $decisionAt = $quote['updated_at'];
            $result['intake_to_decision_hours'] = self::hoursBetween($intakeAt, $decisionAt);
        }

        $firstReadyAt = null;
        $firstCompletedAt = null;
        $waitingSeconds = 0;
        $waitingStart = null;

        foreach ($history as $row) {
            $status = strtolower($row['to_status']);
            if (!$firstReadyAt && $status === 'ready_for_collection') $firstReadyAt = $row['changed_at'];
            if (!$firstCompletedAt && $status === 'completed') $firstCompletedAt = $row['changed_at'];

            if ($status === 'waiting_for_parts') {
                $waitingStart = $row['changed_at'];
            } elseif ($waitingStart) {
                $waitingSeconds += (strtotime($row['changed_at']) - strtotime($waitingStart));
                $waitingStart = null;
            }
        }
        if ($waitingSeconds > 0) $result['waiting_for_parts_hours'] = round($waitingSeconds / 3600, 1);

        if ($decisionAt && $firstReadyAt) {
            $result['decision_to_ready_hours'] = self::hoursBetween($decisionAt, $firstReadyAt);
        }
        if ($firstReadyAt && $firstCompletedAt) {
            $result['ready_to_returned_hours'] = self::hoursBetween($firstReadyAt, $firstCompletedAt);
        }
        if ($firstCompletedAt) {
            $result['total_hours'] = self::hoursBetween($intakeAt, $firstCompletedAt);
        }

        return $result;
    }

    // Admin-only aggregate: averages each stage across every job with history, optionally
    // date-ranged by intake_date.
    public static function averages($pdo, $fromDate = null, $toDate = null) {
        $where = "j.deleted_at IS NULL";
        $params = [];
        if ($fromDate) { $where .= " AND j.intake_date >= :from"; $params[':from'] = $fromDate; }
        if ($toDate) { $where .= " AND j.intake_date <= :to"; $params[':to'] = $toDate; }

        $stmt = $pdo->prepare("SELECT j.* FROM jobs j WHERE $where AND EXISTS (SELECT 1 FROM job_status_history h WHERE h.job_id = j.id)");
        $stmt->execute($params);
        $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $buckets = [
            'intake_to_decision_hours' => [],
            'decision_to_ready_hours' => [],
            'waiting_for_parts_hours' => [],
            'ready_to_returned_hours' => [],
            'total_hours' => [],
        ];
        foreach ($jobs as $job) {
            $t = self::forJob($pdo, $job);
            foreach ($buckets as $key => &$values) {
                if ($t[$key] !== null) $values[] = $t[$key];
            }
        }

        $averages = [];
        foreach ($buckets as $key => $values) {
            $averages[$key] = $values ? round(array_sum($values) / count($values), 1) : null;
        }
        $averages['sample_size'] = count($jobs);
        return $averages;
    }

    private static function hoursBetween($a, $b) {
        return round((strtotime($b) - strtotime($a)) / 3600, 1);
    }
}
?>
