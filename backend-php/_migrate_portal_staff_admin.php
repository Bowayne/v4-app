<?php
// One-time idempotent migration: adds is_admin column to portal_staff table
require_once __DIR__ . '/config/database.php';

try {
    $pdo->exec("ALTER TABLE portal_staff ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 1 AFTER pin");
} catch (PDOException $e) {}

// Ensure all existing staff rows have is_admin = 1
$pdo->exec("UPDATE portal_staff SET is_admin = 1 WHERE is_admin IS NULL");

echo json_encode(['success' => true, 'portal_staff_admin_ready' => true]);
