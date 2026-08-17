<?php
// One-time merge: customer #180 "Smart_Mix_Technologie" (16 jobs / 14 invoices / 4 quotes)
// into #115 "Smartmix_Technologies" (7 jobs / 4 invoices / 3 quotes), per explicit user
// choice 2026-08-12 to keep 115 as the primary record. Reassigns every table that carries
// a customer_id, dedupes the two tables with a UNIQUE(customer_id, ...) constraint
// (customer_emails, portal_staff) so a shared value on both sides doesn't collide, rolls up
// the numeric total_spent/credit_balance onto the survivor, then soft-deletes #180 (archived,
// not hard-deleted -- data stays recoverable). Idempotent: re-running after #180 is already
// archived is a no-op.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';

$fromId = 180; // Smart_Mix_Technologie -- merged away
$toId = 115;   // Smartmix_Technologies -- survives

$from = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
$from->execute([$fromId]);
$from = $from->fetch(PDO::FETCH_ASSOC);

$to = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
$to->execute([$toId]);
$to = $to->fetch(PDO::FETCH_ASSOC);

if (!$from || !$to) {
    echo json_encode(['success' => false, 'message' => 'One or both customer records not found']);
    exit;
}

if ($from['deleted_at'] !== null) {
    echo json_encode(['success' => true, 'message' => 'Already merged (customer 180 is already archived)', 'noop' => true]);
    exit;
}

$pdo->beginTransaction();
try {
    $counts = [];

    // Straight reassignments -- no unique constraint on (customer_id, ...) to worry about.
    $simpleTables = ['devices', 'jobs', 'invoices', 'quotes', 'checklists', 'customer_credits',
                      'delivery_notes', 'fault_reports', 'recurring_invoices', 'price_list_bookings', 'documents'];
    foreach ($simpleTables as $table) {
        $check = $pdo->query("SHOW TABLES LIKE '$table'")->fetch();
        if (!$check) continue; // table may not exist on every environment (e.g. price_list_bookings)
        $stmt = $pdo->prepare("UPDATE $table SET customer_id = ? WHERE customer_id = ?");
        $stmt->execute([$toId, $fromId]);
        $counts[$table] = $stmt->rowCount();
    }

    // Client portal login(s) -- repoint rather than delete, so an existing login for either
    // side keeps working, now against the merged record.
    $stmt = $pdo->prepare("UPDATE users SET customer_id = ? WHERE customer_id = ? AND role = 'client'");
    $stmt->execute([$toId, $fromId]);
    $counts['users'] = $stmt->rowCount();

    // customer_emails: UNIQUE(customer_id, email) -- drop any of #180's emails that #115
    // already has on file, then move the rest.
    $pdo->prepare("
        DELETE ce_from FROM customer_emails ce_from
        INNER JOIN customer_emails ce_to ON ce_to.customer_id = ? AND ce_to.email = ce_from.email
        WHERE ce_from.customer_id = ?
    ")->execute([$toId, $fromId]);
    $stmt = $pdo->prepare("UPDATE customer_emails SET customer_id = ? WHERE customer_id = ?");
    $stmt->execute([$toId, $fromId]);
    $counts['customer_emails'] = $stmt->rowCount();

    // portal_staff: UNIQUE(customer_id, name) -- same dedupe approach.
    $pdo->prepare("
        DELETE ps_from FROM portal_staff ps_from
        INNER JOIN portal_staff ps_to ON ps_to.customer_id = ? AND ps_to.name = ps_from.name
        WHERE ps_from.customer_id = ?
    ")->execute([$toId, $fromId]);
    $stmt = $pdo->prepare("UPDATE portal_staff SET customer_id = ? WHERE customer_id = ?");
    $stmt->execute([$toId, $fromId]);
    $counts['portal_staff'] = $stmt->rowCount();

    // Roll up money fields onto the survivor rather than losing #180's history of them.
    $pdo->prepare("UPDATE customers SET total_spent = total_spent + ?, credit_balance = credit_balance + ? WHERE id = ?")
        ->execute([$from['total_spent'], $from['credit_balance'], $toId]);

    // Archive #180 -- soft delete, recoverable via Recently Deleted / direct DB access if
    // this merge ever needs to be undone.
    $pdo->prepare("UPDATE customers SET deleted_at = NOW() WHERE id = ?")->execute([$fromId]);

    $audit = new AuditLogger($pdo, null);
    $audit->log('MERGE', 'Customer', $fromId, ['customer' => $from], ['merged_into' => $toId, 'moved' => $counts],
        "Merged customer #{$fromId} ({$from['name']}) into #{$toId} ({$to['name']})");

    $pdo->commit();
    echo json_encode(['success' => true, 'message' => "Merged customer {$fromId} into {$toId}", 'moved' => $counts]);
} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => 'Merge failed: ' . $e->getMessage()]);
}
