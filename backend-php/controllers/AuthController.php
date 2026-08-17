<?php
// Authentication Controller - Handle login/logout

class AuthController {
    protected $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function handle($action, $method) {
        if ($action === 'login' && $method === 'POST') {
            $this->login();
        } elseif ($action === 'logout' && $method === 'POST') {
            $this->logout();
        } elseif ($action === 'me' && $method === 'GET') {
            $this->me();
        } else {
            http_response_code(404);
            echo Response::error('Endpoint not found', 404);
        }
    }

    // Returns the logged-in user plus their resolved effective permissions. Permissions
    // are never baked into the login token itself -- calling this fresh is what lets an
    // admin's settings edit take effect for an already-logged-in user without a re-login.
    private function me() {
        $payload = requireStaffAuth();
        $stmt = $this->pdo->prepare('SELECT id, username, email, full_name, role, customer_id FROM users WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$payload['user_id']]);
        $user = $stmt->fetch();
        if (!$user) { http_response_code(401); echo Response::error('Account not found', 401); return; }
        echo Response::success(['user' => $user, 'permissions' => $payload['permissions']]);
    }

    private function login() {
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['username']) || !isset($data['password'])) {
            echo Response::error('Username and password required', 400);
            return;
        }

        // Get user from database
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ? AND deleted_at IS NULL');
        $stmt->execute([$data['username']]);
        $user = $stmt->fetch();

        if (!$user || !verifyPassword($data['password'], $user['password_hash'])) {
            http_response_code(401);
            echo Response::error('Invalid credentials', 401);
            return;
        }

        // Generate token
        $token = generateToken($user['id'], $user['username'], $user['role'], $user['customer_id']);

        $isOwner = true;
        $hasStaff = false;
        if ($user['role'] === 'client' && $user['customer_id']) {
            $cStmt = $this->pdo->prepare("SELECT id, name, owner_customer_id FROM customers WHERE id = ?");
            $cStmt->execute([$user['customer_id']]);
            $cust = $cStmt->fetch(PDO::FETCH_ASSOC);
            $isOwner = empty($cust['owner_customer_id']);

            $sStmt = $this->pdo->prepare("SELECT COUNT(*) as count FROM portal_staff WHERE customer_id = ? AND deleted_at IS NULL");
            $sStmt->execute([$user['customer_id']]);
            $hasStaff = ((int)($sStmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0)) > 0;
        }

        http_response_code(200);
        echo Response::success([
            'token' => $token,
            'user' => [
                'id' => $user['id'],
                'username' => $user['username'],
                'email' => $user['email'],
                'full_name' => $user['full_name'],
                'role' => $user['role'],
                'customer_id' => $user['customer_id'],
                'is_owner' => $isOwner,
                'has_staff' => $hasStaff,
            ]
        ], 'Login successful');
    }

    private function logout() {
        // Token-based auth doesn't need server-side logout
        // Client just discards the token
        http_response_code(200);
        echo Response::success(null, 'Logged out successfully');
    }
}
?>
