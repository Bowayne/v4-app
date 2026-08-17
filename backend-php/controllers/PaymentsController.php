<?php
class PaymentsController {
    protected $pdo;
    protected $db;
    protected $audit;

    const ROUNDING_TOLERANCE = 0.50;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'payments');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $invoiceId = $_GET['invoice_id'] ?? null;
        $page = $_GET['page'] ?? 1;
        $perPage = (int)($_GET['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;

        if ($invoiceId) {
            $stmt = $this->pdo->prepare("SELECT * FROM payments WHERE invoice_id = ? ORDER BY payment_date DESC");
            $stmt->execute([$invoiceId]);
            echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }

        $where = "1=1";
        $params = [];
        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            // Native prepares (PDO::ATTR_EMULATE_PREPARES=false) don't allow reusing a named
            // placeholder more than once, so each LIKE gets its own, all bound to the same value.
            $term = "%$search%";
            $where .= " AND (i.invoice_number LIKE :qin OR c.name LIKE :qcn OR p.reference LIKE :qpr OR j.job_number LIKE :qjn OR j.stock_code LIKE :qsc OR d.brand LIKE :qdb OR d.model LIKE :qdm OR d.serial_number LIKE :qds)";
            $params[':qin'] = $term; $params[':qcn'] = $term; $params[':qpr'] = $term; $params[':qjn'] = $term;
            $params[':qsc'] = $term; $params[':qdb'] = $term; $params[':qdm'] = $term; $params[':qds'] = $term;
        }

        $stmt = $this->pdo->prepare("
            SELECT p.*, i.invoice_number, c.name as customer_name,
                   j.job_number, j.stock_code, d.brand as device_brand, d.model as device_model, d.serial_number as device_serial_number
            FROM payments p
            LEFT JOIN invoices i ON p.invoice_id = i.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN jobs j ON i.job_id = j.id
            LEFT JOIN devices d ON j.device_id = d.id
            WHERE $where
            ORDER BY p.payment_date DESC, p.id DESC
            LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindParam(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) as c FROM payments p LEFT JOIN invoices i ON p.invoice_id = i.id LEFT JOIN customers c ON i.customer_id = c.id LEFT JOIN jobs j ON i.job_id = j.id LEFT JOIN devices d ON j.device_id = d.id WHERE $where");
        $countStmt->execute($params);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['c'];
        echo Response::paginated($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $page, $perPage);
    }

    private function get($id) {
        $payment = $this->db->getById($id);
        if (!$payment) { http_response_code(404); echo Response::error('Payment not found', 404); return; }
        echo Response::success($payment);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!isset($data['invoice_id']) || !isset($data['amount'])) {
            echo Response::error('Invoice ID and amount required', 400);
            return;
        }

        $invoiceStmt = $this->pdo->prepare("SELECT * FROM invoices WHERE id = ? AND deleted_at IS NULL");
        $invoiceStmt->execute([$data['invoice_id']]);
        $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) { echo Response::error('Invoice not found', 404); return; }
        if ($invoice['status'] === 'void') { echo Response::error('Cannot record a payment against a voided invoice', 409); return; }

        $amount = (float)$data['amount'];
        if ($amount <= 0) { echo Response::error('Payment amount must be greater than zero', 400); return; }

        $totalAmount = (float)$invoice['total_amount'];
        $currentPaid = (float)$invoice['amount_paid'];
        $remaining = $totalAmount - $currentPaid;

        $paymentId = $this->db->create([
            'invoice_id' => $data['invoice_id'],
            'amount' => $amount,
            'payment_method' => $data['payment_method'] ?? null,
            'payment_date' => $data['payment_date'] ?? date('Y-m-d'),
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null
        ]);
        $payment = $this->db->getById($paymentId);
        $this->audit->logCreate('Payment', $paymentId, $payment);

        $creditIssued = null;

        if ($amount > $remaining + self::ROUNDING_TOLERANCE) {
            // Overpayment: apply exactly the remaining balance to the invoice,
            // bank the rest as a customer credit rather than leaving it dangling.
            $overage = round($amount - $remaining, 2);
            $newPaid = $totalAmount;
            $newRemaining = 0;
            $newStatus = 'paid';

            $creditStmt = $this->pdo->prepare("
                INSERT INTO customer_credits (customer_id, amount, source, source_reference, created_date, notes)
                VALUES (?, ?, 'overpayment', ?, CURDATE(), ?)
            ");
            $creditStmt->execute([
                $invoice['customer_id'],
                $overage,
                $invoice['invoice_number'],
                "Overpayment on invoice {$invoice['invoice_number']}"
            ]);
            $creditId = $this->pdo->lastInsertId();
            $this->audit->logCreate('CustomerCredit', $creditId, ['customer_id' => $invoice['customer_id'], 'amount' => $overage]);

            $balStmt = $this->pdo->prepare("UPDATE customers SET credit_balance = credit_balance + ? WHERE id = ?");
            $balStmt->execute([$overage, $invoice['customer_id']]);

            $creditIssued = $overage;
        } else {
            $newPaid = $currentPaid + $amount;
            // Within rounding tolerance of full payment counts as paid
            if ($newPaid >= $totalAmount - self::ROUNDING_TOLERANCE) {
                $newPaid = $totalAmount;
                $newRemaining = 0;
                $newStatus = 'paid';
            } else {
                $newRemaining = $totalAmount - $newPaid;
                $newStatus = 'partial';
            }
        }

        $this->pdo->prepare("UPDATE invoices SET amount_paid = ?, amount_remaining = ?, status = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$newPaid, $newRemaining, $newStatus, $invoice['id']]);
        $this->audit->logStatusChange('Invoice', $invoice['id'], $invoice['status'], $newStatus, 'Payment recorded');

        $statsStmt = $this->pdo->prepare("UPDATE customers SET total_spent = total_spent + ?, last_job_date = last_job_date WHERE id = ?");
        $statsStmt->execute([$amount, $invoice['customer_id']]);

        http_response_code(201);
        echo Response::success([
            'payment' => $payment,
            'invoice_status' => $newStatus,
            'amount_remaining' => $newRemaining,
            'credit_issued' => $creditIssued,
        ], 'Payment recorded', 201);
    }
}
?>
