<?php
/**
 * Cost360 - Customer-Level Consolidated Reports REST API (CMA Admin)
 *
 * Aggregates customer-specific costing, production, material, overhead,
 * trial balance mapping, and standard cost data across all authorized
 * companies, divisions, plants, financial years, and periods belonging
 * to the currently selected customer ONLY.
 *
 * Security & Isolation:
 *   - Enforces authentication (`isLoggedIn()`).
 *   - Enforces `canAccessConsolidatedReports($userId)` — CMA Admin or explicit
 *     CONSOLIDATED_REPORTS VIEW permission only (NO Platform Admin bypass).
 *   - Strictly isolated to `$_SESSION['active_customer_id']` and its dedicated
 *     PostgreSQL database. Rejects any cross-customer override.
 *   - Read-only GET requests using PDO prepared statements.
 *   - Zero mock/static figures; all metrics come from actual DB tables.
 */

ini_set('display_errors', '0');
ini_set('html_errors', '0');
if (ob_get_level() === 0) {
    ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$crResponseSent = false;

function crRespond(array $payload, int $statusCode = 200): void {
    global $crResponseSent;
    $crResponseSent = true;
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
    global $crResponseSent;
    if ($crResponseSent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log("consolidated_reports_api.php fatal error: {$err['message']} in {$err['file']}:{$err['line']}");
        crRespond([
            'success'    => false,
            'error_code' => 'SERVER_ERROR',
            'message'    => 'An unexpected server error occurred while generating Consolidated Reports.',
        ], 500);
    }
});

/**
 * Derives Indian Financial Year label (Apr-Mar) from a YYYY-MM-DD date string.
 */
function crDeriveFinancialYear(?string $dateStr): string {
    if (!$dateStr) return 'Unassigned';
    $ts = strtotime($dateStr);
    if ($ts === false) return 'Unassigned';
    $year = (int)date('Y', $ts);
    $month = (int)date('n', $ts);
    $startYear = ($month >= 4) ? $year : ($year - 1);
    $endYearShort = substr((string)($startYear + 1), -2);
    return "FY {$startYear}-{$endYearShort}";
}

/**
 * Checks whether a table exists in the given PDO public schema.
 */
function crTableExists(PDO $pdo, string $tableName): bool {
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $tableName;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = :t
        LIMIT 1
    ");
    $stmt->execute([':t' => $tableName]);
    $cache[$key] = (bool)$stmt->fetchColumn();
    return $cache[$key];
}

/**
 * Returns existing column names for a public table.
 */
function crGetColumns(PDO $pdo, string $tableName): array {
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $tableName;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    if (!crTableExists($pdo, $tableName)) {
        $cache[$key] = [];
        return [];
    }
    $stmt = $pdo->prepare("
        SELECT column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = :t
    ");
    $stmt->execute([':t' => $tableName]);
    $cols = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    $cache[$key] = $cols;
    return $cols;
}

/**
 * Classifies an expense/PL group name into Material, Labour, or Production Overhead.
 */
function crClassifyCostBucket(string $label): string {
    $norm = strtolower(trim($label));
    if ($norm === '') return 'overhead';
    if (preg_match('/material|raw\s*mat|consumable|component|rm\b|packing|purchase|stock\s*adjust/', $norm)) {
        return 'material';
    }
    if (preg_match('/labour|labor|wage|salar|employee|payroll|staff|manpower|bonus|pf\b|esi\b|gratuity/', $norm)) {
        return 'labour';
    }
    return 'overhead';
}

/**
 * Safely maps expense / PL group IDs from the global DB into cost buckets.
 */
function crLoadGlobalCostBucketMaps(PDO $globalPdo): array {
    $expenseMap = [];
    $plGroupMap = [];

    if (crTableExists($globalPdo, 'nature_of_expense_master')) {
        $cols = crGetColumns($globalPdo, 'nature_of_expense_master');
        $idCol = isset($cols['id']) ? 'id' : (isset($cols['expense_id']) ? 'expense_id' : null);
        $nameCol = isset($cols['expense_name']) ? 'expense_name' : (isset($cols['name']) ? 'name' : null);
        if ($idCol && $nameCol) {
            foreach ($globalPdo->query("SELECT {$idCol} AS id, {$nameCol} AS name FROM public.nature_of_expense_master") as $r) {
                $expenseMap[(string)$r['id']] = crClassifyCostBucket((string)$r['name']);
            }
        }
    }

    if (crTableExists($globalPdo, 'pl_group_master')) {
        $cols = crGetColumns($globalPdo, 'pl_group_master');
        $idCol = isset($cols['id']) ? 'id' : (isset($cols['pl_group_id']) ? 'pl_group_id' : null);
        $nameCol = isset($cols['pl_group_name']) ? 'pl_group_name' : (isset($cols['group_name']) ? 'group_name' : null);
        if ($idCol && $nameCol) {
            foreach ($globalPdo->query("SELECT {$idCol} AS id, {$nameCol} AS name FROM public.pl_group_master") as $r) {
                $plGroupMap[(string)$r['id']] = crClassifyCostBucket((string)$r['name']);
            }
        }
    }

    return ['expense' => $expenseMap, 'pl_group' => $plGroupMap];
}

/**
 * Loads the active customer's org hierarchy (companies, divisions, plants).
 */
function crLoadCustomerHierarchy(PDO $globalPdo, int $customerId): array {
    $stmt = $globalPdo->prepare("
        SELECT
            c.customer_id,
            c.customer_name,
            c.customer_code,
            co.company_id,
            co.company_code,
            co.company_name,
            d.division_id,
            d.division_code,
            d.division_name,
            p.plant_id,
            p.plant_code,
            p.plant_name,
            p.location
        FROM public.customers c
        LEFT JOIN public.companies co ON co.customer_id = c.customer_id AND COALESCE(co.status, 'Active') = 'Active'
        LEFT JOIN public.divisions d ON d.company_id = co.company_id
        LEFT JOIN public.plants p ON p.division_id = d.division_id AND COALESCE(p.status, 'Active') = 'Active'
        WHERE c.customer_id = :cid
        ORDER BY co.company_name ASC, d.division_name ASC, p.plant_name ASC
    ");
    $stmt->execute([':cid' => $customerId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $customer = null;
    $companies = [];
    $divisions = [];
    $plants = [];

    foreach ($rows as $r) {
        if (!$customer) {
            $customer = [
                'customer_id'   => (int)$r['customer_id'],
                'customer_name' => (string)$r['customer_name'],
                'customer_code' => (string)($r['customer_code'] ?? ''),
            ];
        }
        if (!empty($r['company_id'])) {
            $cCode = (string)($r['company_code'] ?? '');
            $companies[$r['company_id']] = [
                'company_id'   => (int)$r['company_id'],
                'company_code' => $cCode,
                'company_name' => (string)$r['company_name'],
            ];
        }
        if (!empty($r['division_id'])) {
            $divisions[$r['division_id']] = [
                'division_id'   => (int)$r['division_id'],
                'company_id'    => (int)$r['company_id'],
                'company_code'  => (string)($r['company_code'] ?? ''),
                'division_code' => (string)($r['division_code'] ?? ''),
                'division_name' => (string)$r['division_name'],
            ];
        }
        if (!empty($r['plant_id'])) {
            $plants[$r['plant_id']] = [
                'plant_id'      => (int)$r['plant_id'],
                'company_id'    => (int)$r['company_id'],
                'company_code'  => (string)($r['company_code'] ?? ''),
                'company_name'  => (string)($r['company_name'] ?? ''),
                'division_id'   => (int)$r['division_id'],
                'division_code' => (string)($r['division_code'] ?? ''),
                'division_name' => (string)($r['division_name'] ?? ''),
                'plant_code'    => (string)($r['plant_code'] ?? ''),
                'plant_name'    => (string)($r['plant_name'] ?? ''),
                'location'      => (string)($r['location'] ?? ''),
            ];
        }
    }

    return [
        'customer'  => $customer,
        'companies' => array_values($companies),
        'divisions' => array_values($divisions),
        'plants'    => array_values($plants),
    ];
}

/**
 * Loads all available periods with derived Financial Year.
 */
function crLoadPeriods(PDO $globalPdo): array {
    if (!crTableExists($globalPdo, 'periods')) {
        return [];
    }
    $rows = $globalPdo->query("
        SELECT period_id, period_code, period_name, start_date, end_date, is_locked, status
        FROM public.periods
        ORDER BY COALESCE(start_date, '1900-01-01') ASC, period_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $fy = crDeriveFinancialYear($r['start_date'] ?? null);
        $out[] = [
            'period_id'      => (int)$r['period_id'],
            'period_code'    => (string)($r['period_code'] ?? ''),
            'period_name'    => (string)($r['period_name'] ?? ''),
            'start_date'     => $r['start_date'] ?? null,
            'end_date'       => $r['end_date'] ?? null,
            'is_locked'      => !empty($r['is_locked']),
            'status'         => (string)($r['status'] ?? 'Active'),
            'financial_year' => $fy,
        ];
    }
    return $out;
}

/**
 * Loads distinct products available in customer DB (product_master, standard_cost, material_transaction, production_transaction).
 */
function crLoadProducts(PDO $custPdo): array {
    $products = [];

    if (crTableExists($custPdo, 'product_master')) {
        $cols = crGetColumns($custPdo, 'product_master');
        if (isset($cols['product_code'])) {
            $nameExpr = isset($cols['product_name']) ? 'COALESCE(NULLIF(TRIM(product_name), \'\'), product_code)' : 'product_code';
            foreach ($custPdo->query("SELECT DISTINCT TRIM(product_code) AS code, {$nameExpr} AS name FROM public.product_master WHERE product_code IS NOT NULL AND TRIM(product_code) <> '' ORDER BY code") as $r) {
                $products[$r['code']] = ['product_code' => (string)$r['code'], 'product_name' => (string)$r['name']];
            }
        }
    }

    foreach (['standard_cost', 'production_transaction', 'material_transaction'] as $tbl) {
        $cols = crGetColumns($custPdo, $tbl);
        if (isset($cols['product_code'])) {
            foreach ($custPdo->query("SELECT DISTINCT TRIM(product_code) AS code FROM public.\"{$tbl}\" WHERE product_code IS NOT NULL AND TRIM(product_code) <> '' LIMIT 500") as $r) {
                $c = (string)$r['code'];
                if ($c !== '' && !isset($products[$c])) {
                    $products[$c] = ['product_code' => $c, 'product_name' => $c];
                }
            }
        }
    }

    ksort($products);
    return array_values($products);
}

/**
 * Builds parameterized WHERE conditions for a customer DB table using only columns that exist.
 */
function crBuildTableWhere(array $cols, array $filters, array $allowedPeriodIds): array {
    $conds = [];
    $params = [];

    if ($filters['company_code'] !== '' && isset($cols['company_code'])) {
        $conds[] = "UPPER(TRIM(COALESCE(company_code, ''))) = UPPER(:cr_company_code)";
        $params[':cr_company_code'] = $filters['company_code'];
    }
    if ($filters['plant_code'] !== '' && isset($cols['location_code'])) {
        $conds[] = "UPPER(TRIM(COALESCE(location_code, ''))) = UPPER(:cr_plant_code)";
        $params[':cr_plant_code'] = $filters['plant_code'];
    }
    if ($filters['product_code'] !== '' && isset($cols['product_code'])) {
        $conds[] = "UPPER(TRIM(COALESCE(product_code, ''))) = UPPER(:cr_product_code)";
        $params[':cr_product_code'] = $filters['product_code'];
    }
    if ($filters['period_id'] > 0 && isset($cols['period_id'])) {
        $conds[] = "period_id = :cr_period_id";
        $params[':cr_period_id'] = $filters['period_id'];
    } elseif ($filters['financial_year'] !== '' && isset($cols['period_id'])) {
        if (empty($allowedPeriodIds)) {
            $conds[] = "1 = 0";
        } else {
            $ph = [];
            foreach (array_values($allowedPeriodIds) as $i => $pid) {
                $pName = ":cr_fy_p{$i}";
                $ph[] = $pName;
                $params[$pName] = (int)$pid;
            }
            $conds[] = "period_id IN (" . implode(', ', $ph) . ")";
        }
    }

    return [
        'where'  => empty($conds) ? '' : ('WHERE ' . implode(' AND ', $conds)),
        'params' => $params,
    ];
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

// 1. Read-Only HTTP Method Check
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    crRespond([
        'success'    => false,
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message'    => 'Consolidated Reports API is read-only and supports GET requests only.',
    ], 405);
}

// 2. Authentication Check
if (!isLoggedIn()) {
    crRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Authentication required to access Consolidated Reports.',
    ], 401);
}

$currentUser = getAuthUser();
$userId = (int)($currentUser['user_id'] ?? 0);
if ($userId <= 0) {
    crRespond([
        'success'    => false,
        'error_code' => 'UNAUTHENTICATED',
        'message'    => 'Unable to verify authenticated user session.',
    ], 401);
}

// 3. Strict RBAC Enforcement (CMA Admin or explicit CONSOLIDATED_REPORTS VIEW permission ONLY)
if (!canAccessConsolidatedReports($userId)) {
    crRespond([
        'success'    => false,
        'error_code' => 'FORBIDDEN',
        'message'    => 'Access Denied: Consolidated Reports is restricted to CMA Admin and Customer Admin users, or explicitly authorized roles.',
    ], 403);
}

// 4. Customer Tenant Resolution & Isolation
$sessionCustomerId = 0;
if (isset($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
    $sessionCustomerId = (int)$_SESSION['active_customer_id'];
} elseif (function_exists('getUserCustomerTenantId')) {
    $sessionCustomerId = (int)getUserCustomerTenantId($userId);
}

if ($sessionCustomerId <= 0) {
    crRespond([
        'success'    => false,
        'error_code' => 'NO_ACTIVE_CUSTOMER',
        'message'    => 'No active customer selected. Please select a customer context first.',
    ], 400);
}

// Block cross-customer override attempts
if (isset($_GET['customer_id']) && trim((string)$_GET['customer_id']) !== '') {
    $reqCid = trim((string)$_GET['customer_id']);
    if (!ctype_digit($reqCid) || (int)$reqCid !== $sessionCustomerId) {
        crRespond([
            'success'    => false,
            'error_code' => 'TENANT_ISOLATION_VIOLATION',
            'message'    => 'Access Denied: Cannot consolidate data across different customers.',
        ], 403);
    }
}

if (!userCanAccessCustomerDb($userId, $sessionCustomerId)) {
    crRespond([
        'success'    => false,
        'error_code' => 'TENANT_ISOLATION_VIOLATION',
        'message'    => 'Access Denied: You are not authorized to access this customer database.',
    ], 403);
}

try {
    $globalPdo = getDbConnection();
    $custPdo = getCustomerDbConnection($sessionCustomerId, $userId);

    // Guarantee we are connected to a dedicated customer DB, never the central DB
    $cfg = resolveDbEnvConfig();
    $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
    $actualDb = strtolower(trim((string)$custPdo->query('SELECT current_database()')->fetchColumn()));
    if ($actualDb === '' || ($centralDb !== '' && $actualDb === $centralDb) || in_array($actualDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)) {
        crRespond([
            'success'    => false,
            'error_code' => 'INVALID_TENANT_DB',
            'message'    => 'Unable to connect to the dedicated customer database.',
        ], 500);
    }
} catch (Throwable $e) {
    error_log("consolidated_reports_api.php DB error (cid={$sessionCustomerId}): " . $e->getMessage());
    crRespond([
        'success'    => false,
        'error_code' => 'CUSTOMER_DB_UNAVAILABLE',
        'message'    => 'Unable to connect to the selected customer database.',
    ], 500);
}

// 5. Load Context & Optional Filters
$action = strtolower(trim((string)($_GET['action'] ?? 'overview')));
$hierarchy = crLoadCustomerHierarchy($globalPdo, $sessionCustomerId);
$allPeriods = crLoadPeriods($globalPdo);
$products = crLoadProducts($custPdo);

$periodById = [];
$financialYears = [];
foreach ($allPeriods as $p) {
    $periodById[$p['period_id']] = $p;
    $financialYears[$p['financial_year']] = true;
}
$fyList = array_keys($financialYears);
sort($fyList);

$filters = [
    'company_code'   => trim((string)($_GET['company_code'] ?? '')),
    'plant_code'     => trim((string)($_GET['plant_code'] ?? '')),
    'financial_year' => trim((string)($_GET['financial_year'] ?? '')),
    'period_id'      => (isset($_GET['period_id']) && ctype_digit((string)$_GET['period_id'])) ? (int)$_GET['period_id'] : 0,
    'product_code'   => trim((string)($_GET['product_code'] ?? '')),
];

// Validate company/plant belong to the active customer
$validCompanyCodes = array_map(fn($c) => strtoupper($c['company_code']), $hierarchy['companies']);
if ($filters['company_code'] !== '' && !in_array(strtoupper($filters['company_code']), $validCompanyCodes, true)) {
    $filters['company_code'] = '';
}
$validPlantCodes = array_map(fn($p) => strtoupper($p['plant_code']), $hierarchy['plants']);
if ($filters['plant_code'] !== '' && !in_array(strtoupper($filters['plant_code']), $validPlantCodes, true)) {
    $filters['plant_code'] = '';
}

$allowedPeriodIds = [];
if ($filters['financial_year'] !== '') {
    foreach ($allPeriods as $p) {
        if ($p['financial_year'] === $filters['financial_year']) {
            $allowedPeriodIds[] = $p['period_id'];
        }
    }
}

try {
    // Shared cost bucket maps from global DB
    $bucketMaps = crLoadGlobalCostBucketMaps($globalPdo);

    // ------------------------------------------------------------------
    // ACTION: OVERVIEW (Sections A, B, C + Data Coverage)
    // ------------------------------------------------------------------
    if ($action === 'overview') {
        $summary = [
            'total_material_cost'      => 0.0,
            'total_labour_cost'        => 0.0,
            'total_overhead_cost'      => 0.0,
            'total_manufacturing_cost' => 0.0,
            'total_production_qty'     => 0.0,
            'sources_used'             => [],
        ];

        // Plant-indexed accumulator
        $plantStats = [];
        foreach ($hierarchy['plants'] as $pl) {
            if ($filters['company_code'] !== '' && strtoupper($pl['company_code']) !== strtoupper($filters['company_code'])) continue;
            if ($filters['plant_code'] !== '' && strtoupper($pl['plant_code']) !== strtoupper($filters['plant_code'])) continue;
            $key = strtoupper($pl['plant_code']);
            $plantStats[$key] = [
                'company_code'    => $pl['company_code'],
                'company_name'    => $pl['company_name'],
                'division_code'   => $pl['division_code'],
                'division_name'   => $pl['division_name'],
                'plant_code'      => $pl['plant_code'],
                'plant_name'      => $pl['plant_name'],
                'location'        => $pl['location'],
                'material_cost'   => 0.0,
                'labour_cost'     => 0.0,
                'overhead_cost'   => 0.0,
                'total_cost'      => 0.0,
                'production_qty'  => 0.0,
                'tb_rows'         => 0,
                'mapped_rows'     => 0,
                'approved_rows'   => 0,
                'periods_covered' => [],
                'coverage_status' => 'No Data',
            ];
        }

        // Period-indexed accumulator
        $periodStats = [];
        foreach ($allPeriods as $p) {
            if ($filters['period_id'] > 0 && $p['period_id'] !== $filters['period_id']) continue;
            if ($filters['financial_year'] !== '' && $p['financial_year'] !== $filters['financial_year']) continue;
            $periodStats[$p['period_id']] = [
                'period_id'       => $p['period_id'],
                'period_code'     => $p['period_code'],
                'period_name'     => $p['period_name'],
                'start_date'      => $p['start_date'],
                'end_date'       => $p['end_date'],
                'financial_year'  => $p['financial_year'],
                'is_locked'       => $p['is_locked'],
                'material_cost'   => 0.0,
                'labour_cost'     => 0.0,
                'overhead_cost'   => 0.0,
                'total_cost'      => 0.0,
                'production_qty'  => 0.0,
                'tb_rows'         => 0,
                'approved_rows'   => 0,
                'unapproved_rows' => 0,
                'coverage_status' => 'Missing',
            ];
        }

        // 1. Material Cost from material_transaction (actual approved/active issues/consumptions)
        $matCols = crGetColumns($custPdo, 'material_transaction');
        if (!empty($matCols) && isset($matCols['amount'])) {
            $w = crBuildTableWhere($matCols, $filters, $allowedPeriodIds);
            $locExpr = isset($matCols['location_code']) ? "UPPER(TRIM(COALESCE(location_code, '')))" : "''";
            $perExpr = isset($matCols['period_id']) ? "COALESCE(period_id, 0)" : "0";
            $statusFilter = isset($matCols['status'])
                ? (($w['where'] === '' ? 'WHERE ' : ' AND ') . "LOWER(COALESCE(status, 'active')) NOT IN ('deleted', 'cancelled', 'rejected', 'void')")
                : '';
            $sql = "
                SELECT {$locExpr} AS loc, {$perExpr} AS pid, COALESCE(SUM(amount), 0) AS amt, COUNT(*) AS cnt
                FROM public.material_transaction
                {$w['where']} {$statusFilter}
                GROUP BY {$locExpr}, {$perExpr}
            ";
            $stmt = $custPdo->prepare($sql);
            $stmt->execute($w['params']);
            $hasMat = false;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $amt = (float)$r['amt'];
                $cnt = (int)$r['cnt'];
                if ($cnt > 0) $hasMat = true;
                $summary['total_material_cost'] += $amt;
                $loc = (string)$r['loc'];
                $pid = (int)$r['pid'];
                if ($loc !== '' && isset($plantStats[$loc])) {
                    $plantStats[$loc]['material_cost'] += $amt;
                    $plantStats[$loc]['total_cost'] += $amt;
                    if ($pid > 0) $plantStats[$loc]['periods_covered'][$pid] = true;
                }
                if ($pid > 0 && isset($periodStats[$pid])) {
                    $periodStats[$pid]['material_cost'] += $amt;
                    $periodStats[$pid]['total_cost'] += $amt;
                }
            }
            if ($hasMat) $summary['sources_used'][] = 'material_transaction';
        }

        // 2. Approved Costing Allocations (avoids double-counting by taking latest active version)
        $caCols = crGetColumns($custPdo, 'costing_allocation');
        $usedCostingAlloc = false;
        if (!empty($caCols) && isset($caCols['allocated_amount'])) {
            $w = crBuildTableWhere($caCols, $filters, $allowedPeriodIds);
            $activeCond = isset($caCols['is_active']) ? 'is_active = TRUE' : '1=1';
            $notDelCond = isset($caCols['deleted_at']) ? 'deleted_at IS NULL' : '1=1';
            $extraWhere = ($w['where'] === '' ? 'WHERE ' : ' AND ') . "{$activeCond} AND {$notDelCond}";
            $locExpr = isset($caCols['location_code']) ? "UPPER(TRIM(COALESCE(location_code, '')))" : "''";
            $perExpr = isset($caCols['period_id']) ? "COALESCE(period_id, 0)" : "0";
            $expExpr = isset($caCols['expense_id']) ? "COALESCE(expense_id::text, '')" : "''";
            $plExpr  = isset($caCols['pl_group_id']) ? "COALESCE(pl_group_id::text, '')" : "''";
            $stExpr  = isset($caCols['allocation_status']) ? "LOWER(COALESCE(allocation_status, ''))" : "'approved'";

            $sql = "
                SELECT {$locExpr} AS loc, {$perExpr} AS pid, {$expExpr} AS eid, {$plExpr} AS plid,
                       {$stExpr} AS st, COALESCE(SUM(allocated_amount), 0) AS amt, COUNT(*) AS cnt
                FROM public.costing_allocation
                {$w['where']} {$extraWhere}
                GROUP BY {$locExpr}, {$perExpr}, {$expExpr}, {$plExpr}, {$stExpr}
            ";
            $stmt = $custPdo->prepare($sql);
            $stmt->execute($w['params']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $usedCostingAlloc = true;
                $amt = (float)$r['amt'];
                $cnt = (int)$r['cnt'];
                $isApproved = in_array($r['st'], ['approved', 'locked', 'final', 'finalized'], true);
                $bucket = $bucketMaps['expense'][$r['eid']] ?? ($bucketMaps['pl_group'][$r['plid']] ?? 'overhead');

                $loc = (string)$r['loc'];
                $pid = (int)$r['pid'];
                if ($loc !== '' && isset($plantStats[$loc])) {
                    $plantStats[$loc]['mapped_rows'] += $cnt;
                    if ($isApproved) $plantStats[$loc]['approved_rows'] += $cnt;
                    if ($pid > 0) $plantStats[$loc]['periods_covered'][$pid] = true;
                }
                if ($pid > 0 && isset($periodStats[$pid])) {
                    if ($isApproved) $periodStats[$pid]['approved_rows'] += $cnt;
                    else $periodStats[$pid]['unapproved_rows'] += $cnt;
                }

                // Only include approved allocations in consolidated financial cost totals
                if (!$isApproved) continue;
                // Avoid double-counting material_transaction if material_transaction already populated
                if ($bucket === 'material' && in_array('material_transaction', $summary['sources_used'], true)) continue;

                if ($bucket === 'material') {
                    $summary['total_material_cost'] += $amt;
                    if (isset($plantStats[$loc])) $plantStats[$loc]['material_cost'] += $amt;
                    if (isset($periodStats[$pid])) $periodStats[$pid]['material_cost'] += $amt;
                } elseif ($bucket === 'labour') {
                    $summary['total_labour_cost'] += $amt;
                    if (isset($plantStats[$loc])) $plantStats[$loc]['labour_cost'] += $amt;
                    if (isset($periodStats[$pid])) $periodStats[$pid]['labour_cost'] += $amt;
                } else {
                    $summary['total_overhead_cost'] += $amt;
                    if (isset($plantStats[$loc])) $plantStats[$loc]['overhead_cost'] += $amt;
                    if (isset($periodStats[$pid])) $periodStats[$pid]['overhead_cost'] += $amt;
                }
                if (isset($plantStats[$loc])) $plantStats[$loc]['total_cost'] += $amt;
                if (isset($periodStats[$pid])) $periodStats[$pid]['total_cost'] += $amt;
            }
            if ($usedCostingAlloc) $summary['sources_used'][] = 'costing_allocation';
        }

        // 3. Fallback / Coverage check on trial_balance_mappings (only aggregate costs if costing_allocation is empty)
        $tbmCols = crGetColumns($custPdo, 'trial_balance_mappings');
        if (!empty($tbmCols) && isset($tbmCols['allocated_amount'])) {
            $w = crBuildTableWhere($tbmCols, $filters, $allowedPeriodIds);
            $activeCond = isset($tbmCols['is_active']) ? 'is_active = TRUE' : '1=1';
            $extraWhere = ($w['where'] === '' ? 'WHERE ' : ' AND ') . $activeCond;
            $locExpr = isset($tbmCols['location_code']) ? "UPPER(TRIM(COALESCE(location_code, '')))" : "''";
            $perExpr = isset($tbmCols['period_id']) ? "COALESCE(period_id, 0)" : "0";
            $expExpr = isset($tbmCols['expense_id']) ? "COALESCE(expense_id::text, '')" : "''";
            $plExpr  = isset($tbmCols['pl_group_id']) ? "COALESCE(pl_group_id::text, '')" : "''";
            $stExpr  = isset($tbmCols['approval_status']) ? "LOWER(COALESCE(approval_status, 'pending'))" : "'pending'";

            $sql = "
                SELECT {$locExpr} AS loc, {$perExpr} AS pid, {$expExpr} AS eid, {$plExpr} AS plid,
                       {$stExpr} AS st, COALESCE(SUM(allocated_amount), 0) AS amt, COUNT(*) AS cnt
                FROM public.trial_balance_mappings
                {$w['where']} {$extraWhere}
                GROUP BY {$locExpr}, {$perExpr}, {$expExpr}, {$plExpr}, {$stExpr}
            ";
            $stmt = $custPdo->prepare($sql);
            $stmt->execute($w['params']);
            $hasTbm = false;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $hasTbm = true;
                $amt = (float)$r['amt'];
                $cnt = (int)$r['cnt'];
                $isApproved = in_array($r['st'], ['approved', 'locked', 'final', 'finalized'], true);
                $loc = (string)$r['loc'];
                $pid = (int)$r['pid'];

                if (!$usedCostingAlloc) {
                    if ($loc !== '' && isset($plantStats[$loc])) {
                        $plantStats[$loc]['mapped_rows'] += $cnt;
                        if ($isApproved) $plantStats[$loc]['approved_rows'] += $cnt;
                        if ($pid > 0) $plantStats[$loc]['periods_covered'][$pid] = true;
                    }
                    if ($pid > 0 && isset($periodStats[$pid])) {
                        if ($isApproved) $periodStats[$pid]['approved_rows'] += $cnt;
                        else $periodStats[$pid]['unapproved_rows'] += $cnt;
                    }
                    if ($isApproved) {
                        $bucket = $bucketMaps['expense'][$r['eid']] ?? ($bucketMaps['pl_group'][$r['plid']] ?? 'overhead');
                        if ($bucket === 'material' && !in_array('material_transaction', $summary['sources_used'], true)) {
                            $summary['total_material_cost'] += $amt;
                            if (isset($plantStats[$loc])) $plantStats[$loc]['material_cost'] += $amt;
                            if (isset($periodStats[$pid])) $periodStats[$pid]['material_cost'] += $amt;
                        } elseif ($bucket === 'labour') {
                            $summary['total_labour_cost'] += $amt;
                            if (isset($plantStats[$loc])) $plantStats[$loc]['labour_cost'] += $amt;
                            if (isset($periodStats[$pid])) $periodStats[$pid]['labour_cost'] += $amt;
                        } elseif ($bucket === 'overhead') {
                            $summary['total_overhead_cost'] += $amt;
                            if (isset($plantStats[$loc])) $plantStats[$loc]['overhead_cost'] += $amt;
                            if (isset($periodStats[$pid])) $periodStats[$pid]['overhead_cost'] += $amt;
                        }
                        if (isset($plantStats[$loc])) $plantStats[$loc]['total_cost'] += $amt;
                        if (isset($periodStats[$pid])) $periodStats[$pid]['total_cost'] += $amt;
                    }
                }
            }
            if ($hasTbm && !$usedCostingAlloc) $summary['sources_used'][] = 'trial_balance_mappings';
        }

        // 4. Overhead Ledger (supplement only if overhead not already sourced from costing_allocation/tbm)
        $ohCols = crGetColumns($custPdo, 'overhead_ledger');
        if (!empty($ohCols) && isset($ohCols['amount'])) {
            $statusCond = isset($ohCols['status']) ? "WHERE LOWER(COALESCE(status, 'active')) IN ('approved', 'active', 'locked')" : '';
            $ohSum = (float)$custPdo->query("SELECT COALESCE(SUM(amount), 0) FROM public.overhead_ledger {$statusCond}")->fetchColumn();
            if ($ohSum > 0 && !$usedCostingAlloc) {
                $summary['total_overhead_cost'] += $ohSum;
                $summary['sources_used'][] = 'overhead_ledger';
            }
        }

        // 5. Trial Balance row coverage counts (for missing/incomplete/unapproved visibility)
        $tbCols = crGetColumns($custPdo, 'trial_balance');
        $totalTbRows = 0;
        if (!empty($tbCols)) {
            $w = crBuildTableWhere($tbCols, $filters, $allowedPeriodIds);
            $locExpr = isset($tbCols['location_code']) ? "UPPER(TRIM(COALESCE(location_code, '')))" : "''";
            $perExpr = isset($tbCols['period_id']) ? "COALESCE(period_id, 0)" : "0";
            $sql = "SELECT {$locExpr} AS loc, {$perExpr} AS pid, COUNT(*) AS cnt FROM public.trial_balance {$w['where']} GROUP BY {$locExpr}, {$perExpr}";
            $stmt = $custPdo->prepare($sql);
            $stmt->execute($w['params']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cnt = (int)$r['cnt'];
                $totalTbRows += $cnt;
                $loc = (string)$r['loc'];
                $pid = (int)$r['pid'];
                if ($loc !== '' && isset($plantStats[$loc])) {
                    $plantStats[$loc]['tb_rows'] += $cnt;
                    if ($pid > 0) $plantStats[$loc]['periods_covered'][$pid] = true;
                }
                if ($pid > 0 && isset($periodStats[$pid])) {
                    $periodStats[$pid]['tb_rows'] += $cnt;
                }
            }
            if ($totalTbRows > 0) $summary['sources_used'][] = 'trial_balance';
        }

        // 6. Production Quantity from production_transaction
        $prodCols = crGetColumns($custPdo, 'production_transaction');
        if (!empty($prodCols) && isset($prodCols['produced_qty'])) {
            $w = crBuildTableWhere($prodCols, $filters, $allowedPeriodIds);
            $statusCond = isset($prodCols['status'])
                ? (($w['where'] === '' ? 'WHERE ' : ' AND ') . "LOWER(COALESCE(status, 'active')) NOT IN ('deleted', 'cancelled', 'rejected', 'void')")
                : '';
            $sql = "SELECT COALESCE(SUM(produced_qty), 0) AS qty, COUNT(*) AS cnt FROM public.production_transaction {$w['where']} {$statusCond}";
            $stmt = $custPdo->prepare($sql);
            $stmt->execute($w['params']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $summary['total_production_qty'] = (float)($row['qty'] ?? 0);
            if ((int)($row['cnt'] ?? 0) > 0) $summary['sources_used'][] = 'production_transaction';
        }

        $summary['total_manufacturing_cost'] =
            $summary['total_material_cost'] +
            $summary['total_labour_cost'] +
            $summary['total_overhead_cost'];

        // Finalize Plant Coverage Statuses
        $plantComparison = [];
        $plantsWithData = 0;
        $plantsApproved = 0;
        foreach ($plantStats as $ps) {
            if ($ps['approved_rows'] > 0) {
                $ps['coverage_status'] = ($ps['tb_rows'] > 0 && $ps['approved_rows'] < $ps['tb_rows']) ? 'Partial' : 'Approved';
                $plantsApproved++;
                $plantsWithData++;
            } elseif ($ps['mapped_rows'] > 0) {
                $ps['coverage_status'] = 'Pending Approval';
                $plantsWithData++;
            } elseif ($ps['tb_rows'] > 0 || $ps['total_cost'] > 0) {
                $ps['coverage_status'] = 'Unmapped';
                $plantsWithData++;
            } else {
                $ps['coverage_status'] = 'No Data';
            }
            $ps['period_count'] = count($ps['periods_covered']);
            unset($ps['periods_covered']);
            $plantComparison[] = $ps;
        }

        // Finalize Period Trends + Previous-Period Comparison + FY Summary
        $periodTrends = [];
        $fyStats = [];
        $prevTotal = null;
        $periodsApproved = 0;
        $periodsUnapproved = 0;
        $periodsMissing = 0;
        $periodsLocked = 0;

        foreach ($periodStats as $ps) {
            if ($ps['is_locked']) $periodsLocked++;
            if ($ps['approved_rows'] > 0 && $ps['unapproved_rows'] === 0) {
                $ps['coverage_status'] = 'Approved';
                $periodsApproved++;
            } elseif ($ps['approved_rows'] > 0 && $ps['unapproved_rows'] > 0) {
                $ps['coverage_status'] = 'Partial';
                $periodsUnapproved++;
            } elseif ($ps['unapproved_rows'] > 0 || $ps['tb_rows'] > 0 || $ps['total_cost'] > 0) {
                $ps['coverage_status'] = 'Unapproved';
                $periodsUnapproved++;
            } else {
                $ps['coverage_status'] = 'Missing';
                $periodsMissing++;
            }

            if ($prevTotal !== null) {
                $ps['prev_period_diff'] = $ps['total_cost'] - $prevTotal;
                $ps['prev_period_pct'] = $prevTotal != 0.0 ? (($ps['total_cost'] - $prevTotal) / abs($prevTotal)) * 100.0 : null;
            } else {
                $ps['prev_period_diff'] = null;
                $ps['prev_period_pct'] = null;
            }
            $prevTotal = $ps['total_cost'];
            $periodTrends[] = $ps;

            $fy = $ps['financial_year'];
            if (!isset($fyStats[$fy])) {
                $fyStats[$fy] = [
                    'financial_year' => $fy,
                    'material_cost'  => 0.0,
                    'labour_cost'    => 0.0,
                    'overhead_cost'  => 0.0,
                    'total_cost'     => 0.0,
                    'production_qty' => 0.0,
                    'period_count'   => 0,
                    'locked_periods' => 0,
                    'tb_rows'        => 0,
                ];
            }
            $fyStats[$fy]['material_cost']  += $ps['material_cost'];
            $fyStats[$fy]['labour_cost']    += $ps['labour_cost'];
            $fyStats[$fy]['overhead_cost']  += $ps['overhead_cost'];
            $fyStats[$fy]['total_cost']     += $ps['total_cost'];
            $fyStats[$fy]['production_qty'] += $ps['production_qty'];
            $fyStats[$fy]['period_count']++;
            if ($ps['is_locked']) $fyStats[$fy]['locked_periods']++;
            $fyStats[$fy]['tb_rows']        += $ps['tb_rows'];
        }

        crRespond([
            'success' => true,
            'customer' => $hierarchy['customer'],
            'filters_applied' => $filters,
            'filter_options' => [
                'companies'       => $hierarchy['companies'],
                'divisions'       => $hierarchy['divisions'],
                'plants'          => $hierarchy['plants'],
                'financial_years' => $fyList,
                'periods'         => $allPeriods,
                'products'        => $products,
            ],
            'summary' => $summary,
            'data_coverage' => [
                'total_companies'    => count($hierarchy['companies']),
                'total_divisions'    => count($hierarchy['divisions']),
                'total_plants'       => count($plantComparison),
                'plants_with_data'   => $plantsWithData,
                'plants_approved'    => $plantsApproved,
                'total_periods'      => count($periodTrends),
                'periods_locked'     => $periodsLocked,
                'periods_approved'   => $periodsApproved,
                'periods_unapproved' => $periodsUnapproved,
                'periods_missing'    => $periodsMissing,
                'total_tb_rows'      => $totalTbRows,
            ],
            'plant_comparison' => $plantComparison,
            'period_trends'    => $periodTrends,
            'fy_comparison'    => array_values($fyStats),
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: REPORT (Section D — 7 Consolidated Reports)
    // ------------------------------------------------------------------
    if ($action === 'report') {
        $reportType = strtolower(trim((string)($_GET['type'] ?? 'product_cost')));
        $rows = [];
        $columns = [];
        $title = '';
        $note = '';

        switch ($reportType) {
            case 'product_cost':
                $title = 'Product Cost Report';
                $columns = ['product_code', 'product_name', 'std_material_cost', 'std_conversion_cost', 'std_total_cost', 'status'];
                $scCols = crGetColumns($custPdo, 'standard_cost');
                if (!empty($scCols)) {
                    $w = crBuildTableWhere($scCols, $filters, $allowedPeriodIds);
                    $prodExpr = isset($scCols['product_code']) ? 'COALESCE(product_code, item_code)' : 'item_code';
                    $sql = "
                        SELECT {$prodExpr} AS product_code,
                               {$prodExpr} AS product_name,
                               COALESCE(std_material_cost, std_material, 0) AS std_material_cost,
                               COALESCE(std_conversion_cost, std_conversion, 0) AS std_conversion_cost,
                               COALESCE(std_total_cost, cost_value, 0) AS std_total_cost,
                               COALESCE(status, 'Active') AS status
                        FROM public.standard_cost
                        {$w['where']}
                        ORDER BY {$prodExpr} ASC
                        LIMIT 200
                    ";
                    $stmt = $custPdo->prepare($sql);
                    $stmt->execute($w['params']);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
                $note = empty($rows) ? 'No standard/product costing records found for the selected customer scope.' : 'Consolidated from standard_cost records.';
                break;

            case 'inventory_valuation':
                $title = 'Inventory Valuation';
                $columns = ['item_code', 'item_name', 'location_code', 'total_qty', 'avg_rate', 'total_value'];
                $mCols = crGetColumns($custPdo, 'material_transaction');
                if (!empty($mCols) && isset($mCols['amount'])) {
                    $w = crBuildTableWhere($mCols, $filters, $allowedPeriodIds);
                    $sql = "
                        SELECT COALESCE(item_code, '') AS item_code,
                               COALESCE(item_name, '') AS item_name,
                               COALESCE(location_code, '') AS location_code,
                               COALESCE(SUM(qty), 0) AS total_qty,
                               CASE WHEN SUM(qty) <> 0 THEN ROUND((SUM(amount) / SUM(qty))::numeric, 4) ELSE 0 END AS avg_rate,
                               COALESCE(SUM(amount), 0) AS total_value
                        FROM public.material_transaction
                        {$w['where']}
                        GROUP BY item_code, item_name, location_code
                        ORDER BY total_value DESC
                        LIMIT 200
                    ";
                    $stmt = $custPdo->prepare($sql);
                    $stmt->execute($w['params']);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
                $note = empty($rows) ? 'No material transaction records found for inventory valuation.' : 'Valued from consolidated material transactions.';
                break;

            case 'standard_vs_actual':
            case 'variance_analysis':
                $title = ($reportType === 'variance_analysis') ? 'Variance Analysis' : 'Standard vs Actual Report';
                $columns = ['product_code', 'std_rate', 'actual_rate', 'rate_variance', 'qty', 'total_variance'];
                $mCols = crGetColumns($custPdo, 'material_transaction');
                if (!empty($mCols) && isset($mCols['std_rate']) && isset($mCols['actual_rate'])) {
                    $w = crBuildTableWhere($mCols, $filters, $allowedPeriodIds);
                    $sql = "
                        SELECT COALESCE(NULLIF(TRIM(product_code), ''), item_code) AS product_code,
                               ROUND(AVG(COALESCE(std_rate, 0))::numeric, 4) AS std_rate,
                               ROUND(AVG(COALESCE(actual_rate, rate, 0))::numeric, 4) AS actual_rate,
                               ROUND((AVG(COALESCE(actual_rate, rate, 0)) - AVG(COALESCE(std_rate, 0)))::numeric, 4) AS rate_variance,
                               ROUND(SUM(COALESCE(qty, 0))::numeric, 4) AS qty,
                               ROUND(SUM((COALESCE(actual_rate, rate, 0) - COALESCE(std_rate, 0)) * COALESCE(qty, 0))::numeric, 2) AS total_variance
                        FROM public.material_transaction
                        {$w['where']}
                        GROUP BY COALESCE(NULLIF(TRIM(product_code), ''), item_code)
                        ORDER BY ABS(SUM((COALESCE(actual_rate, rate, 0) - COALESCE(std_rate, 0)) * COALESCE(qty, 0))) DESC
                        LIMIT 200
                    ";
                    $stmt = $custPdo->prepare($sql);
                    $stmt->execute($w['params']);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
                $note = empty($rows) ? 'No standard vs actual rate records available for the selected scope.' : 'Positive variance indicates Actual > Standard (Unfavourable); negative indicates Favourable.';
                break;

            case 'material_consumption':
                $title = 'Material Consumption Report';
                $columns = ['doc_date', 'location_code', 'item_code', 'item_name', 'qty', 'uom', 'rate', 'amount'];
                $mCols = crGetColumns($custPdo, 'material_transaction');
                if (!empty($mCols)) {
                    $w = crBuildTableWhere($mCols, $filters, $allowedPeriodIds);
                    $sql = "
                        SELECT doc_date, location_code, item_code, item_name, qty, uom, rate, amount
                        FROM public.material_transaction
                        {$w['where']}
                        ORDER BY doc_date DESC NULLS LAST, id DESC
                        LIMIT 200
                    ";
                    $stmt = $custPdo->prepare($sql);
                    $stmt->execute($w['params']);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
                $note = empty($rows) ? 'No material consumption records found for the selected scope.' : 'Showing up to 200 latest material transactions.';
                break;

            case 'reconciliation':
                $title = 'Reconciliation Report';
                $columns = ['location_code', 'period_code', 'tb_rows', 'tb_closing_total', 'mapped_rows', 'allocated_total', 'variance'];
                $tbCols = crGetColumns($custPdo, 'trial_balance');
                if (!empty($tbCols)) {
                    $w = crBuildTableWhere($tbCols, $filters, $allowedPeriodIds);
                    $tbSql = "
                        SELECT UPPER(TRIM(COALESCE(location_code, ''))) AS location_code,
                               COALESCE(period_code, '') AS period_code,
                               COUNT(*) AS tb_rows,
                               COALESCE(SUM(closing_balance), 0) AS tb_closing_total
                        FROM public.trial_balance
                        {$w['where']}
                        GROUP BY UPPER(TRIM(COALESCE(location_code, ''))), COALESCE(period_code, '')
                        ORDER BY period_code, location_code
                    ";
                    $stmt = $custPdo->prepare($tbSql);
                    $stmt->execute($w['params']);
                    $tbAgg = [];
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $k = $r['location_code'] . '|' . $r['period_code'];
                        $tbAgg[$k] = [
                            'location_code'    => $r['location_code'],
                            'period_code'      => $r['period_code'],
                            'tb_rows'          => (int)$r['tb_rows'],
                            'tb_closing_total' => (float)$r['tb_closing_total'],
                            'mapped_rows'      => 0,
                            'allocated_total'  => 0.0,
                            'variance'         => (float)$r['tb_closing_total'],
                        ];
                    }
                    $tbmCols = crGetColumns($custPdo, 'trial_balance_mappings');
                    if (!empty($tbmCols) && isset($tbmCols['allocated_amount'])) {
                        $w2 = crBuildTableWhere($tbmCols, $filters, $allowedPeriodIds);
                        $ac = isset($tbmCols['is_active']) ? (($w2['where'] === '' ? 'WHERE ' : ' AND ') . 'is_active = TRUE') : '';
                        $mSql = "
                            SELECT UPPER(TRIM(COALESCE(location_code, ''))) AS location_code,
                                   COALESCE(period_code, '') AS period_code,
                                   COUNT(*) AS mapped_rows,
                                   COALESCE(SUM(allocated_amount), 0) AS allocated_total
                            FROM public.trial_balance_mappings
                            {$w2['where']} {$ac}
                            GROUP BY UPPER(TRIM(COALESCE(location_code, ''))), COALESCE(period_code, '')
                        ";
                        $stmt2 = $custPdo->prepare($mSql);
                        $stmt2->execute($w2['params']);
                        foreach ($stmt2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                            $k = $r['location_code'] . '|' . $r['period_code'];
                            if (!isset($tbAgg[$k])) {
                                $tbAgg[$k] = [
                                    'location_code'    => $r['location_code'],
                                    'period_code'      => $r['period_code'],
                                    'tb_rows'          => 0,
                                    'tb_closing_total' => 0.0,
                                    'mapped_rows'      => 0,
                                    'allocated_total'  => 0.0,
                                    'variance'         => 0.0,
                                ];
                            }
                            $tbAgg[$k]['mapped_rows'] = (int)$r['mapped_rows'];
                            $tbAgg[$k]['allocated_total'] = (float)$r['allocated_total'];
                            $tbAgg[$k]['variance'] = $tbAgg[$k]['tb_closing_total'] - $tbAgg[$k]['allocated_total'];
                        }
                    }
                    $rows = array_values($tbAgg);
                }
                $note = empty($rows) ? 'No trial balance or mapping records found for reconciliation.' : 'Compares Trial Balance closing totals vs active mapped allocations per plant and period.';
                break;

            case 'plant_cost_comparison':
                crRespond([
                    'success' => true,
                    'report_type' => $reportType,
                    'title' => 'Plant Cost Comparison',
                    'use_overview_table' => true,
                    'note' => 'Displayed in the Plant-wise Comparison table above.',
                ]);
                break;

            default:
                crRespond(['success' => false, 'error_code' => 'INVALID_REPORT', 'message' => 'Unknown report type.'], 400);
        }

        crRespond([
            'success'     => true,
            'report_type' => $reportType,
            'title'       => $title,
            'columns'     => $columns,
            'rows'        => $rows,
            'note'        => $note,
        ]);
    }

    // ------------------------------------------------------------------
    // ACTION: DRILLDOWN (Company → Plant → FY → Period → Underlying Rows)
    // ------------------------------------------------------------------
    if ($action === 'drilldown') {
        $source = strtolower(trim((string)($_GET['source'] ?? 'trial_balance')));
        $allowedSources = ['trial_balance', 'trial_balance_mappings', 'costing_allocation', 'material_transaction', 'production_transaction', 'standard_cost'];
        if (!in_array($source, $allowedSources, true)) {
            $source = 'trial_balance';
        }
        $cols = crGetColumns($custPdo, $source);
        if (empty($cols)) {
            crRespond([
                'success' => true,
                'source'  => $source,
                'columns' => [],
                'rows'    => [],
                'message' => "Table '{$source}' is not provisioned for this customer yet.",
            ]);
        }
        $w = crBuildTableWhere($cols, $filters, $allowedPeriodIds);
        $sql = "SELECT * FROM public.\"{$source}\" {$w['where']} LIMIT 150";
        $stmt = $custPdo->prepare($sql);
        $stmt->execute($w['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $colNames = !empty($rows) ? array_keys($rows[0]) : array_keys($cols);
        crRespond([
            'success' => true,
            'source'  => $source,
            'columns' => $colNames,
            'rows'    => $rows,
            'count'   => count($rows),
            'message' => empty($rows) ? 'No underlying records found for the selected drill-down context.' : 'Showing up to 150 underlying records.',
        ]);
    }

    crRespond([
        'success'    => false,
        'error_code' => 'INVALID_ACTION',
        'message'    => 'Unsupported action. Allowed actions: overview, report, drilldown.',
    ], 400);
} catch (Throwable $e) {
    error_log("consolidated_reports_api.php query error (cid={$sessionCustomerId}, action={$action}): " . $e->getMessage());
    crRespond([
        'success'    => false,
        'error_code' => 'QUERY_FAILED',
        'message'    => 'Unable to retrieve consolidated reporting data right now.',
    ], 500);
}
