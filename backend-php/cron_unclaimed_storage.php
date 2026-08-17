<?php
// Daily cron entry point (CLI). Two jobs in one script, both gated behind
// app_settings.unclaimed_auto_billing_enabled (default '0' -- OFF):
//
//   1. Any job sitting in 'ready_for_collection' for >= unclaimed_days_threshold days (default
//      90, measured from job_status_history's most recent transition into that status) flips
//      to 'unclaimed'.
//   2. Every job currently 'unclaimed' gets its invoice's storage-fee line item recomputed to
//      unclaimed_storage_fee_daily (default R15) x days since it became unclaimed. If the job
//      has no open (sent/partial) invoice, one is created to carry the fee. The line item is
//      replaced in place each run (matched by a 'storage_fee' marker in the JSON), not
//      appended, so re-running daily doesn't pile up duplicate lines.
//
// Deliberately does NOT ever sell, dispose of, or otherwise act on the physical device --
// South African law requires a court judgment (small claims/magistrate's court) and a Sheriff's
// sale in execution for that; a lien only gives a right to *retain* goods, not to sell them.
// That step stays a manual, human, off-system process.
//
// Also deliberately left OFF by default: charging this fee is only on solid legal footing if
// the 90-day deadline and R15/day consequence were disclosed to the customer up front (on the
// job intake form / quote), per the Consumer Protection Act's estimate regulations. Don't flip
// unclaimed_auto_billing_enabled to '1' until that wording is actually in front of customers.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';
require_once __DIR__ . '/utils/TaskAutomation.php';

$audit = new AuditLogger($pdo, null);

$settingsStmt = $pdo->prepare("
    SELECT setting_key, setting_value FROM app_settings
    WHERE setting_key IN ('unclaimed_auto_billing_enabled', 'unclaimed_days_threshold', 'unclaimed_storage_fee_daily')
");
$settingsStmt->execute();
$settings = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);

$enabled = ($settings['unclaimed_auto_billing_enabled'] ?? '0') === '1';
$daysThreshold = (int)($settings['unclaimed_days_threshold'] ?? 90);
$dailyRate = (float)($settings['unclaimed_storage_fee_daily'] ?? 15);

if (!$enabled) {
    echo "unclaimed_auto_billing_enabled is off. Skipping.\n";
    exit;
}

// -- Step 1: ready_for_collection -> unclaimed after $daysThreshold days --------------------
$stmt = $pdo->prepare("
    SELECT j.id,
           (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'ready_for_collection') as became_ready_at
    FROM jobs j
    WHERE j.status = 'ready_for_collection' AND j.deleted_at IS NULL
");
$stmt->execute();
$candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

$flipped = 0;
foreach ($candidates as $c) {
    if (!$c['became_ready_at']) continue;
    $daysWaiting = (int)((strtotime('today') - strtotime(date('Y-m-d', strtotime($c['became_ready_at'])))) / 86400);
    if ($daysWaiting < $daysThreshold) continue;

    $pdo->prepare("UPDATE jobs SET status = 'unclaimed' WHERE id = ?")->execute([$c['id']]);
    $pdo->prepare("INSERT INTO job_status_history (job_id, from_status, to_status) VALUES (?, 'ready_for_collection', 'unclaimed')")
        ->execute([$c['id']]);
    $audit->logStatusChange('Job', $c['id'], 'ready_for_collection', 'unclaimed', "Uncollected for $daysWaiting days (threshold $daysThreshold)");
    TaskAutomation::completeJobTasks($pdo, $c['id']);
    $flipped++;
}
echo "$flipped job(s) flipped to unclaimed.\n";

// -- Step 2: accrue storage fee on every currently-unclaimed job's invoice ------------------
$stmt = $pdo->prepare("
    SELECT j.id, j.customer_id,
           (SELECT MAX(changed_at) FROM job_status_history jsh WHERE jsh.job_id = j.id AND jsh.to_status = 'unclaimed') as became_unclaimed_at
    FROM jobs j
    WHERE j.status = 'unclaimed' AND j.deleted_at IS NULL
");
$stmt->execute();
$unclaimedJobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$billed = 0;
$skipped = 0;
foreach ($unclaimedJobs as $job) {
    if (!$job['became_unclaimed_at']) continue;
    $daysUnclaimed = max(1, (int)((strtotime('today') - strtotime(date('Y-m-d', strtotime($job['became_unclaimed_at'])))) / 86400) + 1);
    $storageAmount = round($daysUnclaimed * $dailyRate, 2);

    $invStmt = $pdo->prepare("
        SELECT * FROM invoices WHERE job_id = ? AND status IN ('sent', 'partial') AND deleted_at IS NULL
        ORDER BY created_at DESC LIMIT 1
    ");
    $invStmt->execute([$job['id']]);
    $invoice = $invStmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        $invNumStmt = $pdo->query("SELECT COUNT(*) as c FROM invoices WHERE invoice_number LIKE 'INV-%'");
        $invNumber = 'INV-' . str_pad($invNumStmt->fetch(PDO::FETCH_ASSOC)['c'] + 1, 6, '0', STR_PAD_LEFT);
        $today = date('Y-m-d');
        $pdo->prepare("
            INSERT INTO invoices (invoice_number, job_id, customer_id, invoice_date, due_date, line_items_json,
                subtotal_before_discount, discount_amount, subtotal_after_discount, vat_enabled, vat_rate, tax_amount,
                total_amount, amount_paid, amount_remaining, status)
            VALUES (?, ?, ?, ?, ?, '[]', 0, 0, 0, 0, 0, 0, 0, 0, 0, 'sent')
        ")->execute([$invNumber, $job['id'], $job['customer_id'], $today, $today]);
        $invoiceId = $pdo->lastInsertId();
        $invStmt2 = $pdo->prepare("SELECT * FROM invoices WHERE id = ?");
        $invStmt2->execute([$invoiceId]);
        $invoice = $invStmt2->fetch(PDO::FETCH_ASSOC);
        $audit->log('CREATE', 'Invoice', $invoiceId, null, null, "Auto-created to carry storage fee for unclaimed job #{$job['id']}");
    }

    // Percentage discounts recalculated off an inflated (storage-fee-included) subtotal would
    // hand the customer an unintended bigger discount on the storage fee too -- skip those
    // invoices for manual handling rather than risk getting the math wrong on a real bill.
    if (($invoice['discount_type'] ?? null) === 'percentage' && (float)($invoice['discount_amount'] ?? 0) > 0) {
        echo "  Skipped invoice {$invoice['invoice_number']} (job #{$job['id']}): percentage discount, needs manual storage-fee handling.\n";
        $skipped++;
        continue;
    }

    $lineItems = json_decode($invoice['line_items_json'] ?? '[]', true) ?: [];
    $lineItems = array_values(array_filter($lineItems, function ($item) { return empty($item['storage_fee']); }));
    $lineItems[] = [
        'description' => "Storage Fee (Unclaimed Item, Day $daysUnclaimed)",
        'qty' => 1,
        'rate' => $storageAmount,
        'amount' => $storageAmount,
        'storage_fee' => true,
    ];

    $subtotal = 0;
    foreach ($lineItems as $item) { $subtotal += (float)($item['amount'] ?? 0); }
    $discountAmount = (float)($invoice['discount_amount'] ?? 0);
    $subtotalAfter = $subtotal - $discountAmount;
    $totalAmount = $subtotalAfter + (float)($invoice['tax_amount'] ?? 0);
    $amountRemaining = $totalAmount - (float)($invoice['amount_paid'] ?? 0);

    $pdo->prepare("
        UPDATE invoices SET line_items_json = ?, subtotal_before_discount = ?, subtotal_after_discount = ?,
            total_amount = ?, amount_remaining = ? WHERE id = ?
    ")->execute([json_encode($lineItems), $subtotal, $subtotalAfter, $totalAmount, $amountRemaining, $invoice['id']]);

    $billed++;
}
echo "$billed invoice(s) had their storage fee updated" . ($skipped ? ", $skipped skipped (percentage discount)" : '') . ".\n";

echo "Done.\n";
