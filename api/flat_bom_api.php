<?php
/**
 * Cost360 - Flat BOM Master REST API Endpoint
 *
 * Actions:
 *   - GET  ?action=options           : Load Plants, DISTINCT Routing Master items, and master suggestions.
 *   - GET  ?action=list              : List Flat BOM records with filters, global search, sort, pagination, KPIs.
 *   - GET  ?action=get               : Fetch single Flat BOM record with audit info.
 *   - POST ?action=create            : Create Flat BOM record (validating Item No against Routing Master & weights).
 *   - POST ?action=update            : Update Flat BOM record.
 *   - POST ?action=delete            : Delete Flat BOM record.
 *   - POST ?action=import_preview    : Validate 13 headers & rows against Routing Master before saving.
 *   - POST ?action=import_commit     : Commit confirmed valid rows transactionally.
 *   - GET  ?action=export_excel      : Export filtered Flat BOM records as .xlsx.
 *   - GET  ?action=download_template : Download empty 13-column .xlsx template (headers only).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/flat_bom.php';

$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));
$isBinaryDownload = in_array($action, ['export_excel', 'download_template'], true);

if (!$isBinaryDownload) {
    header('Content-Type: application/json; charset=utf-8');
}

// 1. Authentication Guard
if (!isLoggedIn()) {
    http_response_code(401);
    if (!$isBinaryDownload) {
        echo json_encode(['success' => false, 'error_code' => 'UNAUTHENTICATED', 'message' => 'Authentication required to access Flat BOM Master API.']);
    } else {
        echo 'Authentication required.';
    }
    exit;
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$menuCode = 'FLAT_BOM_MASTER';

// 2. Resolve Payload & Action
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$inputJson = file_get_contents('php://input');
$jsonBody = [];
if (!empty($inputJson)) {
    $decoded = json_decode($inputJson, true);
    if (is_array($decoded)) $jsonBody = $decoded;
}
$requestData = array_merge($_GET, $_POST, $jsonBody);
if ($action === '' && isset($jsonBody['action'])) {
    $action = strtolower(trim((string)$jsonBody['action']));
}

if ($action === '') {
    if ($httpMethod === 'GET') $action = isset($_GET['id']) ? 'get' : 'list';
    elseif ($httpMethod === 'POST') $action = 'create';
    elseif ($httpMethod === 'PUT' || $httpMethod === 'PATCH') $action = 'update';
    elseif ($httpMethod === 'DELETE') $action = 'delete';
    else $action = 'list';
}

// 3. RBAC Permission Verification
$actionPermissionMap = [
    'options'           => 'can_view',
    'list'              => 'can_view',
    'search'            => 'can_view',
    'get'               => 'can_view',
    'create'            => 'can_create',
    'update'            => 'can_edit',
    'delete'            => 'can_delete',
    'import_preview'    => 'can_create',
    'import_commit'     => 'can_create',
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
            echo json_encode(['success' => false, 'error_code' => 'FORBIDDEN', 'message' => "Access Denied: Your role lacks '{$requiredFlag}' permission for Flat BOM Master."]);
        } else {
            echo 'Access Denied.';
        }
        exit;
    }
}

// 4. Resolve Organizational Context & Dedicated Customer DB Connection
try {
    $ctx = resolveRoutingContext($requestData);
    $customerId = (int)$ctx['customer_id'];

    if ($customerId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error_code' => 'NO_ACTIVE_CUSTOMER', 'message' => 'No active customer organization selected.']);
        exit;
    }

    if (!userCanAccessCustomerDb($userId, $customerId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error_code' => 'TENANT_ISOLATION_VIOLATION', 'message' => "Unauthorized access to Customer ID {$customerId}."]);
        exit;
    }

    $custPdo = getCustomerDbConnection($customerId, $userId);
} catch (Throwable $e) {
    http_response_code(500);
    if (!$isBinaryDownload) {
        echo json_encode(['success' => false, 'error_code' => 'CUSTOMER_DB_CONNECTION_FAILED', 'message' => $e->getMessage()]);
    } else {
        echo 'Database connection error: ' . $e->getMessage();
    }
    exit;
}

// 5. Execute Action
try {
    switch ($action) {
        case 'options':
            $opts = getFlatBomOptions($custPdo, $ctx);
            echo json_encode(array_merge(['success' => true], $opts));
            break;

        case 'list':
        case 'search':
            $res = listFlatBomRecords($custPdo, [
                'plant'        => $requestData['plant'] ?? '',
                'product_type' => $requestData['product_type'] ?? '',
                'item_no'      => $requestData['item_no'] ?? '',
                'item_code'    => $requestData['item_code'] ?? '',
                'search'       => $requestData['search'] ?? '',
                'sort_by'      => $requestData['sort_by'] ?? '',
                'sort_dir'     => $requestData['sort_dir'] ?? 'ASC',
                'page'         => $requestData['page'] ?? 1,
                'limit'        => $requestData['limit'] ?? 25
            ], $ctx);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'get':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Flat BOM ID is required.']);
                exit;
            }
            $row = getFlatBomDetails($custPdo, $id);
            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "Flat BOM record ID {$id} not found."]);
                exit;
            }
            if (!empty($row['company_code']) && !empty($ctx['company_code']) && strcasecmp($row['company_code'], $ctx['company_code']) !== 0) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error_code' => 'ORG_SCOPE_MISMATCH', 'message' => 'Record belongs to another company context.']);
                exit;
            }
            echo json_encode(['success' => true, 'data' => $row]);
            break;

        case 'create':
            $payload = $requestData;
            unset($payload['id']);
            $res = saveFlatBomRecord($custPdo, $payload, $ctx);
            http_response_code(201);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'update':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Flat BOM ID is required for update.']);
                exit;
            }
            $res = saveFlatBomRecord($custPdo, array_merge($requestData, ['id' => $id]), $ctx);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'delete':
            $id = (int)($requestData['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'MISSING_ID', 'message' => 'Flat BOM ID is required for deletion.']);
                exit;
            }
            $res = deleteFlatBomRecord($custPdo, $id, $ctx);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'import_preview':
            $file = $_FILES['file'] ?? ($_FILES['import_file'] ?? null);
            if (!$file || empty($file['tmp_name'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'NO_FILE', 'message' => 'Please select an Excel (.xlsx) or CSV file.']);
                exit;
            }
            if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'UPLOAD_ERROR', 'message' => 'Upload error code: ' . $file['error']]);
                exit;
            }
            $preview = previewFlatBomExcelImport($custPdo, $file['tmp_name'], $file['name'], $ctx);
            echo json_encode(array_merge(['success' => true], $preview));
            break;

        case 'import_commit':
            $rows = $requestData['rows'] ?? [];
            if (!is_array($rows) || empty($rows)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error_code' => 'EMPTY_ROWS', 'message' => 'No validated rows provided for import.']);
                exit;
            }
            $res = commitFlatBomExcelImport($custPdo, $rows, $ctx);
            http_response_code(201);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'download_template':
            $headers = [
                'Plant', 'Item No', 'Item Code', 'Item Description',
                'Product Type', 'Party Name', 'Material Type', 'Job Work',
                'Automotive / Non Automotive', 'RM Rate per KG',
                'Gross Weight', 'Net Weight', 'Scrap Weight',
                'Opening Stock Qty', 'Closing Stock Qty',
                'Domestic Qty', 'Jobwork Qty', 'IUT', 'Tool Sales',
                'Export Qty', 'Scrap Qty', 'Stock Trf Qty',
                'Other Adjustments'
            ];
            $tmpXlsx = buildRoutingXlsxFile($headers, [], 'Flat BOM Template');
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="flat_bom_import_template.xlsx"');
            header('Content-Length: ' . filesize($tmpXlsx));
            readfile($tmpXlsx);
            @unlink($tmpXlsx);
            exit;

        case 'export_excel':
            $exportRows = fetchFlatBomRecordsForExport($custPdo, [
                'plant'        => $requestData['plant'] ?? '',
                'product_type' => $requestData['product_type'] ?? '',
                'item_no'      => $requestData['item_no'] ?? '',
                'item_code'    => $requestData['item_code'] ?? '',
                'search'       => $requestData['search'] ?? '',
                'sort_by'      => $requestData['sort_by'] ?? '',
                'sort_dir'     => $requestData['sort_dir'] ?? 'ASC'
            ], $ctx);

            $headers = [
                'Plant', 'Item No', 'Item Code', 'Item Description',
                'Product Type', 'Party Name', 'Material Type', 'Job Work',
                'Automotive / Non Automotive', 'RM Rate per KG',
                'Gross Weight', 'Net Weight', 'Scrap Weight',
                'Opening Stock Qty', 'Closing Stock Qty',
                'Domestic Qty', 'Jobwork Qty', 'IUT', 'Tool Sales',
                'Export Qty', 'Scrap Qty', 'Stock Trf Qty',
                'Total Qty', 'Other Adjustments', 'Production (Derived)'
            ];
            $sheetData = [];
            foreach ($exportRows as $r) {
                $sheetData[] = [
                    $r['plant'] ?? '',
                    $r['item_no'] ?? '',
                    $r['item_code'] ?? '',
                    $r['item_desc'] ?? '',
                    $r['product_type'] ?? '',
                    $r['party_name'] ?? '',
                    $r['material_type'] ?? '',
                    $r['job_work'] ?? '',
                    $r['automotive_non_automotive'] ?? '',
                    ($r['rm_rate_per_kg'] !== null && $r['rm_rate_per_kg'] !== '') ? (float)$r['rm_rate_per_kg'] : '',
                    ($r['gross_weight'] !== null && $r['gross_weight'] !== '') ? (float)$r['gross_weight'] : '',
                    ($r['net_weight'] !== null && $r['net_weight'] !== '') ? (float)$r['net_weight'] : '',
                    ($r['scrap_weight'] !== null && $r['scrap_weight'] !== '') ? (float)$r['scrap_weight'] : '',
                    ($r['opening_stock_qty'] !== null && $r['opening_stock_qty'] !== '') ? (float)$r['opening_stock_qty'] : '',
                    ($r['closing_stock_qty'] !== null && $r['closing_stock_qty'] !== '') ? (float)$r['closing_stock_qty'] : '',
                    ($r['domestic_qty'] !== null && $r['domestic_qty'] !== '') ? (float)$r['domestic_qty'] : '',
                    ($r['jobwork_qty'] !== null && $r['jobwork_qty'] !== '') ? (float)$r['jobwork_qty'] : '',
                    ($r['iut_qty'] !== null && $r['iut_qty'] !== '') ? (float)$r['iut_qty'] : '',
                    ($r['tool_sales_qty'] !== null && $r['tool_sales_qty'] !== '') ? (float)$r['tool_sales_qty'] : '',
                    ($r['export_qty'] !== null && $r['export_qty'] !== '') ? (float)$r['export_qty'] : '',
                    ($r['scrap_qty'] !== null && $r['scrap_qty'] !== '') ? (float)$r['scrap_qty'] : '',
                    ($r['stock_trf_qty'] !== null && $r['stock_trf_qty'] !== '') ? (float)$r['stock_trf_qty'] : '',
                    ($r['total_qty'] !== null && $r['total_qty'] !== '') ? (float)$r['total_qty'] : 0,
                    ($r['other_adjustments'] !== null && $r['other_adjustments'] !== '') ? (float)$r['other_adjustments'] : '',
                    ($r['production_derived'] !== null && $r['production_derived'] !== '') ? (float)$r['production_derived'] : 0
                ];
            }

            $tmpXlsx = buildRoutingXlsxFile($headers, $sheetData, 'Flat BOM Master');
            $filename = 'flat_bom_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $ctx['company_code'] ?: 'export') . '_' . date('Ymd_His') . '.xlsx';
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($tmpXlsx));
            readfile($tmpXlsx);
            @unlink($tmpXlsx);
            exit;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error_code' => 'UNKNOWN_ACTION', 'message' => "Unknown action '{$action}'."]);
            break;
    }
} catch (InvalidArgumentException $ve) {
    http_response_code(422);
    if (!$isBinaryDownload) echo json_encode(['success' => false, 'error_code' => 'VALIDATION_FAILED', 'message' => $ve->getMessage()]);
    else echo $ve->getMessage();
} catch (Throwable $e) {
    http_response_code(500);
    if (!$isBinaryDownload) echo json_encode(['success' => false, 'error_code' => 'SERVER_ERROR', 'message' => $e->getMessage()]);
    else echo 'Server Error: ' . $e->getMessage();
}
