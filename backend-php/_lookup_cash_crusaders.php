<?php
// Read-only, one-off lookup (no writes) -- confirms the live customer_id/owner_customer_id
// for the Cash Crusaders branches before any owner relink, and checks whether
// Fichardtpark/Bloem Gate branches actually exist as customers yet. Delete after use.
require_once __DIR__ . '/config/database.php';

$stmt = $pdo->query("
    SELECT id, name, owner_customer_id, phone
    FROM customers
    WHERE deleted_at IS NULL
      AND (name LIKE '%Cash_Crusaders%' OR name LIKE '%Cash Crusaders%'
           OR name LIKE '%Fichardt%' OR name LIKE '%Bloem%' OR name LIKE '%Maxeke%'
           OR name LIKE '%Maxette%' OR name LIKE '%Mimosa%' OR name LIKE '%Kitshoff%')
    ORDER BY name
");
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_PRETTY_PRINT);
