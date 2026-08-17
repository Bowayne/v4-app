<?php
// Authentication Middleware - Verify token on protected routes

function getAuthorizationHeader() {
    if (!empty($_GET['token'])) {
        return 'Bearer ' . $_GET['token'];
    }
    // Shared hosting (Apache+CGI/FastCGI) frequently drops the Authorization
    // header before PHP sees it, so check every place it might survive.
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                return $value;
            }
        }
    }
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key])) {
            return $_SERVER[$key];
        }
    }
    return null;
}

function requireAuth() {
    $authHeader = getAuthorizationHeader();
    $token = null;

    if ($authHeader && preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
        $token = $matches[1];
    }

    if (!$token) {
        http_response_code(401);
        die(json_encode([
            'success' => false,
            'message' => 'No authorization token provided'
        ]));
    }

    $payload = verifyToken($token);

    if (!$payload) {
        http_response_code(401);
        die(json_encode([
            'success' => false,
            'message' => 'Invalid or expired token'
        ]));
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['user_id'] = $payload['user_id'];

    return $payload;
}

// Get current user from token
function getCurrentUser() {
    return requireAuth();
}

// Staff-only routes (everything except /portal/*) must use this, not requireAuth() directly.
// requireAuth() only checks that a token is validly signed -- it does NOT check role, so a
// client-portal account's own token would otherwise pass straight through to the full staff
// API (jobs, invoices, customers, everything) with no scoping at all. Found 2026-08-03: a
// leftover client token in a browser's localStorage was silently granted full staff access
// this way. requireClientAuth() below still calls requireAuth() directly (not this), since it
// needs client tokens to succeed and checks for role === 'client' itself, the opposite gate.
function requireStaffAuth() {
    $payload = requireAuth();
    if (($payload['role'] ?? null) === 'client') {
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'message' => 'This endpoint requires a staff account'
        ]));
    }
    // Resolved fresh from the DB on every request (never baked into the token) so an
    // admin's permission edit takes effect for an already-logged-in user immediately,
    // with no re-login required. See middleware/permissions.php.
    global $pdo;
    $payload['permissions'] = resolvePermissions($pdo, $payload['role'] ?? null, $payload['user_id'] ?? null);
    return $payload;
}

// Client-portal routes only: requires a role='client' token, and resolves the caller's
// customer scope -- their own customer_id plus every customer that lists them as owner
// (e.g. Cool_Ninja's token resolves to itself + all 3 branches; a branch's token resolves
// to just itself). Every portal query must filter by this server-computed scope -- never
// trust a customer_id supplied in the request itself.
function requireClientAuth($pdo) {
    $payload = requireAuth();

    if (($payload['role'] ?? null) !== 'client' || empty($payload['customer_id'])) {
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'message' => 'This endpoint is for client-portal accounts only'
        ]));
    }

    $customerId = $payload['customer_id'];
    $scope = [$customerId];

    $stmt = $pdo->prepare("SELECT id FROM customers WHERE owner_customer_id = ? AND deleted_at IS NULL");
    $stmt->execute([$customerId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $branchId) {
        $scope[] = (int)$branchId;
    }

    $payload['customer_scope'] = $scope;
    return $payload;
}
?>
