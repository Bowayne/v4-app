<?php
// Staff To Do list -- personal items and owner-assigned tasks, Microsoft To Do / Google
// Tasks style. Two controls decide who can see a task: assigned_to (who it's for) and
// visibility ('private' = only the assignee + whoever created it, 'all_staff' = every
// technician can see it, e.g. a standing shop task). Only 'all' scope (see
// middleware/permissions.php's tasks resource) can assign to someone else or set
// visibility to all_staff -- an 'own' scope user can only manage their own personal/assigned
// items, mirroring how JobsController scopes 'own' to created_by.
class TasksController {
    protected $pdo;
    protected $db;
    protected $audit;
    protected $currentUser;

    const STATUS_OPTIONS = ['pending', 'in_progress', 'completed'];
    const PRIORITY_OPTIONS = ['low', 'normal', 'high'];
    const VISIBILITY_OPTIONS = ['private', 'all_staff'];

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo, 'tasks');
        $this->currentUser = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? ($_SESSION['user_id'] ?? null));
    }

    public function handle($action, $method, $id = null) {
        requireTabAccess($this->currentUser, 'tasks');

        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id) return $this->get($id);
        if ($method === 'POST' && !$id) return $this->create();
        if ($method === 'PUT' && $id) return $this->update($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function joinedSelect() {
        // job_status lets the frontend badge each worklist item with why it's there
        // (Being Diagnosed / Approved / Re-Approval Needed -- see TaskAutomation).
        // customer_name lets the Tasks page sort/label job-linked items by customer.
        // job_fault (what the customer reported) and job_repairs (what's actually been
        // identified/being worked on, from the repairs table) let the Tasks page -- but not
        // the compact sidebar, which stays title-only -- show what the job is without a click.
        // busy_by_name is who last flipped this task to 'in_progress' via "Mark As Busy"
        // (see update() below) -- shown on the Tasks page so admins know who's on what.
        return "SELECT t.*, a.full_name as assigned_to_name, c.full_name as created_by_name,
                        b.full_name as busy_by_name,
                        j.status as job_status, j.customer_complaint as job_fault, cu.name as customer_name,
                        (SELECT GROUP_CONCAT(r.fault_description SEPARATOR ', ')
                         FROM repairs r WHERE r.job_id = j.id AND r.deleted_at IS NULL) as job_repairs
                 FROM tasks t
                 LEFT JOIN users a ON t.assigned_to = a.id
                 LEFT JOIN users c ON t.created_by = c.id
                 LEFT JOIN users b ON t.busy_by = b.id
                 LEFT JOIN jobs j ON t.job_id = j.id AND j.deleted_at IS NULL
                 LEFT JOIN customers cu ON j.customer_id = cu.id";
    }

    private function list() {
        $scope = requireResourceAllowed($this->currentUser, 'tasks', 'view');
        $userId = $this->currentUser['user_id'] ?? 0;

        $where = "t.deleted_at IS NULL";
        $params = [];

        if ($scope !== 'all') {
            $where .= " AND (t.assigned_to = :uid OR t.created_by = :uid2 OR t.visibility = 'all_staff')";
            $params[':uid'] = $userId;
            $params[':uid2'] = $userId;
        }

        $assignedTo = $_GET['assigned_to'] ?? null;
        if ($assignedTo === 'me') {
            $where .= " AND t.assigned_to = :filter_uid";
            $params[':filter_uid'] = $userId;
        } elseif ($assignedTo) {
            $where .= " AND t.assigned_to = :filter_uid";
            $params[':filter_uid'] = (int)$assignedTo;
        }

        $status = $_GET['status'] ?? null;
        if ($status) {
            $where .= " AND t.status = :status";
            $params[':status'] = $status;
        } elseif (($_GET['show_all'] ?? '') !== '1') {
            // Default view hides completed tasks, same "don't clutter the list with done
            // items" behavior as Jobs' show_all -- a completed-status filter chip still
            // reaches them explicitly.
            $where .= " AND t.status != 'completed'";
        }

        $search = trim($_GET['q'] ?? $_GET['search'] ?? '');
        if ($search !== '') {
            $term = "%$search%";
            $where .= " AND (t.title LIKE :qt OR t.description LIKE :qd)";
            $params[':qt'] = $term; $params[':qd'] = $term;
        }

        // Completed items always sink to the bottom regardless of sort mode; within that,
        // 'sort' picks how the rest is ordered -- 'manual' (default) respects sort_order, which
        // only drag-and-drop on the Tasks page ever changes.
        $tiers = "(t.status = 'completed') ASC";
        switch ($_GET['sort'] ?? 'manual') {
            case 'customer_az': $orderBy = "$tiers, (cu.name IS NULL) ASC, cu.name ASC"; break;
            case 'customer_za': $orderBy = "$tiers, (cu.name IS NULL) ASC, cu.name DESC"; break;
            case 'oldest': $orderBy = "$tiers, t.created_at ASC"; break;
            case 'newest': $orderBy = "$tiers, t.created_at DESC"; break;
            default: $orderBy = "$tiers, t.sort_order ASC, t.created_at DESC"; break;
        }

        $sql = $this->joinedSelect() . " WHERE $where ORDER BY $orderBy";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function get($id) {
        $scope = requireResourceAllowed($this->currentUser, 'tasks', 'view');
        $stmt = $this->pdo->prepare($this->joinedSelect() . " WHERE t.id = ? AND t.deleted_at IS NULL");
        $stmt->execute([$id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) { http_response_code(404); echo Response::error('Task not found', 404); return; }
        if (!$this->canSee($task, $scope)) {
            http_response_code(403);
            echo Response::error('You do not have permission to view this task', 403);
            return;
        }
        echo Response::success($task);
    }

    private function canSee($task, $scope) {
        if ($scope === 'all') return true;
        $userId = $this->currentUser['user_id'] ?? 0;
        return (int)$task['assigned_to'] === (int)$userId
            || (int)$task['created_by'] === (int)$userId
            || $task['visibility'] === 'all_staff';
    }

    private function create() {
        $scope = requireResourceAllowed($this->currentUser, 'tasks', 'edit');
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = $this->currentUser['user_id'] ?? null;

        $title = trim($data['title'] ?? '');
        if ($title === '') { echo Response::error('Title is required', 400); return; }

        $assignedTo = isset($data['assigned_to']) && $data['assigned_to'] !== '' ? (int)$data['assigned_to'] : $userId;
        if ($assignedTo !== (int)$userId && $scope !== 'all') {
            echo Response::error('You do not have permission to assign tasks to other staff', 403);
            return;
        }

        $visibility = $data['visibility'] ?? 'private';
        if (!in_array($visibility, self::VISIBILITY_OPTIONS)) $visibility = 'private';
        if ($visibility === 'all_staff' && $scope !== 'all') $visibility = 'private';

        $priority = $data['priority'] ?? 'normal';
        if (!in_array($priority, self::PRIORITY_OPTIONS)) $priority = 'normal';

        $taskId = $this->db->create([
            'title' => $title,
            'description' => $data['description'] ?? null,
            'status' => 'pending',
            'priority' => $priority,
            'due_date' => $data['due_date'] ?? null,
            'assigned_to' => $assignedTo,
            'visibility' => $visibility,
            'created_by' => $userId,
            'status_changed_at' => date('Y-m-d H:i:s'),
        ]);

        $task = $this->db->getById($taskId);
        $this->audit->logCreate('Task', $taskId, $task);

        http_response_code(201);
        echo Response::success($task, 'Task created', 201);
    }

    private function update($id) {
        $scope = requireResourceAllowed($this->currentUser, 'tasks', 'edit');
        $existing = $this->db->getById($id);
        if (!$existing) { http_response_code(404); echo Response::error('Task not found', 404); return; }

        $userId = $this->currentUser['user_id'] ?? 0;
        $isOwnerOfRecord = (int)$existing['assigned_to'] === (int)$userId || (int)$existing['created_by'] === (int)$userId;
        if ($scope !== 'all' && !$isOwnerOfRecord) {
            http_response_code(403);
            echo Response::error('You do not have permission to edit this task', 403);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        $updates = [];

        foreach (['title', 'description', 'due_date'] as $field) {
            if (array_key_exists($field, $data)) $updates[$field] = $data[$field];
        }
        if (array_key_exists('priority', $data) && in_array($data['priority'], self::PRIORITY_OPTIONS)) {
            $updates['priority'] = $data['priority'];
        }
        // Manual drag-reorder on the Tasks page -- open to anyone who can already edit this
        // task (same check as title/description above), not restricted like is_important below.
        if (array_key_exists('sort_order', $data)) {
            $updates['sort_order'] = (int)$data['sort_order'];
        }
        // The important flag (siren icon on the Tasks page) is deliberately manager/admin-only
        // -- technicians can see it but the button is disabled client-side; enforce that here
        // too since the client-side disable is trivially bypassable via a direct API call.
        if (array_key_exists('is_important', $data)) {
            if ($scope !== 'all') {
                http_response_code(403);
                echo Response::error('You do not have permission to mark tasks important', 403);
                return;
            }
            $updates['is_important'] = !empty($data['is_important']) ? 1 : 0;
        }
        if (array_key_exists('status', $data) && in_array($data['status'], self::STATUS_OPTIONS)) {
            $updates['status'] = $data['status'];
            $updates['completed_at'] = $data['status'] === 'completed' ? date('Y-m-d H:i:s') : null;
            // Only stamp this when the status actually changes value -- a no-op update (e.g.
            // re-sending the same status alongside a title edit) shouldn't reset the "how long
            // in this status" clock the sidebar/Tasks page display.
            if ($data['status'] !== $existing['status']) {
                $updates['status_changed_at'] = date('Y-m-d H:i:s');
            }
            // Records who flipped it to "busy" (in_progress) -- anyone assigned to a task, or
            // an admin covering for someone, can mark themselves busy on it; clears again once
            // it moves off in_progress either way (back to pending, or done).
            if ($data['status'] === 'in_progress' && $existing['status'] !== 'in_progress') {
                $updates['busy_by'] = $userId;
            } elseif ($data['status'] !== 'in_progress' && $existing['status'] === 'in_progress') {
                $updates['busy_by'] = null;
            }
        }

        // Reassigning to someone else or sharing with all staff is an "all" scope
        // capability -- an 'own' scope user editing their own item can't use it to hand
        // work to a coworker or broaden who sees it.
        if ($scope === 'all') {
            if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== '') {
                $updates['assigned_to'] = (int)$data['assigned_to'];
            }
            if (array_key_exists('visibility', $data) && in_array($data['visibility'], self::VISIBILITY_OPTIONS)) {
                $updates['visibility'] = $data['visibility'];
            }
        }

        if (empty($updates)) { echo Response::success($existing, 'No changes'); return; }

        $this->audit->logUpdate('Task', $id, $existing, $updates);
        $this->db->update($id, $updates);

        echo Response::success($this->db->getById($id), 'Task updated');
    }

    private function delete($id) {
        $scope = requireResourceAllowed($this->currentUser, 'tasks', 'delete');
        $existing = $this->db->getById($id);
        if (!$existing) { http_response_code(404); echo Response::error('Task not found', 404); return; }

        $userId = $this->currentUser['user_id'] ?? 0;
        // Only whoever created it (not just whoever it's assigned to) can delete it --
        // an assignee can complete or drop status on a task handed to them, but shouldn't
        // be able to make it disappear on the person who assigned it.
        if ($scope !== 'all' && (int)$existing['created_by'] !== (int)$userId) {
            http_response_code(403);
            echo Response::error('You do not have permission to delete this task', 403);
            return;
        }

        $this->audit->logDelete('Task', $id, $existing);
        $this->db->delete($id, $userId);
        echo Response::success(null, 'Task deleted');
    }
}
?>
