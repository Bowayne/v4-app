<?php
// One-time, idempotent migration: clears cached onedrive_folder_item_id on any branch customer
// (owner_customer_id IS NOT NULL) so DocumentsController::resolveCustomerFolder() re-derives it
// under the new owner/branch nesting instead of reusing an old flat root-level folder it may
// have cached before that change. Owner-level and standalone customers are untouched -- their
// folder location/name didn't change. Any old flat branch folder in OneDrive itself is left in
// place (not moved/deleted); this only resets which folder new uploads land in going forward.
require_once __DIR__ . '/config/database.php';

$stmt = $pdo->query("SELECT id, name, onedrive_folder_item_id FROM customers WHERE owner_customer_id IS NOT NULL AND onedrive_folder_item_id IS NOT NULL AND deleted_at IS NULL");
$affected = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pdo->exec("UPDATE customers SET onedrive_folder_item_id = NULL WHERE owner_customer_id IS NOT NULL AND onedrive_folder_item_id IS NOT NULL AND deleted_at IS NULL");

echo json_encode(['success' => true, 'reset' => $affected]);
