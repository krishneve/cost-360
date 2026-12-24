<?php
/**
 * Cost360 - Flat BOM Master Service Layer
 *
 * Manages flat bill of materials stored in the tenant-isolated Customer Database (`public.flat_bom`),
 * integrating directly with distinct item records from `public.routing` (Routing Master)
 * and existing tenant master data (plants, party_master, vendor_master, items).
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/masters.php';
require_once __DIR__ . '/routing_master.php';

/**
 * Ensures `public.flat_bom` exists in the active Customer Database without modifying existing data.
 */
function ensureFlatBomTableExists(PDO $custPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($custPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $ddl = "
        CREATE TABLE IF NOT EXISTS public.flat_bom (
            id                        BIGSERIAL PRIMARY KEY,
            company_code              VARCHAR(100),
            division_code             VARCHAR(100),
            location_code             VARCHAR(100),
            product_code              VARCHAR(100),
            plant                     VARCHAR(255),
            item_no                   VARCHAR(100) NOT NULL,
            item_code                 VARCHAR(100),
            item_desc                 TEXT,
            product_type              VARCHAR(100),
            party_name                VARCHAR(255),
            material_type             VARCHAR(100),
            job_work                  VARCHAR(100),
            automotive_non_automotive VARCHAR(100),
            rm_rate_per_kg            NUMERIC(14,4),
            gross_weight              NUMERIC(14,4),
            net_weight                NUMERIC(14,4),
            scrap_weight              NUMERIC(14,4),
            created_at                TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            created_by                BIGINT,
            modified_at               TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            modified_by               BIGINT
        );

        CREATE INDEX IF NOT EXISTS idx_flat_bom_company_code ON public.flat_bom (company_code);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_plant ON public.flat_bom (plant);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_product_type ON public.flat_bom (product_type);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_item_no ON public.flat_bom (item_no);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_item_code ON public.flat_bom (item_code);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_party_name ON public.flat_bom (party_name);
        CREATE INDEX IF NOT EXISTS idx_flat_bom_org_item ON public.flat_bom (company_code, division_code, plant, item_no);
    ";

    $custPdo->exec($ddl);
    $initialized[$pdoHash] = true;
}

/**
 * Checks if a column exists on a public table in the given PDO database.
 */
function flatBomTableHasColumn(PDO $pdo, string $tableName, string $colName): bool {
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = :tbl AND column_name = :col
        LIMIT 1
    ");
    $stmt->execute([':tbl' => $tableName, ':col' => $colName]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Loads dropdown & autocomplete options for Flat BOM Master from Routing Master and existing masters.
 */
function getFlatBomOptions(PDO $custPdo, array $ctx): array {
    ensureRoutingTableExists($custPdo);
    ensureFlatBomTableExists($custPdo);

    $userId = (int)($ctx['user_id'] ?? 0);
    $companyId = (int)($ctx['company_id'] ?? 0);
    $divisionId = !empty($ctx['division_id']) ? (int)$ctx['division_id'] : null;
    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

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

    // 1. Plants from Central DB + distinct plant_name from Routing Master + distinct plant from Flat BOM
    $plantMap = [];
    $addPlant = function (string $name, string $code = '') use (&$plantMap) {
        $n = trim($name);
        if ($n === '') return;
        $k = strtoupper($n);
        if (!isset($plantMap[$k])) {
            $plantMap[$k] = ['plant_name' => $n, 'plant_code' => trim($code)];
        } elseif ($plantMap[$k]['plant_code'] === '' && trim($code) !== '') {
            $plantMap[$k]['plant_code'] = trim($code);
        }
    };

    if ($companyId > 0) {
        if ($divisionId) {
            foreach (getUserAccessiblePlants($userId, $companyId, $divisionId) as $pl) {
                $addPlant((string)($pl['plant_name'] ?? ''), (string)($pl['plant_code'] ?? ''));
            }
        } else {
            foreach (getUserAccessibleDivisions($userId, $companyId) as $div) {
                foreach (getUserAccessiblePlants($userId, $companyId, (int)$div['division_id']) as $pl) {
                    $addPlant((string)($pl['plant_name'] ?? ''), (string)($pl['plant_code'] ?? ''));
                }
            }
        }
    }

    // 2. DISTINCT Routing Master items keyed by (Item No + Item Code), preferring populated product_code
    $rtCond = $orgWhereParts;
    $rtCond[] = "item_no IS NOT NULL AND TRIM(item_no) <> ''";
    $rtWhereSql = 'WHERE ' . implode(' AND ', $rtCond);

    $rtStmt = $custPdo->prepare("
        SELECT
            item_no,
            item_code,
            item_desc,
            plant_name,
            product_code,
            location_code
        FROM (
            SELECT DISTINCT ON (LOWER(TRIM(item_no)), LOWER(TRIM(COALESCE(item_code, ''))))
                TRIM(item_no) AS item_no,
                COALESCE(TRIM(item_code), '') AS item_code,
                COALESCE(TRIM(item_desc), '') AS item_desc,
                COALESCE(TRIM(plant_name), '') AS plant_name,
                COALESCE(TRIM(product_code), '') AS product_code,
                COALESCE(TRIM(location_code), '') AS location_code
            FROM public.routing
            {$rtWhereSql}
            ORDER BY
                LOWER(TRIM(item_no)),
                LOWER(TRIM(COALESCE(item_code, ''))),
                CASE WHEN TRIM(COALESCE(product_code, '')) <> '' THEN 0 ELSE 1 END ASC,
                CASE WHEN TRIM(COALESCE(plant_name, '')) <> '' THEN 0 ELSE 1 END ASC,
                COALESCE(op_no, 0) ASC,
                id ASC
        ) distinct_items
        ORDER BY
            LOWER(item_no) ASC,
            CASE WHEN product_code <> '' THEN 0 ELSE 1 END ASC,
            LOWER(item_code) ASC
    ");
    $rtStmt->execute($orgParams);
    $routingItems = $rtStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($routingItems as $ri) {
        if ($ri['plant_name'] !== '') {
            $addPlant($ri['plant_name'], $ri['location_code']);
        }
    }

    // Also include plants already saved in public.flat_bom
    $fbPlantStmt = $custPdo->prepare("SELECT DISTINCT plant FROM public.flat_bom {$orgWhereSql}");
    $fbPlantStmt->execute($orgParams);
    foreach ($fbPlantStmt->fetchAll(PDO::FETCH_COLUMN) as $pName) {
        $addPlant((string)$pName);
    }

    ksort($plantMap);

    // 3. Party Name suggestions (party_master, vendor_master, material_transaction, flat_bom)
    $partyMap = [];
    $addParty = function (?string $name) use (&$partyMap) {
        $n = trim((string)$name);
        if ($n === '') return;
        $k = strtoupper($n);
        if (!isset($partyMap[$k])) $partyMap[$k] = $n;
    };

    if ($custPdo->query("SELECT to_regclass('public.party_master')")->fetchColumn()) {
        try {
            $st = $custPdo->prepare("SELECT DISTINCT party_name FROM public.party_master {$orgWhereSql} LIMIT 500");
            $st->execute($orgParams);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pn) $addParty($pn);
        } catch (Throwable $e) {}
    }
    if ($custPdo->query("SELECT to_regclass('public.vendor_master')")->fetchColumn()) {
        try {
            $vCol = flatBomTableHasColumn($custPdo, 'vendor_master', 'vendor_name') ? 'vendor_name'
                : (flatBomTableHasColumn($custPdo, 'vendor_master', 'name') ? 'name' : null);
            if ($vCol) {
                foreach ($custPdo->query("SELECT DISTINCT {$vCol} FROM public.vendor_master WHERE {$vCol} IS NOT NULL LIMIT 500") as $row) {
                    $addParty($row[0]);
                }
            }
        } catch (Throwable $e) {}
    }
    if ($custPdo->query("SELECT to_regclass('public.material_transaction')")->fetchColumn()) {
        try {
            $st = $custPdo->prepare("SELECT DISTINCT party_name FROM public.material_transaction {$orgWhereSql} LIMIT 500");
            $st->execute($orgParams);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pn) $addParty($pn);
        } catch (Throwable $e) {}
    }

    // 4. Product Type, Material Type, Job Work, Automotive/Non-Automotive, Item Codes from existing masters + flat_bom
    $productTypeMap = [];
    $materialTypeMap = [];
    $jobWorkMap = [];
    $segmentMap = [];
    $itemCodeMap = [];

    $addToMap = function (array &$map, ?string $val) {
        $v = trim((string)$val);
        if ($v === '') return;
        $k = strtoupper($v);
        if (!isset($map[$k])) $map[$k] = $v;
    };

    if ($custPdo->query("SELECT to_regclass('public.items')")->fetchColumn()) {
        try {
            $st = $custPdo->prepare("SELECT DISTINCT item_type, category, item_group_name, grade FROM public.items {$orgWhereSql} LIMIT 500");
            $st->execute($orgParams);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $addToMap($productTypeMap, $r['item_type'] ?? '');
                $addToMap($materialTypeMap, $r['category'] ?? '');
                $addToMap($materialTypeMap, $r['item_group_name'] ?? '');
                $addToMap($materialTypeMap, $r['grade'] ?? '');
            }
        } catch (Throwable $e) {}
    }

    $fbOptStmt = $custPdo->prepare("
        SELECT DISTINCT product_type, party_name, material_type, job_work, automotive_non_automotive, item_code
        FROM public.flat_bom
        {$orgWhereSql}
        LIMIT 1000
    ");
    $fbOptStmt->execute($orgParams);
    foreach ($fbOptStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $addToMap($productTypeMap, $r['product_type'] ?? '');
        $addParty($r['party_name'] ?? '');
        $addToMap($materialTypeMap, $r['material_type'] ?? '');
        $addToMap($jobWorkMap, $r['job_work'] ?? '');
        $addToMap($segmentMap, $r['automotive_non_automotive'] ?? '');
        $addToMap($itemCodeMap, $r['item_code'] ?? '');
    }

    foreach ($routingItems as $ri) {
        $addToMap($itemCodeMap, $ri['item_code'] ?? '');
    }

    ksort($partyMap);
    ksort($productTypeMap);
    ksort($materialTypeMap);
    ksort($jobWorkMap);
    ksort($segmentMap);
    ksort($itemCodeMap);

    return [
        'plants'              => array_values($plantMap),
        'routing_items'       => $routingItems,
        'product_types'       => array_values($productTypeMap),
        'parties'             => array_values($partyMap),
        'material_types'      => array_values($materialTypeMap),
        'job_works'           => array_values($jobWorkMap),
        'automotive_segments' => array_values($segmentMap),
        'item_codes'          => array_values($itemCodeMap)
    ];
}

/**
 * Fetches distinct routing item candidates for an Item No, collapsing duplicate operation rows
 * on (item_no, item_code, product_code, plant_name) while preferring exact plant and populated product_code.
 */
function findRoutingItemCandidatesForFlatBom(PDO $custPdo, string $itemNo, array $ctx, string $plant = '', string $productCode = ''): array {
    ensureRoutingTableExists($custPdo);

    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    $where = ["LOWER(TRIM(COALESCE(item_no, ''))) = LOWER(:item_no)"];
    $params = [':item_no' => trim($itemNo)];

    if ($companyCode !== '') {
        $where[] = "(company_code IS NULL OR company_code = '' OR LOWER(company_code) = LOWER(:comp))";
        $params[':comp'] = $companyCode;
    }
    if ($divisionCode !== '') {
        $where[] = "(division_code IS NULL OR division_code = '' OR LOWER(division_code) = LOWER(:div))";
        $params[':div'] = $divisionCode;
    }

    $rankParts = [];
    if (trim($plant) !== '') {
        $rankParts[] = "CASE WHEN LOWER(plant_name) = LOWER(:plant_pref) THEN 0 WHEN plant_name = '' THEN 1 ELSE 2 END ASC";
        $params[':plant_pref'] = trim($plant);
    }
    if (trim($productCode) !== '') {
        $rankParts[] = "CASE WHEN LOWER(product_code) = LOWER(:prod_pref) THEN 0 WHEN product_code <> '' THEN 1 ELSE 2 END ASC";
        $params[':prod_pref'] = trim($productCode);
    } else {
        $rankParts[] = "CASE WHEN product_code <> '' THEN 0 ELSE 1 END ASC";
    }
    $rankParts[] = "first_op_no ASC";
    $rankParts[] = "first_id ASC";

    $stmt = $custPdo->prepare("
        SELECT
            item_no,
            item_code,
            item_desc,
            plant_name,
            product_code,
            location_code
        FROM (
            SELECT
                TRIM(item_no) AS item_no,
                COALESCE(TRIM(item_code), '') AS item_code,
                COALESCE(TRIM(item_desc), '') AS item_desc,
                COALESCE(TRIM(plant_name), '') AS plant_name,
                COALESCE(TRIM(product_code), '') AS product_code,
                COALESCE(TRIM(location_code), '') AS location_code,
                MIN(COALESCE(op_no, 0)) AS first_op_no,
                MIN(id) AS first_id
            FROM public.routing
            WHERE " . implode(' AND ', $where) . "
            GROUP BY
                TRIM(item_no),
                COALESCE(TRIM(item_code), ''),
                COALESCE(TRIM(item_desc), ''),
                COALESCE(TRIM(plant_name), ''),
                COALESCE(TRIM(product_code), ''),
                COALESCE(TRIM(location_code), '')
        ) grouped
        ORDER BY " . implode(', ', $rankParts) . "
    ");
    $stmt->execute($params);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return $candidates;
}

/**
 * Resolves a distinct item record from Routing Master (`public.routing`) for Flat BOM linkage.
 * Matches Item No + Item Code (when supplied) and prefers populated Product Code and matching Plant.
 */
function findRoutingItemForFlatBom(PDO $custPdo, string $itemNo, array $ctx, string $plant = '', string $itemCode = '', string $productCode = ''): ?array {
    $candidates = findRoutingItemCandidatesForFlatBom($custPdo, $itemNo, $ctx, $plant, $productCode);
    if (empty($candidates)) {
        return null;
    }

    $targetCode = trim($itemCode);
    if ($targetCode !== '') {
        foreach ($candidates as $cand) {
            if ($cand['item_code'] !== '' && strcasecmp($cand['item_code'], $targetCode) === 0) {
                return $cand;
            }
        }
        return null;
    }

    return $candidates[0];
}

/**
 * Validates RM Rate per KG and Weight fields without altering user-entered values.
 */
function validateFlatBomWeightsAndRates(array $data): array {
    $parseOptNumeric = function ($raw, string $label): ?float {
        if ($raw === null) return null;
        $str = trim((string)$raw);
        if ($str === '') return null;
        if (!is_numeric($str)) {
            throw new InvalidArgumentException("{$label} must be a valid numeric value.");
        }
        $num = round((float)$str, 4);
        if ($num < 0) {
            throw new InvalidArgumentException("{$label} must be greater than or equal to zero.");
        }
        return $num;
    };

    $rmRate      = $parseOptNumeric($data['rm_rate_per_kg'] ?? null, 'RM Rate per KG');
    $grossWeight = $parseOptNumeric($data['gross_weight'] ?? null, 'Gross Weight');
    $netWeight   = $parseOptNumeric($data['net_weight'] ?? null, 'Net Weight');
    $scrapWeight = $parseOptNumeric($data['scrap_weight'] ?? null, 'Scrap Weight');

    if ($netWeight !== null || $scrapWeight !== null) {
        $sumNetScrap = ($netWeight ?? 0.0) + ($scrapWeight ?? 0.0);
        if ($grossWeight === null) {
            if ($sumNetScrap > 0) {
                throw new InvalidArgumentException("Gross Weight is required when Net Weight or Scrap Weight is greater than zero.");
            }
        } elseif ($sumNetScrap > ($grossWeight + 0.0001)) {
            throw new InvalidArgumentException("Net Weight + Scrap Weight (" . number_format($sumNetScrap, 4, '.', '') . ") cannot exceed Gross Weight (" . number_format($grossWeight, 4, '.', '') . ").");
        }
    }

    return [
        'rm_rate_per_kg' => $rmRate,
        'gross_weight'   => $grossWeight,
        'net_weight'     => $netWeight,
        'scrap_weight'   => $scrapWeight
    ];
}

/**
 * Builds WHERE clause for Flat BOM queries (list, summary, export).
 */
function buildFlatBomWhereClause(array $filters, array $ctx): array {
    $companyCode  = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));
    $plant        = trim((string)($filters['plant'] ?? ''));
    $productType  = trim((string)($filters['product_type'] ?? ''));
    $itemNo       = trim((string)($filters['item_no'] ?? ''));
    $itemCode     = trim((string)($filters['item_code'] ?? ''));
    $search       = trim((string)($filters['search'] ?? ''));

    $where = [];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "(company_code IS NULL OR company_code = '' OR LOWER(company_code) = LOWER(:ctx_comp))";
        $params[':ctx_comp'] = $companyCode;
    }
    if ($divisionCode !== '') {
        $where[] = "(division_code IS NULL OR division_code = '' OR LOWER(division_code) = LOWER(:ctx_div))";
        $params[':ctx_div'] = $divisionCode;
    }
    if ($plant !== '') {
        $where[] = "LOWER(COALESCE(plant, '')) = LOWER(:plant)";
        $params[':plant'] = $plant;
    }
    if ($productType !== '') {
        $where[] = "COALESCE(product_type, '') ILIKE :product_type";
        $params[':product_type'] = '%' . $productType . '%';
    }
    if ($itemNo !== '') {
        $where[] = "COALESCE(item_no, '') ILIKE :item_no";
        $params[':item_no'] = '%' . $itemNo . '%';
    }
    if ($itemCode !== '') {
        $where[] = "COALESCE(item_code, '') ILIKE :item_code";
        $params[':item_code'] = '%' . $itemCode . '%';
    }
    if ($search !== '') {
        $where[] = "(
            COALESCE(plant, '') ILIKE :search OR
            COALESCE(item_no, '') ILIKE :search OR
            COALESCE(item_code, '') ILIKE :search OR
            COALESCE(item_desc, '') ILIKE :search OR
            COALESCE(product_type, '') ILIKE :search OR
            COALESCE(party_name, '') ILIKE :search OR
            COALESCE(material_type, '') ILIKE :search OR
            COALESCE(job_work, '') ILIKE :search OR
            COALESCE(automotive_non_automotive, '') ILIKE :search
        )";
        $params[':search'] = '%' . $search . '%';
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    return [$whereSql, $params];
}

function resolveFlatBomOrderSql(string $sortBy, string $sortDir): string {
    $sortMap = [
        'id'                        => 'id',
        'plant'                     => "COALESCE(plant, '')",
        'item_no'                   => "COALESCE(item_no, '')",
        'item_code'                 => "COALESCE(item_code, '')",
        'item_desc'                 => "COALESCE(item_desc, '')",
        'product_type'              => "COALESCE(product_type, '')",
        'party_name'                => "COALESCE(party_name, '')",
        'material_type'             => "COALESCE(material_type, '')",
        'job_work'                  => "COALESCE(job_work, '')",
        'automotive_non_automotive' => "COALESCE(automotive_non_automotive, '')",
        'rm_rate_per_kg'            => 'COALESCE(rm_rate_per_kg, 0)',
        'gross_weight'              => 'COALESCE(gross_weight, 0)',
        'net_weight'                => 'COALESCE(net_weight, 0)',
        'scrap_weight'              => 'COALESCE(scrap_weight, 0)',
        'created_at'                => 'created_at',
        'modified_at'               => 'modified_at'
    ];
    $reqSort = strtolower(trim($sortBy));
    $dir = strtoupper($sortDir) === 'DESC' ? 'DESC' : 'ASC';
    $tieBreaker = "COALESCE(plant, '') ASC, COALESCE(item_no, '') ASC, id ASC";
    if ($reqSort !== '' && isset($sortMap[$reqSort])) {
        return "{$sortMap[$reqSort]} {$dir}, {$tieBreaker}";
    }
    return $tieBreaker;
}

/**
 * Lists Flat BOM records with context scoping, filters, global search, sorting, pagination, and KPIs.
 */
function listFlatBomRecords(PDO $custPdo, array $filters, array $ctx): array {
    ensureFlatBomTableExists($custPdo);

    [$whereSql, $params] = buildFlatBomWhereClause($filters, $ctx);
    $orderSql = resolveFlatBomOrderSql((string)($filters['sort_by'] ?? ''), (string)($filters['sort_dir'] ?? 'ASC'));

    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(500, (int)($filters['limit'] ?? 25)));
    $offset = ($page - 1) * $limit;

    $summaryStmt = $custPdo->prepare("
        SELECT
            COUNT(*) AS total_bom_items,
            COUNT(DISTINCT NULLIF(COALESCE(NULLIF(product_code, ''), item_no), '')) AS distinct_products,
            COUNT(DISTINCT NULLIF(party_name, '')) AS total_parties,
            COALESCE(SUM(gross_weight), 0) AS total_material_weight
        FROM public.flat_bom
        {$whereSql}
    ");
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [
        'total_bom_items' => 0, 'distinct_products' => 0, 'total_parties' => 0, 'total_material_weight' => 0
    ];
    $total = (int)$summary['total_bom_items'];

    $dataStmt = $custPdo->prepare("
        SELECT
            id, company_code, division_code, location_code, product_code,
            plant, item_no, item_code, item_desc,
            product_type, party_name, material_type, job_work, automotive_non_automotive,
            rm_rate_per_kg, gross_weight, net_weight, scrap_weight,
            created_at, created_by, modified_at, modified_by
        FROM public.flat_bom
        {$whereSql}
        ORDER BY {$orderSql}
        LIMIT :limit OFFSET :offset
    ");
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
            'total_bom_items'       => $total,
            'distinct_products'     => (int)$summary['distinct_products'],
            'total_parties'         => (int)$summary['total_parties'],
            'total_material_weight' => (float)$summary['total_material_weight']
        ]
    ];
}

/**
 * Fetches all matching Flat BOM records for Excel export.
 */
function fetchFlatBomRecordsForExport(PDO $custPdo, array $filters, array $ctx): array {
    ensureFlatBomTableExists($custPdo);
    [$whereSql, $params] = buildFlatBomWhereClause($filters, $ctx);
    $orderSql = resolveFlatBomOrderSql((string)($filters['sort_by'] ?? ''), (string)($filters['sort_dir'] ?? 'ASC'));

    $stmt = $custPdo->prepare("
        SELECT
            plant, item_no, item_code, item_desc,
            product_type, party_name, material_type, job_work, automotive_non_automotive,
            rm_rate_per_kg, gross_weight, net_weight, scrap_weight
        FROM public.flat_bom
        {$whereSql}
        ORDER BY {$orderSql}
        LIMIT 50000
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetches a single Flat BOM record with resolved audit user names.
 */
function getFlatBomDetails(PDO $custPdo, int $id): ?array {
    ensureFlatBomTableExists($custPdo);

    $stmt = $custPdo->prepare("SELECT * FROM public.flat_bom WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $userMap = resolveRoutingUserNames([$row['created_by'] ?? 0, $row['modified_by'] ?? 0]);
    $row['created_by_name']  = !empty($row['created_by']) ? ($userMap[(int)$row['created_by']] ?? ('User #' . $row['created_by'])) : 'System';
    $row['modified_by_name'] = !empty($row['modified_by']) ? ($userMap[(int)$row['modified_by']] ?? ('User #' . $row['modified_by'])) : 'System';

    return $row;
}

/**
 * Checks for duplicate Flat BOM record on (company_code, division_code, plant, item_no[, item_code]).
 */
function hasDuplicateFlatBom(PDO $custPdo, string $companyCode, string $divisionCode, string $plant, string $itemNo, ?int $excludeId = null, string $itemCode = ''): bool {
    $sql = "
        SELECT id FROM public.flat_bom
        WHERE LOWER(COALESCE(company_code, '')) = LOWER(:comp)
          AND LOWER(COALESCE(division_code, '')) = LOWER(:div)
          AND LOWER(COALESCE(plant, '')) = LOWER(:plant)
          AND LOWER(COALESCE(item_no, '')) = LOWER(:item_no)
    ";
    $params = [
        ':comp'    => $companyCode,
        ':div'     => $divisionCode,
        ':plant'   => $plant,
        ':item_no' => $itemNo
    ];
    if (trim($itemCode) !== '') {
        $sql .= " AND LOWER(COALESCE(item_code, '')) = LOWER(:item_code)";
        $params[':item_code'] = trim($itemCode);
    }
    if ($excludeId !== null && $excludeId > 0) {
        $sql .= " AND id != :ex_id";
        $params[':ex_id'] = $excludeId;
    }
    $stmt = $custPdo->prepare($sql . " LIMIT 1");
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}

/**
 * Creates or updates a Flat BOM record, automatically fetching Item Code & Item Description from Routing Master.
 */
function saveFlatBomRecord(PDO $custPdo, array $payload, array $ctx): array {
    ensureRoutingTableExists($custPdo);
    ensureFlatBomTableExists($custPdo);

    $userId = (int)($ctx['user_id'] ?? 0);
    $customerId = (int)($ctx['customer_id'] ?? 0);
    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    if ($companyCode === '') {
        throw new InvalidArgumentException("Active Company context is required.");
    }
    assertAccessibleCompanyCode($companyCode, $userId, $customerId);

    $id = isset($payload['id']) && (int)$payload['id'] > 0 ? (int)$payload['id'] : null;
    $existing = null;
    if ($id !== null) {
        $existing = getFlatBomDetails($custPdo, $id);
        if (!$existing) {
            throw new RuntimeException("Flat BOM record ID {$id} not found.");
        }
    }

    $plant       = trim((string)($payload['plant'] ?? ''));
    $itemNo      = trim((string)($payload['item_no'] ?? ''));
    $reqItemCode = trim((string)($payload['item_code'] ?? ''));
    $reqProdCode = trim((string)($payload['product_code'] ?? ''));
    $productType = trim((string)($payload['product_type'] ?? ''));
    $partyName   = trim((string)($payload['party_name'] ?? ''));
    $matType     = trim((string)($payload['material_type'] ?? ''));
    $jobWork     = trim((string)($payload['job_work'] ?? ''));
    $segment     = trim((string)($payload['automotive_non_automotive'] ?? ''));

    if ($itemNo === '') {
        throw new InvalidArgumentException("Item No is required and must be selected from Routing Master.");
    }

    // Authoritatively resolve Item Code, Item Description, Product Code & Location Code from Routing Master
    $routingItem = findRoutingItemForFlatBom($custPdo, $itemNo, $ctx, $plant, $reqItemCode, $reqProdCode);
    if (!$routingItem) {
        $codeSuffix = $reqItemCode !== '' ? " with Item Code '{$reqItemCode}'" : '';
        throw new InvalidArgumentException("Item No '{$itemNo}'{$codeSuffix} does not exist in Routing Master for the active Company/Division.");
    }

    $itemNo       = $routingItem['item_no'];
    $itemCode     = $routingItem['item_code'] !== '' ? $routingItem['item_code'] : null;
    $itemDesc     = $routingItem['item_desc'] !== '' ? $routingItem['item_desc'] : null;
    $productCode  = $routingItem['product_code'] !== '' ? $routingItem['product_code'] : null;
    $locationCode = $routingItem['location_code'] !== '' ? $routingItem['location_code'] : (trim((string)($ctx['location_code'] ?? '')) ?: null);
    if ($plant === '' && $routingItem['plant_name'] !== '') {
        $plant = $routingItem['plant_name'];
    }

    $nums = validateFlatBomWeightsAndRates($payload);

    if (hasDuplicateFlatBom($custPdo, $companyCode, $divisionCode, $plant, $itemNo, $id, (string)($itemCode ?? ''))) {
        $plantLabel = $plant !== '' ? $plant : 'Unassigned';
        $codeLabel = $itemCode !== null ? " ({$itemCode})" : '';
        throw new InvalidArgumentException("Duplicate Flat BOM: Item No '{$itemNo}'{$codeLabel} already exists for Plant '{$plantLabel}'.");
    }

    $custPdo->beginTransaction();
    try {
        if ($id === null) {
            $stmt = $custPdo->prepare("
                INSERT INTO public.flat_bom (
                    company_code, division_code, location_code, product_code,
                    plant, item_no, item_code, item_desc,
                    product_type, party_name, material_type, job_work, automotive_non_automotive,
                    rm_rate_per_kg, gross_weight, net_weight, scrap_weight,
                    created_at, created_by, modified_at, modified_by
                ) VALUES (
                    :comp, :div, :loc, :prod,
                    :plant, :item_no, :item_code, :item_desc,
                    :ptype, :party, :mtype, :jwork, :seg,
                    :rm_rate, :gross, :net, :scrap,
                    CURRENT_TIMESTAMP, :uid, CURRENT_TIMESTAMP, :uid
                ) RETURNING id
            ");
            $stmt->execute([
                ':comp'      => $companyCode,
                ':div'       => $divisionCode !== '' ? $divisionCode : null,
                ':loc'       => $locationCode,
                ':prod'      => $productCode,
                ':plant'     => $plant !== '' ? $plant : null,
                ':item_no'   => $itemNo,
                ':item_code' => $itemCode,
                ':item_desc' => $itemDesc,
                ':ptype'     => $productType !== '' ? $productType : null,
                ':party'     => $partyName !== '' ? $partyName : null,
                ':mtype'     => $matType !== '' ? $matType : null,
                ':jwork'     => $jobWork !== '' ? $jobWork : null,
                ':seg'       => $segment !== '' ? $segment : null,
                ':rm_rate'   => $nums['rm_rate_per_kg'],
                ':gross'     => $nums['gross_weight'],
                ':net'       => $nums['net_weight'],
                ':scrap'     => $nums['scrap_weight'],
                ':uid'       => $userId > 0 ? $userId : null
            ]);
            $newId = (int)$stmt->fetchColumn();
            $custPdo->commit();

            logMasterAudit('CREATE_FLAT_BOM', 'flat_bom', $newId, [
                'company_code' => $companyCode,
                'plant'        => $plant,
                'item_no'      => $itemNo,
                'item_code'    => $itemCode
            ], null, array_merge(['id' => $newId, 'plant' => $plant, 'item_no' => $itemNo], $nums));

            return ['id' => $newId, 'message' => "Flat BOM for '{$itemNo}' created successfully."];
        } else {
            $stmt = $custPdo->prepare("
                UPDATE public.flat_bom
                SET location_code             = :loc,
                    product_code              = :prod,
                    plant                     = :plant,
                    item_no                   = :item_no,
                    item_code                 = :item_code,
                    item_desc                 = :item_desc,
                    product_type              = :ptype,
                    party_name                = :party,
                    material_type             = :mtype,
                    job_work                  = :jwork,
                    automotive_non_automotive = :seg,
                    rm_rate_per_kg            = :rm_rate,
                    gross_weight              = :gross,
                    net_weight                = :net,
                    scrap_weight              = :scrap,
                    modified_at               = CURRENT_TIMESTAMP,
                    modified_by               = :uid
                WHERE id = :id
            ");
            $stmt->execute([
                ':loc'       => $locationCode,
                ':prod'      => $productCode,
                ':plant'     => $plant !== '' ? $plant : null,
                ':item_no'   => $itemNo,
                ':item_code' => $itemCode,
                ':item_desc' => $itemDesc,
                ':ptype'     => $productType !== '' ? $productType : null,
                ':party'     => $partyName !== '' ? $partyName : null,
                ':mtype'     => $matType !== '' ? $matType : null,
                ':jwork'     => $jobWork !== '' ? $jobWork : null,
                ':seg'       => $segment !== '' ? $segment : null,
                ':rm_rate'   => $nums['rm_rate_per_kg'],
                ':gross'     => $nums['gross_weight'],
                ':net'       => $nums['net_weight'],
                ':scrap'     => $nums['scrap_weight'],
                ':uid'       => $userId > 0 ? $userId : null,
                ':id'        => $id
            ]);
            $custPdo->commit();

            logMasterAudit('UPDATE_FLAT_BOM', 'flat_bom', $id, [
                'company_code' => $companyCode,
                'plant'        => $plant,
                'item_no'      => $itemNo
            ], $existing, array_merge(['id' => $id, 'plant' => $plant, 'item_no' => $itemNo], $nums));

            return ['id' => $id, 'message' => "Flat BOM for '{$itemNo}' updated successfully."];
        }
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Safely deletes a Flat BOM record with audit logging.
 */
function deleteFlatBomRecord(PDO $custPdo, int $id, array $ctx): array {
    ensureFlatBomTableExists($custPdo);

    $existing = getFlatBomDetails($custPdo, $id);
    if (!$existing) {
        throw new RuntimeException("Flat BOM record ID {$id} not found.");
    }

    $custPdo->beginTransaction();
    try {
        $stmt = $custPdo->prepare("DELETE FROM public.flat_bom WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $custPdo->commit();

        logMasterAudit('DELETE_FLAT_BOM', 'flat_bom', $id, [
            'item_no' => $existing['item_no'],
            'plant'   => $existing['plant']
        ], $existing, null);

        return ['deleted_id' => $id, 'message' => "Flat BOM record for '{$existing['item_no']}' deleted successfully."];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Parses and validates an uploaded Excel (.xlsx) or CSV file for Flat BOM preview.
 * Validates all 13 column headers, verifies Item No against Routing Master,
 * cross-checks Item Code & Item Description, validates weights, and checks duplicates.
 */
function previewFlatBomExcelImport(PDO $custPdo, string $filePath, string $originalFilename, array $ctx): array {
    ensureRoutingTableExists($custPdo);
    ensureFlatBomTableExists($custPdo);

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
            throw new InvalidArgumentException("Legacy binary .xls files are not supported. Please save as .xlsx or .csv.");
        }
        $rawRows = parseMasterCsvFile($filePath);
    } else {
        throw new InvalidArgumentException("Unsupported file format (.{$ext}). Please upload .xlsx or .csv.");
    }

    if (empty($rawRows)) {
        throw new InvalidArgumentException("The uploaded file is empty.");
    }

    $aliases = [
        'plant'                     => ['plant', 'plant name', 'plant_name'],
        'item_no'                   => ['item no', 'item_no', 'itemno', 'item number'],
        'item_code'                 => ['item code', 'item_code', 'itemcode'],
        'item_desc'                 => ['item description', 'item_desc', 'itemdesc', 'item desc', 'description'],
        'product_type'              => ['product type', 'product_type'],
        'party_name'                => ['party name', 'party_name'],
        'material_type'             => ['material type', 'material_type'],
        'job_work'                  => ['job work', 'job_work'],
        'automotive_non_automotive' => ['automotive non automotive', 'automotive_non_automotive', 'automotive / non automotive', 'automotive/non automotive'],
        'rm_rate_per_kg'            => ['rm rate per kg', 'rm_rate_per_kg', 'rm rate/kg'],
        'gross_weight'              => ['gross weight', 'gross_weight'],
        'net_weight'                => ['net weight', 'net_weight'],
        'scrap_weight'              => ['scrap weight', 'scrap_weight']
    ];

    $requiredLabels = [
        'plant'                     => 'Plant',
        'item_no'                   => 'Item No',
        'item_code'                 => 'Item Code',
        'item_desc'                 => 'Item Description',
        'product_type'              => 'Product Type',
        'party_name'                => 'Party Name',
        'material_type'             => 'Material Type',
        'job_work'                  => 'Job Work',
        'automotive_non_automotive' => 'Automotive / Non Automotive',
        'rm_rate_per_kg'            => 'RM Rate per KG',
        'gross_weight'              => 'Gross Weight',
        'net_weight'                => 'Net Weight',
        'scrap_weight'              => 'Scrap Weight'
    ];

    $headerIdx = -1;
    $colMap = [];
    for ($i = 0; $i < min(5, count($rawRows)); $i++) {
        $matches = [];
        foreach ($rawRows[$i] as $cIdx => $cellVal) {
            $norm = strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-zA-Z0-9_ ]/', ' ', (string)$cellVal))));
            $normUnder = str_replace(' ', '_', $norm);
            foreach ($aliases as $target => $list) {
                if (in_array($norm, $list, true) || in_array($normUnder, $list, true)) {
                    if (!isset($matches[$target])) $matches[$target] = $cIdx;
                    break;
                }
            }
        }
        if (count($matches) >= 5) {
            $headerIdx = $i;
            $colMap = $matches;
            break;
        }
    }

    if ($headerIdx === -1) {
        throw new InvalidArgumentException("Invalid column headers. All 13 Flat BOM columns are required: " . implode(', ', array_values($requiredLabels)));
    }

    $missingCols = [];
    foreach ($requiredLabels as $key => $lbl) {
        if (!isset($colMap[$key])) {
            $missingCols[] = $lbl;
        }
    }
    if (!empty($missingCols)) {
        throw new InvalidArgumentException("Missing required Flat BOM column header(s): " . implode(', ', $missingCols));
    }

    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));
    $dataRows = array_slice($rawRows, $headerIdx + 1);

    $previewRows = [];
    $seenKeys = [];
    $validCount = 0;
    $errorCount = 0;

    foreach ($dataRows as $offset => $r) {
        $excelRowNum = $headerIdx + 2 + $offset;
        $plant   = trim((string)($r[$colMap['plant']] ?? ''));
        $itemNo  = trim((string)($r[$colMap['item_no']] ?? ''));
        $xlCode  = trim((string)($r[$colMap['item_code']] ?? ''));
        $xlDesc  = trim((string)($r[$colMap['item_desc']] ?? ''));
        $ptype   = trim((string)($r[$colMap['product_type']] ?? ''));
        $party   = trim((string)($r[$colMap['party_name']] ?? ''));
        $mtype   = trim((string)($r[$colMap['material_type']] ?? ''));
        $jwork   = trim((string)($r[$colMap['job_work']] ?? ''));
        $seg     = trim((string)($r[$colMap['automotive_non_automotive']] ?? ''));
        $rawRate = trim((string)($r[$colMap['rm_rate_per_kg']] ?? ''));
        $rawGr   = trim((string)($r[$colMap['gross_weight']] ?? ''));
        $rawNet  = trim((string)($r[$colMap['net_weight']] ?? ''));
        $rawScr  = trim((string)($r[$colMap['scrap_weight']] ?? ''));

        if ($plant === '' && $itemNo === '' && $xlCode === '' && $xlDesc === '' && $ptype === '' && $party === '') {
            continue;
        }

        $rowErrors = [];
        $resolvedCode = $xlCode;
        $resolvedDesc = $xlDesc;
        $resolvedProdCode = '';
        $effectivePlant = $plant;
        $routingMatched = false;

        if ($itemNo === '') {
            $rowErrors[] = 'Item No is required';
        } else {
            $candidates = findRoutingItemCandidatesForFlatBom($custPdo, $itemNo, $ctx, $plant);
            if (empty($candidates)) {
                $rowErrors[] = "Item No '{$itemNo}' not found in Routing Master";
            } else {
                $matchedCandidate = null;
                if ($xlCode !== '') {
                    $codeMatches = array_values(array_filter(
                        $candidates,
                        fn($c) => $c['item_code'] === '' || strcasecmp($c['item_code'], $xlCode) === 0
                    ));
                    if (!empty($codeMatches)) {
                        // Prefer candidate whose Item Description also matches when multiple entries share Item No + Item Code
                        if ($xlDesc !== '') {
                            foreach ($codeMatches as $cm) {
                                if ($cm['item_desc'] === '' || strcasecmp($cm['item_desc'], $xlDesc) === 0) {
                                    $matchedCandidate = $cm;
                                    break;
                                }
                            }
                        }
                        if ($matchedCandidate === null) {
                            $matchedCandidate = $codeMatches[0];
                        }
                    } else {
                        $availCodes = array_values(array_unique(array_filter(array_map(fn($c) => $c['item_code'], $candidates), fn($v) => $v !== '')));
                        $expectedCodeLabel = !empty($availCodes) ? implode(' / ', $availCodes) : ($candidates[0]['item_code'] ?? '');
                        $rowErrors[] = "Item Code mismatch: Excel '{$xlCode}' vs Routing Master '{$expectedCodeLabel}'";
                    }
                } else {
                    $matchedCandidate = $candidates[0];
                }

                if ($matchedCandidate !== null) {
                    $rtCode = $matchedCandidate['item_code'];
                    $rtDesc = $matchedCandidate['item_desc'];
                    if ($xlCode !== '' && $rtCode !== '' && strcasecmp($xlCode, $rtCode) !== 0) {
                        $rowErrors[] = "Item Code mismatch: Excel '{$xlCode}' vs Routing Master '{$rtCode}'";
                    }
                    if ($xlDesc !== '' && $rtDesc !== '' && strcasecmp($xlDesc, $rtDesc) !== 0) {
                        $rowErrors[] = "Item Description mismatch: Excel '{$xlDesc}' vs Routing Master '{$rtDesc}'";
                    }
                    $resolvedCode = $rtCode !== '' ? $rtCode : $xlCode;
                    $resolvedDesc = $rtDesc !== '' ? $rtDesc : $xlDesc;
                    $resolvedProdCode = $matchedCandidate['product_code'] ?? '';
                    if ($effectivePlant === '' && $matchedCandidate['plant_name'] !== '') {
                        $effectivePlant = $matchedCandidate['plant_name'];
                    }
                    if (empty($rowErrors)) {
                        $routingMatched = true;
                    }
                }
            }
        }

        $nums = ['rm_rate_per_kg' => null, 'gross_weight' => null, 'net_weight' => null, 'scrap_weight' => null];
        try {
            $nums = validateFlatBomWeightsAndRates([
                'rm_rate_per_kg' => $rawRate,
                'gross_weight'   => $rawGr,
                'net_weight'     => $rawNet,
                'scrap_weight'   => $rawScr
            ]);
        } catch (InvalidArgumentException $ve) {
            $rowErrors[] = $ve->getMessage();
        }

        // Only check & record duplicate keys for rows that matched a valid Routing Master mapping
        // so an invalid/mismatched row cannot poison or falsely block valid rows.
        if ($itemNo !== '' && $routingMatched) {
            $dupKey = strtolower(implode('|', [$companyCode, $divisionCode, $effectivePlant, $itemNo, $resolvedCode]));
            if (isset($seenKeys[$dupKey])) {
                $rowErrors[] = "Duplicate Item No '{$itemNo}' ({$resolvedCode}) for Plant '{$effectivePlant}' in file (row {$seenKeys[$dupKey]})";
            } else {
                $seenKeys[$dupKey] = $excelRowNum;
                if (hasDuplicateFlatBom($custPdo, $companyCode, $divisionCode, $effectivePlant, $itemNo, null, $resolvedCode)) {
                    $rowErrors[] = "Flat BOM for Item No '{$itemNo}' ({$resolvedCode}) and Plant '{$effectivePlant}' already exists in database";
                }
            }
        }

        $isValid = empty($rowErrors);
        if ($isValid) $validCount++;
        else $errorCount++;

        $previewRows[] = [
            'row_number'                => $excelRowNum,
            'plant'                     => $effectivePlant,
            'item_no'                   => $itemNo,
            'item_code'                 => $resolvedCode,
            'item_desc'                 => $resolvedDesc,
            'product_code'              => $resolvedProdCode,
            'product_type'              => $ptype,
            'party_name'                => $party,
            'material_type'             => $mtype,
            'job_work'                  => $jwork,
            'automotive_non_automotive' => $seg,
            'rm_rate_per_kg'            => $nums['rm_rate_per_kg'] ?? $rawRate,
            'gross_weight'              => $nums['gross_weight'] ?? $rawGr,
            'net_weight'                => $nums['net_weight'] ?? $rawNet,
            'scrap_weight'              => $nums['scrap_weight'] ?? $rawScr,
            'valid'                     => $isValid,
            'errors'                    => $rowErrors
        ];
    }

    return [
        'filename'   => $originalFilename,
        'total_rows' => count($previewRows),
        'valid_rows' => $validCount,
        'error_rows' => $errorCount,
        'rows'       => $previewRows
    ];
}

/**
 * Commits user-confirmed valid Flat BOM rows from Excel import preview inside a transaction.
 */
function commitFlatBomExcelImport(PDO $custPdo, array $rows, array $ctx): array {
    ensureRoutingTableExists($custPdo);
    ensureFlatBomTableExists($custPdo);

    $userId = (int)($ctx['user_id'] ?? 0);
    $customerId = (int)($ctx['customer_id'] ?? 0);
    $companyCode = trim((string)($ctx['company_code'] ?? ''));
    $divisionCode = trim((string)($ctx['division_code'] ?? ''));

    if ($companyCode === '') {
        throw new InvalidArgumentException("Active Company context is required.");
    }
    assertAccessibleCompanyCode($companyCode, $userId, $customerId);

    if (empty($rows)) {
        throw new InvalidArgumentException("No Flat BOM rows supplied for import.");
    }

    $seenKeys = [];
    $validated = [];
    foreach ($rows as $idx => $r) {
        $rowNum   = (int)($r['row_number'] ?? ($idx + 1));
        $plant    = trim((string)($r['plant'] ?? ''));
        $itemNo   = trim((string)($r['item_no'] ?? ''));
        $itemCode = trim((string)($r['item_code'] ?? ''));
        $prodCode = trim((string)($r['product_code'] ?? ''));

        if ($itemNo === '') {
            throw new InvalidArgumentException("Row #{$rowNum}: Item No is required.");
        }
        $routingItem = findRoutingItemForFlatBom($custPdo, $itemNo, $ctx, $plant, $itemCode, $prodCode);
        if (!$routingItem) {
            $codeSuffix = $itemCode !== '' ? " ({$itemCode})" : '';
            throw new InvalidArgumentException("Row #{$rowNum}: Item No '{$itemNo}'{$codeSuffix} not found in Routing Master.");
        }
        if ($plant === '' && $routingItem['plant_name'] !== '') {
            $plant = $routingItem['plant_name'];
        }

        $nums = validateFlatBomWeightsAndRates($r);
        $resolvedCode = $routingItem['item_code'];
        $dupKey = strtolower(implode('|', [$companyCode, $divisionCode, $plant, $routingItem['item_no'], $resolvedCode]));
        if (isset($seenKeys[$dupKey])) {
            throw new InvalidArgumentException("Duplicate Item No '{$routingItem['item_no']}' ({$resolvedCode}) for Plant '{$plant}' in import batch (rows #{$seenKeys[$dupKey]} and #{$rowNum}).");
        }
        $seenKeys[$dupKey] = $rowNum;

        if (hasDuplicateFlatBom($custPdo, $companyCode, $divisionCode, $plant, $routingItem['item_no'], null, $resolvedCode)) {
            throw new InvalidArgumentException("Row #{$rowNum}: Flat BOM for Item No '{$routingItem['item_no']}' ({$resolvedCode}) and Plant '{$plant}' already exists.");
        }

        $validated[] = [
            'location_code'             => $routingItem['location_code'] !== '' ? $routingItem['location_code'] : (trim((string)($ctx['location_code'] ?? '')) ?: null),
            'product_code'              => $routingItem['product_code'] !== '' ? $routingItem['product_code'] : null,
            'plant'                     => $plant !== '' ? $plant : null,
            'item_no'                   => $routingItem['item_no'],
            'item_code'                 => $routingItem['item_code'] !== '' ? $routingItem['item_code'] : null,
            'item_desc'                 => $routingItem['item_desc'] !== '' ? $routingItem['item_desc'] : null,
            'product_type'              => trim((string)($r['product_type'] ?? '')) ?: null,
            'party_name'                => trim((string)($r['party_name'] ?? '')) ?: null,
            'material_type'             => trim((string)($r['material_type'] ?? '')) ?: null,
            'job_work'                  => trim((string)($r['job_work'] ?? '')) ?: null,
            'automotive_non_automotive' => trim((string)($r['automotive_non_automotive'] ?? '')) ?: null,
            'rm_rate_per_kg'            => $nums['rm_rate_per_kg'],
            'gross_weight'              => $nums['gross_weight'],
            'net_weight'                => $nums['net_weight'],
            'scrap_weight'              => $nums['scrap_weight']
        ];
    }

    $custPdo->beginTransaction();
    try {
        $stmt = $custPdo->prepare("
            INSERT INTO public.flat_bom (
                company_code, division_code, location_code, product_code,
                plant, item_no, item_code, item_desc,
                product_type, party_name, material_type, job_work, automotive_non_automotive,
                rm_rate_per_kg, gross_weight, net_weight, scrap_weight,
                created_at, created_by, modified_at, modified_by
            ) VALUES (
                :comp, :div, :loc, :prod,
                :plant, :item_no, :item_code, :item_desc,
                :ptype, :party, :mtype, :jwork, :seg,
                :rm_rate, :gross, :net, :scrap,
                CURRENT_TIMESTAMP, :uid, CURRENT_TIMESTAMP, :uid
            ) RETURNING id
        ");

        $insertedIds = [];
        foreach ($validated as $v) {
            $stmt->execute([
                ':comp'      => $companyCode,
                ':div'       => $divisionCode !== '' ? $divisionCode : null,
                ':loc'       => $v['location_code'],
                ':prod'      => $v['product_code'],
                ':plant'     => $v['plant'],
                ':item_no'   => $v['item_no'],
                ':item_code' => $v['item_code'],
                ':item_desc' => $v['item_desc'],
                ':ptype'     => $v['product_type'],
                ':party'     => $v['party_name'],
                ':mtype'     => $v['material_type'],
                ':jwork'     => $v['job_work'],
                ':seg'       => $v['automotive_non_automotive'],
                ':rm_rate'   => $v['rm_rate_per_kg'],
                ':gross'     => $v['gross_weight'],
                ':net'       => $v['net_weight'],
                ':scrap'     => $v['scrap_weight'],
                ':uid'       => $userId > 0 ? $userId : null
            ]);
            $insertedIds[] = (int)$stmt->fetchColumn();
        }

        $custPdo->commit();

        logMasterAudit('IMPORT_FLAT_BOM_EXCEL', 'flat_bom', $insertedIds[0] ?? null, [
            'company_code'   => $companyCode,
            'division_code'  => $divisionCode,
            'imported_count' => count($insertedIds)
        ]);

        return [
            'imported_count' => count($insertedIds),
            'message'        => "Successfully imported " . count($insertedIds) . " Flat BOM record(s)."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}
