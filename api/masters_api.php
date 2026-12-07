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

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/masters.php';

// 1. Authentication Guard
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access Master Management APIs.'
    ]);
    exit;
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
    http_response_code(400);
    echo json_encode([
        'success'    => false,
        'error_code' => 'INVALID_MODULE',
        'message'    => "Invalid or unspecified master module '{$rawModule}'. Supported modules: 'pl-groups', 'cost-centers', 'nature-of-expenses'."
    ]);
    exit;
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
    if (is_array($decoded)) {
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
        http_response_code(403);
        echo json_encode([
            'success'       => false,
            'error_code'    => 'FORBIDDEN',
            'required_flag' => $requiredFlag,
            'menu_code'     => $menuCode,
            'message'       => "Access Denied: Your assigned role lacks the '{$requiredFlag}' permission for {$menuCode}."
        ]);
        exit;
    }
}

// 6. Resolve Tenant & Dedicated Customer Database Connection
try {
    $execContext = resolveMasterExecutionContext($requestData);
    $customerId = $execContext['customer_id'];
    $companyCode = $execContext['company_code'];

    if ($customerId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success'    => false,
            'error_code' => 'NO_ACTIVE_CUSTOMER',
            'message'    => 'No active customer organization selected. Please select a customer/tenant.'
        ]);
        exit;
    }

    // Security check: Can user access this customer DB?
    if (!userCanAccessCustomerDb($userId, $customerId)) {
        http_response_code(403);
        echo json_encode([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => "Security Check Failed: User is not authorized to access Customer ID {$customerId} database."
        ]);
        exit;
    }

    // Connect to dedicated Customer Database
    $custPdo = getCustomerDbConnection($customerId, $userId);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_CONNECTION_FAILED',
        'message'    => $e->getMessage()
    ]);
    exit;
}

// 7. Execute Requested Action per Module
try {
    if ($action === 'parse_file' || $action === 'parse_import_file') {
        $file = $_FILES['file'] ?? ($_FILES['import_file'] ?? null);
        if (!$file || empty($file['tmp_name'])) {
            http_response_code(400);
            echo json_encode([
                'success'    => false,
                'error_code' => 'NO_FILE_UPLOADED',
                'message'    => 'No spreadsheet file was uploaded.'
            ]);
            exit;
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode([
                'success'    => false,
                'error_code' => 'UPLOAD_ERROR',
                'message'    => 'File upload error code: ' . $file['error']
            ]);
            exit;
        }

        $result = parseMasterImportFile($file['tmp_name'], $file['name'], $normalizedModule);
        echo json_encode($result);
        exit;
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
                    $res = listPlGroups($custPdo, [
                        'company_code' => $companyCode,
                        'search'       => $requestData['search'] ?? '',
                        'status'       => $requestData['status'] ?? '',
                        'sort_by'      => $requestData['sort_by'] ?? 'pl_group_code',
                        'sort_dir'     => $requestData['sort_dir'] ?? 'ASC',
                        'page'         => $requestData['page'] ?? 1,
                        'limit'        => $requestData['limit'] ?? 50
                    ]);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups', 'company_code' => $companyCode], $res));
                    break;

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.']);
                        exit;
                    }
                    $record = getPlGroup($custPdo, $id, $companyCode);
                    if (!$record) {
                        http_response_code(404);
                        echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "P&L Group with ID {$id} not found."]);
                        exit;
                    }
                    echo json_encode(['success' => true, 'module' => 'pl-groups', 'data' => $record]);
                    break;

                case 'create':
                    $saveRes = savePlGroup($custPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    http_response_code(201);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $saveRes));
                    break;

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.']);
                        exit;
                    }
                    $saveRes = savePlGroup($custPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $saveRes));
                    break;

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.']);
                        exit;
                    }
                    $delRes = deletePlGroup($custPdo, $id, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $delRes));
                    break;

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."]);
                        exit;
                    }
                    // attach company code
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSavePlGroups($custPdo, $rows, $execContext);
                    http_response_code($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0 ? 422 : 200);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes));
                    break;

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."]);
                        exit;
                    }
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSavePlGroups($custPdo, $rows, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes));
                    break;

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."]);
                        exit;
                    }
                    $bulkRes = bulkDeletePlGroups($custPdo, $ids, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'pl-groups'], $bulkRes));
                    break;

                default:
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for P&L Group module."]);
                    break;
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
                    $res = listCostCenters($custPdo, [
                        'company_code' => $companyCode,
                        'search'       => $requestData['search'] ?? '',
                        'status'       => $requestData['status'] ?? '',
                        'department'   => $requestData['department'] ?? '',
                        'cc_type'      => $requestData['cc_type'] ?? '',
                        'sort_by'      => $requestData['sort_by'] ?? 'cc_code',
                        'sort_dir'     => $requestData['sort_dir'] ?? 'ASC',
                        'page'         => $requestData['page'] ?? 1,
                        'limit'        => $requestData['limit'] ?? 50
                    ]);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers', 'company_code' => $companyCode], $res));
                    break;

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.']);
                        exit;
                    }
                    $record = getCostCenter($custPdo, $id, $companyCode);
                    if (!$record) {
                        http_response_code(404);
                        echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Cost Center with ID {$id} not found."]);
                        exit;
                    }
                    echo json_encode(['success' => true, 'module' => 'cost-centers', 'data' => $record]);
                    break;

                case 'create':
                    $saveRes = saveCostCenter($custPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    http_response_code(201);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $saveRes));
                    break;

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.']);
                        exit;
                    }
                    $saveRes = saveCostCenter($custPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $saveRes));
                    break;

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.']);
                        exit;
                    }
                    $delRes = deleteCostCenter($custPdo, $id, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $delRes));
                    break;

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."]);
                        exit;
                    }
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSaveCostCenters($custPdo, $rows, $execContext);
                    http_response_code($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0 ? 422 : 200);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes));
                    break;

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."]);
                        exit;
                    }
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSaveCostCenters($custPdo, $rows, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes));
                    break;

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."]);
                        exit;
                    }
                    $bulkRes = bulkDeleteCostCenters($custPdo, $ids, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'cost-centers'], $bulkRes));
                    break;

                default:
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for Cost Center module."]);
                    break;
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
                    $res = listNatureOfExpenses($custPdo, [
                        'company_code'      => $companyCode,
                        'search'            => $requestData['search'] ?? '',
                        'status'            => $requestData['status'] ?? '',
                        'nature_of_expense' => $requestData['nature_of_expense'] ?? $requestData['nature'] ?? '',
                        'expense_category'  => $requestData['expense_category'] ?? $requestData['category'] ?? '',
                        'sort_by'           => $requestData['sort_by'] ?? 'expense_code',
                        'sort_dir'          => $requestData['sort_dir'] ?? 'ASC',
                        'page'              => $requestData['page'] ?? 1,
                        'limit'             => $requestData['limit'] ?? 50
                    ]);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses', 'company_code' => $companyCode], $res));
                    break;

                case 'get':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required.']);
                        exit;
                    }
                    $record = getNatureOfExpense($custPdo, $id, $companyCode);
                    if (!$record) {
                        http_response_code(404);
                        echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Nature of Expense with ID {$id} not found."]);
                        exit;
                    }
                    echo json_encode(['success' => true, 'module' => 'nature-of-expenses', 'data' => $record]);
                    break;

                case 'create':
                    $saveRes = saveNatureOfExpense($custPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
                    http_response_code(201);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $saveRes));
                    break;

                case 'update':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for update.']);
                        exit;
                    }
                    $saveRes = saveNatureOfExpense($custPdo, array_merge($requestData, ['id' => $id, 'company_code' => $companyCode]), $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $saveRes));
                    break;

                case 'delete':
                    $id = (int)($requestData['id'] ?? 0);
                    if ($id <= 0) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Record ID is required for delete.']);
                        exit;
                    }
                    $delRes = deleteNatureOfExpense($custPdo, $id, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $delRes));
                    break;

                case 'bulk_create':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' is required for bulk creation."]);
                        exit;
                    }
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSaveNatureOfExpenses($custPdo, $rows, $execContext);
                    http_response_code($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0 ? 422 : 200);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes));
                    break;

                case 'bulk_update':
                    $rows = $requestData['rows'] ?? $requestData['data'] ?? [];
                    if (!is_array($rows) || empty($rows)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => "Array of 'rows' with 'id' is required for bulk update."]);
                        exit;
                    }
                    foreach ($rows as &$r) {
                        $r['company_code'] = $companyCode;
                    }
                    unset($r);
                    $bulkRes = bulkSaveNatureOfExpenses($custPdo, $rows, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes));
                    break;

                case 'bulk_delete':
                    $ids = $requestData['ids'] ?? [];
                    if (!is_array($ids) || empty($ids)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error_code' => 'EMPTY_IDS', 'message' => "Array of 'ids' is required for bulk delete."]);
                        exit;
                    }
                    $bulkRes = bulkDeleteNatureOfExpenses($custPdo, $ids, $execContext);
                    echo json_encode(array_merge(['success' => true, 'module' => 'nature-of-expenses'], $bulkRes));
                    break;

                default:
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}' for Nature of Expense module."]);
                    break;
            }
            break;
    }
} catch (InvalidArgumentException $ve) {
    http_response_code(422);
    echo json_encode([
        'success'    => false,
        'error_code' => 'VALIDATION_FAILED',
        'message'    => $ve->getMessage()
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success'    => false,
        'error_code' => 'SERVER_ERROR',
        'message'    => $e->getMessage()
    ]);
}
