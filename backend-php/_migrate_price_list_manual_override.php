<?php
// One-time, idempotent migration: adds customers.price_list_manually_set -- tracks whether a
// branch's price_list_id was explicitly chosen by staff (vs. inherited from its owner), so
// CustomersController::update()'s owner->branch price list cascade knows which branches to
// leave alone.
require_once __DIR__ . '/config/database.php';

function priceListManualFlagExists($pdo) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'price_list_manually_set'
    ");
    $stmt->execute();
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

$added = false;
if (!priceListManualFlagExists($pdo)) {
    $pdo->exec("ALTER TABLE customers ADD COLUMN price_list_manually_set TINYINT(1) NOT NULL DEFAULT 0 AFTER price_list_id");
    $added = true;
}

echo json_encode(['success' => true, 'column_added' => $added]);
