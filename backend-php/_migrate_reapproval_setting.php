<?php
// One-time, idempotent migration: seeds the "technicians can request client re-approval"
// app_settings row (default off -- administrator can always use the status regardless).
require_once __DIR__ . '/config/database.php';

$pdo->exec("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('technicians_can_request_reapproval', '0')");

echo json_encode(['success' => true]);
