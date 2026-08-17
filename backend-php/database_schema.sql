-- V4 Database Schema
-- Run this in cPanel MySQL console to create all tables
-- Database name: burncomputers_v4

CREATE TABLE users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(100) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100),
    role VARCHAR(50) DEFAULT 'technician' NOT NULL, -- 'administrator'|'manager'|'technician'|'viewer'|'client'
    customer_id INT NULL, -- set only for role='client' (portal login) accounts; FK added at bottom of file
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    INDEX (username),
    INDEX (email),
    INDEX (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
    id INT PRIMARY KEY AUTO_INCREMENT,
    legacy_source VARCHAR(50),
    legacy_id VARCHAR(50),
    name VARCHAR(100) NOT NULL,
    customer_type VARCHAR(20) DEFAULT 'individual',
    account_number VARCHAR(50),
    phone VARCHAR(20),
    billing_address TEXT,
    delivery_address TEXT,
    city VARCHAR(50),
    postal_code VARCHAR(10),
    country VARCHAR(50),
    vat_number VARCHAR(20),
    company_registration_number VARCHAR(100),
    owner_customer_id INT,
    credit_balance DECIMAL(10,2) DEFAULT 0,
    total_spent DECIMAL(10,2) DEFAULT 0,
    last_job_date DATE,
    sla_monthly_fee DECIMAL(10,2),
    sla_rollover_months INT,
    notes TEXT,
    raw_json JSON,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (owner_customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    INDEX (name),
    INDEX (phone),
    INDEX (owner_customer_id),
    INDEX (legacy_source, legacy_id),
    INDEX (account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customer_emails (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    email VARCHAR(100) NOT NULL,
    label VARCHAR(50),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (customer_id),
    INDEX (email),
    UNIQUE KEY unique_email_per_customer (customer_id, email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    type VARCHAR(50),
    brand VARCHAR(50),
    model VARCHAR(100),
    serial_number VARCHAR(100) UNIQUE,
    color VARCHAR(50),
    warranty_expiry_date DATE,
    as_is_value DECIMAL(10,2),
    after_repair_value DECIMAL(10,2),
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (customer_id),
    INDEX (serial_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE jobs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    legacy_source VARCHAR(50),
    legacy_id VARCHAR(50),
    job_number VARCHAR(50) UNIQUE NOT NULL,
    customer_id INT NOT NULL,
    device_id INT,
    status VARCHAR(50),
    result VARCHAR(20), -- 'fix' | 'no-fix' | NULL (not yet determined) -- staff-set, independent of status
    legacy_status VARCHAR(50),
    intake_date DATE NOT NULL,
    intake_notes TEXT,
    customer_complaint TEXT,
    shop_findings TEXT,
    shop_recommendation TEXT,
    customer_notes TEXT, -- staff-editable, shown to the customer in the client portal job view
    estimated_completion DATE,
    actual_completion DATE,
    technician VARCHAR(100),
    priority VARCHAR(20),
    negligence VARCHAR(20),
    extras JSON,
    checklist_fee_status VARCHAR(20), -- 'requested' | 'confirmed' | 'cancelled'
    checklist_fee_requested_at TIMESTAMP NULL,
    raw_json JSON,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
    INDEX (job_number),
    INDEX (customer_id),
    INDEX (status),
    INDEX (intake_date),
    INDEX (legacy_source, legacy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-job messaging thread between staff and the client portal. Internal notes
-- (is_internal=1) are staff-only and never visible/counted on the portal side.
-- read_by_staff/read_by_customer track whether *that side* has seen the message --
-- the author's own side is always considered read at write time.
CREATE TABLE job_messages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    job_id INT NOT NULL,
    sender_type VARCHAR(10) NOT NULL, -- 'staff' | 'customer'
    sender_name VARCHAR(100) NOT NULL,
    message TEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    read_by_staff TINYINT(1) NOT NULL DEFAULT 0,
    read_by_customer TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_status_history (
    id INT PRIMARY KEY AUTO_INCREMENT,
    job_id INT NOT NULL,
    from_status VARCHAR(50),
    to_status VARCHAR(50) NOT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    legacy_source VARCHAR(50),
    legacy_id VARCHAR(50),
    invoice_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT,
    quote_id INT,
    customer_id INT NOT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE,
    line_items_json JSON,
    subtotal_before_discount DECIMAL(10,2),
    discount_type VARCHAR(50),
    discount_amount DECIMAL(10,2),
    discount_reason TEXT,
    subtotal_after_discount DECIMAL(10,2),
    vat_enabled BOOLEAN DEFAULT FALSE,
    vat_rate DECIMAL(5,4),
    tax_amount DECIMAL(10,2),
    total_amount DECIMAL(10,2),
    amount_paid DECIMAL(10,2) DEFAULT 0,
    amount_remaining DECIMAL(10,2),
    status VARCHAR(50),
    payment_terms VARCHAR(100),
    void_reason TEXT,
    notes TEXT,
    raw_json JSON,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (invoice_number),
    INDEX (customer_id),
    INDEX (status),
    INDEX (invoice_date),
    INDEX (legacy_source, legacy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE quotes (
    id INT PRIMARY KEY AUTO_INCREMENT,
    legacy_source VARCHAR(50),
    legacy_id VARCHAR(50),
    quote_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT,
    customer_id INT NOT NULL,
    description TEXT,
    line_items_json JSON,
    subtotal_before_discount DECIMAL(10,2),
    discount_type VARCHAR(50),
    discount_amount DECIMAL(10,2),
    discount_reason TEXT,
    subtotal_after_discount DECIMAL(10,2),
    vat_enabled BOOLEAN DEFAULT FALSE,
    vat_rate DECIMAL(5,4),
    tax_amount DECIMAL(10,2),
    total_amount DECIMAL(10,2),
    validity_days INT,
    status VARCHAR(50),
    declined_reason TEXT,
    converted_to_invoice_id INT,
    raw_json JSON,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    FOREIGN KEY (converted_to_invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    INDEX (quote_number),
    INDEX (customer_id),
    INDEX (status),
    INDEX (legacy_source, legacy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE invoices ADD FOREIGN KEY (quote_id) REFERENCES quotes(id) ON DELETE SET NULL;

CREATE TABLE payments (
    id INT PRIMARY KEY AUTO_INCREMENT,
    invoice_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_method VARCHAR(50),
    payment_date DATE NOT NULL,
    reference VARCHAR(100),
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    INDEX (invoice_id),
    INDEX (payment_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE checklists (
    id INT PRIMARY KEY AUTO_INCREMENT,
    checklist_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT NULL,
    customer_id INT NULL,
    ref_code VARCHAR(100),
    stock_number VARCHAR(100),
    technician VARCHAR(100),
    brand VARCHAR(100),
    model VARCHAR(150),
    serial VARCHAR(150),
    status VARCHAR(50),
    raw_json JSON,
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    INDEX (checklist_number),
    INDEX (job_id),
    INDEX (serial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE repairs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    job_id INT NOT NULL,
    fault_description TEXT,
    fault_category VARCHAR(50),
    fault_severity VARCHAR(20),
    repair_status VARCHAR(50) DEFAULT 'identified',
    estimated_cost DECIMAL(10,2),
    estimated_hours DECIMAL(6,2),
    actual_cost DECIMAL(10,2),
    parts_used JSON,
    is_warrantied BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    INDEX (job_id),
    INDEX (repair_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customer_credits (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    source VARCHAR(50),
    source_reference VARCHAR(100),
    created_date DATE NOT NULL,
    expiry_date DATE,
    is_expired BOOLEAN DEFAULT FALSE,
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (customer_id),
    INDEX (created_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_notes (
    id INT PRIMARY KEY AUTO_INCREMENT,
    delivery_note_number VARCHAR(50) UNIQUE NOT NULL,
    customer_id INT NOT NULL,
    delivery_date DATE NOT NULL,
    notes TEXT,
    received_by VARCHAR(100),
    received_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (delivery_note_number),
    INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_note_jobs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    delivery_note_id INT NOT NULL,
    job_id INT NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (delivery_note_id) REFERENCES delivery_notes(id) ON DELETE CASCADE,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    INDEX (delivery_note_id),
    INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fault_reports (
    id INT PRIMARY KEY AUTO_INCREMENT,
    report_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT NOT NULL,
    customer_id INT NOT NULL,
    report_date DATE NOT NULL,
    fault_description TEXT,
    diagnosis TEXT,
    cause_assessment VARCHAR(50),
    cause_notes TEXT,
    recommendation TEXT,
    device_value DECIMAL(10,2),
    estimated_repair_cost DECIMAL(10,2),
    is_netr BOOLEAN DEFAULT FALSE,
    verdict VARCHAR(255),
    technician_name VARCHAR(100),
    technician_role VARCHAR(150),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    INDEX (report_number),
    INDEX (job_id),
    INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE portal_staff (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    pin VARCHAR(20) NULL, -- plaintext by design (admin-visible approval PIN, not a login credential)
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    UNIQUE (customer_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users ADD FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE;

CREATE TABLE audit_log (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT,
    action VARCHAR(50),
    entity_type VARCHAR(50),
    entity_id INT,
    old_values JSON,
    new_values JSON,
    description TEXT NULL,
    timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (user_id),
    INDEX (timestamp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE price_lists (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Interactive repair price estimator: a self-referencing decision tree. A node is either a
-- question (question_label set, children are its answer options) or an outcome (is_outcome=1,
-- has a price range/confidence/notes, no children). answer_label is the branch text that leads
-- to this node from its parent (NULL only for top-level device/category nodes).
CREATE TABLE price_tree_nodes (
    id INT PRIMARY KEY AUTO_INCREMENT,
    price_list_id INT NOT NULL,
    parent_id INT NULL,
    answer_label VARCHAR(255) NULL,
    question_label VARCHAR(255) NULL,
    is_outcome TINYINT(1) NOT NULL DEFAULT 0,
    price_min DECIMAL(10,2) NULL,
    price_max DECIMAL(10,2) NULL,
    confidence_percent TINYINT NULL,
    notes TEXT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (price_list_id) REFERENCES price_lists(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_id) REFERENCES price_tree_nodes(id) ON DELETE CASCADE,
    INDEX (price_list_id),
    INDEX (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- customers.price_list_id (nullable FK to price_lists, added via migration) -- NULL means
-- "use the default list" (price_lists.is_default = 1).

-- customers.use_owner_info_on_documents (nullable TINYINT(1), added via migration) -- only
-- meaningful when owner_customer_id is set. NULL/0 = show this branch's own info on
-- invoices/quotes/job cards; 1 = show the owner's info instead.

-- Insert default admin user (password: admin123)
INSERT INTO users (username, email, password_hash, full_name, role) VALUES (
    'admin',
    'admin@burncomputers.co.za',
    '$2y$12$R9h7cIPz0gi.URNNX3kh2OPST9/PgBkqquzi.Ee8L/tqyRhLgwRKW',
    'Administrator',
    'administrator'
);
