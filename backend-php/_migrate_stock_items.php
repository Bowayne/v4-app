<?php
// One-time, idempotent migration: creates stock_items, the physical inventory list shown on
// the new staff Stock tab (stock code, item description, price, quantity on hand).
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS stock_items (
        id INT PRIMARY KEY AUTO_INCREMENT,
        stock_code VARCHAR(100) NOT NULL,
        item VARCHAR(255) NOT NULL,
        brand VARCHAR(100) NULL,
        model VARCHAR(100) NULL,
        price DECIMAL(10,2) NULL,
        quantity INT NOT NULL DEFAULT 0,
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        INDEX (stock_code),
        INDEX (item)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo json_encode(['success' => true, 'table_ready' => true]);
