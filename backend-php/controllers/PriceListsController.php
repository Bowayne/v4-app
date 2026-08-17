<?php
// Interactive repair price estimator -- admin-editable decision tree. A price_lists row is a
// named tree (e.g. "Default", "Pawn Shop / Cash Crusaders"); price_tree_nodes is a single
// self-referencing table for the whole tree (device/category -> fault -> follow-up questions
// -> outcome), read by PortalController for the read-only client-portal wizard.
class PriceListsController {
    protected $pdo;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    // Routes under /price-lists
    public function handleLists($id, $action, $method) {
        if ($method === 'GET' && !$id) return $this->listPriceLists();
        if ($method === 'POST' && !$id) return $this->createPriceList();
        if ($method === 'GET' && $id && $action === 'tree') return $this->getTree($id);
        if ($method === 'PUT' && $id && !$action) return $this->renamePriceList($id);
        if ($method === 'POST' && $id && $action === 'clone') return $this->cloneFrom($id);
        if ($method === 'GET' && $id && $action === 'customers') return $this->getCustomers($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    // Routes under /price-tree-nodes
    public function handleNodes($id, $method) {
        if ($method === 'POST' && !$id) return $this->createNode();
        if ($method === 'PUT' && $id) return $this->updateNode($id);
        if ($method === 'DELETE' && $id) return $this->deleteNode($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function listPriceLists() {
        $stmt = $this->pdo->query("SELECT id, name, is_default FROM price_lists WHERE deleted_at IS NULL ORDER BY is_default DESC, name");
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function createPriceList() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['name'] ?? ''))) {
            echo Response::error('Name is required', 400);
            return;
        }

        $stmt = $this->pdo->prepare("INSERT INTO price_lists (name, is_default) VALUES (?, ?)");
        $stmt->execute([trim($data['name']), !empty($data['is_default']) ? 1 : 0]);
        $id = $this->pdo->lastInsertId();
        $this->audit->logCreate('PriceList', $id, $data);

        $row = $this->pdo->prepare("SELECT id, name, is_default FROM price_lists WHERE id = ?");
        $row->execute([$id]);
        http_response_code(201);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Created', 201);
    }

    private function renamePriceList($id) {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty(trim($data['name'] ?? ''))) {
            echo Response::error('Name is required', 400);
            return;
        }
        $existing = $this->pdo->prepare("SELECT * FROM price_lists WHERE id = ? AND deleted_at IS NULL");
        $existing->execute([$id]);
        $list = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$list) { http_response_code(404); echo Response::error('Price list not found', 404); return; }

        $this->pdo->prepare("UPDATE price_lists SET name = ?, updated_at = NOW() WHERE id = ?")->execute([trim($data['name']), $id]);
        $this->audit->logUpdate('PriceList', $id, $list, $data);

        $row = $this->pdo->prepare("SELECT id, name, is_default FROM price_lists WHERE id = ?");
        $row->execute([$id]);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Renamed');
    }

    // Copies every node from another price list (defaults to the Default list) into this one --
    // used to start a new list (e.g. a pawn shop's price list) from the existing baseline
    // instead of building the whole decision tree from scratch. Appends; doesn't clear
    // existing nodes on the target first (target is expected to be empty in the normal case).
    private function cloneFrom($targetId) {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $targetStmt = $this->pdo->prepare("SELECT id FROM price_lists WHERE id = ? AND deleted_at IS NULL");
        $targetStmt->execute([$targetId]);
        if (!$targetStmt->fetch()) { http_response_code(404); echo Response::error('Price list not found', 404); return; }

        $sourceId = $data['source_id'] ?? null;
        if (!$sourceId) {
            $sourceId = $this->pdo->query("SELECT id FROM price_lists WHERE is_default = 1 AND deleted_at IS NULL LIMIT 1")->fetchColumn();
        }
        if (!$sourceId) { echo Response::error('No source price list found', 400); return; }
        if ((int)$sourceId === (int)$targetId) { echo Response::error('Source and target must be different price lists', 400); return; }

        $rows = $this->pdo->prepare("SELECT * FROM price_tree_nodes WHERE price_list_id = ? AND deleted_at IS NULL ORDER BY sort_order, id");
        $rows->execute([$sourceId]);
        $nodes = $rows->fetchAll(PDO::FETCH_ASSOC);

        $idMap = [];
        $insert = $this->pdo->prepare("
            INSERT INTO price_tree_nodes
                (price_list_id, parent_id, answer_label, question_label, is_outcome, price_min, price_max, confidence_percent, notes, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        // Source rows are ordered by sort_order/id, and a node's parent_id can only reference a
        // row that already exists (the tree editor never lets you pick a not-yet-created node
        // as a parent), so parents always appear before their children here -- one linear pass
        // with an old-id -> new-id map is enough, no recursion needed.
        foreach ($nodes as $node) {
            $newParentId = $node['parent_id'] ? ($idMap[$node['parent_id']] ?? null) : null;
            $insert->execute([
                $targetId, $newParentId, $node['answer_label'], $node['question_label'], $node['is_outcome'],
                $node['price_min'], $node['price_max'], $node['confidence_percent'], $node['notes'], $node['sort_order'],
            ]);
            $idMap[$node['id']] = $this->pdo->lastInsertId();
        }

        $this->audit->log('CLONE', 'PriceList', $targetId, ['source_id' => $sourceId], ['node_count' => count($nodes)],
            "Cloned " . count($nodes) . " nodes from price list #$sourceId");
        echo Response::success(self::buildTree($this->pdo, $targetId), 'Cloned ' . count($nodes) . ' nodes');
    }

    // Customers currently assigned to this price list. The default list also implicitly
    // covers every customer with no override (price_list_id IS NULL), so it's included here
    // too -- otherwise "Default" would misleadingly show as empty for most customers.
    private function getCustomers($priceListId) {
        $listStmt = $this->pdo->prepare("SELECT id, is_default FROM price_lists WHERE id = ? AND deleted_at IS NULL");
        $listStmt->execute([$priceListId]);
        $list = $listStmt->fetch(PDO::FETCH_ASSOC);
        if (!$list) { http_response_code(404); echo Response::error('Price list not found', 404); return; }

        if (!empty($list['is_default'])) {
            $stmt = $this->pdo->prepare("SELECT id, name, phone, account_number FROM customers WHERE deleted_at IS NULL AND (price_list_id = ? OR price_list_id IS NULL) ORDER BY name");
            $stmt->execute([$priceListId]);
        } else {
            $stmt = $this->pdo->prepare("SELECT id, name, phone, account_number FROM customers WHERE deleted_at IS NULL AND price_list_id = ? ORDER BY name");
            $stmt->execute([$priceListId]);
        }
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // Pulls every node for one price list in a single query, then assembles the nested tree
    // in PHP (small dataset, a handful to a couple hundred rows -- not worth recursive SQL).
    public static function buildTree($pdo, $priceListId) {
        $stmt = $pdo->prepare("SELECT * FROM price_tree_nodes WHERE price_list_id = ? AND deleted_at IS NULL ORDER BY sort_order, id");
        $stmt->execute([$priceListId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byId = [];
        foreach ($rows as &$row) {
            $row['children'] = [];
            $byId[$row['id']] = &$row;
        }
        unset($row);

        $roots = [];
        foreach ($byId as &$row) {
            if ($row['parent_id'] && isset($byId[$row['parent_id']])) {
                $byId[$row['parent_id']]['children'][] = &$row;
            } else {
                $roots[] = &$row;
            }
        }
        unset($row);

        return $roots;
    }

    private function getTree($priceListId) {
        $listStmt = $this->pdo->prepare("SELECT id FROM price_lists WHERE id = ? AND deleted_at IS NULL");
        $listStmt->execute([$priceListId]);
        if (!$listStmt->fetch()) { http_response_code(404); echo Response::error('Price list not found', 404); return; }

        echo Response::success(self::buildTree($this->pdo, $priceListId));
    }

    private function createNode() {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty($data['price_list_id'])) {
            echo Response::error('price_list_id is required', 400);
            return;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO price_tree_nodes
                (price_list_id, parent_id, answer_label, question_label, is_outcome, price_min, price_max, confidence_percent, notes, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['price_list_id'],
            $data['parent_id'] ?? null,
            $data['answer_label'] ?? null,
            $data['question_label'] ?? null,
            !empty($data['is_outcome']) ? 1 : 0,
            ($data['price_min'] ?? '') === '' ? null : $data['price_min'],
            ($data['price_max'] ?? '') === '' ? null : $data['price_max'],
            ($data['confidence_percent'] ?? '') === '' ? null : $data['confidence_percent'],
            $data['notes'] ?? null,
            $data['sort_order'] ?? 0,
        ]);
        $id = $this->pdo->lastInsertId();
        $this->audit->logCreate('PriceTreeNode', $id, $data);

        $row = $this->pdo->prepare("SELECT * FROM price_tree_nodes WHERE id = ?");
        $row->execute([$id]);
        http_response_code(201);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Created', 201);
    }

    private function updateNode($id) {
        $existing = $this->pdo->prepare("SELECT * FROM price_tree_nodes WHERE id = ? AND deleted_at IS NULL");
        $existing->execute([$id]);
        $node = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$node) { http_response_code(404); echo Response::error('Not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $allowed = ['answer_label', 'question_label', 'is_outcome', 'price_min', 'price_max', 'confidence_percent', 'notes', 'sort_order'];
        $sets = [];
        $params = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $sets[] = "$field = ?";
                $value = $data[$field];
                $params[] = ($value === '') ? null : $value;
            }
        }
        if (!$sets) { echo Response::error('No fields to update', 400); return; }
        $params[] = $id;
        $this->pdo->prepare("UPDATE price_tree_nodes SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ?")->execute($params);

        $this->audit->logUpdate('PriceTreeNode', $id, $node, $data);

        $row = $this->pdo->prepare("SELECT * FROM price_tree_nodes WHERE id = ?");
        $row->execute([$id]);
        echo Response::success($row->fetch(PDO::FETCH_ASSOC), 'Updated');
    }

    // Soft-deletes the node and its entire subtree so nothing is left orphaned/dangling in
    // the tree read (which filters deleted_at IS NULL per row, not via cascade).
    private function deleteNode($id) {
        $existing = $this->pdo->prepare("SELECT * FROM price_tree_nodes WHERE id = ? AND deleted_at IS NULL");
        $existing->execute([$id]);
        $node = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$node) { http_response_code(404); echo Response::error('Not found', 404); return; }

        $idsToDelete = array_merge([$id], $this->collectDescendantIds($id));
        $placeholders = implode(',', array_fill(0, count($idsToDelete), '?'));
        $this->pdo->prepare("UPDATE price_tree_nodes SET deleted_at = NOW() WHERE id IN ($placeholders)")->execute($idsToDelete);

        $this->audit->logDelete('PriceTreeNode', $id, $node);
        echo Response::success(null, 'Deleted');
    }

    private function collectDescendantIds($parentId) {
        $stmt = $this->pdo->prepare("SELECT id FROM price_tree_nodes WHERE parent_id = ? AND deleted_at IS NULL");
        $stmt->execute([$parentId]);
        $children = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $all = $children;
        foreach ($children as $childId) {
            $all = array_merge($all, $this->collectDescendantIds($childId));
        }
        return $all;
    }
}
?>
