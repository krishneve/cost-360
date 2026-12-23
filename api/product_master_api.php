<?php
/**
 * Cost360 - Product Master REST API (Phase 3)
 *
 * Customer-specific backend API for `public.product_master` inside the
 * currently selected customer's dedicated PostgreSQL database.
 *
 * Supported Operations:
 *   - GET    ?action=list     (default) List with pagination, search, grade/uom filters & allowlisted sorting
 *   - GET    ?action=get&id=  Fetch one product record by ID
 *   - GET    ?action=filters  Distinct non-empty grade & uom filter values for the active customer
 *   - POST   ?action=create   (or POST with no action) Create product in active customer DB
 *   - PUT/PATCH (or POST ?action=update) Update product by ID (preserves created_by/created_at)
 *   - DELETE Rejected with 405 DELETE_NOT_SUPPORTED (`public.product_master` has no soft-delete column)
 *
 * Confirmed Business Mapping:
 *   - Product Code     -> product_code    (VARCHAR(100), required, UNIQUE per customer)
 *   - Product Name     -> product_name    (TEXT, required)
 *   - Part No          -> part_no         (VARCHAR(100), optional, NULL when empty)
 *   - UOM              -> uom             (VARCHAR(30), optional, NULL when empty)
 *   - Grade            -> grade           (VARCHAR(50), optional, NULL when empty)
 *   - Weight (Net Wt)  -> net_weight_kg   (NUMERIC(12,4), optional, non-negative, NULL when empty)
 *   - Pour Weight      -> pour_weight_kg  (NUMERIC(12,4), optional, non-negative, NULL when empty)
 *   - Scrap Weight     -> scrap_weight    (NUMERIC(12,4), optional, independent input, non-negative, NULL when empty)
 *   - Standard Yield % -> std_yield_pct   (NUMERIC(8,2), optional, non-negative, NULL when empty; no auto-calc)
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$pmApiResponseSent = false;

function pmApiRespond(array $payload, int $statusCode = 200): void {
    global $pmApiResponseSent;
    $pmApiResponseSent = true;
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

register_shutdown_function(static function (): void {
    global $pmApiResponseSent;
    if ($pmApiResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("product_master_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        pmApiRespond([
            'success'    => false,
            'error_code' => 'SERVER_ERROR',
            'message'    => 'An unexpected server error occurred while processing the Product Master request.',
        ], 500);
    }
});

/**
 * Escapes LIKE/ILIKE wildcard characters using '!' so PDO native prepared
 * statements (ATTR_EMULATE_PREPARES=false) never misparse a closing quote.
 */
function pmApiEscapeLike(string $value): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Parses and validates an optional string column.
 * Empty/whitespace-only values become NULL (never coerced).
 */
function pmApiValidateOptionalString(array $input, string $field, string $label, int $maxLen, array &$errors): ?string {
    if (!array_key_exists($field, $input) || $input[$field] === null) {
        return null;
    }
    $raw = $input[$field];
    if (is_array($raw) || is_object($raw) || is_bool($raw)) {
        $errors[$field] = "{$label} must be a text value.";
        return null;
    }
    $val = trim((string)$raw);
    if ($val === '') {
        return null;
    }
    if (mb_strlen($val, 'UTF-8') > $maxLen) {
        $errors[$field] = "{$label} cannot exceed {$maxLen} characters.";
        return null;
    }
    return $val;
}

/**
 * Parses and validates an optional non-negative NUMERIC(precision, scale) column.
 * Empty/whitespace-only values remain NULL (never coerced to 0).
 */
function pmApiValidateOptionalNumeric(
    array $input,
    string $field,
    string $label,
    int $precision,
    int $scale,
    array &$errors
): ?string {
    if (!array_key_exists($field, $input) || $input[$field] === null) {
        return null;
    }
    $raw = $input[$field];
    if (is_bool($raw) || is_array($raw) || is_object($raw)) {
        $errors[$field] = "{$label} must be a valid number.";
        return null;
    }
    $str = trim((string)$raw);
    if ($str === '') {
        return null;
    }
    // Reject scientific notation, NaN, INF, commas, letters, or negative sign
    if (!preg_match('/^\d+(\.\d+)?$/', $str)) {
        if (preg_match('/^-\d+(\.\d+)?$/', $str)) {
            $errors[$field] = "{$label} cannot be negative.";
        } else {
            $errors[$field] = "{$label} must be a valid non-negative decimal number.";
        }
        return null;
    }

    $parts = explode('.', $str, 2);
    $intPart = ltrim($parts[0], '0');
    if ($intPart === '') {
        $intPart = '0';
    }
    $fracPart = $parts[1] ?? '';
    $maxIntDigits = $precision - $scale;

    if (strlen($intPart) > $maxIntDigits) {
        $errors[$field] = "{$label} exceeds maximum allowed precision (NUMERIC({$precision},{$scale})).";
        return null;
    }
    // Reject excessive fractional digits instead of silently rounding
    if (strlen($fracPart) > $scale) {
        $trimmedFrac = rtrim($fracPart, '0');
        if (strlen($trimmedFrac) > $scale) {
            $errors[$field] = "{$label} allows at most {$scale} decimal place(s).";
            return null;
        }
        $fracPart = $trimmedFrac;
    }

    return $fracPart === '' ? $intPart : ($intPart . '.' . $fracPart);
}

/**
 * Validates all confirmed Product Master business fields for create/update.
 * Does NOT auto-calculate scrap_weight or silently substitute 0 for NULL.
 */
function pmApiValidatePayload(array $input, bool $isUpdate = false, ?array $existing = null): array {
    $errors = [];

    // Helper: on update, allow omitted fields to keep their existing value
    $resolveInput = static function (string $field) use ($input, $isUpdate, $existing): array {
        if ($isUpdate && !array_key_exists($field, $input) && $existing !== null) {
            return [$field => $existing[$field]];
        }
        return $input;
    };

    // 1. product_code (required, VARCHAR(100), trimmed)
    $codeSource = $resolveInput('product_code');
    $productCode = null;
    if (!array_key_exists('product_code', $codeSource) || $codeSource['product_code'] === null) {
        $errors['product_code'] = 'Product Code is required.';
    } elseif (is_array($codeSource['product_code']) || is_object($codeSource['product_code']) || is_bool($codeSource['product_code'])) {
        $errors['product_code'] = 'Product Code must be a text value.';
    } else {
        $productCode = trim((string)$codeSource['product_code']);
        if ($productCode === '') {
            $errors['product_code'] = 'Product Code is required.';
        } elseif (mb_strlen($productCode, 'UTF-8') > 100) {
            $errors['product_code'] = 'Product Code cannot exceed 100 characters.';
        }
    }

    // 2. product_name (required, TEXT, trimmed)
    $nameSource = $resolveInput('product_name');
    $productName = null;
    if (!array_key_exists('product_name', $nameSource) || $nameSource['product_name'] === null) {
        $errors['product_name'] = 'Product Name is required.';
    } elseif (is_array($nameSource['product_name']) || is_object($nameSource['product_name']) || is_bool($nameSource['product_name'])) {
        $errors['product_name'] = 'Product Name must be a text value.';
    } else {
        $productName = trim((string)$nameSource['product_name']);
        if ($productName === '') {
            $errors['product_name'] = 'Product Name is required.';
        }
    }

    // 3. Optional text fields
    $partNo = pmApiValidateOptionalString($resolveInput('part_no'), 'part_no', 'Part No', 100, $errors);
    $uom    = pmApiValidateOptionalString($resolveInput('uom'), 'uom', 'UOM', 30, $errors);
    $grade  = pmApiValidateOptionalString($resolveInput('grade'), 'grade', 'Grade', 50, $errors);

    // 4. Optional numeric weight & yield fields (NULL preserved; no auto-calc)
    $netWeightKg  = pmApiValidateOptionalNumeric($resolveInput('net_weight_kg'), 'net_weight_kg', 'Weight (net_weight_kg)', 12, 4, $errors);
    $pourWeightKg = pmApiValidateOptionalNumeric($resolveInput('pour_weight_kg'), 'pour_weight_kg', 'Pour Weight (pour_weight_kg)', 12, 4, $errors);
    $scrapWeight  = pmApiValidateOptionalNumeric($resolveInput('scrap_weight'), 'scrap_weight', 'Scrap Weight (scrap_weight)', 12, 4, $errors);
    $stdYieldPct  = pmApiValidateOptionalNumeric($resolveInput('std_yield_pct'), 'std_yield_pct', 'Standard Yield % (std_yield_pct)', 8, 2, $errors);
    if ($stdYieldPct !== null && !isset($errors['std_yield_pct']) && (float)$stdYieldPct > 100.0) {
        $errors['std_yield_pct'] = 'Standard Yield % must be between 0 and 100.';
    }

    // Reject duplicate/ambiguous `weight` field if submitted directly
    if (array_key_exists('weight', $input)) {
        $errors['weight'] = "Field 'weight' is not supported; use 'net_weight_kg' for Weight.";
    }

    if (!empty($errors)) {
        return ['valid' => false, 'errors' => $errors];
    }

    return [
        'valid' => true,
        'data'  => [
            'product_code'   => $productCode,
            'product_name'   => $productName,
            'part_no'        => $partNo,
            'uom'            => $uom,
            'grade'          => $grade,
            'net_weight_kg'  => $netWeightKg,
            'pour_weight_kg' => $pourWeightKg,
            'scrap_weight'   => $scrapWeight,
            'std_yield_pct'  => $stdYieldPct,
        ],
    ];
}

/**
 * Formats a product_master DB row for consistent API output.
 */
function pmApiFormatRow(array $row): array {
    return [
        'id'             => (int)$row['id'],
        'product_code'   => $row['product_code'],
        'product_name'   => $row['product_name'],
        'part_no'        => $row['part_no'],
        'uom'            => $row['uom'],
        'grade'          => $row['grade'],
        'net_weight_kg'  => $row['net_weight_kg'] !== null ? (string)$row['net_weight_kg'] : null,
        'pour_weight_kg' => $row['pour_weight_kg'] !== null ? (string)$row['pour_weight_kg'] : null,
        'scrap_weight'   => $row['scrap_weight'] !== null ? (string)$row['scrap_weight'] : null,
        'std_yield_pct'  => $row['std_yield_pct'] !== null ? (string)$row['std_yield_pct'] : null,
        'created_by'     => $row['created_by'] !== null ? (int)$row['created_by'] : null,
        'created_at'     => $row['created_at'],
        'updated_by'     => $row['updated_by'] !== null ? (int)$row['updated_by'] : null,
        'updated_at'     => $row['updated_at'],
    ];
}

/**
 * Logs Product Master mutation events to the central platform audit tables
 * (mirroring config/masters.php `logMasterAudit()`).
 */
function pmApiLogAudit(
    int $userId,
    string $username,
    int $customerId,
    string $action,
    ?int $recordId,
    ?array $oldValue,
    ?array $newValue,
    string $status = 'Success',
    ?string $reason = null
): void {
    try {
        $globalPdo = getDbConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $detailPayload = [
            'customer_id'  => $customerId > 0 ? $customerId : null,
            'product_code' => $newValue['product_code'] ?? ($oldValue['product_code'] ?? null),
            'old_value'    => $oldValue,
            'new_value'    => $newValue,
        ];
        if ($reason !== null && $reason !== '') {
            $detailPayload['reason'] = $reason;
        }
        $details = json_encode($detailPayload, JSON_UNESCAPED_UNICODE);

        $stmt = $globalPdo->prepare("
            INSERT INTO public.audit_logs (user_id, username, action, module, entity_type, entity_id, status, details, ip_address)
            VALUES (:uid, :uname, :action, 'Product Master', 'product_master', :eid, :status, :details, :ip)
        ");
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':uname', $username, PDO::PARAM_STR);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':eid', $recordId, $recordId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':details', $details, PDO::PARAM_STR);
        $stmt->bindValue(':ip', $ip, $ip === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        // Mirror successful data mutations into legacy public.audit_log if present
        if ($status === 'Success' && $recordId !== null && $globalPdo->query("SELECT to_regclass('public.audit_log')")->fetchColumn()) {
            $stmtLegacy = $globalPdo->prepare("
                INSERT INTO public.audit_log (user_id, entity_name, entity_id, action, old_value, new_value, timestamp, ip_address)
                VALUES (:uid, 'product_master', :eid, :action, :old_val, :new_val, CURRENT_TIMESTAMP, :ip)
            ");
            $stmtLegacy->execute([
                ':uid'     => $userId,
                ':eid'     => $recordId,
                ':action'  => $action,
                ':old_val' => $oldValue ? json_encode($oldValue, JSON_UNESCAPED_UNICODE) : null,
                ':new_val' => $newValue ? json_encode($newValue, JSON_UNESCAPED_UNICODE) : null,
                ':ip'      => $ip,
            ]);
        }
    } catch (Throwable $e) {
        error_log("product_master_api.php audit log warning: " . $e->getMessage());
    }
}

/**
 * Fetches distinct non-empty values for grade or uom filter dropdowns.
 */
function pmApiFetchDistinctValues(PDO $custPdo, string $column): array {
    $allowed = ['grade', 'uom'];
    if (!in_array($column, $allowed, true)) {
        return [];
    }
    $stmt = $custPdo->query("
        SELECT DISTINCT TRIM({$column}) AS val
        FROM public.product_master
        WHERE {$column} IS NOT NULL
          AND TRIM({$column}) <> ''
        ORDER BY val ASC
    ");
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $v) {
        $s = (string)$v;
        if ($s !== '') {
            $out[] = $s;
        }
    }
    return $out;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

// 1. Validate HTTP Method & Parse Request Payload
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
if (!in_array($httpMethod, $allowedMethods, true)) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => "HTTP method '{$httpMethod}' is not supported.",
    ], 405);
}

// Parse JSON body for write methods
$jsonBody = [];
if (in_array($httpMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (strpos($contentType, 'application/json') !== false || (substr(trim($rawBody), 0, 1) === '{')) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_JSON',
                    'message'    => 'Invalid JSON request payload.',
                ], 400);
            }
        } else {
            $jsonBody = $decoded;
        }
    }
}

$requestData = array_merge($_GET, $_POST, $jsonBody);

// Determine action cleanly
$rawAction = strtolower(trim((string)($_GET['action'] ?? ($_POST['action'] ?? ($jsonBody['action'] ?? '')))));
if ($rawAction === '') {
    if ($httpMethod === 'GET') {
        $rawAction = (isset($_GET['id']) && trim((string)$_GET['id']) !== '') ? 'get' : 'list';
    } elseif ($httpMethod === 'POST') {
        $rawAction = 'create';
    } elseif ($httpMethod === 'PUT' || $httpMethod === 'PATCH') {
        $rawAction = 'update';
    } elseif ($httpMethod === 'DELETE') {
        $rawAction = 'delete';
    }
}

// Enforce method compatibility per action
if (in_array($rawAction, ['list', 'get', 'filters'], true) && $httpMethod !== 'GET') {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => "Action '{$rawAction}' requires HTTP GET.",
    ], 405);
}
if ($rawAction === 'create' && $httpMethod !== 'POST') {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => "Action 'create' requires HTTP POST.",
    ], 405);
}
if ($rawAction === 'update' && !in_array($httpMethod, ['PUT', 'PATCH', 'POST'], true)) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => "Action 'update' requires HTTP PUT, PATCH, or POST.",
    ], 405);
}

// 2. Authentication Guard
if (!isLoggedIn()) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access the Product Master API.',
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$username = (string)($currentUser['email'] ?? ($currentUser['username'] ?? ('user_' . $userId)));
if ($userId <= 0) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Unable to verify authenticated user session.',
    ], 401);
}

// 3. RBAC Authorization Check (PRODUCT_MASTER — fail closed for unauthorized roles)
$actionPermissionMap = [
    'list'    => 'can_view',
    'get'     => 'can_view',
    'filters' => 'can_view',
    'create'  => 'can_create',
    'update'  => 'can_edit',
    'delete'  => 'can_delete',
];

if (!isset($actionPermissionMap[$rawAction])) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'INVALID_ACTION',
        'message'    => 'Unsupported action. Allowed actions: list, get, filters, create, update.',
    ], 400);
}

$requiredFlag = $actionPermissionMap[$rawAction];
$menuCode = 'PRODUCT_MASTER';
$isPlatform = isPlatformAdmin($userId);
$isCma = isCmaAdmin($userId);

if (!$isPlatform && !$isCma) {
    $allowed = userHasPermission($requiredFlag, $menuCode, $userId);
    if (!$allowed && $requiredFlag === 'can_view') {
        $allowed = userHasMenuAccess($menuCode, $userId);
    }
    if (!$allowed) {
        $sessCidLog = (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) ? (int)$_SESSION['active_customer_id'] : 0;
        pmApiLogAudit($userId, $username, $sessCidLog, 'UNAUTHORIZED_PRODUCT_ACCESS', null, null, null, 'Failed', "Missing {$requiredFlag} on {$menuCode} for action '{$rawAction}'");
        pmApiRespond([
            'success'       => false,
            'error_code'    => 'FORBIDDEN',
            'required_flag' => $requiredFlag,
            'menu_code'     => $menuCode,
            'message'       => "Access Denied: Your role lacks '{$requiredFlag}' permission for {$menuCode}.",
        ], 403);
    }
}

// Reject delete explicitly (no soft-delete column exists on public.product_master)
if ($rawAction === 'delete' || $httpMethod === 'DELETE') {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'DELETE_NOT_SUPPORTED',
        'message'    => 'Product deletion is disabled in Phase 3 because public.product_master does not yet have a soft-delete/status column or an approved dependency-check policy.',
    ], 405);
}

// 4. Strict Tenant / Customer Database Resolution (never silently default to Customer 1)
$sessionCustomerId = 0;
if (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
    $sessionCustomerId = (int)$_SESSION['active_customer_id'];
} elseif (function_exists('getUserCustomerTenantId')) {
    $sessionCustomerId = (int)getUserCustomerTenantId($userId);
}

if ($sessionCustomerId <= 0) {
    pmApiRespond([
        'success'    => false,
        'error_code' => 'NO_ACTIVE_CUSTOMER',
        'message'    => 'No active customer selected. Please select a customer before accessing Product Master.',
    ], 400);
}

// Reject any attempt to override tenant via query string or request body
if (array_key_exists('customer_id', $requestData) && $requestData['customer_id'] !== null && trim((string)$requestData['customer_id']) !== '') {
    $reqCidRaw = trim((string)$requestData['customer_id']);
    if (!ctype_digit($reqCidRaw) || (int)$reqCidRaw !== $sessionCustomerId) {
        pmApiLogAudit($userId, $username, $sessionCustomerId, 'TENANT_ISOLATION_VIOLATION', null, null, null, 'Failed', "Attempted customer_id override to '{$reqCidRaw}' during action '{$rawAction}'");
        pmApiRespond([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => 'Access Denied: Cannot access or modify Product Master data outside the active customer context.',
        ], 403);
    }
}

if (!userCanAccessCustomerDb($userId, $sessionCustomerId)) {
    pmApiLogAudit($userId, $username, $sessionCustomerId, 'TENANT_ISOLATION_VIOLATION', null, null, null, 'Failed', "User not authorized for customer DB {$sessionCustomerId} during action '{$rawAction}'");
    pmApiRespond([
        'success'    => false,
        'error_code' => 'TENANT_ISOLATION_VIOLATION',
        'message'    => 'Access Denied: You are not authorized to access the selected customer database.',
    ], 403);
}

try {
    $custPdo = getCustomerDbConnection($sessionCustomerId, $userId);

    // Defense-in-depth: never allow querying central or system databases
    $cfg = resolveDbEnvConfig();
    $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
    $actualDb = strtolower(trim((string)$custPdo->query('SELECT current_database()')->fetchColumn()));
    if (
        $actualDb === '' ||
        ($centralDb !== '' && $actualDb === $centralDb) ||
        in_array($actualDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)
    ) {
        error_log("product_master_api.php blocked central/system DB access (uid={$userId}, cid={$sessionCustomerId})");
        pmApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_TENANT_DB',
            'message'    => 'Unable to connect to the selected customer database.',
        ], 500);
    }
} catch (Throwable $e) {
    error_log("product_master_api.php DB connection error (cid={$sessionCustomerId}, uid={$userId}): " . $e->getMessage());
    pmApiRespond([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_UNAVAILABLE',
        'message'    => 'Unable to connect to the selected customer database. Please try again later.',
    ], 500);
}

// 5. Execute Operation
$selectCols = 'id, product_code, product_name, part_no, uom, grade, net_weight_kg, pour_weight_kg, scrap_weight, std_yield_pct, created_by, created_at, updated_by, updated_at';

try {
    switch ($rawAction) {
        case 'filters':
            pmApiRespond([
                'success' => true,
                'filters' => [
                    'grades' => pmApiFetchDistinctValues($custPdo, 'grade'),
                    'uoms'   => pmApiFetchDistinctValues($custPdo, 'uom'),
                ],
            ]);

        case 'get':
            $rawId = trim((string)($_GET['id'] ?? ''));
            if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_ID',
                    'message'    => 'A valid positive numeric product ID is required.',
                ], 400);
            }
            $id = (int)$rawId;
            $stmt = $custPdo->prepare("SELECT {$selectCols} FROM public.product_master WHERE id = :id LIMIT 1");
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'NOT_FOUND',
                    'message'    => "Product with ID {$id} was not found.",
                ], 404);
            }
            pmApiRespond([
                'success' => true,
                'record'  => pmApiFormatRow($row),
            ]);

        case 'list':
            // Pagination validation
            $allowedPageSizes = [25, 50, 100, 250];
            $rawPage = trim((string)($_GET['page'] ?? '1'));
            if ($rawPage === '' || !ctype_digit($rawPage) || (int)$rawPage < 1) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_PAGINATION',
                    'message'    => 'Invalid page parameter. Must be a positive integer.',
                ], 400);
            }
            $page = (int)$rawPage;

            $rawLimit = trim((string)($_GET['limit'] ?? ($_GET['page_size'] ?? '25')));
            if ($rawLimit === '' || !ctype_digit($rawLimit) || !in_array((int)$rawLimit, $allowedPageSizes, true)) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_PAGINATION',
                    'message'    => 'Invalid page size. Allowed values: 25, 50, 100, 250.',
                ], 400);
            }
            $pageSize = (int)$rawLimit;

            // Allowlisted deterministic sorting
            $sortMap = [
                'id'             => 'id',
                'product_code'   => 'product_code',
                'product_name'   => 'product_name',
                'part_no'        => 'part_no',
                'uom'            => 'uom',
                'grade'          => 'grade',
                'net_weight_kg'  => 'net_weight_kg',
                'pour_weight_kg' => 'pour_weight_kg',
                'scrap_weight'   => 'scrap_weight',
                'std_yield_pct'  => 'std_yield_pct',
                'created_at'     => 'created_at',
                'updated_at'     => 'updated_at',
            ];
            $rawSortBy = strtolower(trim((string)($_GET['sort_by'] ?? 'id')));
            if (!isset($sortMap[$rawSortBy])) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_SORT',
                    'message'    => 'Invalid sort_by column.',
                ], 400);
            }
            $sortCol = $sortMap[$rawSortBy];

            $rawSortDir = strtoupper(trim((string)($_GET['sort_dir'] ?? 'DESC')));
            if (!in_array($rawSortDir, ['ASC', 'DESC'], true)) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_SORT',
                    'message'    => 'Invalid sort_dir parameter. Allowed values: ASC, DESC.',
                ], 400);
            }

            // Build safe parameterized filters
            $conditions = [];
            $params = [];

            $search = trim((string)($_GET['search'] ?? ''));
            if ($search !== '') {
                $search = substr($search, 0, 200);
                $pattern = '%' . pmApiEscapeLike($search) . '%';
                $conditions[] = "(COALESCE(product_code, '') ILIKE :s_code ESCAPE '!' OR COALESCE(product_name, '') ILIKE :s_name ESCAPE '!' OR COALESCE(part_no, '') ILIKE :s_part ESCAPE '!')";
                $params[':s_code'] = $pattern;
                $params[':s_name'] = $pattern;
                $params[':s_part'] = $pattern;
            }

            $filterCode = trim((string)($_GET['product_code'] ?? ''));
            if ($filterCode !== '') {
                $conditions[] = "COALESCE(product_code, '') ILIKE :f_code ESCAPE '!'";
                $params[':f_code'] = '%' . pmApiEscapeLike(substr($filterCode, 0, 100)) . '%';
            }

            $filterName = trim((string)($_GET['product_name'] ?? ''));
            if ($filterName !== '') {
                $conditions[] = "COALESCE(product_name, '') ILIKE :f_name ESCAPE '!'";
                $params[':f_name'] = '%' . pmApiEscapeLike(substr($filterName, 0, 200)) . '%';
            }

            $filterPart = trim((string)($_GET['part_no'] ?? ''));
            if ($filterPart !== '') {
                $conditions[] = "COALESCE(part_no, '') ILIKE :f_part ESCAPE '!'";
                $params[':f_part'] = '%' . pmApiEscapeLike(substr($filterPart, 0, 100)) . '%';
            }

            $grade = trim((string)($_GET['grade'] ?? ''));
            if ($grade !== '') {
                $conditions[] = "LOWER(TRIM(COALESCE(grade, ''))) = LOWER(:grade)";
                $params[':grade'] = substr($grade, 0, 50);
            }

            $uom = trim((string)($_GET['uom'] ?? ''));
            if ($uom !== '') {
                $conditions[] = "LOWER(TRIM(COALESCE(uom, ''))) = LOWER(:uom)";
                $params[':uom'] = substr($uom, 0, 30);
            }

            $whereSql = empty($conditions) ? '' : ('WHERE ' . implode(' AND ', $conditions));
            $hasFilters = !empty($conditions);

            $sumStmt = $custPdo->prepare("
                SELECT
                    COUNT(*)::bigint AS total_products,
                    COUNT(*) FILTER (WHERE NULLIF(TRIM(part_no), '') IS NOT NULL)::bigint AS with_part_no,
                    COUNT(*) FILTER (WHERE net_weight_kg IS NOT NULL)::bigint AS with_weight,
                    COUNT(*) FILTER (WHERE scrap_weight IS NOT NULL)::bigint AS with_scrap_weight
                FROM public.product_master
                {$whereSql}
            ");
            foreach ($params as $k => $v) {
                $sumStmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $sumStmt->execute();
            $sumRow = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $totalRecords = (int)($sumRow['total_products'] ?? 0);
            $summary = [
                'total_products'    => $totalRecords,
                'with_part_no'      => (int)($sumRow['with_part_no'] ?? 0),
                'with_weight'       => (int)($sumRow['with_weight'] ?? 0),
                'with_scrap_weight' => (int)($sumRow['with_scrap_weight'] ?? 0),
            ];
            $totalPages = $totalRecords > 0 ? (int)ceil($totalRecords / $pageSize) : 0;

            $records = [];
            if ($totalRecords > 0 && $page <= $totalPages) {
                $offset = ($page - 1) * $pageSize;
                $orderBy = $sortCol === 'id' ? "id {$rawSortDir}" : "{$sortCol} {$rawSortDir} NULLS LAST, id DESC";
                $listStmt = $custPdo->prepare("
                    SELECT {$selectCols}
                    FROM public.product_master
                    {$whereSql}
                    ORDER BY {$orderBy}
                    LIMIT :_limit OFFSET :_offset
                ");
                foreach ($params as $k => $v) {
                    $listStmt->bindValue($k, $v, PDO::PARAM_STR);
                }
                $listStmt->bindValue(':_limit', $pageSize, PDO::PARAM_INT);
                $listStmt->bindValue(':_offset', $offset, PDO::PARAM_INT);
                $listStmt->execute();
                foreach ($listStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $records[] = pmApiFormatRow($r);
                }
            }

            $hasAnyRecords = $totalRecords > 0
                ? true
                : (!$hasFilters ? false : (bool)$custPdo->query('SELECT EXISTS (SELECT 1 FROM public.product_master LIMIT 1)')->fetchColumn());

            pmApiRespond([
                'success' => true,
                'records' => $records,
                'summary' => $summary,
                'pagination' => [
                    'current_page'  => $page,
                    'page_size'     => $pageSize,
                    'total_records' => $totalRecords,
                    'total_pages'   => $totalPages,
                ],
                'sort' => [
                    'sort_by'  => $sortCol,
                    'sort_dir' => $rawSortDir,
                ],
                'has_any_records' => $hasAnyRecords,
            ]);

        case 'create':
            $valRes = pmApiValidatePayload($requestData, false, null);
            if (!$valRes['valid']) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'VALIDATION_FAILED',
                    'message'    => 'Please correct the validation errors.',
                    'errors'     => $valRes['errors'],
                ], 422);
            }
            $data = $valRes['data'];

            // Duplicate product_code check within active customer DB
            $dupStmt = $custPdo->prepare('SELECT 1 FROM public.product_master WHERE product_code = :code LIMIT 1');
            $dupStmt->execute([':code' => $data['product_code']]);
            if ($dupStmt->fetchColumn()) {
                pmApiLogAudit($userId, $username, $sessionCustomerId, 'CREATE_PRODUCT_DUPLICATE', null, null, ['product_code' => $data['product_code']], 'Failed', 'Duplicate product_code rejected');
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'DUPLICATE_PRODUCT_CODE',
                    'message'    => "A product with code '{$data['product_code']}' already exists for this customer.",
                    'errors'     => ['product_code' => 'Product Code must be unique within this customer.'],
                ], 409);
            }

            $insStmt = $custPdo->prepare("
                INSERT INTO public.product_master (
                    product_code, product_name, part_no, uom, grade,
                    net_weight_kg, pour_weight_kg, scrap_weight, std_yield_pct,
                    created_by, created_at, updated_by, updated_at
                ) VALUES (
                    :product_code, :product_name, :part_no, :uom, :grade,
                    :net_weight_kg, :pour_weight_kg, :scrap_weight, :std_yield_pct,
                    :created_by, CURRENT_TIMESTAMP, :updated_by, CURRENT_TIMESTAMP
                )
                RETURNING {$selectCols}
            ");
            $insStmt->bindValue(':product_code', $data['product_code'], PDO::PARAM_STR);
            $insStmt->bindValue(':product_name', $data['product_name'], PDO::PARAM_STR);
            $insStmt->bindValue(':part_no', $data['part_no'], $data['part_no'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':uom', $data['uom'], $data['uom'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':grade', $data['grade'], $data['grade'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':net_weight_kg', $data['net_weight_kg'], $data['net_weight_kg'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':pour_weight_kg', $data['pour_weight_kg'], $data['pour_weight_kg'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':scrap_weight', $data['scrap_weight'], $data['scrap_weight'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':std_yield_pct', $data['std_yield_pct'], $data['std_yield_pct'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':created_by', $userId, PDO::PARAM_INT);
            $insStmt->bindValue(':updated_by', $userId, PDO::PARAM_INT);
            $insStmt->execute();
            $created = pmApiFormatRow($insStmt->fetch(PDO::FETCH_ASSOC));

            pmApiLogAudit($userId, $username, $sessionCustomerId, 'CREATE_PRODUCT', $created['id'], null, $created);

            pmApiRespond([
                'success' => true,
                'message' => 'Product created successfully.',
                'record'  => $created,
            ], 201);

        case 'update':
            $rawId = trim((string)($requestData['id'] ?? ''));
            if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'INVALID_ID',
                    'message'    => 'A valid positive numeric product ID is required for update.',
                ], 400);
            }
            $id = (int)$rawId;

            $exStmt = $custPdo->prepare("SELECT {$selectCols} FROM public.product_master WHERE id = :id LIMIT 1");
            $exStmt->bindValue(':id', $id, PDO::PARAM_INT);
            $exStmt->execute();
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'NOT_FOUND',
                    'message'    => "Product with ID {$id} was not found.",
                ], 404);
            }

            $valRes = pmApiValidatePayload($requestData, true, $existing);
            if (!$valRes['valid']) {
                pmApiRespond([
                    'success'    => false,
                    'error_code' => 'VALIDATION_FAILED',
                    'message'    => 'Please correct the validation errors.',
                    'errors'     => $valRes['errors'],
                ], 422);
            }
            $data = $valRes['data'];

            // Uniqueness check excluding current record
            if ($data['product_code'] !== $existing['product_code']) {
                $dupStmt = $custPdo->prepare('SELECT 1 FROM public.product_master WHERE product_code = :code AND id <> :id LIMIT 1');
                $dupStmt->execute([':code' => $data['product_code'], ':id' => $id]);
                if ($dupStmt->fetchColumn()) {
                    pmApiLogAudit($userId, $username, $sessionCustomerId, 'UPDATE_PRODUCT_DUPLICATE', $id, ['product_code' => $existing['product_code']], ['product_code' => $data['product_code']], 'Failed', 'Duplicate product_code rejected on update');
                    pmApiRespond([
                        'success'    => false,
                        'error_code' => 'DUPLICATE_PRODUCT_CODE',
                        'message'    => "Another product with code '{$data['product_code']}' already exists for this customer.",
                        'errors'     => ['product_code' => 'Product Code must be unique within this customer.'],
                    ], 409);
                }
            }

            // Preserve created_by & created_at strictly
            $updStmt = $custPdo->prepare("
                UPDATE public.product_master
                SET
                    product_code   = :product_code,
                    product_name   = :product_name,
                    part_no        = :part_no,
                    uom            = :uom,
                    grade          = :grade,
                    net_weight_kg  = :net_weight_kg,
                    pour_weight_kg = :pour_weight_kg,
                    scrap_weight   = :scrap_weight,
                    std_yield_pct  = :std_yield_pct,
                    updated_by     = :updated_by,
                    updated_at     = CURRENT_TIMESTAMP
                WHERE id = :id
                RETURNING {$selectCols}
            ");
            $updStmt->bindValue(':product_code', $data['product_code'], PDO::PARAM_STR);
            $updStmt->bindValue(':product_name', $data['product_name'], PDO::PARAM_STR);
            $updStmt->bindValue(':part_no', $data['part_no'], $data['part_no'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':uom', $data['uom'], $data['uom'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':grade', $data['grade'], $data['grade'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':net_weight_kg', $data['net_weight_kg'], $data['net_weight_kg'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':pour_weight_kg', $data['pour_weight_kg'], $data['pour_weight_kg'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':scrap_weight', $data['scrap_weight'], $data['scrap_weight'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':std_yield_pct', $data['std_yield_pct'], $data['std_yield_pct'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':updated_by', $userId, PDO::PARAM_INT);
            $updStmt->bindValue(':id', $id, PDO::PARAM_INT);
            $updStmt->execute();
            $updated = pmApiFormatRow($updStmt->fetch(PDO::FETCH_ASSOC));

            pmApiLogAudit($userId, $username, $sessionCustomerId, 'UPDATE_PRODUCT', $id, pmApiFormatRow($existing), $updated);

            pmApiRespond([
                'success' => true,
                'message' => 'Product updated successfully.',
                'record'  => $updated,
            ]);
    }
} catch (PDOException $e) {
    if ($e->getCode() === '23505') {
        pmApiRespond([
            'success'    => false,
            'error_code' => 'DUPLICATE_PRODUCT_CODE',
            'message'    => 'Product Code must be unique within this customer.',
        ], 409);
    }
    error_log("product_master_api.php DB error (cid={$sessionCustomerId}, uid={$userId}, action={$rawAction}): " . $e->getMessage());
    pmApiRespond([
        'success'    => false,
        'error_code' => 'DATABASE_ERROR',
        'message'    => 'Unable to process the Product Master request right now. Please try again later.',
    ], 500);
} catch (Throwable $e) {
    error_log("product_master_api.php error (cid={$sessionCustomerId}, uid={$userId}, action={$rawAction}): " . $e->getMessage());
    pmApiRespond([
        'success'    => false,
        'error_code' => 'SERVER_ERROR',
        'message'    => 'An unexpected server error occurred while processing the Product Master request.',
    ], 500);
}
