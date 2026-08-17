<?php
// Internal staff account management (Settings > Staff & Permissions). Nothing like this
// existed before -- role assignment was previously only possible via a direct DB edit.
// Route-level gate (index.php) already requires admin.manage_staff_permissions; this
// controller additionally protects the 'administrator' role itself so a manager account
// (which can also hold manage_staff_permissions, if an admin chooses to grant it) can't
// mint or demote administrators.
class UsersController {
    protected $pdo;
    protected $audit;
    protected $currentUser;

    const SAFE_FIELDS = "id, username, email, full_name, role, created_at, updated_at, deleted_at";

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function countActiveAdmins($excludeUserId = null) {
        $sql = "SELECT COUNT(*) c FROM users WHERE role = 'administrator' AND deleted_at IS NULL";
        $params = [];
        if ($excludeUserId) {
            $sql .= " AND id != ?";
            $params[] = $excludeUserId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'];
    }

    private function list() {
        $includeArchived = ($_GET['include_archived'] ?? '') === '1';
        $where = $includeArchived ? '1=1' : 'deleted_at IS NULL';
        $stmt = $this->pdo->query("SELECT " . self::SAFE_FIELDS . " FROM users WHERE role != 'client' AND $where ORDER BY full_name, username");
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function get($id) {
        $stmt = $this->pdo->prepare("SELECT " . self::SAFE_FIELDS . " FROM users WHERE id = ? AND role != 'client'");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { http_response_code(404); echo Response::error('Staff account not found', 404); return; }
        echo Response::success($user);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        foreach (['username', 'email', 'password', 'full_name', 'role'] as $field) {
            if (empty($data[$field])) { echo Response::error("$field is required", 400); return; }
        }

        $role = $data['role'];
        if ($role === 'client') { echo Response::error('Client-portal accounts are created from a customer record, not here', 400); return; }
        if ($role === 'administrator' && ($this->currentUser['role'] ?? null) !== 'administrator') {
            http_response_code(403);
            echo Response::error('Only an administrator can create another administrator account', 403);
            return;
        }
        if (!in_array($role, ['administrator', 'manager', 'technician', 'viewer'])) {
            echo Response::error('Invalid role', 400);
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO users (username, email, password_hash, full_name, role)
            VALUES (?, ?, ?, ?, ?)
        ");
        try {
            $stmt->execute([$data['username'], $data['email'], hashPassword($data['password']), $data['full_name'], $role]);
        } catch (PDOException $e) {
            echo Response::error('Username or email already in use', 409);
            return;
        }
        $userId = $this->pdo->lastInsertId();

        $this->audit->logCreate('User', $userId, ['username' => $data['username'], 'role' => $role]);

        $getStmt = $this->pdo->prepare("SELECT " . self::SAFE_FIELDS . " FROM users WHERE id = ?");
        $getStmt->execute([$userId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Staff account created', 201);
    }

    private function update($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'client'");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { http_response_code(404); echo Response::error('Staff account not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $updates = [];

        foreach (['full_name', 'email'] as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }

        if (array_key_exists('role', $data) && $data['role'] !== $user['role']) {
            $newRole = $data['role'];
            if (!in_array($newRole, ['administrator', 'manager', 'technician', 'viewer'])) {
                echo Response::error('Invalid role', 400); return;
            }
            $callerIsAdmin = ($this->currentUser['role'] ?? null) === 'administrator';
            if (($newRole === 'administrator' || $user['role'] === 'administrator') && !$callerIsAdmin) {
                http_response_code(403);
                echo Response::error('Only an administrator can grant or remove administrator status', 403);
                return;
            }
            // Last-administrator guard: never let the final administrator account be demoted.
            if ($user['role'] === 'administrator' && $newRole !== 'administrator' && $this->countActiveAdmins($id) === 0) {
                http_response_code(409);
                echo Response::error('Cannot demote the last remaining administrator account', 409);
                return;
            }
            $updates['role'] = $newRole;
        }

        if (!empty($data['password'])) {
            $updates['password_hash'] = hashPassword($data['password']);
        }

        if (empty($updates)) { echo Response::success(null, 'No changes'); return; }

        $sets = [];
        $params = [];
        foreach ($updates as $key => $value) { $sets[] = "$key = ?"; $params[] = $value; }
        $params[] = $id;
        $this->pdo->prepare("UPDATE users SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ?")->execute($params);

        $this->audit->logUpdate('User', $id, ['role' => $user['role']], array_diff_key($updates, ['password_hash' => 1]));

        $getStmt = $this->pdo->prepare("SELECT " . self::SAFE_FIELDS . " FROM users WHERE id = ?");
        $getStmt->execute([$id]);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Staff account updated');
    }

    private function delete($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'client' AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { http_response_code(404); echo Response::error('Staff account not found', 404); return; }

        if ($user['role'] === 'administrator' && $this->countActiveAdmins($id) === 0) {
            http_response_code(409);
            echo Response::error('Cannot deactivate the last remaining administrator account', 409);
            return;
        }

        $this->pdo->prepare("UPDATE users SET deleted_at = NOW() WHERE id = ?")->execute([$id]);
        $this->audit->logDelete('User', $id, ['username' => $user['username'], 'role' => $user['role']]);
        echo Response::success(null, 'Staff account deactivated');
    }
}
?>
