<?php
// Central key list for customer PII redaction. Not an automatic framework-level filter --
// each controller response that can carry these fields (CustomersController, JobsController,
// ChecklistsController if it ever starts selecting them) needs one explicit call-site line.
// This class centralizes *what counts as PII* and the recursion logic, not the enforcement
// itself -- a future controller author still has to remember to call it.
class PermissionFilter {
    private static $scalarKeys = ['phone', 'customer_phone', 'billing_address', 'delivery_address', 'city', 'postal_code', 'primary_email'];
    private static $listKeys = ['emails']; // whole sub-array dropped, not just nulled

    // $data may be a single associative row or a list of rows (e.g. a paginated result).
    public static function redactCustomerPII($data, array $permissions) {
        if (!empty($permissions['customers']['view_contact_info'])) {
            return $data;
        }
        return self::strip($data, self::$scalarKeys, self::$listKeys);
    }

    // jobs.internal_notes / quotes.internal_notes / invoices.internal_notes -- staff-only
    // ("Technical" permission), never shown to clients, never on a PDF. The queries that
    // populate these controllers' responses use `j.*`/`q.*`/`i.*` wildcards, so the column
    // rides along in every result set the moment it exists; this is the one deliberate call
    // site per controller that strips it back out before the response goes out. Called with
    // an empty $permissions array (no 'internal_notes' key can ever be truthy) from
    // PortalController, so client-portal responses are always stripped unconditionally --
    // there's no permission a client account could hold that unlocks it.
    public static function redactInternalNotes($data, array $permissions = []) {
        if (!empty($permissions['internal_notes']['view'])) {
            return $data;
        }
        return self::strip($data, ['internal_notes'], []);
    }

    private static function strip($data, $scalarKeys, $listKeys) {
        if (!is_array($data)) return $data;
        if (self::isList($data)) {
            return array_map(function ($row) use ($scalarKeys, $listKeys) { return self::strip($row, $scalarKeys, $listKeys); }, $data);
        }
        foreach ($scalarKeys as $key) {
            if (array_key_exists($key, $data)) $data[$key] = null;
        }
        foreach ($listKeys as $key) {
            if (array_key_exists($key, $data)) $data[$key] = [];
        }
        return $data;
    }

    private static function isList($arr) {
        return array_keys($arr) === range(0, count($arr) - 1);
    }
}
?>
