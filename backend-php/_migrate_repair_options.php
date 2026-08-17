<?php
// One-time, idempotent migration: adds repair "option bundle" support. Every repair belongs
// to an option_number (default 1, the implicit/only bundle in the common case). A quote with
// 2+ distinct option_numbers among its repairs is a genuine multi-choice quote -- its total
// stays NULL until selected_option_number is set (see QuotesController::syncFromRepairs()).
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM repairs LIKE 'option_number'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE repairs ADD COLUMN option_number INT NOT NULL DEFAULT 1 AFTER repair_status");
    $pdo->exec("ALTER TABLE repairs ADD INDEX (option_number)");
}

$col = $pdo->query("SHOW COLUMNS FROM quotes LIKE 'selected_option_number'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE quotes ADD COLUMN selected_option_number INT NULL AFTER total_amount");
}

echo json_encode(['success' => true, 'columns_ready' => true]);
