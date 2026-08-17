<?php
// Customers Controller - Handle customer CRUD, multi-email, owner/branch, credits

class CustomersController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $currentUser;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'customers');
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        // The customer picker (job/checklist creation) needs a lightweight name list without
        // full Customers-module access -- list() already redacts phone/address/email per the
        // caller's customers.view_contact_info permission, same as every other list() action.
        // Everything else here (single-customer detail, create/edit/delete, emails, credits,
        // portal-staff PINs, statements) requires the Customers tab.
        if ($method === 'GET' && !$id) return $this->list();

        requireTabAccess($this->currentUser, 'customers');

        if ($id && $action === 'emails') {
            if ($method === 'GET') return $this->listEmails($id);
            if ($method === 'POST') return $this->addEmail($id);
            if ($method === 'PUT') return $this->toggleEmail($id);
        }

        if ($id && $action === 'credits') {
            if ($method === 'GET') return $this->listCredits($id);
        }

        if ($id && $action === 'staff') {
            require_once __DIR__ . '/PortalStaffController.php';
            return (new PortalStaffController($this->pdo, $this->currentUser))->handle($id, $method);
        }

        if ($id && $action === 'statement') {
            require_once __DIR__ . '/CustomerStatementController.php';
            return (new CustomerStatementController($this->pdo))->handle($id, $method);
        }

        if ($id && $action === 'apply-owner-preference-to-branches' && $method === 'POST') {
            return $this->applyOwnerPreferenceToBranches($id);
        }

        if ($id && $action === 'history' && $method === 'GET') return $this->history($id);
        if ($id && $action === 'restore' && $method === 'POST') return $this->restore($id);

        if ($id === 'all-credentials' && $method === 'GET') return $this->getAllCredentials();

        if ($id && $action === 'portal-login') {
            if ($method === 'GET') return $this->getPortalLogin($id);
            if ($method === 'PUT') return $this->updatePortalLogin($id);
        }

        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Endpoint not found', 404);
    }

    // Returns every non-deleted customer that has either a client portal login or at least
    // one portal staff (PIN approver), bundled into one response so the Credentials tab
    // doesn't need an N+1 fetch per customer.
    private function getAllCredentials() {
        // Portal logins: one users row per customer (role='client')
        $loginStmt = $this->pdo->query("
            SELECT u.customer_id, u.id AS user_id, u.username, u.email AS portal_email, u.portal_password_plain
            FROM users u
            WHERE u.role = 'client' AND u.deleted_at IS NULL AND u.customer_id IS NOT NULL
        ");
        $loginByCustomer = [];
        foreach ($loginStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $loginByCustomer[(int)$row['customer_id']] = $row;
        }

        // All portal staff across all customers
        $staffStmt = $this->pdo->query("
            SELECT ps.id, ps.customer_id, ps.name, ps.pin
            FROM portal_staff ps
            INNER JOIN customers c ON c.id = ps.customer_id
            WHERE ps.deleted_at IS NULL AND c.deleted_at IS NULL
            ORDER BY ps.customer_id, ps.name ASC
        ");
        $staffByCustomer = [];
        foreach ($staffStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $staffByCustomer[(int)$row['customer_id']][] = $row;
        }

        // All non-deleted customers
        $custStmt = $this->pdo->query("SELECT id, name FROM customers WHERE deleted_at IS NULL ORDER BY name ASC");
        $result = [];
        foreach ($custStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cid = (int)$c['id'];
            $login = $loginByCustomer[$cid] ?? null;
            $staff = $staffByCustomer[$cid] ?? [];
            if (!$login && empty($staff)) continue; // skip customers with no credentials at all
            $result[] = [
                'customer_id'  => $cid,
                'customer_name' => $c['name'],
                'portal_login'  => $login ? [
                    'user_id'      => $login['user_id'],
                    'username'     => $login['username'],
                    'portal_email' => $login['portal_email'],
                    'password'     => $login['portal_password_plain'],
                ] : null,
                'staff'         => $staff,
            ];
        }
        echo Response::success($result);
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = $_GET['per_page'] ?? 20;
        $search = $_GET['search'] ?? null;
        $includeArchived = ($_GET['include_archived'] ?? '') === '1';

        $offset = ($page - 1) * $perPage;
        $deletedClause = $includeArchived ? '1=1' : 'c.deleted_at IS NULL';

        if ($search) {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a
            // named placeholder more than once, so bind it separately per occurrence.
            $where = "$deletedClause AND (c.name LIKE :s1 OR c.phone LIKE :s2 OR c.vat_number LIKE :s3 OR c.account_number LIKE :s5 OR EXISTS (SELECT 1 FROM customer_emails ce WHERE ce.customer_id = c.id AND ce.email LIKE :s4) OR EXISTS (
                SELECT 1 FROM jobs j
                LEFT JOIN devices d ON j.device_id = d.id
                WHERE j.customer_id = c.id
                  AND (j.job_number LIKE :s6a OR j.stock_code LIKE :s6b OR d.brand LIKE :s6c OR d.model LIKE :s6d OR d.serial_number LIKE :s6e)
            ))";
            $term = "%$search%";
            $params = [':s1' => $term, ':s2' => $term, ':s3' => $term, ':s4' => $term, ':s5' => $term, ':s6a' => $term, ':s6b' => $term, ':s6c' => $term, ':s6d' => $term, ':s6e' => $term];
        } else {
            $where = $deletedClause;
            $params = [];
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as total FROM customers c WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->pdo->prepare(
            "SELECT c.*, (SELECT ce.email FROM customer_emails ce WHERE ce.customer_id = c.id AND ce.is_active = 1 ORDER BY ce.id LIMIT 1) as primary_email
             FROM customers c WHERE $where ORDER BY c.name ASC LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);

        // Active vs archived counts for the "smart search" indicator
        $activeCountStmt = $this->pdo->query("SELECT COUNT(*) as c FROM customers WHERE deleted_at IS NULL");
        $archivedCountStmt = $this->pdo->query("SELECT COUNT(*) as c FROM customers WHERE deleted_at IS NOT NULL");

        $items = PermissionFilter::redactCustomerPII($stmt->fetchAll(PDO::FETCH_ASSOC), $this->currentUser['permissions'] ?? []);

        http_response_code(200);
        echo json_encode([
            'success' => true,
            'message' => 'Success',
            'data' => $items,
            'pagination' => [
                'total' => $total,
                'page' => (int)$page,
                'per_page' => (int)$perPage,
                'total_pages' => ceil($total / $perPage)
            ],
            'counts' => [
                'active' => (int)$activeCountStmt->fetch(PDO::FETCH_ASSOC)['c'],
                'archived' => (int)$archivedCountStmt->fetch(PDO::FETCH_ASSOC)['c'],
            ]
        ]);
    }

    private function get($id) {
        $customer = $this->db->getById($id);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        $emailStmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE customer_id = ? ORDER BY id");
        $emailStmt->execute([$id]);
        $customer['emails'] = $emailStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($customer['owner_customer_id']) {
            $ownerStmt = $this->pdo->prepare("SELECT id, name, price_list_id FROM customers WHERE id = ?");
            $ownerStmt->execute([$customer['owner_customer_id']]);
            $customer['owner'] = $ownerStmt->fetch(PDO::FETCH_ASSOC);
        }

        $branchStmt = $this->pdo->prepare("SELECT id, name FROM customers WHERE owner_customer_id = ? AND deleted_at IS NULL");
        $branchStmt->execute([$id]);
        $customer['branches'] = $branchStmt->fetchAll(PDO::FETCH_ASSOC);

        $customer = PermissionFilter::redactCustomerPII($customer, $this->currentUser['permissions'] ?? []);
        echo Response::success($customer);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['name'])) {
            echo Response::error('Customer name is required', 400);
            return;
        }

        $fields = [
            'name' => $data['name'],
            'customer_type' => $data['customer_type'] ?? 'individual',
            'account_number' => $data['account_number'] ?? null,
            'phone' => $data['phone'] ?? null,
            'billing_address' => $data['billing_address'] ?? null,
            'delivery_address' => $data['delivery_address'] ?? $data['billing_address'] ?? null,
            'city' => $data['city'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'country' => $data['country'] ?? 'South Africa',
            'vat_number' => $data['vat_number'] ?? null,
            'company_registration_number' => $data['company_registration_number'] ?? null,
            'owner_customer_id' => $data['owner_customer_id'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        // Optional fields used by the V3 historical data import (scripts/import_v3_customers.py) —
        // absent/null for every normal UI-driven create.
        foreach (['legacy_source', 'legacy_id', 'raw_json', 'sla_monthly_fee', 'sla_rollover_months',
                  'created_at', 'updated_at', 'deleted_at'] as $importField) {
            if (array_key_exists($importField, $data)) $fields[$importField] = $data[$importField];
        }
        if (array_key_exists('raw_json', $fields) && $fields['raw_json'] !== null && !is_string($fields['raw_json'])) {
            $fields['raw_json'] = json_encode($fields['raw_json']);
        }

        $customerId = $this->db->create($fields);

        // Optional initial email
        if (!empty($data['email'])) {
            $this->pdo->prepare("INSERT INTO customer_emails (customer_id, email, label, is_active) VALUES (?, ?, 'primary', 1)")
                ->execute([$customerId, $data['email']]);
        }

        // Optional batch of additional emails (import path — avoids one extra request per email)
        if (!empty($data['emails']) && is_array($data['emails'])) {
            $emailStmt = $this->pdo->prepare("INSERT INTO customer_emails (customer_id, email, label, is_active) VALUES (?, ?, ?, ?)");
            foreach ($data['emails'] as $e) {
                if (empty($e['email'])) continue;
                $emailStmt->execute([$customerId, $e['email'], $e['label'] ?? null, !empty($e['is_active']) ? 1 : 0]);
            }
        }

        // Every customer gets a universal "HR" portal approver as a fallback identity for
        // the client-portal PIN-approval step, before any named staff are added.
        $this->pdo->prepare("INSERT IGNORE INTO portal_staff (customer_id, name, pin) VALUES (?, 'HR', '159753')")
            ->execute([$customerId]);

        // getById() filters deleted_at IS NULL, which would hide the row here if the import
        // path just created it pre-deleted (preserving an already-archived V3 record) — fall
        // back to an unfiltered fetch so the response/audit log still reflect the real row.
        $customer = $this->db->getById($customerId);
        if (!$customer) {
            $rawStmt = $this->pdo->prepare("SELECT * FROM customers WHERE id = ?");
            $rawStmt->execute([$customerId]);
            $customer = $rawStmt->fetch(PDO::FETCH_ASSOC);
        }
        $this->audit->logCreate('Customer', $customerId, $customer);

        http_response_code(201);
        echo Response::success($customer, 'Customer created successfully', 201);
    }

    private function update($id) {
        $customer = $this->db->getById($id);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $allowed = ['name', 'customer_type', 'account_number', 'phone', 'billing_address', 'delivery_address', 'city', 'postal_code',
                    'country', 'vat_number', 'company_registration_number', 'owner_customer_id', 'notes', 'price_list_id',
                    'price_list_manually_set', 'use_owner_info_on_documents'];
        $updates = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }

        // A branch (has owner_customer_id) whose price_list_id staff picks directly is a
        // manual override -- flag it so the owner->branch cascade below leaves it alone from
        // here on, even after future owner price list changes. Skipped when the caller already
        // sent an explicit price_list_manually_set (the "Reset to follow owner" action clears
        // it back to 0 in the same request that resyncs price_list_id).
        if (array_key_exists('price_list_id', $updates) && $customer['owner_customer_id'] && !array_key_exists('price_list_manually_set', $updates)) {
            $updates['price_list_manually_set'] = 1;
        }

        $this->audit->logUpdate('Customer', $id, $customer, $updates);
        $this->db->update($id, $updates);

        // Cascade this customer's own price_list_id to every branch under it (owner_customer_id
        // = this id) that hasn't been manually overridden -- mirrors applyOwnerPreferenceToBranches()
        // but runs automatically on every save rather than needing a separate button click.
        if (array_key_exists('price_list_id', $updates)) {
            $this->pdo->prepare("
                UPDATE customers SET price_list_id = ?, updated_at = NOW()
                WHERE owner_customer_id = ? AND price_list_manually_set = 0 AND deleted_at IS NULL
            ")->execute([$updates['price_list_id'], $id]);
        }

        // Keeps this customer's OneDrive folder (and, on a name change, their already-uploaded
        // files) matching our owner/branch structure -- see OneDriveFolderSync. Only worth
        // checking when name or owner_customer_id actually changed; best-effort, never fails
        // the customer save.
        if (array_key_exists('name', $updates) || array_key_exists('owner_customer_id', $updates)) {
            require_once __DIR__ . '/../utils/OneDriveFolderSync.php';
            (new OneDriveFolderSync($this->pdo))->syncAfterCustomerChange(
                $id,
                $customer['owner_customer_id'] ?? null,
                array_key_exists('name', $updates) ? $customer['name'] : null
            );
        }

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Customer updated successfully');
    }

    // Copies this customer's own use_owner_info_on_documents value to every sibling
    // (every other customer sharing the same owner_customer_id) -- one clean bulk action
    // instead of the admin having to open each branch individually.
    private function applyOwnerPreferenceToBranches($id) {
        $customer = $this->db->getById($id);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }
        if (!$customer['owner_customer_id']) {
            echo Response::error('This customer has no owner account, so there are no sibling branches', 400);
            return;
        }

        $stmt = $this->pdo->prepare("
            UPDATE customers SET use_owner_info_on_documents = ?, updated_at = NOW()
            WHERE owner_customer_id = ? AND id != ? AND deleted_at IS NULL
        ");
        $stmt->execute([$customer['use_owner_info_on_documents'], $customer['owner_customer_id'], $id]);

        $this->audit->logUpdate('Customer', $id, [], [
            'action' => 'apply_owner_preference_to_branches',
            'value' => $customer['use_owner_info_on_documents'],
            'affected_rows' => $stmt->rowCount(),
        ]);

        echo Response::success(['updated_count' => $stmt->rowCount()], 'Applied to all sibling branches');
    }

    private function delete($id) {
        $customer = $this->db->getById($id);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }
        $this->audit->logDelete('Customer', $id, $customer);
        $this->db->delete($id);
        echo Response::success(null, 'Customer deleted successfully');
    }

    // Every Customer update (staff-side or via the client portal) logs the full pre-change
    // row as old_values (AuditLogger), so this is just a read of that trail -- no separate
    // history table needed.
    private function history($id) {
        $stmt = $this->pdo->prepare("
            SELECT al.id, al.action, al.old_values, al.new_values, al.timestamp,
                   u.full_name as changed_by_name
            FROM audit_log al
            LEFT JOIN users u ON u.id = al.user_id
            WHERE al.entity_type = 'Customer' AND al.entity_id = ?
            ORDER BY al.timestamp DESC LIMIT 50
        ");
        $stmt->execute([$id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['old_values'] = $row['old_values'] ? json_decode($row['old_values'], true) : null;
            $row['new_values'] = $row['new_values'] ? json_decode($row['new_values'], true) : null;
        }
        unset($row);
        echo Response::success($rows);
    }

    // Reverts to the pre-change snapshot captured in one history entry (e.g. undoing a
    // mistaken edit a customer made via the portal). Restricted to the same editable-field
    // allowlist used elsewhere, never id/timestamps/soft-delete state.
    private function restore($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $auditLogId = $data['audit_log_id'] ?? null;
        if (!$auditLogId) { echo Response::error('audit_log_id is required', 400); return; }

        $stmt = $this->pdo->prepare("SELECT * FROM audit_log WHERE id = ? AND entity_type = 'Customer' AND entity_id = ?");
        $stmt->execute([$auditLogId, $id]);
        $logRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$logRow || !$logRow['old_values']) { echo Response::error('Nothing to restore from that history entry', 404); return; }

        $oldValues = json_decode($logRow['old_values'], true);
        $restorable = ['name', 'customer_type', 'account_number', 'phone', 'billing_address', 'delivery_address',
                        'city', 'postal_code', 'country', 'vat_number', 'company_registration_number', 'notes'];
        $updates = [];
        foreach ($restorable as $field) {
            if (array_key_exists($field, $oldValues)) $updates[$field] = $oldValues[$field];
        }
        if (!$updates) { echo Response::error('Nothing restorable in that history entry', 400); return; }

        $current = $this->db->getById($id);
        if (!$current) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($updates)));
        $stmt = $this->pdo->prepare("UPDATE customers SET $set, updated_at = NOW() WHERE id = ?");
        $stmt->execute([...array_values($updates), $id]);

        $this->audit->log('RESTORE', 'Customer', $id, $current, $updates, "Restored from history entry #{$auditLogId}");

        echo Response::success($this->db->getById($id), 'Restored previous values');
    }

    // Client-portal login (users.role='client') for this customer -- lets staff see the
    // portal username and set/reset the password at will, and create one if the customer
    // doesn't have portal access yet. Distinct from portal_staff (the in-app PIN-approver
    // list) -- this is the actual login account.
    private function getPortalLogin($customerId) {
        $stmt = $this->pdo->prepare("SELECT id, username, email, portal_password_plain, created_at FROM users WHERE customer_id = ? AND role = 'client' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$customerId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        echo Response::success(['has_account' => (bool)$account, 'account' => $account ?: null]);
    }

    private function updatePortalLogin($customerId) {
        $customer = $this->db->getById($customerId);
        if (!$customer) { http_response_code(404); echo Response::error('Customer not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $stmt = $this->pdo->prepare("SELECT * FROM users WHERE customer_id = ? AND role = 'client' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$customerId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            if (empty($data['username']) || empty($data['password'])) {
                echo Response::error('Username and password are required to create a portal login', 400);
                return;
            }
            $insert = $this->pdo->prepare("
                INSERT INTO users (username, email, password_hash, portal_password_plain, full_name, role, customer_id)
                VALUES (?, ?, ?, ?, ?, 'client', ?)
            ");
            try {
                $insert->execute([
                    $data['username'],
                    $data['email'] ?? ($data['username'] . '@portal.local'),
                    hashPassword($data['password']),
                    $data['password'],
                    $customer['name'],
                    $customerId,
                ]);
            } catch (PDOException $e) {
                echo Response::error('That username is already in use', 409);
                return;
            }
            $userId = $this->pdo->lastInsertId();
            $this->audit->logCreate('PortalLogin', $userId, ['customer_id' => $customerId, 'username' => $data['username']]);
            http_response_code(201);
            echo Response::success(['has_account' => true], 'Portal login created', 201);
            return;
        }

        $updates = [];
        if (!empty($data['username']) && $data['username'] !== $existing['username']) $updates['username'] = $data['username'];
        if (!empty($data['password'])) {
            $updates['password_hash'] = hashPassword($data['password']);
            // Kept in the clear (mirrors portal_staff.pin's existing plain-text convention)
            // purely so staff can look up a customer's portal password from the Credentials
            // tab -- user's explicit call 2026-08-10 after finding the old hash unrecoverable.
            $updates['portal_password_plain'] = $data['password'];
        }
        if (!$updates) { echo Response::success(null, 'No changes'); return; }

        $sets = [];
        $params = [];
        foreach ($updates as $key => $value) { $sets[] = "$key = ?"; $params[] = $value; }
        $params[] = $existing['id'];
        try {
            $this->pdo->prepare("UPDATE users SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ?")->execute($params);
        } catch (PDOException $e) {
            echo Response::error('That username is already in use', 409);
            return;
        }

        $this->audit->logUpdate('PortalLogin', $existing['id'], ['username' => $existing['username']], array_diff_key($updates, ['password_hash' => 1, 'portal_password_plain' => 1]));
        echo Response::success(['has_account' => true], 'Portal login updated');
    }

    private function listEmails($customerId) {
        $stmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE customer_id = ? ORDER BY id");
        $stmt->execute([$customerId]);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function addEmail($customerId) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['email'])) { echo Response::error('Email is required', 400); return; }

        $stmt = $this->pdo->prepare("INSERT INTO customer_emails (customer_id, email, label, is_active) VALUES (?, ?, ?, ?)");
        $stmt->execute([$customerId, $data['email'], $data['label'] ?? null, !empty($data['is_active']) ? 1 : 1]);
        $emailId = $this->pdo->lastInsertId();

        $this->audit->logCreate('CustomerEmail', $emailId, ['customer_id' => $customerId, 'email' => $data['email']]);

        $getStmt = $this->pdo->prepare("SELECT * FROM customer_emails WHERE id = ?");
        $getStmt->execute([$emailId]);
        http_response_code(201);
        echo Response::success($getStmt->fetch(PDO::FETCH_ASSOC), 'Email added', 201);
    }

    private function toggleEmail($customerId) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['email_id'])) { echo Response::error('email_id is required', 400); return; }

        $isActive = !empty($data['is_active']) ? 1 : 0;
        $stmt = $this->pdo->prepare("UPDATE customer_emails SET is_active = ? WHERE id = ? AND customer_id = ?");
        $stmt->execute([$isActive, $data['email_id'], $customerId]);

        $this->audit->logUpdate('CustomerEmail', $data['email_id'], null, ['is_active' => $isActive]);
        echo Response::success(null, 'Email updated');
    }

    private function listCredits($customerId) {
        $stmt = $this->pdo->prepare("SELECT * FROM customer_credits WHERE customer_id = ? ORDER BY created_date DESC");
        $stmt->execute([$customerId]);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
?>
