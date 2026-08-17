<?php
// Manages the is_business flag per tracked bank account -- the single source of truth
// the transfer/loan-direction classifier uses to know which side of a cross-bank pair
// is "the business" (see AccountingClassifier::detectTransfers()). Deliberately NOT
// inferred from bank name or account number, so this keeps working correctly if more
// Capitec savings accounts or additional FNB accounts (personal or business) get added
// later -- only accounts explicitly flagged here count as business.

class AccountingBankAccountsController {
    private $pdo;
    private $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) return $this->list();
        if (($method === 'PATCH' || $method === 'PUT') && $id) return $this->update($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $stmt = $this->pdo->query("SELECT * FROM accounting_bank_accounts ORDER BY bank, account_number");
        echo Response::success($stmt->fetchAll());
    }

    private function update($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        $sets = [];
        $params = [];
        if (array_key_exists('is_business', $data)) { $sets[] = 'is_business = ?'; $params[] = $data['is_business'] ? 1 : 0; }
        if (array_key_exists('nickname', $data)) { $sets[] = 'nickname = ?'; $params[] = $data['nickname']; }
        if (!$sets) { echo Response::error('No fields to update', 400); return; }
        $params[] = $id;
        $this->pdo->prepare("UPDATE accounting_bank_accounts SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        $this->audit->logUpdate('AccountingBankAccount', $id, null, $data);
        echo Response::success(null, 'Bank account updated');
    }
}
