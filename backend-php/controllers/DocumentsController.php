<?php
require_once __DIR__ . '/../utils/OneDriveClient.php';
require_once __DIR__ . '/../utils/OneDriveFolderSync.php';

// Staff-side document upload/list/download/delete -- auto-creates the OneDrive folder
// structure (root -> customer name, or root -> owner name -> branch's short name for a
// branch customer) on first use, never requires staff to create a folder themselves. See
// OneDriveFolderSync for that folder-structure logic (shared with CustomersController, which
// keeps it in sync as customers are edited) and PortalController for the read-only, scoped
// client-portal equivalent.
class DocumentsController {
    private $pdo;
    private $payload;
    private $audit;
    private $onedrive;
    private $folderSync;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->payload = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
        $this->onedrive = new OneDriveClient($pdo);
        $this->folderSync = new OneDriveFolderSync($pdo);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'POST' && !$id) return $this->upload();
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id && $action === 'download') return $this->download($id);
        if ($method === 'DELETE' && $id) return $this->delete($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function upload() {
        requireResourceAllowed($this->payload, 'documents', 'upload');

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo Response::error('No file uploaded, or upload failed', 400);
            return;
        }
        $customerId = $_POST['customer_id'] ?? null;
        if (!$customerId) {
            echo Response::error('customer_id is required', 400);
            return;
        }
        $jobId = $_POST['job_id'] ?? null;
        $category = $_POST['category'] ?? 'other';

        $customerStmt = $this->pdo->prepare("SELECT id, name, onedrive_folder_item_id FROM customers WHERE id = ? AND deleted_at IS NULL");
        $customerStmt->execute([$customerId]);
        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) { echo Response::error('Customer not found', 404); return; }

        $job = null;
        if ($jobId) {
            $jobStmt = $this->pdo->prepare("SELECT id, stock_code, job_number FROM jobs WHERE id = ? AND deleted_at IS NULL");
            $jobStmt->execute([$jobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) { echo Response::error('Job not found', 404); return; }
        }

        try {
            $folderId = $this->folderSync->resolveFolder($customerId);
            // e.g. "1813_Cash_Crusaders_Heidedal" -- stock code (or job number, if this job has
            // none yet) plus the client name, so a file is identifiable on its own even outside
            // the OneDrive folder structure (shared out of context, etc). No per-job subfolder --
            // every job's files sit directly in the customer/branch folder, distinguished by
            // this filename prefix instead.
            $keyPrefix = $job ? ($job['stock_code'] ?: $job['job_number']) . '_' . $customer['name'] : $customer['name'];

            $originalName = $_FILES['file']['name'];
            $storedFilename = $this->nextAvailableFilename($folderId, $keyPrefix, $originalName);

            $result = $this->onedrive->uploadFile($folderId, $storedFilename, $_FILES['file']['tmp_name'], 'fail');
        } catch (Exception $e) {
            echo Response::error('OneDrive error: ' . $e->getMessage(), 502);
            return;
        }

        if ($result['status'] === 'conflict') {
            // Someone else grabbed that number between our check and this upload (rare --
            // concurrent bulk imports on the same job). One retry at the next number covers it.
            $storedFilename = $this->nextAvailableFilename($folderId, $keyPrefix, $originalName, true);
            $result = $this->onedrive->uploadFile($folderId, $storedFilename, $_FILES['file']['tmp_name'], 'fail');
            if ($result['status'] === 'conflict') {
                echo Response::error('Could not find an available filename -- try again', 409);
                return;
            }
        }

        $item = $result['item'];
        $insert = $this->pdo->prepare("
            INSERT INTO documents (customer_id, job_id, onedrive_item_id, onedrive_folder_item_id, stored_filename, original_filename, category, mime_type, file_size, uploaded_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insert->execute([
            $customerId, $jobId ?: null, $item['id'], $folderId, $item['name'], $originalName, $category,
            $_FILES['file']['type'] ?? null, $_FILES['file']['size'] ?? null, $this->payload['user_id'] ?? null,
        ]);
        $docId = $this->pdo->lastInsertId();

        $this->audit->logCreate('Document', $docId, ['customer_id' => $customerId, 'job_id' => $jobId, 'filename' => $originalName, 'category' => $category]);

        $doc = $this->pdo->prepare("SELECT * FROM documents WHERE id = ?");
        $doc->execute([$docId]);
        http_response_code(201);
        echo Response::success($doc->fetch(PDO::FETCH_ASSOC), 'Document uploaded', 201);
    }

    // Picks "{keyPrefix}_NNN.ext", numbered from whatever's already in this folder (per our own
    // DB record of it -- the source of truth for "next number", since OneDrive itself has no
    // cheap way to ask "what's the highest NNN in here"). $skipOne bumps past the number we just
    // lost a race on, for the single retry in upload() above.
    private function nextAvailableFilename($folderId, $keyPrefix, $originalName, $skipOne = false) {
        $ext = pathinfo($originalName, PATHINFO_EXTENSION);
        $ext = $ext !== '' ? ".$ext" : '';

        $stmt = $this->pdo->prepare("SELECT stored_filename FROM documents WHERE onedrive_folder_item_id = ? AND deleted_at IS NULL");
        $stmt->execute([$folderId]);
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $max = 0;
        $pattern = '/^' . preg_quote($keyPrefix, '/') . '_(\d{3})(?:\.[^.]+)?$/';
        foreach ($existing as $filename) {
            if (preg_match($pattern, $filename, $m)) {
                $max = max($max, (int)$m[1]);
            }
        }

        $n = $max + 1 + ($skipOne ? 1 : 0);
        return sprintf('%s_%03d%s', $keyPrefix, $n, $ext);
    }

    private function list() {
        requireResourceAllowed($this->payload, 'documents', 'view');

        // Every column here needs the d. qualifier -- customers and jobs (joined below, for
        // customer_name/job_number/stock_code) each have their own deleted_at and customer_id
        // columns, so an unqualified reference is ambiguous to MySQL once those joins are in play.
        $where = ['d.deleted_at IS NULL'];
        $params = [];
        if (!empty($_GET['customer_id'])) { $where[] = 'd.customer_id = ?'; $params[] = $_GET['customer_id']; }
        if (!empty($_GET['job_id'])) { $where[] = 'd.job_id = ?'; $params[] = $_GET['job_id']; }
        if (!empty($_GET['category'])) { $where[] = 'd.category = ?'; $params[] = $_GET['category']; }

        $stmt = $this->pdo->prepare("
            SELECT d.*, c.name as customer_name, j.job_number, j.stock_code, u.full_name as uploaded_by_name
            FROM documents d
            LEFT JOIN customers c ON d.customer_id = c.id
            LEFT JOIN jobs j ON d.job_id = j.id
            LEFT JOIN users u ON d.uploaded_by = u.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY d.uploaded_at DESC
        ");
        $stmt->execute($params);
        echo Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function download($id) {
        requireResourceAllowed($this->payload, 'documents', 'view');

        $stmt = $this->pdo->prepare("SELECT * FROM documents WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) { http_response_code(404); echo Response::error('Document not found', 404); return; }

        try {
            $bytes = $this->onedrive->downloadFile($doc['onedrive_item_id']);
        } catch (Exception $e) {
            http_response_code(502);
            echo Response::error('OneDrive error: ' . $e->getMessage(), 502);
            return;
        }

        header('Content-Type: ' . ($doc['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $doc['original_filename']) . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
    }

    // Soft-deletes the DB row only -- the file stays in OneDrive as a safety net, matching
    // the app's existing soft-delete convention everywhere else (no permanent data loss).
    private function delete($id) {
        $scope = requireResourceAllowed($this->payload, 'documents', 'delete');

        $stmt = $this->pdo->prepare("SELECT * FROM documents WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) { http_response_code(404); echo Response::error('Document not found', 404); return; }

        if ($scope === 'own' && (int)$doc['uploaded_by'] !== (int)($this->payload['user_id'] ?? -1)) {
            http_response_code(404);
            echo Response::error('Document not found', 404);
            return;
        }

        $this->pdo->prepare("UPDATE documents SET deleted_at = NOW() WHERE id = ?")->execute([$id]);
        $this->audit->logDelete('Document', $id, $doc);
        echo Response::success(null, 'Document deleted');
    }
}
?>
