<?php
// One-time addition (2026-08-09): accounting_rules gets an amount_sign column so the same
// description pattern can mean different things depending on direction of money flow --
// e.g. a business's own "BALANCE" line is business income when positive, but an internal
// transfer to an unimported credit-card account when negative. Purely additive.
require_once __DIR__ . '/config/database.php';

try {
    $pdo->exec("ALTER TABLE accounting_rules ADD COLUMN amount_sign VARCHAR(10) NULL AFTER match_value");
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'Duplicate column') === false) throw $e;
}

echo json_encode(['success' => true, 'message' => 'accounting_rules.amount_sign column added']);
