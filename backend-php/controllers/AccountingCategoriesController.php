<?php
// CRUD for the accounting category tree (parent/child, default business/personal split,
// tax treatment). No deleted_at column on this table -- delete is blocked if any
// transaction or rule still references the category, rather than silently orphaning them.

class AccountingCategoriesController {
    private $pdo;
    private $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'POST' && !$id) return $this->create();
        if (($method === 'PUT' || $method === 'PATCH') && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $stmt = $this->pdo->query("SELECT * FROM accounting_categories ORDER BY parent_id IS NULL DESC, parent_id, name");
        echo Response::success($stmt->fetchAll());
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        if (!isset($data['name'])) { echo Response::error('name is required', 400); return; }

        $stmt = $this->pdo->prepare("
            INSERT INTO accounting_categories (parent_id, name, business_personal, default_business_percent, tax_category, vat_treatment)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['parent_id'] ?? null,
            $data['name'],
            $data['business_personal'] ?? 'unknown',
            $data['default_business_percent'] ?? null,
            $data['tax_category'] ?? null,
            $data['vat_treatment'] ?? null,
        ]);
        $id = $this->pdo->lastInsertId();
        $this->audit->logCreate('AccountingCategory', $id, $data);
        http_response_code(201);
        echo Response::success(['id' => $id], 'Category created', 201);
    }

    private function update($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        $fields = ['name', 'business_personal', 'default_business_percent', 'tax_category', 'vat_treatment', 'parent_id'];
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
        $this->pdo->prepare("UPDATE accounting_categories SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        $this->audit->logUpdate('AccountingCategory', $id, null, $data);
        echo Response::success(null, 'Category updated');
    }

    private function delete($id) {
        $inUse = $this->pdo->prepare("SELECT COUNT(*) c FROM accounting_transactions WHERE burn_category_id = ? AND deleted_at IS NULL");
        $inUse->execute([$id]);
        if ($inUse->fetch()['c'] > 0) {
            echo Response::error('Cannot delete a category that transactions are still assigned to', 409);
            return;
        }
        $ruleUse = $this->pdo->prepare("SELECT COUNT(*) c FROM accounting_rules WHERE category_id = ?");
        $ruleUse->execute([$id]);
        if ($ruleUse->fetch()['c'] > 0) {
            echo Response::error('Cannot delete a category that a rule still targets', 409);
            return;
        }
        $this->pdo->prepare("DELETE FROM accounting_categories WHERE id = ?")->execute([$id]);
        $this->audit->logDelete('AccountingCategory', $id, null);
        echo Response::success(null, 'Category deleted');
    }
}
