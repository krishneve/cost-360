<?php
/**
 * COST360 - Costing Allocation REST API Endpoint
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/costing_allocation.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error_code' => 'UNAUTHENTICATED', 'message' => 'Authentication required.']);
    exit;
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$menuCode = 'COSTING_ALLOCATION';

$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$inputJson = file_get_contents('php://input');
$jsonBody = ($inputJson !== false && trim($inputJson) !== '') ? (json_decode($inputJson, true) ?: []) : [];
$requestData = array_merge($_GET, $_POST, is_array($jsonBody) ? $jsonBody : []);
$action = strtolower(trim((string)($requestData['action'] ?? ($httpMethod === 'POST' ? 'save' : 'list'))));

$permMap = [
    'list'            => 'can_view',
    'dynamic_columns' => 'can_view',
    'history'         => 'can_view',
    'calculate'       => 'can_view',
    'filter_options'  => 'can_view',
    'save'            => 'can_create',
    'bulk_save'       => 'can_create',
    'delete'          => 'can_delete',
];
$reqFlag = $permMap[$action] ?? 'can_view';

if (!isPlatformAdmin($userId) && !isCmaAdmin($userId)) {
    $allowed = userHasPermission($reqFlag, $menuCode, $userId)
        || userHasPermission($reqFlag, 'TB_MAPPING_MASTER', $userId)
        || userHasPermission($reqFlag, 'MASTER_MANAGEMENT', $userId);
    if (!$allowed) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error_code' => 'FORBIDDEN', 'message' => 'Insufficient permissions for Costing Allocation.']);
        exit;
    }
}

try {
    $execContext = resolveMasterExecutionContext([]);
    $customerId = (int)($execContext['customer_id'] ?? 0);
    $companyCode = trim((string)($execContext['company_code'] ?? ''));

    if ($customerId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error_code' => 'NO_ACTIVE_CUSTOMER', 'message' => 'No active customer selected.']);
        exit;
    }
    if (!userCanAccessCustomerDb($userId, $customerId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error_code' => 'TENANT_ISOLATION_VIOLATION', 'message' => 'Unauthorized customer DB access.']);
        exit;
    }

    $custPdo = getCustomerDbConnection($customerId, $userId);
    ensureCostingAllocationTablesExist($custPdo);

    switch ($action) {
        case 'list':
            $filters = $requestData;
            if (empty($filters['company_code'])) {
                $filters['company_code'] = $companyCode;
            }
            echo json_encode(listCostingAllocations($custPdo, $filters));
            break;

        case 'dynamic_columns':
            $filters = [
                'company_code'  => $companyCode,
                'division_code' => $requestData['division_code'] ?? '',
                'plant'         => $requestData['plant'] ?? ($requestData['location_code'] ?? ''),
                'period_id'     => $requestData['period_id'] ?? ($execContext['period_id'] ?? ''),
            ];
            echo json_encode(getDynamicCostCentreColumnsAndValues($custPdo, $filters));
            break;

        case 'filter_options':
            $globalPdo = getDbConnection();
            $opts = getSixMasterMappingOptions($globalPdo, $companyCode, false);
            $plants = $custPdo->query("SELECT DISTINCT location_code FROM public.trial_balance WHERE COALESCE(location_code,'') <> '' ORDER BY location_code")->fetchAll(PDO::FETCH_COLUMN);
            $divisions = $custPdo->query("SELECT DISTINCT division_code FROM public.trial_balance WHERE COALESCE(division_code,'') <> '' ORDER BY division_code")->fetchAll(PDO::FETCH_COLUMN);
            $periods = $globalPdo->query("SELECT period_id, period_code, period_name FROM public.periods ORDER BY period_id DESC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success'       => true,
                'company_code'  => $companyCode,
                'plants'        => $plants,
                'divisions'     => $divisions,
                'periods'       => $periods,
                'cost_centres'  => $opts['cost_centers'] ?? [],
                'costing_basis' => $opts['costing_basis'] ?? [],
            ]);
            break;

        case 'calculate':
            $orig = (float)($requestData['original_closing_amount'] ?? 0);
            $splits = $requestData['splits'] ?? [];
            echo json_encode(calculateAndValidateCostingSplits($orig, is_array($splits) ? $splits : []));
            break;

        case 'save':
            $res = saveCostingAllocation($custPdo, $requestData, $execContext);
            echo json_encode($res);
            break;

        case 'bulk_save':
            $items = $requestData['items'] ?? [];
            echo json_encode(bulkSaveCostingAllocations($custPdo, is_array($items) ? $items : [], $execContext));
            break;

        case 'delete':
            echo json_encode(softDeleteCostingAllocation($custPdo, $requestData, $execContext));
            break;

        case 'history':
            $tbId = (int)($requestData['trial_balance_id'] ?? ($requestData['tb_id'] ?? 0));
            if ($tbId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'trial_balance_id is required.']);
                exit;
            }
            echo json_encode(['success' => true, 'history' => getCostingAllocationHistory($custPdo, $tbId, $companyCode)]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "Unsupported action '{$action}'."]);
    }
} catch (InvalidArgumentException $ve) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error_code' => 'VALIDATION_FAILED', 'message' => $ve->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error_code' => 'SERVER_ERROR', 'message' => $e->getMessage()]);
}
