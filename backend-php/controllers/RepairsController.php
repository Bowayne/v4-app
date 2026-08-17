<?php
require_once __DIR__ . '/QuotesController.php';

class RepairsController {
    protected $pdo;
    protected $db;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'repairs');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        // GET /repairs?job_id=5  -- list repairs for a job
        if ($method === 'GET' && !$id) $this->list();
        elseif ($method === 'GET' && $id) $this->get($id);
        elseif ($method === 'POST' && !$id) $this->create();
        elseif ($method === 'PUT' && $id) $this->update($id);
        elseif ($method === 'DELETE' && $id) $this->delete($id);
        else { http_response_code(404); echo Response::error('Not found', 404); }
    }

    private function list() {
        $jobId = $_GET['job_id'] ?? null;
        $serial = $_GET['device_serial'] ?? null;

        // Repairs from OTHER jobs against the same physical device (matched by serial number,
        // since intake now creates a fresh device row per visit rather than reusing one) --
        // lets staff see what was already identified/fixed on a prior visit before adding a
        // new repair. Excludes the current job so it doesn't just echo back what's already here.
        if ($serial) {
            $excludeJobId = $_GET['exclude_job_id'] ?? null;
            $sql = "SELECT r.*, j.job_number, j.intake_date
                    FROM repairs r
                    JOIN jobs j ON r.job_id = j.id
                    JOIN devices d ON j.device_id = d.id
                    WHERE d.serial_number = ? AND r.deleted_at IS NULL AND j.deleted_at IS NULL";
            $params = [$serial];
            if ($excludeJobId) {
                $sql .= " AND r.job_id != ?";
                $params[] = $excludeJobId;
            }
            $sql .= " ORDER BY j.intake_date DESC, r.created_at DESC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }

        if ($jobId) {
            $stmt = $this->pdo->prepare("SELECT * FROM repairs WHERE job_id = ? AND deleted_at IS NULL ORDER BY created_at DESC");
            $stmt->execute([$jobId]);
            echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }
        $page = $_GET['page'] ?? 1;
        $result = $this->db->getAll($page, 20);
        echo Response::paginated($result['items'], $result['total'], $page, 20);
    }

    private function get($id) {
        $repair = $this->db->getById($id);
        if (!$repair) { http_response_code(404); echo Response::error('Repair not found', 404); return; }
        echo Response::success($repair);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!isset($data['job_id']) || !isset($data['fault_description'])) {
            echo Response::error('Job ID and fault description required', 400);
            return;
        }

        $repairId = $this->db->create([
            'job_id' => $data['job_id'],
            'fault_description' => $data['fault_description'],
            'fault_category' => $data['fault_category'] ?? null,
            'fault_severity' => $data['fault_severity'] ?? null,
            'repair_status' => $data['repair_status'] ?? 'identified',
            // Which option bundle this repair belongs to -- 1 is the implicit/default bundle;
            // see QuotesController::syncFromRepairs() for how 2+ distinct values turn a job's
            // repairs into a genuine multi-choice quote.
            'option_number' => (int)($data['option_number'] ?? 1),
            'estimated_cost' => $data['estimated_cost'] ?? 0,
            'estimated_hours' => $data['estimated_hours'] ?? null,
            'actual_cost' => $data['actual_cost'] ?? null,
            'parts_used' => isset($data['parts_used']) ? json_encode($data['parts_used']) : null,
            'is_warrantied' => !empty($data['is_warrantied']) ? 1 : 0,
        ]);

        $repair = $this->db->getById($repairId);
        $this->audit->logCreate('Repair', $repairId, $repair);
        (new QuotesController($this->pdo))->syncFromRepairs($data['job_id']);

        http_response_code(201);
        echo Response::success($repair, 'Repair added', 201);
    }

    private function update($id) {
        $repair = $this->db->getById($id);
        if (!$repair) { http_response_code(404); echo Response::error('Repair not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        if (isset($data['parts_used'])) $data['parts_used'] = json_encode($data['parts_used']);
        $updates = array_filter($data, function($v) { return $v !== null; });

        $this->audit->logUpdate('Repair', $id, $repair, $updates);
        $this->db->update($id, $updates);

        $updated = $this->db->getById($id);
        (new QuotesController($this->pdo))->syncFromRepairs($updated['job_id']);
        echo Response::success($updated, 'Repair updated');
    }

    private function delete($id) {
        $repair = $this->db->getById($id);
        if (!$repair) { http_response_code(404); echo Response::error('Repair not found', 404); return; }
        $this->audit->logDelete('Repair', $id, $repair);
        $this->db->delete($id);
        (new QuotesController($this->pdo))->syncFromRepairs($repair['job_id']);
        echo Response::success(null, 'Repair deleted');
    }
}
?>
