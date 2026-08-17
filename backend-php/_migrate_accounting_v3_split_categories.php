<?php
// One-time migration, Accounting AI Phase 3 (2026-08-14): splits the two combined
// split-capable expense categories into their real-world components, each with its own
// owner-supplied default_business_percent, per the user's actual usage ratios:
//   Electricity 25% business, Water 10% business, Car Fuel 75% business,
//   Car Maintenance 75% business (new category -- "Repairs & Parts" is shop/equipment
//   repairs, not vehicle, so it stays separate and untouched).
// Confirmed with user (2026-08-14) before running: nothing has been classified into
// 'Utilities (Electricity/Water)' or 'Fuel & Travel' yet (no import has reached Phase 3
// classification), so this is a pure category-tree edit -- no transaction reassignment
// needed. Renames the two existing rows in place (keeps their ids stable in case
// anything already references them) and inserts two new sibling rows.
require_once __DIR__ . '/config/database.php';

$businessExpenseId = $pdo->query("SELECT id FROM accounting_categories WHERE name = 'Business Expense' AND parent_id IS NULL")->fetchColumn();
if (!$businessExpenseId) {
    echo json_encode(['success' => false, 'message' => "'Business Expense' parent category not found -- migration not applied"]);
    exit;
}

$renameAndSetPercent = $pdo->prepare("UPDATE accounting_categories SET name = ?, default_business_percent = ? WHERE name = ? AND parent_id = ?");
$insertSibling = $pdo->prepare("
    INSERT INTO accounting_categories (parent_id, name, business_personal, default_business_percent, tax_category)
    VALUES (?, ?, 'business', ?, 'deductible_expense')
");

$renamed = 0;
$renamed += $renameAndSetPercent->execute(['Electricity', 25.00, 'Utilities (Electricity/Water)', $businessExpenseId]) ? $renameAndSetPercent->rowCount() : 0;
$renamed += $renameAndSetPercent->execute(['Car Fuel', 75.00, 'Fuel & Travel', $businessExpenseId]) ? $renameAndSetPercent->rowCount() : 0;

$inserted = 0;
if ($renamed >= 1) {
    $insertSibling->execute([$businessExpenseId, 'Water', 10.00]);
    $inserted++;
    $insertSibling->execute([$businessExpenseId, 'Car Maintenance', 75.00]);
    $inserted++;
}

echo json_encode([
    'success' => true,
    'message' => "Renamed $renamed categories (Utilities->Electricity 25%, Fuel & Travel->Car Fuel 75%), inserted $inserted new categories (Water 10%, Car Maintenance 75%)",
]);
