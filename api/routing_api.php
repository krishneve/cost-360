<?php
/**
 * Cost360 - Routing Master REST API Endpoint
 *
 * Actions:
 *   - GET  ?action=options           : Load Location, Product, Item, Plant options for active Company/Division context.
 *   - GET  ?action=list              : List routing operations scoped to active context + filters + global search.
 *   - GET  ?action=get               : Fetch complete routing & audit details for an item.
 *   - POST ?action=create            : Create item routing with multiple operations (transactional).
 *   - POST ?action=update            : Update item routing bundle (transactional).
 *   - POST ?action=update_single     : Update an individual routing operation row.
 *   - POST ?action=delete            : Delete a single operation or complete item routing.
 *   - POST ?action=import_preview    : Parse & validate uploaded .xlsx/.csv file for preview before import.
 *   - POST ?action=import_commit     : Commit user-confirmed valid rows transactionally.
 *   - GET  ?action=export_excel      : Export filtered routing records to .xlsx.
 *   - GET  ?action=download_template : Download empty .xlsx import template (headers only).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/routing_master.php';

$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));
$isBinaryDownload = in_array($action, ['export_excel', 'download_template'], true);

if (!$isBinaryDownload) {
    header('Content-Type: application/json; charset=utf-8');
}

// 1. Authentication Guard
if (!isLoggedIn()) {
    http_response_code(401);
    if (!$isBinaryDownload) {
        echo json_encode([
            'success'    => false,
            'error_code' => 'UNAUTHENTICATED',
            'message'    => 'Authentication required to access Routing Master API.'
        ]);
    } else {
        echo 'Authentication required.';
    }
    exit;
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$menuCode = 'ROUTING_MASTER';

// 2. Resolve HTTP Method, Action, and Payload
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$inputJson = file_get_contents('php://input');
$jsonBody = [];
if (!empty($inputJson)) {
    $decoded = json_decode($inputJson, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}
$requestData = array_merge($_GET, $_POST, $jsonBody);
if ($action === '' && isset($jsonBody['action'])) {
    $action = strtolower(trim((string)$jsonBody['action']));
}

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

// 3. RBAC Permission Verification
$actionPermissionMap = [
    'options'           => 'can_view',
    'list'              => 'can_view',
    'search'            => 'can_view',
    'get'               => 'can_view',
    'create'            => 'can_create',
    'update'            => 'can_edit',
    'update_single'     => 'can_edit',
    'delete'            => 'can_delete',
    'import_preview'    => 'can_create',
    'import_commit'     => 'can_create',
    'labour_hours'      => 'can_view',
    'download_template' => 'can_view',
    'export_excel'      => 'can_export'
];

$requiredFlag = $actionPermissionMap[$action] ?? 'can_view';
$isPlatform = isPlatformAdmin($userId);
$isCma = isCmaAdmin($userId);

if (!$isPlatform && !$isCma) {
    $hasPerm = userHasPermission($requiredFlag, $menuCode, $userId)
        || userHasPermission($requiredFlag, 'MASTER_MANAGEMENT', $userId)
        || ($action === 'export_excel' && userHasPermission('can_view', $menuCode, $userId));

    if (!$hasPerm) {
        http_response_code(403);
        if (!$isBinaryDownload) {
            echo json_encode([
                'success'       => false,
                'error_code'    => 'FORBIDDEN',
                'required_flag' => $requiredFlag,
                'menu_code'     => $menuCode,
                'message'       => "Access Denied: Your role lacks '{$requiredFlag}' permission for Routing Master."
            ]);
        } else {
            echo 'Access Denied.';
        }
        exit;
    }
}

// 4. Resolve Active Organizational Context & Dedicated Customer DB Connection
try {
    $ctx = resolveRoutingContext($requestData);
    $customerId = (int)$ctx['customer_id'];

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
            'message'    => "Security Check Failed: You are not authorized to access Customer ID {$customerId}."
        ]);
        exit;
    }

    $custPdo = getCustomerDbConnection($customerId, $userId);
} catch (Throwable $e) {
    http_response_code(500);
    if (!$isBinaryDownload) {
        echo json_encode([
            'success'    => false,
            'error_code' => 'CUSTOMER_DB_CONNECTION_FAILED',
            'message'    => $e->getMessage()
        ]);
    } else {
        echo 'Database connection error: ' . $e->getMessage();
    }
    exit;
}

// 5. Execute Requested Action
try {
    switch ($action) {
        case 'options':
            $opts = getRoutingDropdownOptions($custPdo, $ctx);
            echo json_encode(array_merge(['success' => true], $opts));
            break;

        case 'list':
        case 'search':
            $res = listRoutingRecords($custPdo, [
                'location_code' => $requestData['location_code'] ?? '',
                'product_code'  => $requestData['product_code'] ?? '',
                'item_code'     => $requestData['item_code'] ?? '',
                'search'        => $requestData['search'] ?? '',
                'sort_by'       => $requestData['sort_by'] ?? '',
                'sort_dir'      => $requestData['sort_dir'] ?? 'ASC',
                'page'          => $requestData['page'] ?? 1,
                'limit'         => $requestData['limit'] ?? 25
            ], $ctx);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'get':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Routing record ID is required.']);
                exit;
            }
            $details = getRoutingDetails($custPdo, $id);
            if (!$details) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Routing record ID {$id} not found."]);
                exit;
            }
            if (!empty($details['anchor']['company_code']) && !empty($ctx['company_code'])
                && strcasecmp($details['anchor']['company_code'], $ctx['company_code']) !== 0) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error_code' => 'ORG_SCOPE_MISMATCH', 'message' => 'Record belongs to another company context.']);
                exit;
            }
            echo json_encode(['success' => true, 'data' => $details]);
            break;

        case 'create':
            $payload = $requestData;
            $payload['mode'] = 'create';
            $saveRes = saveRoutingBundle($custPdo, $payload, $ctx);
            http_response_code(201);
            echo json_encode(array_merge(['success' => true], $saveRes));
            break;

        case 'update':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Routing record ID is required for update.']);
                exit;
            }
            $payload = $requestData;
            $payload['id'] = $id;
            $payload['mode'] = 'update';
            $saveRes = saveRoutingBundle($custPdo, $payload, $ctx);
            echo json_encode(array_merge(['success' => true], $saveRes));
            break;

        case 'update_single':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Routing operation ID is required for update.']);
                exit;
            }
            $saveRes = updateSingleRoutingOperation($custPdo, $id, $requestData, $ctx);
            echo json_encode(array_merge(['success' => true], $saveRes));
            break;

        case 'delete':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Routing record ID is required for deletion.']);
                exit;
            }
            $scope = strtolower(trim((string)($requestData['scope'] ?? 'single')));
            if (!in_array($scope, ['single', 'item'], true)) {
                $scope = 'single';
            }
            $delRes = deleteRoutingRecord($custPdo, $id, $scope, $ctx);
            echo json_encode(array_merge(['success' => true], $delRes));
            break;

        case 'import_preview':
            $file = $_FILES['file'] ?? ($_FILES['import_file'] ?? null);
            if (!$file || empty($file['tmp_name'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'NO_FILE', 'message' => 'Please select an Excel (.xlsx) or CSV file to upload.']);
                exit;
            }
            if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'UPLOAD_ERROR', 'message' => 'File upload failed with error code ' . $file['error']]);
                exit;
            }
            $opTimeUnit = (string)($requestData['op_time_unit'] ?? '');
            $preview = previewRoutingExcelImport($custPdo, $file['tmp_name'], $file['name'], $ctx, $opTimeUnit);
            echo json_encode(array_merge(['success' => true], $preview));
            break;

        case 'import_commit':
            $rows = $requestData['rows'] ?? [];
            if (!is_array($rows) || empty($rows)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => 'No validated rows provided for import.']);
                exit;
            }
            $opTimeUnit = (string)($requestData['op_time_unit'] ?? '');
            $importRes = commitRoutingExcelImport($custPdo, $rows, $ctx, $opTimeUnit);
            http_response_code(201);
            echo json_encode(array_merge(['success' => true], $importRes));
            break;

        case 'labour_hours':
            $qtyRaw = $requestData['quantity'] ?? 1;
            if (!is_numeric($qtyRaw) || (float)$qtyRaw < 0) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error_code' => 'INVALID_QUANTITY', 'message' => 'Quantity must be a valid non-negative number.']);
                exit;
            }
            $opFactor = isset($requestData['operator_factor']) && $requestData['operator_factor'] !== ''
                ? (float)$requestData['operator_factor']
                : null;
            $calc = calculateRoutingHoursForSalesQuantity($custPdo, [
                'location_code' => $requestData['location_code'] ?? '',
                'plant_name'    => $requestData['plant_name'] ?? '',
                'product_code'  => $requestData['product_code'] ?? '',
                'item_no'       => $requestData['item_no'] ?? '',
                'item_code'     => $requestData['item_code'] ?? ''
            ], (float)$qtyRaw, $ctx, $opFactor);
            echo json_encode(array_merge(['success' => true], $calc));
            break;

        case 'download_template':
            $headers = ['Location Code', 'Product Code', 'ItemNo', 'ItemCode', 'ItemDesc', 'OPNo', 'OPName', 'OPTime', 'Plant Name'];
            $tmpXlsx = buildRoutingXlsxFile($headers, [], 'Routing Import Template');
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="routing_master_import_template.xlsx"');
            header('Content-Length: ' . filesize($tmpXlsx));
            readfile($tmpXlsx);
            @unlink($tmpXlsx);
            exit;

        case 'export_excel':
            $exportRows = fetchRoutingRecordsForExport($custPdo, [
                'location_code' => $requestData['location_code'] ?? '',
                'product_code'  => $requestData['product_code'] ?? '',
                'item_code'     => $requestData['item_code'] ?? '',
                'search'        => $requestData['search'] ?? '',
                'sort_by'       => $requestData['sort_by'] ?? '',
                'sort_dir'      => $requestData['sort_dir'] ?? 'ASC'
            ], $ctx);

            $headers = [
                'Company Code', 'Division Code', 'Location Code', 'Product Code',
                'Item No', 'Item Code', 'Item Description', 'OP No', 'Operation Name',
                'OP Time', 'OP Time Unit', 'OP Time (Hours)', 'Plant Name', 'Created At', 'Modified At'
            ];
            $sheetData = [];
            foreach ($exportRows as $r) {
                $sheetData[] = [
                    $r['company_code'] ?? '',
                    $r['division_code'] ?? '',
                    $r['location_code'] ?? '',
                    $r['product_code'] ?? '',
                    $r['item_no'] ?? '',
                    $r['item_code'] ?? '',
                    $r['item_desc'] ?? '',
                    $r['op_no'] !== null && $r['op_no'] !== '' ? (int)$r['op_no'] : '',
                    $r['op_name'] ?? '',
                    ($r['op_time'] !== null && $r['op_time'] !== '') ? (float)$r['op_time'] : '',
                    $r['op_time_unit'] ?? '',
                    ($r['op_time_hours'] !== null && $r['op_time_hours'] !== '') ? (float)$r['op_time_hours'] : '',
                    $r['plant_name'] ?? '',
                    $r['created_at'] ?? '',
                    $r['modified_at'] ?? ''
                ];
            }

            $tmpXlsx = buildRoutingXlsxFile($headers, $sheetData, 'Routing Master');
            $filename = 'routing_master_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $ctx['company_code'] ?: 'export') . '_' . date('Ymd_His') . '.xlsx';
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($tmpXlsx));
            readfile($tmpXlsx);
            @unlink($tmpXlsx);
            exit;

        default:
            http_response_code(400);
            echo json_encode([
                'success'    => false,
                'error_code' => 'UNKNOWN_ACTION',
                'message'    => "Unknown action '{$action}' for Routing Master API."
            ]);
            break;
    }
} catch (InvalidArgumentException $ve) {
    http_response_code(422);
    if (!$isBinaryDownload) {
        echo json_encode(['success' => false, 'error_code' => 'VALIDATION_FAILED', 'message' => $ve->getMessage()]);
    } else {
        echo $ve->getMessage();
    }
} catch (Throwable $e) {
    http_response_code(500);
    if (!$isBinaryDownload) {
        echo json_encode(['success' => false, 'error_code' => 'SERVER_ERROR', 'message' => $e->getMessage()]);
    } else {
        echo 'Server Error: ' . $e->getMessage();
    }
}
