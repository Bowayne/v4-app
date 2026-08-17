<?php
// Named approvers (with a visible/editable PIN) per customer, used by the client portal's
// quote-approval flow to record *who* at the customer approved/declined something. Every
// customer gets an auto-seeded 'HR' row (pin 159753) as a universal fallback -- see
// CustomersController::create() and the one-time backfill run for existing customers.
class PortalStaffController {
    protected $pdo;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        // $payload is the acting Burn Computers staff member's token payload, when called
        // from a staff-authenticated route (CustomersController). When called in-process by
        // PortalController for PIN verification, no staff identity exists in that context --
        // null is correct there, not a bug.
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    // Routed as /customers/{customerId}/staff (nested under CustomersController::handle(),
    // same shape as its emails/credits sub-resources). The router only carries 3 URL segments,
    // so -- matching the existing toggleEmail() convention -- PUT/DELETE take the target
    // staff row's id from the request body (staff_id), not a 4th URL segment.
    public function handle($customerId, $method) {
        if ($method === 'GET') return $this->list($customerId);
        if ($method === 'POST') return $this->create($customerId);
        if ($method === 'PUT') return $this->update($customerId);
        if ($method === 'DELETE') return $this->delete($customerId);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list($customerId) {
        $stmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE customer_id = ? AND deleted_at IS NULL ORDER BY name");
        $stmt->execute([$customerId]);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function create($customerId) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['name'])) {
            echo Response::error('Staff name is required', 400);
            return;
        }

        $isAdmin = isset($data['is_admin']) ? ($data['is_admin'] ? 1 : 0) : 1;
        $stmt = $this->pdo->prepare("INSERT INTO portal_staff (customer_id, name, pin, is_admin) VALUES (?, ?, ?, ?)");
        $stmt->execute([$customerId, $data['name'], $data['pin'] ?? null, $isAdmin]);
        $staffId = $this->pdo->lastInsertId();

        $this->audit->logCreate('PortalStaff', $staffId, ['customer_id' => $customerId, 'name' => $data['name'], 'is_admin' => $isAdmin]);

        $getStmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE id = ?");
        $getStmt->execute([$staffId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Staff added', 201);
    }

    private function update($customerId) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['staff_id'])) { echo Response::error('staff_id is required', 400); return; }
        $staffId = $data['staff_id'];

        $stmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE id = ? AND customer_id = ?");
        $stmt->execute([$staffId, $customerId]);
        $staff = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$staff) { http_response_code(404); echo Response::error('Staff not found', 404); return; }

        $updates = [];
        foreach (['name', 'pin', 'is_admin'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $field === 'is_admin' ? ($data[$field] ? 1 : 0) : $data[$field];
            }
        }
        if (!$updates) { echo Response::success($staff, 'No changes'); return; }

        $sets = implode(', ', array_map(fn($f) => "$f = ?", array_keys($updates)));
        $values = array_values($updates);
        $values[] = $staffId;
        $this->pdo->prepare("UPDATE portal_staff SET $sets, updated_at = NOW() WHERE id = ?")->execute($values);

        $this->audit->logUpdate('PortalStaff', $staffId, $staff, $updates);

        $getStmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE id = ?");
        $getStmt->execute([$staffId]);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Staff updated');
    }

    private function delete($customerId) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['staff_id'])) { echo Response::error('staff_id is required', 400); return; }
        $staffId = $data['staff_id'];

        $stmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE id = ? AND customer_id = ?");
        $stmt->execute([$staffId, $customerId]);
        $staff = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$staff) { http_response_code(404); echo Response::error('Staff not found', 404); return; }

        $this->pdo->prepare("UPDATE portal_staff SET deleted_at = NOW() WHERE id = ?")->execute([$staffId]);
        $this->audit->logDelete('PortalStaff', $staffId, $staff);
        echo Response::success(null, 'Staff removed');
    }

    // Used by the portal's PIN-verification step (not exposed as a public route --
    // called in-process by PortalController). Returns the matching staff row or null.
    public function verifyPin($customerId, $name, $pin) {
        $stmt = $this->pdo->prepare("SELECT * FROM portal_staff WHERE customer_id = ? AND name = ? AND pin = ? AND deleted_at IS NULL");
        $stmt->execute([$customerId, $name, $pin]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
?>
