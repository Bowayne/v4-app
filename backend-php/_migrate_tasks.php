<?php
// One-time, idempotent migration: creates the tasks table backing the staff To Do feature.
// assigned_to is nullable (a task with no assignee is a personal item, visible only to its
// creator); visibility controls whether staff other than the assignee/creator can see it --
// 'private' (default) restricts it to assignee + creator, 'all_staff' makes it a shared item
// any technician can see (e.g. a standing shop task).
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS tasks (
        id INT PRIMARY KEY AUTO_INCREMENT,
        title VARCHAR(255) NOT NULL,
        description TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending', -- pending | in_progress | completed
        priority VARCHAR(10) NOT NULL DEFAULT 'normal', -- low | normal | high
        due_date DATE NULL,
        assigned_to INT NULL,
        visibility VARCHAR(20) NOT NULL DEFAULT 'private', -- private | all_staff
        created_by INT NOT NULL,
        completed_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        deleted_by INT NULL,
        FOREIGN KEY (assigned_to) REFERENCES users(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        INDEX (assigned_to),
        INDEX (created_by),
        INDEX (status),
        INDEX (due_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo json_encode(['success' => true, 'tables_ready' => true]);
