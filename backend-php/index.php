<?php
// V4 API Router - Main entry point for all API requests
// All requests go through this file

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Handle CORS preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Load configuration and utilities
require 'config/database.php';
require 'config/auth.php';
require 'utils/Response.php';
require 'utils/Database.php';
require 'utils/AuditLogger.php';
require 'utils/PermissionFilter.php';
require 'utils/StatusLabels.php';
require 'middleware/auth.php';
require 'middleware/permissions.php';

// Parse request
// URL shape: /api/v4/{resource}/{id}/{action}
// e.g. GET /customers/5, POST /quotes/12/approve, GET /jobs/9/repairs
$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = str_replace('/api/v4/', '', $uri);
$parts = explode('/', trim($uri, '/'));

$resource = $parts[0] ?? null;
$id = $parts[1] ?? null;
$action = $parts[2] ?? null;
$subId = $parts[3] ?? null;

// Route to appropriate controller
switch ($resource) {
    case 'auth':
        require 'controllers/AuthController.php';
        $controller = new AuthController($pdo);
        // For auth, the second segment is the action ('login'/'logout'/'me'), not an id
        $controller->handle($id, $method);
        break;

    case 'customers':
        // Not tab-gated here -- CustomersController itself allows the plain list (name
        // picker for job/checklist creation) to any staff member, and requires the
        // Customers tab for everything else. See its handle() for the exact split.
        $payload = requireStaffAuth();
        require 'controllers/CustomersController.php';
        $controller = new CustomersController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'devices':
        $payload = requireStaffAuth();
        require 'controllers/DevicesController.php';
        $controller = new DevicesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'jobs':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'jobs');
        require 'controllers/JobsController.php';
        $controller = new JobsController($pdo, $payload);
        $controller->handle($action, $method, $id, $subId);
        break;

    case 'repairs':
        $payload = requireStaffAuth();
        require 'controllers/RepairsController.php';
        $controller = new RepairsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'invoices':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'invoices');
        require 'controllers/InvoicesController.php';
        $controller = new InvoicesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'payments':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'payments');
        require 'controllers/PaymentsController.php';
        $controller = new PaymentsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'accounting-imports':
        // Admin-only, not just tab-gated -- bank statement data and the future
        // matching engine touch financial records, same bar as Users/Permissions.
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'accounting_ai');
        require 'accounting/adapters/CapitecCsvAdapter.php';
        require 'accounting/adapters/FnbCsvAdapter.php';
        require 'accounting/adapters/FnbCreditCardPdfAdapter.php';
        require 'controllers/AccountingImportController.php';
        $controller = new AccountingImportController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'accounting-transactions':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'accounting_ai');
        require 'controllers/AccountingRulesController.php'; // for activeRulesOrdered() used by runClassifier
        require 'controllers/AccountingTransactionsController.php';
        $controller = new AccountingTransactionsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'accounting-bank-accounts':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'accounting_ai');
        require 'controllers/AccountingBankAccountsController.php';
        $controller = new AccountingBankAccountsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'accounting-categories':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'accounting_ai');
        require 'controllers/AccountingCategoriesController.php';
        $controller = new AccountingCategoriesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'accounting-rules':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'accounting_ai');
        require 'controllers/AccountingRulesController.php';
        $controller = new AccountingRulesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'quotes':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'quotes');
        require 'controllers/QuotesController.php';
        $controller = new QuotesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'fault_reports':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'fault_reports');
        require 'controllers/FaultReportsController.php';
        $controller = new FaultReportsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'tasks':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'tasks');
        require 'controllers/TasksController.php';
        $controller = new TasksController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'recurring_invoices':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'recurring_invoices');
        require 'controllers/RecurringInvoicesController.php';
        $controller = new RecurringInvoicesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'settings':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'settings');
        require 'controllers/SettingsController.php';
        $controller = new SettingsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'delivery_notes':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'delivery_notes');
        require 'controllers/DeliveryNotesController.php';
        $controller = new DeliveryNotesController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'checklists':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'checklists');
        require 'controllers/ChecklistsController.php';
        $controller = new ChecklistsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'price_lists':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'price_lists');
        require 'controllers/PriceListsController.php';
        $controller = new PriceListsController($pdo, $payload);
        $controller->handleLists($id, $action, $method);
        break;

    case 'price_tree_nodes':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'price_lists');
        require 'controllers/PriceListsController.php';
        $controller = new PriceListsController($pdo, $payload);
        $controller->handleNodes($id, $method);
        break;

    case 'stock':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'stock');
        require 'controllers/StockController.php';
        $controller = new StockController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'reports':
        $payload = requireStaffAuth();
        // Reports are action-named, not individual records -- /reports/{action} is only 2
        // segments, so the action name lands in $id (parts[1]), not $action (parts[2]).
        // unread-messages (nav badge) and turnaround (has its own internal admin-only check)
        // stay available to every staff role; recently-deleted needs its own admin capability;
        // everything else (dashboard/revenue/jobs summaries) requires the Dashboard tab.
        if ($id === 'recently-deleted') {
            requireAdminCapability($payload, 'review_deleted_records');
        } elseif ($id !== 'unread-messages' && $id !== 'turnaround') {
            requireTabAccess($payload, 'dashboard');
        }
        require 'controllers/ReportsController.php';
        $controller = new ReportsController($pdo);
        $controller->handle($id, $method);
        break;

    case 'users':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'manage_staff_permissions');
        require 'controllers/UsersController.php';
        $controller = new UsersController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'permissions':
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'manage_staff_permissions');
        require 'controllers/PermissionsController.php';
        $controller = new PermissionsController($pdo, $payload);
        // /permissions/{section}/{key} -- e.g. /permissions/schema, /permissions/roles/manager,
        // /permissions/users/5. $id is the section, $action is the optional key.
        $controller->handle($id, $action, $method);
        break;

    case 'onedrive':
        // /onedrive/{action} -- second segment is the action ('authorize'/'callback'/
        // 'status'), same convention as 'auth' above, not an id.
        require 'controllers/OneDriveAuthController.php';
        if ($id === 'callback') {
            // Microsoft's own redirect lands here with no Authorization header (it only ever
            // sends ?code=&state=) -- the one-time code plus our client_secret is what proves
            // this exchange is legitimate, so this specific action can't be behind requireStaffAuth().
            $controller = new OneDriveAuthController($pdo, null);
            $controller->handle($id, $method);
            break;
        }
        $payload = requireStaffAuth();
        requireAdminCapability($payload, 'manage_onedrive');
        $controller = new OneDriveAuthController($pdo, $payload);
        $controller->handle($id, $method);
        break;

    case 'documents':
        $payload = requireStaffAuth();
        requireTabAccess($payload, 'documents');
        require 'controllers/DocumentsController.php';
        $controller = new DocumentsController($pdo, $payload);
        $controller->handle($action, $method, $id);
        break;

    case 'disclaimer':
        // Printable intake consent form -- GET /disclaimer or GET /disclaimer?job_id=123 to
        // prefill customer/device/job details. Staff-only (printed at intake, not client
        // self-serve), deliberately its own resource rather than tucked under jobs/documents.
        $payload = requireStaffAuth();
        require 'controllers/DisclaimerController.php';
        $controller = new DisclaimerController($pdo);
        $controller->handle($method, $_GET['job_id'] ?? null);
        break;

    case 'portal':
        // Client-portal routes need 4 URL segments (portal/{sub}/{id}/{action}), one more
        // than the generic {resource}/{id}/{action} shape every other route uses -- read
        // $parts directly here instead of the pre-computed $id/$action.
        $portalSub = $parts[1] ?? null;
        $portalId = $parts[2] ?? null;
        $portalAction = $parts[3] ?? null;
        $portalSubId = $parts[4] ?? null;
        $clientPayload = requireClientAuth($pdo);
        require 'controllers/PortalController.php';
        $controller = new PortalController($pdo, $clientPayload['customer_scope']);
        $controller->handle($portalSub, $portalId, $portalAction, $method, $portalSubId);
        break;

    default:
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Endpoint not found'
        ]);
        break;
}
?>
