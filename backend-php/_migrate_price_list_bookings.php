<?php
// One-time, idempotent migration: creates price_list_bookings, the 1-hour hold a client
// portal user starts from the Pricing and Bookings questionnaire outcome ("Please Collect
// for Repair") before it auto-converts into a real job (see utils/BookingConverter.php).
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS price_list_bookings (
        id INT PRIMARY KEY AUTO_INCREMENT,
        customer_id INT NOT NULL,
        item_type VARCHAR(255) NOT NULL,
        stock_code VARCHAR(100) NOT NULL,
        price_min DECIMAL(10,2) NULL,
        price_max DECIMAL(10,2) NULL,
        outcome_notes TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending', -- pending | converted | cancelled
        convert_at TIMESTAMP NOT NULL,
        job_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
        FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
        INDEX (customer_id),
        INDEX (status),
        INDEX (convert_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo json_encode(['success' => true, 'table_ready' => true]);
