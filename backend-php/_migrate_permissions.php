<?php
// One-time (idempotent, safe to re-run) migration for the staff permission system.
// Follows the _migrate_supplemental.php convention: hit once by URL, CREATE TABLE IF
// NOT EXISTS, guarded ALTER TABLE ADD COLUMN checks via information_schema.
//
// Every role starts seeded at FULL ACCESS (defaultFullAccessTemplate()) -- this
// migration is behavior-preserving by construction. The actual restriction of any
// specific role/user happens afterward, live, through Settings > Staff & Permissions.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/middleware/permissions.php';

$result = ['tables_created' => [], 'columns_added' => [], 'roles_seeded' => []];

function columnExists($pdo, $table, $column) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

function foreignKeyExists($pdo, $table, $column) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
              AND REFERENCED_TABLE_NAME IS NOT NULL
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'] > 0;
}

// --- New tables -------------------------------------------------------------------

$pdo->exec("
    CREATE TABLE IF NOT EXISTS role_permissions (
        role VARCHAR(50) PRIMARY KEY,
        permissions JSON NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        updated_by INT NULL,
        FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$result['tables_created'][] = 'role_permissions';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS user_permissions (
        user_id INT PRIMARY KEY,
        overrides JSON NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        updated_by INT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$result['tables_created'][] = 'user_permissions';

// --- created_by / deleted_by on jobs, checklists, quotes, invoices ----------------
// No backfill from the existing free-text `technician` name field (unreliable --
// it's a plain string, not a link to a user account). Legacy rows show "Created by —".

foreach (['jobs', 'checklists', 'quotes', 'invoices'] as $table) {
    if (!columnExists($pdo, $table, 'created_by')) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN created_by INT NULL");
        $result['columns_added'][] = "$table.created_by";
    }
    if (!foreignKeyExists($pdo, $table, 'created_by')) {
        $pdo->exec("ALTER TABLE $table ADD FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL");
    }

    if (!columnExists($pdo, $table, 'deleted_by')) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN deleted_by INT NULL");
        $result['columns_added'][] = "$table.deleted_by";
    }
    if (!foreignKeyExists($pdo, $table, 'deleted_by')) {
        $pdo->exec("ALTER TABLE $table ADD FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE SET NULL");
    }
}

// --- Seed role defaults at full access --------------------------------------------
// 'administrator' deliberately gets no row -- it's hardcoded in resolvePermissions()
// and never stored/editable. 'client' is not a staff role and has no permission set.

$fullAccess = json_encode(defaultFullAccessTemplate());
$seedStmt = $pdo->prepare("
    INSERT INTO role_permissions (role, permissions) VALUES (?, ?)
    ON DUPLICATE KEY UPDATE role = role
");
foreach (['manager', 'technician', 'viewer'] as $role) {
    $seedStmt->execute([$role, $fullAccess]);
    $result['roles_seeded'][] = $role;
}

echo json_encode(['success' => true] + $result);
