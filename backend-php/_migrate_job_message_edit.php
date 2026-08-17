<?php
// One-time, idempotent migration: adds edited_at (nullable) to job_messages so the chat UI
// can show "(edited)" and enforce the 5-minute edit window against created_at.
require_once __DIR__ . '/config/database.php';

$col = $pdo->query("SHOW COLUMNS FROM job_messages LIKE 'edited_at'")->fetch();
if (!$col) {
    $pdo->exec("ALTER TABLE job_messages ADD COLUMN edited_at TIMESTAMP NULL DEFAULT NULL");
}

echo json_encode(['success' => true]);
