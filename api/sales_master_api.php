<?php
/**
 * Cost360 - Sales Master Read-Only REST API (Phase 3)
 *
 * Fetches customer-specific sales records, filtered aggregate summary KPIs,
 * and distinct sales_type dropdown options from `public.sales` in the
 * currently selected customer's dedicated PostgreSQL database.
 *
 * Strictly enforces:
 *   - Authentication (`isLoggedIn()` / `getAuthUser()`)
 *   - RBAC (`SALES_MASTER` menu access / `can_view` permission)
 *   - Multi-tenant physical database isolation (`getCustomerDbConnection()`)
 *   - Read-only GET operations with PDO prepared statements
 *   - Zero exposure of internal SQL errors, credentials, or database names
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$salesApiResponseSent = false;

function salesApiRespond(array $payload, int $statusCode = 200): void {
    global $salesApiResponseSent;
    $salesApiResponseSent = true;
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
    global $salesApiResponseSent;
    if ($salesApiResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("sales_master_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        salesApiRespond([
            'success'    => false,
            'error_code' => 'SERVER_ERROR',
            'message'    => 'An unexpected server error occurred while processing the Sales Master request.',
        ], 500);
    }
});

/**
 * Escapes LIKE/ILIKE wildcard characters (%, _, and escape char !) for safe partial matching.
 * Uses '!' instead of '\' so PHP's PDO parser (with ATTR_EMULATE_PREPARES=false) never
 * misinterprets a closing quote under PostgreSQL standard_conforming_strings.
 */
function salesApiEscapeLike(string $value): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Validates strict YYYY-MM-DD date format. Returns null if invalid.
 */
function salesApiValidateDate(string $value): ?string {
    $trimmed = trim($value);
    if ($trimmed === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $trimmed);
    if (!$dt || $dt->format('Y-m-d') !== $trimmed) {
        return null;
    }
    return $trimmed;
}

/**
 * Builds parameterized SQL WHERE clause and bound params for all 7 filters.
 */
function salesApiBuildFilters(array $query): array {
    $conditions = [];
    $params = [];

    // 1. Global Search (case-insensitive partial match across key text + numeric fields)
    $search = trim((string)($query['search'] ?? ''));
    if ($search !== '') {
        if (strlen($search) > 200) {
            $search = substr($search, 0, 200);
        }
        $pattern = '%' . salesApiEscapeLike($search) . '%';
        $searchFields = [
            "COALESCE(inv_no, '')",
            "COALESCE(customer, '')",
            "COALESCE(gst_no, '')",
            "COALESCE(staten, '')",
            "COALESCE(iname, '')",
            "COALESCE(hscode, '')",
            "COALESCE(unit, '')",
            "COALESCE(sales_type, '')",
            "COALESCE(cpartno, '')",
            "COALESCE(fg_code, '')",
            "COALESCE(CAST(invoice_amt AS TEXT), '')",
            "COALESCE(CAST(iamount AS TEXT), '')",
            "COALESCE(CAST(iqtyout AS TEXT), '')",
            "COALESCE(CAST(irate AS TEXT), '')",
        ];
        $orParts = [];
        foreach ($searchFields as $i => $expr) {
            $paramName = ":search_{$i}";
            $orParts[] = "{$expr} ILIKE {$paramName} ESCAPE '!'";
            $params[$paramName] = $pattern;
        }
        $conditions[] = '(' . implode(' OR ', $orParts) . ')';
    }

    // 2. Invoice Number (partial, case-insensitive)
    $invNo = trim((string)($query['inv_no'] ?? ''));
    if ($invNo !== '') {
        $conditions[] = "COALESCE(inv_no, '') ILIKE :inv_no ESCAPE '!'";
        $params[':inv_no'] = '%' . salesApiEscapeLike(substr($invNo, 0, 100)) . '%';
    }

    // 3. Customer Name (partial, case-insensitive)
    $customer = trim((string)($query['customer'] ?? ''));
    if ($customer !== '') {
        $conditions[] = "COALESCE(customer, '') ILIKE :customer ESCAPE '!'";
        $params[':customer'] = '%' . salesApiEscapeLike(substr($customer, 0, 255)) . '%';
    }

    // 4. GST Number (partial, case-insensitive)
    $gstNo = trim((string)($query['gst_no'] ?? ''));
    if ($gstNo !== '') {
        $conditions[] = "COALESCE(gst_no, '') ILIKE :gst_no ESCAPE '!'";
        $params[':gst_no'] = '%' . salesApiEscapeLike(substr($gstNo, 0, 30)) . '%';
    }

    // 5. Invoice Date From (inclusive)
    $rawFrom = trim((string)($query['inv_dt_from'] ?? ''));
    $dateFrom = salesApiValidateDate($rawFrom);
    if ($dateFrom === null) {
        return ['error' => 'Invalid Invoice Date From format. Expected YYYY-MM-DD.'];
    }
    if ($dateFrom !== '') {
        $conditions[] = 'inv_dt >= :inv_dt_from';
        $params[':inv_dt_from'] = $dateFrom;
    }

    // 6. Invoice Date To (inclusive)
    $rawTo = trim((string)($query['inv_dt_to'] ?? ''));
    $dateTo = salesApiValidateDate($rawTo);
    if ($dateTo === null) {
        return ['error' => 'Invalid Invoice Date To format. Expected YYYY-MM-DD.'];
    }
    if ($dateTo !== '') {
        $conditions[] = 'inv_dt <= :inv_dt_to';
        $params[':inv_dt_to'] = $dateTo;
    }

    if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
        return ['error' => 'Invoice Date From cannot be after Invoice Date To.'];
    }

    // 7. Sales Type (case-insensitive trimmed exact match)
    $salesType = trim((string)($query['sales_type'] ?? ''));
    if ($salesType !== '') {
        $conditions[] = "LOWER(TRIM(COALESCE(sales_type, ''))) = LOWER(:sales_type)";
        $params[':sales_type'] = substr($salesType, 0, 50);
    }

    return [
        'where_sql'   => empty($conditions) ? '' : ('WHERE ' . implode(' AND ', $conditions)),
        'params'      => $params,
        'has_filters' => !empty($conditions),
    ];
}

/**
 * Fetches aggregate summary metrics from public.sales respecting active filters.
 */
function salesApiFetchSummary(PDO $custPdo, string $whereSql, array $params): array {
    $sql = "
        SELECT
            COUNT(*)::bigint AS total_records,
            COUNT(DISTINCT NULLIF(TRIM(inv_no), ''))::bigint AS unique_invoices,
            COUNT(DISTINCT NULLIF(TRIM(customer), ''))::bigint AS unique_customers,
            COALESCE(SUM(invoice_amt), 0)::numeric(24,6) AS total_invoice_amt
        FROM public.sales
        {$whereSql}
    ";
    $stmt = $custPdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'total_records'     => (int)($row['total_records'] ?? 0),
        'unique_invoices'   => (int)($row['unique_invoices'] ?? 0),
        'unique_customers'  => (int)($row['unique_customers'] ?? 0),
        'total_invoice_amt' => (string)($row['total_invoice_amt'] ?? '0'),
    ];
}

/**
 * Fetches distinct non-empty sales_type values from public.sales.
 */
function salesApiFetchSalesTypes(PDO $custPdo): array {
    $stmt = $custPdo->query("
        SELECT DISTINCT TRIM(sales_type) AS sales_type
        FROM public.sales
        WHERE sales_type IS NOT NULL
          AND TRIM(sales_type) <> ''
        ORDER BY sales_type ASC
    ");
    $types = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $val) {
        $str = (string)$val;
        if ($str !== '') {
            $types[] = $str;
        }
    }
    return $types;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

// 1. Read-Only HTTP Method Check
$httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($httpMethod !== 'GET') {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => 'Sales Master API is read-only and supports GET requests only.',
    ], 405);
}

// 2. Authentication Guard
if (!isLoggedIn()) {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access the Sales Master API.',
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
if ($userId <= 0) {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Unable to verify authenticated user session.',
    ], 401);
}

// 3. RBAC Authorization Check (SALES_MASTER)
$menuCode = 'SALES_MASTER';
$isPlatform = isPlatformAdmin($userId);
$isCma = isCmaAdmin($userId);

if (!$isPlatform && !$isCma && !userHasPermission('VIEW', $menuCode, $userId) && !userHasMenuAccess($menuCode, $userId)) {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'FORBIDDEN',
        'message'    => 'Access Denied: Your role is not authorized to view Sales Master.',
    ], 403);
}

// 4. Strict Tenant / Customer Database Resolution (never trust unvalidated client customer_id)
$sessionCustomerId = 0;
if (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
    $sessionCustomerId = (int)$_SESSION['active_customer_id'];
} elseif (function_exists('getUserCustomerTenantId')) {
    $sessionCustomerId = (int)getUserCustomerTenantId($userId);
}

if ($sessionCustomerId <= 0) {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'NO_ACTIVE_CUSTOMER',
        'message'    => 'No active customer selected. Please select a customer to view sales records.',
    ], 400);
}

// Reject any attempt to override tenant via query parameter
if (array_key_exists('customer_id', $_GET) && trim((string)$_GET['customer_id']) !== '') {
    $requestedRaw = trim((string)$_GET['customer_id']);
    if (!ctype_digit($requestedRaw) || (int)$requestedRaw !== $sessionCustomerId) {
        salesApiRespond([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => 'Access Denied: Cannot query sales data outside the currently selected customer context.',
        ], 403);
    }
}

if (!userCanAccessCustomerDb($userId, $sessionCustomerId)) {
    salesApiRespond([
        'success'    => false,
        'error_code' => 'TENANT_ISOLATION_VIOLATION',
        'message'    => 'Access Denied: You are not authorized to access the selected customer database.',
    ], 403);
}

try {
    $custPdo = getCustomerDbConnection($sessionCustomerId, $userId);

    // Defense-in-depth: guarantee we are NOT connected to the central platform DB
    $cfg = resolveDbEnvConfig();
    $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
    $actualDb = strtolower(trim((string)$custPdo->query('SELECT current_database()')->fetchColumn()));
    if ($actualDb === '' || ($centralDb !== '' && $actualDb === $centralDb) || in_array($actualDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)) {
        error_log("sales_master_api.php blocked central/system DB access (user_id={$userId}, cid={$sessionCustomerId})");
        salesApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_TENANT_DB',
            'message'    => 'Unable to connect to the selected customer database.',
        ], 500);
    }
} catch (Throwable $e) {
    error_log("sales_master_api.php DB connection error (cid={$sessionCustomerId}, uid={$userId}): " . $e->getMessage());
    salesApiRespond([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_UNAVAILABLE',
        'message'    => 'Unable to connect to the selected customer database. Please try again later.',
    ], 500);
}

// 5. Execute Read-Only Operation
$action = strtolower(trim((string)($_GET['action'] ?? 'list')));

try {
    if ($action === 'sales_types') {
        $salesTypes = salesApiFetchSalesTypes($custPdo);
        salesApiRespond([
            'success'     => true,
            'sales_types' => $salesTypes,
        ]);
    }

    // Build validated filters for `summary` and `list`
    $filterResult = salesApiBuildFilters($_GET);
    if (isset($filterResult['error'])) {
        salesApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_FILTER',
            'message'    => $filterResult['error'],
        ], 400);
    }

    $whereSql   = $filterResult['where_sql'];
    $params     = $filterResult['params'];
    $hasFilters = $filterResult['has_filters'];

    if ($action === 'summary') {
        $summary = salesApiFetchSummary($custPdo, $whereSql, $params);
        salesApiRespond([
            'success' => true,
            'summary' => $summary,
        ]);
    }

    if ($action !== 'list') {
        salesApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_ACTION',
            'message'    => 'Unsupported action. Allowed actions: list, summary, sales_types.',
        ], 400);
    }

    // 6. Validate Pagination Parameters
    $allowedPageSizes = [25, 50, 100, 250];
    $rawPage = trim((string)($_GET['page'] ?? '1'));
    if ($rawPage === '' || !ctype_digit($rawPage) || (int)$rawPage < 1) {
        salesApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_PAGINATION',
            'message'    => 'Invalid page parameter. Must be a positive integer.',
        ], 400);
    }
    $page = (int)$rawPage;

    $rawLimit = trim((string)($_GET['limit'] ?? ($_GET['page_size'] ?? '25')));
    if ($rawLimit === '' || !ctype_digit($rawLimit) || !in_array((int)$rawLimit, $allowedPageSizes, true)) {
        salesApiRespond([
            'success'    => false,
            'error_code' => 'INVALID_PAGINATION',
            'message'    => 'Invalid page size. Allowed values: 25, 50, 100, 250.',
        ], 400);
    }
    $pageSize = (int)$rawLimit;

    // 7. Fetch Filtered Summary + Total Count (single aggregate query)
    $summary = salesApiFetchSummary($custPdo, $whereSql, $params);
    $totalRecords = $summary['total_records'];
    $totalPages = $totalRecords > 0 ? (int)ceil($totalRecords / $pageSize) : 0;

    // Clamp offset safely without fetching unnecessary rows when beyond last page
    $records = [];
    if ($totalRecords > 0 && $page <= $totalPages) {
        $offset = ($page - 1) * $pageSize;
        $dataSql = "
            SELECT
                sales_id,
                inv_no,
                inv_dt,
                customer,
                gst_no,
                staten,
                iname,
                hscode,
                iqtyout,
                unit,
                irate,
                disc,
                invoice_amt,
                iamount,
                tool_cost,
                cgst_rt,
                cgst_amt,
                sgst_rate,
                sgst_amt,
                igst_rt,
                igst_amt,
                transport_cost,
                sales_type,
                cpartno,
                fg_code
            FROM public.sales
            {$whereSql}
            ORDER BY sales_id DESC
            LIMIT :_limit OFFSET :_offset
        ";

        $dataStmt = $custPdo->prepare($dataSql);
        foreach ($params as $key => $value) {
            $dataStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $dataStmt->bindValue(':_limit', $pageSize, PDO::PARAM_INT);
        $dataStmt->bindValue(':_offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();
        $records = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Determine whether customer sales table has any records at all (distinguishes empty table vs no filter match)
    if ($totalRecords > 0) {
        $hasAnyRecords = true;
    } elseif (!$hasFilters) {
        $hasAnyRecords = false;
    } else {
        $hasAnyRecords = (bool)$custPdo->query('SELECT EXISTS (SELECT 1 FROM public.sales LIMIT 1)')->fetchColumn();
    }

    // Distinct non-empty sales_type options for the filter dropdown
    $salesTypes = $hasAnyRecords ? salesApiFetchSalesTypes($custPdo) : [];

    salesApiRespond([
        'success' => true,
        'records' => $records,
        'pagination' => [
            'current_page'  => $page,
            'page_size'     => $pageSize,
            'total_records' => $totalRecords,
            'total_pages'   => $totalPages,
        ],
        'summary' => $summary,
        'sales_types' => $salesTypes,
        'has_any_records' => $hasAnyRecords,
    ]);
} catch (Throwable $e) {
    error_log("sales_master_api.php query error (cid={$sessionCustomerId}, uid={$userId}, action={$action}): " . $e->getMessage());
    salesApiRespond([
        'success'    => false,
        'error_code' => 'QUERY_FAILED',
        'message'    => 'Unable to retrieve sales records right now. Please try again later.',
    ], 500);
}
