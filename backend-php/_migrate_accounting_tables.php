<?php
// One-time, idempotent migration: creates the accounting/bank-reconciliation tables
// (Accounting AI, Phase 2 — Accounting Data Layer). Pure additions; does not alter
// invoices/payments/customers in any way. Not wired into index.php or run against
// production yet — review before executing.
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS accounting_bank_accounts (
        id INT PRIMARY KEY AUTO_INCREMENT,
        bank VARCHAR(30) NOT NULL,               -- 'capitec' | 'fnb' (more later)
        account_number VARCHAR(50) NOT NULL,
        nickname VARCHAR(100) NULL,
        is_business TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_bank_account (bank, account_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS accounting_imports (
        id INT PRIMARY KEY AUTO_INCREMENT,
        bank_account_id INT NOT NULL,
        filename VARCHAR(255) NOT NULL,
        source_type VARCHAR(10) NOT NULL,        -- 'csv' | 'pdf'
        source_hash CHAR(64) NOT NULL,           -- sha256 of raw file content, whole-file dedupe
        row_count INT NOT NULL DEFAULT 0,
        imported_by INT NULL,
        imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (bank_account_id) REFERENCES accounting_bank_accounts(id),
        UNIQUE KEY uniq_source_hash (source_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS accounting_categories (
        id INT PRIMARY KEY AUTO_INCREMENT,
        parent_id INT NULL,
        name VARCHAR(100) NOT NULL,
        business_personal VARCHAR(20) NOT NULL DEFAULT 'unknown', -- default scope: 'business'|'personal'|'unknown'
        tax_category VARCHAR(50) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (parent_id) REFERENCES accounting_categories(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS accounting_transactions (
        id INT PRIMARY KEY AUTO_INCREMENT,
        import_id INT NOT NULL,
        bank_account_id INT NOT NULL,
        fingerprint CHAR(64) NOT NULL,           -- sha256(bank_account_id+posting_date+amount+description), cross-import dedupe

        posting_date DATE NOT NULL,
        transaction_date DATETIME NULL,          -- Capitec only; NULL for FNB (date-only bank)

        description VARCHAR(500) NOT NULL,
        original_description VARCHAR(500) NULL,
        bank_parent_category VARCHAR(100) NULL,
        bank_category VARCHAR(100) NULL,

        money_in DECIMAL(12,2) NOT NULL DEFAULT 0,
        money_out DECIMAL(12,2) NOT NULL DEFAULT 0,  -- stored negative, matches source sign
        fee DECIMAL(12,2) NOT NULL DEFAULT 0,        -- stored negative, matches source sign
        amount DECIMAL(12,2) NOT NULL,               -- signed net = money_in + money_out + fee
        balance_after DECIMAL(12,2) NULL,            -- NULL where source left it blank (e.g. Capitec bounced-debit-order notice rows)

        burn_category_id INT NULL,
        business_personal VARCHAR(20) NOT NULL DEFAULT 'unknown',   -- 'business'|'personal'|'transfer'|'unknown'
        transaction_type VARCHAR(40) NOT NULL DEFAULT 'unknown',    -- BUSINESS_INCOME, LOAN_REPAYMENT, BANK_FEE, etc.
        is_internal_transfer TINYINT(1) NOT NULL DEFAULT 0,
        linked_transaction_id INT NULL,              -- pairs the two sides of a detected internal transfer

        matching_status VARCHAR(20) NOT NULL DEFAULT 'unmatched',   -- unmatched|candidate|matched|rejected
        matched_payment_id INT NULL,                 -- FK payments.id once approved via existing PaymentsController flow
        confidence_score DECIMAL(5,2) NULL,

        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,

        FOREIGN KEY (import_id) REFERENCES accounting_imports(id),
        FOREIGN KEY (bank_account_id) REFERENCES accounting_bank_accounts(id),
        FOREIGN KEY (burn_category_id) REFERENCES accounting_categories(id),
        FOREIGN KEY (matched_payment_id) REFERENCES payments(id),
        UNIQUE KEY uniq_fingerprint (fingerprint),
        INDEX (posting_date),
        INDEX (matching_status),
        INDEX (business_personal)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS accounting_rules (
        id INT PRIMARY KEY AUTO_INCREMENT,
        rule_type VARCHAR(30) NOT NULL,          -- 'description_contains'|'account_pair_transfer'|'exact_description'
        match_value VARCHAR(255) NOT NULL,
        target_field VARCHAR(30) NOT NULL,       -- 'transaction_type'|'business_personal'|'burn_category_id'|'is_internal_transfer'
        target_value VARCHAR(100) NOT NULL,
        priority INT NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (rule_type, active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo json_encode(['success' => true, 'tables_ready' => [
    'accounting_bank_accounts', 'accounting_imports', 'accounting_categories',
    'accounting_transactions', 'accounting_rules'
]]);
