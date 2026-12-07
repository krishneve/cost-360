<?php
/**
 * Cost360 - Trial Balance Mapping REST API Endpoint
 * 
 * Provides endpoints for mapping Trial Balance accounts to:
 *   - P&L Group Master
 *   - Cost Center Master (supports 1:1 and 1:many multi-Cost-Center splits)
 *   - Nature of Expense Master
 * 
 * Capabilities:
 *   - action=list           : List accounts with mapping statuses (Mapped, Unmapped, Pending, Invalid).
 *   - action=unmapped       : Filter strictly unmapped accounts.
 *   - action=master_options : Active master records available for mapping.
 *   - action=map            : Save 1:1 or 1:many multi-Cost-Center mapping with ratio/percentage splits.
 *   - action=unmap          : Deactivate/remove mapping.
 *   - action=auto_map       : Reapply approved historical mappings to new upload.
 *   - action=history        : View version history and audit trail for account mapping.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/masters.php';

// 1. Authentication Check
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access Trial Balance Mapping API.'
    ]);
    exit;
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$menuCode = 'TB_MAPPING_MASTER';

// 2. Resolve Action & Parameters
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));

if ($action === '') {
    $action = ($httpMethod === 'POST') ? 'map' : 'list';
}

$inputJson = file_get_contents('php://input');
$jsonBody = [];
if (!empty($inputJson)) {
    $decoded = json_decode($inputJson, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}
$requestData = array_merge($_GET, $_POST, $jsonBody);

// 3. RBAC Check
$actionPermissionMap = [
    'list'           => 'can_view',
    'unmapped'       => 'can_view',
    'master_options' => 'can_view',
    'history'        => 'can_view',
    'map'            => 'can_create',
    'auto_map'       => 'can_create',
    'unmap'          => 'can_delete'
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
            'message'       => "Access Denied: Your assigned role lacks the '{$requiredFlag}' permission for Trial Balance Mapping."
        ]);
        exit;
    }
}

// 4. Resolve Context & Customer Dedicated DB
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

    if (!userCanAccessCustomerDb($userId, $customerId)) {
        http_response_code(403);
        echo json_encode([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => "Security Check Failed: User is not authorized to access Customer ID {$customerId} database."
        ]);
        exit;
    }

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

// 5. Execute Action
try {
    switch ($action) {

        case 'list':
            $res = getTrialBalanceMappingDesk($custPdo, [
                'company_code'   => $companyCode,
                'period_id'      => $requestData['period_id'] ?? null,
                'mapping_status' => $requestData['status'] ?? $requestData['mapping_status'] ?? '',
                'search'         => $requestData['search'] ?? '',
                'page'           => $requestData['page'] ?? 1,
                'limit'          => $requestData['limit'] ?? 100
            ]);
            echo json_encode(array_merge(['success' => true, 'company_code' => $companyCode], $res));
            break;

        case 'unmapped':
            $res = getUnmappedTrialBalanceAccounts($custPdo, [
                'company_code' => $companyCode,
                'period_id'    => $requestData['period_id'] ?? null,
                'search'       => $requestData['search'] ?? '',
                'page'         => $requestData['page'] ?? 1,
                'limit'        => $requestData['limit'] ?? 100
            ]);
            echo json_encode(array_merge(['success' => true, 'company_code' => $companyCode], $res));
            break;

        case 'master_options':
            $res = getMasterMappingOptions($custPdo, $companyCode);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'map':
            $saveRes = saveTrialBalanceAccountMapping($custPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
            http_response_code(200);
            echo json_encode(array_merge(['success' => true], $saveRes));
            break;

        case 'unmap':
            $accCode = trim((string)($requestData['acc_code'] ?? ''));
            if ($accCode === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ACC_CODE', 'message' => 'Account code (acc_code) is required to unmap.']);
                exit;
            }
            $delRes = deleteTrialBalanceAccountMapping($custPdo, $companyCode, $accCode, $execContext);
            echo json_encode(array_merge(['success' => true], $delRes));
            break;

        case 'auto_map':
            $periodId = isset($requestData['period_id']) && $requestData['period_id'] !== '' ? (int)$requestData['period_id'] : null;
            $autoRes = autoMapTrialBalanceAccounts($custPdo, $companyCode, $periodId, $execContext);
            echo json_encode(array_merge(['success' => true], $autoRes));
            break;

        case 'history':
            $accCode = trim((string)($requestData['acc_code'] ?? ''));
            if ($accCode === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ACC_CODE', 'message' => 'Account code (acc_code) is required to view history.']);
                exit;
            }
            $history = getMappingHistory($custPdo, $companyCode, $accCode);
            echo json_encode(['success' => true, 'acc_code' => $accCode, 'history' => $history]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}'."]);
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
