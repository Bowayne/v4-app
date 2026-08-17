<?php
// One-off, run-once action (not a schema migration): backfills an EMAIL_SENT audit_log entry
// for invoices that were actually emailed manually outside the app (2026-08-15, Cool_Ninja /
// Cash_Crusaders_Heidedal unpaid invoices), so InvoicesController's last_emailed_at subquery
// shows the real send date under the invoice's Email button instead of blank. Does not send
// any email itself.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';

$invoiceIds = [587, 608, 609, 610, 611, 570, 568];
$audit = new AuditLogger($pdo, 1); // admin

$log = [];
foreach ($invoiceIds as $id) {
    $stmt = $pdo->prepare("SELECT invoice_number, customer_id FROM invoices WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) { $log[] = "SKIP $id -- not found"; continue; }

    $audit->log('EMAIL_SENT', 'Invoice', $id, null, ['backfilled' => true], 'Invoice emailed to customer (backfilled -- sent manually outside the app)');
    $log[] = "marked {$inv['invoice_number']} (id $id) as emailed";
}

echo json_encode(['success' => true, 'log' => $log]);
