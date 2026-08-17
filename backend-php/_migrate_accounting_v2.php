<?php
// One-time migration, Accounting AI Phase 3: adds business/personal split support,
// tax-treatment fields, and a real SA sole-proprietor category tree, and redesigns
// accounting_rules to carry a full classification outcome (category + split% +
// explanation template) instead of the generic target_field/target_value pair it
// launched with. Safe to run once: accounting_categories/transactions/rules are all
// still empty (no import has been run through the app yet) -- confirmed before writing
// this script, not assumed. Does not touch invoices/payments/customers.
require_once __DIR__ . '/config/database.php';

// --- accounting_transactions: additive columns for the split model ---
$alterStatements = [
    "ALTER TABLE accounting_transactions ADD COLUMN business_percent DECIMAL(5,2) NULL AFTER burn_category_id",
    "ALTER TABLE accounting_transactions ADD COLUMN explanation VARCHAR(255) NULL AFTER business_percent",
    "ALTER TABLE accounting_transactions ADD COLUMN classification_source VARCHAR(20) NOT NULL DEFAULT 'unclassified' AFTER explanation",
    "ALTER TABLE accounting_categories ADD COLUMN default_business_percent DECIMAL(5,2) NULL AFTER business_personal",
    "ALTER TABLE accounting_categories ADD COLUMN vat_treatment VARCHAR(20) NULL AFTER tax_category",
];
foreach ($alterStatements as $sql) {
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        // Duplicate column = already applied by a prior run of this script; anything
        // else is a real problem and should surface.
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            throw $e;
        }
    }
}

// --- accounting_rules: redesign. Empty table, no FKs point at it, safe to rebuild. ---
$pdo->exec("DROP TABLE IF EXISTS accounting_rules");
$pdo->exec("
    CREATE TABLE accounting_rules (
        id INT PRIMARY KEY AUTO_INCREMENT,
        match_type VARCHAR(30) NOT NULL,        -- 'description_contains'|'exact_description'|'bank_category_equals'|'bank_parent_category_equals'
        match_value VARCHAR(255) NOT NULL,

        category_id INT NULL,
        business_percent DECIMAL(5,2) NULL,      -- overrides category default_business_percent when set
        explanation_template VARCHAR(255) NULL,
        transaction_type VARCHAR(40) NULL,       -- for non-category outcomes, e.g. INTERNAL_TRANSFER / LOAN_REPAYMENT

        priority INT NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        FOREIGN KEY (category_id) REFERENCES accounting_categories(id),
        INDEX (match_type, active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// --- Seed category tree (SA sole-proprietor oriented). Split-capable expense
// categories (Rent, Fuel & Travel) are seeded with default_business_percent = NULL
// deliberately -- the real ratio is the owner's to set via the UI, not a guess. ---
function seedCategory($pdo, $name, $businessPersonal, $taxCategory, $parentId = null, $defaultBusinessPercent = null) {
    $stmt = $pdo->prepare("
        INSERT INTO accounting_categories (parent_id, name, business_personal, default_business_percent, tax_category)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$parentId, $name, $businessPersonal, $defaultBusinessPercent, $taxCategory]);
    return $pdo->lastInsertId();
}

$businessIncome = seedCategory($pdo, 'Business Income', 'business', 'taxable_income');
seedCategory($pdo, 'Sales / Invoice Income', 'business', 'taxable_income', $businessIncome);
seedCategory($pdo, 'Other Business Income', 'business', 'taxable_income', $businessIncome);

$businessExpense = seedCategory($pdo, 'Business Expense', 'business', 'deductible_expense');
seedCategory($pdo, 'Rent', 'business', 'deductible_expense', $businessExpense, null); // split-capable, owner sets %
seedCategory($pdo, 'Utilities (Electricity/Water)', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Fuel & Travel', 'business', 'deductible_expense', $businessExpense, null); // split-capable, owner sets %
seedCategory($pdo, 'Repairs & Parts', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Bank Fees', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Software & Subscriptions', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Wages / Casual Labour', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Advertising', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Insurance (Business)', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Professional Fees (Accounting/Legal)', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Telephone & Internet', 'business', 'deductible_expense', $businessExpense);
seedCategory($pdo, 'Other Business Expense', 'business', 'deductible_expense', $businessExpense);

$personalIncome = seedCategory($pdo, 'Personal Income', 'personal', 'non_taxable');
seedCategory($pdo, 'Salary', 'personal', 'non_taxable', $personalIncome);
seedCategory($pdo, 'Rental Income', 'personal', 'non_taxable', $personalIncome);
seedCategory($pdo, 'Other Personal Income', 'personal', 'non_taxable', $personalIncome);

$personalExpense = seedCategory($pdo, 'Personal Expense', 'personal', 'non_taxable');
seedCategory($pdo, 'Groceries', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Household', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Medical', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Education', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Insurance (Personal)', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Entertainment', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Transport', 'personal', 'non_taxable', $personalExpense);
seedCategory($pdo, 'Other Personal Expense', 'personal', 'non_taxable', $personalExpense);

$loanMovement = seedCategory($pdo, 'Loan Movement', 'business', 'capital_loan_movement');
seedCategory($pdo, 'Loan Received', 'business', 'capital_loan_movement', $loanMovement);
seedCategory($pdo, 'Loan Repayment - Capital', 'business', 'capital_loan_movement', $loanMovement);
seedCategory($pdo, 'Loan Repayment - Interest', 'business', 'deductible_expense', $loanMovement); // interest portion IS deductible, unlike capital

seedCategory($pdo, 'Internal Transfer', 'transfer', 'internal_transfer');

echo json_encode(['success' => true, 'message' => 'accounting v2 migration applied: splits, tax fields, rules redesign, category tree seeded']);
