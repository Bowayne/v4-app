<?php
// One-time, idempotent migration: creates recurring_invoices (monthly billing templates) and
// app_settings (generic key/value store, starting with the global unpaid-invoice reminder date),
// plus a recurring_invoice_id traceability column on invoices.
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS recurring_invoices (
        id INT PRIMARY KEY AUTO_INCREMENT,
        customer_id INT NOT NULL,
        description VARCHAR(255) NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        day_of_month TINYINT NOT NULL,
        auto_email TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'active', -- active | paused
        next_run_date DATE NOT NULL,
        last_run_date DATE NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        FOREIGN KEY (customer_id) REFERENCES customers(id),
        INDEX (customer_id),
        INDEX (status),
        INDEX (next_run_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Recurring monthly reminder (not a one-off date) -- fires every month on this day-of-month,
// same mechanism as recurring_invoices.day_of_month. last_run defaults to the 15th of Aug 2026.
$pdo->exec("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('unpaid_reminder_day_of_month', '15')");
$pdo->exec("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('unpaid_reminder_last_run', NULL)");

$col = $pdo->query("SHOW COLUMNS FROM invoices LIKE 'recurring_invoice_id'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE invoices ADD COLUMN recurring_invoice_id INT NULL AFTER quote_id");
    $pdo->exec("ALTER TABLE invoices ADD INDEX (recurring_invoice_id)");
}

echo json_encode(['success' => true, 'tables_ready' => true]);
