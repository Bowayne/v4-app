<?php
class DevicesController {
    protected $pdo;
    protected $db;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'devices');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    // Standing V4 UI convention: everything is Title Case EXCEPT item/brand/model/serial,
    // which are UPPERCASE -- device type follows the general Title Case rule, but brand/model/
    // serial_number are the exception and must be uppercased (bug found 2026-08-11: this used
    // to titleCase brand/model too, which silently reverted "ASUS F540MA" back to "Asus F540ma"
    // on every save). Applied here so every write (new device, edit) is consistently cased
    // regardless of how staff typed it in, matching the same rule already applied client-side.
    private function titleCase($s) {
        if (!$s) return $s;
        return ucwords(strtolower($s));
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) $this->list();
        elseif ($method === 'GET' && $id) $this->get($id);
        elseif ($method === 'POST' && !$id) $this->create();
        elseif ($method === 'PUT' && $id) $this->update($id);
        elseif ($method === 'DELETE' && $id) $this->delete($id);
        else { http_response_code(404); echo Response::error('Not found', 404); }
    }

    private function list() {
        $customerId = $_GET['customer_id'] ?? null;
        $search = $_GET['search'] ?? null;
        $page = $_GET['page'] ?? 1;
        $perPage = $_GET['per_page'] ?? 20;

        if ($customerId) {
            $stmt = $this->pdo->prepare("SELECT * FROM devices WHERE customer_id = ? AND deleted_at IS NULL ORDER BY created_at DESC");
            $stmt->execute([$customerId]);
            echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }

        if ($search) {
            $result = $this->db->search(['brand', 'model', 'serial_number'], $search, $page, $perPage);
        } else {
            $result = $this->db->getAll($page, $perPage);
        }

        echo Response::paginated($result['items'], $result['total'], $page, $perPage);
    }

    private function get($id) {
        $device = $this->db->getById($id);
        if (!$device) { http_response_code(404); echo Response::error('Device not found', 404); return; }
        echo Response::success($device);
    }

    // Placeholder text staff type in place of a real serial (device has none, or it's worn
    // off/unreadable) -- never usable as a matching key, or every device anyone ever entered
    // "N/A" for would collapse onto one shared device record. serial_number has a DB-level
    // UNIQUE constraint, so historically these all landed on whichever row happened to be
    // first (see 2026-08-18 audit: one such row ended up attached to 10 unrelated jobs across
    // two different customers).
    const JUNK_SERIALS = ['N/A', 'NA', 'UNKNOWN', 'NONE', 'NOT VISABLE', 'NOT VISIBLE', 'NOT AVAILABLE', '-', 'TBD'];

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!isset($data['customer_id'])) {
            echo Response::error('Customer ID is required', 400);
            return;
        }

        // A repeat visit for the same physical device (same serial) reuses its existing device
        // record instead of creating a new one, so its full repair history stays under one
        // device_id rather than fragmenting across jobs (found 2026-08-18: the same laptop's
        // serial showed up on two separate device rows because create() always inserted a new
        // one, never matched an existing serial first). Placeholder/junk serials are excluded --
        // matching on those would just recreate the old shared-junk-serial problem instead.
        $serial = isset($data['serial_number']) ? trim(strtoupper($data['serial_number'])) : '';
        if ($serial !== '' && !in_array($serial, self::JUNK_SERIALS, true)) {
            $existingStmt = $this->pdo->prepare("SELECT * FROM devices WHERE serial_number = ? AND deleted_at IS NULL LIMIT 1");
            $existingStmt->execute([$serial]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                echo Response::success($existing, 'Matched existing device by serial number');
                return;
            }
        }

        $deviceId = $this->db->create([
            'customer_id' => $data['customer_id'],
            'type' => $this->titleCase($data['type'] ?? null),
            'brand' => isset($data['brand']) ? strtoupper($data['brand']) : null,
            'model' => isset($data['model']) ? strtoupper($data['model']) : null,
            'serial_number' => $serial !== '' ? $serial : null,
            'color' => $data['color'] ?? null,
            'warranty_expiry_date' => $data['warranty_expiry_date'] ?? null,
            'as_is_value' => $data['as_is_value'] ?? null,
            'after_repair_value' => $data['after_repair_value'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        $device = $this->db->getById($deviceId);
        $this->audit->logCreate('Device', $deviceId, $device);

        http_response_code(201);
        echo Response::success($device, 'Device created', 201);
    }

    private function update($id) {
        $device = $this->db->getById($id);
        if (!$device) { http_response_code(404); echo Response::error('Device not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $updates = array_filter($data, function($v) { return $v !== null; });

        if (isset($updates['type'])) $updates['type'] = $this->titleCase($updates['type']);
        foreach (['brand', 'model', 'serial_number'] as $f) {
            if (isset($updates[$f])) $updates[$f] = strtoupper($updates[$f]);
        }

        $this->audit->logUpdate('Device', $id, $device, $updates);
        $this->db->update($id, $updates);

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Device updated');
    }

    private function delete($id) {
        $device = $this->db->getById($id);
        if (!$device) { http_response_code(404); echo Response::error('Device not found', 404); return; }
        $this->audit->logDelete('Device', $id, $device);
        $this->db->delete($id);
        echo Response::success(null, 'Device deleted');
    }
}
?>
