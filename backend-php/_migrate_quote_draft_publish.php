<?php
// One-time idempotent migration: adds is_draft and publish_at columns to quotes table
require_once __DIR__ . '/config/database.php';

try {
    $pdo->exec("ALTER TABLE quotes ADD COLUMN is_draft TINYINT(1) NOT NULL DEFAULT 1 AFTER status");
} catch (PDOException $e) {}

try {
    $pdo->exec("ALTER TABLE quotes ADD COLUMN publish_at TIMESTAMP NULL AFTER is_draft");
} catch (PDOException $e) {}

// For existing non-draft quotes, mark is_draft = 0 and publish_at = created_at
$pdo->exec("UPDATE quotes SET is_draft = 0, publish_at = created_at WHERE status != 'draft'");

echo json_encode(['success' => true, 'quote_columns_ready' => true]);
