<?php
/**
 * Cost360 - Routing Master Service Layer
 *
 * Manages manufacturing operations and product routing sequences stored in
 * the tenant-isolated Customer Database (`public.routing`).
 *
 * Simplified 16-column schema:
 *   id (PK), company_code, division_code, location_code, product_code,
 *   item_no, item_code, item_desc, op_no, op_name, op_time, plant_name,
 *   created_at, created_by, modified_at, modified_by
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/masters.php';

/**
 * Normalizes and validates an OPTime unit string ('Seconds', 'Minutes', 'Hours').
 */
function normalizeRoutingTimeUnit(?string $rawUnit, bool $required = false): ?string {
    $trimmed = trim((string)($rawUnit ?? ''));
    if ($trimmed === '') {
        if ($required) {
            throw new InvalidArgumentException("Please select an OPTime Unit (Seconds, Minutes, or Hours).");
        }
        return null;
    }

    $map = [
        'seconds' => 'Seconds',
        'second'  => 'Seconds',
        'sec'     => 'Seconds',
        's'       => 'Seconds',
        'minutes' => 'Minutes',
        'minute'  => 'Minutes',
        'min'     => 'Minutes',
        'm'       => 'Minutes',
        'hours'   => 'Hours',
        'hour'    => 'Hours',
        'hr'      => 'Hours',
        'hrs'     => 'Hours',
        'h'       => 'Hours'
    ];
    $key = strtolower($trimmed);
    if (!isset($map[$key])) {
        throw new InvalidArgumentException("Invalid OPTime Unit '{$trimmed}'. Supported units: Seconds, Minutes, Hours.");
    }
    return $map[$key];
}

/**
 * Converts a numeric OPTime in the given unit ('Seconds', 'Minutes', 'Hours') into normalized hours
 * with 10 decimal places internally so summing operations stays accurate before display rounding.
 */
function convertRoutingOpTimeToHours(?float $opTime, ?string $unit): ?float {
    if ($opTime === null || $unit === null || trim($unit) === '') {
        return null;
    }
    if ($opTime < 0) {
        throw new InvalidArgumentException("OPTime must be non-negative.");
    }

    $canonical = normalizeRoutingTimeUnit($unit, true);
    if ($canonical === 'Seconds') {
        return round($opTime / 3600.0, 10);
    }
    if ($canonical === 'Minutes') {
        return round($opTime / 60.0, 10);
    }
    return round($opTime, 10);
}

/**
 * Ensures `public.routing` has the required columns and indexes in the active Customer Database
 * without dropping or altering existing data.
 */
function ensureRoutingTableExists(PDO $custPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($custPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $ddl = "
        CREATE TABLE IF NOT EXISTS public.routing (
            id            BIGSERIAL PRIMARY KEY,
            company_code  VARCHAR(100),
            division_code VARCHAR(100),
            location_code VARCHAR(100),
            product_code  VARCHAR(100),
            item_no       VARCHAR(100),
            item_code     VARCHAR(100),
            item_desc     TEXT,
            op_no         INT,
            op_name       VARCHAR(255),
            op_time       NUMERIC(12,4),
            op_time_unit  VARCHAR(20),
            op_time_hours NUMERIC(18,10),
            plant_name    VARCHAR(255),
            created_at    TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            created_by    BIGINT,
            modified_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            modified_by   BIGINT
        );

        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS company_code VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS division_code VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS location_code VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS product_code VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_no VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_code VARCHAR(100);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS item_desc TEXT;
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_no INT;
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_name VARCHAR(255);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_time NUMERIC(12,4);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_time_unit VARCHAR(20);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS op_time_hours NUMERIC(18,10);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS plant_name VARCHAR(255);
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS created_by BIGINT;
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS modified_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
        ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS modified_by BIGINT;

        DO \$\$
        DECLARE
            v_col TEXT;
        BEGIN
            FOREACH v_col IN ARRAY ARRAY['item_code', 'product_code'] LOOP
                IF EXISTS (
                    SELECT 1 FROM information_schema.columns
                    WHERE table_schema = 'public'
                      AND table_name = 'routing'
                      AND column_name = v_col
                      AND is_nullable = 'NO'
                ) THEN
                    EXECUTE format('ALTER TABLE public.routing ALTER COLUMN %I DROP NOT NULL', v_col);
                END IF;
            END LOOP;
        END \$\$;

        CREATE INDEX IF NOT EXISTS idx_routing_product_code ON public.routing (product_code);
        CREATE INDEX IF NOT EXISTS idx_routing_company_code ON public.routing (company_code);
        CREATE INDEX IF NOT EXISTS idx_routing_item_no ON public.routing (item_no);
        CREATE INDEX IF NOT EXISTS idx_routing_item_code ON public.routing (item_code);
        CREATE INDEX IF NOT EXISTS idx_routing_op_no ON public.routing (op_no);
        CREATE INDEX IF NOT EXISTS idx_routing_org_item ON public.routing (company_code, division_code, location_code, product_code, item_no);
    ";

    $custPdo->exec($ddl);
    $initialized[$pdoHash] = true;
}

/**
 * Resolves accessible user display names from the Central DB for audit display.
 */
function resolveRoutingUserNames(array $userIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
    if (empty($ids)) {
        return [];
    }
    try {
        $globalPdo = getDbConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $globalPdo->prepare("
            SELECT user_id, COALESCE(NULLIF(full_name, ''), email, username, 'User #' || user_id::text) AS display_name
            FROM public.users
            WHERE user_id IN ({$placeholders})
        ");
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['user_id']] = $row['display_name'];
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Validates that a company_code (if provided) is accessible to the user in the active customer tenant.
 */
function assertAccessibleCompanyCode(?string $companyCode, int $userId, int $customerId): ?array {
    $code = trim((string)$companyCode);
    if ($code === '') {
        return null;
    }
    $companies = getUserAccessibleCompanies($userId, $customerId);
    foreach ($companies as $c) {
        if (strcasecmp(trim((string)$c['company_code']), $code) === 0) {
            return $c;
        }
    }
    throw new InvalidArgumentException("Company Code '{$code}' is invalid or not authorized for your tenant.");
}

/**
 * Resolves the authoritative organizational context from the user's active session.
 */
function resolveRoutingContext(array $override = []): array {
    $org = getActiveOrganizationContext() ?? [];
    $authUser = getAuthUser();
    $userId = (int)($authUser['user_id'] ?? 0);

    $customerId = (int)($org['customer_id'] ?? $override['customer_id'] ?? 0);
    if ($customerId <= 0 && $userId > 0) {
        $customerId = (int)getUserCustomerTenantId($userId);
    }

    $companyId = (int)($org['company_id'] ?? 0);
    $companyCode = trim((string)($org['company_code'] ?? ''));
    $companyName = trim((string)($org['company_name'] ?? ''));

    if ($companyCode === '' && $customerId > 0 && $userId > 0) {
        $companies = getUserAccessibleCompanies($userId, $customerId);
        if (!empty($companies)) {
            $companyId = (int)$companies[0]['company_id'];
            $companyCode = trim((string)$companies[0]['company_code']);
            $companyName = trim((string)$companies[0]['company_name']);
        }
    }

    $divisionId = !empty($org['division_id']) ? (int)$org['division_id'] : null;
    $divisionCode = trim((string)($org['division_code'] ?? ''));
    $divisionName = trim((string)($org['division_name'] ?? ''));

    $locationCode = trim((string)($org['location_code'] ?? ''));
    $locationName = trim((string)($org['location_name'] ?? ''));
    $plantName = trim((string)($org['plant_name'] ?? ''));
    $periodId = !empty($org['period_id']) ? (int)$org['period_id'] : null;
    $periodName = trim((string)($org['period_name'] ?? ''));

    return [
        'user_id'       => $userId,
        'username'      => $authUser['email'] ?? ($authUser['username'] ?? 'system'),
        'customer_id'   => $customerId,
        'customer_code' => trim((string)($org['customer_code'] ?? '')),
        'customer_name' => trim((string)($org['customer_name'] ?? '')),
        'company_id'    => $companyId,
        'company_code'  => $companyCode,
        'company_name'  => $companyName,
        'division_id'   => $divisionId,
        'division_code' => $divisionCode,
        'division_name' => $divisionName,
        'location_code' => $locationCode,
        'location_name' => $locationName,
        'plant_name'    => $plantName,
        'period_id'     => $periodId,
        'period_name'   => $periodName,
    ];
}

/**
 * Loads Location, Product, Item, and Plant options strictly scoped to the active Company & Division context.
 */
function getRoutingDropdownOptions(PDO $custPdo, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    $userId = (int)$ctx['user_id'];
    $companyId = (int)($ctx['company_id'] ?? 0);
    $divisionId = !empty($ctx['division_id']) ? (int)$ctx['division_id'] : null;
    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    $locations = [];
    $plants = [];
    if ($companyId > 0) {
        if ($divisionId) {
            $locations = getUserAccessibleLocations($userId, $companyId, $divisionId);
            $plants = getUserAccessiblePlants($userId, $companyId, $divisionId);
        } else {
            $divisions = getUserAccessibleDivisions($userId, $companyId);
            $seenLoc = [];
            $seenPlant = [];
            foreach ($divisions as $div) {
                $did = (int)$div['division_id'];
                foreach (getUserAccessibleLocations($userId, $companyId, $did) as $loc) {
                    $k = strtoupper(($loc['type'] ?? '') . ':' . ($loc['code'] ?? ''));
                    if (!isset($seenLoc[$k])) {
                        $seenLoc[$k] = true;
                        $loc['division_code'] = $div['division_code'];
                        $locations[] = $loc;
                    }
                }
                foreach (getUserAccessiblePlants($userId, $companyId, $did) as $pl) {
                    $pk = strtoupper((string)($pl['plant_code'] ?? $pl['plant_id']));
                    if (!isset($seenPlant[$pk])) {
                        $seenPlant[$pk] = true;
                        $plants[] = $pl;
                    }
                }
            }
        }
    }

    $orgWhereParts = [];
    $orgParams = [];
    if ($companyCode !== '') {
        $orgWhereParts[] = "(company_code IS NULL OR company_code = '' OR LOWER(company_code) = LOWER(:comp))";
        $orgParams[':comp'] = $companyCode;
    }
    if ($divisionCode !== '') {
        $orgWhereParts[] = "(division_code IS NULL OR division_code = '' OR LOWER(division_code) = LOWER(:div))";
        $orgParams[':div'] = $divisionCode;
    }
    $orgWhereSql = !empty($orgWhereParts) ? ('WHERE ' . implode(' AND ', $orgWhereParts)) : '';

    $productMap = [];
    $addProduct = function ($code, $name = '') use (&$productMap) {
        $c = trim((string)$code);
        if ($c === '') return;
        $k = strtoupper($c);
        if (!isset($productMap[$k])) {
            $productMap[$k] = ['product_code' => $c, 'product_name' => trim((string)$name)];
        } elseif ($productMap[$k]['product_name'] === '' && trim((string)$name) !== '') {
            $productMap[$k]['product_name'] = trim((string)$name);
        }
    };

    if ($custPdo->query("SELECT to_regclass('public.product_master')")->fetchColumn()) {
        try {
            $stmt = $custPdo->query("SELECT DISTINCT product_code, product_name FROM public.product_master WHERE product_code IS NOT NULL AND product_code <> '' ORDER BY product_code LIMIT 500");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $addProduct($r['product_code'], $r['product_name'] ?? '');
            }
        } catch (Throwable $e) {}
    }

    $itemMap = [];
    $addItem = function ($code, $no = '', $desc = '') use (&$itemMap) {
        $c = trim((string)$code);
        $n = trim((string)$no);
        $key = strtoupper($c !== '' ? $c : $n);
        if ($key === '') return;
        if (!isset($itemMap[$key])) {
            $itemMap[$key] = [
                'item_code' => $c,
                'item_no'   => $n !== '' ? $n : $c,
                'item_desc' => trim((string)$desc)
            ];
        }
    };

    if ($custPdo->query("SELECT to_regclass('public.items')")->fetchColumn()) {
        try {
            $stmt = $custPdo->prepare("
                SELECT DISTINCT item_code, COALESCE(NULLIF(item_name, ''), item_description, '') AS item_desc, item_type, product
                FROM public.items
                {$orgWhereSql}
                ORDER BY item_code
                LIMIT 500
            ");
            $stmt->execute($orgParams);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ic = trim((string)($r['item_code'] ?? ''));
                if ($ic !== '') {
                    $addItem($ic, $ic, $r['item_desc'] ?? '');
                    if (stripos((string)($r['item_type'] ?? ''), 'finished') !== false || !empty($r['product'])) {
                        $addProduct($ic, $r['item_desc'] ?? '');
                    }
                }
            }
        } catch (Throwable $e) {}
    }

    if ($custPdo->query("SELECT to_regclass('public.bom')")->fetchColumn()) {
        try {
            $stmt = $custPdo->prepare("SELECT DISTINCT parent_item_code FROM public.bom {$orgWhereSql} LIMIT 500");
            $stmt->execute($orgParams);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pCode) {
                $addProduct($pCode);
            }
        } catch (Throwable $e) {}
    }

    try {
        $stmt = $custPdo->prepare("
            SELECT DISTINCT product_code, item_no, item_code, item_desc
            FROM public.routing
            {$orgWhereSql}
            ORDER BY product_code NULLS LAST, item_no NULLS LAST
            LIMIT 500
        ");
        $stmt->execute($orgParams);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $addProduct($r['product_code'] ?? '');
            $addItem($r['item_code'] ?? '', $r['item_no'] ?? '', $r['item_desc'] ?? '');
        }
    } catch (Throwable $e) {}

    ksort($productMap);
    ksort($itemMap);

    return [
        'context'   => [
            'company_code'  => $companyCode,
            'company_name'  => $ctx['company_name'] ?? '',
            'division_code' => $divisionCode,
            'division_name' => $ctx['division_name'] ?? '',
            'period_id'     => $ctx['period_id'] ?? null,
            'period_name'   => $ctx['period_name'] ?? ''
        ],
        'locations' => $locations,
        'plants'    => array_map(fn($p) => [
            'plant_id'   => (int)$p['plant_id'],
            'plant_code' => $p['plant_code'],
            'plant_name' => $p['plant_name']
        ], $plants),
        'products'  => array_values($productMap),
        'items'     => array_values($itemMap)
    ];
}

/**
 * Builds shared WHERE clause & parameter bindings for Routing Master queries
 * (used by list, KPI summary, and Excel export).
 */
function buildRoutingWhereClause(array $filters, array $ctx): array {
    $companyCode  = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));
    $locationCode = trim((string)($filters['location_code'] ?? ''));
    $productCode  = trim((string)($filters['product_code'] ?? ''));
    $itemCode     = trim((string)($filters['item_code'] ?? ''));
    $search       = trim((string)($filters['search'] ?? ''));

    $where = [];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "(company_code IS NULL OR company_code = '' OR LOWER(company_code) = LOWER(:ctx_company_code))";
        $params[':ctx_company_code'] = $companyCode;
    }
    if ($divisionCode !== '') {
        $where[] = "(division_code IS NULL OR division_code = '' OR LOWER(division_code) = LOWER(:ctx_division_code))";
        $params[':ctx_division_code'] = $divisionCode;
    }
    if ($locationCode !== '') {
        $where[] = "LOWER(COALESCE(location_code, '')) = LOWER(:location_code)";
        $params[':location_code'] = $locationCode;
    }
    if ($productCode !== '') {
        $where[] = "COALESCE(product_code, '') ILIKE :product_code";
        $params[':product_code'] = '%' . $productCode . '%';
    }
    if ($itemCode !== '') {
        $where[] = "COALESCE(item_code, '') ILIKE :item_code";
        $params[':item_code'] = '%' . $itemCode . '%';
    }
    if ($search !== '') {
        $where[] = "(
            COALESCE(item_no, '') ILIKE :search OR
            COALESCE(item_code, '') ILIKE :search OR
            COALESCE(item_desc, '') ILIKE :search OR
            COALESCE(op_name, '') ILIKE :search OR
            COALESCE(plant_name, '') ILIKE :search OR
            COALESCE(op_time_unit, '') ILIKE :search OR
            CAST(COALESCE(op_no, 0) AS TEXT) ILIKE :search OR
            COALESCE(CAST(op_time AS TEXT), '') ILIKE :search
        )";
        $params[':search'] = '%' . $search . '%';
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    return [$whereSql, $params];
}

function resolveRoutingOrderSql(string $sortBy, string $sortDir): string {
    $sortMap = [
        'id'          => 'id',
        'item_no'     => "COALESCE(NULLIF(item_no, ''), NULLIF(item_code, ''), '')",
        'item_code'   => "COALESCE(item_code, '')",
        'item_desc'   => "COALESCE(item_desc, '')",
        'op_no'       => 'COALESCE(op_no, 0)',
        'op_name'     => "COALESCE(op_name, '')",
        'op_time'     => 'COALESCE(op_time, 0)',
        'plant_name'  => "COALESCE(plant_name, '')",
        'created_at'  => 'created_at',
        'modified_at' => 'modified_at'
    ];
    $reqSort = strtolower(trim($sortBy));
    $dir = strtoupper($sortDir) === 'DESC' ? 'DESC' : 'ASC';
    $tieBreaker = "COALESCE(NULLIF(item_no, ''), NULLIF(item_code, ''), product_code, '') ASC, COALESCE(op_no, 0) ASC, id ASC";
    if ($reqSort !== '' && isset($sortMap[$reqSort])) {
        return "{$sortMap[$reqSort]} {$dir}, {$tieBreaker}";
    }
    return $tieBreaker;
}

/**
 * Lists routing operations with context scoping, filtering, global search, sorting, pagination, and KPIs.
 */
function listRoutingRecords(PDO $custPdo, array $filters, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    [$whereSql, $params] = buildRoutingWhereClause($filters, $ctx);
    $orderSql = resolveRoutingOrderSql((string)($filters['sort_by'] ?? ''), (string)($filters['sort_dir'] ?? 'ASC'));

    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(500, (int)($filters['limit'] ?? 25)));
    $offset = ($page - 1) * $limit;

    $summaryStmt = $custPdo->prepare("
        SELECT
            COUNT(*) AS total_rows,
            COUNT(DISTINCT NULLIF(COALESCE(NULLIF(item_no, ''), item_code, product_code), '')) AS distinct_items,
            COUNT(DISTINCT NULLIF(product_code, '')) AS distinct_products,
            COALESCE(SUM(op_time), 0) AS total_op_time,
            COALESCE(SUM(op_time_hours), 0) AS total_op_time_hours,
            COUNT(*) FILTER (WHERE op_time_hours IS NOT NULL) AS normalized_ops_count,
            COUNT(*) FILTER (WHERE op_time IS NOT NULL AND op_time_unit IS NULL) AS legacy_unassigned_unit_count
        FROM public.routing
        {$whereSql}
    ");
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [
        'total_rows' => 0, 'distinct_items' => 0, 'distinct_products' => 0,
        'total_op_time' => 0, 'total_op_time_hours' => 0,
        'normalized_ops_count' => 0, 'legacy_unassigned_unit_count' => 0
    ];
    $total = (int)$summary['total_rows'];

    $dataSql = "
        SELECT
            id,
            company_code,
            division_code,
            location_code,
            product_code,
            item_no,
            item_code,
            item_desc,
            op_no,
            op_name,
            op_time,
            op_time_unit,
            op_time_hours,
            plant_name,
            created_at,
            created_by,
            modified_at,
            modified_by,
            COUNT(*) OVER (
                PARTITION BY
                    COALESCE(company_code, ''),
                    COALESCE(division_code, ''),
                    COALESCE(location_code, ''),
                    COALESCE(product_code, ''),
                    COALESCE(NULLIF(item_no, ''), NULLIF(item_code, ''), id::text)
            ) AS item_op_count
        FROM public.routing
        {$whereSql}
        ORDER BY {$orderSql}
        LIMIT :limit OFFSET :offset
    ";
    $dataStmt = $custPdo->prepare($dataSql);
    foreach ($params as $k => $v) {
        $dataStmt->bindValue($k, $v);
    }
    $dataStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $dataStmt->execute();
    $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'data'        => $rows,
        'total'       => $total,
        'page'        => $page,
        'limit'       => $limit,
        'total_pages' => max(1, (int)ceil($total / $limit)),
        'summary'     => [
            'total_operations'             => $total,
            'distinct_items'               => (int)$summary['distinct_items'],
            'distinct_products'            => (int)$summary['distinct_products'],
            'total_op_time'                => (float)$summary['total_op_time'],
            'total_op_time_hours'          => round((float)$summary['total_op_time_hours'], 6),
            'exact_total_op_time_hours'    => (float)$summary['total_op_time_hours'],
            'normalized_ops_count'         => (int)$summary['normalized_ops_count'],
            'legacy_unassigned_unit_count' => (int)$summary['legacy_unassigned_unit_count']
        ]
    ];
}

/**
 * Fetches all matching routing records for Excel export (capped at 50,000 rows for memory safety).
 */
function fetchRoutingRecordsForExport(PDO $custPdo, array $filters, array $ctx): array {
    ensureRoutingTableExists($custPdo);
    [$whereSql, $params] = buildRoutingWhereClause($filters, $ctx);
    $orderSql = resolveRoutingOrderSql((string)($filters['sort_by'] ?? ''), (string)($filters['sort_dir'] ?? 'ASC'));

    $stmt = $custPdo->prepare("
        SELECT
            company_code,
            division_code,
            location_code,
            product_code,
            item_no,
            item_code,
            item_desc,
            op_no,
            op_name,
            op_time,
            op_time_unit,
            op_time_hours,
            plant_name,
            created_at,
            modified_at
        FROM public.routing
        {$whereSql}
        ORDER BY {$orderSql}
        LIMIT 50000
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetches a single routing record along with all sibling operations for the same item & scope.
 */
function getRoutingDetails(PDO $custPdo, int $id): ?array {
    ensureRoutingTableExists($custPdo);

    $stmt = $custPdo->prepare("SELECT * FROM public.routing WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $anchor = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$anchor) {
        return null;
    }

    $itemKey = trim((string)($anchor['item_no'] ?? '')) !== ''
        ? trim((string)$anchor['item_no'])
        : trim((string)($anchor['item_code'] ?? ''));

    $sibSql = "
        SELECT
            id, company_code, division_code, location_code, product_code,
            item_no, item_code, item_desc,
            op_no, op_name, op_time, op_time_unit, op_time_hours, plant_name,
            created_at, created_by, modified_at, modified_by
        FROM public.routing
        WHERE LOWER(COALESCE(company_code, '')) = LOWER(:comp)
          AND LOWER(COALESCE(division_code, '')) = LOWER(:div)
          AND LOWER(COALESCE(location_code, '')) = LOWER(:loc)
          AND LOWER(COALESCE(product_code, '')) = LOWER(:prod)
    ";
    $sibParams = [
        ':comp' => (string)($anchor['company_code'] ?? ''),
        ':div'  => (string)($anchor['division_code'] ?? ''),
        ':loc'  => (string)($anchor['location_code'] ?? ''),
        ':prod' => (string)($anchor['product_code'] ?? '')
    ];

    if (trim((string)($anchor['item_no'] ?? '')) !== '') {
        $sibSql .= " AND LOWER(COALESCE(item_no, '')) = LOWER(:item_key)";
        $sibParams[':item_key'] = trim((string)$anchor['item_no']);
    } elseif ($itemKey !== '') {
        $sibSql .= " AND (COALESCE(item_no, '') = '' AND LOWER(COALESCE(item_code, '')) = LOWER(:item_key))";
        $sibParams[':item_key'] = $itemKey;
    } else {
        $sibSql .= " AND id = :anchor_id";
        $sibParams[':anchor_id'] = $id;
    }

    $sibSql .= " ORDER BY COALESCE(op_no, 0) ASC, id ASC";
    $sibStmt = $custPdo->prepare($sibSql);
    $sibStmt->execute($sibParams);
    $operations = $sibStmt->fetchAll(PDO::FETCH_ASSOC);

    $userIds = [];
    foreach ($operations as $op) {
        if (!empty($op['created_by'])) $userIds[] = (int)$op['created_by'];
        if (!empty($op['modified_by'])) $userIds[] = (int)$op['modified_by'];
    }
    $userMap = resolveRoutingUserNames($userIds);

    foreach ($operations as &$op) {
        $op['created_by_name']  = !empty($op['created_by']) ? ($userMap[(int)$op['created_by']] ?? ('User #' . $op['created_by'])) : 'System';
        $op['modified_by_name'] = !empty($op['modified_by']) ? ($userMap[(int)$op['modified_by']] ?? ('User #' . $op['modified_by'])) : 'System';
    }
    unset($op);

    $anchor['created_by_name']  = !empty($anchor['created_by']) ? ($userMap[(int)$anchor['created_by']] ?? ('User #' . $anchor['created_by'])) : 'System';
    $anchor['modified_by_name'] = !empty($anchor['modified_by']) ? ($userMap[(int)$anchor['modified_by']] ?? ('User #' . $anchor['modified_by'])) : 'System';

    $totalRaw = 0.0;
    $totalHours = 0.0;
    $normalizedCount = 0;
    $legacyUnconvertedCount = 0;
    $unitsSeen = [];
    foreach ($operations as $op) {
        if ($op['op_time'] !== null && $op['op_time'] !== '') {
            $totalRaw += (float)$op['op_time'];
        }
        $u = trim((string)($op['op_time_unit'] ?? ''));
        if ($u !== '') {
            $unitsSeen[$u] = true;
        }
        if ($op['op_time_hours'] !== null && $op['op_time_hours'] !== '') {
            $totalHours += (float)$op['op_time_hours'];
            $normalizedCount++;
        } elseif ($op['op_time'] !== null && $op['op_time'] !== '') {
            $legacyUnconvertedCount++;
        }
    }

    return [
        'anchor'     => $anchor,
        'operations' => $operations,
        'totals'     => [
            'operation_count'          => count($operations),
            'total_op_time'            => round($totalRaw, 4),
            'total_op_time_hours'      => round($totalHours, 6),
            'exact_total_op_time_hours'=> $totalHours,
            'normalized_ops_count'     => $normalizedCount,
            'unconverted_ops_count'    => $legacyUnconvertedCount,
            'units_used'               => array_keys($unitsSeen)
        ]
    ];
}

/**
 * Checks if a duplicate operation exists for the given scope and op_no.
 */
function hasDuplicateRoutingOp(
    PDO $custPdo,
    string $companyCode,
    string $divisionCode,
    string $locationCode,
    string $productCode,
    string $itemNo,
    int $opNo,
    array $excludeIds = []
): bool {
    $sql = "
        SELECT id FROM public.routing
        WHERE LOWER(COALESCE(company_code, '')) = LOWER(:comp)
          AND LOWER(COALESCE(division_code, '')) = LOWER(:div)
          AND LOWER(COALESCE(location_code, '')) = LOWER(:loc)
          AND LOWER(COALESCE(product_code, '')) = LOWER(:prod)
          AND LOWER(COALESCE(item_no, '')) = LOWER(:item_no)
          AND op_no = :op_no
    ";
    $params = [
        ':comp'    => $companyCode,
        ':div'     => $divisionCode,
        ':loc'     => $locationCode,
        ':prod'    => $productCode,
        ':item_no' => $itemNo,
        ':op_no'   => $opNo
    ];
    if (!empty($excludeIds)) {
        $phList = [];
        foreach (array_values($excludeIds) as $i => $eid) {
            $ph = ":ex_{$i}";
            $phList[] = $ph;
            $params[$ph] = (int)$eid;
        }
        $sql .= " AND id NOT IN (" . implode(',', $phList) . ")";
    }
    $stmt = $custPdo->prepare($sql . " LIMIT 1");
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}

/**
 * Creates or updates an item routing bundle (with multiple operations) inside a transaction.
 */
function saveRoutingBundle(PDO $custPdo, array $payload, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    $userId = (int)($ctx['user_id'] ?? 0);
    $customerId = (int)($ctx['customer_id'] ?? 0);

    $mode = strtolower(trim((string)($payload['mode'] ?? 'create')));
    $anchorId = isset($payload['id']) && (int)$payload['id'] > 0 ? (int)$payload['id'] : null;

    $companyCode  = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    $locationCode = trim((string)($payload['location_code'] ?? ''));
    $productCode  = trim((string)($payload['product_code'] ?? ''));
    $itemNo       = trim((string)($payload['item_no'] ?? ''));
    $itemCode     = trim((string)($payload['item_code'] ?? ''));
    $itemDesc     = trim((string)($payload['item_desc'] ?? ''));
    $defaultPlant = trim((string)($payload['plant_name'] ?? ''));

    if ($companyCode === '') {
        throw new InvalidArgumentException("Active Company context is required.");
    }
    assertAccessibleCompanyCode($companyCode, $userId, $customerId);

    if ($itemNo === '') {
        throw new InvalidArgumentException("Item No is required.");
    }
    if (strlen($itemNo) > 100 || strlen($itemCode) > 100 || strlen($productCode) > 100) {
        throw new InvalidArgumentException("Code fields must not exceed 100 characters.");
    }

    $operations = $payload['operations'] ?? [];
    if (!is_array($operations) || empty($operations)) {
        throw new InvalidArgumentException("At least one manufacturing operation is required.");
    }

    $bundleUnit = normalizeRoutingTimeUnit($payload['op_time_unit'] ?? null, false);

    $existingGroupIds = [];
    $oldSnapshot = [];
    if ($mode === 'update' || $anchorId !== null) {
        if ($anchorId === null) {
            throw new InvalidArgumentException("Routing record ID is required for update.");
        }
        $details = getRoutingDetails($custPdo, $anchorId);
        if (!$details) {
            throw new RuntimeException("Routing record ID {$anchorId} not found.");
        }
        foreach ($details['operations'] as $exOp) {
            $existingGroupIds[(int)$exOp['id']] = $exOp;
            $oldSnapshot[] = $exOp;
        }
    }

    $normalizedOps = [];
    $seenOpNos = [];
    foreach ($operations as $idx => $op) {
        $rowNum = $idx + 1;
        $opId = isset($op['id']) && (int)$op['id'] > 0 ? (int)$op['id'] : null;
        $rawOpNo = trim((string)($op['op_no'] ?? ''));
        $opName = trim((string)($op['op_name'] ?? ''));
        $rawOpTime = isset($op['op_time']) ? trim((string)$op['op_time']) : '';
        $opPlant = isset($op['plant_name']) ? trim((string)$op['plant_name']) : $defaultPlant;
        $existingOp = ($opId !== null && isset($existingGroupIds[$opId])) ? $existingGroupIds[$opId] : null;
        $rowUnit = array_key_exists('op_time_unit', $op)
            ? normalizeRoutingTimeUnit($op['op_time_unit'], false)
            : ($bundleUnit ?? normalizeRoutingTimeUnit($existingOp['op_time_unit'] ?? null, false));

        if ($rawOpNo === '' || !preg_match('/^\d+$/', $rawOpNo) || (int)$rawOpNo <= 0) {
            throw new InvalidArgumentException("Operation row #{$rowNum}: OP No must be a positive integer (e.g. 10, 20, 30).");
        }
        $opNo = (int)$rawOpNo;

        if ($opName === '') {
            throw new InvalidArgumentException("Operation row #{$rowNum} (OP No {$opNo}): Operation Name is required.");
        }
        if (strlen($opName) > 255) {
            throw new InvalidArgumentException("Operation row #{$rowNum}: Operation Name cannot exceed 255 characters.");
        }
        if (isset($seenOpNos[$opNo])) {
            throw new InvalidArgumentException("Duplicate OP No {$opNo} in operations list (rows #{$seenOpNos[$opNo]} and #{$rowNum}).");
        }
        $seenOpNos[$opNo] = $rowNum;

        $opTime = null;
        if ($rawOpTime !== '') {
            if (!is_numeric($rawOpTime) || (float)$rawOpTime < 0) {
                throw new InvalidArgumentException("Operation row #{$rowNum} (OP No {$opNo}): OP Time must be a valid non-negative number or left blank.");
            }
            $opTime = round((float)$rawOpTime, 4);
        }

        $opTimeHours = ($opTime !== null && $rowUnit !== null)
            ? convertRoutingOpTimeToHours($opTime, $rowUnit)
            : null;

        $normalizedOps[] = [
            'id'            => $opId,
            'op_no'         => $opNo,
            'op_name'       => $opName,
            'op_time'       => $opTime,
            'op_time_unit'  => $rowUnit,
            'op_time_hours' => $opTimeHours,
            'plant_name'    => $opPlant !== '' ? $opPlant : null
        ];
    }

    usort($normalizedOps, fn($a, $b) => $a['op_no'] <=> $b['op_no']);

    $custPdo->beginTransaction();
    try {
        $excludeIds = array_keys($existingGroupIds);
        foreach ($normalizedOps as $op) {
            if (hasDuplicateRoutingOp($custPdo, $companyCode, $divisionCode, $locationCode, $productCode, $itemNo, $op['op_no'], $excludeIds)) {
                throw new InvalidArgumentException("Duplicate routing detected: Item '{$itemNo}' already has OP No {$op['op_no']} in the current scope.");
            }
        }

        $keptIds = [];
        $insertedCount = 0;
        $updatedCount = 0;
        $deletedCount = 0;

        $updateStmt = $custPdo->prepare("
            UPDATE public.routing
            SET company_code  = :comp,
                division_code = :div,
                location_code = :loc,
                product_code  = :prod,
                item_no       = :item_no,
                item_code     = :item_code,
                item_desc     = :item_desc,
                op_no         = :op_no,
                op_name       = :op_name,
                op_time       = :op_time,
                op_time_unit  = :op_time_unit,
                op_time_hours = :op_time_hours,
                plant_name    = :plant_name,
                modified_at   = CURRENT_TIMESTAMP,
                modified_by   = :uid
            WHERE id = :id
        ");

        $insertStmt = $custPdo->prepare("
            INSERT INTO public.routing (
                company_code, division_code, location_code, product_code,
                item_no, item_code, item_desc,
                op_no, op_name, op_time, op_time_unit, op_time_hours, plant_name,
                created_at, created_by, modified_at, modified_by
            ) VALUES (
                :comp, :div, :loc, :prod,
                :item_no, :item_code, :item_desc,
                :op_no, :op_name, :op_time, :op_time_unit, :op_time_hours, :plant_name,
                CURRENT_TIMESTAMP, :uid, CURRENT_TIMESTAMP, :uid
            ) RETURNING id
        ");

        $savedIds = [];
        foreach ($normalizedOps as $op) {
            if ($op['id'] !== null && isset($existingGroupIds[$op['id']])) {
                $updateStmt->execute([
                    ':comp'          => $companyCode !== '' ? $companyCode : null,
                    ':div'           => $divisionCode !== '' ? $divisionCode : null,
                    ':loc'           => $locationCode !== '' ? $locationCode : null,
                    ':prod'          => $productCode !== '' ? $productCode : null,
                    ':item_no'       => $itemNo,
                    ':item_code'     => $itemCode !== '' ? $itemCode : null,
                    ':item_desc'     => $itemDesc !== '' ? $itemDesc : null,
                    ':op_no'         => $op['op_no'],
                    ':op_name'       => $op['op_name'],
                    ':op_time'       => $op['op_time'],
                    ':op_time_unit'  => $op['op_time_unit'],
                    ':op_time_hours' => $op['op_time_hours'],
                    ':plant_name'    => $op['plant_name'],
                    ':uid'           => $userId > 0 ? $userId : null,
                    ':id'            => $op['id']
                ]);
                $keptIds[] = $op['id'];
                $savedIds[] = $op['id'];
                $updatedCount++;
            } else {
                $insertStmt->execute([
                    ':comp'          => $companyCode !== '' ? $companyCode : null,
                    ':div'           => $divisionCode !== '' ? $divisionCode : null,
                    ':loc'           => $locationCode !== '' ? $locationCode : null,
                    ':prod'          => $productCode !== '' ? $productCode : null,
                    ':item_no'       => $itemNo,
                    ':item_code'     => $itemCode !== '' ? $itemCode : null,
                    ':item_desc'     => $itemDesc !== '' ? $itemDesc : null,
                    ':op_no'         => $op['op_no'],
                    ':op_name'       => $op['op_name'],
                    ':op_time'       => $op['op_time'],
                    ':op_time_unit'  => $op['op_time_unit'],
                    ':op_time_hours' => $op['op_time_hours'],
                    ':plant_name'    => $op['plant_name'],
                    ':uid'           => $userId > 0 ? $userId : null
                ]);
                $savedIds[] = (int)$insertStmt->fetchColumn();
                $insertedCount++;
            }
        }

        if (!empty($existingGroupIds)) {
            $toDelete = array_diff(array_keys($existingGroupIds), $keptIds);
            if (!empty($toDelete)) {
                $delStmt = $custPdo->prepare("DELETE FROM public.routing WHERE id = :id");
                foreach ($toDelete as $delId) {
                    $delStmt->execute([':id' => $delId]);
                    $deletedCount++;
                }
            }
        }

        $custPdo->commit();

        $primaryId = $savedIds[0] ?? $anchorId;
        logMasterAudit(
            $anchorId ? 'UPDATE_ROUTING' : 'CREATE_ROUTING',
            'routing',
            $primaryId,
            [
                'company_code'   => $companyCode,
                'division_code'  => $divisionCode,
                'location_code'  => $locationCode,
                'product_code'   => $productCode,
                'item_no'        => $itemNo,
                'operations_cnt' => count($normalizedOps),
                'inserted'       => $insertedCount,
                'updated'        => $updatedCount,
                'deleted'        => $deletedCount
            ],
            !empty($oldSnapshot) ? $oldSnapshot : null,
            ['item_no' => $itemNo, 'operations' => $normalizedOps]
        );

        return [
            'id'             => $primaryId,
            'saved_ids'      => $savedIds,
            'inserted_count' => $insertedCount,
            'updated_count'  => $updatedCount,
            'deleted_count'  => $deletedCount,
            'message'        => $anchorId
                ? "Routing for '{$itemNo}' updated successfully ({$updatedCount} updated, {$insertedCount} added, {$deletedCount} removed)."
                : "Routing for '{$itemNo}' saved successfully with {$insertedCount} operation(s)."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Updates a single individual routing operation row cleanly while preserving sibling operations.
 */
function updateSingleRoutingOperation(PDO $custPdo, int $id, array $payload, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    $userId = (int)($ctx['user_id'] ?? 0);
    $stmt = $custPdo->prepare("SELECT * FROM public.routing WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        throw new RuntimeException("Routing operation ID {$id} not found.");
    }

    $companyCode  = trim((string)($existing['company_code'] ?? $ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($existing['division_code'] ?? $ctx['division_code'] ?? ''));
    $locationCode = array_key_exists('location_code', $payload) ? trim((string)$payload['location_code']) : trim((string)($existing['location_code'] ?? ''));
    $productCode  = array_key_exists('product_code', $payload) ? trim((string)$payload['product_code']) : trim((string)($existing['product_code'] ?? ''));
    $itemNo       = array_key_exists('item_no', $payload) ? trim((string)$payload['item_no']) : trim((string)($existing['item_no'] ?? ''));
    $itemCode     = array_key_exists('item_code', $payload) ? trim((string)$payload['item_code']) : trim((string)($existing['item_code'] ?? ''));
    $itemDesc     = array_key_exists('item_desc', $payload) ? trim((string)$payload['item_desc']) : trim((string)($existing['item_desc'] ?? ''));
    $plantName    = array_key_exists('plant_name', $payload) ? trim((string)$payload['plant_name']) : trim((string)($existing['plant_name'] ?? ''));
    $rawOpNo      = trim((string)($payload['op_no'] ?? ''));
    $opName       = trim((string)($payload['op_name'] ?? ''));
    $rawOpTime    = isset($payload['op_time']) ? trim((string)$payload['op_time']) : '';
    $opTimeUnit   = array_key_exists('op_time_unit', $payload)
        ? normalizeRoutingTimeUnit($payload['op_time_unit'], false)
        : normalizeRoutingTimeUnit($existing['op_time_unit'] ?? null, false);

    if ($itemNo === '') {
        throw new InvalidArgumentException("Item No is required.");
    }
    if ($rawOpNo === '' || !preg_match('/^\d+$/', $rawOpNo) || (int)$rawOpNo <= 0) {
        throw new InvalidArgumentException("OP No must be a positive integer.");
    }
    $opNo = (int)$rawOpNo;
    if ($opName === '') {
        throw new InvalidArgumentException("Operation Name is required.");
    }

    $opTime = null;
    if ($rawOpTime !== '') {
        if (!is_numeric($rawOpTime) || (float)$rawOpTime < 0) {
            throw new InvalidArgumentException("OP Time must be a valid non-negative number or left blank.");
        }
        $opTime = round((float)$rawOpTime, 4);
    }

    $opTimeHours = ($opTime !== null && $opTimeUnit !== null)
        ? convertRoutingOpTimeToHours($opTime, $opTimeUnit)
        : null;

    if (hasDuplicateRoutingOp($custPdo, $companyCode, $divisionCode, $locationCode, $productCode, $itemNo, $opNo, [$id])) {
        throw new InvalidArgumentException("Duplicate routing detected: Item '{$itemNo}' already has OP No {$opNo} in this scope.");
    }

    $upd = $custPdo->prepare("
        UPDATE public.routing
        SET company_code  = :comp,
            division_code = :div,
            location_code = :loc,
            product_code  = :prod,
            item_no       = :item_no,
            item_code     = :item_code,
            item_desc     = :item_desc,
            op_no         = :op_no,
            op_name       = :op_name,
            op_time       = :op_time,
            op_time_unit  = :op_time_unit,
            op_time_hours = :op_time_hours,
            plant_name    = :plant_name,
            modified_at   = CURRENT_TIMESTAMP,
            modified_by   = :uid
        WHERE id = :id
    ");
    $upd->execute([
        ':comp'          => $companyCode !== '' ? $companyCode : null,
        ':div'           => $divisionCode !== '' ? $divisionCode : null,
        ':loc'           => $locationCode !== '' ? $locationCode : null,
        ':prod'          => $productCode !== '' ? $productCode : null,
        ':item_no'       => $itemNo,
        ':item_code'     => $itemCode !== '' ? $itemCode : null,
        ':item_desc'     => $itemDesc !== '' ? $itemDesc : null,
        ':op_no'         => $opNo,
        ':op_name'       => $opName,
        ':op_time'       => $opTime,
        ':op_time_unit'  => $opTimeUnit,
        ':op_time_hours' => $opTimeHours,
        ':plant_name'    => $plantName !== '' ? $plantName : null,
        ':uid'           => $userId > 0 ? $userId : null,
        ':id'            => $id
    ]);

    logMasterAudit('UPDATE_ROUTING_OPERATION', 'routing', $id, [
        'item_no' => $itemNo,
        'op_no'   => $opNo,
        'op_name' => $opName
    ], $existing, [
        'id'            => $id,
        'item_no'       => $itemNo,
        'op_no'         => $opNo,
        'op_name'       => $opName,
        'op_time'       => $opTime,
        'op_time_unit'  => $opTimeUnit,
        'op_time_hours' => $opTimeHours,
        'plant_name'    => $plantName
    ]);

    return [
        'id'      => $id,
        'message' => "Operation OP {$opNo} for '{$itemNo}' updated successfully."
    ];
}

/**
 * Safely deletes either a single routing operation (`scope = 'single'`) or all operations
 * belonging to an item's routing (`scope = 'item'`), checking downstream references first.
 */
function deleteRoutingRecord(PDO $custPdo, int $id, string $scope, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    $details = getRoutingDetails($custPdo, $id);
    if (!$details) {
        throw new RuntimeException("Routing record ID {$id} not found.");
    }

    $anchor = $details['anchor'];
    $targetRows = ($scope === 'item') ? $details['operations'] : [$anchor];
    $targetIds = array_map(fn($r) => (int)$r['id'], $targetRows);

    $prodCode = trim((string)($anchor['product_code'] ?? ''));
    if ($prodCode !== '' && ($scope === 'item' || count($details['operations']) <= 1)) {
        if ($custPdo->query("SELECT to_regclass('public.production_transaction')")->fetchColumn()) {
            $chkProd = $custPdo->prepare("SELECT COUNT(*) FROM public.production_transaction WHERE LOWER(COALESCE(product_code, '')) = LOWER(:prod)");
            $chkProd->execute([':prod' => $prodCode]);
            $prodTxCount = (int)$chkProd->fetchColumn();
            if ($prodTxCount > 0) {
                throw new InvalidArgumentException("Cannot delete routing: Product '{$prodCode}' has {$prodTxCount} existing production transaction(s).");
            }
        }
    }

    $custPdo->beginTransaction();
    try {
        $delStmt = $custPdo->prepare("DELETE FROM public.routing WHERE id = :id");
        foreach ($targetIds as $tid) {
            $delStmt->execute([':id' => $tid]);
        }
        $custPdo->commit();

        logMasterAudit(
            'DELETE_ROUTING',
            'routing',
            $id,
            [
                'scope'        => $scope,
                'deleted_ids'  => $targetIds,
                'item_no'      => $anchor['item_no'] ?? $anchor['item_code'] ?? '',
                'product_code' => $prodCode
            ],
            $targetRows,
            null
        );

        return [
            'deleted_count' => count($targetIds),
            'deleted_ids'   => $targetIds,
            'message'       => $scope === 'item'
                ? "Deleted complete routing (" . count($targetIds) . " operation(s)) successfully."
                : "Routing operation deleted successfully."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Parses and validates an uploaded Excel (.xlsx) or CSV file for Routing Master preview,
 * requiring an explicit OPTime Unit ('Seconds', 'Minutes', 'Hours') applied uniformly across the file.
 */
function previewRoutingExcelImport(PDO $custPdo, string $filePath, string $originalFilename, array $ctx, string $opTimeUnit = ''): array {
    ensureRoutingTableExists($custPdo);

    $unit = normalizeRoutingTimeUnit($opTimeUnit, true);

    if (!file_exists($filePath)) {
        throw new InvalidArgumentException("Uploaded file not found.");
    }

    $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        $rawRows = parseMasterXlsxWorkbook($filePath);
    } elseif ($ext === 'csv' || $ext === 'txt') {
        $rawRows = parseMasterCsvFile($filePath);
    } elseif ($ext === 'xls') {
        $handle = fopen($filePath, 'rb');
        $headerBytes = $handle ? fread($handle, 8) : '';
        if ($handle) fclose($handle);
        if (substr($headerBytes, 0, 4) === "\xD0\xCF\x11\xE0") {
            throw new InvalidArgumentException("Legacy binary .xls files are not supported. Please save the workbook as .xlsx or .csv.");
        }
        $rawRows = parseMasterCsvFile($filePath);
    } else {
        throw new InvalidArgumentException("Unsupported file format (.{$ext}). Please upload a .xlsx or .csv file.");
    }

    if (empty($rawRows)) {
        throw new InvalidArgumentException("The uploaded file is empty.");
    }

    $aliases = [
        'location_code' => ['location_code', 'location code', 'location', 'loc_code', 'loc code', 'plant_code', 'plant code'],
        'product_code'  => ['product_code', 'product code', 'product', 'fg_code', 'fg code'],
        'item_no'       => ['itemno', 'item_no', 'item no', 'item number', 'item_number'],
        'item_code'     => ['itemcode', 'item_code', 'item code'],
        'item_desc'     => ['itemdesc', 'item_desc', 'item desc', 'item description', 'description', 'item_description'],
        'op_no'         => ['opno', 'op_no', 'op no', 'operation no', 'operation_no', 'op seq', 'operation_seq', 'seq'],
        'op_name'       => ['opname', 'op_name', 'op name', 'operation name', 'operation_name', 'operation'],
        'op_time'       => ['optime', 'op_time', 'op time', 'operation time', 'operation_time', 'time'],
        'plant_name'    => ['plantname', 'plant_name', 'plant name', 'plant']
    ];

    $headerIdx = -1;
    $colMap = [];
    for ($i = 0; $i < min(5, count($rawRows)); $i++) {
        $matches = [];
        foreach ($rawRows[$i] as $cIdx => $cellVal) {
            $norm = strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-zA-Z0-9_ ]/', ' ', (string)$cellVal))));
            $normUnderscore = str_replace(' ', '_', $norm);
            foreach ($aliases as $target => $list) {
                if (in_array($norm, $list, true) || in_array($normUnderscore, $list, true)) {
                    if (!isset($matches[$target])) {
                        $matches[$target] = $cIdx;
                    }
                    break;
                }
            }
        }
        if (isset($matches['item_no']) || isset($matches['op_no']) || isset($matches['op_name']) || isset($matches['op_time'])) {
            $headerIdx = $i;
            $colMap = $matches;
            break;
        }
    }

    if ($headerIdx === -1) {
        throw new InvalidArgumentException("Invalid column headers. Required columns: ItemNo, OPNo, OPName, OPTime (plus optional Location Code, Product Code, ItemCode, ItemDesc, Plant Name).");
    }

    $missingCols = [];
    foreach (['item_no' => 'ItemNo', 'op_no' => 'OPNo', 'op_name' => 'OPName', 'op_time' => 'OPTime'] as $reqKey => $label) {
        if (!isset($colMap[$reqKey])) {
            $missingCols[] = $label;
        }
    }
    if (!empty($missingCols)) {
        throw new InvalidArgumentException("Missing required column(s): " . implode(', ', $missingCols));
    }

    $companyCode  = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    $dataRows = array_slice($rawRows, $headerIdx + 1);
    $previewRows = [];
    $seenFileKeys = [];
    $validCount = 0;
    $errorCount = 0;
    $validOriginalSum = 0.0;
    $validHoursSum = 0.0;

    foreach ($dataRows as $offset => $r) {
        $excelRowNum = $headerIdx + 2 + $offset;
        $locCode  = isset($colMap['location_code']) ? trim((string)($r[$colMap['location_code']] ?? '')) : '';
        $prodCode = isset($colMap['product_code']) ? trim((string)($r[$colMap['product_code']] ?? '')) : '';
        $itemNo   = trim((string)($r[$colMap['item_no']] ?? ''));
        $itemCode = isset($colMap['item_code']) ? trim((string)($r[$colMap['item_code']] ?? '')) : '';
        $itemDesc = isset($colMap['item_desc']) ? trim((string)($r[$colMap['item_desc']] ?? '')) : '';
        $rawOpNo  = trim((string)($r[$colMap['op_no']] ?? ''));
        $opName   = trim((string)($r[$colMap['op_name']] ?? ''));
        $rawTime  = isset($colMap['op_time']) ? trim((string)($r[$colMap['op_time']] ?? '')) : '';
        $plant    = isset($colMap['plant_name']) ? trim((string)($r[$colMap['plant_name']] ?? '')) : '';

        if ($itemNo === '' && $itemCode === '' && $rawOpNo === '' && $opName === '' && $rawTime === '') {
            continue;
        }

        $rowErrors = [];
        if ($itemNo === '') {
            $rowErrors[] = 'ItemNo is required';
        }
        $opNo = null;
        if ($rawOpNo === '' || !preg_match('/^\d+$/', $rawOpNo) || (int)$rawOpNo <= 0) {
            $rowErrors[] = 'OPNo must be a positive integer';
        } else {
            $opNo = (int)$rawOpNo;
        }
        if ($opName === '') {
            $rowErrors[] = 'OPName is required';
        }

        $opTime = null;
        $opTimeHours = null;
        if ($rawTime === '') {
            $rowErrors[] = 'OPTime is required and must be a valid non-negative number';
        } elseif (!is_numeric($rawTime)) {
            $rowErrors[] = "OPTime '{$rawTime}' must be a valid numeric value";
        } elseif ((float)$rawTime < 0) {
            $rowErrors[] = "OPTime cannot be negative ('{$rawTime}')";
        } else {
            $opTime = round((float)$rawTime, 4);
            $opTimeHours = convertRoutingOpTimeToHours($opTime, $unit);
        }

        if ($itemNo !== '' && $opNo !== null) {
            $dupKey = strtolower(implode('|', [$companyCode, $divisionCode, $locCode, $prodCode, $itemNo, (string)$opNo]));
            if (isset($seenFileKeys[$dupKey])) {
                $rowErrors[] = "Duplicate OPNo {$opNo} for ItemNo '{$itemNo}' in file (already at row {$seenFileKeys[$dupKey]})";
            } else {
                $seenFileKeys[$dupKey] = $excelRowNum;
                if (hasDuplicateRoutingOp($custPdo, $companyCode, $divisionCode, $locCode, $prodCode, $itemNo, $opNo)) {
                    $rowErrors[] = "OPNo {$opNo} for ItemNo '{$itemNo}' already exists in database";
                }
            }
        }

        $isValid = empty($rowErrors);
        if ($isValid) {
            $validCount++;
            if ($opTime !== null && $opTimeHours !== null) {
                $validOriginalSum += $opTime;
                $validHoursSum += $opTimeHours;
            }
        } else {
            $errorCount++;
        }

        $previewRows[] = [
            'row_number'    => $excelRowNum,
            'location_code' => $locCode,
            'product_code'  => $prodCode,
            'item_no'       => $itemNo,
            'item_code'     => $itemCode,
            'item_desc'     => $itemDesc,
            'op_no'         => $opNo ?? $rawOpNo,
            'op_name'       => $opName,
            'op_time'       => $opTime !== null ? $opTime : $rawTime,
            'op_time_unit'  => $unit,
            'op_time_hours' => $opTimeHours,
            'plant_name'    => $plant,
            'valid'         => $isValid,
            'errors'        => $rowErrors
        ];
    }

    return [
        'filename'                  => $originalFilename,
        'op_time_unit'              => $unit,
        'total_rows'                => count($previewRows),
        'valid_rows'                => $validCount,
        'error_rows'                => $errorCount,
        'total_op_time'             => round($validOriginalSum, 4),
        'total_op_time_hours'       => round($validHoursSum, 6),
        'exact_total_op_time_hours' => $validHoursSum,
        'rows'                      => $previewRows
    ];
}

/**
 * Commits user-confirmed routing rows from Excel import preview inside a database transaction.
 */
function commitRoutingExcelImport(PDO $custPdo, array $rows, array $ctx, string $opTimeUnit = ''): array {
    ensureRoutingTableExists($custPdo);

    $batchUnit = normalizeRoutingTimeUnit($opTimeUnit, true);

    $userId = (int)($ctx['user_id'] ?? 0);
    $customerId = (int)($ctx['customer_id'] ?? 0);
    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    if ($companyCode === '') {
        throw new InvalidArgumentException("Active Company context is required for import.");
    }
    assertAccessibleCompanyCode($companyCode, $userId, $customerId);

    if (empty($rows)) {
        throw new InvalidArgumentException("No routing rows supplied for import.");
    }

    $seenFileKeys = [];
    $validated = [];
    foreach ($rows as $idx => $r) {
        $rowNum = (int)($r['row_number'] ?? ($idx + 1));
        $locCode  = trim((string)($r['location_code'] ?? ''));
        $prodCode = trim((string)($r['product_code'] ?? ''));
        $itemNo   = trim((string)($r['item_no'] ?? ''));
        $itemCode = trim((string)($r['item_code'] ?? ''));
        $itemDesc = trim((string)($r['item_desc'] ?? ''));
        $rawOpNo  = trim((string)($r['op_no'] ?? ''));
        $opName   = trim((string)($r['op_name'] ?? ''));
        $rawTime  = isset($r['op_time']) ? trim((string)$r['op_time']) : '';
        $plant    = trim((string)($r['plant_name'] ?? ''));

        if ($itemNo === '' || $rawOpNo === '' || !preg_match('/^\d+$/', $rawOpNo) || (int)$rawOpNo <= 0 || $opName === '') {
            throw new InvalidArgumentException("Row #{$rowNum} has missing or invalid ItemNo / OPNo / OPName.");
        }
        $opNo = (int)$rawOpNo;

        if ($rawTime === '' || !is_numeric($rawTime) || (float)$rawTime < 0) {
            throw new InvalidArgumentException("Row #{$rowNum} has missing or invalid OPTime '{$rawTime}'.");
        }
        $opTime = round((float)$rawTime, 4);
        $opTimeHours = convertRoutingOpTimeToHours($opTime, $batchUnit);

        $dupKey = strtolower(implode('|', [$companyCode, $divisionCode, $locCode, $prodCode, $itemNo, (string)$opNo]));
        if (isset($seenFileKeys[$dupKey])) {
            throw new InvalidArgumentException("Duplicate OPNo {$opNo} for ItemNo '{$itemNo}' in import batch (rows #{$seenFileKeys[$dupKey]} and #{$rowNum}).");
        }
        $seenFileKeys[$dupKey] = $rowNum;

        if (hasDuplicateRoutingOp($custPdo, $companyCode, $divisionCode, $locCode, $prodCode, $itemNo, $opNo)) {
            throw new InvalidArgumentException("Row #{$rowNum}: OPNo {$opNo} for ItemNo '{$itemNo}' already exists in the database.");
        }

        $validated[] = [
            'location_code' => $locCode !== '' ? $locCode : null,
            'product_code'  => $prodCode !== '' ? $prodCode : null,
            'item_no'       => $itemNo,
            'item_code'     => $itemCode !== '' ? $itemCode : null,
            'item_desc'     => $itemDesc !== '' ? $itemDesc : null,
            'op_no'         => $opNo,
            'op_name'       => $opName,
            'op_time'       => $opTime,
            'op_time_unit'  => $batchUnit,
            'op_time_hours' => $opTimeHours,
            'plant_name'    => $plant !== '' ? $plant : null
        ];
    }

    $custPdo->beginTransaction();
    try {
        $insertStmt = $custPdo->prepare("
            INSERT INTO public.routing (
                company_code, division_code, location_code, product_code,
                item_no, item_code, item_desc,
                op_no, op_name, op_time, op_time_unit, op_time_hours, plant_name,
                created_at, created_by, modified_at, modified_by
            ) VALUES (
                :comp, :div, :loc, :prod,
                :item_no, :item_code, :item_desc,
                :op_no, :op_name, :op_time, :op_time_unit, :op_time_hours, :plant_name,
                CURRENT_TIMESTAMP, :uid, CURRENT_TIMESTAMP, :uid
            ) RETURNING id
        ");

        $insertedIds = [];
        foreach ($validated as $v) {
            $insertStmt->execute([
                ':comp'          => $companyCode,
                ':div'           => $divisionCode !== '' ? $divisionCode : null,
                ':loc'           => $v['location_code'],
                ':prod'          => $v['product_code'],
                ':item_no'       => $v['item_no'],
                ':item_code'     => $v['item_code'],
                ':item_desc'     => $v['item_desc'],
                ':op_no'         => $v['op_no'],
                ':op_name'       => $v['op_name'],
                ':op_time'       => $v['op_time'],
                ':op_time_unit'  => $v['op_time_unit'],
                ':op_time_hours' => $v['op_time_hours'],
                ':plant_name'    => $v['plant_name'],
                ':uid'           => $userId > 0 ? $userId : null
            ]);
            $insertedIds[] = (int)$insertStmt->fetchColumn();
        }

        $custPdo->commit();

        logMasterAudit('IMPORT_ROUTING_EXCEL', 'routing', $insertedIds[0] ?? null, [
            'company_code'   => $companyCode,
            'division_code'  => $divisionCode,
            'op_time_unit'   => $batchUnit,
            'imported_count' => count($insertedIds)
        ]);

        return [
            'imported_count' => count($insertedIds),
            'op_time_unit'   => $batchUnit,
            'message'        => "Successfully imported " . count($insertedIds) . " routing operation(s) in {$batchUnit}."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Calculates per-piece normalized routing hours (ready for Sales labour-hour consumption)
 * by summing normalized OPTime hours across ordered operations for an item within tenant/company/plant scope.
 */
function calculateItemRoutingHours(PDO $custPdo, array $criteria, array $ctx): array {
    ensureRoutingTableExists($custPdo);

    $companyCode  = trim((string)($criteria['company_code'] ?? $ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($criteria['division_code'] ?? $ctx['division_code'] ?? ''));
    $locationCode = trim((string)($criteria['location_code'] ?? ''));
    $plantName    = trim((string)($criteria['plant_name'] ?? ''));
    $productCode  = trim((string)($criteria['product_code'] ?? ''));
    $itemNo       = trim((string)($criteria['item_no'] ?? ''));
    $itemCode     = trim((string)($criteria['item_code'] ?? ''));

    if ($itemNo === '' && $itemCode === '' && $productCode === '') {
        throw new InvalidArgumentException("At least one of Item No, Item Code, or Product Code is required to calculate routing hours.");
    }

    $where = [];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "(company_code IS NULL OR company_code = '' OR LOWER(company_code) = LOWER(:comp))";
        $params[':comp'] = $companyCode;
    }
    if ($divisionCode !== '') {
        $where[] = "(division_code IS NULL OR division_code = '' OR LOWER(division_code) = LOWER(:div))";
        $params[':div'] = $divisionCode;
    }
    if ($locationCode !== '') {
        $where[] = "LOWER(COALESCE(location_code, '')) = LOWER(:loc)";
        $params[':loc'] = $locationCode;
    }
    if ($plantName !== '') {
        $where[] = "LOWER(COALESCE(plant_name, '')) = LOWER(:plant)";
        $params[':plant'] = $plantName;
    }
    if ($productCode !== '') {
        $where[] = "LOWER(COALESCE(product_code, '')) = LOWER(:prod)";
        $params[':prod'] = $productCode;
    }
    if ($itemNo !== '') {
        $where[] = "LOWER(COALESCE(item_no, '')) = LOWER(:item_no)";
        $params[':item_no'] = $itemNo;
    }
    if ($itemCode !== '') {
        $where[] = "LOWER(COALESCE(item_code, '')) = LOWER(:item_code)";
        $params[':item_code'] = $itemCode;
    }

    $stmt = $custPdo->prepare("
        SELECT
            id, company_code, division_code, location_code, product_code,
            item_no, item_code, item_desc, op_no, op_name,
            op_time, op_time_unit, op_time_hours, plant_name
        FROM public.routing
        WHERE " . implode(' AND ', $where) . "
        ORDER BY COALESCE(op_no, 0) ASC, id ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalHoursExact = 0.0;
    $unconvertedCount = 0;
    $seenOps = [];
    $opsOut = [];
    $unitsSeen = [];

    foreach ($rows as $row) {
        $opNo = $row['op_no'] !== null ? (int)$row['op_no'] : null;
        $dedupKey = strtolower(implode('|', [
            (string)($row['item_no'] ?? ''),
            (string)($row['item_code'] ?? ''),
            (string)($row['product_code'] ?? ''),
            (string)($row['plant_name'] ?? ''),
            (string)($opNo ?? $row['id'])
        ]));
        if (isset($seenOps[$dedupKey])) {
            continue;
        }
        $seenOps[$dedupKey] = true;

        $opHours = null;
        $unit = normalizeRoutingTimeUnit($row['op_time_unit'] ?? null, false);
        if ($row['op_time_hours'] !== null && $row['op_time_hours'] !== '') {
            $opHours = (float)$row['op_time_hours'];
        } elseif ($row['op_time'] !== null && $row['op_time'] !== '' && $unit !== null) {
            $opHours = convertRoutingOpTimeToHours((float)$row['op_time'], $unit);
        } elseif ($row['op_time'] !== null && $row['op_time'] !== '') {
            $unconvertedCount++;
        }

        if ($unit !== null) {
            $unitsSeen[$unit] = true;
        }
        if ($opHours !== null) {
            $totalHoursExact += $opHours;
        }

        $opsOut[] = [
            'id'                => (int)$row['id'],
            'op_no'             => $opNo,
            'op_name'           => $row['op_name'],
            'op_time'           => $row['op_time'] !== null ? (float)$row['op_time'] : null,
            'op_time_unit'      => $unit,
            'op_time_hours'     => $opHours,
            'display_op_hours'  => $opHours !== null ? round($opHours, 6) : null,
            'plant_name'        => $row['plant_name']
        ];
    }

    return [
        'item_no'                  => $itemNo !== '' ? $itemNo : ($rows[0]['item_no'] ?? ''),
        'item_code'                => $itemCode !== '' ? $itemCode : ($rows[0]['item_code'] ?? ''),
        'product_code'             => $productCode !== '' ? $productCode : ($rows[0]['product_code'] ?? ''),
        'operation_count'          => count($opsOut),
        'units_used'               => array_keys($unitsSeen),
        'unconverted_operations'   => $unconvertedCount,
        'exact_hours_per_piece'    => $totalHoursExact,
        'routing_hours_per_piece'  => round($totalHoursExact, 6),
        'operations'               => $opsOut
    ];
}

/**
 * Calculates total routing hours for a given production/sales quantity.
 * Modular design accepts an optional operator/manpower factor (defaults to 1.0 basis without
 * permanently assuming 1 operator or treating machine time as labour time).
 */
function calculateRoutingHoursForSalesQuantity(
    PDO $custPdo,
    array $criteria,
    float $quantity,
    array $ctx,
    ?float $operatorFactor = null
): array {
    if ($quantity < 0) {
        throw new InvalidArgumentException("Quantity must be greater than or equal to zero.");
    }
    if ($operatorFactor !== null && $operatorFactor < 0) {
        throw new InvalidArgumentException("Operator factor must be greater than or equal to zero.");
    }

    $base = calculateItemRoutingHours($custPdo, $criteria, $ctx);
    $factor = $operatorFactor ?? 1.0;
    $totalExact = $base['exact_hours_per_piece'] * $quantity * $factor;

    return array_merge($base, [
        'quantity'                   => $quantity,
        'operator_factor'            => $operatorFactor,
        'effective_factor'           => $factor,
        'exact_total_routing_hours'  => $totalExact,
        'total_routing_hours'        => round($totalExact, 6),
        'calculation_basis_note'     => $operatorFactor === null
            ? 'Sum of normalized OPTime hours per piece multiplied by quantity (1.0x sequence basis; pass operator_factor when manpower ratios are confirmed).'
            : "Sum of normalized OPTime hours per piece × quantity × operator_factor ({$factor})."
    ]);
}

/**
 * Generates a native OpenXML .xlsx binary file in a temporary path from tabular rows using ZipArchive.
 */
function buildRoutingXlsxFile(array $headers, array $dataRows, string $sheetTitle = 'Routing Master'): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException("PHP ZipArchive extension is required to generate .xlsx files.");
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'c360_rt_') . '.xlsx';
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Failed to create temporary XLSX archive.");
    }

    $xmlEsc = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $colLetter = function (int $idx): string {
        $letter = '';
        $idx++;
        while ($idx > 0) {
            $mod = ($idx - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $idx = (int)(($idx - $mod) / 26);
        }
        return $letter;
    };

    $rowsXml = '';
    $allRows = array_merge([$headers], $dataRows);
    foreach ($allRows as $rIdx => $row) {
        $rowNum = $rIdx + 1;
        $rowsXml .= "<row r=\"{$rowNum}\">";
        foreach (array_values($row) as $cIdx => $val) {
            $ref = $colLetter($cIdx) . $rowNum;
            $styleAttr = ($rIdx === 0) ? ' s="1"' : '';
            if ($rIdx > 0 && $val !== null && $val !== '' && (is_int($val) || is_float($val))) {
                $rowsXml .= "<c r=\"{$ref}\"{$styleAttr}><v>{$val}</v></c>";
            } else {
                $escaped = $xmlEsc($val ?? '');
                $rowsXml .= "<c r=\"{$ref}\" t=\"inlineStr\"{$styleAttr}><is><t xml:space=\"preserve\">{$escaped}</t></is></c>";
            }
        }
        $rowsXml .= "</row>";
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="' . $xmlEsc(substr($sheetTitle, 0, 31)) . '" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>');

    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF032A52"/></patternFill></fill>
  </fills>
  <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="2">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
  </cellXfs>
</styleSheet>');

    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>' . $rowsXml . '</sheetData>
</worksheet>');

    $zip->close();
    return $tmpFile;
}
