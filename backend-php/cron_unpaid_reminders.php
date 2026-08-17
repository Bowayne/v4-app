<?php
// Daily cron entry point (CLI). Fires once a month, on app_settings.unpaid_reminder_day_of_month,
// emailing every customer who has any outstanding (sent/partial) invoice balance a single
// consolidated reminder listing all of them. last_run guards against sending twice if the
// cron happens to run more than once on the trigger day.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';
require_once __DIR__ . '/utils/Mailer.php';

$audit = new AuditLogger($pdo, null);

$settingsStmt = $pdo->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('unpaid_reminder_day_of_month', 'unpaid_reminder_last_run')");
$settingsStmt->execute();
$settings = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);

$dayOfMonth = (int)($settings['unpaid_reminder_day_of_month'] ?? 0);
$lastRun = $settings['unpaid_reminder_last_run'] ?? null;
$today = date('Y-m-d');
$todayDay = (int)date('j');

if ($dayOfMonth < 1) {
    echo "No reminder day configured. Skipping.\n";
    exit;
}
// Clamp the same way recurring invoices do -- e.g. day 31 fires on Feb's 28th/29th instead
// of never firing that month.
$daysInThisMonth = (int)date('t');
$effectiveDay = min($dayOfMonth, $daysInThisMonth);

if ($todayDay !== $effectiveDay) {
    echo "Not the reminder day (today is day $todayDay, configured for day $effectiveDay this month). Skipping.\n";
    exit;
}
if ($lastRun && date('Y-m', strtotime($lastRun)) === date('Y-m')) {
    echo "Already ran this month ($lastRun). Skipping.\n";
    exit;
}

$stmt = $pdo->prepare("
    SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.amount_remaining, c.id as customer_id, c.name as customer_name
    FROM invoices i
    JOIN customers c ON i.customer_id = c.id
    WHERE i.status IN ('sent', 'partial') AND i.deleted_at IS NULL AND i.amount_remaining > 0 AND c.deleted_at IS NULL
    ORDER BY c.name, i.invoice_date
");
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$byCustomer = [];
foreach ($rows as $row) {
    $byCustomer[$row['customer_id']]['name'] = $row['customer_name'];
    $byCustomer[$row['customer_id']]['invoices'][] = $row;
}

echo count($byCustomer) . " customer(s) with an outstanding balance.\n";

foreach ($byCustomer as $customerId => $data) {
    $emailStmt = $pdo->prepare("SELECT email FROM customer_emails WHERE customer_id = ? AND is_active = 1");
    $emailStmt->execute([$customerId]);
    $toAddresses = array_column($emailStmt->fetchAll(PDO::FETCH_ASSOC), 'email');

    if (!$toAddresses) {
        echo "  Skipped {$data['name']}: no active email on file.\n";
        continue;
    }

    $total = 0;
    $lines = [];
    $rowsHtml = '';
    foreach ($data['invoices'] as $inv) {
        $total += (float)$inv['amount_remaining'];
        $lines[] = "  {$inv['invoice_number']} ({$inv['invoice_date']}): R " . number_format((float)$inv['amount_remaining'], 2) . " outstanding";
        $rowsHtml .= "<tr><td style='padding:6px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['invoice_date']) . "</td>"
            . "<td style='padding:6px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['invoice_number']) . "</td>"
            . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>R " . number_format((float)$inv['amount_remaining'], 2) . "</td></tr>";
    }

    $subject = "Outstanding Balance Reminder from Burn Computers";
    $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;'>"
        . "<h2 style='color:#dc2626;'>Outstanding Balance Reminder</h2>"
        . "<p>Hi " . htmlspecialchars($data['name']) . ",</p>"
        . "<p>Our records show the following invoice(s) still awaiting payment:</p>"
        . "<table style='width:100%;border-collapse:collapse;'><thead><tr style='background:#f3f4f6;'>"
        . "<th style='text-align:left;padding:6px;'>Date</th><th style='text-align:left;padding:6px;'>Invoice #</th><th style='text-align:right;padding:6px;'>Outstanding</th></tr></thead>"
        . "<tbody>{$rowsHtml}</tbody></table>"
        . "<p style='margin-top:16px;font-weight:bold;'>Total Outstanding: R " . number_format($total, 2) . "</p>"
        . "<p>Please arrange payment at your earliest convenience, or let us know if you believe this is in error.</p>"
        . "<p style='margin-top:24px;color:#666;font-size:13px;'>Thank you,<br>Burn Computers</p>"
        . "</div>";
    $textBody = "Outstanding Balance Reminder\n\nHi {$data['name']},\n\nOur records show the following invoice(s) still awaiting payment:\n\n"
        . implode("\n", $lines) . "\n\nTotal Outstanding: R " . number_format($total, 2)
        . "\n\nPlease arrange payment at your earliest convenience, or let us know if you believe this is in error.\n\nThank you,\nBurn Computers";

    $mailer = new Mailer();
    $sent = $mailer->send($toAddresses, $subject, $htmlBody, $textBody);
    if ($sent) {
        foreach ($data['invoices'] as $inv) {
            $audit->log('REMINDER_SENT', 'Invoice', $inv['id'], null, ['to' => $toAddresses], 'Unpaid balance reminder emailed');
        }
        echo "  Reminded {$data['name']} (" . implode(', ', $toAddresses) . ") - R " . number_format($total, 2) . " outstanding across " . count($data['invoices']) . " invoice(s).\n";
    } else {
        echo "  EMAIL FAILED for {$data['name']}: " . $mailer->getLastError() . "\n";
    }
}

$updateStmt = $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = 'unpaid_reminder_last_run'");
$updateStmt->execute([$today]);

echo "Done.\n";
