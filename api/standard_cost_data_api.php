<?php
/**
 * Cost360 - Standard Cost Data Read-Only REST API
 *
 * Consolidates information from three independent customer-specific tables:
 *   1. public.product_master  (match key: product_code)
 *   2. public.routing         (match key: product_code)
 *   3. public.sales           (match key: fg_code)
 *
 * STRICT RULES:
 *   - NO cpartno fallback matching. Exact Product Code equality only.
 *   - Independent CTE pre-aggregation for Routing and Sales prevents Cartesian inflation.
 *   - LEFT JOIN onto product_master ensures exactly 1 summary row per Product Code.
 *   - Sales date filters apply strictly inside sales_agg (never drop Product Master rows).
 *   - Graceful degradation when public.routing (or public.sales) is absent in a customer DB.
 *   - Strict authentication, RBAC, and active-customer DB isolation (never defaults to cid=1).
 *   - Preserves PostgreSQL NUMERIC precision (no unnecessary float rounding).
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$scdResponseSent = false;

function scdRespond(array $payload, int $statusCode = 200): void {
    global $scdResponseSent;
    $scdResponseSent = true;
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
    global $scdResponseSent;
    if ($scdResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("standard_cost_data_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        scdRespond([
            'success'    => false,
            'error_code' => 'SERVER_ERROR',
            'message'    => 'An unexpected server error occurred while processing the Standard Cost Data request.',
        ], 500);
    }
});

function scdEscapeLike(string $value): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

function scdValidateDate(string $value): ?string {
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

function scdTableExists(PDO $pdo, string $tableName): bool {
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = :t
        LIMIT 1
    ");
    $stmt->execute([':t' => $tableName]);
    return (bool)$stmt->fetchColumn();
}

function scdGetColumns(PDO $pdo, string $tableName): array {
    $stmt = $pdo->prepare("
        SELECT column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = :t
    ");
    $stmt->execute([':t' => $tableName]);
    return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
}

/**
 * Checks whether the authenticated user may view Standard Cost Data.
 * Allows CMA Admin, Customer Admin, Auditor/Reviewer (read-only), or any user
 * explicitly granted STANDARD_COST_DATA VIEW permission via RBAC.
 */
function scdCanView(int $userId): bool {
    if ($userId <= 0) return false;
    if (isCmaAdmin($userId)) return true;
    $role = getCurrentUserRole($userId);
    if (!$role) return false;
    $code = strtoupper(trim((string)($role['role_code'] ?? '')));
    $name = strtoupper(trim((string)($role['role_name'] ?? '')));
    if (in_array($code, ['CUSTOMER_ADMIN', 'AUDITOR'], true) || in_array($name, ['CUSTOMER ADMINISTRATOR', 'AUDITOR / REVIEWER'], true)) {
        return true;
    }
    // Exact menu_code RBAC check (avoids substring match with STANDARD_COST)
    $roleId = (int)($role['role_id'] ?? 0);
    if ($roleId <= 0) return false;
    try {
        $gp = getDbConnection();
        $stmt = $gp->prepare("
            SELECT 1
            FROM public.role_menu rm
            JOIN public.menus m ON m.menu_id = rm.menu_id
            WHERE rm.role_id = :rid
              AND UPPER(TRIM(m.menu_code)) = 'STANDARD_COST_DATA'
              AND rm.is_active = TRUE
              AND rm.can_view = TRUE
            LIMIT 1
        ");
        $stmt->execute([':rid' => $roleId]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Builds the core pre-aggregated CTE SQL used by `list` and `summary`.
 * Routing and Sales are ALWAYS aggregated independently by exact Product Code
 * BEFORE joining to public.product_master — preventing Cartesian row explosion.
 */
function scdBuildConsolidatedCte(bool $hasRouting, array $routingCols, bool $hasSales, array $salesCols, string $salesDateWhere, array &$params): string {
    $routingHasUnit  = $hasRouting && isset($routingCols['op_time_unit']);
    $routingHasHours = $hasRouting && isset($routingCols['op_time_hours']);
    $routingHasTime  = $hasRouting && isset($routingCols['op_time']);
    $routingHasPlant = $hasRouting && isset($routingCols['plant_name']);
    $routingHasLoc   = $hasRouting && isset($routingCols['location_code']);

    if ($hasRouting) {
        $plantExpr = $routingHasPlant
            ? ($routingHasLoc
                ? "NULLIF(STRING_AGG(DISTINCT NULLIF(TRIM(COALESCE(NULLIF(plant_name, ''), location_code, '')), ''), ', ' ORDER BY NULLIF(TRIM(COALESCE(NULLIF(plant_name, ''), location_code, '')), '')), '')"
                : "NULLIF(STRING_AGG(DISTINCT NULLIF(TRIM(COALESCE(plant_name, '')), ''), ', ' ORDER BY NULLIF(TRIM(COALESCE(plant_name, '')), '')), '')")
            : ($routingHasLoc
                ? "NULLIF(STRING_AGG(DISTINCT NULLIF(TRIM(COALESCE(location_code, '')), ''), ', ' ORDER BY NULLIF(TRIM(COALESCE(location_code, '')), '')), '')"
                : "NULL::text");

        $opTimeHoursExpr = ($routingHasHours && $routingHasUnit)
            ? "SUM(op_time_hours) FILTER (WHERE op_time_hours IS NOT NULL AND op_time_unit IS NOT NULL)"
            : "NULL::numeric";

        $incompleteCountExpr = ($routingHasTime && $routingHasUnit && $routingHasHours)
            ? "COUNT(id) FILTER (WHERE op_time IS NULL OR op_time_unit IS NULL OR op_time_hours IS NULL)"
            : ($routingHasTime
                ? "COUNT(id) FILTER (WHERE op_time IS NULL)"
                : "COUNT(id)");

        $missingUnitExpr = $routingHasUnit
            ? "COUNT(id) FILTER (WHERE op_time_unit IS NULL)"
            : "COUNT(id)";

        $routingCte = "
            routing_agg AS (
                SELECT
                    product_code,
                    COUNT(id)::bigint AS operation_count,
                    {$opTimeHoursExpr} AS total_op_time_hours,
                    {$incompleteCountExpr}::bigint AS incomplete_ops_count,
                    {$missingUnitExpr}::bigint AS missing_unit_ops_count,
                    {$plantExpr} AS plants
                FROM public.routing
                WHERE product_code IS NOT NULL AND product_code <> ''
                GROUP BY product_code
            )
        ";
    } else {
        $routingCte = "
            routing_agg AS (
                SELECT
                    NULL::varchar(100) AS product_code,
                    0::bigint AS operation_count,
                    NULL::numeric AS total_op_time_hours,
                    0::bigint AS incomplete_ops_count,
                    0::bigint AS missing_unit_ops_count,
                    NULL::text AS plants
                WHERE FALSE
            )
        ";
    }

    if ($hasSales) {
        $salesCte = "
            sales_agg AS (
                SELECT
                    fg_code AS product_code,
                    COUNT(DISTINCT NULLIF(TRIM(inv_no), ''))::bigint AS invoice_count,
                    COUNT(sales_id)::bigint AS sales_line_count,
                    SUM(iqtyout) AS total_sales_qty,
                    CASE
                        WHEN SUM(iqtyout) FILTER (WHERE irate IS NOT NULL AND iqtyout IS NOT NULL AND iqtyout <> 0) IS NOT NULL
                         AND SUM(iqtyout) FILTER (WHERE irate IS NOT NULL AND iqtyout IS NOT NULL AND iqtyout <> 0) <> 0
                        THEN (
                            SUM(irate * iqtyout) FILTER (WHERE irate IS NOT NULL AND iqtyout IS NOT NULL AND iqtyout <> 0)
                            / SUM(iqtyout) FILTER (WHERE irate IS NOT NULL AND iqtyout IS NOT NULL AND iqtyout <> 0)
                        )::numeric(20,6)
                        ELSE NULL::numeric
                    END AS weighted_avg_rate,
                    SUM(iamount) AS total_basic_amount,
                    SUM(invoice_amt) AS total_invoice_amount,
                    MAX(inv_dt) AS latest_invoice_date,
                    COUNT(DISTINCT NULLIF(TRIM(customer), ''))::bigint AS customer_count
                FROM public.sales
                WHERE fg_code IS NOT NULL AND fg_code <> ''
                {$salesDateWhere}
                GROUP BY fg_code
            )
        ";
    } else {
        $salesCte = "
            sales_agg AS (
                SELECT
                    NULL::varchar(100) AS product_code,
                    0::bigint AS invoice_count,
                    0::bigint AS sales_line_count,
                    NULL::numeric AS total_sales_qty,
                    NULL::numeric AS weighted_avg_rate,
                    NULL::numeric AS total_basic_amount,
                    NULL::numeric AS total_invoice_amount,
                    NULL::date AS latest_invoice_date,
                    0::bigint AS customer_count
                WHERE FALSE
            )
        ";
    }

    return "
        WITH
        {$routingCte},
        {$salesCte},
        consolidated AS (
            SELECT
                pm.id AS product_id,
                pm.product_code,
                pm.product_name,
                pm.part_no,
                pm.uom,
                pm.grade,
                pm.net_weight_kg,
                pm.pour_weight_kg,
                pm.scrap_weight,
                pm.std_yield_pct,

                r.plants,
                r.operation_count,
                r.total_op_time_hours,
                COALESCE(r.incomplete_ops_count, 0) AS incomplete_ops_count,
                COALESCE(r.missing_unit_ops_count, 0) AS missing_unit_ops_count,

                s.invoice_count,
                s.sales_line_count,
                s.total_sales_qty,
                s.weighted_avg_rate,
                s.total_basic_amount,
                s.total_invoice_amount,
                s.latest_invoice_date,
                s.customer_count,

                'Matched'::text AS product_master_status,
                CASE
                    WHEN r.operation_count IS NULL OR r.operation_count = 0 THEN 'No Routing'
                    WHEN r.incomplete_ops_count > 0 THEN 'Incomplete Routing Data'
                    ELSE 'Matched'
                END AS routing_status,
                CASE
                    WHEN r.operation_count IS NULL OR r.operation_count = 0 THEN 'No Routing'
                    WHEN r.missing_unit_ops_count > 0 THEN 'Missing Unit'
                    WHEN r.incomplete_ops_count > 0 THEN 'Incomplete'
                    ELSE 'Complete'
                END AS routing_data_completeness,
                CASE
                    WHEN s.sales_line_count IS NULL OR s.sales_line_count = 0 THEN 'No Sales'
                    ELSE 'Matched'
                END AS sales_status,
                CASE
                    WHEN (r.operation_count IS NULL OR r.operation_count = 0) AND (s.sales_line_count IS NULL OR s.sales_line_count = 0) THEN 'No Routing / No Sales'
                    WHEN r.operation_count IS NULL OR r.operation_count = 0 THEN 'No Routing'
                    WHEN r.incomplete_ops_count > 0 THEN 'Incomplete Routing Data'
                    WHEN s.sales_line_count IS NULL OR s.sales_line_count = 0 THEN 'No Sales'
                    ELSE 'Matched'
                END AS overall_status
            FROM public.product_master pm
            LEFT JOIN routing_agg r ON r.product_code = pm.product_code
            LEFT JOIN sales_agg   s ON s.product_code = pm.product_code
        )
    ";
}

function scdBuildFilters(array $query, bool $hasSales): array {
    $outerConds = [];
    $salesConds = [];
    $params = [];

    // Sales date range filters apply strictly inside sales_agg (never drop products)
    $rawFrom = trim((string)($query['sales_date_from'] ?? ''));
    $dateFrom = scdValidateDate($rawFrom);
    if ($dateFrom === null) return ['error' => 'Invalid Sales Date From format. Expected YYYY-MM-DD.'];
    if ($dateFrom !== '' && $hasSales) {
        $salesConds[] = 'inv_dt >= :sales_date_from';
        $params[':sales_date_from'] = $dateFrom;
    }

    $rawTo = trim((string)($query['sales_date_to'] ?? ''));
    $dateTo = scdValidateDate($rawTo);
    if ($dateTo === null) return ['error' => 'Invalid Sales Date To format. Expected YYYY-MM-DD.'];
    if ($dateTo !== '' && $hasSales) {
        $salesConds[] = 'inv_dt <= :sales_date_to';
        $params[':sales_date_to'] = $dateTo;
    }
    if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
        return ['error' => 'Sales Date From cannot be after Sales Date To.'];
    }

    // Global search
    $search = trim((string)($query['search'] ?? ''));
    if ($search !== '') {
        $pattern = '%' . scdEscapeLike(substr($search, 0, 200)) . '%';
        $outerConds[] = "(COALESCE(product_code, '') ILIKE :search ESCAPE '!' OR COALESCE(product_name, '') ILIKE :search ESCAPE '!' OR COALESCE(part_no, '') ILIKE :search ESCAPE '!' OR COALESCE(grade, '') ILIKE :search ESCAPE '!' OR COALESCE(plants, '') ILIKE :search ESCAPE '!')";
        $params[':search'] = $pattern;
    }

    $productCode = trim((string)($query['product_code'] ?? ''));
    if ($productCode !== '') {
        $outerConds[] = "COALESCE(product_code, '') ILIKE :f_product_code ESCAPE '!'";
        $params[':f_product_code'] = '%' . scdEscapeLike(substr($productCode, 0, 100)) . '%';
    }

    $productName = trim((string)($query['product_name'] ?? ''));
    if ($productName !== '') {
        $outerConds[] = "COALESCE(product_name, '') ILIKE :f_product_name ESCAPE '!'";
        $params[':f_product_name'] = '%' . scdEscapeLike(substr($productName, 0, 200)) . '%';
    }

    $partNo = trim((string)($query['part_no'] ?? ''));
    if ($partNo !== '') {
        $outerConds[] = "COALESCE(part_no, '') ILIKE :f_part_no ESCAPE '!'";
        $params[':f_part_no'] = '%' . scdEscapeLike(substr($partNo, 0, 100)) . '%';
    }

    $grade = trim((string)($query['grade'] ?? ''));
    if ($grade !== '') {
        $outerConds[] = "COALESCE(grade, '') = :f_grade";
        $params[':f_grade'] = $grade;
    }

    $plant = trim((string)($query['plant'] ?? ''));
    if ($plant !== '') {
        $outerConds[] = "COALESCE(plants, '') ILIKE :f_plant ESCAPE '!'";
        $params[':f_plant'] = '%' . scdEscapeLike(substr($plant, 0, 120)) . '%';
    }

    $routingStatus = trim((string)($query['routing_status'] ?? ''));
    if ($routingStatus !== '') {
        $outerConds[] = "routing_status = :f_routing_status";
        $params[':f_routing_status'] = $routingStatus;
    }

    $salesStatus = trim((string)($query['sales_status'] ?? ''));
    if ($salesStatus !== '') {
        $outerConds[] = "sales_status = :f_sales_status";
        $params[':f_sales_status'] = $salesStatus;
    }

    $overallStatus = trim((string)($query['overall_status'] ?? ''));
    if ($overallStatus !== '') {
        $outerConds[] = "overall_status = :f_overall_status";
        $params[':f_overall_status'] = $overallStatus;
    }

    return [
        'sales_date_where' => empty($salesConds) ? '' : ('AND ' . implode(' AND ', $salesConds)),
        'outer_where'      => empty($outerConds) ? '' : ('WHERE ' . implode(' AND ', $outerConds)),
        'params'           => $params,
    ];
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

// 1. Read-Only HTTP Method Check
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    scdRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => 'Standard Cost Data API is read-only and supports GET requests only.',
    ], 405);
}

// 2. Authentication Check
if (!isLoggedIn()) {
    scdRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access Standard Cost Data.',
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
if ($userId <= 0) {
    scdRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Unable to verify authenticated user session.',
    ], 401);
}

// 3. RBAC Check
if (!scdCanView($userId)) {
    scdRespond([
        'success'    => false,
        'error_code' => 'FORBIDDEN',
        'message'    => 'Access Denied: You are not authorized to view Standard Cost Data.',
    ], 403);
}

// 4. Strict Active Customer Resolution (NEVER silently default to Customer ID 1)
$sessionCustomerId = 0;
if (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
    $sessionCustomerId = (int)$_SESSION['active_customer_id'];
}
if ($sessionCustomerId <= 0) {
    scdRespond([
        'success'    => false,
        'error_code' => 'NO_ACTIVE_CUSTOMER',
        'message'    => 'No active customer selected. Please select a customer context to view Standard Cost Data.',
    ], 400);
}

// Block any attempt to override customer_id from the frontend
if (array_key_exists('customer_id', $_GET) && trim((string)$_GET['customer_id']) !== '') {
    $reqCid = trim((string)$_GET['customer_id']);
    if (!ctype_digit($reqCid) || (int)$reqCid !== $sessionCustomerId) {
        scdRespond([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => 'Access Denied: Cannot query Standard Cost Data outside the active customer context.',
        ], 403);
    }
}

if (!userCanAccessCustomerDb($userId, $sessionCustomerId)) {
    scdRespond([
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
    if ($actualDb === '' || ($centralDb !== '' && $actualDb === $centralDb) || in_array($actualDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)) {
        scdRespond([
            'success'    => false,
            'error_code' => 'INVALID_TENANT_DB',
            'message'    => 'Unable to connect to the dedicated customer database.',
        ], 500);
    }
} catch (Throwable $e) {
    error_log("standard_cost_data_api.php DB error (cid={$sessionCustomerId}): " . $e->getMessage());
    scdRespond([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_UNAVAILABLE',
        'message'    => 'Unable to connect to the active customer database.',
    ], 500);
}

$hasProduct = scdTableExists($custPdo, 'product_master');
$hasRouting = scdTableExists($custPdo, 'routing');
$hasSales   = scdTableExists($custPdo, 'sales');
$routingCols = $hasRouting ? scdGetColumns($custPdo, 'routing') : [];
$salesCols   = $hasSales   ? scdGetColumns($custPdo, 'sales')   : [];

$action = strtolower(trim((string)($_GET['action'] ?? 'list')));

try {
    if (!$hasProduct) {
        if ($action === 'summary') {
            scdRespond([
                'success' => true,
                'tables'  => ['product_master' => false, 'routing' => $hasRouting, 'sales' => $hasSales],
                'summary' => [
                    'total_products' => 0,
                    'products_with_routing' => 0,
                    'products_with_sales' => 0,
                    'products_with_complete_data' => 0,
                    'unmatched_routing_count' => 0,
                    'unmatched_sales_count' => 0,
                ],
            ]);
        }
        if ($action === 'filters') {
            scdRespond([
                'success' => true,
                'filters' => [
                    'grades' => [],
                    'plants' => [],
                    'routing_statuses' => ['Matched', 'Incomplete Routing Data', 'No Routing'],
                    'sales_statuses'   => ['Matched', 'No Sales'],
                    'overall_statuses' => ['Matched', 'Incomplete Routing Data', 'No Routing', 'No Sales', 'No Routing / No Sales'],
                ],
            ]);
        }
        if ($action === 'list') {
            scdRespond([
                'success' => true,
                'tables'  => ['product_master' => false, 'routing' => $hasRouting, 'sales' => $hasSales],
                'records' => [],
                'pagination' => ['current_page' => 1, 'page_size' => 25, 'total_records' => 0, 'total_pages' => 0],
                'message' => 'Product Master table is not provisioned in this customer database yet.',
            ]);
        }
    }

    // ------------------------------------------------------------------
    // ACTION: FILTERS
    // ------------------------------------------------------------------
    if ($action === 'filters') {
        $grades = $custPdo->query("SELECT DISTINCT TRIM(grade) FROM public.product_master WHERE grade IS NOT NULL AND TRIM(grade) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        $plants = [];
        if ($hasRouting && (isset($routingCols['plant_name']) || isset($routingCols['location_code']))) {
            $expr = isset($routingCols['plant_name'])
                ? (isset($routingCols['location_code']) ? "COALESCE(NULLIF(TRIM(plant_name), ''), NULLIF(TRIM(location_code), ''))" : "NULLIF(TRIM(plant_name), '')")
                : "NULLIF(TRIM(location_code), '')";
            $plants = $custPdo->query("SELECT DISTINCT {$expr} FROM public.routing WHERE {$expr} IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        }
        scdRespond([
            'success' => true,
            'tables'  => ['product_master' => $hasProduct, 'routing' => $hasRouting, 'sales' => $hasSales],
            'filters' => [
                'grades' => $grades,
                'plants' => $plants,
                'routing_statuses' => ['Matched', 'Incomplete Routing Data', 'No Routing'],
                'sales_statuses'   => ['Matched', 'No Sales'],
                'overall_statuses' => ['Matched', 'Incomplete Routing Data', 'No Routing', 'No Sales', 'No Routing / No Sales'],
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: SUMMARY (Live KPI values)
    // ------------------------------------------------------------------
    if ($action === 'summary') {
        $filterRes = scdBuildFilters($_GET, $hasSales);
        if (isset($filterRes['error'])) {
            scdRespond(['success' => false, 'error_code' => 'INVALID_FILTER', 'message' => $filterRes['error']], 400);
        }
        $params = $filterRes['params'];
        $cte = scdBuildConsolidatedCte($hasRouting, $routingCols, $hasSales, $salesCols, $filterRes['sales_date_where'], $params);

        $sql = "{$cte}
            SELECT
                COUNT(*)::bigint AS total_products,
                COUNT(*) FILTER (WHERE routing_status <> 'No Routing')::bigint AS products_with_routing,
                COUNT(*) FILTER (WHERE sales_status = 'Matched')::bigint AS products_with_sales,
                COUNT(*) FILTER (WHERE overall_status = 'Matched')::bigint AS products_with_complete_data
            FROM consolidated
            {$filterRes['outer_where']}
        ";
        $stmt = $custPdo->prepare($sql);
        $stmt->execute($params);
        $kpi = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $unmatchedRouting = 0;
        if ($hasRouting) {
            $unmatchedRouting = (int)$custPdo->query("
                SELECT COUNT(*)::bigint
                FROM public.routing r
                LEFT JOIN public.product_master pm ON pm.product_code = r.product_code
                WHERE pm.id IS NULL
            ")->fetchColumn();
        }
        $unmatchedSales = 0;
        if ($hasSales) {
            $unmatchedSales = (int)$custPdo->query("
                SELECT COUNT(*)::bigint
                FROM public.sales s
                LEFT JOIN public.product_master pm ON pm.product_code = s.fg_code
                WHERE pm.id IS NULL
            ")->fetchColumn();
        }

        scdRespond([
            'success' => true,
            'tables'  => ['product_master' => $hasProduct, 'routing' => $hasRouting, 'sales' => $hasSales],
            'summary' => [
                'total_products'              => (int)($kpi['total_products'] ?? 0),
                'products_with_routing'       => (int)($kpi['products_with_routing'] ?? 0),
                'products_with_sales'         => (int)($kpi['products_with_sales'] ?? 0),
                'products_with_complete_data' => (int)($kpi['products_with_complete_data'] ?? 0),
                'unmatched_routing_count'     => $unmatchedRouting,
                'unmatched_sales_count'       => $unmatchedSales,
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: LIST (Paginated, sorted, filtered consolidated table)
    // ------------------------------------------------------------------
    if ($action === 'list') {
        $filterRes = scdBuildFilters($_GET, $hasSales);
        if (isset($filterRes['error'])) {
            scdRespond(['success' => false, 'error_code' => 'INVALID_FILTER', 'message' => $filterRes['error']], 400);
        }

        $allowedPageSizes = [25, 50, 100, 250];
        $page = (isset($_GET['page']) && ctype_digit((string)$_GET['page']) && (int)$_GET['page'] >= 1) ? (int)$_GET['page'] : 1;
        $pageSize = (isset($_GET['limit']) && ctype_digit((string)$_GET['limit']) && in_array((int)$_GET['limit'], $allowedPageSizes, true)) ? (int)$_GET['limit'] : 25;

        $sortAllowlist = [
            'product_code'        => 'product_code',
            'product_name'        => 'product_name',
            'part_no'             => 'part_no',
            'grade'               => 'grade',
            'operation_count'     => 'operation_count',
            'total_op_time_hours' => 'total_op_time_hours',
            'invoice_count'       => 'invoice_count',
            'total_sales_qty'     => 'total_sales_qty',
            'weighted_avg_rate'   => 'weighted_avg_rate',
            'total_basic_amount'  => 'total_basic_amount',
            'total_invoice_amount'=> 'total_invoice_amount',
            'latest_invoice_date' => 'latest_invoice_date',
            'overall_status'      => 'overall_status',
        ];
        $sortKey = strtolower(trim((string)($_GET['sort_by'] ?? 'product_code')));
        $sortCol = $sortAllowlist[$sortKey] ?? 'product_code';
        $sortDir = strtoupper(trim((string)($_GET['sort_dir'] ?? 'ASC'))) === 'DESC' ? 'DESC' : 'ASC';

        $params = $filterRes['params'];
        $cte = scdBuildConsolidatedCte($hasRouting, $routingCols, $hasSales, $salesCols, $filterRes['sales_date_where'], $params);

        $countStmt = $custPdo->prepare("{$cte} SELECT COUNT(*)::bigint FROM consolidated {$filterRes['outer_where']}");
        $countStmt->execute($params);
        $totalRecords = (int)$countStmt->fetchColumn();
        $totalPages = $totalRecords > 0 ? (int)ceil($totalRecords / $pageSize) : 0;

        $records = [];
        if ($totalRecords > 0 && $page <= $totalPages) {
            $offset = ($page - 1) * $pageSize;
            $dataSql = "{$cte}
                SELECT *
                FROM consolidated
                {$filterRes['outer_where']}
                ORDER BY {$sortCol} {$sortDir} NULLS LAST, product_code ASC
                LIMIT :_scd_limit OFFSET :_scd_offset
            ";
            $stmt = $custPdo->prepare($dataSql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->bindValue(':_scd_limit', $pageSize, PDO::PARAM_INT);
            $stmt->bindValue(':_scd_offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        scdRespond([
            'success' => true,
            'tables'  => ['product_master' => $hasProduct, 'routing' => $hasRouting, 'sales' => $hasSales],
            'records' => $records,
            'pagination' => [
                'current_page'  => $page,
                'page_size'     => $pageSize,
                'total_records' => $totalRecords,
                'total_pages'   => $totalPages,
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: DETAILS (Individual Product, Routing ops, Sales rows)
    // ------------------------------------------------------------------
    if ($action === 'details') {
        $productCode = (string)($_GET['product_code'] ?? '');
        if ($productCode === '') {
            scdRespond(['success' => false, 'error_code' => 'MISSING_PRODUCT_CODE', 'message' => 'Parameter product_code is required.'], 400);
        }

        $pStmt = $custPdo->prepare("SELECT * FROM public.product_master WHERE product_code = :pc LIMIT 1");
        $pStmt->execute([':pc' => $productCode]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$product) {
            scdRespond(['success' => false, 'error_code' => 'NOT_FOUND', 'message' => 'Product Code not found in Product Master.'], 404);
        }

        $routingRows = [];
        if ($hasRouting) {
            $uSel = isset($routingCols['op_time_unit']) ? 'op_time_unit' : 'NULL::varchar AS op_time_unit';
            $hSel = isset($routingCols['op_time_hours']) ? 'op_time_hours' : 'NULL::numeric AS op_time_hours';
            $pSel = isset($routingCols['plant_name']) ? 'plant_name' : 'NULL::varchar AS plant_name';
            $lSel = isset($routingCols['location_code']) ? 'location_code' : 'NULL::varchar AS location_code';
            $rStmt = $custPdo->prepare("
                SELECT id, product_code, op_no, op_name, {$pSel}, {$lSel}, op_time, {$uSel}, {$hSel}
                FROM public.routing
                WHERE product_code = :pc
                ORDER BY op_no ASC NULLS LAST, id ASC
            ");
            $rStmt->execute([':pc' => $productCode]);
            foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['op_time_unit'] === null || $r['op_time_unit'] === '') {
                    $r['data_completeness'] = 'Missing Unit';
                } elseif ($r['op_time'] === null || $r['op_time_hours'] === null) {
                    $r['data_completeness'] = 'Incomplete';
                } else {
                    $r['data_completeness'] = 'Complete';
                }
                $routingRows[] = $r;
            }
        }

        $salesRows = [];
        if ($hasSales) {
            $rawFrom = trim((string)($_GET['sales_date_from'] ?? ''));
            $rawTo   = trim((string)($_GET['sales_date_to'] ?? ''));
            $sConds = ['fg_code = :pc'];
            $sParams = [':pc' => $productCode];
            if ($rawFrom !== '' && scdValidateDate($rawFrom) !== null) {
                $sConds[] = 'inv_dt >= :df';
                $sParams[':df'] = $rawFrom;
            }
            if ($rawTo !== '' && scdValidateDate($rawTo) !== null) {
                $sConds[] = 'inv_dt <= :dt';
                $sParams[':dt'] = $rawTo;
            }
            $sStmt = $custPdo->prepare("
                SELECT sales_id, fg_code, inv_no, inv_dt, customer, iqtyout, irate, iamount, invoice_amt, cpartno
                FROM public.sales
                WHERE " . implode(' AND ', $sConds) . "
                ORDER BY inv_dt DESC NULLS LAST, sales_id DESC
                LIMIT 500
            ");
            $sStmt->execute($sParams);
            $salesRows = $sStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        scdRespond([
            'success' => true,
            'tables'  => ['product_master' => $hasProduct, 'routing' => $hasRouting, 'sales' => $hasSales],
            'product' => $product,
            'routing_operations' => $routingRows,
            'sales_records'      => $salesRows,
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: UNMATCHED (Routing & Sales records without Product Master)
    // ------------------------------------------------------------------
    if ($action === 'unmatched') {
        $unmatchedRouting = [];
        if ($hasRouting) {
            $uSel = isset($routingCols['op_time_unit']) ? 'r.op_time_unit' : 'NULL::varchar AS op_time_unit';
            $hSel = isset($routingCols['op_time_hours']) ? 'r.op_time_hours' : 'NULL::numeric AS op_time_hours';
            $pSel = isset($routingCols['plant_name']) ? 'r.plant_name' : 'NULL::varchar AS plant_name';
            $lSel = isset($routingCols['location_code']) ? 'r.location_code' : 'NULL::varchar AS location_code';
            $stmt = $custPdo->query("
                SELECT
                    r.id,
                    r.product_code,
                    r.op_no,
                    r.op_name,
                    {$pSel},
                    {$lSel},
                    r.op_time,
                    {$uSel},
                    {$hSel},
                    CASE
                        WHEN r.product_code IS NULL OR TRIM(r.product_code) = '' THEN 'Missing Product Code'
                        WHEN EXISTS (
                            SELECT 1 FROM public.product_master pm2
                            WHERE LOWER(TRIM(pm2.product_code)) = LOWER(TRIM(r.product_code))
                              AND pm2.product_code <> r.product_code
                        ) THEN 'Potential Whitespace/Case Mismatch'
                        ELSE 'Missing Product Master'
                    END AS match_issue
                FROM public.routing r
                LEFT JOIN public.product_master pm ON pm.product_code = r.product_code
                WHERE pm.id IS NULL
                ORDER BY r.id DESC
                LIMIT 300
            ");
            $unmatchedRouting = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $unmatchedSales = [];
        if ($hasSales) {
            $stmt = $custPdo->query("
                SELECT
                    s.sales_id,
                    s.fg_code,
                    s.inv_no,
                    s.inv_dt,
                    s.customer,
                    s.iname,
                    s.iqtyout,
                    s.irate,
                    s.iamount,
                    s.invoice_amt,
                    s.cpartno,
                    CASE
                        WHEN s.fg_code IS NULL OR TRIM(s.fg_code) = '' THEN 'Missing Product Code'
                        WHEN EXISTS (
                            SELECT 1 FROM public.product_master pm2
                            WHERE LOWER(TRIM(pm2.product_code)) = LOWER(TRIM(s.fg_code))
                              AND pm2.product_code <> s.fg_code
                        ) THEN 'Potential Whitespace/Case Mismatch'
                        ELSE 'Missing Product Master'
                    END AS match_issue
                FROM public.sales s
                LEFT JOIN public.product_master pm ON pm.product_code = s.fg_code
                WHERE pm.id IS NULL
                ORDER BY s.sales_id DESC
                LIMIT 300
            ");
            $unmatchedSales = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        scdRespond([
            'success' => true,
            'tables'  => ['product_master' => $hasProduct, 'routing' => $hasRouting, 'sales' => $hasSales],
            'unmatched_routing' => $unmatchedRouting,
            'unmatched_sales'   => $unmatchedSales,
        ]);
    }

    scdRespond([
        'success'    => false,
        'error_code' => 'INVALID_ACTION',
        'message'    => 'Unsupported action. Allowed: list, summary, filters, details, unmatched.',
    ], 400);
} catch (Throwable $e) {
    error_log("standard_cost_data_api.php error (cid={$sessionCustomerId}, action={$action}): " . $e->getMessage());
    scdRespond([
        'success'    => false,
        'error_code' => 'QUERY_FAILED',
        'message'    => 'Unable to retrieve Standard Cost Data right now.',
    ], 500);
}
