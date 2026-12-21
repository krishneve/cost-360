<?php
/**
 * COST360 - Shared REST API Controller for Phase 1 Classification Masters
 * Invoked by the three independent endpoints:
 *   - api/mis_master_api.php
 *   - api/schedule_iii_group_master_api.php
 *   - api/costing_basis_master_api.php
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/classification_masters.php';

function handleClassificationMasterApiRequest(string $masterKey): void {
    header('Content-Type: application/json; charset=utf-8');

    // 1. Authentication Guard
    if (!isLoggedIn()) {
        http_response_code(401);
        echo json_encode([
            'success'    => false,
            'error_code' => 'UNAUTHENTICATED',
            'message'    => 'Authentication required to access Master Management APIs.',
        ]);
        return;
    }

    $currentUser = getAuthUser();
    $userId = (int)($currentUser['user_id'] ?? 0);
    $cfg = getClassificationMasterConfig($masterKey);
    $menuCode = $cfg['menu_code'];

    // 2. Resolve HTTP Method & Action
    $httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $inputRaw = file_get_contents('php://input');
    $jsonBody = [];
    if ($inputRaw !== false && trim($inputRaw) !== '') {
        $decoded = json_decode($inputRaw, true);
        if (is_array($decoded)) {
            $jsonBody = $decoded;
        }
    }

    $requestData = array_merge($_GET, $_POST, $jsonBody);
    $action = strtolower(trim((string)($requestData['action'] ?? '')));

    if ($action === '') {
        if ($httpMethod === 'GET') {
            $action = isset($requestData['id']) ? 'get' : 'list';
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
        'list'        => 'can_view',
        'get'         => 'can_view',
        'roots'       => 'can_view',
        'children'    => 'can_view',
        'descendants' => 'can_view',
        'tree'        => 'can_view',
        'hierarchy'   => 'can_view',
        'active'      => 'can_view',
        'meta'        => 'can_view',
        'create'      => 'can_create',
        'update'      => 'can_edit',
        'delete'      => 'can_delete',
    ];

    if (!isset($actionPermissionMap[$action])) {
        http_response_code(400);
        echo json_encode([
            'success'    => false,
            'error_code' => 'INVALID_ACTION',
            'message'    => "Unsupported action '{$action}'.",
        ]);
        return;
    }

    $requiredFlag = $actionPermissionMap[$action];
    $isPlatform = isPlatformAdmin($userId);
    $isCma = isCmaAdmin($userId);

    if (!$isPlatform && !$isCma) {
        $allowed = userHasPermission($requiredFlag, $menuCode, $userId)
            || userHasPermission($requiredFlag, 'MASTER_MANAGEMENT', $userId)
            || userHasPermission($requiredFlag, 'DATA_MANAGEMENT', $userId);
        if (!$allowed) {
            http_response_code(403);
            echo json_encode([
                'success'       => false,
                'error_code'    => 'FORBIDDEN',
                'required_flag' => $requiredFlag,
                'menu_code'     => $menuCode,
                'message'       => "Access Denied: Your role lacks '{$requiredFlag}' permission for {$cfg['label']}.",
            ]);
            return;
        }
    }

    // 4. Resolve Global DB Connection & Execution Context (Global Masters reside centrally in cost360-neon-local)
    $execContext = resolveMasterExecutionContext([]);
    $customerId = (int)($execContext['customer_id'] ?? 0);
    $companyCode = trim((string)($execContext['company_code'] ?? ''));
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
        $execContext['company_code'] = $companyCode;
    }

    if (!$isPlatform && $customerId > 0 && !userCanAccessCustomerDb($userId, $customerId)) {
        http_response_code(403);
        echo json_encode([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => "Unauthorized access to Customer ID {$customerId} scope.",
        ]);
        return;
    }

    try {
        $globalPdo = getDbConnection();
        ensureClassificationMastersTablesExist($globalPdo);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success'    => false,
            'error_code' => 'GLOBAL_DB_CONNECTION_FAILED',
            'message'    => 'Unable to connect to Global Database.',
        ]);
        return;
    }

    // Sanitize payload: never trust audit or tenant fields from frontend
    $sanitizedPayload = $requestData;
    foreach (['customer_id', 'company_code', 'user_id', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at'] as $protectedKey) {
        unset($sanitizedPayload[$protectedKey]);
    }

    // 5. Execute Action
    try {
        switch ($action) {
            case 'meta':
                echo json_encode([
                    'success' => true,
                    'message' => "{$cfg['label']} metadata retrieved.",
                    'data'    => [
                        'master' => $masterKey,
                        'label'  => $cfg['label'],
                        'table'  => $cfg['table'],
                        'enums'  => $cfg['enums'],
                    ],
                ]);
                return;

            case 'get':
                $id = isset($requestData['id']) ? (int)$requestData['id'] : 0;
                if ($id <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'Valid record id is required.']);
                    return;
                }
                $row = getClassificationRecord($globalPdo, $masterKey, $id, $companyCode);
                if (!$row) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => "{$cfg['label']} record ID {$id} not found."]);
                    return;
                }
                echo json_encode(['success' => true, 'message' => "{$cfg['label']} record retrieved.", 'data' => $row]);
                return;

            case 'list':
                $filters = $requestData;
                $filters['company_code'] = $companyCode;
                $res = listClassificationRecords($globalPdo, $masterKey, $filters);
                echo json_encode([
                    'success'    => true,
                    'message'    => "{$cfg['label']} records retrieved.",
                    'data'       => $res['items'],
                    'pagination' => $res['pagination'],
                ]);
                return;

            case 'roots':
                $filters = $requestData;
                $filters['company_code'] = $companyCode;
                $filters['parent_id'] = null;
                $res = listClassificationRecords($globalPdo, $masterKey, $filters);
                echo json_encode([
                    'success'    => true,
                    'message'    => "{$cfg['label']} root groups retrieved.",
                    'data'       => $res['items'],
                    'pagination' => $res['pagination'],
                ]);
                return;

            case 'children':
                $pid = isset($requestData['parent_id']) ? (int)$requestData['parent_id'] : (isset($requestData['id']) ? (int)$requestData['id'] : 0);
                if ($pid <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'INVALID_PARENT_ID', 'message' => 'Valid parent_id is required.']);
                    return;
                }
                $filters = $requestData;
                $filters['company_code'] = $companyCode;
                $filters['parent_id'] = $pid;
                $res = listClassificationRecords($globalPdo, $masterKey, $filters);
                echo json_encode([
                    'success'    => true,
                    'message'    => "{$cfg['label']} child groups retrieved.",
                    'data'       => $res['items'],
                    'pagination' => $res['pagination'],
                ]);
                return;

            case 'descendants':
                $pid = isset($requestData['id']) ? (int)$requestData['id'] : (isset($requestData['parent_id']) ? (int)$requestData['parent_id'] : 0);
                if ($pid <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'Valid group id is required.']);
                    return;
                }
                $desc = getClassificationDescendants($globalPdo, $masterKey, $pid, $companyCode);
                echo json_encode([
                    'success' => true,
                    'message' => "{$cfg['label']} descendants retrieved.",
                    'data'    => $desc,
                ]);
                return;

            case 'tree':
            case 'hierarchy':
                $filters = $requestData;
                $filters['company_code'] = $companyCode;
                $tree = getClassificationHierarchy($globalPdo, $masterKey, $filters);
                echo json_encode([
                    'success' => true,
                    'message' => "{$cfg['label']} hierarchy retrieved.",
                    'data'    => $tree,
                ]);
                return;

            case 'active':
                $filters = $requestData;
                $filters['company_code'] = $companyCode;
                $filters['is_active'] = true;
                $res = listClassificationRecords($globalPdo, $masterKey, $filters);
                echo json_encode([
                    'success'    => true,
                    'message'    => "Active {$cfg['label']} records retrieved.",
                    'data'       => $res['items'],
                    'pagination' => $res['pagination'],
                ]);
                return;

            case 'create':
                unset($sanitizedPayload['id']);
                $res = saveClassificationRecord($globalPdo, $masterKey, $sanitizedPayload, $execContext);
                http_response_code($res['status_code'] ?? ($res['ok'] ? 201 : 422));
                echo json_encode([
                    'success' => $res['ok'],
                    'message' => $res['message'],
                    'data'    => $res['data'] ?? null,
                    'errors'  => $res['errors'] ?? null,
                ]);
                return;

            case 'update':
                $id = isset($requestData['id']) ? (int)$requestData['id'] : 0;
                if ($id <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'Valid record id is required for update.']);
                    return;
                }
                $sanitizedPayload['id'] = $id;
                $res = saveClassificationRecord($globalPdo, $masterKey, $sanitizedPayload, $execContext);
                http_response_code($res['status_code'] ?? ($res['ok'] ? 200 : 422));
                echo json_encode([
                    'success'           => $res['ok'],
                    'message'           => $res['message'],
                    'affected_mappings' => $res['affected_mappings'] ?? 0,
                    'warning'           => $res['warning'] ?? null,
                    'data'              => $res['data'] ?? null,
                    'errors'            => $res['errors'] ?? null,
                ]);
                return;

            case 'delete':
                $id = isset($requestData['id']) ? (int)$requestData['id'] : 0;
                if ($id <= 0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'Valid record id is required for delete.']);
                    return;
                }
                $res = softDeleteClassificationRecord($globalPdo, $masterKey, $id, $execContext);
                http_response_code($res['status_code'] ?? ($res['ok'] ? 200 : 422));
                echo json_encode([
                    'success' => $res['ok'],
                    'message' => $res['message'],
                    'data'    => $res['data'] ?? null,
                ]);
                return;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success'    => false,
            'error_code' => 'INTERNAL_ERROR',
            'message'    => 'Unexpected server error processing request.',
        ]);
    }
}
