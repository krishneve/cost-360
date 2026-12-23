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

ini_set('display_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}
header('Content-Type: application/json; charset=utf-8');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if (in_array($severity, [E_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    error_log("TB Mapping API Warning [{$file}:{$line}]: {$message}");
    return true;
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success'    => false,
            'error_code' => 'FATAL_ERROR',
            'message'    => 'Internal server error processing Trial Balance request.'
        ]);
    }
});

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
    'list'                 => 'can_view',
    'summary'              => 'can_view',
    'plant_accounts'       => 'can_view',
    'get'                  => 'can_view',
    'account_mapping'      => 'can_view',
    'unmapped'             => 'can_view',
    'master_options'       => 'can_view',
    'pl_groups'            => 'can_view',
    'nature_of_expenses'   => 'can_view',
    'cost_centers'         => 'can_view',
    'active_split_rules'   => 'can_view',
    'validate_allocations' => 'can_view',
    'history'              => 'can_view',
    'auto_map_preview'     => 'can_view',
    'auto_map_suggestions' => 'can_view',
    'conso_reconciliation' => 'can_view',
    'downstream_summary'   => 'can_view',
    'map'                  => 'can_create',
    'create_mapping'       => 'can_create',
    'update_mapping'       => 'can_edit',
    'bulk_map'             => 'can_create',
    'bulk_inline_save'     => 'can_edit',
    'auto_map'             => 'can_create',
    'review'               => 'can_edit',
    'unmap'                => 'can_delete'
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
    // Resolve period filter: explicit period_id ('ALL' or numeric), else active session period
    if (array_key_exists('period_id', $requestData)) {
        $rawPid = trim((string)$requestData['period_id']);
        $effectivePeriodId = ($rawPid === '' || strtoupper($rawPid) === 'ALL') ? null : (int)$rawPid;
    } else {
        $effectivePeriodId = !empty($execContext['period_id']) ? (int)$execContext['period_id'] : null;
    }
    $effectivePlant = trim((string)($requestData['plant'] ?? ($requestData['location_code'] ?? '')));
    $effectiveUploadId = isset($requestData['upload_id']) && $requestData['upload_id'] !== '' ? (int)$requestData['upload_id'] : null;

    switch ($action) {

        case 'list':
            $res = getTrialBalanceMappingDesk($custPdo, [
                'company_code'          => $companyCode,
                'period_id'             => $effectivePeriodId,
                'upload_id'             => $effectiveUploadId,
                'plant'                 => $effectivePlant,
                'mapping_status'        => $requestData['status'] ?? $requestData['mapping_status'] ?? '',
                'account_category'      => $requestData['account_category'] ?? '',
                'pl_group_id'           => $requestData['pl_group_id'] ?? null,
                'mis_master_id'         => $requestData['mis_master_id'] ?? null,
                'schedule_iii_group_id' => $requestData['schedule_iii_group_id'] ?? null,
                'costing_basis_id'      => $requestData['costing_basis_id'] ?? null,
                'include_headers'       => !empty($requestData['include_headers']),
                'search'                => $requestData['search'] ?? '',
                'page'                  => $requestData['page'] ?? 1,
                'limit'                 => $requestData['limit'] ?? 200
            ]);
            echo json_encode(array_merge([
                'success'      => true,
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId,
                'plant'        => $effectivePlant
            ], $res));
            break;

        case 'summary':
            $res = getTrialBalanceSummary($custPdo, [
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId,
                'upload_id'    => $effectiveUploadId,
                'plant'        => $effectivePlant
            ]);
            echo json_encode(array_merge([
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId,
                'plant'        => $effectivePlant
            ], $res));
            break;

        case 'plant_accounts':
            $res = getPlantWiseTrialBalanceAccounts($custPdo, [
                'company_code'     => $companyCode,
                'period_id'        => $effectivePeriodId,
                'upload_id'        => $effectiveUploadId,
                'plant'            => $effectivePlant,
                'mapping_status'   => $requestData['status'] ?? $requestData['mapping_status'] ?? '',
                'account_category' => $requestData['account_category'] ?? '',
                'search'           => $requestData['search'] ?? ''
            ]);
            echo json_encode(array_merge([
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId
            ], $res));
            break;

        case 'get':
        case 'account_mapping':
            $accCode = trim((string)($requestData['acc_code'] ?? ''));
            if ($accCode === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ACC_CODE', 'message' => 'Account code (acc_code) is required.']);
                exit;
            }
            $res = getTrialBalanceAccountMapping($custPdo, $companyCode, $accCode, $effectivePlant !== '' ? $effectivePlant : null, $effectivePeriodId);
            echo json_encode($res);
            break;

        case 'unmapped':
            $res = getUnmappedTrialBalanceAccounts($custPdo, [
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId,
                'upload_id'    => $effectiveUploadId,
                'plant'        => $effectivePlant,
                'search'       => $requestData['search'] ?? '',
                'page'         => $requestData['page'] ?? 1,
                'limit'        => $requestData['limit'] ?? 200
            ]);
            echo json_encode(array_merge([
                'success'      => true,
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId
            ], $res));
            break;

        case 'master_options':
        case 'six_master_options':
            $res = getSixMasterMappingOptions(getDbConnection(), $companyCode, !empty($requestData['include_all']));
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'pl_groups':
            $opts = getMasterMappingOptions(getDbConnection(), $companyCode);
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $opts['pl_groups']]);
            break;

        case 'nature_of_expenses':
            $opts = getMasterMappingOptions(getDbConnection(), $companyCode);
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $opts['nature_of_expenses']]);
            break;

        case 'cost_centers':
            $opts = getMasterMappingOptions(getDbConnection(), $companyCode);
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $opts['cost_centers']]);
            break;

        case 'mis_groups':
            $opts = getSixMasterMappingOptions(getDbConnection(), $companyCode, !empty($requestData['include_all']));
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $opts['mis_groups']]);
            break;

        case 'schedule_iii_groups':
            $opts = getSixMasterMappingOptions(getDbConnection(), $companyCode, !empty($requestData['include_all']));
            $schRecords = $opts['schedule_iii_groups'];
            $schTypeFilter = trim((string)($requestData['schedule_type'] ?? ''));
            if ($schTypeFilter !== '') {
                $normReq = normalizeScheduleIiiType($schTypeFilter);
                $schRecords = array_values(array_filter($schRecords, fn($r) => strcasecmp(normalizeScheduleIiiType($r['schedule_type'] ?? ''), $normReq) === 0));
            }
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $schRecords]);
            break;

        case 'costing_basis':
            $opts = getSixMasterMappingOptions(getDbConnection(), $companyCode, !empty($requestData['include_all']));
            echo json_encode(['success' => true, 'company_code' => $companyCode, 'records' => $opts['costing_basis']]);
            break;

        case 'validate_allocations':
        case 'validate_mapping':
            $tbCls = [];
            $accLookup = strtoupper(trim((string)($requestData['acc_code'] ?? '')));
            $tbIdLookup = isset($requestData['tb_id']) && (int)$requestData['tb_id'] > 0 ? (int)$requestData['tb_id'] : null;
            if ($tbIdLookup || $accLookup !== '') {
                try {
                    if ($tbIdLookup) {
                        $tS = $custPdo->prepare("SELECT * FROM public.trial_balance WHERE id = :id LIMIT 1");
                        $tS->execute([':id' => $tbIdLookup]);
                    } else {
                        $tS = $custPdo->prepare("SELECT * FROM public.trial_balance WHERE LOWER(company_code) = LOWER(:c) AND UPPER(acc_code) = UPPER(:a) LIMIT 1");
                        $tS->execute([':c' => $companyCode, ':a' => $accLookup]);
                    }
                    $tRow = $tS->fetch(PDO::FETCH_ASSOC);
                    if ($tRow) $tbCls = classifyTbAccount($tRow);
                } catch (Throwable $te) {}
            }

            $allocs = $requestData['allocations'] ?? [];
            if (empty($allocs) && (
                !empty($requestData['pl_group_id']) || !empty($requestData['cost_center_id']) ||
                !empty($requestData['expense_id']) || !empty($requestData['nature_of_expense_id']) ||
                !empty($requestData['mis_master_id']) || !empty($requestData['schedule_iii_group_id']) ||
                !empty($requestData['costing_basis_id'])
            )) {
                $allocs = [[
                    'pl_group_id'           => $requestData['pl_group_id'] ?? null,
                    'cost_center_id'        => $requestData['cost_center_id'] ?? null,
                    'expense_id'            => $requestData['expense_id'] ?? ($requestData['nature_of_expense_id'] ?? null),
                    'mis_master_id'         => $requestData['mis_master_id'] ?? null,
                    'schedule_iii_group_id' => $requestData['schedule_iii_group_id'] ?? null,
                    'costing_basis_id'      => $requestData['costing_basis_id'] ?? null,
                    'allocation_percentage' => $requestData['allocation_percentage'] ?? 100.0
                ]];
            }
            $valRes = validateCostCenterAllocations(getDbConnection(), is_array($allocs) ? $allocs : [], [
                'pl_group_id'           => $requestData['pl_group_id'] ?? null,
                'expense_id'            => $requestData['expense_id'] ?? ($requestData['nature_of_expense_id'] ?? null),
                'mis_master_id'         => $requestData['mis_master_id'] ?? null,
                'schedule_iii_group_id' => $requestData['schedule_iii_group_id'] ?? null,
                'costing_basis_id'      => $requestData['costing_basis_id'] ?? null,
                'cust_pdo'              => $custPdo,
                'tb_classification'     => $tbCls,
                'company_code'          => $companyCode,
            ]);
            echo json_encode(array_merge(['success' => true], $valRes));
            break;

        case 'active_split_rules':
            $splitRes = getActiveSplitRules($custPdo, $companyCode, $effectivePeriodId, $effectivePlant !== '' ? $effectivePlant : null);
            echo json_encode($splitRes);
            break;

        case 'map':
        case 'create_mapping':
        case 'update_mapping':
            $canEditApproved = $isPlatform || $isCma || userHasPermission('can_edit', $menuCode, $userId) || userHasPermission('can_edit', 'DATA_MANAGEMENT', $userId);
            $mapPayload = array_merge($requestData, ['company_code' => $companyCode]);
            if (!isset($mapPayload['period_id']) && $effectivePeriodId !== null) {
                $mapPayload['period_id'] = $effectivePeriodId;
            }
            if (!$canEditApproved) {
                $mapPayload['allow_overwrite'] = false;
            }
            $saveRes = saveTrialBalanceAccountMapping($custPdo, $mapPayload, $execContext);
            http_response_code(200);
            echo json_encode(array_merge(['success' => true], $saveRes));
            break;

        case 'bulk_map':
            $items = $requestData['items'] ?? ($requestData['accounts'] ?? []);
            $template = $requestData['template'] ?? $requestData;
            $template['company_code'] = $companyCode;
            if (!isset($template['period_id']) && $effectivePeriodId !== null) {
                $template['period_id'] = $effectivePeriodId;
            }
            $canEditApproved = $isPlatform || $isCma || userHasPermission('can_edit', $menuCode, $userId) || userHasPermission('can_edit', 'DATA_MANAGEMENT', $userId);
            $overwrite = $canEditApproved && (!empty($requestData['overwrite_existing']) || !empty($requestData['allow_overwrite']));
            $bulkRes = bulkSaveTrialBalanceMappings($custPdo, is_array($items) ? $items : [], is_array($template) ? $template : [], $execContext, $overwrite);
            $statusCode = ($bulkRes['failure_count'] > 0 && $bulkRes['success_count'] === 0 && $bulkRes['skipped_count'] === 0) ? 422 : 200;
            http_response_code($statusCode);
            echo json_encode($bulkRes);
            break;

        case 'review':
            $revRes = reviewTrialBalanceMapping($custPdo, array_merge($requestData, ['company_code' => $companyCode]), $execContext);
            echo json_encode($revRes);
            break;

        case 'unmap':
            $accCode = trim((string)($requestData['acc_code'] ?? ''));
            if ($accCode === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ACC_CODE', 'message' => 'Account code (acc_code) is required to unmap.']);
                exit;
            }
            $locCode = $requestData['location_code'] ?? ($requestData['plant_code'] ?? null);
            $delRes = deleteTrialBalanceAccountMapping($custPdo, $companyCode, $accCode, $execContext, $locCode !== null ? (string)$locCode : null);
            echo json_encode(array_merge(['success' => true], $delRes));
            break;

        case 'auto_map_preview':
        case 'auto_map_suggestions':
            $includeAll = !empty($requestData['include_all']);
            $prevRes = previewAutoMapTrialBalanceAccounts($custPdo, $companyCode, $effectivePeriodId, $effectivePlant !== '' ? $effectivePlant : null, $includeAll);
            echo json_encode($prevRes);
            break;

        case 'auto_map':
            $selectedItems = $requestData['selected_items'] ?? ($requestData['items'] ?? []);
            $ctx = array_merge($execContext, ['plant' => $effectivePlant]);
            $autoRes = autoMapTrialBalanceAccounts($custPdo, $companyCode, $effectivePeriodId, $ctx, is_array($selectedItems) ? $selectedItems : []);
            echo json_encode(array_merge(['success' => true], $autoRes));
            break;

        case 'history':
            $accCode = trim((string)($requestData['acc_code'] ?? ''));
            if ($accCode === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ACC_CODE', 'message' => 'Account code (acc_code) is required to view history.']);
                exit;
            }
            $plantCode = isset($requestData['plant']) ? (string)$requestData['plant'] : null;
            $history = getMappingHistory($custPdo, $companyCode, $accCode, $plantCode);
            echo json_encode(['success' => true, 'acc_code' => $accCode, 'history' => $history]);
            break;

        case 'conso_reconciliation':
            $desk = getTrialBalanceMappingDesk($custPdo, [
                'company_code' => $companyCode,
                'period_id'    => $effectivePeriodId,
                'limit'        => 1
            ]);
            echo json_encode([
                'success'              => true,
                'company_code'         => $companyCode,
                'period_id'            => $effectivePeriodId,
                'available_plants'     => $desk['available_plants'] ?? [],
                'conso_reconciliation' => $desk['conso_reconciliation'] ?? ['has_conso' => false]
            ]);
            break;

        case 'downstream_summary':
            $dsRes = getSixMasterDownstreamSummary($custPdo, $companyCode, $effectivePeriodId, $effectivePlant !== '' ? $effectivePlant : null);
            echo json_encode($dsRes);
            break;

        case 'bulk_inline_save':
            $rowsPayload = $requestData['rows'] ?? [];
            if (!is_array($rowsPayload) || empty($rowsPayload)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ROWS', 'message' => 'rows array is required for bulk_inline_save.']);
                exit;
            }
            $res = bulkSaveInlineRowMappings($custPdo, $rowsPayload, $execContext);
            echo json_encode($res);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}'."]);
            break;
    }
} catch (InvalidArgumentException $ve) {
    http_response_code(422);
    $errPayload = [
        'success'    => false,
        'error_code' => 'VALIDATION_FAILED',
        'message'    => $ve->getMessage()
    ];
    if ($ve instanceof MasterValidationException && $ve->field !== '') {
        $errPayload['field'] = $ve->field;
    }
    echo json_encode($errPayload);
} catch (Throwable $e) {
    $msg = $e->getMessage();
    $isPerm = str_contains($msg, '42501') || stripos($msg, 'permission denied') !== false;
    http_response_code(500);
    echo json_encode([
        'success'    => false,
        'error_code' => $isPerm ? 'DB_PERMISSION_DENIED' : 'SERVER_ERROR',
        'message'    => $msg
    ]);
}
