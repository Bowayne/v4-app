<?php
// One-time, idempotent migration: adds jobs.shop_recommendation_repair_id -- tracks which
// repair row mirrors the job's shop_recommendation text, so JobsController::update() knows
// whether to update that repair in place or create a new one (see syncShopRecommendationRepair()).
require_once __DIR__ . '/config/database.php';

function shopRecRepairColumnExists($pdo) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND COLUMN_NAME = 'shop_recommendation_repair_id'
    ");
    $stmt->execute();
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

$added = false;
if (!shopRecRepairColumnExists($pdo)) {
    $pdo->exec("ALTER TABLE jobs ADD COLUMN shop_recommendation_repair_id INT NULL AFTER shop_recommendation");
    $pdo->exec("ALTER TABLE jobs ADD CONSTRAINT fk_jobs_shop_rec_repair FOREIGN KEY (shop_recommendation_repair_id) REFERENCES repairs(id) ON DELETE SET NULL");
    $added = true;
}

echo json_encode(['success' => true, 'column_added' => $added]);
