<?php
// CRUD for accounting_rules, plus /accounting-rules/{id}/reapply which cascades an
// updated rule outcome (category/split%/explanation) to existing transactions that
// (a) match this rule's pattern and (b) are still classification_source='rule' --
// a manual correction is sticky and is never touched by a reapply, by design.

require_once __DIR__ . '/../accounting/AccountingClassifier.php';

class AccountingRulesController {
    private $pdo;
    private $audit;
    private $userId;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->userId = $payload['user_id'] ?? null;
        $this->audit = new AuditLogger($pdo, $this->userId);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'POST' && !$id) return $this->create();
        if (($method === 'PUT' || $method === 'PATCH') && $id && !$action) return $this->update($id);
        if ($method === 'POST' && $id && $action === 'reapply') return $this->reapply($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    public static function activeRulesOrdered($pdo) {
        return $pdo->query("SELECT * FROM accounting_rules WHERE active = 1 ORDER BY priority DESC, id ASC")->fetchAll();
    }

    private function list() {
        $stmt = $this->pdo->query("
            SELECT r.*, c.name as category_name
            FROM accounting_rules r
            LEFT JOIN accounting_categories c ON r.category_id = c.id
            ORDER BY r.priority DESC, r.id ASC
        ");
        echo Response::success($stmt->fetchAll());
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!isset($data['match_type'], $data['match_value'])) {
            echo Response::error('match_type and match_value are required', 400);
            return;
        }
        $stmt = $this->pdo->prepare("
            INSERT INTO accounting_rules (match_type, match_value, amount_sign, category_id, business_percent, explanation_template, transaction_type, priority, active, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['match_type'], $data['match_value'], $data['amount_sign'] ?? null,
            $data['category_id'] ?? null, $data['business_percent'] ?? null,
            $data['explanation_template'] ?? null, $data['transaction_type'] ?? null,
            $data['priority'] ?? 0, $data['active'] ?? 1,
            $this->userId,
        ]);
        $id = $this->pdo->lastInsertId();
        $this->audit->logCreate('AccountingRule', $id, $data);
        http_response_code(201);
        echo Response::success(['id' => $id], 'Rule created', 201);
    }

    private function update($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        $fields = ['match_type', 'match_value', 'amount_sign', 'category_id', 'business_percent', 'explanation_template', 'transaction_type', 'priority', 'active'];
        $sets = [];
        $params = [];
        foreach ($fields as $f) {
            if (array_key_exists($f, $data)) {
                $sets[] = "$f = ?";
                $params[] = $data[$f];
            }
        }
        if (!$sets) { echo Response::error('No fields to update', 400); return; }
        $params[] = $id;
        $this->pdo->prepare("UPDATE accounting_rules SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        $this->audit->logUpdate('AccountingRule', $id, null, $data);
        echo Response::success(null, 'Rule updated');
    }

    private function delete($id) {
        $this->pdo->prepare("DELETE FROM accounting_rules WHERE id = ?")->execute([$id]);
        $this->audit->logDelete('AccountingRule', $id, null);
        echo Response::success(null, 'Rule deleted');
    }

    // Cascades this rule's current outcome to every transaction that matches it and is
    // still classification_source='rule' (never touches 'manual' rows). Returns how
    // many transactions were updated.
    private function reapply($id) {
        $ruleStmt = $this->pdo->prepare("SELECT * FROM accounting_rules WHERE id = ?");
        $ruleStmt->execute([$id]);
        $rule = $ruleStmt->fetch();
        if (!$rule) { echo Response::error('Rule not found', 404); return; }

        $candidates = $this->pdo->query("
            SELECT * FROM accounting_transactions
            WHERE classification_source IN ('rule', 'unclassified') AND deleted_at IS NULL
        ")->fetchAll();

        $businessPercent = AccountingClassifier::resolveBusinessPercent($this->pdo, $rule['category_id'], $rule['business_percent']);
        $businessPersonal = AccountingClassifier::categoryBusinessPersonal($this->pdo, $rule['category_id']);

        $update = $this->pdo->prepare("
            UPDATE accounting_transactions
            SET burn_category_id = ?, business_percent = ?, business_personal = COALESCE(?, business_personal),
                explanation = COALESCE(explanation, ?), transaction_type = COALESCE(?, transaction_type), classification_source = 'rule'
            WHERE id = ?
        ");

        $updated = 0;
        foreach ($candidates as $t) {
            $match = AccountingClassifier::match($t, [$rule]);
            if (!$match) continue;
            $update->execute([$rule['category_id'], $businessPercent, $businessPersonal, $rule['explanation_template'], $rule['transaction_type'], $t['id']]);
            $updated++;
        }

        $this->audit->log('REAPPLY', 'AccountingRule', $id, null, ['transactions_updated' => $updated]);
        echo Response::success(['transactions_updated' => $updated], "Reapplied to $updated transaction(s)");
    }
}
