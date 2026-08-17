<?php
// One-time cleanup (2026-08-09): a bug in FnbCreditCardPdfAdapter's skip-pattern regex
// (fixed separately) let page-break footer text leak into a handful of already-imported
// transaction descriptions, e.g. "Baywash Carwash Printed 2026-08-09, 21:30 ... Tel:
// 0860 11 22 44 Date Description...". Strips everything from "Printed 20" onward --
// specific enough it won't match any genuine merchant description. Only touches rows
// that actually contain the marker; does not re-run the import or touch amounts/dates.
require_once __DIR__ . '/config/database.php';

$stmt = $pdo->query("
    SELECT id, description FROM accounting_transactions
    WHERE description LIKE '%Printed 20%' AND deleted_at IS NULL
");
$affected = $stmt->fetchAll(PDO::FETCH_ASSOC);

$update = $pdo->prepare("UPDATE accounting_transactions SET description = ? WHERE id = ?");
$cleaned = [];
foreach ($affected as $row) {
    $pos = strpos($row['description'], 'Printed 20');
    $newDesc = trim(substr($row['description'], 0, $pos));
    $update->execute([$newDesc, $row['id']]);
    $cleaned[] = ['id' => $row['id'], 'before' => $row['description'], 'after' => $newDesc];
}

echo json_encode(['success' => true, 'cleaned_count' => count($cleaned), 'cleaned' => $cleaned], JSON_PRETTY_PRINT);
