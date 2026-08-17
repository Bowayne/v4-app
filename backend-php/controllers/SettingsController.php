<?php
// Generic key/value app settings -- today just the unpaid-invoice reminder schedule, but the
// same GET/PUT shape works for any future single-value setting without a new table/controller.
class SettingsController {
    protected $pdo;
    protected $currentUser;

    // Only these keys are readable/writable through the API -- an allowlist so this generic
    // endpoint can't be used to poke at arbitrary rows someone adds to app_settings later.
    const ALLOWED_KEYS = [
        'unpaid_reminder_day_of_month', 'technicians_can_request_reapproval',
        'unclaimed_auto_billing_enabled', 'unclaimed_days_threshold', 'unclaimed_storage_fee_daily',
    ];

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->currentUser = $payload;
    }

    public function handle($action, $method, $id = null) {
        requireTabAccess($this->currentUser, 'settings');

        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'PUT' && $id) return $this->update($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function list() {
        $stmt = $this->pdo->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('" . implode("','", self::ALLOWED_KEYS) . "')");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        echo Response::success($rows);
    }

    private function update($key) {
        if (!in_array($key, self::ALLOWED_KEYS)) { http_response_code(404); echo Response::error('Unknown setting', 404); return; }

        $data = json_decode(file_get_contents('php://input'), true);
        $value = $data['value'] ?? null;

        if ($key === 'unpaid_reminder_day_of_month') {
            $day = (int)$value;
            if ($day < 1 || $day > 31) { echo Response::error('Day of month must be between 1 and 31', 400); return; }
            $value = (string)$day;
        }
        if ($key === 'technicians_can_request_reapproval' || $key === 'unclaimed_auto_billing_enabled') {
            $value = !empty($value) ? '1' : '0';
        }
        if ($key === 'unclaimed_days_threshold') {
            $days = (int)$value;
            if ($days < 1) { echo Response::error('Days must be at least 1', 400); return; }
            $value = (string)$days;
        }
        if ($key === 'unclaimed_storage_fee_daily') {
            $rate = (float)$value;
            if ($rate < 0) { echo Response::error('Daily rate cannot be negative', 400); return; }
            $value = (string)$rate;
        }

        $stmt = $this->pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = ?");
        $stmt->execute([$value, $key]);

        echo Response::success(['key' => $key, 'value' => $value], 'Setting updated');
    }
}
?>
