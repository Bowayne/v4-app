<?php
// Fine-grained staff permission system.
//
// requireStaffAuth() (middleware/auth.php) only ever distinguished staff from client
// accounts -- every staff role (administrator/manager/technician/viewer) was treated
// identically. This file adds a second layer on top: per-tab visibility, per-resource
// view/edit/delete/print/pdf scoped to 'all'|'own'|'none', customer PII visibility,
// internal-messaging mode, email-sending, and admin capabilities -- configurable per
// role and per individual user via the Settings > Staff & Permissions UI.
//
// getPermissionRegistry() is the single source of truth for what a permission set
// contains -- both defaultFullAccessTemplate() (the seed/fallback shape) and
// PermissionsController's /permissions/schema endpoint (what the settings UI renders)
// derive from it, so adding a new toggle to an existing dimension is a registry edit
// here, not a schema migration.

function getPermissionRegistry() {
    return [
        'tabs' => [
            'dashboard'        => 'Dashboard',
            'jobs'             => 'Jobs',
            'checklists'       => 'Checklists',
            'quotes'           => 'Quotes',
            'invoices'         => 'Invoices',
            'recurring_invoices' => 'Recurring Invoices',
            'customers'        => 'Customers',
            'delivery_notes'   => 'Delivery Notes',
            'fault_reports'    => 'Fault Reports',
            'disclaimer'       => 'Disclaimer',
            'price_lists'      => 'Price Lists',
            'stock'            => 'Stock',
            'payments'         => 'Payments',
            'backups'          => 'Backups',
            'settings'         => 'Settings',
            'documents'        => 'Documents',
            'recently_deleted' => 'Recently Deleted',
            'tasks'            => 'Tasks',
        ],
        'resources' => [
            'jobs'       => ['label' => 'Jobs',       'actions' => ['view', 'edit', 'delete', 'print', 'pdf']],
            'checklists' => ['label' => 'Checklists', 'actions' => ['view', 'edit', 'delete', 'print', 'pdf']],
            'quotes'     => ['label' => 'Quotes',     'actions' => ['view', 'edit', 'delete', 'print', 'pdf']],
            'invoices'   => ['label' => 'Invoices',   'actions' => ['view', 'edit', 'delete', 'print', 'pdf']],
            'documents'  => ['label' => 'Documents',  'actions' => ['view', 'upload', 'delete']],
            // 'own' here means "assigned to me, created by me, or shared to all staff" -- see
            // TasksController::list(). 'all' also grants the ability to assign tasks to other
            // staff and mark a task visible to all staff; a plain 'own' user can only manage
            // their own personal/assigned tasks.
            'tasks'      => ['label' => 'Tasks',      'actions' => ['view', 'edit', 'delete']],
        ],
        'customers' => [
            'view_contact_info' => 'View customer phone/cell and address (name is always visible on records you can open)',
        ],
        // "Technical" access -- separate from tab/resource view access, since a role can see
        // a job/quote/invoice at all but still not be trusted with the internal-only notes on
        // it. Never reaches the client portal or any PDF regardless of this setting (see
        // PermissionFilter::redactInternalNotes(), called unconditionally in PortalController).
        'internal_notes' => [
            'view' => 'Technical: view internal staff notes on jobs/quotes/invoices (never shown to clients or on PDFs)',
        ],
        'messaging' => [
            'mode' => 'Internal messaging: "full" (read + send) or "read_only" (read client questions, cannot send/reply/delete)',
        ],
        'email_sending' => [
            'enabled' => 'Allow sending emails to clients',
        ],
        'admin' => [
            'manage_staff_permissions' => 'Manage staff accounts and permissions (Settings)',
            'review_deleted_records'   => 'Review and restore deleted jobs/checklists',
            'accounting_ai'            => 'Access Accounting AI (bank statement import & reconciliation)',
            'manage_onedrive'          => 'Connect/reconnect the OneDrive document integration (Settings)',
        ],
    ];
}

// The canonical "everything on" shape -- used both as the hardcoded administrator floor
// and as the seed data for manager/technician/viewer on migration day, so every existing
// account keeps its current (full) behavior until an admin deliberately tightens it via
// the settings UI.
function defaultFullAccessTemplate() {
    $registry = getPermissionRegistry();

    $tabs = [];
    foreach (array_keys($registry['tabs']) as $key) $tabs[$key] = true;

    $resources = [];
    foreach ($registry['resources'] as $resourceKey => $def) {
        $resources[$resourceKey] = [];
        foreach ($def['actions'] as $action) $resources[$resourceKey][$action] = 'all';
    }

    // Was previously a hardcoded literal that only listed the two capabilities that
    // existed when this function was written -- every capability added since (e.g.
    // accounting_ai) silently never reached the administrator role despite this
    // function's whole purpose being the no-lockout guarantee. Derive from the
    // registry instead, same as tabs/resources above, so a new admin capability can
    // never again fall through this gap.
    $admin = [];
    foreach (array_keys($registry['admin']) as $key) $admin[$key] = true;

    return [
        'schema_version' => 1,
        'tabs' => $tabs,
        'resources' => $resources,
        'customers' => ['view_contact_info' => true],
        'internal_notes' => ['view' => true],
        'messaging' => ['mode' => 'full'],
        'email_sending' => ['enabled' => true],
        'admin' => $admin,
    ];
}

// Resolves the effective permission set for a request: administrator is hardcoded and
// never touches the database (the no-lockout guarantee -- there is always one login
// that can't be misconfigured via a bad settings save). Every other role's stored
// default is deep-merged with that specific user's sparse override, if any.
function resolvePermissions($pdo, $role, $userId) {
    if ($role === 'administrator') {
        return defaultFullAccessTemplate();
    }

    $effective = defaultFullAccessTemplate();

    $stmt = $pdo->prepare("SELECT permissions FROM role_permissions WHERE role = ?");
    $stmt->execute([$role]);
    $roleRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($roleRow && $roleRow['permissions']) {
        $decoded = json_decode($roleRow['permissions'], true);
        if (is_array($decoded)) $effective = array_replace_recursive($effective, $decoded);
    }
    // No stored row for this role -- fail open to full access rather than silently
    // locking out a role nobody has configured yet.

    if ($userId) {
        $stmt = $pdo->prepare("SELECT overrides FROM user_permissions WHERE user_id = ?");
        $stmt->execute([$userId]);
        $userRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($userRow && $userRow['overrides']) {
            $decoded = json_decode($userRow['overrides'], true);
            if (is_array($decoded)) $effective = array_replace_recursive($effective, $decoded);
        }
    }

    return $effective;
}

function requireTabAccess($payload, $tabKey) {
    $allowed = $payload['permissions']['tabs'][$tabKey] ?? false;
    if (!$allowed) {
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'message' => 'You do not have access to this section'
        ]));
    }
}

function requireAdminCapability($payload, $capabilityKey) {
    $allowed = $payload['permissions']['admin'][$capabilityKey] ?? false;
    if (!$allowed) {
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'message' => 'You do not have permission to do this'
        ]));
    }
}

// Returns 'all' | 'own' | 'none'. Defensive default is 'none' -- an unrecognized
// resource/action combination denies rather than silently allowing.
function resourceScope($payload, $resource, $action) {
    return $payload['permissions']['resources'][$resource][$action] ?? 'none';
}

function requireResourceAllowed($payload, $resource, $action) {
    $scope = resourceScope($payload, $resource, $action);
    if ($scope === 'none') {
        http_response_code(403);
        die(json_encode([
            'success' => false,
            'message' => 'You do not have permission to do this'
        ]));
    }
    return $scope;
}
?>
