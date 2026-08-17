<?php
require_once __DIR__ . '/../config/onedrive.php';
require_once __DIR__ . '/../utils/OneDriveClient.php';

// One-time admin OAuth consent flow that connects the shared OneDrive account -- after this,
// OneDriveClient refreshes its own access token forever from the stored refresh_token, no
// further logins needed. Also resolves the master folder (shared link the user supplied)
// into a driveItem ID once, cached in onedrive_auth.root_folder_item_id.
class OneDriveAuthController {
    private $pdo;
    private $payload;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->payload = $payload;
    }

    public function handle($action, $method) {
        if ($method === 'GET' && $action === 'authorize') return $this->authorize();
        if ($method === 'GET' && $action === 'callback') return $this->callback();
        if ($method === 'GET' && $action === 'status') return $this->status();

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function authorize() {
        $params = http_build_query([
            'client_id' => ONEDRIVE_CLIENT_ID,
            'response_type' => 'code',
            'redirect_uri' => ONEDRIVE_REDIRECT_URI,
            'response_mode' => 'query',
            'scope' => ONEDRIVE_SCOPES,
        ]);
        header('Location: ' . ONEDRIVE_AUTHORIZE_URL . '?' . $params);
        exit;
    }

    private function callback() {
        $code = $_GET['code'] ?? null;
        if (!$code) {
            http_response_code(400);
            echo 'Missing authorization code. <a href="/v4/settings">Back to Settings</a>';
            return;
        }

        $client = new OneDriveClient($this->pdo);
        try {
            $client->exchangeCodeForTokens($code, $this->payload['user_id'] ?? null);

            // Root folder link was pasted into chat, not stored anywhere retrievable at
            // request time -- resolved once here and cached so every later folder operation
            // addresses it by ID.
            $masterFolderUrl = 'https://1drv.ms/f/c/630ec4fa612e5ceb/IgC2-mVngGbDRJ2FYqZP8YWBAe6lV5oRPjdRQAtpQz0_aXM?e=CY3O3N';
            $resolved = $client->resolveSharedFolder($masterFolderUrl);
            $this->pdo->prepare("UPDATE onedrive_auth SET root_folder_drive_id = ?, root_folder_item_id = ? WHERE id = 1")
                ->execute([$resolved['drive_id'], $resolved['item_id']]);
        } catch (Exception $e) {
            http_response_code(500);
            echo 'OneDrive connection failed: ' . htmlspecialchars($e->getMessage()) . ' <a href="/v4/settings">Back to Settings</a>';
            return;
        }

        header('Location: /v4/settings?onedrive_connected=1');
        exit;
    }

    private function status() {
        $row = $this->pdo->query("
            SELECT o.connected_at, o.root_folder_item_id, u.full_name as connected_by_name
            FROM onedrive_auth o LEFT JOIN users u ON o.connected_by = u.id
            WHERE o.id = 1
        ")->fetch(PDO::FETCH_ASSOC);

        echo Response::success([
            'connected' => (bool)($row && $row['root_folder_item_id']),
            'connected_at' => $row['connected_at'] ?? null,
            'connected_by_name' => $row['connected_by_name'] ?? null,
        ]);
    }
}
?>
