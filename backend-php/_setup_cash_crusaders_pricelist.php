<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);
// One-off (confirmed with user): create "Pricelist 1" as a copy of the Default list's price
// tree, then point every Cash Crusaders customer (Herman Kitshoff + all Cash_Crusaders_* branches)
// at it, so they can be repriced independently of Default later.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';
require_once __DIR__ . '/controllers/PriceListsController.php';

$audit = new AuditLogger($pdo, null);

$defaultStmt = $pdo->query("SELECT id FROM price_lists WHERE is_default = 1 AND deleted_at IS NULL LIMIT 1");
$default = $defaultStmt->fetch(PDO::FETCH_ASSOC);
if (!$default) { echo json_encode(['success' => false, 'message' => 'No default price list found']); exit; }
$defaultId = $default['id'];

// Idempotent: reuse "Pricelist 1" if this script already ran once.
$existingStmt = $pdo->prepare("SELECT id FROM price_lists WHERE name = 'Pricelist 1' AND deleted_at IS NULL");
$existingStmt->execute();
$existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $newListId = $existing['id'];
    $created = false;
} else {
    $pdo->prepare("INSERT INTO price_lists (name, is_default) VALUES ('Pricelist 1', 0)")->execute();
    $newListId = $pdo->lastInsertId();
    $audit->logCreate('PriceList', $newListId, ['name' => 'Pricelist 1', 'copied_from' => $defaultId]);
    $created = true;

    // Copy the whole tree, remapping parent_id as we go (root nodes first, since a child's
    // parent must already exist in $idMap before the child's INSERT).
    $tree = PriceListsController::buildTree($pdo, $defaultId);
    $insertStmt = $pdo->prepare("
        INSERT INTO price_tree_nodes
            (price_list_id, parent_id, answer_label, question_label, is_outcome, price_min, price_max, confidence_percent, notes, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $copyNode = function($node, $newParentId) use (&$copyNode, $pdo, $insertStmt, $newListId) {
        $insertStmt->execute([
            $newListId, $newParentId, $node['answer_label'], $node['question_label'],
            $node['is_outcome'], $node['price_min'], $node['price_max'],
            $node['confidence_percent'], $node['notes'], $node['sort_order'],
        ]);
        $newId = $pdo->lastInsertId();
        foreach ($node['children'] as $child) {
            $copyNode($child, $newId);
        }
    };
    foreach ($tree as $rootNode) {
        $copyNode($rootNode, null);
    }
}

// Every Cash Crusaders-related customer: the owner account plus all branch customers.
$stmt = $pdo->prepare("
    SELECT id, name FROM customers
    WHERE deleted_at IS NULL AND (name LIKE 'Cash\\_Crusaders%' OR name = 'Herman Kitshoff')
");
$stmt->execute();
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$updated = [];
$updateStmt = $pdo->prepare("UPDATE customers SET price_list_id = ? WHERE id = ?");
foreach ($customers as $cust) {
    $updateStmt->execute([$newListId, $cust['id']]);
    $audit->log('UPDATE', 'Customer', $cust['id'], null, ['price_list_id' => $newListId], 'Assigned to Pricelist 1 (Cash Crusaders group)');
    $updated[] = $cust['name'];
}

echo json_encode(['success' => true, 'price_list_created' => $created, 'price_list_id' => $newListId, 'customers_updated' => $updated]);
