<?php
// Physical inventory list (stock code, item, brand/model, price, quantity on hand) shown on
// the staff Stock tab. Standalone for now -- not yet cross-checked against the client portal's
// Pricing and Bookings stock_code field (see PortalController::createBooking()).
class StockController {
    protected $pdo;
    protected $db;
    protected $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'stock_items');
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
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
        $search = $_GET['search'] ?? null;
        $page = $_GET['page'] ?? 1;
        $perPage = $_GET['per_page'] ?? 50;

        if ($search) {
            $result = $this->db->search(['stock_code', 'item', 'brand', 'model'], $search, $page, $perPage);
        } else {
            $result = $this->db->getAll($page, $perPage);
        }

        echo Response::paginated($result['items'], $result['total'], $page, $perPage);
    }

    private function get($id) {
        $item = $this->db->getById($id);
        if (!$item) { http_response_code(404); echo Response::error('Stock item not found', 404); return; }
        echo Response::success($item);
    }

    private function create() {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty(trim($data['stock_code'] ?? '')) || empty(trim($data['item'] ?? ''))) {
            echo Response::error('Stock code and item are required', 400);
            return;
        }

        $itemId = $this->db->create([
            'stock_code' => trim($data['stock_code']),
            'item' => trim($data['item']),
            'brand' => $data['brand'] ?? null,
            'model' => $data['model'] ?? null,
            'price' => ($data['price'] ?? '') === '' ? null : $data['price'],
            'quantity' => (int)($data['quantity'] ?? 0),
            'notes' => $data['notes'] ?? null,
        ]);

        $item = $this->db->getById($itemId);
        $this->audit->logCreate('StockItem', $itemId, $item);

        http_response_code(201);
        echo Response::success($item, 'Stock item created', 201);
    }

    private function update($id) {
        $item = $this->db->getById($id);
        if (!$item) { http_response_code(404); echo Response::error('Stock item not found', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $allowed = ['stock_code', 'item', 'brand', 'model', 'price', 'quantity', 'notes'];
        $updates = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                if ($field === 'price') $value = ($value === '') ? null : $value;
                if ($field === 'quantity') $value = (int)$value;
                $updates[$field] = $value;
            }
        }
        if (!$updates) { echo Response::error('No fields to update', 400); return; }

        $this->audit->logUpdate('StockItem', $id, $item, $updates);
        $this->db->update($id, $updates);

        $updated = $this->db->getById($id);
        echo Response::success($updated, 'Stock item updated');
    }

    private function delete($id) {
        $item = $this->db->getById($id);
        if (!$item) { http_response_code(404); echo Response::error('Stock item not found', 404); return; }
        $this->audit->logDelete('StockItem', $id, $item);
        $this->db->delete($id);
        echo Response::success(null, 'Stock item deleted');
    }
}
?>
