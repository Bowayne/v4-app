<?php
// One-time, idempotent migration: OneDrive document management (staff + client portal).
// See plan: onedrive_auth (singleton token/root-folder store), documents (metadata,
// addressed by OneDrive item ID not path), customers/jobs.onedrive_folder_item_id (cached
// folder lookups so repeat uploads skip a Graph API round-trip).
require_once __DIR__ . '/config/database.php';

function columnExists($pdo, $table, $column) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

function tableExists($pdo, $table) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

$log = [];

if (!tableExists($pdo, 'onedrive_auth')) {
    $pdo->exec("
        CREATE TABLE onedrive_auth (
            id INT PRIMARY KEY,
            refresh_token TEXT NOT NULL,
            access_token TEXT NULL,
            access_token_expires_at DATETIME NULL,
            root_folder_drive_id VARCHAR(255) NULL,
            root_folder_item_id VARCHAR(255) NULL,
            connected_by INT NULL,
            connected_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $log[] = 'created onedrive_auth';
}

if (!tableExists($pdo, 'documents')) {
    $pdo->exec("
        CREATE TABLE documents (
            id INT PRIMARY KEY AUTO_INCREMENT,
            customer_id INT NOT NULL,
            job_id INT NULL,
            onedrive_item_id VARCHAR(255) NOT NULL,
            onedrive_folder_item_id VARCHAR(255) NOT NULL,
            stored_filename VARCHAR(255) NOT NULL,
            original_filename VARCHAR(255) NOT NULL,
            category VARCHAR(30) NOT NULL DEFAULT 'other',
            mime_type VARCHAR(100) NULL,
            file_size INT NULL,
            uploaded_by INT NULL,
            uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX (customer_id),
            INDEX (job_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $log[] = 'created documents';
}

foreach ([['customers', 'onedrive_folder_item_id'], ['jobs', 'onedrive_folder_item_id']] as [$table, $col]) {
    if (!columnExists($pdo, $table, $col)) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $col VARCHAR(255) NULL");
        $log[] = "added $table.$col";
    }
}

echo json_encode(['success' => true, 'changes' => $log]);
