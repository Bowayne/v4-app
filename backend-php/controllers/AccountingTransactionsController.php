<?php
// Browse, manually classify, bulk-classify, and summarize accounting_transactions.
// Manual classification here is what makes classification_source='manual' sticky --
// AccountingRulesController::reapply() and AccountingClassifier::detectTransfers()
// never touch a 'manual' row.

require_once __DIR__ . '/../accounting/AccountingClassifier.php';

class AccountingTransactionsController {
    private $pdo;
    private $audit;
    private $userId;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->userId = $payload['user_id'] ?? null;
        $this->audit = new AuditLogger($pdo, $this->userId);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'GET' && $id === 'summary') return $this->summary();
        if ($method === 'POST' && $id === 'bulk-classify') return $this->bulkClassify();
        if ($method === 'POST' && $id === 'run-classifier') return $this->runClassifier();
        if ($method === 'GET' && !$id) return $this->list();
        if (($method === 'PATCH' || $method === 'PUT') && $id) return $this->update($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(500, (int)($_GET['per_page'] ?? 50));
        $offset = ($page - 1) * $perPage;

        $where = ['t.deleted_at IS NULL'];
        $params = [];

        if (!empty($_GET['bank_account_id'])) { $where[] = 't.bank_account_id = ?'; $params[] = $_GET['bank_account_id']; }
        if (!empty($_GET['category_id'])) { $where[] = 't.burn_category_id = ?'; $params[] = $_GET['category_id']; }
        if (!empty($_GET['business_personal'])) { $where[] = 't.business_personal = ?'; $params[] = $_GET['business_personal']; }
        if (!empty($_GET['date_from'])) { $where[] = 't.posting_date >= ?'; $params[] = $_GET['date_from']; }
        if (!empty($_GET['date_to'])) { $where[] = 't.posting_date <= ?'; $params[] = $_GET['date_to']; }
        if (($_GET['needs_review'] ?? '') === '1') { $where[] = "t.classification_source = 'unclassified'"; }
        $search = trim($_GET['q'] ?? '');
        if ($search !== '') { $where[] = 't.description LIKE ?'; $params[] = "%$search%"; }

        $whereSql = implode(' AND ', $where);

        $stmt = $this->pdo->prepare("
            SELECT t.*, c.name as category_name, ba.bank, ba.account_number, ba.nickname
            FROM accounting_transactions t
            LEFT JOIN accounting_categories c ON t.burn_category_id = c.id
            LEFT JOIN accounting_bank_accounts ba ON t.bank_account_id = ba.id
            WHERE $whereSql
            ORDER BY t.posting_date DESC, t.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) c FROM accounting_transactions t WHERE $whereSql");
        $countStmt->execute($params);
        $total = $countStmt->fetch()['c'];

        echo Response::paginated($rows, $total, $page, $perPage);
    }

    private function update($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];

        $businessPercent = array_key_exists('business_percent', $data)
            ? $data['business_percent']
            : AccountingClassifier::resolveBusinessPercent($this->pdo, $data['category_id'] ?? null, null);

        $this->pdo->prepare("
            UPDATE accounting_transactions
            SET burn_category_id = COALESCE(?, burn_category_id),
                business_percent = ?,
                explanation = COALESCE(?, explanation),
                business_personal = COALESCE(?, business_personal),
                classification_source = 'manual'
            WHERE id = ?
        ")->execute([
            $data['category_id'] ?? null,
            $businessPercent,
            $data['explanation'] ?? null,
            $data['business_personal'] ?? null,
            $id,
        ]);
        $this->audit->logUpdate('AccountingTransaction', $id, null, $data);

        $ruleCreated = null;
        $appliedToExisting = 0;
        // The frontend may send an explicit, already-cleaned match_pattern (stripping
        // per-transaction noise like card refs/dates) -- fall back to the raw description
        // only if it didn't, so this endpoint still works for direct API callers.
        if (!empty($data['create_rule']) && !empty($data['category_id'])) {
            $txnStmt = $this->pdo->prepare("SELECT description FROM accounting_transactions WHERE id = ?");
            $txnStmt->execute([$id]);
            $txn = $txnStmt->fetch();
            if ($txn) {
                $matchValue = !empty($data['rule_match_value']) ? $data['rule_match_value'] : $txn['description'];
                $ruleStmt = $this->pdo->prepare("
                    INSERT INTO accounting_rules (match_type, match_value, category_id, business_percent, explanation_template, created_by)
                    VALUES ('description_contains', ?, ?, ?, ?, ?)
                ");
                $ruleStmt->execute([$matchValue, $data['category_id'], $data['business_percent'] ?? null, $data['explanation'] ?? null, $this->userId]);
                $ruleCreated = $this->pdo->lastInsertId();

                // Apply immediately to already-imported transactions -- a rule that only
                // affects future imports isn't what "apply to all similar" means. Confirmed
                // as a real gap via user report: created a rule from one "WISK KLAS"
                // transaction, the other 4 existing ones stayed unclassified until the next
                // full classifier run. Never touches this same row again, and never touches
                // classification_source='manual' rows (a different manual correction is sticky).
                $rule = ['id' => $ruleCreated, 'match_type' => 'description_contains', 'match_value' => $matchValue,
                    'category_id' => $data['category_id'], 'business_percent' => $data['business_percent'] ?? null,
                    'explanation_template' => $data['explanation'] ?? null, 'transaction_type' => null];
                $candidates = $this->pdo->prepare("
                    SELECT * FROM accounting_transactions
                    WHERE classification_source IN ('rule', 'unclassified') AND id != ? AND deleted_at IS NULL
                ");
                $candidates->execute([$id]);
                $resolvedPct = AccountingClassifier::resolveBusinessPercent($this->pdo, $data['category_id'], $data['business_percent'] ?? null);
                $resolvedBP = AccountingClassifier::categoryBusinessPersonal($this->pdo, $data['category_id']);
                $applyStmt = $this->pdo->prepare("
                    UPDATE accounting_transactions
                    SET burn_category_id = ?, business_percent = ?, business_personal = COALESCE(?, business_personal),
                        explanation = COALESCE(explanation, ?), classification_source = 'rule'
                    WHERE id = ?
                ");
                foreach ($candidates->fetchAll() as $t) {
                    if (!AccountingClassifier::match($t, [$rule])) continue;
                    $applyStmt->execute([$data['category_id'], $resolvedPct, $resolvedBP, $data['explanation'] ?? null, $t['id']]);
                    $appliedToExisting++;
                }
            }
        }

        echo Response::success(['rule_created_id' => $ruleCreated, 'applied_to_existing' => $appliedToExisting], 'Transaction classified');
    }

    private function bulkClassify() {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        $ids = $data['ids'] ?? [];
        if (!$ids) { echo Response::error('ids array is required', 400); return; }

        $businessPercent = array_key_exists('business_percent', $data)
            ? $data['business_percent']
            : AccountingClassifier::resolveBusinessPercent($this->pdo, $data['category_id'] ?? null, null);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge(
            [$data['category_id'] ?? null, $businessPercent, $data['explanation'] ?? null, $data['business_personal'] ?? null],
            $ids
        );
        $this->pdo->prepare("
            UPDATE accounting_transactions
            SET burn_category_id = COALESCE(?, burn_category_id), business_percent = ?,
                explanation = COALESCE(?, explanation), business_personal = COALESCE(?, business_personal),
                classification_source = 'manual'
            WHERE id IN ($placeholders)
        ")->execute($params);

        $this->audit->log('BULK_CLASSIFY', 'AccountingTransaction', null, null, ['ids' => $ids, 'data' => $data]);
        echo Response::success(['updated' => count($ids)], 'Bulk classification applied');
    }

    // Runs active rules against every still-unclassified transaction, then Tier-1
    // transfer detection. Safe to call repeatedly -- only ever touches rows that are
    // still 'unclassified' or (for transfers) not yet linked.
    private function runClassifier() {
        $rules = AccountingRulesController::activeRulesOrdered($this->pdo);
        $unclassified = $this->pdo->query("
            SELECT * FROM accounting_transactions WHERE classification_source = 'unclassified' AND deleted_at IS NULL
        ")->fetchAll();

        $update = $this->pdo->prepare("
            UPDATE accounting_transactions
            SET burn_category_id = ?, business_percent = ?, business_personal = COALESCE(?, business_personal),
                explanation = ?, transaction_type = COALESCE(?, transaction_type), classification_source = 'rule'
            WHERE id = ?
        ");

        $classified = 0;
        foreach ($unclassified as $t) {
            $match = AccountingClassifier::match($t, $rules);
            if (!$match) continue;
            $pct = AccountingClassifier::resolveBusinessPercent($this->pdo, $match['category_id'], $match['business_percent']);
            $businessPersonal = AccountingClassifier::categoryBusinessPersonal($this->pdo, $match['category_id']);
            $update->execute([$match['category_id'], $pct, $businessPersonal, $match['explanation'], $match['transaction_type'], $t['id']]);
            $classified++;
        }

        $transfersLinked = AccountingClassifier::detectTransfers($this->pdo);

        $this->audit->log('RUN_CLASSIFIER', 'AccountingTransaction', null, null, ['classified' => $classified, 'transfers_linked' => $transfersLinked]);
        echo Response::success(['classified_by_rule' => $classified, 'transfers_linked' => $transfersLinked]);
    }

    private function summary() {
        // Both accounting_transactions AND accounting_categories have a business_personal
        // column, so every reference below is table-qualified via the t./c. aliases --
        // an earlier unqualified version 500'd with an ambiguous-column error the moment
        // the by-category query joined both tables.
        $where = ['t.deleted_at IS NULL'];
        $params = [];
        if (!empty($_GET['date_from'])) { $where[] = 't.posting_date >= ?'; $params[] = $_GET['date_from']; }
        if (!empty($_GET['date_to'])) { $where[] = 't.posting_date <= ?'; $params[] = $_GET['date_to']; }
        $whereSql = implode(' AND ', $where);

        // amount actually attributable to the business side of each row, honoring the split
        $businessAmountExpr = "t.amount * COALESCE(t.business_percent,
            CASE t.business_personal WHEN 'business' THEN 100 WHEN 'personal' THEN 0 ELSE NULL END
        ) / 100";

        // Loan movements (capital in particular) are not real income or expense any more than
        // an internal transfer is -- a live test caught this the hard way: a "Loan Received"
        // transaction was landing in BOTH business_income AND loan_movement_net (double-counted)
        // because only transfers were excluded here, not loans. Excluded the same way now.
        $isCapitalMovement = "t.burn_category_id IN (SELECT id FROM accounting_categories WHERE tax_category = 'capital_loan_movement')";
        $excludedFromPnl = "(t.transaction_type = 'INTERNAL_TRANSFER' OR t.business_personal = 'transfer' OR $isCapitalMovement)";

        $stmt = $this->pdo->prepare("
            SELECT
                SUM(CASE WHEN $excludedFromPnl THEN 0
                         WHEN t.amount > 0 THEN ($businessAmountExpr) ELSE 0 END) as business_income,
                SUM(CASE WHEN $excludedFromPnl THEN 0
                         WHEN t.amount < 0 THEN -($businessAmountExpr) ELSE 0 END) as business_expense,
                SUM(CASE WHEN $excludedFromPnl THEN 0
                         WHEN t.amount > 0 THEN t.amount - ($businessAmountExpr) ELSE 0 END) as personal_income,
                SUM(CASE WHEN $excludedFromPnl THEN 0
                         WHEN t.amount < 0 THEN -(t.amount - ($businessAmountExpr)) ELSE 0 END) as personal_expense,
                SUM(CASE WHEN $isCapitalMovement THEN t.amount ELSE 0 END) as loan_movement_net,
                SUM(CASE WHEN t.classification_source = 'unclassified' THEN 1 ELSE 0 END) as unclassified_count,
                COUNT(*) as total_count
            FROM accounting_transactions t
            WHERE $whereSql
        ");
        $stmt->execute($params);
        $totals = $stmt->fetch();

        $byCategoryStmt = $this->pdo->prepare("
            SELECT c.id as category_id, c.name as category_name, c.business_personal, c.tax_category,
                   SUM($businessAmountExpr) as business_amount,
                   SUM(t.amount - ($businessAmountExpr)) as personal_amount,
                   COUNT(*) as txn_count
            FROM accounting_transactions t
            JOIN accounting_categories c ON t.burn_category_id = c.id
            WHERE $whereSql
            GROUP BY c.id, c.name, c.business_personal, c.tax_category
            ORDER BY c.name
        ");
        $byCategoryStmt->execute($params);

        echo Response::success([
            'totals' => $totals,
            'by_category' => $byCategoryStmt->fetchAll(),
        ]);
    }
}
