<?php
// Monthly recurring invoice templates -- cron_recurring_invoices.php reads the 'active' ones
// with next_run_date <= today, creates a real invoice from each, and advances next_run_date.
// This controller is just CRUD over the template; it never creates invoices itself.
class RecurringInvoicesController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $currentUser;

    const STATUS_OPTIONS = ['active', 'paused'];

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'recurring_invoices');
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        requireTabAccess($this->currentUser, 'recurring_invoices');

        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function joinedSelect() {
        return "SELECT ri.*, c.name as customer_name, c.phone as customer_phone
                 FROM recurring_invoices ri
                 LEFT JOIN customers c ON ri.customer_id = c.id";
    }

    private function list() {
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;

        $where = "ri.deleted_at IS NULL";
        $params = [];
        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            $term = "%$search%";
            $where .= " AND (ri.description LIKE :qd OR c.name LIKE :qc)";
            $params[':qd'] = $term; $params[':qc'] = $term;
        }

        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE $where ORDER BY ri.next_run_date ASC, ri.id DESC LIMIT $perPage OFFSET $offset");
        $stmt->execute($params);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as c FROM recurring_invoices ri LEFT JOIN customers c ON ri.customer_id = c.id WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];

        echo Response::paginated($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $page, $perPage);
    }

    private function get($id) {
        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE ri.id = ? AND ri.deleted_at IS NULL");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); echo Response::error('Recurring invoice not found', 404); return; }
        echo Response::success($row);
    }

    // A day-of-month beyond what a given month actually has (e.g. 31 in February) clamps to
    // that month's last day, rather than overflowing into the next month.
    public static function clampedDate($year, $month, $day) {
        $daysInMonth = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
        $day = min((int)$day, $daysInMonth);
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    // Next occurrence of day_of_month on/after $fromDate (defaults to today) -- e.g. if today
    // is the 20th and day_of_month is 15, that's already passed this month, so it rolls to
    // next month's 15th rather than back-dating to one that already happened.
    public static function computeNextRunDate($dayOfMonth, $fromDate = null) {
        $from = $fromDate ? new DateTime($fromDate) : new DateTime('today');
        $year = (int)$from->format('Y');
        $month = (int)$from->format('n');
        $candidate = self::clampedDate($year, $month, $dayOfMonth);
        if ($candidate < $from->format('Y-m-d')) {
            $month++;
            if ($month > 12) { $month = 1; $year++; }
            $candidate = self::clampedDate($year, $month, $dayOfMonth);
        }
        return $candidate;
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data['customer_id'])) { echo Response::error('Customer is required', 400); return; }
        if (empty($data['description'])) { echo Response::error('Description is required', 400); return; }
        if (!isset($data['amount']) || (float)$data['amount'] <= 0) { echo Response::error('Amount must be greater than zero', 400); return; }
        $dayOfMonth = (int)($data['day_of_month'] ?? 0);
        if ($dayOfMonth < 1 || $dayOfMonth > 31) { echo Response::error('Day of month must be between 1 and 31', 400); return; }

        $custStmt = $this->pdo->prepare("SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL");
        $custStmt->execute([$data['customer_id']]);
        if (!$custStmt->fetch()) { echo Response::error('Customer not found', 404); return; }

        $recurringId = $this->db->create([
            'customer_id' => $data['customer_id'],
            'description' => $data['description'],
            'amount' => (float)$data['amount'],
            'day_of_month' => $dayOfMonth,
            'auto_email' => !empty($data['auto_email']) ? 1 : 0,
            'status' => 'active',
            'next_run_date' => $data['next_run_date'] ?? self::computeNextRunDate($dayOfMonth),
            'created_by' => $this->currentUser['user_id'] ?? null,
        ]);

        $recurring = $this->db->getById($recurringId);
        $this->audit->logCreate('RecurringInvoice', $recurringId, $recurring);

        http_response_code(201);
        echo Response::success($recurring, 'Recurring invoice created', 201);
    }

    private function update($id) {
        $existing = $this->db->getById($id);
        if (!$existing) { http_response_code(404); echo Response::error('Recurring invoice not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $updates = [];
        foreach (['description', 'amount', 'day_of_month', 'auto_email', 'status', 'next_run_date'] as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }
        if (isset($updates['status']) && !in_array($updates['status'], self::STATUS_OPTIONS)) {
            echo Response::error('Invalid status', 400); return;
        }
        // Changing the billing day re-anchors the schedule from today, unless the caller
        // explicitly also supplied a next_run_date to use instead.
        if (isset($updates['day_of_month']) && !isset($updates['next_run_date'])) {
            $updates['next_run_date'] = self::computeNextRunDate($updates['day_of_month']);
        }

        $this->audit->logUpdate('RecurringInvoice', $id, $existing, $updates);
        $this->db->update($id, $updates);

        echo Response::success($this->db->getById($id), 'Recurring invoice updated');
    }

    private function delete($id) {
        $existing = $this->db->getById($id);
        if (!$existing) { http_response_code(404); echo Response::error('Recurring invoice not found', 404); return; }
        $this->audit->logDelete('RecurringInvoice', $id, $existing);
        $this->db->delete($id);
        echo Response::success(null, 'Recurring invoice deleted');
    }
}
?>
