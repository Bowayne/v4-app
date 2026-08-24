<?php
class ReportsController {
    protected $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function handle($action, $method) {
        if ($method === 'GET' && $action === 'dashboard') $this->dashboard();
        elseif ($method === 'GET' && $action === 'revenue') $this->revenue();
        elseif ($method === 'GET' && $action === 'jobs') $this->jobs();
        elseif ($method === 'GET' && $action === 'turnaround') $this->turnaround();
        elseif ($method === 'GET' && $action === 'unread-messages') $this->unreadMessages();
        elseif ($method === 'GET' && $action === 'recently-deleted') $this->recentlyDeleted();
        else { http_response_code(404); echo Response::error('Not found', 404); }
    }

    // Settings > Recently Deleted review panel (admin.review_deleted_records, gated at the
    // index.php route level). Restore happens via POST /jobs/{id}/restore or
    // /checklists/{id}/restore -- this endpoint is read-only.
    private function recentlyDeleted() {
        $resource = $_GET['resource'] ?? 'all';
        $rows = [];

        if ($resource === 'jobs' || $resource === 'all') {
            $stmt = $this->pdo->query("
                SELECT j.id, j.job_number as label, j.deleted_at, c.name as customer_name,
                       db.full_name as deleted_by_name, 'job' as type
                FROM jobs j
                LEFT JOIN customers c ON j.customer_id = c.id
                LEFT JOIN users db ON j.deleted_by = db.id
                WHERE j.deleted_at IS NOT NULL
                ORDER BY j.deleted_at DESC LIMIT 100
            ");
            $rows = array_merge($rows, $stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($resource === 'checklists' || $resource === 'all') {
            $stmt = $this->pdo->query("
                SELECT cl.id, cl.checklist_number as label, cl.deleted_at, c.name as customer_name,
                       db.full_name as deleted_by_name, 'checklist' as type
                FROM checklists cl
                LEFT JOIN customers c ON cl.customer_id = c.id
                LEFT JOIN users db ON cl.deleted_by = db.id
                WHERE cl.deleted_at IS NOT NULL
                ORDER BY cl.deleted_at DESC LIMIT 100
            ");
            $rows = array_merge($rows, $stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        usort($rows, function($a, $b) { return strcmp($b['deleted_at'], $a['deleted_at']); });
        echo Response::success($rows);
    }

    // Nav badge: total unread customer-sent messages across every job, for any staff role.
    // Used both for a lightweight unread badge and for the staff login popup (mirrors the
    // client portal's NewMessagesPopup, sourced from jobs.unread_messages) -- 'jobs' here is
    // per-job so the popup can list and deep-link into each one individually.
    private function unreadMessages() {
        $countStmt = $this->pdo->query("
            SELECT COUNT(*) as c FROM job_messages jm
            JOIN jobs j ON jm.job_id = j.id
            WHERE jm.sender_type = 'customer' AND jm.read_by_staff = 0 AND jm.deleted_at IS NULL AND j.deleted_at IS NULL
        ");
        $count = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['c'];

        $jobsStmt = $this->pdo->query("
            SELECT j.id, j.job_number, c.name as customer_name,
                   d.brand as device_brand, d.model as device_model,
                   COUNT(jm.id) as unread_messages,
                   MIN(jm.id) as first_unread_message_id
            FROM job_messages jm
            JOIN jobs j ON jm.job_id = j.id
            LEFT JOIN customers c ON j.customer_id = c.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE jm.sender_type = 'customer' AND jm.read_by_staff = 0 AND jm.deleted_at IS NULL AND j.deleted_at IS NULL
            GROUP BY j.id, j.job_number, c.name, d.brand, d.model
            ORDER BY MIN(jm.created_at) ASC
        ");
        $jobs = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);

        echo Response::success(['count' => $count, 'jobs' => $jobs]);
    }

    // Admin-only internal metric ("me (bow) only can see the average...") -- technicians and
    // client-portal accounts must not see this, so it re-checks role itself rather than relying
    // on the generic requireAuth() already run by index.php before routing here.
    private function turnaround() {
        $payload = getCurrentUser();
        if (($payload['role'] ?? null) !== 'administrator') {
            http_response_code(403);
            echo Response::error('Admin only', 403);
            return;
        }
        require_once __DIR__ . '/../utils/Turnaround.php';
        $averages = Turnaround::averages($this->pdo, $_GET['from'] ?? null, $_GET['to'] ?? null);
        echo Response::success($averages, 'Turnaround averages');
    }

    private function dashboard() {
        // Excludes the demo/mock "Test Customer" account (customers.is_test) from every figure
        // here, same as the Jobs/Quotes/Invoices/Checklists list endpoints.
        $stmt = $this->pdo->query('SELECT COUNT(*) as total FROM customers WHERE deleted_at IS NULL AND (is_test IS NULL OR is_test = 0)');
        $totalCustomers = $stmt->fetch()['total'];

        $stmt = $this->pdo->query('
            SELECT COUNT(*) as total FROM jobs j
            LEFT JOIN customers c ON j.customer_id = c.id
            WHERE j.deleted_at IS NULL AND (c.is_test IS NULL OR c.is_test = 0)
        ');
        $totalJobs = $stmt->fetch()['total'];

        $stmt = $this->pdo->query('
            SELECT COUNT(*) as total FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            WHERE i.status = \'paid\' AND i.deleted_at IS NULL AND (c.is_test IS NULL OR c.is_test = 0)
        ');
        $paidInvoices = $stmt->fetch()['total'];

        $stmt = $this->pdo->query('
            SELECT SUM(i.total_amount) as total FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            WHERE i.status = \'paid\' AND i.deleted_at IS NULL AND (c.is_test IS NULL OR c.is_test = 0)
        ');
        $revenue = $stmt->fetch()['total'] ?? 0;

        echo Response::success([
            'total_customers' => $totalCustomers,
            'total_jobs' => $totalJobs,
            'paid_invoices' => $paidInvoices,
            'total_revenue' => $revenue
        ], 'Dashboard data');
    }

    private function revenue() {
        $month = $_GET['month'] ?? date('m');
        $year = $_GET['year'] ?? date('Y');

        $stmt = $this->pdo->prepare('
            SELECT
                SUM(i.total_amount) as revenue,
                COUNT(*) as invoice_count
            FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            WHERE MONTH(i.invoice_date) = ?
            AND YEAR(i.invoice_date) = ?
            AND i.status = \'paid\'
            AND i.deleted_at IS NULL
            AND (c.is_test IS NULL OR c.is_test = 0)
        ');
        $stmt->execute([$month, $year]);
        $result = $stmt->fetch();

        echo Response::success($result, 'Revenue report');
    }

    private function jobs() {
        $stmt = $this->pdo->query('
            SELECT j.status, COUNT(*) as count
            FROM jobs j
            LEFT JOIN customers c ON j.customer_id = c.id
            WHERE j.deleted_at IS NULL AND (c.is_test IS NULL OR c.is_test = 0)
            GROUP BY j.status
        ');
        $results = $stmt->fetchAll();

        echo Response::success($results, 'Job status report');
    }
}
?>
