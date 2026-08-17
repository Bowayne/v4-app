<?php
// Server-side mirror of frontend/src/lib/format.ts's status label maps -- used so the
// search box can match a human-typed status word/phrase (e.g. "pending approval",
// "repairing") against the machine status value stored in the DB (e.g. 'pending_approval',
// 'in-progress'), not just literal fields like job_number/customer name.
class StatusLabels {
    const JOB = [
        'pending_collection' => 'Pending Free Collection',
        'intake' => 'Received',
        'pending_approval' => 'Pending Approval',
        'approved_admin' => 'Approved (Admin)',
        'diagnosis' => 'Being Diagnosed',
        'in-progress' => 'Repair In Progress',
        'waiting_for_parts' => 'Waiting for Parts',
        'preparing_checklist' => 'Preparing Full Checklist',
        'ready_for_collection' => 'Ready for Collection/Delivery',
        'unclaimed' => 'Unclaimed',
        'returned' => 'Returned',
        'completed' => 'Completed',
        'invoiced' => 'Invoiced',
        'paid' => 'Paid',
        'void' => 'Cancelled',
        'cancelled_please_return' => 'Cancelled — Please Return',
        'cancelled_shop' => 'Cancelled — Shop',
    ];

    const QUOTE = [
        'draft' => 'Draft',
        'pending_approval' => 'Pending Approval',
        'sent' => 'Sent',
        'approved' => 'Approved',
        'declined' => 'Declined',
        'converted' => 'Converted',
        'waiting_for_parts' => 'Waiting for Parts',
    ];

    const INVOICE = [
        'draft' => 'Draft',
        'sent' => 'Unpaid',
        'partial' => 'Partial',
        'paid' => 'Paid',
        'void' => 'Void',
        'waiting_for_parts' => 'Waiting for Parts',
    ];

    // Word-level, bidirectional-prefix match: every word in the search phrase must be a
    // prefix of (or be prefixed by) at least one word in the label. Handles both a full
    // phrase typed against a multi-word label ("pending approval" -> "Pending Approval")
    // and a longer/shorter form of a single word ("repairing" -> "Repair" in "Repair In
    // Progress", since "repairing" starts with "repair").
    private static function labelMatchesSearch($label, $search) {
        $searchWords = preg_split('/\s+/', strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY);
        if (!$searchWords) return false;
        $labelWords = preg_split('/\s+/', strtolower(str_replace(['(', ')', '/', '-'], ' ', $label)), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($searchWords as $sw) {
            $matched = false;
            foreach ($labelWords as $lw) {
                if ($lw === '' || $sw === '') continue;
                if (strpos($lw, $sw) === 0 || strpos($sw, $lw) === 0) { $matched = true; break; }
            }
            if (!$matched) return false;
        }
        return true;
    }

    // Returns the list of status keys (from the given label map) whose label matches the
    // search phrase -- empty array if nothing matches (including for very short/generic
    // search terms that would otherwise match too broadly, e.g. single-letter searches).
    public static function matchingKeys($labelMap, $search) {
        $search = trim((string)$search);
        if (mb_strlen($search) < 3) return [];
        $matches = [];
        foreach ($labelMap as $key => $label) {
            if (self::labelMatchesSearch($label, $search)) {
                $matches[] = $key;
            }
        }
        return $matches;
    }
}
?>
