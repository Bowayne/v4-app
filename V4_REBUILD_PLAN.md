# V4 REBUILD PLAN - React Frontend + PHP Backend

## Overview
V4 is a complete rewrite of Burn Portal, optimized for Afrihost shared hosting. It runs independently alongside V3 with a separate database.

**Architecture:** React 18 (Frontend) + PHP (Backend) + MySQL (Database)  
**Deployment:** FTP only, no Git/Terminal/Complex tools  
**Timeline:** ~2-3 weeks development + 1-2 hours deployment

---

## PART 1: FRONTEND (React + TypeScript)

### Directory Structure
```
frontend/
├── src/
│   ├── api/              # API client (HTTP calls to PHP backend)
│   ├── components/       # Reusable UI components
│   ├── pages/           # Page components (Router)
│   ├── hooks/           # Custom React hooks
│   ├── context/         # State management (React Context)
│   ├── types/           # TypeScript interfaces
│   ├── utils/           # Helper functions
│   ├── styles/          # Global styles (Tailwind)
│   ├── App.tsx          # Root component
│   └── main.tsx         # Entry point
├── public/              # Static assets
├── package.json
├── tsconfig.json
├── vite.config.ts
└── tailwind.config.js

// BUILD OUTPUT: dist/ folder (deploy to public_html/v4/)
```

### Key Pages
1. **Dashboard** - Overview, statistics
2. **Customers** - CRUD operations
3. **Jobs/Repairs** - List, create, edit, view details
4. **Quotes** - Generate, email, convert to invoice
5. **Invoices** - List, view, payment tracking
6. **Payments** - Record payments, reconciliation
7. **Checklists** - Select items, pricing, notes
8. **Reports** - Revenue, job status, customer history
9. **Settings** - User profile, preferences

### API Client (src/api/client.ts)
```typescript
// Example structure
const API_BASE = '/api/v4';

export const api = {
  customers: {
    list: (page = 1) => fetch(`${API_BASE}/customers?page=${page}`),
    get: (id) => fetch(`${API_BASE}/customers/${id}`),
    create: (data) => fetch(`${API_BASE}/customers`, { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => fetch(`${API_BASE}/customers/${id}`, { method: 'PUT', body: JSON.stringify(data) }),
    delete: (id) => fetch(`${API_BASE}/customers/${id}`, { method: 'DELETE' }),
  },
  jobs: { /* similar */ },
  invoices: { /* similar */ },
  // ... etc
};
```

### Authentication
- Local storage token (JWT-like)
- Sent in `Authorization: Bearer <token>` header
- Login endpoint: `POST /api/v4/auth/login`
- Logout endpoint: `POST /api/v4/auth/logout`

---

## PART 2: BACKEND (PHP)

### Directory Structure
```
public_html/api/v4/
├── config/
│   ├── database.php      # MySQL connection
│   ├── auth.php          # Authentication logic
│   └── constants.php     # App constants
├── controllers/
│   ├── CustomersController.php
│   ├── JobsController.php
│   ├── InvoicesController.php
│   ├── PaymentsController.php
│   ├── QuotesController.php
│   ├── ChecklistsController.php
│   └── AuthController.php
├── models/
│   ├── Customer.php
│   ├── Job.php
│   ├── Invoice.php
│   ├── Payment.php
│   ├── Quote.php
│   └── Checklist.php
├── utils/
│   ├── Database.php      # Query builder / helper
│   ├── Response.php      # JSON response formatter
│   └── Validator.php     # Input validation
├── middleware/
│   └── auth.php          # Token verification
├── .htaccess            # URL rewriting (for clean URLs)
├── index.php            # Router (main entry point)
└── config.example.php   # Example configuration
```

### API Endpoints
```
POST   /api/v4/auth/login              Login user
POST   /api/v4/auth/logout             Logout user
GET    /api/v4/customers               List all customers
POST   /api/v4/customers               Create customer
GET    /api/v4/customers/{id}          Get customer
PUT    /api/v4/customers/{id}          Update customer
DELETE /api/v4/customers/{id}          Delete customer (soft)

GET    /api/v4/jobs                    List all jobs
POST   /api/v4/jobs                    Create job
GET    /api/v4/jobs/{id}               Get job details
PUT    /api/v4/jobs/{id}               Update job
DELETE /api/v4/jobs/{id}               Delete job (soft)

GET    /api/v4/invoices                List all invoices
POST   /api/v4/invoices                Create invoice
GET    /api/v4/invoices/{id}           Get invoice
PUT    /api/v4/invoices/{id}           Update invoice
DELETE /api/v4/invoices/{id}           Delete invoice (soft)

GET    /api/v4/payments                List payments
POST   /api/v4/payments                Record payment

GET    /api/v4/quotes                  List quotes
POST   /api/v4/quotes                  Create quote

GET    /api/v4/checklists              List checklists
POST   /api/v4/checklists              Create checklist

GET    /api/v4/reports/dashboard       Dashboard stats
GET    /api/v4/reports/revenue         Revenue report
```

### index.php (Router Example)
```php
<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require 'config/database.php';
require 'config/auth.php';
require 'middleware/auth.php';
require 'utils/Response.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = str_replace('/api/v4/', '', $path);

// Route to controllers
if (strpos($path, 'customers') === 0) {
    require 'controllers/CustomersController.php';
    $controller = new CustomersController();
    // Route to appropriate method
} elseif (strpos($path, 'jobs') === 0) {
    // ...
}
// etc
```

---

## PART 3: DATABASE (MySQL)

### Tables Schema

```sql
-- Create new database
CREATE DATABASE burncomputers_v4;
USE burncomputers_v4;

-- Users/Auth
CREATE TABLE users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(100) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL
);

-- Customers
CREATE TABLE customers (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100),
    phone VARCHAR(20),
    address TEXT,
    city VARCHAR(50),
    postal_code VARCHAR(10),
    country VARCHAR(50),
    vat_number VARCHAR(20),
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    INDEX (name),
    INDEX (email)
);

-- Devices
CREATE TABLE devices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL,
    type VARCHAR(50),  -- Laptop, Desktop, Phone, etc
    brand VARCHAR(50),
    model VARCHAR(100),
    serial_number VARCHAR(100),
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id),
    INDEX (customer_id)
);

-- Jobs/Repairs
CREATE TABLE jobs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    job_number VARCHAR(50) UNIQUE NOT NULL,
    customer_id INT NOT NULL,
    device_id INT,
    status VARCHAR(50),  -- New, In Progress, Completed, Delivered, Cancelled
    intake_date DATE NOT NULL,
    intake_notes TEXT,
    estimated_completion DATE,
    actual_completion DATE,
    technician VARCHAR(100),
    priority VARCHAR(20),  -- Low, Medium, High
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id),
    FOREIGN KEY (device_id) REFERENCES devices(id),
    INDEX (job_number),
    INDEX (customer_id),
    INDEX (status),
    INDEX (intake_date)
);

-- Quotes
CREATE TABLE quotes (
    id INT PRIMARY KEY AUTO_INCREMENT,
    quote_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT,
    customer_id INT NOT NULL,
    description TEXT,
    amount_before_tax DECIMAL(10,2),
    tax_amount DECIMAL(10,2),
    total_amount DECIMAL(10,2),
    validity_days INT,
    status VARCHAR(50),  -- Draft, Sent, Accepted, Rejected, Converted
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id),
    FOREIGN KEY (customer_id) REFERENCES customers(id),
    INDEX (quote_number),
    INDEX (customer_id)
);

-- Invoices
CREATE TABLE invoices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    invoice_number VARCHAR(50) UNIQUE NOT NULL,
    job_id INT,
    quote_id INT,
    customer_id INT NOT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE,
    line_items_json JSON,  -- Array of items with description, qty, rate, amount
    subtotal DECIMAL(10,2),
    discount_amount DECIMAL(10,2),
    tax_amount DECIMAL(10,2),
    total_amount DECIMAL(10,2),
    amount_paid DECIMAL(10,2) DEFAULT 0,
    status VARCHAR(50),  -- Draft, Sent, Partial, Paid, Overdue, Cancelled
    payment_terms VARCHAR(100),
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    FOREIGN KEY (job_id) REFERENCES jobs(id),
    FOREIGN KEY (quote_id) REFERENCES quotes(id),
    FOREIGN KEY (customer_id) REFERENCES customers(id),
    INDEX (invoice_number),
    INDEX (customer_id),
    INDEX (status),
    INDEX (invoice_date)
);

-- Payments
CREATE TABLE payments (
    id INT PRIMARY KEY AUTO_INCREMENT,
    invoice_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_method VARCHAR(50),  -- Cash, Card, Transfer, Cheque
    payment_date DATE NOT NULL,
    reference VARCHAR(100),  -- Check number, Transfer ref, etc
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id),
    INDEX (invoice_id),
    INDEX (payment_date)
);

-- Checklists
CREATE TABLE checklists (
    id INT PRIMARY KEY AUTO_INCREMENT,
    ref_code VARCHAR(50) UNIQUE NOT NULL,
    name VARCHAR(100),
    category VARCHAR(50),  -- Diagnosis, Repair, Cleaning, etc
    items_json JSON,  -- Array of checklist items
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL
);

-- Audit Log
CREATE TABLE audit_log (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT,
    action VARCHAR(50),  -- CREATE, READ, UPDATE, DELETE
    entity_type VARCHAR(50),  -- Customer, Job, Invoice, etc
    entity_id INT,
    old_values JSON,
    new_values JSON,
    timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (user_id),
    INDEX (timestamp)
);
```

---

## PART 4: DEPLOYMENT

### Step 1: Setup on Afrihost
1. Create new MySQL database: `burncomputers_v4`
2. Create new MySQL user: `burncomputers_v4_user`
3. Set permissions: SELECT, INSERT, UPDATE, DELETE
4. Note database credentials

### Step 2: Deploy Frontend (React)
```bash
# Build locally
cd frontend
npm run build

# Deploy dist/ folder via FTP to:
public_html/v4/

# Contents:
# - index.html
# - assets/
# - .htaccess (for SPA routing)
```

### Step 3: Deploy Backend (PHP)
```bash
# Create folder structure on server via FTP:
public_html/api/v4/

# Upload all PHP files:
# - config/
# - controllers/
# - models/
# - utils/
# - middleware/
# - index.php
# - .htaccess
```

### Step 4: Configure PHP Backend
Update `config/database.php`:
```php
$db_host = 'localhost';
$db_name = 'burncomputers_v4';
$db_user = 'burncomputers_v4_user';
$db_password = 'YOUR_PASSWORD_HERE';
```

### Step 5: Verify
- Visit: https://v4.burncomputers.co.za
- Test login
- Test create customer
- Check database

---

## PART 5: FEATURES CHECKLIST

### Core Features
- [x] User authentication (login/logout)
- [x] Customer management (CRUD)
- [x] Device tracking
- [x] Job/repair management
- [x] Quote generation
- [x] Invoice management
- [x] Payment recording
- [x] Checklist system
- [x] Dashboard with statistics
- [x] Reports (revenue, status, etc)
- [x] Soft delete (data preservation)
- [x] Audit logging

### South African Features
- [x] ZAR currency
- [x] VAT calculations
- [x] VAT number field
- [x] Tax-compliant invoice format
- [x] POPIA-compliant data handling

### Nice-to-Have (Phase 2)
- Email integration (send quotes/invoices)
- PDF generation
- Multi-user support
- Customer portal
- SMS notifications

---

## NEXT STEPS

1. ✅ **Approve Architecture** - React + PHP + MySQL
2. **Build Frontend** - Create React components, pages, API client
3. **Build Backend** - Create PHP controllers, models, endpoints
4. **Create Database** - Run SQL schema on Afrihost
5. **Test** - Local testing before deployment
6. **Deploy** - Upload to Afrihost via FTP
7. **Verify** - Test all features on live URL
8. **Cutover** - Users start using V4 (V3 continues running)

---

**Status:** Ready to start development  
**Architecture:** React 18 + PHP 8.0 + MySQL 5.7  
**Hosting:** Afrihost shared hosting (no upgrades needed)  
**Timeline:** 2-3 weeks to MVP (core features)
