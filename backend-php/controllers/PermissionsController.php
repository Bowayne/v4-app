<?php
// Settings > Staff & Permissions backend. Route-level gate (index.php) already requires
// admin.manage_staff_permissions. 'administrator' is never stored here -- it's hardcoded
// in resolvePermissions() (middleware/permissions.php) and rejected by updateRole() below,
// which is the no-lockout guarantee: there's always one login that can't be misconfigured.
class PermissionsController {
    protected $pdo;
    protected $audit;
    protected $currentUser;

    const EDITABLE_ROLES = ['manager', 'technician', 'viewer'];

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    // $section: 'schema' | 'roles' | 'users'. $key: role name, user id, or null.
    public function handle($section, $key, $method) {
        if ($section === 'schema' && $method === 'GET') return $this->schema();
        if ($section === 'roles' && $method === 'GET' && !$key) return $this->listRoles();
        if ($section === 'roles' && $method === 'GET' && $key) return $this->getRole($key);
        if ($section === 'roles' && $method === 'PUT' && $key) return $this->updateRole($key);
        if ($section === 'users' && $method === 'GET' && $key) return $this->getUserPermissions($key);
        if ($section === 'users' && $method === 'PUT' && $key) return $this->updateUserPermissions($key);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function schema() {
        echo Response::success(getPermissionRegistry());
    }

    private function listRoles() {
        $roles = [];
        foreach (self::EDITABLE_ROLES as $role) {
            $roles[] = $this->roleView($role);
        }
        // Administrator shown read-only for context, never editable.
        $roles[] = ['role' => 'administrator', 'editable' => false, 'permissions' => defaultFullAccessTemplate()];
        echo Response::success($roles);
    }

    private function getRole($role) {
        if ($role === 'administrator') {
            echo Response::success(['role' => 'administrator', 'editable' => false, 'permissions' => defaultFullAccessTemplate()]);
            return;
        }
        if (!in_array($role, self::EDITABLE_ROLES)) { echo Response::error('Unknown role', 404); return; }
        echo Response::success($this->roleView($role));
    }

    private function roleView($role) {
        $stmt = $this->pdo->prepare("SELECT permissions FROM role_permissions WHERE role = ?");
        $stmt->execute([$role]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $permissions = defaultFullAccessTemplate();
        if ($row && $row['permissions']) {
            $decoded = json_decode($row['permissions'], true);
            if (is_array($decoded)) $permissions = array_replace_recursive($permissions, $decoded);
        }
        return ['role' => $role, 'editable' => true, 'permissions' => $permissions];
    }

    private function updateRole($role) {
        if ($role === 'administrator') {
            http_response_code(400);
            echo Response::error('The administrator role always has full access and cannot be edited', 400);
            return;
        }
        if (!in_array($role, self::EDITABLE_ROLES)) { echo Response::error('Unknown role', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) { echo Response::error('A permissions object is required', 400); return; }

        // Merge onto the full-access template so a partial/sparse body still yields a
        // complete, valid permission set rather than silently missing keys.
        $permissions = array_replace_recursive(defaultFullAccessTemplate(), $data);

        $stmt = $this->pdo->prepare("
            INSERT INTO role_permissions (role, permissions, updated_by) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE permissions = VALUES(permissions), updated_by = VALUES(updated_by)
        ");
        $stmt->execute([$role, json_encode($permissions), $this->currentUser['user_id'] ?? null]);

        $this->audit->log('UPDATE', 'RolePermissions', $role, null, $permissions, "Updated permissions for role: $role");
        echo Response::success(['role' => $role, 'editable' => true, 'permissions' => $permissions], 'Role permissions updated');
    }

    private function getUserPermissions($userId) {
        $userStmt = $this->pdo->prepare("SELECT id, username, full_name, role FROM users WHERE id = ? AND role != 'client'");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { http_response_code(404); echo Response::error('Staff account not found', 404); return; }

        $roleDefault = $user['role'] === 'administrator' ? defaultFullAccessTemplate() : $this->roleView($user['role'])['permissions'];

        $override = null;
        if ($user['role'] !== 'administrator') {
            $stmt = $this->pdo->prepare("SELECT overrides FROM user_permissions WHERE user_id = ?");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['overrides']) $override = json_decode($row['overrides'], true);
        }

        $effective = $override ? array_replace_recursive($roleDefault, $override) : $roleDefault;

        echo Response::success([
            'user' => $user,
            'editable' => $user['role'] !== 'administrator',
            'role_default' => $roleDefault,
            'override' => $override,
            'effective' => $effective,
        ]);
    }

    private function updateUserPermissions($userId) {
        $userStmt = $this->pdo->prepare("SELECT id, role FROM users WHERE id = ? AND role != 'client'");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { http_response_code(404); echo Response::error('Staff account not found', 404); return; }
        if ($user['role'] === 'administrator') {
            http_response_code(400);
            echo Response::error('Administrator accounts always have full access and cannot be individually restricted', 400);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data)) {
            // {} or null clears the override entirely -- back to the plain role default.
            $this->pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$userId]);
            $this->audit->log('UPDATE', 'UserPermissions', $userId, null, null, 'Cleared permission override');
            echo Response::success(null, 'Override cleared -- back to role default');
            return;
        }

        $stmt = $this->pdo->prepare("SELECT overrides FROM user_permissions WHERE user_id = ?");
        $stmt->execute([$userId]);
        $existingRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $existing = ($existingRow && $existingRow['overrides']) ? json_decode($existingRow['overrides'], true) : [];
        $merged = array_replace_recursive($existing, $data);

        $upsert = $this->pdo->prepare("
            INSERT INTO user_permissions (user_id, overrides, updated_by) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE overrides = VALUES(overrides), updated_by = VALUES(updated_by)
        ");
        $upsert->execute([$userId, json_encode($merged), $this->currentUser['user_id'] ?? null]);

        $this->audit->log('UPDATE', 'UserPermissions', $userId, null, $merged, 'Updated permission override');
        echo Response::success(['override' => $merged], 'Permission override updated');
    }
}
?>
