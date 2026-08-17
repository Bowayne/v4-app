<?php
require_once __DIR__ . '/config/database.php';
$stmt = $pdo->prepare("SELECT id, name, phone, billing_address, delivery_address, created_at, deleted_at FROM customers WHERE name LIKE '%smart%' OR name LIKE '%mix%' OR name LIKE '%technolog%' OR name LIKE '%hannes%' OR name LIKE '%cloete%' OR phone LIKE '%7559%' ORDER BY id ASC");
$stmt->execute();
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$result = [];
foreach ($customers as $c) {
    $cid = $c['id'];
    $invStmt = $pdo->prepare("SELECT id, invoice_number, total_amount, status FROM invoices WHERE customer_id = ? AND deleted_at IS NULL");
    $invStmt->execute([$cid]);
    $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);

    $qStmt = $pdo->prepare("SELECT id, quote_number, total_amount, status FROM quotes WHERE customer_id = ? AND deleted_at IS NULL");
    $qStmt->execute([$cid]);
    $quotes = $qStmt->fetchAll(PDO::FETCH_ASSOC);

    $jStmt = $pdo->prepare("SELECT id, job_number, status FROM jobs WHERE customer_id = ? AND deleted_at IS NULL");
    $jStmt->execute([$cid]);
    $jobs = $jStmt->fetchAll(PDO::FETCH_ASSOC);

    $result[] = [
        'customer' => $c,
        'invoices_count' => count($invoices),
        'invoices' => $invoices,
        'quotes_count' => count($quotes),
        'quotes' => $quotes,
        'jobs_count' => count($jobs),
        'jobs' => $jobs,
    ];
}

header('Content-Type: application/json');
echo json_encode($result, JSON_PRETTY_PRINT);

