<?php
require_once __DIR__ . '/../config/onedrive.php';

// Thin wrapper around Microsoft Graph for the OneDrive document feature. Everything is
// addressed by driveItem ID, never by re-derived path, so renaming a customer/job folder
// (in OneDrive or in V4) never breaks the link -- see documents.onedrive_item_id and
// customers/jobs.onedrive_folder_item_id.
//
// Personal Microsoft accounts have no unattended "app-only" Graph access -- this uses
// delegated OAuth with offline_access: one human consent (OneDriveAuthController::callback())
// stores a refresh_token in onedrive_auth (id=1, singleton row), and getAccessToken() below
// silently mints a fresh access_token from it on every call. No further logins needed unless
// the refresh_token is explicitly revoked.
class OneDriveClient {
    private $pdo;
    const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    private function httpRequest($method, $url, $headers = [], $body = null, $rawBody = false) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // The /content endpoint (downloadFile) 302s to a signed, unauthenticated blob URL on
        // a different host -- must follow it. curl's default (CURLOPT_UNRESTRICTED_AUTH left
        // off) already stops it re-sending our Authorization header to that different host,
        // which is what we want.
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody ? $body : http_build_query($body));
        }
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new Exception("OneDrive request failed: $error");
        }
        return ['status' => $status, 'body' => $response];
    }

    private function graphRequest($method, $path, $body = null, $rawBody = false, $extraHeaders = []) {
        $token = $this->getAccessToken();
        $headers = array_merge(["Authorization: Bearer $token"], $extraHeaders);
        if ($body !== null && $rawBody === false) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($body);
            $rawBody = true;
        }
        $url = strpos($path, 'https://') === 0 ? $path : self::GRAPH_BASE . $path;
        $result = $this->httpRequest($method, $url, $headers, $body, $rawBody);
        $decoded = json_decode($result['body'], true);
        return ['status' => $result['status'], 'data' => $decoded, 'raw' => $result['body']];
    }

    // Exchanges the one-time authorization code (from the consent redirect) for the first
    // access_token/refresh_token pair and stores them -- called once by
    // OneDriveAuthController::callback(). Root folder resolution happens separately, right
    // after this, since it needs the token this call just produced.
    public function exchangeCodeForTokens($code, $connectedByUserId) {
        $result = $this->httpRequest('POST', ONEDRIVE_TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], [
            'client_id' => ONEDRIVE_CLIENT_ID,
            'client_secret' => ONEDRIVE_CLIENT_SECRET,
            'code' => $code,
            'redirect_uri' => ONEDRIVE_REDIRECT_URI,
            'grant_type' => 'authorization_code',
            'scope' => ONEDRIVE_SCOPES,
        ]);
        $tokens = json_decode($result['body'], true);
        if (empty($tokens['refresh_token'])) {
            throw new Exception('OneDrive token exchange failed: ' . $result['body']);
        }

        $expiresAt = date('Y-m-d H:i:s', time() + (int)$tokens['expires_in'] - 60);
        $this->pdo->prepare("
            INSERT INTO onedrive_auth (id, refresh_token, access_token, access_token_expires_at, connected_by, connected_at)
            VALUES (1, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE refresh_token = VALUES(refresh_token), access_token = VALUES(access_token),
                access_token_expires_at = VALUES(access_token_expires_at), connected_by = VALUES(connected_by), connected_at = NOW()
        ")->execute([$tokens['refresh_token'], $tokens['access_token'], $expiresAt, $connectedByUserId]);

        return $tokens['access_token'];
    }

    // Refreshes from the stored refresh_token if the cached access_token is missing/expired.
    // Microsoft sometimes rotates the refresh_token on use -- always persist whatever comes
    // back, not just the access_token.
    public function getAccessToken() {
        $row = $this->pdo->query("SELECT * FROM onedrive_auth WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception('OneDrive is not connected yet -- an admin needs to connect it from Settings');
        }

        if ($row['access_token'] && $row['access_token_expires_at'] && strtotime($row['access_token_expires_at']) > time()) {
            return $row['access_token'];
        }

        $result = $this->httpRequest('POST', ONEDRIVE_TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], [
            'client_id' => ONEDRIVE_CLIENT_ID,
            'client_secret' => ONEDRIVE_CLIENT_SECRET,
            'refresh_token' => $row['refresh_token'],
            'grant_type' => 'refresh_token',
            'scope' => ONEDRIVE_SCOPES,
        ]);
        $tokens = json_decode($result['body'], true);
        if (empty($tokens['access_token'])) {
            throw new Exception('OneDrive token refresh failed -- reconnect from Settings: ' . $result['body']);
        }

        $expiresAt = date('Y-m-d H:i:s', time() + (int)$tokens['expires_in'] - 60);
        $newRefreshToken = $tokens['refresh_token'] ?? $row['refresh_token'];
        $this->pdo->prepare("UPDATE onedrive_auth SET access_token = ?, access_token_expires_at = ?, refresh_token = ? WHERE id = 1")
            ->execute([$tokens['access_token'], $expiresAt, $newRefreshToken]);

        return $tokens['access_token'];
    }

    // Resolves a OneDrive "share" URL (the master folder link the user supplied) to a real
    // driveItem ID, per Microsoft's documented base64url(u!<url>) share-token scheme --
    // one-time, called during the connect flow to seed onedrive_auth.root_folder_item_id.
    public function resolveSharedFolder($shareUrl) {
        $encoded = 'u!' . rtrim(strtr(base64_encode($shareUrl), '+/', '-_'), '=');
        $result = $this->graphRequest('GET', "/shares/$encoded/driveItem?\$select=id,parentReference");
        if ($result['status'] >= 300 || empty($result['data']['id'])) {
            throw new Exception('Could not resolve the OneDrive folder link: ' . $result['raw']);
        }
        return ['drive_id' => $result['data']['parentReference']['driveId'], 'item_id' => $result['data']['id']];
    }

    // Get-or-create a single-level child folder by name (customer folder under root, or job
    // folder under a customer folder). Looks up by path first so re-running this after the
    // folder was already created (or renamed and re-cached) never creates a duplicate.
    public function ensureFolder($parentItemId, $name) {
        $encodedName = rawurlencode($name);
        $lookup = $this->graphRequest('GET', "/me/drive/items/$parentItemId:/$encodedName");
        if ($lookup['status'] < 300 && !empty($lookup['data']['id'])) {
            return $lookup['data']['id'];
        }

        $create = $this->graphRequest('POST', "/me/drive/items/$parentItemId/children", [
            'name' => $name,
            'folder' => new stdClass(),
            '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
        if ($create['status'] >= 300 || empty($create['data']['id'])) {
            throw new Exception('Could not create OneDrive folder "' . $name . '": ' . $create['raw']);
        }
        return $create['data']['id'];
    }

    // Uploads a file into $folderId under $filename. $conflictBehavior is 'fail' (default --
    // used to detect a same-named file so the caller can show the Rename/Replace/Cancel
    // prompt), 'rename' (Graph auto-suffixes, e.g. " (1)"), or 'replace'.
    // Returns ['status' => 'ok', 'item' => [...]] or, on a 409, ['status' => 'conflict'].
    public function uploadFile($folderId, $filename, $filePath, $conflictBehavior = 'fail') {
        $encodedName = rawurlencode($filename);
        $token = $this->getAccessToken();
        $url = self::GRAPH_BASE . "/me/drive/items/$folderId:/$encodedName:/content?@microsoft.graph.conflictBehavior=$conflictBehavior";

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token", 'Content-Type: application/octet-stream']);
        curl_setopt($ch, CURLOPT_INFILE, fopen($filePath, 'rb'));
        curl_setopt($ch, CURLOPT_INFILESIZE, filesize($filePath));
        curl_setopt($ch, CURLOPT_UPLOAD, true);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($response, true);
        if ($status === 409) {
            return ['status' => 'conflict', 'existing' => $data];
        }
        if ($status >= 300) {
            throw new Exception('OneDrive upload failed: ' . $response);
        }
        return ['status' => 'ok', 'item' => $data];
    }

    // Current parent folder id + name for an item -- used to check whether a cached folder is
    // still where it should be before bothering with a move/rename call.
    public function getItemLocation($itemId) {
        $result = $this->graphRequest('GET', "/me/drive/items/$itemId?\$select=name,parentReference");
        if ($result['status'] >= 300) {
            throw new Exception('Could not look up OneDrive item: ' . $result['raw']);
        }
        return ['parentId' => $result['data']['parentReference']['id'] ?? null, 'name' => $result['data']['name'] ?? null];
    }

    // Renames an item in place, no move -- used for individual files whose customer-name
    // component changed (folder move/rename is handled separately, per-folder, by moveAndRename).
    public function renameItem($itemId, $newName) {
        $result = $this->graphRequest('PATCH', "/me/drive/items/$itemId", ['name' => $newName]);
        if ($result['status'] >= 300) {
            throw new Exception('Could not rename OneDrive item: ' . $result['raw']);
        }
        return $result['data'];
    }

    // Moves (new parent) and/or renames an item in one call -- used to keep a customer's folder
    // in sync with our owner/branch structure after their record changes (branch reassigned to a
    // different owner, renamed, etc). Graph applies parentReference/name together atomically.
    public function moveAndRename($itemId, $newParentId, $newName) {
        $result = $this->graphRequest('PATCH', "/me/drive/items/$itemId", [
            'parentReference' => ['id' => $newParentId],
            'name' => $newName,
        ]);
        if ($result['status'] >= 300) {
            throw new Exception('Could not move/rename OneDrive folder: ' . $result['raw']);
        }
        return $result['data'];
    }

    // Streams a file's bytes back -- the only way staff/portal ever get file content, never
    // a raw OneDrive URL (see plan's sandboxing requirement for the client portal).
    public function downloadFile($itemId) {
        $token = $this->getAccessToken();
        $result = $this->httpRequest('GET', self::GRAPH_BASE . "/me/drive/items/$itemId/content", ["Authorization: Bearer $token"]);
        if ($result['status'] >= 300) {
            throw new Exception('OneDrive download failed: ' . $result['body']);
        }
        return $result['body'];
    }
}
?>
