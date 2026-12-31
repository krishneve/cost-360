<?php
/**
 * Cost360 - Raw Material Master REST API (Phase 2)
 *
 * Customer-specific backend API operating on the EXISTING `public.items` table
 * inside the currently selected customer's dedicated PostgreSQL database.
 *
 * Canonical Raw Material Filter:
 *   item_type = 'Raw Material' (matched case-insensitively with TRIM).
 *   Verified against live database (`cost360_customer_cust001.public.items`).
 *
 * Supported Operations:
 *   - GET    ?action=list          (default) Paginated list + summary counts + search/filters/sorting
 *   - GET    ?action=get&id=       Fetch one raw material record by item_id
 *   - GET    ?action=filters       Distinct dropdown values from raw material rows
 *   - POST   ?action=create        Create raw material (forces item_type = 'Raw Material')
 *   - PUT/PATCH/POST ?action=update Update raw material by item_id (preserves created_* & item_type)
 *   - POST/PATCH ?action=deactivate Soft-deactivate raw material (status = 'Inactive')
 *   - POST/PATCH ?action=activate   Reactivate raw material (status = 'Active')
 *   - POST/PATCH ?action=toggle_status Toggle status between 'Active' and 'Inactive'
 *   - DELETE Rejected with 405 DELETE_NOT_SUPPORTED (use soft deactivation instead)
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

const RM_CANONICAL_ITEM_TYPE = 'Raw Material';

$rmApiResponseSent = false;

function rmApiRespond(array $payload, int $statusCode = 200): void {
    global $rmApiResponseSent;
    $rmApiResponseSent = true;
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
    global $rmApiResponseSent;
    if ($rmApiResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("raw_material_master_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        rmApiRespond([
            'success'    => false,
            'error_code' => 'SERVER_ERROR',
            'message'    => 'An unexpected server error occurred while processing the Raw Material Master request.',
        ], 500);
    }
});

function rmApiEscapeLike(string $value): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

function rmApiValidateOptionalString(array $input, string $field, string $label, int $maxLen, array &$errors): ?string {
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

function rmApiValidateOptionalNumeric(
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

function rmApiValidatePayload(array $input, bool $isUpdate = false, ?array $existing = null): array {
    $errors = [];

    $resolve = static function (string $field) use ($input, $isUpdate, $existing): array {
        if ($isUpdate && !array_key_exists($field, $input) && $existing !== null) {
            return [$field => $existing[$field] ?? null];
        }
        return $input;
    };

    // 1. item_code (required, VARCHAR(100))
    $codeSrc = $resolve('item_code');
    $itemCode = null;
    if (!array_key_exists('item_code', $codeSrc) || $codeSrc['item_code'] === null) {
        $errors['item_code'] = 'Material Code is required.';
    } elseif (is_array($codeSrc['item_code']) || is_object($codeSrc['item_code']) || is_bool($codeSrc['item_code'])) {
        $errors['item_code'] = 'Material Code must be a text value.';
    } else {
        $itemCode = trim((string)$codeSrc['item_code']);
        if ($itemCode === '') {
            $errors['item_code'] = 'Material Code is required.';
        } elseif (mb_strlen($itemCode, 'UTF-8') > 100) {
            $errors['item_code'] = 'Material Code cannot exceed 100 characters.';
        }
    }

    // 2. item_name (required, VARCHAR(255))
    $nameSrc = $resolve('item_name');
    $itemName = null;
    if (!array_key_exists('item_name', $nameSrc) || $nameSrc['item_name'] === null) {
        $errors['item_name'] = 'Material Description is required.';
    } elseif (is_array($nameSrc['item_name']) || is_object($nameSrc['item_name']) || is_bool($nameSrc['item_name'])) {
        $errors['item_name'] = 'Material Description must be a text value.';
    } else {
        $itemName = trim((string)$nameSrc['item_name']);
        if ($itemName === '') {
            $errors['item_name'] = 'Material Description is required.';
        } elseif (mb_strlen($itemName, 'UTF-8') > 255) {
            $errors['item_name'] = 'Material Description cannot exceed 255 characters.';
        }
    }

    // 3. Optional classification & measurement text fields (verified columns on public.items)
    $category      = rmApiValidateOptionalString($resolve('category'), 'category', 'Material Category', 100, $errors);
    $itemGroupCode = rmApiValidateOptionalString($resolve('item_group_code'), 'item_group_code', 'Material Group Code', 100, $errors);
    $itemGroupName = rmApiValidateOptionalString($resolve('item_group_name'), 'item_group_name', 'Material Group', 255, $errors);
    $uom           = rmApiValidateOptionalString($resolve('unit_of_measure'), 'unit_of_measure', 'Base UOM', 50, $errors);
    $grade         = rmApiValidateOptionalString($resolve('grade'), 'grade', 'Material Grade', 100, $errors);

    // 4. Optional numeric measurement fields (match public.items precision)
    $netWeightKg   = rmApiValidateOptionalNumeric($resolve('net_weight_kg'), 'net_weight_kg', 'Net Weight (kg)', 15, 4, $errors);
    $grossWeightKg = rmApiValidateOptionalNumeric($resolve('gross_weight_kg'), 'gross_weight_kg', 'Gross Weight (kg)', 15, 4, $errors);
    $stdYieldPct   = rmApiValidateOptionalNumeric($resolve('std_yield_pct'), 'std_yield_pct', 'Standard Yield %', 10, 4, $errors);
    if ($stdYieldPct !== null && !isset($errors['std_yield_pct']) && (float)$stdYieldPct > 100.0) {
        $errors['std_yield_pct'] = 'Standard Yield % must be between 0 and 100.';
    }

    // 5. Status ('Active' or 'Inactive')
    $statusSrc = $resolve('status');
    $statusRaw = trim((string)($statusSrc['status'] ?? 'Active'));
    if ($statusRaw === '') {
        $statusRaw = 'Active';
    }
    if (strcasecmp($statusRaw, 'Active') === 0) {
        $status = 'Active';
    } elseif (strcasecmp($statusRaw, 'Inactive') === 0) {
        $status = 'Inactive';
    } else {
        $errors['status'] = "Status must be 'Active' or 'Inactive'.";
        $status = 'Active';
    }

    if (!empty($errors)) {
        return ['valid' => false, 'errors' => $errors];
    }

    return [
        'valid' => true,
        'data'  => [
            'item_code'       => $itemCode,
            'item_name'       => $itemName,
            'item_type'       => RM_CANONICAL_ITEM_TYPE,
            'category'        => $category,
            'item_group_code' => $itemGroupCode,
            'item_group_name' => $itemGroupName,
            'unit_of_measure' => $uom,
            'grade'           => $grade,
            'net_weight_kg'   => $netWeightKg ?? '0',
            'gross_weight_kg' => $grossWeightKg ?? '0',
            'std_yield_pct'   => $stdYieldPct ?? '0',
            'status'          => $status,
        ],
    ];
}

function rmApiFormatRow(array $row): array {
    return [
        'item_id'         => (int)$row['item_id'],
        'customer_code'   => $row['customer_code'] ?? null,
        'company_code'    => $row['company_code'] ?? null,
        'division_code'   => $row['division_code'] ?? null,
        'location_code'   => $row['location_code'] ?? null,
        'item_type'       => $row['item_type'] ?? RM_CANONICAL_ITEM_TYPE,
        'category'        => $row['category'] ?? null,
        'item_group_code' => $row['item_group_code'] ?? null,
        'item_group_name' => $row['item_group_name'] ?? null,
        'item_code'       => $row['item_code'] ?? '',
        'item_name'       => $row['item_name'] ?? '',
        'unit_of_measure' => $row['unit_of_measure'] ?? null,
        'grade'           => $row['grade'] ?? null,
        'net_weight_kg'   => $row['net_weight_kg'] !== null ? (string)$row['net_weight_kg'] : null,
        'gross_weight_kg' => $row['gross_weight_kg'] !== null ? (string)$row['gross_weight_kg'] : null,
        'std_yield_pct'   => $row['std_yield_pct'] !== null ? (string)$row['std_yield_pct'] : null,
        'status'          => $row['status'] ?? 'Active',
        'created_by'      => $row['created_by'] !== null ? (int)$row['created_by'] : null,
        'created_at'      => $row['created_at'] ?? null,
        'modified_by'     => $row['modified_by'] !== null ? (int)$row['modified_by'] : null,
        'modified_at'     => $row['modified_at'] ?? null,
    ];
}

function rmApiTableExists(PDO $custPdo): bool {
    return (bool)$custPdo->query("SELECT to_regclass('public.items')")->fetchColumn();
}

function rmApiHasColumn(PDO $custPdo, string $colName): bool {
    $st = $custPdo->prepare("
        SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'items' AND column_name = :col
    ");
    $st->execute([':col' => $colName]);
    return (int)$st->fetchColumn() > 0;
}

function rmApiEnsureItemsTable(PDO $custPdo): void {
    if (function_exists('ensureCustomerItemsTableExists')) {
        ensureCustomerItemsTableExists($custPdo);
        return;
    }
    throw new RuntimeException('Missing ensureCustomerItemsTableExists() helper.');
}

/**
 * Resolves organization scope strictly from the authenticated session
 * (and central customers table for customer_code). Never trusts client input.
 */
function rmApiResolveSessionOrgScope(int $customerId): array {
    $customerCode = null;
    try {
        $centralPdo = getDbConnection();
        $st = $centralPdo->prepare("SELECT customer_code FROM public.customers WHERE customer_id = :cid LIMIT 1");
        $st->execute([':cid' => $customerId]);
        $val = $st->fetchColumn();
        if ($val !== false && trim((string)$val) !== '') {
            $customerCode = trim((string)$val);
        }
    } catch (Throwable $e) {
        error_log("raw_material_master_api.php customer_code lookup warning: " . $e->getMessage());
    }

    $rawComp = trim((string)($_SESSION['active_company_code'] ?? ''));
    $rawDiv  = trim((string)($_SESSION['active_division_code'] ?? ''));
    $rawLoc  = trim((string)($_SESSION['active_plant_code'] ?? ''));

    return [
        'customer_code' => $customerCode,
        'company_code'  => ($rawComp !== '' && strcasecmp($rawComp, 'ALL') !== 0) ? $rawComp : null,
        'division_code' => ($rawDiv !== '' && strcasecmp($rawDiv, 'ALL') !== 0) ? $rawDiv : null,
        'location_code' => ($rawLoc !== '' && strcasecmp($rawLoc, 'ALL') !== 0) ? $rawLoc : null,
    ];
}

function rmApiBuildOrgWhere(array $orgScope, array &$params, string $prefix = 'org'): array {
    $conds = [];
    if ($orgScope['company_code'] !== null) {
        $conds[] = "LOWER(TRIM(COALESCE(company_code, ''))) = LOWER(:{$prefix}_comp)";
        $params[":{$prefix}_comp"] = $orgScope['company_code'];
    }
    if ($orgScope['division_code'] !== null) {
        $conds[] = "LOWER(TRIM(COALESCE(division_code, ''))) = LOWER(:{$prefix}_div)";
        $params[":{$prefix}_div"] = $orgScope['division_code'];
    }
    if ($orgScope['location_code'] !== null) {
        $conds[] = "LOWER(TRIM(COALESCE(location_code, ''))) = LOWER(:{$prefix}_loc)";
        $params[":{$prefix}_loc"] = $orgScope['location_code'];
    }
    return $conds;
}

function rmApiFetchDistinct(PDO $custPdo, string $column, array $orgScope): array {
    $allowed = ['category', 'item_group_name', 'item_group_code', 'grade', 'unit_of_measure'];
    if (!in_array($column, $allowed, true)) {
        return [];
    }
    $params = [];
    $conds = array_merge(
        [
            "LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)",
            "{$column} IS NOT NULL",
            "TRIM({$column}) <> ''",
        ],
        rmApiBuildOrgWhere($orgScope, $params, 'flt')
    );
    $params[':rm_type'] = RM_CANONICAL_ITEM_TYPE;
    $sql = "SELECT DISTINCT TRIM({$column}) AS val FROM public.items WHERE " . implode(' AND ', $conds) . " ORDER BY val ASC LIMIT 500";
    $st = $custPdo->prepare($sql);
    $st->execute($params);
    return array_values(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
}

function rmApiLogAudit(
    int $userId,
    string $username,
    int $customerId,
    string $action,
    ?int $entityId,
    ?string $itemCode,
    string $status,
    string $message
): void {
    try {
        $centralPdo = getDbConnection();
        $st = $centralPdo->prepare("
            INSERT INTO public.audit_logs (user_id, username, action, module, entity_type, entity_id, status, details, ip_address)
            VALUES (:uid, :uname, :action, 'Raw Material Master', 'items', :eid, :status, :details, :ip)
        ");
        $details = json_encode([
            'customer_id' => $customerId,
            'item_code'   => $itemCode,
            'message'     => $message,
        ], JSON_UNESCAPED_UNICODE);
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $st->execute([
            ':uid'     => $userId,
            ':uname'   => $username,
            ':action'  => $action,
            ':eid'     => $entityId,
            ':status'  => $status,
            ':details' => $details,
            ':ip'      => ($ip && filter_var($ip, FILTER_VALIDATE_IP)) ? $ip : null,
        ]);
    } catch (Throwable $e) {
        error_log("raw_material_master_api.php audit log warning: " . $e->getMessage());
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

// 1. Validate HTTP Method & Parse Request Payload
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
if (!in_array($httpMethod, $allowedMethods, true)) {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => "HTTP method '{$httpMethod}' is not supported.",
    ], 405);
}

$jsonBody = [];
if (in_array($httpMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (strpos($contentType, 'application/json') !== false || substr(trim($rawBody), 0, 1) === '{') {
                rmApiRespond([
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

// Method checks
if (in_array($rawAction, ['list', 'get', 'filters'], true) && $httpMethod !== 'GET') {
    rmApiRespond(['success' => false, 'error_code' => 'METHOD_NOT_ALLOWED', 'message' => "Action '{$rawAction}' requires HTTP GET."], 405);
}
if ($rawAction === 'create' && $httpMethod !== 'POST') {
    rmApiRespond(['success' => false, 'error_code' => 'METHOD_NOT_ALLOWED', 'message' => "Action 'create' requires HTTP POST."], 405);
}
if (in_array($rawAction, ['update', 'deactivate', 'activate', 'toggle_status'], true) && !in_array($httpMethod, ['PUT', 'PATCH', 'POST'], true)) {
    rmApiRespond(['success' => false, 'error_code' => 'METHOD_NOT_ALLOWED', 'message' => "Action '{$rawAction}' requires HTTP PUT, PATCH, or POST."], 405);
}

// 2. Authentication Guard
if (!isLoggedIn()) {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access the Raw Material Master API.',
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
$username = (string)($currentUser['email'] ?? ($currentUser['username'] ?? ('user_' . $userId)));
if ($userId <= 0) {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Unable to verify authenticated user session.',
    ], 401);
}

// 3. RBAC Authorization Check (RAW_MATERIAL_MASTER)
$actionPermissionMap = [
    'list'          => 'can_view',
    'get'           => 'can_view',
    'filters'       => 'can_view',
    'create'        => 'can_create',
    'update'        => 'can_edit',
    'deactivate'    => 'can_edit',
    'activate'      => 'can_edit',
    'toggle_status' => 'can_edit',
    'delete'        => 'can_delete',
];

if (!isset($actionPermissionMap[$rawAction])) {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'INVALID_ACTION',
        'message'    => 'Unsupported action. Allowed: list, get, filters, create, update, deactivate, activate, toggle_status.',
    ], 400);
}

$requiredFlag = $actionPermissionMap[$rawAction];
$menuCode = 'RAW_MATERIAL_MASTER';
$isPlatform = isPlatformAdmin($userId);
$isCma = isCmaAdmin($userId);

if (!$isPlatform && !$isCma) {
    $allowed = userHasPermission($requiredFlag, $menuCode, $userId);
    if (!$allowed && $requiredFlag === 'can_view') {
        $allowed = userHasMenuAccess($menuCode, $userId);
    }
    if (!$allowed) {
        $sessCidLog = (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) ? (int)$_SESSION['active_customer_id'] : 0;
        rmApiLogAudit($userId, $username, $sessCidLog, 'UNAUTHORIZED_RM_ACCESS', null, null, 'Failed', "Missing {$requiredFlag} on {$menuCode} for '{$rawAction}'");
        rmApiRespond([
            'success'       => false,
            'error_code'    => 'FORBIDDEN',
            'required_flag' => $requiredFlag,
            'menu_code'     => $menuCode,
            'message'       => "Access Denied: Your role lacks '{$requiredFlag}' permission for {$menuCode}.",
        ], 403);
    }
}

if ($rawAction === 'delete' || $httpMethod === 'DELETE') {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'DELETE_NOT_SUPPORTED',
        'message'    => 'Hard deletion of Raw Materials is disabled to preserve historical references. Use deactivate/activate instead.',
    ], 405);
}

// 4. Strict Tenant / Customer Database Resolution
$sessionCustomerId = 0;
if (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
    $sessionCustomerId = (int)$_SESSION['active_customer_id'];
} elseif (function_exists('getUserCustomerTenantId')) {
    $sessionCustomerId = (int)getUserCustomerTenantId($userId);
}

if ($sessionCustomerId <= 0) {
    rmApiRespond([
        'success'    => false,
        'error_code' => 'NO_ACTIVE_CUSTOMER',
        'message'    => 'No active customer selected. Please select a customer before accessing Raw Material Master.',
    ], 400);
}

if (array_key_exists('customer_id', $requestData) && $requestData['customer_id'] !== null && trim((string)$requestData['customer_id']) !== '') {
    $reqCidRaw = trim((string)$requestData['customer_id']);
    if (!ctype_digit($reqCidRaw) || (int)$reqCidRaw !== $sessionCustomerId) {
        rmApiLogAudit($userId, $username, $sessionCustomerId, 'TENANT_ISOLATION_VIOLATION', null, null, 'Failed', "Attempted customer_id override to '{$reqCidRaw}'");
        rmApiRespond([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => 'Access Denied: Cannot access or modify Raw Material Master data outside the active customer context.',
        ], 403);
    }
}

if (!userCanAccessCustomerDb($userId, $sessionCustomerId)) {
    rmApiLogAudit($userId, $username, $sessionCustomerId, 'TENANT_ISOLATION_VIOLATION', null, null, 'Failed', "User not authorized for customer DB {$sessionCustomerId}");
    rmApiRespond([
        'success'    => false,
        'error_code' => 'TENANT_ISOLATION_VIOLATION',
        'message'    => 'Access Denied: You are not authorized to access the selected customer database.',
    ], 403);
}

try {
    $custPdo = getCustomerDbConnection($sessionCustomerId, $userId);
    $cfg = resolveDbEnvConfig();
    $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
    $actualDb = strtolower(trim((string)$custPdo->query('SELECT current_database()')->fetchColumn()));
    if (
        $actualDb === '' ||
        ($centralDb !== '' && $actualDb === $centralDb) ||
        in_array($actualDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)
    ) {
        rmApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_TENANT_DB',
            'message'    => 'Unable to connect to the selected customer database.',
        ], 500);
    }
} catch (Throwable $e) {
    error_log("raw_material_master_api.php DB connection error (cid={$sessionCustomerId}): " . $e->getMessage());
    rmApiRespond([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_UNAVAILABLE',
        'message'    => 'Unable to connect to the selected customer database.',
    ], 500);
}

$orgScope = rmApiResolveSessionOrgScope($sessionCustomerId);
$selectCols = 'item_id, customer_code, company_code, division_code, location_code, item_type, category, item_group_code, item_group_name, item_code, item_name, unit_of_measure, grade, net_weight_kg, gross_weight_kg, std_yield_pct, status, created_by, created_at, modified_by, modified_at';

try {
    $hasItems = rmApiTableExists($custPdo);

    switch ($rawAction) {
        case 'filters':
            if (!$hasItems) {
                rmApiRespond([
                    'success'           => true,
                    'table_initialized' => false,
                    'filters'           => [
                        'categories' => [],
                        'groups'     => [],
                        'grades'     => [],
                        'uoms'       => [],
                        'statuses'   => ['Active', 'Inactive'],
                    ],
                ]);
            }
            rmApiRespond([
                'success'           => true,
                'table_initialized' => true,
                'canonical_type'    => RM_CANONICAL_ITEM_TYPE,
                'filters'           => [
                    'categories' => rmApiFetchDistinct($custPdo, 'category', $orgScope),
                    'groups'     => rmApiFetchDistinct($custPdo, 'item_group_name', $orgScope),
                    'grades'     => rmApiFetchDistinct($custPdo, 'grade', $orgScope),
                    'uoms'       => rmApiFetchDistinct($custPdo, 'unit_of_measure', $orgScope),
                    'statuses'   => ['Active', 'Inactive'],
                ],
            ]);

        case 'get':
            if (!$hasItems) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }
            $rawId = trim((string)($_GET['id'] ?? ''));
            if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
                rmApiRespond(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'A valid numeric Material ID is required.'], 400);
            }
            $params = [':id' => (int)$rawId, ':rm_type' => RM_CANONICAL_ITEM_TYPE];
            $conds = array_merge(
                ['item_id = :id', "LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)"],
                rmApiBuildOrgWhere($orgScope, $params, 'get')
            );
            $st = $custPdo->prepare("SELECT {$selectCols} FROM public.items WHERE " . implode(' AND ', $conds) . " LIMIT 1");
            $st->execute($params);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }
            rmApiRespond(['success' => true, 'data' => rmApiFormatRow($row)]);

        case 'list':
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = (int)($_GET['per_page'] ?? 25);
            if ($perPage < 1) {
                $perPage = 25;
            }
            if ($perPage > 200) {
                $perPage = 200;
            }
            $offset = ($page - 1) * $perPage;

            if (!$hasItems) {
                rmApiRespond([
                    'success'           => true,
                    'table_initialized' => false,
                    'canonical_type'    => RM_CANONICAL_ITEM_TYPE,
                    'org_scope'         => $orgScope,
                    'summary'           => ['total' => 0, 'active' => 0, 'inactive' => 0],
                    'pagination'        => ['page' => $page, 'per_page' => $perPage, 'total' => 0, 'total_pages' => 1],
                    'data'              => [],
                ]);
            }

            // Summary counts for all raw materials in current org scope (unfiltered by search/status)
            $sumParams = [':rm_type' => RM_CANONICAL_ITEM_TYPE];
            $sumConds = array_merge(
                ["LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)"],
                rmApiBuildOrgWhere($orgScope, $sumParams, 'sum')
            );
            $sumStmt = $custPdo->prepare("
                SELECT
                    COUNT(*) AS total,
                    COUNT(CASE WHEN LOWER(TRIM(COALESCE(status, 'Active'))) = 'active' THEN 1 END) AS active,
                    COUNT(CASE WHEN LOWER(TRIM(COALESCE(status, 'Active'))) <> 'active' THEN 1 END) AS inactive
                FROM public.items
                WHERE " . implode(' AND ', $sumConds)
            );
            $sumStmt->execute($sumParams);
            $sumRow = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'active' => 0, 'inactive' => 0];

            // Filtered query
            $params = [':rm_type' => RM_CANONICAL_ITEM_TYPE];
            $conds = array_merge(
                ["LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)"],
                rmApiBuildOrgWhere($orgScope, $params, 'lst')
            );

            $search = trim((string)($_GET['search'] ?? ''));
            if ($search !== '') {
                $conds[] = "(item_code ILIKE :search ESCAPE '!' OR COALESCE(item_name, '') ILIKE :search ESCAPE '!')";
                $params[':search'] = '%' . rmApiEscapeLike(substr($search, 0, 100)) . '%';
            }

            $category = trim((string)($_GET['category'] ?? ''));
            if ($category !== '') {
                $conds[] = "LOWER(TRIM(COALESCE(category, ''))) = LOWER(:category)";
                $params[':category'] = substr($category, 0, 100);
            }

            $group = trim((string)($_GET['group'] ?? ''));
            if ($group !== '') {
                $conds[] = "LOWER(TRIM(COALESCE(item_group_name, ''))) = LOWER(:group_name)";
                $params[':group_name'] = substr($group, 0, 255);
            }

            $grade = trim((string)($_GET['grade'] ?? ''));
            if ($grade !== '') {
                $conds[] = "LOWER(TRIM(COALESCE(grade, ''))) = LOWER(:grade)";
                $params[':grade'] = substr($grade, 0, 100);
            }

            $uom = trim((string)($_GET['uom'] ?? ''));
            if ($uom !== '') {
                $conds[] = "LOWER(TRIM(COALESCE(unit_of_measure, ''))) = LOWER(:uom)";
                $params[':uom'] = substr($uom, 0, 50);
            }

            $statusFilter = trim((string)($_GET['status'] ?? ''));
            if ($statusFilter !== '') {
                $conds[] = "LOWER(TRIM(COALESCE(status, 'Active'))) = LOWER(:status_flt)";
                $params[':status_flt'] = substr($statusFilter, 0, 50);
            }

            $whereSql = implode(' AND ', $conds);

            $cntStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.items WHERE {$whereSql}");
            $cntStmt->execute($params);
            $totalFiltered = (int)$cntStmt->fetchColumn();
            $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
                $offset = ($page - 1) * $perPage;
            }

            $sortMap = [
                'item_id'         => 'item_id',
                'item_code'       => 'item_code',
                'item_name'       => 'item_name',
                'category'        => 'category',
                'item_group_name' => 'item_group_name',
                'grade'           => 'grade',
                'unit_of_measure' => 'unit_of_measure',
                'net_weight_kg'   => 'net_weight_kg',
                'gross_weight_kg' => 'gross_weight_kg',
                'status'          => 'status',
                'modified_at'     => 'modified_at',
            ];
            $sortByReq = strtolower(trim((string)($_GET['sort_by'] ?? 'item_code')));
            $sortCol = $sortMap[$sortByReq] ?? 'item_code';
            $sortDir = strtoupper(trim((string)($_GET['sort_dir'] ?? 'ASC'))) === 'DESC' ? 'DESC' : 'ASC';

            $listSql = "SELECT {$selectCols} FROM public.items WHERE {$whereSql} ORDER BY {$sortCol} {$sortDir}, item_id ASC LIMIT :limit OFFSET :offset";
            $listStmt = $custPdo->prepare($listSql);
            foreach ($params as $k => $v) {
                $listStmt->bindValue($k, $v);
            }
            $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $listStmt->execute();
            $rows = array_map('rmApiFormatRow', $listStmt->fetchAll(PDO::FETCH_ASSOC));

            rmApiRespond([
                'success'           => true,
                'table_initialized' => true,
                'canonical_type'    => RM_CANONICAL_ITEM_TYPE,
                'org_scope'         => $orgScope,
                'summary'           => [
                    'total'    => (int)$sumRow['total'],
                    'active'   => (int)$sumRow['active'],
                    'inactive' => (int)$sumRow['inactive'],
                ],
                'pagination'        => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $totalFiltered,
                    'total_pages' => $totalPages,
                ],
                'data'              => $rows,
            ]);

        case 'create':
            rmApiEnsureItemsTable($custPdo);
            $validation = rmApiValidatePayload($requestData, false, null);
            if (!$validation['valid']) {
                rmApiRespond([
                    'success'    => false,
                    'error_code' => 'VALIDATION_ERROR',
                    'message'    => 'Please correct the highlighted validation errors.',
                    'errors'     => $validation['errors'],
                ], 422);
            }
            $data = $validation['data'];

            // Duplicate check within organization scope (case-insensitive)
            $dupParams = [
                ':item_code' => $data['item_code'],
                ':comp'      => $orgScope['company_code'] ?? '',
                ':div'       => $orgScope['division_code'] ?? '',
                ':loc'       => $orgScope['location_code'] ?? '',
            ];
            $dupStmt = $custPdo->prepare("
                SELECT item_id FROM public.items
                WHERE LOWER(TRIM(item_code)) = LOWER(:item_code)
                  AND LOWER(TRIM(COALESCE(company_code, ''))) = LOWER(:comp)
                  AND LOWER(TRIM(COALESCE(division_code, ''))) = LOWER(:div)
                  AND LOWER(TRIM(COALESCE(location_code, ''))) = LOWER(:loc)
                LIMIT 1
            ");
            $dupStmt->execute($dupParams);
            if ($dupStmt->fetchColumn()) {
                rmApiRespond([
                    'success'    => false,
                    'error_code' => 'DUPLICATE_ITEM_CODE',
                    'message'    => "Material Code '{$data['item_code']}' already exists in this organisation scope.",
                    'errors'     => ['item_code' => "Material Code '{$data['item_code']}' already exists."],
                ], 409);
            }

            $insStmt = $custPdo->prepare("
                INSERT INTO public.items (
                    customer_code, company_code, division_code, location_code,
                    item_type, category, item_group_code, item_group_name,
                    item_code, item_name, unit_of_measure, grade,
                    net_weight_kg, gross_weight_kg, std_yield_pct,
                    status, created_by, created_at, modified_by, modified_at
                ) VALUES (
                    :customer_code, :company_code, :division_code, :location_code,
                    :item_type, :category, :item_group_code, :item_group_name,
                    :item_code, :item_name, :unit_of_measure, :grade,
                    :net_weight_kg, :gross_weight_kg, :std_yield_pct,
                    :status, :created_by, CURRENT_TIMESTAMP, :modified_by, CURRENT_TIMESTAMP
                )
                RETURNING {$selectCols}
            ");
            $insStmt->bindValue(':customer_code', $orgScope['customer_code'], $orgScope['customer_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':company_code', $orgScope['company_code'], $orgScope['company_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':division_code', $orgScope['division_code'], $orgScope['division_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':location_code', $orgScope['location_code'], $orgScope['location_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':item_type', RM_CANONICAL_ITEM_TYPE, PDO::PARAM_STR);
            $insStmt->bindValue(':category', $data['category'], $data['category'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':item_group_code', $data['item_group_code'], $data['item_group_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':item_group_name', $data['item_group_name'], $data['item_group_name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':item_code', $data['item_code'], PDO::PARAM_STR);
            $insStmt->bindValue(':item_name', $data['item_name'], PDO::PARAM_STR);
            $insStmt->bindValue(':unit_of_measure', $data['unit_of_measure'], $data['unit_of_measure'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':grade', $data['grade'], $data['grade'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insStmt->bindValue(':net_weight_kg', $data['net_weight_kg']);
            $insStmt->bindValue(':gross_weight_kg', $data['gross_weight_kg']);
            $insStmt->bindValue(':std_yield_pct', $data['std_yield_pct']);
            $insStmt->bindValue(':status', $data['status'], PDO::PARAM_STR);
            $insStmt->bindValue(':created_by', $userId, PDO::PARAM_INT);
            $insStmt->bindValue(':modified_by', $userId, PDO::PARAM_INT);
            $insStmt->execute();
            $created = $insStmt->fetch(PDO::FETCH_ASSOC);

            rmApiLogAudit($userId, $username, $sessionCustomerId, 'RAW_MATERIAL_CREATED', (int)$created['item_id'], $created['item_code'], 'Success', 'Created raw material in public.items');
            rmApiRespond([
                'success' => true,
                'message' => 'Raw material created successfully.',
                'data'    => rmApiFormatRow($created),
            ], 201);

        case 'update':
            if (!$hasItems) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }
            $rawId = trim((string)($requestData['item_id'] ?? ($requestData['id'] ?? '')));
            if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
                rmApiRespond(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'A valid numeric Material ID is required.'], 400);
            }
            $itemId = (int)$rawId;

            $exParams = [':id' => $itemId, ':rm_type' => RM_CANONICAL_ITEM_TYPE];
            $exConds = array_merge(
                ['item_id = :id', "LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)"],
                rmApiBuildOrgWhere($orgScope, $exParams, 'ex')
            );
            $exStmt = $custPdo->prepare("SELECT {$selectCols} FROM public.items WHERE " . implode(' AND ', $exConds) . " LIMIT 1");
            $exStmt->execute($exParams);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }

            $validation = rmApiValidatePayload($requestData, true, $existing);
            if (!$validation['valid']) {
                rmApiRespond([
                    'success'    => false,
                    'error_code' => 'VALIDATION_ERROR',
                    'message'    => 'Please correct the highlighted validation errors.',
                    'errors'     => $validation['errors'],
                ], 422);
            }
            $data = $validation['data'];

            // Duplicate check excluding current row
            $dupStmt = $custPdo->prepare("
                SELECT item_id FROM public.items
                WHERE item_id <> :id
                  AND LOWER(TRIM(item_code)) = LOWER(:item_code)
                  AND LOWER(TRIM(COALESCE(company_code, ''))) = LOWER(:comp)
                  AND LOWER(TRIM(COALESCE(division_code, ''))) = LOWER(:div)
                  AND LOWER(TRIM(COALESCE(location_code, ''))) = LOWER(:loc)
                LIMIT 1
            ");
            $dupStmt->execute([
                ':id'        => $itemId,
                ':item_code' => $data['item_code'],
                ':comp'      => $existing['company_code'] ?? '',
                ':div'       => $existing['division_code'] ?? '',
                ':loc'       => $existing['location_code'] ?? '',
            ]);
            if ($dupStmt->fetchColumn()) {
                rmApiRespond([
                    'success'    => false,
                    'error_code' => 'DUPLICATE_ITEM_CODE',
                    'message'    => "Material Code '{$data['item_code']}' already exists in this organisation scope.",
                    'errors'     => ['item_code' => "Material Code '{$data['item_code']}' already exists."],
                ], 409);
            }

            $updStmt = $custPdo->prepare("
                UPDATE public.items SET
                    item_code       = :item_code,
                    item_name       = :item_name,
                    category        = :category,
                    item_group_code = :item_group_code,
                    item_group_name = :item_group_name,
                    unit_of_measure = :unit_of_measure,
                    grade           = :grade,
                    net_weight_kg   = :net_weight_kg,
                    gross_weight_kg = :gross_weight_kg,
                    std_yield_pct   = :std_yield_pct,
                    status          = :status,
                    modified_by     = :modified_by,
                    modified_at     = CURRENT_TIMESTAMP
                WHERE item_id = :id
                RETURNING {$selectCols}
            ");
            $updStmt->bindValue(':item_code', $data['item_code'], PDO::PARAM_STR);
            $updStmt->bindValue(':item_name', $data['item_name'], PDO::PARAM_STR);
            $updStmt->bindValue(':category', $data['category'], $data['category'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':item_group_code', $data['item_group_code'], $data['item_group_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':item_group_name', $data['item_group_name'], $data['item_group_name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':unit_of_measure', $data['unit_of_measure'], $data['unit_of_measure'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':grade', $data['grade'], $data['grade'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updStmt->bindValue(':net_weight_kg', $data['net_weight_kg']);
            $updStmt->bindValue(':gross_weight_kg', $data['gross_weight_kg']);
            $updStmt->bindValue(':std_yield_pct', $data['std_yield_pct']);
            $updStmt->bindValue(':status', $data['status'], PDO::PARAM_STR);
            $updStmt->bindValue(':modified_by', $userId, PDO::PARAM_INT);
            $updStmt->bindValue(':id', $itemId, PDO::PARAM_INT);
            $updStmt->execute();
            $updated = $updStmt->fetch(PDO::FETCH_ASSOC);

            rmApiLogAudit($userId, $username, $sessionCustomerId, 'RAW_MATERIAL_UPDATED', $itemId, $updated['item_code'], 'Success', 'Updated raw material in public.items');
            rmApiRespond([
                'success' => true,
                'message' => 'Raw material updated successfully.',
                'data'    => rmApiFormatRow($updated),
            ]);

        case 'deactivate':
        case 'activate':
        case 'toggle_status':
            if (!$hasItems) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }
            $rawId = trim((string)($requestData['item_id'] ?? ($requestData['id'] ?? '')));
            if ($rawId === '' || !ctype_digit($rawId) || (int)$rawId <= 0) {
                rmApiRespond(['success' => false, 'error_code' => 'INVALID_ID', 'message' => 'A valid numeric Material ID is required.'], 400);
            }
            $itemId = (int)$rawId;

            $exParams = [':id' => $itemId, ':rm_type' => RM_CANONICAL_ITEM_TYPE];
            $exConds = array_merge(
                ['item_id = :id', "LOWER(TRIM(COALESCE(item_type, ''))) = LOWER(:rm_type)"],
                rmApiBuildOrgWhere($orgScope, $exParams, 'st')
            );
            $exStmt = $custPdo->prepare("SELECT item_id, item_code, status FROM public.items WHERE " . implode(' AND ', $exConds) . " LIMIT 1");
            $exStmt->execute($exParams);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                rmApiRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Raw Material record not found.'], 404);
            }

            if ($rawAction === 'deactivate') {
                $newStatus = 'Inactive';
            } elseif ($rawAction === 'activate') {
                $newStatus = 'Active';
            } else {
                $newStatus = (strcasecmp(trim((string)($existing['status'] ?? 'Active')), 'Active') === 0) ? 'Inactive' : 'Active';
            }

            $stUpd = $custPdo->prepare("
                UPDATE public.items
                SET status = :status, modified_by = :uid, modified_at = CURRENT_TIMESTAMP
                WHERE item_id = :id
                RETURNING {$selectCols}
            ");
            $stUpd->execute([':status' => $newStatus, ':uid' => $userId, ':id' => $itemId]);
            $updated = $stUpd->fetch(PDO::FETCH_ASSOC);

            rmApiLogAudit($userId, $username, $sessionCustomerId, 'RAW_MATERIAL_STATUS_CHANGED', $itemId, $updated['item_code'], 'Success', "Changed status to '{$newStatus}'");
            rmApiRespond([
                'success' => true,
                'message' => "Raw material marked as {$newStatus}.",
                'data'    => rmApiFormatRow($updated),
            ]);
    }
} catch (Throwable $e) {
    error_log("raw_material_master_api.php error (action={$rawAction}, cid={$sessionCustomerId}): " . $e->getMessage());
    rmApiRespond([
        'success'    => false,
        'error_code' => 'SERVER_ERROR',
        'message'    => 'A database error occurred while processing the Raw Material Master request.',
    ], 500);
}
