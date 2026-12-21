<?php
/**
 * Cost360 - Master Management REST API Endpoint
 * 
 * Supports independent CRUD, search, filter, sort, pagination, and bulk operations
 * for:
 *   1. P&L Group Master (?module=pl-groups)
 *   2. Cost Center Master (?module=cost-centers)
 *   3. Nature of Expense Master (?module=nature-of-expenses)
 * 
 * Strictly respects multi-tenant physical database isolation, 10-flag RBAC,
 * and comprehensive audit logging.
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');

$mastersApiResponseSent = false;

function mastersApiRespond(array $payload, int $statusCode = 200): void {
    global $mastersApiResponseSent;
    $mastersApiResponseSent = true;
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

register_shutdown_function(function () {
    global $mastersApiResponseSent;
    if ($mastersApiResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("masters_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        mastersApiRespond([
            'success'    => false,
            'error_code' => 'FATAL_ERROR',
            'message'    => 'An unexpected server error occurred while processing the Master Management request.'
        ], 500);
    }
});

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/masters.php';

// 1. Authentication Guard
if (!isLoggedIn()) {
    mastersApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access Master Management APIs.'
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);

// 2. Identify Module
$rawModule = trim((string)($_GET['module'] ?? $_POST['module'] ?? ''));
$moduleMap = [
    'pl-groups'          => 'PL_GROUP_MASTER',
    'pl_groups'          => 'PL_GROUP_MASTER',
    'pl-group'           => 'PL_GROUP_MASTER',
    'cost-centers'       => 'COST_CENTER_MASTER',
    'cost_centers'       => 'COST_CENTER_MASTER',
    'cost-center'        => 'COST_CENTER_MASTER',
    'nature-of-expenses' => 'NATURE_OF_EXPENSE_MASTER',
    'nature_of_expenses' => 'NATURE_OF_EXPENSE_MASTER',
    'nature-of-expense'  => 'NATURE_OF_EXPENSE_MASTER'
];

$normalizedModule = strtolower(str_replace('_', '-', $rawModule));
if (!isset($moduleMap[$normalizedModule])) {
    mastersApiRespond([
        'success'    => false,
        'error_code' => 'INVALID_MODULE',
        'message'    => "Invalid or unspecified master module '{$rawModule}'. Supported modules: 'pl-groups', 'cost-centers', 'nature-of-expenses'."
    ], 400);
}

$menuCode = $moduleMap[$normalizedModule];

// 3. Resolve HTTP Method and Action
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));

// Auto-infer action from HTTP method if missing
if ($action === '') {
    if ($httpMethod === 'GET') {
        $action = isset($_GET['id']) ? 'get' : 'list';
    } elseif ($httpMethod === 'POST') {
        $action = 'create';
    } elseif ($httpMethod === 'PUT' || $httpMethod === 'PATCH') {
        $action = 'update';
    } elseif ($httpMethod === 'DELETE') {
        $action = 'delete';
    } else {
        $action = 'list';
    }
}

// 4. Resolve Body Payload (supports application/json as well as form-data)
$inputJson = file_get_contents('php://input');
$jsonBody = [];
if (!empty($inputJson)) {
    $decoded = json_decode($inputJson, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($contentType, 'application/json') !== false) {
            mastersApiRespond([
                'success'    => false,
                'error_code' => 'INVALID_JSON',
                'message'    => 'Invalid JSON request payload.'
            ], 400);
        }
    } elseif (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}
$requestData = array_merge($_GET, $_POST, $jsonBody);

// 5. RBAC Permission Verification
$actionPermissionMap = [
    'list'              => 'can_view',
    'get'               => 'can_view',
    'search'            => 'can_view',
    'create'            => 'can_create',
    'bulk_create'       => 'can_create',
    'update'            => 'can_edit',
    'bulk_update'       => 'can_edit',
    'delete'            => 'can_delete',
    'bulk_delete'       => 'can_delete',
    'parse_file'        => 'can_create',
    'parse_import_file' => 'can_create'
];

$requiredFlag = $actionPermissionMap[$action] ?? 'can_view';
$isPlatform = isPlatformAdmin($userId);
$isCma = isCmaAdmin($userId);

if (!$isPlatform && !$isCma) {
    if (!userHasPermission($requiredFlag, $menuCode, $userId) && !userHasPermission($requiredFlag, 'DATA_MANAGEMENT', $userId)) {
        mastersApiRespond([
            'success'       => false,
            'error_code'    => 'FORBIDDEN',
            'required_flag' => $requiredFlag,
            'menu_code'     => $menuCode,
            'message'       => "Access Denied: Your assigned role lacks the '{$requiredFlag}' permission for {$menuCode}."
        ], 403);
    }
}

// 6. Resolve Tenant Context & Primary Global Database Connection
try {
    $execContext = resolveMasterExecutionContext($requestData);
    $customerId = $execContext['customer_id'];
    $companyCode = $execContext['company_code'];

    if ($customerId <= 0 && !$isPlatform && !$isCma) {
        mastersApiRespond([
            'success'    => false,
            'error_code' => 'NO_ACTIVE_CUSTOMER',
            'message'    => 'No active customer organization selected. Please select a customer/tenant.'
        ], 400);
    }

    if ($customerId > 0) {
        // Security check: Verify user is authorized for the active tenant context
        if (!userCanAccessCustomerDb($userId, $customerId)) {
            mastersApiRespond([
                'success'    => false,
                'error_code' => 'TENANT_ISOLATION_VIOLATION',
                'message'    => "Security Check Failed: User is not authorized to access Customer ID {$customerId}."
            ], 403);
        }

        // Company-level isolation check when non-admin explicitly supplies company_code override
        if (!$isPlatform && !$isCma && $companyCode !== '' && isset($requestData['company_code']) && trim((string)$requestData['company_code']) !== '') {
            $accessibleCompanies = getUserAccessibleCompanies($userId, $customerId);
            $allowedCodes = array_map(static fn($c) => strtolower(trim((string)($c['company_code'] ?? ''))), $accessibleCompanies);
            if (!in_array(strtolower($companyCode), $allowedCodes, true)) {
                mastersApiRespond([
                    'success'    => false,
                    'error_code' => 'COMPANY_ACCESS_DENIED',
                    'message'    => "Security Check Failed: User is not authorized to access company '{$companyCode}'."
                ], 403);
            }
        }
    }

    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
        $execContext['company_code'] = $companyCode;
    }

    // Shared masters (P&L Groups, Cost Centers, Nature of Expenses) are centralized in Primary Global DB
    $globalPdo = getDbConnection();
    ensureGlobalMasterTablesExist($globalPdo);

} catch (Throwable $e) {
    mastersApiRespond([
        'success'    => false,
        'error_code' => 'GLOBAL_DB_CONNECTION_FAILED',
        'message'    => $e->getMessage()
    ], 500);
}

// 7. Execute Requested Action per Module
try {
    if ($action === 'parse_file' || $action === 'parse_import_file') {
        $file = $_FILES['file'] ?? ($_FILES['import_file'] ?? null);
        if (!$file || empty($file['tmp_name'])) {
            mastersApiRespond([
                'success'    => false,
                'error_code' => 'NO_FILE_UPLOADED',
                'message'    => 'No spreadsheet file was uploaded.'
            ], 400);
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            mastersApiRespond([
                'success'    => false,
                'error_code' => 'UPLOAD_ERROR',
                'message'    => 'File upload error code: ' . $file['error']
            ], 400);
        }

        $result = parseMasterImportFile($file['tmp_name'], $file['name'], $normalizedModule);
        mastersApiRespond($result);
    }

    switch ($normalizedModule) {

        /* -------------------------------------------------------------
           1. P&L GROUP MASTER
           ------------------------------------------------------------- */
        case 'pl-groups':
        case 'pl_groups':
        case 'pl-group':
            switch ($action) {
                case 'list':
                case 'search':
                    $res = listPlGroups($globalPdo, [
                        'company_code' => $companyCode,
                        'search'       => $requestData['search'] ?? '',
                        'status'       => $requestData['status'] ?? '',
                        'sort_by'      => $requestData['sort_by'] ?? 'pl_group_code',
                        'sort_dir'     => $requestData['sort_dir'] ?? 'ASC',
                        'page'         => $requestData['page'] ?? 1,
                        'limit'        => $requestData['limit'] ?? $requestData['per_page'] ?? 50
                    ]);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups', 'company_code' => $companyCode], $res));

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.'], 400);
                    }
                    $record = getPlGroup($globalPdo, $id, $companyCode);
                    if (!$record) {
                        mastersApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "P&L Group with ID {$id} not found."], 404);
                    }
                    mastersApiRespond(['success' => true, 'module' => 'pl-groups', 'data' => $record]);

                case 'create':
                    $saveRes = savePlGroup($globalPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $saveRes), 201);

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.'], 400);
                    }
                    $saveRes = savePlGroup($globalPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $saveRes));

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.'], 400);
                    }
                    $delRes = deletePlGroup($globalPdo, $id, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $delRes));

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."], 400);
                    }
                    // attach company code
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSavePlGroups($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes), $statusCode);

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."], 400);
                    }
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSavePlGroups($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes), $statusCode);

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."], 400);
                    }
                    $bulkRes = bulkDeletePlGroups($globalPdo, $ids, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes));

                default:
                    mastersApiRespond(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for P&L Group module."], 400);
            }
            break;

        /* -------------------------------------------------------------
           2. COST CENTER MASTER
           ------------------------------------------------------------- */
        case 'cost-centers':
        case 'cost_centers':
        case 'cost-center':
            switch ($action) {
                case 'list':
                case 'search':
                    $res = listCostCenters($globalPdo, [
                        'company_code' => $companyCode,
                        'search'       => $requestData['search'] ?? '',
                        'status'       => $requestData['status'] ?? '',
                        'department'   => $requestData['department'] ?? '',
                        'cc_type'      => $requestData['cc_type'] ?? '',
                        'sort_by'      => $requestData['sort_by'] ?? 'cc_code',
                        'sort_dir'     => $requestData['sort_dir'] ?? 'ASC',
                        'page'         => $requestData['page'] ?? 1,
                        'limit'        => $requestData['limit'] ?? $requestData['per_page'] ?? 50
                    ]);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers', 'company_code' => $companyCode], $res));

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.'], 400);
                    }
                    $record = getCostCenter($globalPdo, $id, $companyCode);
                    if (!$record) {
                        mastersApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Cost Center with ID {$id} not found."], 404);
                    }
                    mastersApiRespond(['success' => true, 'module' => 'cost-centers', 'data' => $record]);

                case 'create':
                    $saveRes = saveCostCenter($globalPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $saveRes), 201);

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.'], 400);
                    }
                    $saveRes = saveCostCenter($globalPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $saveRes));

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.'], 400);
                    }
                    $delRes = deleteCostCenter($globalPdo, $id, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $delRes));

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."], 400);
                    }
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSaveCostCenters($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes), $statusCode);

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."], 400);
                    }
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSaveCostCenters($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes), $statusCode);

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."], 400);
                    }
                    $bulkRes = bulkDeleteCostCenters($globalPdo, $ids, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes));

                default:
                    mastersApiRespond(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for Cost Center module."], 400);
            }
            break;

        /* -------------------------------------------------------------
           3. NATURE OF EXPENSE MASTER
           ------------------------------------------------------------- */
        case 'nature-of-expenses':
        case 'nature_of_expenses':
        case 'nature-of-expense':
            switch ($action) {
                case 'list':
                case 'search':
                    $res = listNatureOfExpenses($globalPdo, [
                        'company_code'      => $companyCode,
                        'search'            => $requestData['search'] ?? '',
                        'status'            => $requestData['status'] ?? '',
                        'nature_of_expense' => $requestData['nature_of_expense'] ?? $requestData['nature'] ?? '',
                        'expense_category'  => $requestData['expense_category'] ?? $requestData['category'] ?? '',
                        'sort_by'           => $requestData['sort_by'] ?? 'expense_code',
                        'sort_dir'          => $requestData['sort_dir'] ?? 'ASC',
                        'page'              => $requestData['page'] ?? 1,
                        'limit'             => $requestData['limit'] ?? $requestData['per_page'] ?? 50
                    ]);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses', 'company_code' => $companyCode], $res));

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.'], 400);
                    }
                    $record = getNatureOfExpense($globalPdo, $id, $companyCode);
                    if (!$record) {
                        mastersApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Nature of Expense with ID {$id} not found."], 404);
                    }
                    mastersApiRespond(['success' => true, 'module' => 'nature-of-expenses', 'data' => $record]);

                case 'create':
                    $saveRes = saveNatureOfExpense($globalPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $saveRes), 201);

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.'], 400);
                    }
                    $saveRes = saveNatureOfExpense($globalPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $saveRes));

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        mastersApiRespond(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.'], 400);
                    }
                    $delRes = deleteNatureOfExpense($globalPdo, $id, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $delRes));

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."], 400);
                    }
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSaveNatureOfExpenses($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes), $statusCode);

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['records'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."], 400);
                    }
                    foreach ($rows as &$r) {
                        if (is_array($r)) {
                            $r['company_code'] = $companyCode;
                        }
                    }
                    unset($r);
                    $bulkRes = bulkSaveNatureOfExpenses($globalPdo, $rows, $execContext);
                    $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0) ? 422 : 200;
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes), $statusCode);

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        mastersApiRespond(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."], 400);
                    }
                    $bulkRes = bulkDeleteNatureOfExpenses($globalPdo, $ids, $execContext);
                    mastersApiRespond(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes));

                default:
                    mastersApiRespond(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for Nature of Expense module."], 400);
            }
            break;
    }
} catch (InvalidArgumentException $ve) {
    mastersApiRespond([
        'success'    => false,
        'error_code' => 'VALIDATION_FAILED',
        'message'    => $ve->getMessage()
    ], 422);
} catch (Throwable $e) {
    mastersApiRespond([
        'success'    => false,
        'error_code' => 'SERVER_ERROR',
        'message'    => $e->getMessage()
    ], 500);
}
