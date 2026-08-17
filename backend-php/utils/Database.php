<?php
// Database Utility - Common database operations

class Database {
    protected $pdo;
    protected $table;

    public function __construct($pdo, $table) {
        $this->pdo = $pdo;
        $this->table = $table;
    }

    // Get all records with pagination
    public function getAll($page = 1, $perPage = 20) {
        $offset = ($page - 1) * $perPage;

        $stmt = $this->pdo->query("SELECT COUNT(*) as total FROM {$this->table} WHERE deleted_at IS NULL");
        $total = $stmt->fetch()['total'];

        $stmt = $this->pdo->query(
            "SELECT * FROM {$this->table} WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT $perPage OFFSET $offset"
        );

        return [
            'items' => $stmt->fetchAll(),
            'total' => $total
        ];
    }

    // Get by ID
    public function getById($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    // Create new record
    public function create($data) {
        $columns = array_keys($data);
        $placeholders = array_fill(0, count($columns), '?');

        $sql = "INSERT INTO {$this->table} (" . implode(',', $columns) . ") VALUES (" . implode(',', $placeholders) . ")";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($data));

        return $this->pdo->lastInsertId();
    }

    // Update record
    public function update($id, $data) {
        $sets = [];
        foreach (array_keys($data) as $key) {
            $sets[] = "$key = ?";
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ? AND deleted_at IS NULL";

        $values = array_values($data);
        $values[] = $id;

        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($values);
    }

    // Soft delete (mark as deleted). $deletedBy is optional (only tables with a
    // deleted_by column -- jobs, checklists, quotes, invoices -- should pass it).
    public function delete($id, $deletedBy = null) {
        if ($deletedBy !== null) {
            $stmt = $this->pdo->prepare("UPDATE {$this->table} SET deleted_at = NOW(), deleted_by = ? WHERE id = ?");
            return $stmt->execute([$deletedBy, $id]);
        }
        $stmt = $this->pdo->prepare("UPDATE {$this->table} SET deleted_at = NOW() WHERE id = ?");
        return $stmt->execute([$id]);
    }

    // Restore a soft-deleted record (admin/manager review action -- see
    // controllers/JobsController::restore()/ChecklistsController::restore()).
    public function restore($id) {
        $stmt = $this->pdo->prepare("UPDATE {$this->table} SET deleted_at = NULL, deleted_by = NULL WHERE id = ?");
        return $stmt->execute([$id]);
    }

    // Hard delete (permanent)
    public function hardDelete($id) {
        $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE id = ?");
        return $stmt->execute([$id]);
    }

    // Search
    public function search($searchColumns, $query, $page = 1, $perPage = 20) {
        $offset = ($page - 1) * $perPage;

        $whereConditions = [];
        foreach ($searchColumns as $col) {
            $whereConditions[] = "$col LIKE ?";
        }
        $where = "(" . implode(" OR ", $whereConditions) . ") AND deleted_at IS NULL";

        $countSql = "SELECT COUNT(*) as total FROM {$this->table} WHERE $where";
        $stmt = $this->pdo->prepare($countSql);
        $params = array_fill(0, count($searchColumns), "%$query%");
        $stmt->execute($params);
        $total = $stmt->fetch()['total'];

        $sql = "SELECT * FROM {$this->table} WHERE $where ORDER BY created_at DESC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'items' => $stmt->fetchAll(),
            'total' => $total
        ];
    }

    // Raw query
    public function query($sql, $params = []) {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}
?>
