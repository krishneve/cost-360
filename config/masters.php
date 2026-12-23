<?php
/**
 * Cost360 - Master Management & Trial Balance Mapping Engine
 * 
 * Provides robust, enterprise-grade backend services for:
 *   1. P&L Group Master (pl_group_master) — Primary Global DB (cost360-neon-local)
 *   2. Cost Center Master (cost_center_master) — Primary Global DB (cost360-neon-local)
 *   3. Nature of Expense Master (nature_of_expense_master) — Primary Global DB (cost360-neon-local)
 *   4. Trial Balance Multi-Granularity Mapping Engine (trial_balance_mappings) — Customer Dedicated DB
 * 
 * Principles:
 *   - Centralized shared master ownership in Global DB; strict physical tenant isolation for mappings.
 *   - Fail-closed security and organization scoping.
 *   - Non-destructive deletion (soft-delete / reference guard across customer DBs).
 *   - Row-wise bulk validation with transaction boundaries.
 *   - Enterprise audit logging to Global DB audit_logs / audit_log.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';

if (!class_exists('MasterValidationException')) {
    /**
     * Field-aware validation exception preserving InvalidArgumentException compatibility.
     */
    class MasterValidationException extends InvalidArgumentException {
        public string $field;
        public function __construct(string $message, string $field = '', int $code = 0, ?Throwable $previous = null) {
            parent::__construct($message, $code, $previous);
            $this->field = $field;
        }
    }
}

/**
 * Ensures the three centralized master tables exist in the Primary Global Database.
 * Auto-heals missing schema elements without altering postgres-owned tables like cost_center_master.
 */
function ensureGlobalMasterTablesExist(PDO $globalPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($globalPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $ddl = "
        -- 1. P&L Group Master (Global Shared)
        CREATE TABLE IF NOT EXISTS public.pl_group_master (
            id            BIGSERIAL PRIMARY KEY,
            customer_code VARCHAR(100),
            company_code  VARCHAR(100) NOT NULL DEFAULT 'GLOBAL',
            division_code VARCHAR(100),
            location_code VARCHAR(100),
            pl_group_code VARCHAR(100) NOT NULL,
            pl_group_name VARCHAR(255) NOT NULL,
            description   TEXT,
            display_order INT DEFAULT 0,
            status        VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
            created_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by    BIGINT,
            updated_at    TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_by    BIGINT
        );
        CREATE UNIQUE INDEX IF NOT EXISTS uq_pl_group_global_code ON public.pl_group_master (UPPER(pl_group_code));
        CREATE INDEX IF NOT EXISTS idx_pl_group_comp ON public.pl_group_master (company_code);
        CREATE INDEX IF NOT EXISTS idx_pl_group_status ON public.pl_group_master (status);

        -- 2. Nature of Expense Master (Global Shared)
        CREATE TABLE IF NOT EXISTS public.nature_of_expense_master (
            id                BIGSERIAL PRIMARY KEY,
            customer_code     VARCHAR(100),
            company_code      VARCHAR(100) NOT NULL DEFAULT 'GLOBAL',
            division_code     VARCHAR(100),
            location_code     VARCHAR(100),
            expense_code      VARCHAR(100) NOT NULL,
            nature_of_expense VARCHAR(255) NOT NULL,
            expense_category  VARCHAR(100),
            description       TEXT,
            display_order     INT DEFAULT 0,
            status            VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
            created_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by        BIGINT,
            updated_at        TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_by        BIGINT
        );
        CREATE UNIQUE INDEX IF NOT EXISTS uq_noe_global_code ON public.nature_of_expense_master (UPPER(expense_code));
        CREATE INDEX IF NOT EXISTS idx_noe_comp ON public.nature_of_expense_master (company_code);
        CREATE INDEX IF NOT EXISTS idx_noe_status ON public.nature_of_expense_master (status);
        CREATE INDEX IF NOT EXISTS idx_noe_nature ON public.nature_of_expense_master (nature_of_expense);
    ";
    $globalPdo->exec($ddl);

    // Create cost_center_master only if it does not already exist (do not ALTER existing postgres-owned table)
    if (!$globalPdo->query("SELECT to_regclass('public.cost_center_master')")->fetchColumn()) {
        $globalPdo->exec("
            CREATE TABLE IF NOT EXISTS public.cost_center_master (
                id               BIGSERIAL PRIMARY KEY,
                cost_center_code VARCHAR(100) NOT NULL,
                cost_center_name VARCHAR(255) NOT NULL,
                department       VARCHAR(100),
                plant_id         BIGINT,
                cost_basis_code  VARCHAR(100),
                is_active        BOOLEAN NOT NULL DEFAULT TRUE,
                effective_from   DATE DEFAULT CURRENT_DATE,
                effective_to     DATE,
                display_order    INT DEFAULT 0,
                created_at       TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_cost_center_plant_code ON public.cost_center_master (plant_id, cost_center_code);
        ");
    }

    // Ensure the three classification master tables (MIS, Schedule III, Costing Basis) exist in Global DB
    if (function_exists('ensureClassificationMastersTablesExist')) {
        ensureClassificationMastersTablesExist($globalPdo);
    } else {
        $cmCnt = (int)$globalPdo->query("
            SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = 'public'
              AND table_name IN ('mis_master', 'schedule_iii_group_master', 'costing_basis_master')
        ")->fetchColumn();
        if ($cmCnt < 3) {
            $mig010 = __DIR__ . '/../database/migrations/010_mis_schedule3_costing_basis_masters.sql';
            if (file_exists($mig010)) {
                $sql010 = file_get_contents($mig010);
                if ($sql010 !== false && trim($sql010) !== '') {
                    $globalPdo->exec($sql010);
                }
            }
        }
    }

    $initialized[$pdoHash] = true;
}

/**
 * Ensures customer-specific mapping tables exist in the dedicated Customer Database.
 * Never creates global master tables inside customer databases and uses logical global master IDs (no local FKs).
 */
function ensureCustomerMappingTablesExist(PDO $custPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($custPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $ddl = "
        -- Trial Balance Mappings (Multi-granularity 1:many mapping engine; references global master IDs)
        CREATE TABLE IF NOT EXISTS public.trial_balance_mappings (
            id                    BIGSERIAL PRIMARY KEY,
            customer_code         VARCHAR(100),
            company_code          VARCHAR(100) NOT NULL,
            division_code         VARCHAR(100),
            location_code         VARCHAR(100),
            period_id             BIGINT,
            period_code           VARCHAR(50),
            tb_id                 BIGINT,
            acc_code              VARCHAR(100) NOT NULL,
            pl_group_id           BIGINT,
            cost_center_id        BIGINT,
            expense_id            BIGINT,
            mis_master_id         BIGINT,
            schedule_iii_group_id BIGINT,
            costing_basis_id      BIGINT,
            allocation_ratio      NUMERIC(14,10) NOT NULL DEFAULT 1.0000000000,
            allocation_percentage NUMERIC(7,4) DEFAULT 100.0000,
            allocated_amount      NUMERIC(15,4) DEFAULT 0.0000,
            mapping_status        VARCHAR(50) NOT NULL DEFAULT 'Mapped' CHECK (mapping_status IN ('Mapped', 'Unmapped', 'Pending', 'Invalid')),
            version               INT NOT NULL DEFAULT 1,
            effective_from        DATE DEFAULT CURRENT_DATE,
            effective_to          DATE,
            notes                 TEXT,
            is_active             BOOLEAN NOT NULL DEFAULT TRUE,
            created_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by            BIGINT,
            updated_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_by            BIGINT
        );
        CREATE INDEX IF NOT EXISTS idx_tbm_comp_acc ON public.trial_balance_mappings (company_code, acc_code);
        CREATE INDEX IF NOT EXISTS idx_tbm_tb_id ON public.trial_balance_mappings (tb_id);
        CREATE INDEX IF NOT EXISTS idx_tbm_pl_group ON public.trial_balance_mappings (pl_group_id);
        CREATE INDEX IF NOT EXISTS idx_tbm_cost_center ON public.trial_balance_mappings (cost_center_id);
        CREATE INDEX IF NOT EXISTS idx_tbm_expense ON public.trial_balance_mappings (expense_id);
        CREATE INDEX IF NOT EXISTS idx_tbm_status ON public.trial_balance_mappings (mapping_status);
    ";
    $custPdo->exec($ddl);

    // Drop ALL legacy local FK constraints on trial_balance_mappings pointing to ANY of the Six moved Global master tables
    try {
        $fkRows = $custPdo->query("
            SELECT c.conname
            FROM pg_constraint c
            JOIN pg_class ref ON ref.oid = c.confrelid
            WHERE c.conrelid = 'public.trial_balance_mappings'::regclass
              AND c.contype = 'f'
              AND ref.relname IN (
                  'pl_group_master', 'cost_center_master', 'nature_of_expense_master',
                  'mis_master', 'schedule_iii_group_master', 'costing_basis_master'
              )
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($fkRows as $conName) {
            if (preg_match('/^[A-Za-z0-9_]+$/', (string)$conName)) {
                $custPdo->exec("ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS {$conName}");
            }
        }
        $custPdo->exec("ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_mis_master");
        $custPdo->exec("ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_schedule_iii_group");
        $custPdo->exec("ALTER TABLE public.trial_balance_mappings DROP CONSTRAINT IF EXISTS fk_tbm_costing_basis");
    } catch (Throwable $e) {
        error_log("Warning checking legacy FKs on trial_balance_mappings: " . $e->getMessage());
    }

    // Apply Migration 012 (logical columns mis_master_id, schedule_iii_group_id, costing_basis_id + indexes, NO local FKs)
    $colChk = (int)$custPdo->query("
        SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'trial_balance_mappings'
          AND column_name IN ('mis_master_id', 'schedule_iii_group_id', 'costing_basis_id')
    ")->fetchColumn();
    if ($colChk < 3) {
        $mig012 = __DIR__ . '/../database/migrations/012_trial_balance_six_masters.sql';
        if (file_exists($mig012)) {
            $sql012 = file_get_contents($mig012);
            if ($sql012 !== false && trim($sql012) !== '') {
                $custPdo->exec($sql012);
            }
        }
    }

    // Apply Migration 013 (approval_status, suggestion_metadata, is_manually_modified, allocations, history)
    $m13Chk = (int)$custPdo->query("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = 'public'
          AND table_name IN ('trial_balance_cost_centre_allocations', 'trial_balance_mapping_history')
    ")->fetchColumn();
    if ($m13Chk < 2) {
        $custPdo->exec("SELECT pg_advisory_lock(8810124)");
        try {
            $custPdo->exec("
                ALTER TABLE public.trial_balance_mappings
                    ADD COLUMN IF NOT EXISTS approval_status      VARCHAR(50) NOT NULL DEFAULT 'Draft',
                    ADD COLUMN IF NOT EXISTS suggestion_metadata  JSONB,
                    ADD COLUMN IF NOT EXISTS is_manually_modified BOOLEAN NOT NULL DEFAULT FALSE;
                CREATE INDEX IF NOT EXISTS idx_tbm_approval_status ON public.trial_balance_mappings (approval_status);
                CREATE TABLE IF NOT EXISTS public.trial_balance_cost_centre_allocations (
                    allocation_id         BIGSERIAL PRIMARY KEY,
                    mapping_id            BIGINT NOT NULL REFERENCES public.trial_balance_mappings(id) ON DELETE CASCADE,
                    cost_centre_global_id BIGINT NOT NULL,
                    allocation_percentage NUMERIC(7,4) NOT NULL CHECK (allocation_percentage > 0 AND allocation_percentage <= 100),
                    allocated_amount      NUMERIC(18,4) NOT NULL DEFAULT 0,
                    created_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    created_by            BIGINT,
                    updated_at            TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_by            BIGINT,
                    CONSTRAINT uq_tb_cc_alloc_mapping_cc UNIQUE (mapping_id, cost_centre_global_id)
                );
                CREATE TABLE IF NOT EXISTS public.trial_balance_mapping_history (
                    history_id     BIGSERIAL PRIMARY KEY,
                    mapping_id     BIGINT,
                    tb_id          BIGINT,
                    acc_code       VARCHAR(100) NOT NULL,
                    company_code   VARCHAR(100) NOT NULL,
                    division_code  VARCHAR(100),
                    location_code  VARCHAR(100),
                    period_id      BIGINT,
                    master_type    VARCHAR(60) NOT NULL,
                    previous_value TEXT,
                    new_value      TEXT,
                    action         VARCHAR(50) NOT NULL,
                    reason         TEXT,
                    changed_by     BIGINT,
                    changed_at     TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_tb_hist_comp_acc ON public.trial_balance_mapping_history (company_code, acc_code);
            ");
        } finally {
            $custPdo->exec("SELECT pg_advisory_unlock(8810124)");
        }
    }

    if (function_exists('ensureCustomerObjectPrivileges')) {
        ensureCustomerObjectPrivileges($custPdo, 'trial_balance_mappings');
        ensureCustomerObjectPrivileges($custPdo, 'trial_balance_cost_centre_allocations');
        ensureCustomerObjectPrivileges($custPdo, 'trial_balance_mapping_history');
        ensureCustomerObjectPrivileges($custPdo, 'saved_mappings');
    }

    $initialized[$pdoHash] = true;
}

/**
 * Backward-compatible entrypoint: initializes Global Master tables when given the Global DB
 * connection, or Customer Mapping tables when given a Customer DB connection.
 */
function ensureMasterManagementTablesExist(PDO $pdo): void {
    static $checked = [];
    $pdoHash = spl_object_hash($pdo);
    if (isset($checked[$pdoHash])) {
        return;
    }
    $dbCfg = resolveDbEnvConfig();
    $currentDb = '';
    try {
        $currentDb = (string)$pdo->query("SELECT current_database()")->fetchColumn();
    } catch (Throwable $e) {
        $currentDb = '';
    }
    if ($currentDb !== '' && strcasecmp($currentDb, (string)($dbCfg['dbname'] ?? $dbCfg['name'] ?? '')) === 0) {
        ensureGlobalMasterTablesExist($pdo);
    } else {
        ensureCustomerMappingTablesExist($pdo);
    }
    $checked[$pdoHash] = true;
}

/**
 * Inspects actual columns of public.cost_center_master so queries adapt cleanly
 * without requiring DDL ownership of postgres-owned tables.
 */
function getCostCenterSchemaInfo(PDO $pdo): array {
    static $cache = [];
    $pdoHash = spl_object_hash($pdo);
    if (isset($cache[$pdoHash])) {
        return $cache[$pdoHash];
    }

    $stmt = $pdo->query("
        SELECT column_name, data_type
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'cost_center_master'
    ");
    $cols = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cols[$row['column_name']] = $row['data_type'];
    }

    $has = fn(string $c): bool => array_key_exists($c, $cols);

    $codeCols = array_values(array_filter(['cc_code', 'cost_center_code'], $has));
    $nameCols = array_values(array_filter(['cc_name', 'cost_center_name', 'name'], $has));

    $codeExpr = count($codeCols) > 1
        ? ('COALESCE(' . implode(', ', array_map(fn($c) => "NULLIF({$c}, '')", $codeCols)) . ')')
        : ($codeCols[0] ?? 'cost_center_code');

    $nameExpr = count($nameCols) > 1
        ? ('COALESCE(' . implode(', ', array_map(fn($c) => "NULLIF({$c}, '')", $nameCols)) . ')')
        : ($nameCols[0] ?? 'cost_center_name');

    if ($has('status')) {
        $statusExpr = 'status';
        $activeWhere = "UPPER(status) = 'ACTIVE'";
    } elseif ($has('is_active')) {
        $statusExpr = "(CASE WHEN COALESCE(is_active::text, 'true') IN ('true', 't', '1') THEN 'Active' ELSE 'Inactive' END)";
        $activeWhere = ($cols['is_active'] === 'boolean') ? "is_active = TRUE" : "COALESCE(is_active::text, '1') IN ('1', 'true', 't')";
    } else {
        $statusExpr = "'Active'";
        $activeWhere = "1=1";
    }

    $info = [
        'cols'        => $cols,
        'scope_where' => $has('plant_id') ? 'plant_id IS NULL' : '1=1',
        'code_expr'   => $codeExpr,
        'name_expr'   => $nameExpr,
        'status_expr' => $statusExpr,
        'active_where'=> $activeWhere,
    ];
    $cache[$pdoHash] = $info;
    return $info;
}

/**
 * Counts active references to a global master ID across all provisioned customer databases
 * (and optional routing references if present). Prevents hard-delete when referenced.
 */
function countMasterReferencesAcrossCustomers(PDO $globalPdo, string $fkColumn, int $masterId, array $userContext = [], ?string $ccCode = null, bool $stopOnFirstMatch = false): int {
    if (!in_array($fkColumn, ['pl_group_id', 'cost_center_id', 'expense_id', 'mis_master_id', 'schedule_iii_group_id', 'costing_basis_id'], true)) {
        return 0;
    }

    $totalRefs = 0;
    $checkedCustomerIds = [];

    // Candidate customer IDs: active customer first, then active customers in global DB
    $candidateIds = [];
    if (!empty($userContext['customer_id']) && (int)$userContext['customer_id'] > 0) {
        $candidateIds[] = (int)$userContext['customer_id'];
    }
    try {
        $custRows = $globalPdo->query("
            SELECT customer_id
            FROM public.customers
            WHERE UPPER(COALESCE(status, 'ACTIVE')) = 'ACTIVE'
            ORDER BY customer_id ASC
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($custRows as $cid) {
            $cid = (int)$cid;
            if ($cid > 0 && !in_array($cid, $candidateIds, true)) {
                $candidateIds[] = $cid;
            }
        }
    } catch (Throwable $e) {
        // Ignore if customers query unavailable
    }

    foreach ($candidateIds as $cid) {
        if (isset($checkedCustomerIds[$cid])) {
            continue;
        }
        $checkedCustomerIds[$cid] = true;

        try {
            $custPdo = getCustomerDbConnection($cid);
            if ($custPdo->query("SELECT to_regclass('public.trial_balance_mappings')")->fetchColumn()) {
                $refStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.trial_balance_mappings WHERE {$fkColumn} = :id AND is_active = TRUE");
                $refStmt->execute([':id' => $masterId]);
                $totalRefs += (int)$refStmt->fetchColumn();
                if ($stopOnFirstMatch && $totalRefs > 0) {
                    return $totalRefs;
                }
            }

            if ($fkColumn === 'cost_center_id' && $ccCode !== null && $ccCode !== '' && $custPdo->query("SELECT to_regclass('public.routing')")->fetchColumn()) {
                $rCols = $custPdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'routing'")->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('cc_code', $rCols, true)) {
                    $rStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.routing WHERE UPPER(cc_code) = UPPER(:code)");
                    $rStmt->execute([':code' => $ccCode]);
                    $totalRefs += (int)$rStmt->fetchColumn();
                }
            }
        } catch (Throwable $e) {
            // Skip customers without a provisioned/reachable DB
            continue;
        }
    }

    return $totalRefs;
}

/**
 * Resolves active tenant execution context.
 */
function resolveMasterExecutionContext(array $overrideContext = []): array {
    $context = getActiveOrganizationContext();
    $authUser = getAuthUser();

    $customerId = (int)($overrideContext['customer_id'] ?? $context['customer_id'] ?? 0);
    $companyCode = trim((string)($overrideContext['company_code'] ?? $context['company_code'] ?? ''));
    $divisionCode = trim((string)($overrideContext['division_code'] ?? $context['division_code'] ?? ''));
    $locationCode = trim((string)($overrideContext['location_code'] ?? $context['location_code'] ?? ''));
    $periodId = isset($overrideContext['period_id']) ? (int)$overrideContext['period_id'] : ($context['period_id'] ?? null);

    if ($customerId <= 0 && $authUser) {
        $customerId = (int)getUserCustomerTenantId($authUser['user_id']);
    }

    if ($companyCode === '' && $customerId > 0) {
        // Fallback: check first accessible company
        $companies = getUserAccessibleCompanies($authUser['user_id'] ?? null, $customerId);
        if (!empty($companies)) {
            $companyCode = $companies[0]['company_code'] ?? '';
        }
    }

    return [
        'customer_id'   => $customerId,
        'customer_code' => trim((string)($overrideContext['customer_code'] ?? $context['customer_code'] ?? '')),
        'company_code'  => $companyCode,
        'division_code' => $divisionCode,
        'location_code' => $locationCode,
        'period_id'     => $periodId,
        'user_id'       => $authUser['user_id'] ?? 0,
        'username'      => $authUser['email'] ?? ($authUser['username'] ?? 'system'),
    ];
}

/**
 * Logs master management audit entries to central Global Database.
 */
function logMasterAudit(string $action, string $entityType, $entityId, array $details, ?array $oldValue = null, ?array $newValue = null): void {
    try {
        $globalPdo = getDbConnection();
        $authUser = getAuthUser();
        $userId = $authUser['user_id'] ?? 0;
        $username = $authUser['email'] ?? ($authUser['username'] ?? 'system');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $numericEntityId = (is_numeric($entityId) && (int)$entityId > 0) ? (int)$entityId : null;

        $stmt = $globalPdo->prepare("
            INSERT INTO public.audit_logs (user_id, username, action, module, entity_type, entity_id, status, details, ip_address)
            VALUES (:uid, :uname, :action, 'Master Management', :entity_type, :entity_id, 'Success', :details::jsonb, :ip::inet)
        ");
        $stmt->execute([
            ':uid'         => $userId > 0 ? $userId : null,
            ':uname'       => $username,
            ':action'      => strtoupper($action),
            ':entity_type' => $entityType,
            ':entity_id'   => $numericEntityId,
            ':details'     => json_encode($details),
            ':ip'          => $ip
        ]);

        if ($oldValue !== null || $newValue !== null) {
            $stmt2 = $globalPdo->prepare("
                INSERT INTO public.audit_log (user_id, entity_name, entity_id, action, old_value, new_value, timestamp, ip_address)
                VALUES (:uid, :entity, :entity_id, :action, :oval, :nval, CURRENT_TIMESTAMP, :ip)
            ");
            $stmt2->execute([
                ':uid'       => $userId > 0 ? $userId : null,
                ':entity'    => $entityType,
                ':entity_id' => $numericEntityId,
                ':action'    => strtoupper($action),
                ':oval'      => $oldValue ? json_encode($oldValue) : null,
                ':nval'      => $newValue ? json_encode($newValue) : null,
                ':ip'        => $ip
            ]);
        }
    } catch (Throwable $e) {
        error_log("Master Management Audit Log Failure: " . $e->getMessage());
    }
}

/* =========================================================================
   A. P&L GROUP MASTER (Primary Global DB)
   ========================================================================= */

function listPlGroups(PDO $globalPdo, array $filters = []): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $search = trim((string)($filters['search'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $sortBy = in_array(strtolower($filters['sort_by'] ?? ''), ['id', 'pl_group_code', 'pl_group_name', 'description', 'display_order', 'status', 'created_at']) 
        ? strtolower($filters['sort_by']) : 'pl_group_code';
    $sortDir = strtoupper($filters['sort_dir'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = ["1=1"];
    $params = [];

    if ($search !== '') {
        $where[] = "(pl_group_code ILIKE :search OR pl_group_name ILIKE :search OR description ILIKE :search)";
        $params[':search'] = "%{$search}%";
    }

    if ($status !== '' && strtoupper($status) !== 'ALL') {
        $where[] = "UPPER(status) = UPPER(:status)";
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    // Count
    $cntStmt = $globalPdo->prepare("SELECT COUNT(*) FROM public.pl_group_master WHERE {$whereSql}");
    $cntStmt->execute($params);
    $totalRecords = (int)$cntStmt->fetchColumn();

    // Data
    $sql = "
        SELECT id, customer_code, company_code, division_code, location_code,
               pl_group_code, pl_group_name, description, display_order, status,
               created_at, created_by, updated_at, updated_by
        FROM public.pl_group_master
        WHERE {$whereSql}
        ORDER BY {$sortBy} {$sortDir}, id ASC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmt = $globalPdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'records'       => $records,
        'total_records' => $totalRecords,
        'page'          => $page,
        'limit'         => $limit,
        'total_pages'   => ceil($totalRecords / $limit) ?: 1
    ];
}

function getPlGroup(PDO $globalPdo, int $id, string $companyCode = ''): ?array {
    ensureGlobalMasterTablesExist($globalPdo);
    $stmt = $globalPdo->prepare("SELECT * FROM public.pl_group_master WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function savePlGroup(PDO $globalPdo, array $data, array $userContext): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
    }
    $code = strtoupper(trim((string)($data['pl_group_code'] ?? '')));
    $name = trim((string)($data['pl_group_name'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $rawStatus = trim((string)($data['status'] ?? ''));
    $status = $rawStatus === '' ? 'Active' : ucfirst(strtolower($rawStatus));
    $rawDisplayOrder = $data['display_order'] ?? 0;
    if ($rawDisplayOrder !== '' && $rawDisplayOrder !== null && !is_numeric($rawDisplayOrder)) {
        throw new InvalidArgumentException("Display Order must be a valid integer.");
    }
    $displayOrder = ($rawDisplayOrder === '' || $rawDisplayOrder === null) ? 0 : (int)$rawDisplayOrder;
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($code === '') {
        throw new InvalidArgumentException("P&L Group Code cannot be empty.");
    }
    if ($name === '') {
        throw new InvalidArgumentException("P&L Group Name cannot be empty.");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    // Global Duplicate Code check
    $dupSql = "SELECT id, pl_group_code FROM public.pl_group_master WHERE UPPER(pl_group_code) = UPPER(:code)";
    $dupParams = [':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $globalPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("P&L Group Code '{$code}' already exists in global masters.");
    }

    if ($id === null) {
        // INSERT
        $stmt = $globalPdo->prepare("
            INSERT INTO public.pl_group_master (
                company_code, pl_group_code, pl_group_name, description, display_order, status,
                created_by, updated_by, created_at, updated_at
            ) VALUES (
                :comp, :code, :name, :desc, :dord, :status, :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            ) RETURNING id
        ");
        $stmt->execute([
            ':comp'   => $companyCode,
            ':code'   => $code,
            ':name'   => $name,
            ':desc'   => $desc,
            ':dord'   => $displayOrder,
            ':status' => $status,
            ':uid'    => $userId > 0 ? $userId : null
        ]);
        $newId = (int)$stmt->fetchColumn();

        logMasterAudit('CREATE_PL_GROUP', 'pl_group_master', $newId, [
            'pl_group_code' => $code,
            'pl_group_name' => $name,
            'scope'         => 'GLOBAL'
        ], null, ['id' => $newId, 'pl_group_code' => $code, 'pl_group_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "P&L Group '{$code}' created successfully."];
    } else {
        // UPDATE
        $existing = getPlGroup($globalPdo, $id);
        if (!$existing) {
            throw new RuntimeException("P&L Group record ID {$id} not found.");
        }

        $stmt = $globalPdo->prepare("
            UPDATE public.pl_group_master
            SET pl_group_code = :code,
                pl_group_name = :name,
                description   = :desc,
                display_order = :dord,
                status        = :status,
                updated_by    = :uid,
                updated_at    = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $stmt->execute([
            ':code'   => $code,
            ':name'   => $name,
            ':desc'   => $desc,
            ':dord'   => $displayOrder,
            ':status' => $status,
            ':uid'    => $userId > 0 ? $userId : null,
            ':id'     => $id
        ]);

        logMasterAudit('UPDATE_PL_GROUP', 'pl_group_master', $id, [
            'pl_group_code' => $code,
            'scope'         => 'GLOBAL'
        ], $existing, ['id' => $id, 'pl_group_code' => $code, 'pl_group_name' => $name, 'status' => $status]);

        $affected = 0; $warning = null;
        if (strcasecmp((string)($existing['status'] ?? 'Active'), 'Active') === 0 && strcasecmp($status, 'Inactive') === 0) {
            $affected = countMasterReferencesAcrossCustomers($globalPdo, 'pl_group_id', $id, $userContext);
            if ($affected > 0) {
                $warning = "Warning: P&L Group '{$code}' is currently referenced by {$affected} active Trial Balance mapping(s). Existing mappings remain readable for audit; review and replace them in Trial Balance Mapping.";
            }
        }

        return [
            'success'           => true,
            'id'                => $id,
            'action'            => 'updated',
            'affected_mappings' => $affected,
            'warning'           => $warning,
            'message'           => $warning ?: "P&L Group '{$code}' updated successfully."
        ];
    }
}

function deletePlGroup(PDO $globalPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $existing = getPlGroup($globalPdo, $id);
    if (!$existing) {
        throw new RuntimeException("P&L Group record ID {$id} not found.");
    }

    // Reference check across customer databases' trial_balance_mappings
    $refCount = countMasterReferencesAcrossCustomers($globalPdo, 'pl_group_id', $id, $userContext);

    if ($refCount > 0 && !$forceDeactivate) {
        // Protect financial integrity: Deactivate instead of physical delete
        $upd = $globalPdo->prepare("UPDATE public.pl_group_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $upd->execute([':id' => $id]);

        logMasterAudit('DEACTIVATE_PL_GROUP', 'pl_group_master', $id, [
            'reason' => 'Referenced by ' . $refCount . ' active Trial Balance mapping(s) across customer DBs. Safely deactivated.',
            'code'   => $existing['pl_group_code']
        ], $existing, ['id' => $id, 'status' => 'Inactive']);

        return [
            'success'     => true,
            'action'      => 'deactivated',
            'referenced'  => true,
            'ref_count'   => $refCount,
            'message'     => "P&L Group '{$existing['pl_group_code']}' is referenced by {$refCount} Trial Balance mapping(s). It has been safely deactivated instead of physically deleted."
        ];
    }

    // Deactivate global master safely
    $upd = $globalPdo->prepare("UPDATE public.pl_group_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
    $upd->execute([':id' => $id]);

    logMasterAudit('DEACTIVATE_PL_GROUP', 'pl_group_master', $id, [
        'code' => $existing['pl_group_code']
    ], $existing, ['id' => $id, 'status' => 'Inactive']);

    return [
        'success'    => true,
        'action'     => 'deactivated',
        'referenced' => false,
        'message'    => "P&L Group '{$existing['pl_group_code']}' deactivated successfully."
    ];
}

function executeBulkMasterSave(
    PDO $custPdo,
    array $rows,
    array $userContext,
    callable $codeExtractor,
    callable $saver,
    string $codeLabel,
    string $spPrefix
): array {
    ensureMasterManagementTablesExist($custPdo);
    $results = [];
    $successCount = 0;
    $failureCount = 0;
    $seenCodes = [];

    $custPdo->beginTransaction();
    try {
        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 1;
            $code = $codeExtractor($row);

            // Intra-batch duplicate detection
            if ($code !== '' && isset($seenCodes[$code])) {
                $failureCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'status'  => 'FAILED',
                    'message' => "Duplicate {$codeLabel} '{$code}' encountered within the same upload batch (first seen at row {$seenCodes[$code]})."
                ];
                continue;
            }

            $spName = $spPrefix . '_' . (int)$idx;
            try {
                $custPdo->exec("SAVEPOINT {$spName}");
                $saveRes = $saver($custPdo, $row, $userContext);
                $custPdo->exec("RELEASE SAVEPOINT {$spName}");
                $seenCodes[$code] = $rowNum;
                $successCount++;
                $results[] = [
                    'row'               => $rowNum,
                    'code'              => $code,
                    'id'                => $saveRes['id'],
                    'status'            => 'SUCCESS',
                    'action'            => $saveRes['action'],
                    'affected_mappings' => (int)($saveRes['affected_mappings'] ?? 0),
                    'warning'           => $saveRes['warning'] ?? null,
                    'message'           => $saveRes['message']
                ];
            } catch (Throwable $re) {
                if ($custPdo->inTransaction()) {
                    try {
                        $custPdo->exec("ROLLBACK TO SAVEPOINT {$spName}");
                        $custPdo->exec("RELEASE SAVEPOINT {$spName}");
                    } catch (Throwable $spEx) {
                        // Savepoint not established or transaction aborted
                    }
                }
                $failureCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'status'  => 'FAILED',
                    'message' => $re->getMessage()
                ];
            }
        }

        $custPdo->commit();
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw new RuntimeException("Batch transaction failed: " . $e->getMessage());
    }

    return [
        'total_rows'    => count($rows),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results
    ];
}

function bulkSavePlGroups(PDO $custPdo, array $rows, array $userContext): array {
    return executeBulkMasterSave(
        $custPdo,
        $rows,
        $userContext,
        fn(array $row): string => strtoupper(trim((string)($row['pl_group_code'] ?? ''))),
        'savePlGroup',
        'P&L Group Code',
        'sp_pl_row'
    );
}

function bulkDeletePlGroups(PDO $custPdo, array $ids, array $userContext): array {
    $results = [];
    $successCount = 0;
    $failureCount = 0;

    foreach ($ids as $id) {
        $id = (int)$id;
        try {
            $delRes = deletePlGroup($custPdo, $id, $userContext);
            $successCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'SUCCESS',
                'action'  => $delRes['action'],
                'message' => $delRes['message']
            ];
        } catch (Throwable $e) {
            $failureCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'FAILED',
                'message' => $e->getMessage()
            ];
        }
    }

    return [
        'total'         => count($ids),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results
    ];
}

/* =========================================================================
   B. COST CENTER MASTER (Primary Global DB)
   ========================================================================= */

function listCostCenters(PDO $globalPdo, array $filters = []): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $schema = getCostCenterSchemaInfo($globalPdo);
    $cols = $schema['cols'];

    $search = trim((string)($filters['search'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $department = trim((string)($filters['department'] ?? ''));
    $ccType = trim((string)($filters['cc_type'] ?? ''));
    $rawSortBy = strtolower($filters['sort_by'] ?? '');
    $sortMap = [
        'id'               => 'id',
        'cc_code'          => $schema['code_expr'],
        'cost_center_code' => $schema['code_expr'],
        'cc_name'          => $schema['name_expr'],
        'cost_center_name' => $schema['name_expr'],
        'department'       => isset($cols['department']) ? 'department' : $schema['code_expr'],
        'description'      => isset($cols['description']) ? 'description' : $schema['code_expr'],
        'status'           => $schema['status_expr'],
        'created_at'       => isset($cols['created_at']) ? 'created_at' : 'id',
    ];
    $sortByExpr = $sortMap[$rawSortBy] ?? $schema['code_expr'];
    $sortDir = strtoupper($filters['sort_dir'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = [$schema['scope_where']];
    $params = [];

    if ($search !== '') {
        $searchParts = [];
        foreach (['cc_code', 'cost_center_code', 'cc_name', 'cost_center_name', 'name', 'department', 'description'] as $sc) {
            if (isset($cols[$sc])) {
                $searchParts[] = "{$sc} ILIKE :search";
            }
        }
        if (!empty($searchParts)) {
            $where[] = '(' . implode(' OR ', $searchParts) . ')';
            $params[':search'] = "%{$search}%";
        }
    }

    if ($status !== '' && strtoupper($status) !== 'ALL') {
        $where[] = "UPPER({$schema['status_expr']}) = UPPER(:status)";
        $params[':status'] = $status;
    }

    if ($department !== '' && isset($cols['department'])) {
        $where[] = "LOWER(department) = LOWER(:dept)";
        $params[':dept'] = $department;
    }

    if ($ccType !== '' && isset($cols['cc_type'])) {
        $where[] = "LOWER(cc_type) = LOWER(:cctype)";
        $params[':cctype'] = $ccType;
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $globalPdo->prepare("SELECT COUNT(*) FROM public.cost_center_master WHERE {$whereSql}");
    $cntStmt->execute($params);
    $totalRecords = (int)$cntStmt->fetchColumn();

    $selCompany = isset($cols['company_code']) ? 'company_code' : "'GLOBAL' AS company_code";
    $selCustomer = isset($cols['customer_code']) ? 'customer_code' : 'NULL::varchar AS customer_code';
    $selDiv = isset($cols['division_code']) ? 'division_code' : 'NULL::varchar AS division_code';
    $selLoc = isset($cols['location_code']) ? 'location_code' : 'NULL::varchar AS location_code';
    $selDept = isset($cols['department']) ? 'department' : 'NULL::varchar AS department';
    $selCcType = isset($cols['cc_type']) ? 'cc_type' : "'Production'::varchar AS cc_type";
    $selIsProd = isset($cols['is_production']) ? 'is_production' : '1 AS is_production';
    $selCap = isset($cols['shift_capacity_hrs_per_month'])
        ? 'COALESCE(shift_capacity_hrs_per_month, 0)'
        : (isset($cols['shift_capacity_hrs_month']) ? 'COALESCE(shift_capacity_hrs_month, 0)' : '0');
    $selDesc = isset($cols['description']) ? 'description' : "''::text AS description";
    $selEffFrom = isset($cols['effective_from']) ? 'effective_from' : 'CURRENT_DATE AS effective_from';
    $selEffTo = isset($cols['effective_to']) ? 'effective_to' : 'NULL::date AS effective_to';
    $selDispOrder = isset($cols['display_order']) ? 'display_order' : '0 AS display_order';
    $selCreatedAt = isset($cols['created_at']) ? 'created_at' : 'CURRENT_TIMESTAMP AS created_at';
    $selCreatedBy = isset($cols['created_by']) ? 'created_by' : 'NULL::bigint AS created_by';
    $selUpdatedAt = isset($cols['updated_at']) ? 'updated_at' : ($selCreatedAt === 'created_at' ? 'created_at AS updated_at' : 'CURRENT_TIMESTAMP AS updated_at');
    $selUpdatedBy = isset($cols['updated_by']) ? 'updated_by' : 'NULL::bigint AS updated_by';

    $sql = "
        SELECT id, {$selCustomer}, {$selCompany}, {$selDiv}, {$selLoc},
               {$schema['code_expr']} AS cc_code,
               {$schema['code_expr']} AS cost_center_code,
               {$schema['name_expr']} AS cc_name,
               {$schema['name_expr']} AS cost_center_name,
               {$selDept}, {$selCcType}, {$selIsProd},
               {$selCap} AS shift_capacity_hrs_per_month,
               {$selDesc}, {$selEffFrom}, {$selEffTo}, {$selDispOrder},
               {$schema['status_expr']} AS status,
               {$selCreatedAt}, {$selCreatedBy}, {$selUpdatedAt}, {$selUpdatedBy}
        FROM public.cost_center_master
        WHERE {$whereSql}
        ORDER BY {$sortByExpr} {$sortDir}, id ASC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmt = $globalPdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'records'       => $records,
        'total_records' => $totalRecords,
        'page'          => $page,
        'limit'         => $limit,
        'total_pages'   => ceil($totalRecords / $limit) ?: 1
    ];
}

function getCostCenter(PDO $globalPdo, int $id, string $companyCode = ''): ?array {
    ensureGlobalMasterTablesExist($globalPdo);
    $schema = getCostCenterSchemaInfo($globalPdo);
    $cols = $schema['cols'];

    $selCompany = isset($cols['company_code']) ? 'company_code' : "'GLOBAL' AS company_code";
    $selCustomer = isset($cols['customer_code']) ? 'customer_code' : 'NULL::varchar AS customer_code';
    $selDiv = isset($cols['division_code']) ? 'division_code' : 'NULL::varchar AS division_code';
    $selLoc = isset($cols['location_code']) ? 'location_code' : 'NULL::varchar AS location_code';
    $selDept = isset($cols['department']) ? 'department' : 'NULL::varchar AS department';
    $selCcType = isset($cols['cc_type']) ? 'cc_type' : "'Production'::varchar AS cc_type";
    $selIsProd = isset($cols['is_production']) ? 'is_production' : '1 AS is_production';
    $selCap = isset($cols['shift_capacity_hrs_per_month'])
        ? 'COALESCE(shift_capacity_hrs_per_month, 0)'
        : (isset($cols['shift_capacity_hrs_month']) ? 'COALESCE(shift_capacity_hrs_month, 0)' : '0');
    $selDesc = isset($cols['description']) ? 'description' : "''::text AS description";
    $selEffFrom = isset($cols['effective_from']) ? 'effective_from' : 'CURRENT_DATE AS effective_from';
    $selEffTo = isset($cols['effective_to']) ? 'effective_to' : 'NULL::date AS effective_to';
    $selDispOrder = isset($cols['display_order']) ? 'display_order' : '0 AS display_order';
    $selCreatedAt = isset($cols['created_at']) ? 'created_at' : 'CURRENT_TIMESTAMP AS created_at';
    $selCreatedBy = isset($cols['created_by']) ? 'created_by' : 'NULL::bigint AS created_by';
    $selUpdatedAt = isset($cols['updated_at']) ? 'updated_at' : 'CURRENT_TIMESTAMP AS updated_at';
    $selUpdatedBy = isset($cols['updated_by']) ? 'updated_by' : 'NULL::bigint AS updated_by';

    $sql = "SELECT id, {$selCustomer}, {$selCompany}, {$selDiv}, {$selLoc},
                   {$schema['code_expr']} AS cc_code,
                   {$schema['code_expr']} AS cost_center_code,
                   {$schema['name_expr']} AS cc_name,
                   {$schema['name_expr']} AS cost_center_name,
                   {$selDept}, {$selCcType}, {$selIsProd},
                   {$selCap} AS shift_capacity_hrs_per_month,
                   {$selDesc}, {$selEffFrom}, {$selEffTo}, {$selDispOrder},
                   {$schema['status_expr']} AS status,
                   {$selCreatedAt}, {$selCreatedBy}, {$selUpdatedAt}, {$selUpdatedBy}
            FROM public.cost_center_master
            WHERE id = :id AND {$schema['scope_where']}";
    $stmt = $globalPdo->prepare($sql);
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function saveCostCenter(PDO $globalPdo, array $data, array $userContext): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $schema = getCostCenterSchemaInfo($globalPdo);
    $cols = $schema['cols'];

    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
    }
    $customerCode = trim((string)($data['customer_code'] ?? $userContext['customer_code'] ?? ''));
    $divisionCode = trim((string)($data['division_code'] ?? $userContext['division_code'] ?? ''));
    $locationCode = trim((string)($data['location_code'] ?? $userContext['location_code'] ?? ''));
    $code = strtoupper(trim((string)($data['cc_code'] ?? $data['cost_center_code'] ?? '')));
    $name = trim((string)($data['cc_name'] ?? $data['cost_center_name'] ?? $data['name'] ?? ''));
    $department = trim((string)($data['department'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $rawStatus = trim((string)($data['status'] ?? ''));
    $status = $rawStatus === '' ? 'Active' : ucfirst(strtolower($rawStatus));
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($code === '') {
        throw new InvalidArgumentException("Cost Center Code cannot be empty.");
    }
    if (mb_strlen($code) > 100) {
        throw new InvalidArgumentException("Cost Center Code cannot exceed 100 characters.");
    }
    if ($name === '') {
        throw new InvalidArgumentException("Cost Center Name cannot be empty.");
    }
    if (mb_strlen($name) > 255) {
        throw new InvalidArgumentException("Cost Center Name cannot exceed 255 characters.");
    }
    if (mb_strlen($department) > 100) {
        throw new InvalidArgumentException("Department cannot exceed 100 characters.");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    if (array_key_exists('shift_capacity_hrs_per_month', $data) && $data['shift_capacity_hrs_per_month'] !== '' && $data['shift_capacity_hrs_per_month'] !== null) {
        if (!is_numeric($data['shift_capacity_hrs_per_month']) || (float)$data['shift_capacity_hrs_per_month'] < 0) {
            throw new InvalidArgumentException("Shift capacity hours per month must be a non-negative number.");
        }
    }

    $existing = null;
    if ($id !== null) {
        $existing = getCostCenter($globalPdo, $id);
        if (!$existing) {
            throw new RuntimeException("Cost Center record ID {$id} not found.");
        }
    }

    $ccType = array_key_exists('cc_type', $data) && trim((string)$data['cc_type']) !== ''
        ? trim((string)$data['cc_type'])
        : ($existing['cc_type'] ?? 'Production');
    $isProd = isset($data['is_production']) && $data['is_production'] !== ''
        ? (int)$data['is_production']
        : (int)($existing['is_production'] ?? 1);
    $capacity = (isset($data['shift_capacity_hrs_per_month']) && $data['shift_capacity_hrs_per_month'] !== '' && $data['shift_capacity_hrs_per_month'] !== null)
        ? (float)$data['shift_capacity_hrs_per_month']
        : (float)($existing['shift_capacity_hrs_per_month'] ?? 0.0);
    $effectiveFrom = !empty($data['effective_from'])
        ? $data['effective_from']
        : ($existing['effective_from'] ?? date('Y-m-d'));
    $effectiveTo = array_key_exists('effective_to', $data)
        ? (!empty($data['effective_to']) ? $data['effective_to'] : null)
        : ($existing['effective_to'] ?? null);
    $displayOrder = isset($data['display_order']) && $data['display_order'] !== ''
        ? (int)$data['display_order']
        : (int)($existing['display_order'] ?? 0);

    // Global Duplicate Check among shared global cost centers
    $dupSql = "SELECT id FROM public.cost_center_master WHERE {$schema['scope_where']} AND UPPER({$schema['code_expr']}) = UPPER(:code)";
    $dupParams = [':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $globalPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("Cost Center Code '{$code}' already exists in global masters.");
    }

    $isActiveVal = ($status === 'Active');
    $fields = [];
    if (isset($cols['customer_code'])) $fields['customer_code'] = ($customerCode !== '' ? $customerCode : null);
    if (isset($cols['company_code'])) $fields['company_code'] = $companyCode;
    if (isset($cols['division_code'])) $fields['division_code'] = ($divisionCode !== '' ? $divisionCode : null);
    if (isset($cols['location_code'])) $fields['location_code'] = ($locationCode !== '' ? $locationCode : null);
    if (isset($cols['cc_code'])) $fields['cc_code'] = $code;
    if (isset($cols['cost_center_code'])) $fields['cost_center_code'] = $code;
    if (isset($cols['cc_name'])) $fields['cc_name'] = $name;
    if (isset($cols['cost_center_name'])) $fields['cost_center_name'] = $name;
    if (isset($cols['name'])) $fields['name'] = $name;
    if (isset($cols['department'])) $fields['department'] = $department;
    if (isset($cols['cc_type'])) $fields['cc_type'] = $ccType;
    if (isset($cols['is_production'])) $fields['is_production'] = $isProd;
    if (isset($cols['shift_capacity_hrs_per_month'])) $fields['shift_capacity_hrs_per_month'] = $capacity;
    if (isset($cols['shift_capacity_hrs_month'])) $fields['shift_capacity_hrs_month'] = $capacity;
    if (isset($cols['description'])) $fields['description'] = $desc;
    if (isset($cols['cost_basis_code'])) $fields['cost_basis_code'] = $code;
    if (isset($cols['effective_from'])) $fields['effective_from'] = $effectiveFrom;
    if (isset($cols['effective_to'])) $fields['effective_to'] = $effectiveTo;
    if (isset($cols['display_order'])) $fields['display_order'] = $displayOrder;
    if (isset($cols['status'])) $fields['status'] = $status;
    if (isset($cols['is_active'])) {
        $fields['is_active'] = ($cols['is_active'] === 'boolean') ? ($isActiveVal ? 'true' : 'false') : ($isActiveVal ? 1 : 0);
    }

    if ($id === null) {
        if (isset($cols['plant_id'])) $fields['plant_id'] = null;
        if (isset($cols['created_by'])) $fields['created_by'] = ($userId > 0 ? $userId : null);
        if (isset($cols['modified_by'])) $fields['modified_by'] = ($userId > 0 ? $userId : null);
        if (isset($cols['updated_by'])) $fields['updated_by'] = ($userId > 0 ? $userId : null);

        $colNames = array_keys($fields);
        $placeholders = array_map(fn($c) => ":{$c}", $colNames);
        $params = [];
        foreach ($fields as $c => $v) {
            $params[":{$c}"] = $v;
        }
        $extraCols = [];
        $extraVals = [];
        if (isset($cols['created_at'])) { $extraCols[] = 'created_at'; $extraVals[] = 'CURRENT_TIMESTAMP'; }
        if (isset($cols['modified_at'])) { $extraCols[] = 'modified_at'; $extraVals[] = 'CURRENT_TIMESTAMP'; }
        if (isset($cols['updated_at'])) { $extraCols[] = 'updated_at'; $extraVals[] = 'CURRENT_TIMESTAMP'; }

        $allCols = array_merge($colNames, $extraCols);
        $allVals = array_merge($placeholders, $extraVals);

        $stmt = $globalPdo->prepare("
            INSERT INTO public.cost_center_master (" . implode(', ', $allCols) . ")
            VALUES (" . implode(', ', $allVals) . ")
            RETURNING id
        ");
        $stmt->execute($params);
        $newId = (int)$stmt->fetchColumn();

        logMasterAudit('CREATE_COST_CENTER', 'cost_center_master', $newId, [
            'cc_code'    => $code,
            'cc_name'    => $name,
            'department' => $department,
            'scope'      => 'GLOBAL'
        ], null, ['id' => $newId, 'cc_code' => $code, 'cc_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "Cost Center '{$code}' created successfully."];
    } else {
        if (isset($cols['modified_by'])) $fields['modified_by'] = ($userId > 0 ? $userId : null);
        if (isset($cols['updated_by'])) $fields['updated_by'] = ($userId > 0 ? $userId : null);

        $setClauses = [];
        $params = [':id' => $id];
        foreach ($fields as $c => $v) {
            $setClauses[] = "{$c} = :{$c}";
            $params[":{$c}"] = $v;
        }
        if (isset($cols['modified_at'])) $setClauses[] = "modified_at = CURRENT_TIMESTAMP";
        if (isset($cols['updated_at'])) $setClauses[] = "updated_at = CURRENT_TIMESTAMP";

        $stmt = $globalPdo->prepare("
            UPDATE public.cost_center_master
            SET " . implode(', ', $setClauses) . "
            WHERE id = :id AND {$schema['scope_where']}
        ");
        $stmt->execute($params);

        logMasterAudit('UPDATE_COST_CENTER', 'cost_center_master', $id, [
            'cc_code' => $code,
            'scope'   => 'GLOBAL'
        ], $existing, ['id' => $id, 'cc_code' => $code, 'cc_name' => $name, 'status' => $status]);

        $affected = 0; $warning = null;
        if (strcasecmp((string)($existing['status'] ?? 'Active'), 'Active') === 0 && strcasecmp($status, 'Inactive') === 0) {
            $affected = countMasterReferencesAcrossCustomers($globalPdo, 'cost_center_id', $id, $userContext, $code);
            if ($affected > 0) {
                $warning = "Warning: Cost Center '{$code}' is currently referenced by {$affected} active Trial Balance / costing mapping(s). Existing mappings are preserved for audit; replace them in Trial Balance Mapping.";
            }
        }

        return [
            'success'           => true,
            'id'                => $id,
            'action'            => 'updated',
            'affected_mappings' => $affected,
            'warning'           => $warning,
            'message'           => $warning ?: "Cost Center '{$code}' updated successfully."
        ];
    }
}

function deleteCostCenter(PDO $globalPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $schema = getCostCenterSchemaInfo($globalPdo);
    $cols = $schema['cols'];
    $userId = (int)($userContext['user_id'] ?? 0);

    $existing = getCostCenter($globalPdo, $id);
    if (!$existing) {
        throw new RuntimeException("Cost Center record ID {$id} not found.");
    }

    $ccCode = $existing['cc_code'];
    $totalRefs = countMasterReferencesAcrossCustomers($globalPdo, 'cost_center_id', $id, $userContext, $ccCode);

    $setParts = [];
    $params = [':id' => $id];
    if (isset($cols['status'])) {
        $setParts[] = "status = 'Inactive'";
    }
    if (isset($cols['is_active'])) {
        $setParts[] = ($cols['is_active'] === 'boolean') ? "is_active = FALSE" : "is_active = 0";
    }
    if (isset($cols['updated_at'])) $setParts[] = "updated_at = CURRENT_TIMESTAMP";
    if (isset($cols['modified_at'])) $setParts[] = "modified_at = CURRENT_TIMESTAMP";
    if (isset($cols['updated_by'])) { $setParts[] = "updated_by = :uid"; $params[':uid'] = $userId > 0 ? $userId : null; }
    if (isset($cols['modified_by'])) { $setParts[] = "modified_by = :uid"; $params[':uid'] = $userId > 0 ? $userId : null; }

    $upd = $globalPdo->prepare("
        UPDATE public.cost_center_master
        SET " . implode(', ', $setParts) . "
        WHERE id = :id AND {$schema['scope_where']}
    ");
    $upd->execute($params);

    if ($totalRefs > 0 && !$forceDeactivate) {
        logMasterAudit('DEACTIVATE_COST_CENTER', 'cost_center_master', $id, [
            'reason' => "Referenced by {$totalRefs} customer record(s). Safely deactivated.",
            'code'   => $ccCode
        ], $existing, ['id' => $id, 'status' => 'Inactive']);

        return [
            'success'     => true,
            'action'      => 'deactivated',
            'referenced'  => true,
            'ref_count'   => $totalRefs,
            'message'     => "Cost Center '{$ccCode}' is referenced by {$totalRefs} record(s). It has been safely deactivated instead of physically deleted."
        ];
    }

    logMasterAudit('DEACTIVATE_COST_CENTER', 'cost_center_master', $id, ['code' => $ccCode], $existing, ['id' => $id, 'status' => 'Inactive']);

    return [
        'success'    => true,
        'action'     => 'deactivated',
        'referenced' => false,
        'message'    => "Cost Center '{$ccCode}' deactivated successfully."
    ];
}

function bulkSaveCostCenters(PDO $custPdo, array $rows, array $userContext): array {
    return executeBulkMasterSave(
        $custPdo,
        $rows,
        $userContext,
        fn(array $row): string => strtoupper(trim((string)($row['cc_code'] ?? $row['cost_center_code'] ?? ''))),
        'saveCostCenter',
        'Cost Center Code',
        'sp_cc_row'
    );
}

function bulkDeleteCostCenters(PDO $custPdo, array $ids, array $userContext): array {
    $results = [];
    $successCount = 0;
    $failureCount = 0;

    foreach ($ids as $id) {
        $id = (int)$id;
        try {
            $delRes = deleteCostCenter($custPdo, $id, $userContext);
            $successCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'SUCCESS',
                'action'  => $delRes['action'],
                'message' => $delRes['message']
            ];
        } catch (Throwable $e) {
            $failureCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'FAILED',
                'message' => $e->getMessage()
            ];
        }
    }

    return [
        'total'         => count($ids),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results
    ];
}

/* =========================================================================
   C. NATURE OF EXPENSE MASTER (Primary Global DB)
   ========================================================================= */

function listNatureOfExpenses(PDO $globalPdo, array $filters = []): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $search = trim((string)($filters['search'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $nature = trim((string)($filters['nature_of_expense'] ?? ''));
    $category = trim((string)($filters['expense_category'] ?? ''));
    $sortBy = in_array(strtolower($filters['sort_by'] ?? ''), ['id', 'expense_code', 'nature_of_expense', 'expense_category', 'status', 'created_at'])
        ? strtolower($filters['sort_by']) : 'expense_code';
    $sortDir = strtoupper($filters['sort_dir'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = ["1=1"];
    $params = [];

    if ($search !== '') {
        $where[] = "(expense_code ILIKE :search OR nature_of_expense ILIKE :search OR expense_category ILIKE :search OR description ILIKE :search)";
        $params[':search'] = "%{$search}%";
    }

    if ($status !== '' && strtoupper($status) !== 'ALL') {
        $where[] = "UPPER(status) = UPPER(:status)";
        $params[':status'] = $status;
    }

    if ($nature !== '') {
        $where[] = "LOWER(nature_of_expense) = LOWER(:nature)";
        $params[':nature'] = $nature;
    }

    if ($category !== '') {
        $where[] = "LOWER(expense_category) = LOWER(:cat)";
        $params[':cat'] = $category;
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $globalPdo->prepare("SELECT COUNT(*) FROM public.nature_of_expense_master WHERE {$whereSql}");
    $cntStmt->execute($params);
    $totalRecords = (int)$cntStmt->fetchColumn();

    $sql = "
        SELECT id, customer_code, company_code, division_code, location_code,
               expense_code, nature_of_expense, expense_category, description,
               display_order, status, created_at, created_by, updated_at, updated_by
        FROM public.nature_of_expense_master
        WHERE {$whereSql}
        ORDER BY {$sortBy} {$sortDir}, id ASC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmt = $globalPdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'records'       => $records,
        'total_records' => $totalRecords,
        'page'          => $page,
        'limit'         => $limit,
        'total_pages'   => ceil($totalRecords / $limit) ?: 1
    ];
}

function getNatureOfExpense(PDO $globalPdo, int $id, string $companyCode = ''): ?array {
    ensureGlobalMasterTablesExist($globalPdo);
    $stmt = $globalPdo->prepare("SELECT * FROM public.nature_of_expense_master WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function saveNatureOfExpense(PDO $globalPdo, array $data, array $userContext): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
    }
    $code = strtoupper(trim((string)($data['expense_code'] ?? '')));
    $nature = trim((string)($data['nature_of_expense'] ?? ''));
    $category = trim((string)($data['expense_category'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $rawStatus = trim((string)($data['status'] ?? ''));
    $status = $rawStatus === '' ? 'Active' : ucfirst(strtolower($rawStatus));
    $displayOrder = (int)($data['display_order'] ?? 0);
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($code === '') {
        throw new InvalidArgumentException("Expense Code cannot be empty.");
    }
    if ($nature === '') {
        throw new InvalidArgumentException("Nature of Expense cannot be empty (e.g. 'Variable', 'Fixed', 'Semi-Variable').");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    // Global Duplicate Check
    $dupSql = "SELECT id FROM public.nature_of_expense_master WHERE UPPER(expense_code) = UPPER(:code)";
    $dupParams = [':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $globalPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("Expense Code '{$code}' already exists in global masters.");
    }

    if ($id === null) {
        $stmt = $globalPdo->prepare("
            INSERT INTO public.nature_of_expense_master (
                company_code, expense_code, nature_of_expense, expense_category, description,
                display_order, status, created_by, updated_by, created_at, updated_at
            ) VALUES (
                :comp, :code, :nature, :cat, :desc, :dord, :status, :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            ) RETURNING id
        ");
        $stmt->execute([
            ':comp'   => $companyCode,
            ':code'   => $code,
            ':nature' => $nature,
            ':cat'    => $category,
            ':desc'   => $desc,
            ':dord'   => $displayOrder,
            ':status' => $status,
            ':uid'    => $userId > 0 ? $userId : null
        ]);
        $newId = (int)$stmt->fetchColumn();

        logMasterAudit('CREATE_NATURE_OF_EXPENSE', 'nature_of_expense_master', $newId, [
            'expense_code'      => $code,
            'nature_of_expense' => $nature,
            'category'          => $category,
            'scope'             => 'GLOBAL'
        ], null, ['id' => $newId, 'expense_code' => $code, 'nature_of_expense' => $nature, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "Nature of Expense '{$code}' created successfully."];
    } else {
        $existing = getNatureOfExpense($globalPdo, $id);
        if (!$existing) {
            throw new RuntimeException("Nature of Expense record ID {$id} not found.");
        }

        $stmt = $globalPdo->prepare("
            UPDATE public.nature_of_expense_master
            SET expense_code      = :code,
                nature_of_expense = :nature,
                expense_category  = :cat,
                description       = :desc,
                display_order     = :dord,
                status            = :status,
                updated_by        = :uid,
                updated_at        = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $stmt->execute([
            ':code'   => $code,
            ':nature' => $nature,
            ':cat'    => $category,
            ':desc'   => $desc,
            ':dord'   => $displayOrder,
            ':status' => $status,
            ':uid'    => $userId > 0 ? $userId : null,
            ':id'     => $id
        ]);

        logMasterAudit('UPDATE_NATURE_OF_EXPENSE', 'nature_of_expense_master', $id, [
            'expense_code' => $code,
            'scope'        => 'GLOBAL'
        ], $existing, ['id' => $id, 'expense_code' => $code, 'nature_of_expense' => $nature, 'status' => $status]);

        $affected = 0; $warning = null;
        if (strcasecmp((string)($existing['status'] ?? 'Active'), 'Active') === 0 && strcasecmp($status, 'Inactive') === 0) {
            $affected = countMasterReferencesAcrossCustomers($globalPdo, 'expense_id', $id, $userContext);
            if ($affected > 0) {
                $warning = "Warning: Nature of Expense '{$code}' is currently referenced by {$affected} active Trial Balance mapping(s). Existing mappings remain preserved; review and replace them in Trial Balance Mapping.";
            }
        }

        return [
            'success'           => true,
            'id'                => $id,
            'action'            => 'updated',
            'affected_mappings' => $affected,
            'warning'           => $warning,
            'message'           => $warning ?: "Nature of Expense '{$code}' updated successfully."
        ];
    }
}

function deleteNatureOfExpense(PDO $globalPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $existing = getNatureOfExpense($globalPdo, $id);
    if (!$existing) {
        throw new RuntimeException("Nature of Expense record ID {$id} not found.");
    }

    $refCount = countMasterReferencesAcrossCustomers($globalPdo, 'expense_id', $id, $userContext);

    if ($refCount > 0 && !$forceDeactivate) {
        $upd = $globalPdo->prepare("UPDATE public.nature_of_expense_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $upd->execute([':id' => $id]);

        logMasterAudit('DEACTIVATE_NATURE_OF_EXPENSE', 'nature_of_expense_master', $id, [
            'reason' => "Referenced by {$refCount} active Trial Balance mapping(s) across customer DBs. Safely deactivated.",
            'code'   => $existing['expense_code']
        ], $existing, ['id' => $id, 'status' => 'Inactive']);

        return [
            'success'     => true,
            'action'      => 'deactivated',
            'referenced'  => true,
            'ref_count'   => $refCount,
            'message'     => "Nature of Expense '{$existing['expense_code']}' is referenced by {$refCount} Trial Balance mapping(s). It has been safely deactivated instead of physically deleted."
        ];
    }

    $upd = $globalPdo->prepare("UPDATE public.nature_of_expense_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
    $upd->execute([':id' => $id]);

    logMasterAudit('DEACTIVATE_NATURE_OF_EXPENSE', 'nature_of_expense_master', $id, ['code' => $existing['expense_code']], $existing, ['id' => $id, 'status' => 'Inactive']);

    return [
        'success'    => true,
        'action'     => 'deactivated',
        'referenced' => false,
        'message'    => "Nature of Expense '{$existing['expense_code']}' deactivated successfully."
    ];
}

function bulkSaveNatureOfExpenses(PDO $custPdo, array $rows, array $userContext): array {
    return executeBulkMasterSave(
        $custPdo,
        $rows,
        $userContext,
        fn(array $row): string => strtoupper(trim((string)($row['expense_code'] ?? ''))),
        'saveNatureOfExpense',
        'Expense Code',
        'sp_noe_row'
    );
}

function bulkDeleteNatureOfExpenses(PDO $custPdo, array $ids, array $userContext): array {
    $results = [];
    $successCount = 0;
    $failureCount = 0;

    foreach ($ids as $id) {
        $id = (int)$id;
        try {
            $delRes = deleteNatureOfExpense($custPdo, $id, $userContext);
            $successCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'SUCCESS',
                'action'  => $delRes['action'],
                'message' => $delRes['message']
            ];
        } catch (Throwable $e) {
            $failureCount++;
            $results[] = [
                'id'      => $id,
                'status'  => 'FAILED',
                'message' => $e->getMessage()
            ];
        }
    }

    return [
        'total'         => count($ids),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results
    ];
}

/* =========================================================================
   D. TRIAL BALANCE MULTI-GRANULARITY MAPPING INTEGRATION
   Masters: Primary Global DB | Trial Balance & Mappings: Dedicated Customer DB
   ========================================================================= */

/**
 * Fetches indexed global master lookup maps for enriching customer mapping rows.
 * Keys each table by ID using the Primary Global Database connection.
 */
function fetchGlobalMasterLookupMaps(?PDO $globalPdo = null): array {
    $globalPdo = $globalPdo ?? getDbConnection();
    ensureGlobalMasterTablesExist($globalPdo);
    $ccSchema = getCostCenterSchemaInfo($globalPdo);
    $ccCols = $ccSchema['cols'];

    $plById = [];
    foreach ($globalPdo->query("SELECT id, pl_group_code, pl_group_name, status FROM public.pl_group_master")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $plById[(int)$r['id']] = $r;
    }

    $ccById = [];
    foreach ($globalPdo->query("
        SELECT id,
               {$ccSchema['code_expr']} AS cc_code,
               {$ccSchema['name_expr']} AS cc_name,
               {$ccSchema['status_expr']} AS status,
               " . (isset($ccCols['department']) ? 'department' : 'NULL::varchar AS department') . ",
               " . (isset($ccCols['cc_type']) ? 'cc_type' : "'Production'::varchar AS cc_type") . "
        FROM public.cost_center_master
        WHERE {$ccSchema['scope_where']}
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ccById[(int)$r['id']] = $r;
    }

    $noeById = [];
    foreach ($globalPdo->query("SELECT id, expense_code, nature_of_expense, expense_category, status FROM public.nature_of_expense_master")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $noeById[(int)$r['id']] = $r;
    }

    return ['pl' => $plById, 'cc' => $ccById, 'noe' => $noeById];
}

/**
 * Returns Trial Balance mapping options (active shared global masters only).
 * Inactive masters are strictly prohibited from new mappings.
 */
function getMasterMappingOptions(?PDO $pdoUnusedOrGlobal = null, string $companyCode = ''): array {
    $globalPdo = getDbConnection();
    ensureGlobalMasterTablesExist($globalPdo);
    $ccSchema = getCostCenterSchemaInfo($globalPdo);
    $ccCols = $ccSchema['cols'];

    // Active P&L Groups (Global DB)
    $plStmt = $globalPdo->query("
        SELECT id, pl_group_code, pl_group_name, description
        FROM public.pl_group_master
        WHERE UPPER(status) = 'ACTIVE'
        ORDER BY display_order ASC, pl_group_name ASC, pl_group_code ASC
    ");
    $plGroups = $plStmt->fetchAll(PDO::FETCH_ASSOC);

    // Active Cost Centers (Global DB, shared plant_id IS NULL)
    $selDept = isset($ccCols['department']) ? 'department' : 'NULL::varchar AS department';
    $selCcType = isset($ccCols['cc_type']) ? 'cc_type' : "'Production'::varchar AS cc_type";
    $ccStmt = $globalPdo->query("
        SELECT id,
               {$ccSchema['code_expr']} AS cc_code,
               {$ccSchema['name_expr']} AS cc_name,
               {$selDept},
               {$selCcType}
        FROM public.cost_center_master
        WHERE {$ccSchema['scope_where']} AND ({$ccSchema['active_where']})
        ORDER BY {$ccSchema['code_expr']} ASC, id ASC
    ");
    $costCenters = $ccStmt->fetchAll(PDO::FETCH_ASSOC);

    // Active Nature of Expenses (Global DB)
    $noeStmt = $globalPdo->query("
        SELECT id, expense_code, nature_of_expense, expense_category
        FROM public.nature_of_expense_master
        WHERE UPPER(status) = 'ACTIVE'
        ORDER BY display_order ASC, expense_code ASC
    ");
    $expenses = $noeStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'company_code'       => $companyCode,
        'pl_groups'          => $plGroups,
        'cost_centers'       => $costCenters,
        'nature_of_expenses' => $expenses
    ];
}

/**
 * Normalizes a Schedule III schedule_type value to 'Balance Sheet' or 'Profit and Loss'.
 */
function normalizeScheduleIiiType(?string $type): string {
    $t = strtolower(trim((string)$type));
    if ($t === '') return '';
    if (str_contains($t, 'balance')) return 'Balance Sheet';
    if (str_contains($t, 'profit') || str_contains($t, 'loss') || $t === 'p&l' || $t === 'pl') {
        return 'Profit and Loss';
    }
    return trim((string)$type);
}

/**
 * Builds parent-child hierarchy paths and child counts for any tree master row list.
 */
function enrichHierarchyClassificationRows(array $rows): array {
    $byId = [];
    $childCount = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $byId[$id] = $r;
        $pid = !empty($r['parent_id']) ? (int)$r['parent_id'] : 0;
        if ($pid > 0) {
            $childCount[$pid] = ($childCount[$pid] ?? 0) + 1;
        }
    }

    foreach ($rows as &$r) {
        $id = (int)$r['id'];
        $pid = !empty($r['parent_id']) ? (int)$r['parent_id'] : null;
        $r['parent_code'] = ($pid && isset($byId[$pid])) ? $byId[$pid]['code'] : null;
        $r['parent_name'] = ($pid && isset($byId[$pid])) ? $byId[$pid]['name'] : null;
        $r['children_count'] = $childCount[$id] ?? 0;

        $crumbs = [];
        $curr = $r;
        $guard = 0;
        while ($curr && $guard < 12) {
            array_unshift($crumbs, $curr['name']);
            $cpid = !empty($curr['parent_id']) ? (int)$curr['parent_id'] : 0;
            $curr = ($cpid > 0 && isset($byId[$cpid])) ? $byId[$cpid] : null;
            $guard++;
        }
        $r['hierarchy_path'] = implode(' > ', $crumbs);
    }
    unset($r);

    return $rows;
}

/**
 * Fetches indexed Global-DB classification master maps (MIS, Schedule III, Costing Basis) from cost360-neon-local.
 * Accepts optional PDO for signature compatibility but always queries the Primary Global DB.
 */
function fetchGlobalClassificationLookupMaps(?PDO $pdoUnusedOrGlobal = null, string $companyCode = ''): array {
    $globalPdo = getDbConnection();
    ensureGlobalMasterTablesExist($globalPdo);

    $buildMap = static function (string $table, array $extraCols) use ($globalPdo, $companyCode): array {
        $cols = array_merge([
            'id', 'company_code', 'code', 'name', 'description', 'parent_id', 'level', 'display_order',
            'is_active', 'deleted_at'
        ], $extraCols);
        $colSql = implode(', ', $cols);
        $where = '1=1';
        $params = [];
        if ($companyCode !== '' && strtoupper($companyCode) !== 'ALL' && strtoupper($companyCode) !== 'GLOBAL') {
            $where = "(UPPER(company_code) IN ('GLOBAL', 'ALL', '') OR LOWER(company_code) = LOWER(:comp))";
            $params[':comp'] = $companyCode;
        }
        $stmt = $globalPdo->prepare("SELECT {$colSql} FROM public.{$table} WHERE {$where} ORDER BY display_order ASC, level ASC, code ASC, id ASC");
        $stmt->execute($params);
        $rows = enrichHierarchyClassificationRows($stmt->fetchAll(PDO::FETCH_ASSOC));
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int)$r['id']] = $r;
        }
        return $byId;
    };

    return [
        'mis'          => $buildMap('mis_master', ['mis_type', 'group_category', 'is_header', 'is_posting_allowed', 'normal_balance']),
        'schedule_iii' => $buildMap('schedule_iii_group_master', ['schedule_type', 'schedule_division', 'group_category', 'is_header', 'is_posting_allowed', 'normal_balance']),
        'costing_basis'=> $buildMap('costing_basis_master', ['cost_nature', 'cost_element', 'cost_behavior', 'functional_area', 'allocation_required', 'allocation_method', 'include_in_product_cost', 'include_in_cost_sheet'])
    ];
}

/**
 * Backward-compatible alias that now delegates directly to the Primary Global Database (cost360-neon-local).
 */
function fetchCustomerClassificationLookupMaps(?PDO $pdoUnused = null, string $companyCode = ''): array {
    return fetchGlobalClassificationLookupMaps(getDbConnection(), $companyCode);
}

/**
 * Returns all Six-Master mapping options centrally from Global DB (cost360-neon-local),
 * including hierarchical metadata and posting eligibility flags.
 */
function getSixMasterMappingOptions(?PDO $custPdoUnused = null, string $companyCode = '', bool $includeAllForFilter = false): array {
    $globalPdo  = getDbConnection();
    $globalOpts = getMasterMappingOptions($globalPdo, $companyCode);
    $clsMaps    = fetchGlobalClassificationLookupMaps($globalPdo, $companyCode);

    $filterList = static function (array $map, string $type) use ($includeAllForFilter): array {
        $out = [];
        foreach ($map as $r) {
            $isDeleted = !empty($r['deleted_at']);
            if ($isDeleted) {
                continue;
            }
            $isActive = !empty($r['is_active']);
            if (!$includeAllForFilter && !$isActive) {
                continue;
            }
            if ($type === 'mis' || $type === 'schedule_iii') {
                $isHeader = !empty($r['is_header']);
                $isPosting = !empty($r['is_posting_allowed']);
                $r['is_selectable'] = $isActive && !$isHeader && $isPosting;
            } else {
                $r['is_selectable'] = $isActive;
            }
            $r['status'] = $isActive ? 'Active' : 'Inactive';
            $out[] = $r;
        }
        return $out;
    };

    return array_merge($globalOpts, [
        'mis_groups'          => $filterList($clsMaps['mis'], 'mis'),
        'schedule_iii_groups' => $filterList($clsMaps['schedule_iii'], 'schedule_iii'),
        'costing_basis'       => $filterList($clsMaps['costing_basis'], 'costing_basis')
    ]);
}

/**
 * Validates Global classification master references (MIS, Schedule III, Costing Basis) in cost360-neon-local,
 * enforcing active status, soft-delete check, company scope (allowing shared GLOBAL records),
 * posting rules, and statement compatibility.
 */
function validateCustomerClassificationMasters(
    ?PDO $pdoUnusedOrGlobal,
    ?int $misId,
    ?int $sch3Id,
    ?int $cbId,
    array $tbClassification = [],
    string $companyCode = '',
    array $preloadedClsMaps = []
): array {
    $globalPdo = getDbConnection();
    $maps = !empty($preloadedClsMaps) ? $preloadedClsMaps : fetchGlobalClassificationLookupMaps($globalPdo, '');
    $cat = (string)($tbClassification['category'] ?? '');
    $isBs = str_starts_with($cat, 'Balance Sheet');
    $isRev = ($cat === 'Revenue / Income');
    $expectedSchType = (string)($tbClassification['expected_schedule_type'] ?? '');

    $isCompanyAllowed = static function (?string $rowComp) use ($companyCode): bool {
        if ($companyCode === '' || strtoupper($companyCode) === 'ALL') return true;
        $rc = strtoupper(trim((string)$rowComp));
        if ($rc === '' || $rc === 'GLOBAL' || $rc === 'ALL') return true;
        return strcasecmp($rc, $companyCode) === 0;
    };

    if ($misId !== null && $misId > 0) {
        $m = $maps['mis'][$misId] ?? null;
        if (!$m || !empty($m['deleted_at']) || empty($m['is_active'])) {
            throw new MasterValidationException("Specified Global MIS Group (ID {$misId}) is inactive, deleted, or does not exist.", 'mis_master_id');
        }
        if (!$isCompanyAllowed($m['company_code'] ?? '')) {
            throw new MasterValidationException("MIS Group '{$m['code']}' is restricted to a different company scope.", 'mis_master_id');
        }
        if (!empty($m['is_header']) || empty($m['is_posting_allowed'])) {
            throw new MasterValidationException("MIS Group '{$m['code']} — {$m['name']}' is a header/non-posting group. Account mapping requires a posting-level MIS Group.", 'mis_master_id');
        }
    }

    if ($sch3Id !== null && $sch3Id > 0) {
        $s = $maps['schedule_iii'][$sch3Id] ?? null;
        if (!$s || !empty($s['deleted_at']) || empty($s['is_active'])) {
            throw new MasterValidationException("Specified Global Schedule III Group (ID {$sch3Id}) is inactive, deleted, or does not exist.", 'schedule_iii_group_id');
        }
        if (!$isCompanyAllowed($s['company_code'] ?? '')) {
            throw new MasterValidationException("Schedule III Group '{$s['code']}' is restricted to a different company scope.", 'schedule_iii_group_id');
        }
        if (!empty($s['is_header']) || empty($s['is_posting_allowed'])) {
            throw new MasterValidationException("Schedule III Group '{$s['code']} — {$s['name']}' is a header/non-posting group. Select a posting-level Schedule III group.", 'schedule_iii_group_id');
        }
        $normType = normalizeScheduleIiiType((string)($s['schedule_type'] ?? ''));
        if ($expectedSchType !== '' && $normType !== '' && strcasecmp($expectedSchType, $normType) !== 0) {
            throw new MasterValidationException("Schedule III mismatch: Account category '{$cat}' requires '{$expectedSchType}', cannot map to '{$normType}' group '{$s['code']} — {$s['name']}'.", 'schedule_iii_group_id');
        }
    }

    if ($cbId !== null && $cbId > 0) {
        $cb = $maps['costing_basis'][$cbId] ?? null;
        if (!$cb || !empty($cb['deleted_at']) || empty($cb['is_active'])) {
            throw new MasterValidationException("Specified Global Costing Basis (ID {$cbId}) is inactive, deleted, or does not exist.", 'costing_basis_id');
        }
        if (!$isCompanyAllowed($cb['company_code'] ?? '')) {
            throw new MasterValidationException("Costing Basis '{$cb['code']}' is restricted to a different company scope.", 'costing_basis_id');
        }
        $allocReq = !empty($cb['allocation_required']);
        $allocMeth = trim((string)($cb['allocation_method'] ?? ''));
        if ($allocReq && ($allocMeth === '' || strcasecmp($allocMeth, 'Not applicable') === 0)) {
            throw new MasterValidationException("Costing Basis '{$cb['code']}' requires allocation but has no valid Allocation Method configured.", 'costing_basis_id');
        }
    }

    return [
        'mis'           => ($misId && isset($maps['mis'][$misId])) ? $maps['mis'][$misId] : null,
        'schedule_iii'  => ($sch3Id && isset($maps['schedule_iii'][$sch3Id])) ? $maps['schedule_iii'][$sch3Id] : null,
        'costing_basis' => ($cbId && isset($maps['costing_basis'][$cbId])) ? $maps['costing_basis'][$cbId] : null
    ];
}

/**
 * Helper to detect permission errors on customer tables (e.g. postgres-owned tables
 * missing SELECT/DML grants for cost360_dev) and wrap them with a clear diagnostic message.
 */
function wrapCustomerDbQueryException(Throwable $e, string $tableName): RuntimeException {
    $msg = $e->getMessage();
    if (str_contains($msg, '42501') || stripos($msg, 'permission denied') !== false) {
        return new RuntimeException(
            "Database permission denied on customer table 'public.{$tableName}' for configured DB user. " .
            "Ask your PostgreSQL administrator to grant privileges on customer schema tables (e.g. GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO cost360_dev).",
            0,
            $e
        );
    }
    return ($e instanceof RuntimeException) ? $e : new RuntimeException($msg, 0, $e);
}

/**
 * Inspects public.trial_balance columns cleanly without assuming optional upload metadata columns exist.
 */
function getTrialBalanceSchemaInfo(PDO $custPdo): array {
    static $cache = [];
    $hash = spl_object_hash($custPdo);
    if (isset($cache[$hash])) {
        return $cache[$hash];
    }
    $rows = $custPdo->query("
        SELECT a.attname AS column_name
        FROM pg_attribute a
        JOIN pg_class c ON a.attrelid = c.oid
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relname = 'trial_balance'
          AND a.attnum > 0 AND NOT a.attisdropped
    ")->fetchAll(PDO::FETCH_COLUMN);
    $map = array_fill_keys($rows, true);
    $cache[$hash] = $map;
    return $map;
}

/**
 * Resolves logical plant / sheet code from a Trial Balance row while keeping Conso distinct.
 */
function resolveTbRowPlantAndConso(array $tbRow): array {
    $sheet = trim((string)($tbRow['source_sheet_name'] ?? ''));
    $loc   = trim((string)($tbRow['location_code'] ?? ''));
    $genericSheets = ['', 'main sheet', 'sheet1', 'trial balance', '09.trial balance', '09_trial_balance', 'period'];

    $plant = '';
    if ($sheet !== '' && !in_array(strtolower($sheet), $genericSheets, true)) {
        $plant = $sheet;
    } elseif ($loc !== '') {
        $plant = $loc;
    } else {
        $plant = 'DEFAULT';
    }

    $isConso = (strcasecmp($plant, 'Conso') === 0 || strcasecmp($sheet, 'Conso') === 0 || strcasecmp($loc, 'Conso') === 0);
    if ($isConso) {
        $plant = 'Conso';
    } else {
        $plant = strtoupper($plant);
    }

    return ['plant_code' => $plant, 'is_conso' => $isConso];
}

/**
 * Detects non-posting section headers or total rows so they are never mixed into mappable accounts.
 */
function isTbNonPostingHeaderRow(array $tbRow): bool {
    $acc  = strtoupper(trim((string)($tbRow['acc_code'] ?? '')));
    $desc = trim((string)($tbRow['description'] ?? ($tbRow['account_description'] ?? '')));
    $status = strtoupper(trim((string)($tbRow['status'] ?? '')));

    if ($status === 'EXCLUDED' || $status === 'GROUP_HEADER') {
        return true;
    }
    if (preg_match('/^(TOTAL|SUBTOTAL|GRAND TOTAL)\b/i', $acc) || preg_match('/^(TOTAL|SUBTOTAL|GRAND TOTAL)\b/i', $desc)) {
        return true;
    }
    if ($desc === '' && preg_match('/^(BALANCE SHEET|EQUITY AND LIABILITIES|ASSETS|PROFIT\s*\/?\s*LOSS|INCOME|EXPENSE|REVENUE)/i', $acc)) {
        return true;
    }
    return false;
}

/**
 * Derives account accounting classification & mapping requirement flags from TB metadata.
 */
function classifyTbAccount(array $tbRow): array {
    $mk = static function (
        bool $isHdr,
        string $cat,
        bool $reqPl,
        bool $reqNoe,
        bool $reqCc,
        bool $reqMis,
        bool $reqSch3,
        ?string $expSchType,
        bool $reqCb
    ): array {
        return [
            'is_header'               => $isHdr,
            'category'                => $cat,
            'requires_pl_group'       => $reqPl,
            'requires_expense_nature' => $reqNoe,
            'requires_cost_center'    => $reqCc,
            'requires_mis_group'      => $reqMis,
            'requires_schedule_iii'   => $reqSch3,
            'expected_schedule_type'  => $expSchType,
            'requires_costing_basis'  => $reqCb,
        ];
    };

    if (isTbNonPostingHeaderRow($tbRow)) {
        return $mk(true, 'Non-Posting Header', false, false, false, false, false, null, false);
    }

    $grp  = strtoupper(trim((string)($tbRow['group_header'] ?? '')));
    $grpD = strtoupper(trim((string)($tbRow['group_header_description'] ?? '')));
    $desc = strtoupper(trim((string)($tbRow['description'] ?? ($tbRow['account_description'] ?? ''))));
    $acc  = strtoupper(trim((string)($tbRow['acc_code'] ?? '')));
    $text = trim($grp . ' ' . $grpD . ' ' . $desc . ' ' . $acc);

    $isBsEquity = preg_match('/\b(EQUITY|SHARE CAPITAL|RESERVE|SURPLUS|RETAINED EARNING|PARTNER CAPITAL)\b/i', $text);
    $isBsLiab   = preg_match('/\b(LIABILIT|PAYABLE|CREDITOR|BORROWING|LOAN|PROVISION|DUTIES|TAXES PAYABLE|GST PAYABLE|TDS PAYABLE|SUNDRY CREDITOR)\b/i', $text);
    $isBsAsset  = preg_match('/\b(ASSET|FIXED ASSET|CAPITAL WORK|CWIP|INVENTOR|STOCK|RECEIVABLE|DEBTOR|CASH|BANK|ADVANCE|DEPOSIT|PREPAID|SUNDRY DEBTOR|GOODWILL)\b/i', $text);
    $isNonCost  = preg_match('/\b(INCOME TAX|CORPORATE TAX|DEFERRED TAX|DIVIDEND|DONATION|PENALT|FINE PAID|PRIOR PERIOD|PROVISION FOR TAX)\b/i', $text);
    $isOtherInc = preg_match('/\b(OTHER INCOME|INTEREST RECEIVED|SCRAP SALE|DISCOUNT RECEIVED|COMMISSION RECEIVED|MISCELLANEOUS INCOME|RENT RECEIVED)\b/i', $text);
    $isRev      = preg_match('/\b(REVENUE|SALES|TURNOVER|INCOME|EXPORT SALE)\b/i', $text);
    $isDirectMat= preg_match('/\b(RAW MATERIAL|CONSUMPTION|DIRECT MATERIAL|PACKING MATERIAL|COMPONENTS CONSUMED|PURCHASE)\b/i', $text);
    $isDirectLab= preg_match('/\b(DIRECT LABOUR|DIRECT LABOR|DIRECT WAGES|CONTRACT LABOUR|WORKMEN WAGES|SUBCONTRACT|JOB WORK)\b/i', $text);
    $isDirectExp= preg_match('/\b(DIRECT EXPENSE|ROYALTY|POWER FOR PRODUCTION|FREIGHT INWARD|CARRIAGE INWARD|CLEARING|IMPORT DUTY)\b/i', $text);
    $isMfgOh    = preg_match('/\b(ELECTRICITY|POWER|FUEL|WATER|REPAIR|MAINTENANCE|CONSUMABLE|STORES|FACTORY|PLANT|WORKSHOP|MACHINERY|TOOL|OVERHEAD)\b/i', $text);
    $isSelling  = preg_match('/\b(SELLING|MARKETING|ADVERTIS|FREIGHT OUTWARD|COMMISSION PAID|SALES PROMOTION|DISTRIBUTION)\b/i', $text);
    $isFinExp   = preg_match('/\b(DEPRECIATION|AMORTISATION|AMORTIZATION|INTEREST EXPENSE|INTEREST ON LOAN|BANK CHARGE|FINANCE COST|FINANCE EXPENSE)\b/i', $text);
    $isAdmin    = preg_match('/\b(SALARY|SALARIES|STAFF WELFARE|PRINTING|STATIONERY|RENT|INSURANCE|AUDIT FEE|LEGAL|CONSULTANCY|TELEPHONE|POSTAGE|TRAVEL|CONVEYANCE|ADMIN|OFFICE)\b/i', $text);

    if ($isBsEquity) {
        return $mk(false, 'Balance Sheet - Equity', false, false, false, false, true, 'Balance Sheet', false);
    }
    if ($isBsLiab && !$isFinExp && !$isAdmin) {
        return $mk(false, 'Balance Sheet - Liability', false, false, false, false, true, 'Balance Sheet', false);
    }
    if ($isBsAsset && !$isDirectMat && !$isMfgOh) {
        return $mk(false, 'Balance Sheet - Asset', false, false, false, false, true, 'Balance Sheet', false);
    }
    if ($isNonCost) {
        return $mk(false, 'Non-Cost Account', true, false, false, true, true, 'Profit and Loss', false);
    }
    if ($isOtherInc) {
        return $mk(false, 'Other Income', true, false, false, true, true, 'Profit and Loss', false);
    }
    if ($isRev && !$isDirectMat) {
        return $mk(false, 'Revenue / Income', true, false, false, true, true, 'Profit and Loss', false);
    }
    if ($isDirectMat) {
        return $mk(false, 'Direct Material', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isDirectLab) {
        return $mk(false, 'Direct Labour', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isDirectExp) {
        return $mk(false, 'Direct Expense', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isMfgOh) {
        return $mk(false, 'Manufacturing Overhead', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isSelling) {
        return $mk(false, 'Selling & Distribution Expense', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isFinExp) {
        return $mk(false, 'Finance Expense', true, true, true, true, true, 'Profit and Loss', true);
    }
    if ($isAdmin) {
        return $mk(false, 'Administrative Expense', true, true, true, true, true, 'Profit and Loss', true);
    }

    // Default fallback based on group header / closing sign
    if (preg_match('/BALANCE SHEET|LIABILIT|ASSET|EQUITY/i', $grp)) {
        return $mk(false, 'Balance Sheet', false, false, false, false, true, 'Balance Sheet', false);
    }
    if (preg_match('/INCOME/i', $grp)) {
        return $mk(false, 'Revenue / Income', true, false, false, true, true, 'Profit and Loss', false);
    }
    return $mk(false, 'Operating Expense', true, true, true, true, true, 'Profit and Loss', true);
}

/**
 * Resolves effective mapping rows for a specific (acc_code, plant_code, period_id) using
 * Plant-Level Override -> Company-Level Default precedence.
 */
function resolveEffectiveMappingsForAccount(string $accCode, string $plantCode, ?int $periodId, array $companyDefaultsByAcc, array $plantOverridesByKey): array {
    $normAcc = strtoupper(trim($accCode));
    $normPlant = strtoupper(trim($plantCode));
    $overrideKey = ($normPlant !== '' && $normPlant !== 'DEFAULT' && $normPlant !== 'CONSO') ? ($normAcc . '|' . $normPlant) : '';

    $pickByPeriod = static function (array $candidates) use ($periodId): array {
        if (empty($candidates)) {
            return [];
        }
        if ($periodId !== null && $periodId > 0) {
            $periodMatches = array_values(array_filter($candidates, fn($m) => (int)($m['period_id'] ?? 0) === $periodId));
            if (!empty($periodMatches)) {
                return $periodMatches;
            }
        }
        $agnostic = array_values(array_filter($candidates, fn($m) => empty($m['period_id'])));
        return !empty($agnostic) ? $agnostic : $candidates;
    };

    $compMatches = $pickByPeriod($companyDefaultsByAcc[$normAcc] ?? []);
    $hasCompanyDefault = !empty($compMatches);

    if ($overrideKey !== '' && !empty($plantOverridesByKey[$overrideKey])) {
        $plantMatches = $pickByPeriod($plantOverridesByKey[$overrideKey]);
        if (!empty($plantMatches)) {
            return [
                'mappings'            => $plantMatches,
                'mapping_scope'       => 'Plant Override',
                'has_company_default' => $hasCompanyDefault,
            ];
        }
    }

    if ($hasCompanyDefault) {
        return [
            'mappings'            => $compMatches,
            'mapping_scope'       => 'Company Default',
            'has_company_default' => true,
        ];
    }

    return [
        'mappings'            => [],
        'mapping_scope'       => 'None',
        'has_company_default' => false,
    ];
}

/**
 * Computes mapping completeness status for a Trial Balance row + resolved mappings.
 */
function computeTbRowMappingStatus(array $classification, array $mappings): string {
    if (!empty($classification['is_header'])) {
        return 'Non-Posting Header';
    }
    if (empty($mappings)) {
        return 'Unmapped';
    }

    $hasInvalidMaster = false;
    $hasPending = false;
    $hasPl = false;
    $hasNoe = false;
    $ccIds = [];
    $ratioSum = 0.0;

    foreach ($mappings as $m) {
        if ((!empty($m['pl_status']) && $m['pl_status'] !== 'Active') ||
            (!empty($m['cc_status']) && $m['cc_status'] !== 'Active') ||
            (!empty($m['noe_status']) && $m['noe_status'] !== 'Active') ||
            (!empty($m['mis_status']) && $m['mis_status'] !== 'Active') ||
            (!empty($m['sch3_status']) && $m['sch3_status'] !== 'Active') ||
            (!empty($m['cb_status']) && $m['cb_status'] !== 'Active')) {
            $hasInvalidMaster = true;
        }
        if (strcasecmp((string)($m['mapping_status'] ?? ''), 'Pending') === 0) {
            $hasPending = true;
        }
        if (!empty($m['pl_group_id'])) $hasPl = true;
        if (!empty($m['expense_id'])) $hasNoe = true;
        if (!empty($m['cost_center_id'])) {
            $ccIds[] = (int)$m['cost_center_id'];
            $ratioSum += (float)($m['allocation_percentage'] ?? ((float)($m['allocation_ratio'] ?? 0) * 100.0));
        }
    }

    if ($hasInvalidMaster) {
        return 'Invalid';
    }
    if (!empty($ccIds) && count($ccIds) > 1 && abs($ratioSum - 100.0) > 0.1) {
        return 'Invalid';
    }
    if ($hasPending) {
        return 'Pending Review';
    }

    $reqPl = !empty($classification['requires_pl_group']);
    $reqNoe = !empty($classification['requires_expense_nature']);
    $reqCc = !empty($classification['requires_cost_center']);

    if (!$reqPl && !$reqNoe && !$reqCc) {
        return 'Fully Mapped';
    }
    if ($reqPl && !$hasPl) {
        return 'Partially Mapped';
    }
    if ($reqNoe && !$hasNoe) {
        return 'Partially Mapped';
    }
    if ($reqCc && empty($ccIds)) {
        return 'Partially Mapped';
    }

    return 'Fully Mapped';
}

/**
 * Computes full Six-Master completeness status and per-master classification breakdown.
 */
function computeTbSixMasterBreakdown(array $classification, array $mappings): array {
    if (!empty($classification['is_header'])) {
        return [
            'six_master_status'       => 'Non-Posting Header',
            'classification_statuses' => [
                'pl_group'          => 'Not Applicable',
                'nature_of_expense' => 'Not Applicable',
                'cost_center'       => 'Not Applicable',
                'mis_group'         => 'Not Applicable',
                'schedule_iii'      => 'Not Applicable',
                'costing_basis'     => 'Not Applicable',
            ],
            'inactive_master_warnings' => [],
            'missing_masters'          => [],
            'required_count'          => 0,
            'satisfied_count'         => 0,
            'has_cc_exception'        => false,
            'is_approved'             => false,
        ];
    }

    $hasPl = false; $hasNoe = false; $hasMis = false; $hasSch3 = false; $hasCb = false;
    $ccIds = []; $ratioSum = 0.0; $hasInvalid = false; $hasPending = false; $cbAllocReq = false;
    $inactMap = ['pl_group' => false, 'nature_of_expense' => false, 'cost_center' => false, 'mis_group' => false, 'schedule_iii' => false, 'costing_basis' => false];
    $inactiveWarnings = [];
    $seenWarn = [];

    $addInactWarn = static function (string $field, string $label, ?string $code, ?string $name, ?string $st) use (&$inactMap, &$inactiveWarnings, &$seenWarn): void {
        $inactMap[$field] = true;
        $k = $field . '|' . (string)$code;
        if (isset($seenWarn[$k])) return;
        $seenWarn[$k] = true;
        $inactiveWarnings[] = [
            'field'  => $field,
            'label'  => $label,
            'code'   => $code ?: 'UNKNOWN',
            'name'   => $name ?: 'Removed / Inactive Master',
            'status' => $st ?: 'Inactive',
        ];
    };

    foreach ($mappings as $m) {
        if (!empty($m['pl_group_id']) && ($m['pl_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('pl_group', 'P&L Group', $m['pl_group_code'] ?? null, $m['pl_group_name'] ?? null, $m['pl_status'] ?? 'Inactive');
        }
        if (!empty($m['cost_center_id']) && ($m['cc_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('cost_center', 'Cost Centre', $m['cc_code'] ?? null, $m['cc_name'] ?? null, $m['cc_status'] ?? 'Inactive');
        }
        if (!empty($m['expense_id']) && ($m['noe_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('nature_of_expense', 'Nature of Expense', $m['expense_code'] ?? null, $m['nature_of_expense'] ?? null, $m['noe_status'] ?? 'Inactive');
        }
        if (!empty($m['mis_master_id']) && ($m['mis_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('mis_group', 'MIS Group', $m['mis_code'] ?? null, $m['mis_name'] ?? null, $m['mis_status'] ?? 'Inactive');
        }
        if (!empty($m['schedule_iii_group_id']) && ($m['sch3_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('schedule_iii', 'Schedule III Group', $m['schedule_iii_code'] ?? null, $m['schedule_iii_name'] ?? null, $m['sch3_status'] ?? 'Inactive');
        }
        if (!empty($m['costing_basis_id']) && ($m['cb_status'] ?? 'Active') !== 'Active') {
            $hasInvalid = true;
            $addInactWarn('costing_basis', 'Costing Basis', $m['costing_basis_code'] ?? null, $m['costing_basis_name'] ?? null, $m['cb_status'] ?? 'Inactive');
        }
        if (strcasecmp((string)($m['mapping_status'] ?? ''), 'Pending') === 0) {
            $hasPending = true;
        }
        if (!empty($m['pl_group_id'])) $hasPl = true;
        if (!empty($m['expense_id'])) $hasNoe = true;
        if (!empty($m['mis_master_id'])) $hasMis = true;
        if (!empty($m['schedule_iii_group_id'])) $hasSch3 = true;
        if (!empty($m['costing_basis_id'])) {
            $hasCb = true;
            if (!empty($m['cb_allocation_required'])) {
                $cbAllocReq = true;
            }
        }
        if (!empty($m['cost_center_id'])) {
            $ccIds[] = (int)$m['cost_center_id'];
            $ratioSum += (float)($m['allocation_percentage'] ?? ((float)($m['allocation_ratio'] ?? 0) * 100.0));
        }
    }

    $hasCc = !empty($ccIds);
    $ccSplitInvalid = $hasCc && abs($ratioSum - 100.0) > 0.1;

    $reqMap = [
        'pl_group'          => !empty($classification['requires_pl_group']),
        'nature_of_expense' => !empty($classification['requires_expense_nature']),
        'cost_center'       => !empty($classification['requires_cost_center']) || $cbAllocReq,
        'mis_group'         => !empty($classification['requires_mis_group']),
        'schedule_iii'      => !empty($classification['requires_schedule_iii']),
        'costing_basis'     => !empty($classification['requires_costing_basis']),
    ];
    $hasMap = [
        'pl_group'          => $hasPl,
        'nature_of_expense' => $hasNoe,
        'cost_center'       => $hasCc && !$ccSplitInvalid,
        'mis_group'         => $hasMis,
        'schedule_iii'      => $hasSch3,
        'costing_basis'     => $hasCb,
    ];

    $statuses = [];
    $missing = [];
    $reqCount = 0;
    $satCount = 0;
    foreach ($reqMap as $k => $req) {
        if (!empty($inactMap[$k])) {
            $statuses[$k] = 'Inactive Master Reference';
            if ($req) $reqCount++;
            $missing[] = $k;
        } elseif ($k === 'cost_center' && $ccSplitInvalid) {
            $statuses[$k] = 'Invalid';
            if ($req) $reqCount++;
            $missing[] = $k;
        } elseif ($hasMap[$k]) {
            $statuses[$k] = $hasPending ? 'Pending Review' : 'Approved';
            if ($req) {
                $reqCount++;
                $satCount++;
            }
        } elseif ($req) {
            $statuses[$k] = 'Unmapped';
            $reqCount++;
            $missing[] = $k;
        } else {
            $statuses[$k] = 'Not Applicable';
        }
    }

    $hasCcException = $reqMap['cost_center'] && (!$hasCc || $ccSplitInvalid);
    $anyAssigned = $hasPl || $hasNoe || $hasCc || $hasMis || $hasSch3 || $hasCb;

    if (empty($mappings) || !$anyAssigned) {
        $sixStatus = 'Unmapped';
    } elseif ($hasInvalid || $ccSplitInvalid) {
        $sixStatus = 'Invalid';
    } elseif ($hasPending) {
        $sixStatus = 'Pending Review';
    } elseif ($reqCount > 0 && $satCount < $reqCount) {
        $sixStatus = 'Partially Classified';
    } else {
        $sixStatus = 'Fully Classified';
    }

    return [
        'six_master_status'        => $sixStatus,
        'classification_statuses'  => $statuses,
        'inactive_master_warnings' => $inactiveWarnings,
        'missing_masters'          => $missing,
        'required_count'           => $reqCount,
        'satisfied_count'          => $satCount,
        'has_cc_exception'         => $hasCcException,
        'is_approved'              => $anyAssigned && !$hasPending && !$hasInvalid && !$ccSplitInvalid,
    ];
}

/**
 * Compares Sum of Uploaded Plant Closing Balances vs Consolidated ('Conso') sheet balances.
 */
function buildConsoVsPlantReconciliation(array $plantRows, array $consoRows): array {
    $plantTotalsByAcc = [];
    $plantCodes = [];
    foreach ($plantRows as $r) {
        if (!empty($r['is_header'])) continue;
        $acc = $r['acc_code'];
        $plantCodes[$r['plant_code']] = true;
        $bal = (float)($r['closing_balance'] ?? 0.0);
        if (!isset($plantTotalsByAcc[$acc])) {
            $plantTotalsByAcc[$acc] = ['acc_code' => $acc, 'description' => $r['account_description'], 'sum_plants' => 0.0, 'conso' => 0.0];
        }
        $plantTotalsByAcc[$acc]['sum_plants'] += $bal;
    }

    $consoTotalsByAcc = [];
    foreach ($consoRows as $r) {
        if (!empty($r['is_header'])) continue;
        $acc = $r['acc_code'];
        $bal = (float)($r['closing_balance'] ?? 0.0);
        $consoTotalsByAcc[$acc] = ($consoTotalsByAcc[$acc] ?? 0.0) + $bal;
        if (!isset($plantTotalsByAcc[$acc])) {
            $plantTotalsByAcc[$acc] = ['acc_code' => $acc, 'description' => $r['account_description'], 'sum_plants' => 0.0, 'conso' => 0.0];
        }
        $plantTotalsByAcc[$acc]['conso'] += $bal;
    }

    $mismatches = [];
    $matchedCount = 0;
    $sumAllPlants = 0.0;
    $sumAllConso = 0.0;
    foreach ($plantTotalsByAcc as $acc => $row) {
        $sp = round($row['sum_plants'], 2);
        $co = round($row['conso'], 2);
        $sumAllPlants += $sp;
        $sumAllConso += $co;
        $diff = round($co - $sp, 2);
        if (abs($diff) > 0.01) {
            if (count($mismatches) < 50) {
                $mismatches[] = [
                    'acc_code'    => $acc,
                    'description' => $row['description'],
                    'plants_sum'  => $sp,
                    'conso_total' => $co,
                    'variance'    => $diff,
                ];
            }
        } else {
            $matchedCount++;
        }
    }

    return [
        'has_conso'            => !empty($consoRows),
        'plants_included'      => array_keys($plantCodes),
        'conso_rows'           => count($consoRows),
        'sum_plants_closing'   => round($sumAllPlants, 2),
        'conso_closing'        => round($sumAllConso, 2),
        'net_variance'         => round($sumAllConso - $sumAllPlants, 2),
        'matched_accounts'     => $matchedCount,
        'mismatch_count'       => count($mismatches),
        'mismatches_sample'    => $mismatches,
    ];
}

/**
 * Retrieves the comprehensive Trial Balance mapping workbench.
 * Reads TB & mappings from Customer DB (preserving plant-level identity & separating Conso)
 * and enriches with shared Global DB masters.
 */
/**
 * Builds shared lookup & token matching context across all 6 masters for automatic suggestions.
 */
function buildSixMasterAutoSuggestContext(PDO $custPdo, string $companyCode): array {
    $globalPdo = getDbConnection();
    $globalOpts = getMasterMappingOptions($globalPdo, $companyCode);
    $globalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $custMaps   = fetchGlobalClassificationLookupMaps($globalPdo, $companyCode);

    // Load prior mapped history from customer DB (including all 6 master IDs)
    $histStmt = $custPdo->prepare("
        SELECT m.acc_code, m.location_code, m.period_id, m.period_code, m.version,
               m.pl_group_id, m.cost_center_id, m.expense_id,
               m.mis_master_id, m.schedule_iii_group_id, m.costing_basis_id,
               m.allocation_ratio, m.allocation_percentage, m.notes, m.updated_at
        FROM public.trial_balance_mappings m
        WHERE LOWER(m.company_code) = LOWER(:comp)
          AND m.mapping_status = 'Mapped'
        ORDER BY m.version DESC, m.id DESC
    ");
    $histStmt->execute([':comp' => $companyCode]);
    $historyRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    $tbDescByAcc = [];
    try {
        $dStmt = $custPdo->prepare("SELECT UPPER(acc_code) AS acc_code, description FROM public.trial_balance WHERE LOWER(company_code) = LOWER(:comp) AND NULLIF(TRIM(description), '') IS NOT NULL");
        $dStmt->execute([':comp' => $companyCode]);
        foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $tbDescByAcc[$dr['acc_code']][] = strtolower(trim($dr['description']));
        }
    } catch (Throwable $e) {}

    $bestHistByAccLoc = [];
    $latestVersionByAccLoc = [];
    $bestHistByDesc = [];
    foreach ($historyRows as $hr) {
        $acc = strtoupper(trim($hr['acc_code']));
        $loc = strtoupper(trim((string)($hr['location_code'] ?? '')));
        if ($loc === 'COMPANY') $loc = '';
        $scopeKey = $acc . '|' . $loc;
        $ver = (int)$hr['version'];
        if (!isset($latestVersionByAccLoc[$scopeKey])) {
            $latestVersionByAccLoc[$scopeKey] = $ver;
        }
        if ($ver === $latestVersionByAccLoc[$scopeKey]) {
            $bestHistByAccLoc[$scopeKey][] = $hr;
            foreach ($tbDescByAcc[$acc] ?? [] as $dKey) {
                $bestHistByDesc[$dKey][] = $hr;
            }
        }
    }

    return [
        'global_opts'       => $globalOpts,
        'global_maps'       => $globalMaps,
        'cust_maps'         => $custMaps,
        'hist_by_acc_loc'   => $bestHistByAccLoc,
        'hist_by_desc'      => $bestHistByDesc,
    ];
}

/**
 * Tokenizes accounting text safely for dynamic master matching.
 */
function tokenizeAccountingText(string $text): array {
    $clean = preg_replace('/[^a-z0-9]+/i', ' ', strtolower($text));
    $stop = ['and', 'the', 'for', 'with', 'from', 'account', 'accounts', 'a', 'c', 'dr', 'cr', 'to', 'of', 'in', 'group'];
    $parts = array_filter(explode(' ', trim($clean)), fn($t) => strlen($t) >= 3 && !in_array($t, $stop, true));
    return array_values(array_unique($parts));
}

/**
 * Evaluates a single operational TB row against all Six Masters with per-master confidence & reasons.
 */
function evaluateTbRowSixMasterSuggestions(array $u, array $ctx): array {
    $acc = strtoupper(trim((string)($u['acc_code'] ?? '')));
    $plant = strtoupper(trim((string)($u['plant_code'] ?? '')));
    $descLower = strtolower(trim((string)($u['account_description'] ?? '')));
    $cat = (string)($u['account_category'] ?? 'Operating Expense');
    $isBs = str_starts_with($cat, 'Balance Sheet');
    $expSchType = (string)($u['expected_schedule_type'] ?? ($isBs ? 'Balance Sheet' : 'Profit and Loss'));

    $globalOpts = $ctx['global_opts'];
    $globalMaps = $ctx['global_maps'];
    $custMaps   = $ctx['cust_maps'];
    $bestHistByAccLoc = $ctx['hist_by_acc_loc'];
    $bestHistByDesc   = $ctx['hist_by_desc'];

    $plantScopeKey = ($plant !== '' && $plant !== 'DEFAULT') ? ($acc . '|' . $plant) : '';
    $compScopeKey  = $acc . '|';

    $matchedScope = 'Company Default';
    $allocs = [];
    $priority = 6;
    $confidence = 'Unmapped';
    $confScore = 0;
    $sourceLabel = 'Rule-Based Classification';
    $matchReason = '';

    if ($plantScopeKey !== '' && !empty($bestHistByAccLoc[$plantScopeKey])) {
        $allocs = $bestHistByAccLoc[$plantScopeKey];
        $matchedScope = 'Plant Override';
        $priority = 3;
        $confidence = 'High';
        $confScore = 92;
        $sourceLabel = 'Historical Plant Override';
        $matchReason = "Exact account + plant '{$plant}' historical mapped record.";
    } elseif (!empty($bestHistByAccLoc[$compScopeKey])) {
        $allocs = $bestHistByAccLoc[$compScopeKey];
        $matchedScope = 'Company Default';
        $priority = 2;
        $confidence = 'High';
        $confScore = 95;
        $sourceLabel = 'Historical Company Default';
        $matchReason = "Exact account historical company-level mapped record.";
    } elseif ($descLower !== '' && !empty($bestHistByDesc[$descLower])) {
        $allocs = [$bestHistByDesc[$descLower][0]];
        $matchedScope = 'Company Default';
        $priority = 4;
        $confidence = 'High';
        $confScore = 88;
        $sourceLabel = 'Exact Account Description Match';
        $matchReason = "Exact account description matches previously mapped account '{$allocs[0]['acc_code']}'.";
    }

    $tbTokens = tokenizeAccountingText(($u['account_description'] ?? '') . ' ' . ($u['group_header'] ?? '') . ' ' . $cat);

    $matchBestPl = static function () use ($globalOpts, $tbTokens): ?array {
        $best = null; $bestScore = 0;
        foreach ($globalOpts['pl_groups'] as $pg) {
            $mTokens = tokenizeAccountingText(($pg['pl_group_code'] ?? '') . ' ' . ($pg['pl_group_name'] ?? '') . ' ' . ($pg['description'] ?? ''));
            $overlap = count(array_intersect($tbTokens, $mTokens));
            if ($overlap > $bestScore) { $bestScore = $overlap; $best = $pg; }
        }
        return ($bestScore >= 1) ? ['master' => $best, 'score' => $bestScore] : null;
    };

    $matchBestNoe = static function () use ($globalOpts, $tbTokens): ?array {
        $best = null; $bestScore = 0;
        foreach ($globalOpts['nature_of_expenses'] as $ne) {
            $mTokens = tokenizeAccountingText(($ne['expense_code'] ?? '') . ' ' . ($ne['nature_of_expense'] ?? '') . ' ' . ($ne['expense_category'] ?? ''));
            $overlap = count(array_intersect($tbTokens, $mTokens));
            if ($overlap > $bestScore) { $bestScore = $overlap; $best = $ne; }
        }
        return ($bestScore >= 1) ? ['master' => $best, 'score' => $bestScore] : null;
    };

    $matchExplicitCc = static function () use ($u, $globalOpts): ?array {
        $srcCc = strtoupper(trim((string)($u['source_cc_code'] ?? '')));
        $descUpper = strtoupper(trim((string)($u['account_description'] ?? '') . ' ' . ($u['group_header'] ?? '')));
        foreach ($globalOpts['cost_centers'] as $cc) {
            $code = strtoupper(trim((string)($cc['cc_code'] ?? '')));
            $name = strtoupper(trim((string)($cc['cc_name'] ?? '')));
            if ($srcCc !== '' && ($srcCc === $code || $srcCc === $name)) return $cc;
            if ($code !== '' && preg_match('/\b' . preg_quote($code, '/') . '\b/', $descUpper)) return $cc;
        }
        return null;
    };

    $matchBestMis = static function () use ($custMaps, $tbTokens, $cat): ?array {
        $best = null; $bestScore = 0;
        $hint = strtolower($cat);
        foreach ($custMaps['mis'] as $m) {
            if (!empty($m['deleted_at']) || empty($m['is_active']) || !empty($m['is_header']) || empty($m['is_posting_allowed'])) continue;
            $mTokens = tokenizeAccountingText(($m['code'] ?? '') . ' ' . ($m['name'] ?? '') . ' ' . ($m['description'] ?? '') . ' ' . ($m['mis_type'] ?? ''));
            $overlap = count(array_intersect($tbTokens, $mTokens));
            if ($cat === 'Manufacturing Overhead' && str_contains(strtolower((string)$m['name']), 'factory')) $overlap += 2;
            if ($cat === 'Administrative Expense' && str_contains(strtolower((string)$m['name']), 'admin')) $overlap += 2;
            if ($cat === 'Revenue / Income' && str_contains(strtolower((string)$m['name']), 'sales')) $overlap += 2;
            if ($cat === 'Other Income' && str_contains(strtolower((string)$m['name']), 'other')) $overlap += 2;
            if (str_contains($hint, strtolower((string)$m['name']))) $overlap += 2;
            if ($overlap > $bestScore) { $bestScore = $overlap; $best = $m; }
        }
        return ($bestScore >= 1) ? ['master' => $best, 'score' => $bestScore] : null;
    };

    $matchBestSch3 = static function () use ($custMaps, $tbTokens, $cat, $expSchType): ?array {
        $best = null; $bestScore = 0;
        foreach ($custMaps['schedule_iii'] as $s) {
            if (!empty($s['deleted_at']) || empty($s['is_active']) || !empty($s['is_header']) || empty($s['is_posting_allowed'])) continue;
            $normType = normalizeScheduleIiiType((string)($s['schedule_type'] ?? ''));
            if ($expSchType !== '' && $normType !== '' && strcasecmp($expSchType, $normType) !== 0) continue;
            $sTokens = tokenizeAccountingText(($s['code'] ?? '') . ' ' . ($s['name'] ?? '') . ' ' . ($s['group_category'] ?? '') . ' ' . ($s['description'] ?? ''));
            $overlap = count(array_intersect($tbTokens, $sTokens));
            if ($cat === 'Balance Sheet - Equity' && str_contains(strtolower((string)$s['name']), 'equity')) $overlap += 3;
            if ($cat === 'Balance Sheet - Liability' && str_contains(strtolower((string)$s['name']), 'liabilit')) $overlap += 3;
            if ($cat === 'Balance Sheet - Asset' && str_contains(strtolower((string)$s['name']), 'asset')) $overlap += 2;
            if (in_array($cat, ['Revenue / Income', 'Other Income'], true) && str_contains(strtolower((string)$s['name']), 'income')) $overlap += 3;
            if (!str_starts_with($cat, 'Balance Sheet') && !in_array($cat, ['Revenue / Income', 'Other Income'], true) && str_contains(strtolower((string)$s['name']), 'expense')) $overlap += 2;
            if ($overlap > $bestScore) { $bestScore = $overlap; $best = $s; }
        }
        return ($bestScore >= 1) ? ['master' => $best, 'score' => $bestScore] : null;
    };

    $matchBestCb = static function () use ($custMaps, $tbTokens, $cat): ?array {
        $best = null; $bestScore = 0;
        foreach ($custMaps['costing_basis'] as $cb) {
            if (!empty($cb['deleted_at']) || empty($cb['is_active'])) continue;
            // Prefer leaf / specific nodes where parent_id is present or functional_area matches
            $cbTokens = tokenizeAccountingText(($cb['code'] ?? '') . ' ' . ($cb['name'] ?? '') . ' ' . ($cb['description'] ?? '') . ' ' . ($cb['cost_element'] ?? '') . ' ' . ($cb['functional_area'] ?? ''));
            $overlap = count(array_intersect($tbTokens, $cbTokens));
            if ($cat === 'Manufacturing Overhead' && str_contains(strtolower((string)$cb['name']), 'production overhead')) $overlap += 3;
            if ($cat === 'Selling & Distribution Expense' && str_contains(strtolower((string)$cb['functional_area']), 'selling')) $overlap += 3;
            if ($cat === 'Direct Material' && str_contains(strtolower((string)$cb['name']), 'direct material')) $overlap += 3;
            if ($cat === 'Direct Labour' && str_contains(strtolower((string)$cb['name']), 'direct labour')) $overlap += 3;
            if ($cat === 'Direct Expense' && str_contains(strtolower((string)$cb['name']), 'direct expense')) $overlap += 3;
            if ($overlap > $bestScore) { $bestScore = $overlap; $best = $cb; }
        }
        return ($bestScore >= 1) ? ['master' => $best, 'score' => $bestScore] : null;
    };

    $enrichedAllocs = [];
    $plId = null; $expId = null; $ccId = null; $misId = null; $sch3Id = null; $cbId = null;
    $sourceVer = 0; $sourcePeriod = ''; $sourceNotes = '';

    $perMaster = [
        'pl_group'          => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'Not applicable or no match'],
        'nature_of_expense' => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'Not applicable or no match'],
        'cost_center'       => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'No automatic Cost Centre split guessed'],
        'mis_group'         => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'No matching posting-level MIS Group'],
        'schedule_iii'      => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'No matching Schedule III Group'],
        'costing_basis'     => ['suggested_id' => null, 'label' => '—', 'confidence' => 'No Suggestion', 'score' => 0, 'reason' => 'Not applicable for non-cost accounts'],
    ];

    if (!empty($allocs)) {
        $allActive = true;
        foreach ($allocs as $al) {
            $pl   = !empty($al['pl_group_id']) ? ($globalMaps['pl'][(int)$al['pl_group_id']] ?? null) : null;
            $cc   = !empty($al['cost_center_id']) ? ($globalMaps['cc'][(int)$al['cost_center_id']] ?? null) : null;
            $noe  = !empty($al['expense_id']) ? ($globalMaps['noe'][(int)$al['expense_id']] ?? null) : null;
            $mis  = !empty($al['mis_master_id']) ? ($custMaps['mis'][(int)$al['mis_master_id']] ?? null) : null;
            $sch3 = !empty($al['schedule_iii_group_id']) ? ($custMaps['schedule_iii'][(int)$al['schedule_iii_group_id']] ?? null) : null;
            $cb   = !empty($al['costing_basis_id']) ? ($custMaps['costing_basis'][(int)$al['costing_basis_id']] ?? null) : null;

            if ((!empty($al['pl_group_id']) && (!$pl || strtoupper($pl['status']) !== 'ACTIVE')) ||
                (!empty($al['cost_center_id']) && (!$cc || strtoupper($cc['status']) !== 'ACTIVE')) ||
                (!empty($al['expense_id']) && (!$noe || strtoupper($noe['status']) !== 'ACTIVE')) ||
                (!empty($al['mis_master_id']) && (!$mis || empty($mis['is_active']) || !empty($mis['is_header']) || empty($mis['is_posting_allowed']))) ||
                (!empty($al['schedule_iii_group_id']) && (!$sch3 || empty($sch3['is_active']) || !empty($sch3['is_header']) || empty($sch3['is_posting_allowed']))) ||
                (!empty($al['costing_basis_id']) && (!$cb || empty($cb['is_active'])))) {
                $allActive = false;
                break;
            }
            if ($pl && $plId === null) {
                $plId = (int)$pl['id'];
                $perMaster['pl_group'] = ['suggested_id' => $plId, 'label' => $pl['pl_group_code'] . ' — ' . $pl['pl_group_name'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            if ($noe && $expId === null) {
                $expId = (int)$noe['id'];
                $perMaster['nature_of_expense'] = ['suggested_id' => $expId, 'label' => $noe['expense_code'] . ' — ' . $noe['nature_of_expense'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            if ($mis && $misId === null) {
                $misId = (int)$mis['id'];
                $perMaster['mis_group'] = ['suggested_id' => $misId, 'label' => $mis['code'] . ' — ' . $mis['name'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            if ($sch3 && $sch3Id === null) {
                $sch3Id = (int)$sch3['id'];
                $perMaster['schedule_iii'] = ['suggested_id' => $sch3Id, 'label' => $sch3['code'] . ' — ' . $sch3['name'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            if ($cb && $cbId === null) {
                $cbId = (int)$cb['id'];
                $perMaster['costing_basis'] = ['suggested_id' => $cbId, 'label' => $cb['code'] . ' — ' . $cb['name'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            if ($cc && $ccId === null) {
                $ccId = (int)$cc['id'];
                $perMaster['cost_center'] = ['suggested_id' => $ccId, 'label' => $cc['cc_code'] . ' — ' . $cc['cc_name'], 'confidence' => 'High', 'score' => $confScore, 'reason' => $matchReason];
            }
            $enrichedAllocs[] = [
                'pl_group_id'           => $al['pl_group_id'],
                'cost_center_id'        => $al['cost_center_id'],
                'cc_code'               => $cc['cc_code'] ?? null,
                'cc_name'               => $cc['cc_name'] ?? null,
                'expense_id'            => $al['expense_id'],
                'mis_master_id'         => $al['mis_master_id'] ?? null,
                'schedule_iii_group_id' => $al['schedule_iii_group_id'] ?? null,
                'costing_basis_id'      => $al['costing_basis_id'] ?? null,
                'allocation_ratio'      => (float)$al['allocation_ratio'],
                'allocation_percentage' => (float)$al['allocation_percentage']
            ];
        }
        $first = $allocs[0];
        $sourceVer = (int)($first['version'] ?? 0);
        $sourcePeriod = (string)($first['period_code'] ?? '');
        $sourceNotes = (string)($first['notes'] ?? '');
        if (!$allActive || ($isBs && $expId !== null)) {
            $enrichedAllocs = [];
            $plId = $expId = $ccId = $misId = $sch3Id = $cbId = null;
            $confidence = 'Unmapped';
            $confScore = 0;
        }
    }

    // Dynamic rule/token filling across any unpopulated applicable masters (even for partial historical matches!)
    $plM   = (!$plId && !empty($u['requires_pl_group'])) ? $matchBestPl() : null;
    $noeM  = (!$expId && !empty($u['requires_expense_nature'])) ? $matchBestNoe() : null;
    $ccM   = (!$ccId && !empty($u['requires_cost_center'])) ? $matchExplicitCc() : null;
    $misM  = (!$misId && !empty($u['requires_mis_group'])) ? $matchBestMis() : null;
    $sch3M = (!$sch3Id && !empty($u['requires_schedule_iii'])) ? $matchBestSch3() : null;
    $cbM   = (!$cbId && !empty($u['requires_costing_basis'])) ? $matchBestCb() : null;

    if ($plM) {
        $plId = (int)$plM['master']['id'];
        $perMaster['pl_group'] = ['suggested_id' => $plId, 'label' => $plM['master']['pl_group_code'] . ' — ' . $plM['master']['pl_group_name'], 'confidence' => 'Medium', 'score' => min(82, 58 + $plM['score'] * 8), 'reason' => "Matched P&L Group metadata for '{$cat}'."];
    }
    if ($noeM) {
        $expId = (int)$noeM['master']['id'];
        $perMaster['nature_of_expense'] = ['suggested_id' => $expId, 'label' => $noeM['master']['expense_code'] . ' — ' . $noeM['master']['nature_of_expense'], 'confidence' => 'Medium', 'score' => min(82, 58 + $noeM['score'] * 8), 'reason' => "Matched Nature of Expense keywords for '{$cat}'."];
    }
    if ($ccM) {
        $ccId = (int)$ccM['id'];
        $perMaster['cost_center'] = ['suggested_id' => $ccId, 'label' => $ccM['cc_code'] . ' — ' . $ccM['cc_name'], 'confidence' => 'Medium', 'score' => 75, 'reason' => "Detected explicit Cost Centre token '{$ccM['cc_code']}' in TB record."];
    }
    if ($misM) {
        $misId = (int)$misM['master']['id'];
        $perMaster['mis_group'] = ['suggested_id' => $misId, 'label' => $misM['master']['code'] . ' — ' . $misM['master']['name'], 'confidence' => 'Medium', 'score' => min(84, 60 + $misM['score'] * 7), 'reason' => "Matched active posting-level MIS Group for '{$cat}'."];
    }
    if ($sch3M) {
        $sch3Id = (int)$sch3M['master']['id'];
        $perMaster['schedule_iii'] = ['suggested_id' => $sch3Id, 'label' => $sch3M['master']['code'] . ' — ' . $sch3M['master']['name'], 'confidence' => 'Medium', 'score' => min(84, 60 + $sch3M['score'] * 7), 'reason' => "Matched active Schedule III ({$expSchType}) group for '{$cat}'."];
    }
    if ($cbM) {
        $cbId = (int)$cbM['master']['id'];
        $perMaster['costing_basis'] = ['suggested_id' => $cbId, 'label' => $cbM['master']['code'] . ' — ' . $cbM['master']['name'], 'confidence' => 'Medium', 'score' => min(84, 60 + $cbM['score'] * 7), 'reason' => "Matched Costing Basis ({$cbM['master']['cost_nature']} / {$cbM['master']['functional_area']}) for '{$cat}'."];
    }

    if (empty($enrichedAllocs) && ($plId || $expId || $ccId || $misId || $sch3Id || $cbId)) {
        $priority = 5;
        $confidence = 'Medium';
        $scores = array_filter(array_column($perMaster, 'score'));
        $confScore = !empty($scores) ? (int)round(array_sum($scores) / count($scores)) : 65;
        $sourceLabel = 'Dynamic Six-Master Engine';
        $matchReason = "Matched compatible Global & Customer masters for '{$cat}'" . ($ccM ? " with explicit Cost Centre '{$ccM['cc_code']}'." : " (review Cost Centre allocation if applicable).");
        $enrichedAllocs[] = [
            'pl_group_id'           => $plId,
            'cost_center_id'        => $ccId,
            'cc_code'               => $ccM['cc_code'] ?? null,
            'cc_name'               => $ccM['cc_name'] ?? null,
            'expense_id'            => $expId,
            'mis_master_id'         => $misId,
            'schedule_iii_group_id' => $sch3Id,
            'costing_basis_id'      => $cbId,
            'allocation_ratio'      => 1.0,
            'allocation_percentage' => 100.0
        ];
    } elseif (!empty($enrichedAllocs)) {
        // Carry dynamic newly discovered MIS/Sch3/CB into enriched allocations if missing from old 3-master history
        foreach ($enrichedAllocs as &$ea) {
            if (empty($ea['mis_master_id']) && $misId) $ea['mis_master_id'] = $misId;
            if (empty($ea['schedule_iii_group_id']) && $sch3Id) $ea['schedule_iii_group_id'] = $sch3Id;
            if (empty($ea['costing_basis_id']) && $cbId) $ea['costing_basis_id'] = $cbId;
        }
        unset($ea);
    }

    if (empty($enrichedAllocs)) {
        if ($isBs || $cat !== 'Operating Expense') {
            $confidence = 'Low';
            $confScore = 35;
            $sourceLabel = 'Rule-Based Category Only';
            $matchReason = $isBs
                ? "Classified as {$cat} (non-operating Balance Sheet). Review Schedule III classification."
                : "Classified as {$cat}; insufficient overlap for safe automatic master mapping.";
        } else {
            $confidence = 'Unmapped';
            $confScore = 0;
            $sourceLabel = 'Unmapped';
            $matchReason = 'Insufficient account information for safe automatic mapping.';
        }
    }

    return [
        'tb_id'               => $u['tb_id'] ?? null,
        'acc_code'            => $acc,
        'account_description' => $u['account_description'] ?? '',
        'account_category'    => $cat,
        'plant_code'          => $u['plant_code'] ?? '',
        'period_id'           => $u['period_id'] ?? null,
        'period_code'         => $u['period_code'] ?? '',
        'mapping_scope'       => $matchedScope,
        'location_code'       => ($matchedScope === 'Plant Override') ? $plant : null,
        'priority_level'      => $priority,
        'confidence'          => $confidence,
        'confidence_score'    => $confScore,
        'requires_cma_review' => true,
        'suggestion_source'   => $sourceLabel,
        'match_reason'        => $matchReason,
        'source_version'      => $sourceVer,
        'source_period_code'  => $sourcePeriod,
        'source_notes'        => $sourceNotes,
        'pl_group_label'      => $perMaster['pl_group']['label'],
        'nature_label'        => $perMaster['nature_of_expense']['label'],
        'mis_label'           => $perMaster['mis_group']['label'],
        'schedule_iii_label'  => $perMaster['schedule_iii']['label'],
        'costing_basis_label' => $perMaster['costing_basis']['label'],
        'master_suggestions'  => $perMaster,
        'allocations'         => $enrichedAllocs,
    ];
}

function getTrialBalanceMappingDesk(PDO $custPdo, array $filters = []): array {
    ensureCustomerMappingTablesExist($custPdo);
    $companyCode = trim((string)($filters['company_code'] ?? ''));
    $periodId = isset($filters['period_id']) && $filters['period_id'] !== '' ? (int)$filters['period_id'] : null;
    $uploadId = isset($filters['upload_id']) && $filters['upload_id'] !== '' ? (int)$filters['upload_id'] : null;
    $plantFilter = strtoupper(trim((string)($filters['plant'] ?? ($filters['location_code'] ?? ''))));
    $mappingStatus = trim((string)($filters['mapping_status'] ?? ($filters['status'] ?? '')));
    $accountCategory = trim((string)($filters['account_category'] ?? ''));
    $filterPlId = isset($filters['pl_group_id']) && (int)$filters['pl_group_id'] > 0 ? (int)$filters['pl_group_id'] : null;
    $filterMisId = isset($filters['mis_master_id']) && (int)$filters['mis_master_id'] > 0 ? (int)$filters['mis_master_id'] : null;
    $filterSch3Id = isset($filters['schedule_iii_group_id']) && (int)$filters['schedule_iii_group_id'] > 0 ? (int)$filters['schedule_iii_group_id'] : null;
    $filterCbId = isset($filters['costing_basis_id']) && (int)$filters['costing_basis_id'] > 0 ? (int)$filters['costing_basis_id'] : null;
    $includeHeaders = !empty($filters['include_headers']);
    $skipSuggestCount = !empty($filters['skip_suggest_count']);
    $search = trim((string)($filters['search'] ?? ''));
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 100)));
    $offset = ($page - 1) * $limit;

    // Check pg_class directly (information_schema.tables hides tables owned by other roles without grants)
    $chk = $custPdo->query("
        SELECT 1
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relname = 'trial_balance' AND c.relkind IN ('r', 'p')
    ");
    if (!$chk->fetch()) {
        return [
            'summary' => [
                'total_accounts' => 0, 'distinct_gl_accounts' => 0,
                'mapped' => 0, 'fully_mapped' => 0, 'partially_mapped' => 0,
                'fully_classified' => 0, 'partially_classified' => 0,
                'suggested_accounts' => 0, 'approved_accounts' => 0,
                'cost_center_allocation_exceptions' => 0,
                'unmapped' => 0, 'unmapped_exceptions' => 0,
                'pending' => 0, 'pending_review' => 0, 'invalid' => 0,
                'active_split_rules' => 0, 'total_active_allocation_rules' => 0,
                'mapping_coverage_percent' => 0.0, 'six_master_coverage_percent' => 0.0,
                'company_defaults_count' => 0, 'plant_overrides_count' => 0,
                'headers_excluded_count' => 0, 'conso_row_count' => 0
            ],
            'available_plants'     => [],
            'conso_reconciliation' => ['has_conso' => false],
            'records'              => [],
            'total_records'        => 0,
            'page'                 => $page,
            'limit'                => $limit,
            'total_pages'          => 1
        ];
    }

    $tbCols = getTrialBalanceSchemaInfo($custPdo);
    $where = ["1=1"];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "LOWER(tb.company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }
    if ($periodId !== null && $periodId > 0) {
        $where[] = "tb.period_id = :period";
        $params[':period'] = $periodId;
    }
    if ($uploadId !== null && $uploadId > 0 && isset($tbCols['upload_id'])) {
        $where[] = "tb.upload_id = :upload_id";
        $params[':upload_id'] = $uploadId;
    }

    $whereSql = implode(' AND ', $where);

    $selSrcSheet   = isset($tbCols['source_sheet_name']) ? 'tb.source_sheet_name' : 'NULL::varchar AS source_sheet_name';
    $selSrcFile    = isset($tbCols['source_file_name']) ? 'tb.source_file_name' : 'NULL::varchar AS source_file_name';
    $selGrpHdr     = isset($tbCols['group_header']) ? 'tb.group_header' : 'NULL::text AS group_header';
    $selGrpCode    = isset($tbCols['group_header_code']) ? 'tb.group_header_code' : 'NULL::varchar AS group_header_code';
    $selGrpDesc    = isset($tbCols['group_header_description']) ? 'tb.group_header_description' : 'NULL::text AS group_header_description';
    $selOpenBal    = isset($tbCols['opening_balance']) ? 'COALESCE(tb.opening_balance, 0) AS opening_balance' : '0 AS opening_balance';
    $selOpenSign   = isset($tbCols['opening_balance_sign_d_c']) ? 'tb.opening_balance_sign_d_c' : 'NULL::varchar AS opening_balance_sign_d_c';
    $selStatus     = isset($tbCols['status']) ? 'tb.status' : "'Active'::varchar AS status";
    $selUploadId   = isset($tbCols['upload_id']) ? 'tb.upload_id' : 'NULL::bigint AS upload_id';
    $selUploadFile = isset($tbCols['upload_file_id']) ? 'tb.upload_file_id' : 'NULL::bigint AS upload_file_id';
    $selTbCcCode   = isset($tbCols['cc_code']) ? 'tb.cc_code AS source_cc_code' : (isset($tbCols['cost_center_code']) ? 'tb.cost_center_code AS source_cc_code' : 'NULL::varchar AS source_cc_code');

    $baseSql = "
        SELECT tb.id AS tb_id,
               tb.acc_code,
               tb.description AS account_description,
               tb.company_code,
               tb.division_code,
               tb.location_code,
               {$selSrcSheet},
               {$selSrcFile},
               {$selGrpHdr},
               {$selGrpCode},
               {$selGrpDesc},
               {$selOpenBal},
               {$selOpenSign},
               {$selStatus},
               {$selUploadId},
               {$selUploadFile},
               {$selTbCcCode},
               tb.period_id,
               tb.period_code,
               COALESCE(tb.closing_balance, 0) AS closing_balance,
               tb.closing_balance_sign_d_c,
               COALESCE(tb.transacted_debit, 0) AS transacted_debit,
               COALESCE(tb.transacted_credit, 0) AS transacted_credit
        FROM public.trial_balance tb
        WHERE {$whereSql}
        ORDER BY tb.acc_code ASC, tb.id ASC
    ";

    try {
        $stmt = $custPdo->prepare($baseSql);
        $stmt->execute($params);
        $tbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        throw wrapCustomerDbQueryException($e, 'trial_balance');
    }

    // Fetch active mappings for this company strictly from Customer DB (no cross-DB JOIN)
    $mapWhere = "m.is_active = TRUE";
    $mapParams = [];
    if ($companyCode !== '') {
        $mapWhere .= " AND LOWER(m.company_code) = LOWER(:comp)";
        $mapParams[':comp'] = $companyCode;
    }
    $mapSql = "
        SELECT m.id AS mapping_id,
               m.acc_code,
               m.location_code,
               m.period_id,
               m.period_code,
               m.tb_id,
               m.pl_group_id,
               m.cost_center_id,
               m.expense_id,
               m.mis_master_id,
               m.schedule_iii_group_id,
               m.costing_basis_id,
               m.allocation_ratio,
               m.allocation_percentage,
               m.allocated_amount,
               m.mapping_status,
               m.version,
               m.notes,
               m.created_by,
               m.updated_by,
               m.updated_at
        FROM public.trial_balance_mappings m
        WHERE {$mapWhere}
        ORDER BY m.version DESC, m.id ASC
    ";
    $mapStmt = $custPdo->prepare($mapSql);
    $mapStmt->execute($mapParams);
    $allMappings = $mapStmt->fetchAll(PDO::FETCH_ASSOC);

    // Enrich customer mappings with Global Masters (first 3) + Customer Masters (next 3)
    $globalMaps = fetchGlobalMasterLookupMaps();
    $custMasterMaps = fetchGlobalClassificationLookupMaps(null, $companyCode);

    $companyDefaultsByAcc = [];
    $plantOverridesByKey = [];
    $activeRuleLinesByRuleKey = [];

    foreach ($allMappings as $m) {
        $pl   = !empty($m['pl_group_id']) ? ($globalMaps['pl'][(int)$m['pl_group_id']] ?? null) : null;
        $cc   = !empty($m['cost_center_id']) ? ($globalMaps['cc'][(int)$m['cost_center_id']] ?? null) : null;
        $noe  = !empty($m['expense_id']) ? ($globalMaps['noe'][(int)$m['expense_id']] ?? null) : null;
        $mis  = !empty($m['mis_master_id']) ? ($custMasterMaps['mis'][(int)$m['mis_master_id']] ?? null) : null;
        $sch3 = !empty($m['schedule_iii_group_id']) ? ($custMasterMaps['schedule_iii'][(int)$m['schedule_iii_group_id']] ?? null) : null;
        $cb   = !empty($m['costing_basis_id']) ? ($custMasterMaps['costing_basis'][(int)$m['costing_basis_id']] ?? null) : null;

        $m['pl_group_code'] = $pl['pl_group_code'] ?? null;
        $m['pl_group_name'] = $pl['pl_group_name'] ?? null;
        $m['pl_status'] = $pl['status'] ?? (!empty($m['pl_group_id']) ? 'Missing' : null);
        $m['cc_code'] = $cc['cc_code'] ?? null;
        $m['cc_name'] = $cc['cc_name'] ?? null;
        $m['cc_status'] = $cc['status'] ?? (!empty($m['cost_center_id']) ? 'Missing' : null);
        $m['expense_code'] = $noe['expense_code'] ?? null;
        $m['nature_of_expense'] = $noe['nature_of_expense'] ?? null;
        $m['expense_category'] = $noe['expense_category'] ?? null;
        $m['noe_status'] = $noe['status'] ?? (!empty($m['expense_id']) ? 'Missing' : null);

        $m['mis_code'] = $mis['code'] ?? null;
        $m['mis_name'] = $mis['name'] ?? null;
        $m['mis_type'] = $mis['mis_type'] ?? null;
        $m['mis_hierarchy_path'] = $mis['hierarchy_path'] ?? null;
        $m['mis_status'] = !empty($m['mis_master_id'])
            ? (($mis && empty($mis['deleted_at']) && !empty($mis['is_active']) && empty($mis['is_header']) && !empty($mis['is_posting_allowed'])) ? 'Active' : 'Inactive')
            : null;

        $m['schedule_iii_code'] = $sch3['code'] ?? null;
        $m['schedule_iii_name'] = $sch3['name'] ?? null;
        $m['schedule_iii_type'] = $sch3['schedule_type'] ?? null;
        $m['schedule_iii_division'] = $sch3['schedule_division'] ?? null;
        $m['schedule_iii_hierarchy_path'] = $sch3['hierarchy_path'] ?? null;
        $m['sch3_status'] = !empty($m['schedule_iii_group_id'])
            ? (($sch3 && empty($sch3['deleted_at']) && !empty($sch3['is_active']) && empty($sch3['is_header']) && !empty($sch3['is_posting_allowed'])) ? 'Active' : 'Inactive')
            : null;

        $m['costing_basis_code'] = $cb['code'] ?? null;
        $m['costing_basis_name'] = $cb['name'] ?? null;
        $m['cb_cost_nature'] = $cb['cost_nature'] ?? null;
        $m['cb_cost_element'] = $cb['cost_element'] ?? null;
        $m['cb_cost_behavior'] = $cb['cost_behavior'] ?? null;
        $m['cb_functional_area'] = $cb['functional_area'] ?? null;
        $m['cb_allocation_required'] = $cb ? !empty($cb['allocation_required']) : null;
        $m['cb_allocation_method'] = $cb['allocation_method'] ?? null;
        $m['cb_include_in_product_cost'] = $cb ? !empty($cb['include_in_product_cost']) : null;
        $m['cb_include_in_cost_sheet'] = $cb ? !empty($cb['include_in_cost_sheet']) : null;
        $m['cb_status'] = !empty($m['costing_basis_id'])
            ? (($cb && empty($cb['deleted_at']) && !empty($cb['is_active'])) ? 'Active' : 'Inactive')
            : null;

        $acc = strtoupper(trim($m['acc_code']));
        $loc = strtoupper(trim((string)($m['location_code'] ?? '')));
        if ($loc === 'COMPANY') {
            $loc = '';
        }
        $m['mapping_scope'] = ($loc === '') ? 'Company Default' : 'Plant Override';

        if ($loc === '') {
            $companyDefaultsByAcc[$acc][] = $m;
            $ruleKey = $acc . '|COMPANY|' . (int)($m['period_id'] ?? 0);
        } else {
            $plantOverridesByKey[$acc . '|' . $loc][] = $m;
            $ruleKey = $acc . '|' . $loc . '|' . (int)($m['period_id'] ?? 0);
        }
        $activeRuleLinesByRuleKey[$ruleKey][] = $m;
    }

    // Separate operational plant rows vs Conso rows first
    $availablePlantsMap = [];
    $operationalRaw = [];
    $consoRaw = [];

    foreach ($tbRows as $r) {
        $plantInfo = resolveTbRowPlantAndConso($r);
        $r['_resolved_plant'] = $plantInfo['plant_code'];
        $r['_is_conso'] = $plantInfo['is_conso'];
        if ($plantInfo['is_conso']) {
            $consoRaw[] = $r;
        } else {
            if ($plantInfo['plant_code'] !== '' && $plantInfo['plant_code'] !== 'DEFAULT') {
                $availablePlantsMap[$plantInfo['plant_code']] = true;
            }
            $operationalRaw[] = $r;
        }
    }
    $availablePlants = array_keys($availablePlantsMap);
    sort($availablePlants);

    $buildEnrichedRow = static function (array $r) use ($companyDefaultsByAcc, $plantOverridesByKey): array {
        $accCode = strtoupper(trim($r['acc_code']));
        $plantCode = $r['_resolved_plant'];
        $rowPeriodId = !empty($r['period_id']) ? (int)$r['period_id'] : null;

        $cls = classifyTbAccount($r);
        $resolved = resolveEffectiveMappingsForAccount($accCode, $plantCode, $rowPeriodId, $companyDefaultsByAcc, $plantOverridesByKey);
        $mappings = $cls['is_header'] ? [] : $resolved['mappings'];
        $computedStatus = computeTbRowMappingStatus($cls, $mappings);
        $sixBreakdown = computeTbSixMasterBreakdown($cls, $mappings);

        return [
            'tb_id'                   => (int)$r['tb_id'],
            'acc_code'                => $accCode,
            'account_description'     => $r['account_description'],
            'company_code'            => $r['company_code'],
            'division_code'           => $r['division_code'],
            'location_code'           => $r['location_code'],
            'source_sheet_name'       => $r['source_sheet_name'],
            'source_file_name'        => $r['source_file_name'] ?? null,
            'source_cc_code'          => $r['source_cc_code'] ?? null,
            'plant_code'              => $plantCode,
            'is_conso'                => !empty($r['_is_conso']),
            'is_header'               => $cls['is_header'],
            'account_category'        => $cls['category'],
            'requires_pl_group'       => $cls['requires_pl_group'],
            'requires_expense_nature' => $cls['requires_expense_nature'],
            'requires_cost_center'    => $cls['requires_cost_center'],
            'requires_mis_group'      => $cls['requires_mis_group'],
            'requires_schedule_iii'   => $cls['requires_schedule_iii'],
            'expected_schedule_type'  => $cls['expected_schedule_type'],
            'requires_costing_basis'  => $cls['requires_costing_basis'],
            'group_header'            => $r['group_header'],
            'group_header_code'       => $r['group_header_code'],
            'group_header_description'=> $r['group_header_description'],
            'opening_balance'         => (float)$r['opening_balance'],
            'opening_sign'            => $r['opening_balance_sign_d_c'] ?? null,
            'closing_balance'         => (float)$r['closing_balance'],
            'closing_sign'            => $r['closing_balance_sign_d_c'],
            'transacted_debit'        => (float)$r['transacted_debit'],
            'transacted_credit'       => (float)$r['transacted_credit'],
            'period_id'               => $r['period_id'],
            'period_code'             => $r['period_code'],
            'upload_id'               => $r['upload_id'],
            'upload_file_id'          => $r['upload_file_id'] ?? null,
            'status'                   => $computedStatus,
            'six_master_status'        => $sixBreakdown['six_master_status'],
            'classification_statuses'  => $sixBreakdown['classification_statuses'],
            'inactive_master_warnings' => $sixBreakdown['inactive_master_warnings'] ?? [],
            'missing_masters'          => $sixBreakdown['missing_masters'],
            'has_cc_exception'         => $sixBreakdown['has_cc_exception'],
            'is_approved'              => $sixBreakdown['is_approved'],
            'mapping_scope'           => $resolved['mapping_scope'],
            'has_company_default'     => $resolved['has_company_default'],
            'mapping_count'           => count($mappings),
            'mappings'                => $mappings
        ];
    };

    $allPlantItems = array_map($buildEnrichedRow, $operationalRaw);
    $allConsoItems = array_map($buildEnrichedRow, $consoRaw);

    $consoRecon = buildConsoVsPlantReconciliation($allPlantItems, $allConsoItems);

    // Choose dataset based on Plant filter: 'CONSO' views consolidated sheet separately; otherwise operational plants
    $sourceDataset = ($plantFilter === 'CONSO') ? $allConsoItems : $allPlantItems;

    // Filter dataset by selected single plant (if not ALL and not CONSO) BEFORE KPI calculation
    if ($plantFilter !== '' && $plantFilter !== 'ALL' && $plantFilter !== 'CONSO') {
        $sourceDataset = array_values(array_filter($sourceDataset, fn($item) => strtoupper($item['plant_code']) === $plantFilter));
    }

    // Calculate summary metrics across ALL rows in the active plant/period scope (independent of pagination)
    // Never count non-posting header rows as unmapped exceptions; count distinct split rules without double-counting
    $summary = [
        'total_accounts'                    => 0,
        'distinct_gl_accounts'              => 0,
        'mapped'                            => 0,
        'fully_mapped'                      => 0,
        'partially_mapped'                  => 0,
        'fully_classified'                  => 0,
        'partially_classified'              => 0,
        'suggested_accounts'                => 0,
        'approved_accounts'                 => 0,
        'cost_center_allocation_exceptions' => 0,
        'unmapped'                          => 0,
        'unmapped_exceptions'               => 0,
        'pending'                           => 0,
        'pending_review'                    => 0,
        'invalid'                           => 0,
        'inactive_reference_accounts'       => 0,
        'active_split_rules'                => 0,
        'total_active_allocation_rules'     => 0,
        'company_defaults_count'            => count($companyDefaultsByAcc),
        'plant_overrides_count'             => count($plantOverridesByKey),
        'headers_excluded_count'            => 0,
        'conso_row_count'                   => count($consoRaw)
    ];

    $suggestCtx = null;
    if (!$skipSuggestCount) {
        $suggestCtx = [
            'global_opts'     => getMasterMappingOptions(null, $companyCode),
            'global_maps'     => $globalMaps,
            'cust_maps'       => $custMasterMaps,
            'hist_by_acc_loc' => [],
            'hist_by_desc'    => [],
        ];
        // Pre-populate historical suggestion map from active mapped rows in memory (fast, zero extra DB queries when possible)
        foreach ($allMappings as $hm) {
            if (strcasecmp((string)($hm['mapping_status'] ?? ''), 'Mapped') !== 0) continue;
            $hAcc = strtoupper(trim((string)$hm['acc_code']));
            $hLoc = strtoupper(trim((string)($hm['location_code'] ?? '')));
            if ($hLoc === 'COMPANY') $hLoc = '';
            $suggestCtx['hist_by_acc_loc'][$hAcc . '|' . $hLoc][] = $hm;
        }
    }

    $distinctGlMap = [];
    foreach ($sourceDataset as &$item) {
        if ($item['is_header']) {
            $summary['headers_excluded_count']++;
            continue;
        }
        $summary['total_accounts']++;
        $distinctGlMap[$item['acc_code']] = true;

        $st = $item['status'];
        if ($st === 'Fully Mapped') {
            $summary['fully_mapped']++;
            $summary['mapped']++;
        } elseif ($st === 'Partially Mapped') {
            $summary['partially_mapped']++;
            $summary['unmapped_exceptions']++;
        } elseif ($st === 'Pending Review') {
            $summary['pending_review']++;
            $summary['pending']++;
        } elseif ($st === 'Invalid') {
            $summary['invalid']++;
            $summary['unmapped_exceptions']++;
        } else {
            $summary['unmapped']++;
            $summary['unmapped_exceptions']++;
        }

        $sixSt = $item['six_master_status'];
        if ($sixSt === 'Fully Classified') {
            $summary['fully_classified']++;
        } elseif ($sixSt === 'Partially Classified') {
            $summary['partially_classified']++;
        }
        if (!empty($item['is_approved'])) {
            $summary['approved_accounts']++;
        }
        if (!empty($item['has_cc_exception'])) {
            $summary['cost_center_allocation_exceptions']++;
        }
        if (!empty($item['inactive_master_warnings'])) {
            $summary['inactive_reference_accounts']++;
        }
        if ($suggestCtx !== null && in_array($sixSt, ['Unmapped', 'Partially Classified'], true)) {
            $sugEval = evaluateTbRowSixMasterSuggestions($item, $suggestCtx);
            $hasHighMed = in_array($sugEval['confidence'], ['High', 'Medium'], true);
            $item['has_suggestion'] = $hasHighMed;
            if ($hasHighMed) {
                $summary['suggested_accounts']++;
            }
            foreach (($sugEval['master_suggestions'] ?? []) as $mk => $ms) {
                if (($item['classification_statuses'][$mk] ?? '') === 'Unmapped' && !empty($ms['suggested_id'])) {
                    $item['classification_statuses'][$mk] = 'Suggested';
                }
            }
        } else {
            $item['has_suggestion'] = ($sixSt === 'Pending Review');
            if ($sixSt === 'Pending Review') {
                $summary['suggested_accounts']++;
            }
        }
    }
    unset($item);
    $summary['distinct_gl_accounts'] = count($distinctGlMap);

    // Count distinct active multi-CC split rule sets & total active CC allocation rule sets (deduplicated per account + scope)
    $splitRulesCount = 0;
    $totalActiveCcRules = 0;
    foreach ($activeRuleLinesByRuleKey as $lines) {
        $ccCount = 0;
        foreach ($lines as $ln) {
            if (!empty($ln['cost_center_id'])) $ccCount++;
        }
        if ($ccCount > 0) $totalActiveCcRules++;
        if ($ccCount > 1) $splitRulesCount++;
    }
    $summary['active_split_rules'] = $splitRulesCount;
    $summary['total_active_allocation_rules'] = $totalActiveCcRules;
    $summary['mapping_coverage_percent'] = $summary['total_accounts'] > 0
        ? round(($summary['fully_mapped'] / $summary['total_accounts']) * 100.0, 2)
        : 0.0;
    $summary['six_master_coverage_percent'] = $summary['total_accounts'] > 0
        ? round(($summary['fully_classified'] / $summary['total_accounts']) * 100.0, 2)
        : 0.0;

    // Now apply search, account category, header visibility, master filters, and status filters for table display
    $deskRows = [];
    foreach ($sourceDataset as $item) {
        if ($item['is_header'] && !$includeHeaders) {
            continue;
        }
        if ($search !== '') {
            $q = mb_strtolower($search);
            $haystack = mb_strtolower($item['acc_code'] . ' ' . ($item['account_description'] ?? '') . ' ' . ($item['group_header'] ?? ''));
            if (!str_contains($haystack, $q)) {
                continue;
            }
        }
        if ($accountCategory !== '' && strcasecmp($accountCategory, 'ALL') !== 0) {
            if (stripos($item['account_category'], $accountCategory) === false) {
                continue;
            }
        }
        if ($filterPlId !== null || $filterMisId !== null || $filterSch3Id !== null || $filterCbId !== null) {
            $maps = $item['mappings'] ?? [];
            $matchedMaster = false;
            foreach ($maps as $mm) {
                $ok = true;
                if ($filterPlId !== null && (int)($mm['pl_group_id'] ?? 0) !== $filterPlId) $ok = false;
                if ($filterMisId !== null && (int)($mm['mis_master_id'] ?? 0) !== $filterMisId) $ok = false;
                if ($filterSch3Id !== null && (int)($mm['schedule_iii_group_id'] ?? 0) !== $filterSch3Id) $ok = false;
                if ($filterCbId !== null && (int)($mm['costing_basis_id'] ?? 0) !== $filterCbId) $ok = false;
                if ($ok) { $matchedMaster = true; break; }
            }
            if (!$matchedMaster) continue;
        }
        if ($mappingStatus !== '' && strtoupper($mappingStatus) !== 'ALL') {
            $uFilter = strtoupper($mappingStatus);
            $uSt = strtoupper($item['status']);
            $uSixSt = strtoupper($item['six_master_status']);
            if ($uFilter === 'MAPPED') {
                if ($uSt !== 'FULLY MAPPED' && $uSt !== 'MAPPED') continue;
            } elseif ($uFilter === 'FULLY CLASSIFIED') {
                if ($uSixSt !== 'FULLY CLASSIFIED') continue;
            } elseif ($uFilter === 'PARTIALLY CLASSIFIED') {
                if ($uSixSt !== 'PARTIALLY CLASSIFIED') continue;
            } elseif ($uFilter === 'SUGGESTED') {
                if (empty($item['has_suggestion']) && $uSixSt !== 'PENDING REVIEW') continue;
            } elseif ($uFilter === 'APPROVED') {
                if (empty($item['is_approved'])) continue;
            } elseif ($uFilter === 'INACTIVE_REF') {
                if (empty($item['inactive_master_warnings'])) continue;
            } elseif ($uFilter === 'UNMAPPED_EXCEPTIONS') {
                if (!in_array($uSt, ['UNMAPPED', 'PARTIALLY MAPPED', 'INVALID'], true)) continue;
            } elseif ($uFilter === 'PARTIAL' || $uFilter === 'PARTIALLY MAPPED') {
                if ($uSt !== 'PARTIALLY MAPPED' && $uSixSt !== 'PARTIALLY CLASSIFIED') continue;
            } elseif ($uFilter === 'PENDING' || $uFilter === 'PENDING REVIEW') {
                if ($uSt !== 'PENDING REVIEW' && $uSt !== 'PENDING') continue;
            } else {
                if ($uSt !== $uFilter && $uSixSt !== $uFilter) continue;
            }
        }
        $deskRows[] = $item;
    }

    $totalFiltered = count($deskRows);
    $paginatedRows = array_slice($deskRows, $offset, $limit);

    return [
        'summary'              => $summary,
        'available_plants'     => $availablePlants,
        'conso_reconciliation' => $consoRecon,
        'records'              => $paginatedRows,
        'total_records'        => $totalFiltered,
        'page'                 => $page,
        'limit'                => $limit,
        'total_pages'          => ceil($totalFiltered / $limit) ?: 1
    ];
}

/**
 * Validates Cost Center 1:Many allocations & referenced global masters server-side.
 * Used cleanly across save, bulk_map, and API validation endpoints.
 */
function validateCostCenterAllocations(PDO $globalPdo, array $allocations, array $options = []): array {
    ensureGlobalMasterTablesExist($globalPdo);
    $defaultPlId   = isset($options['pl_group_id']) && (int)$options['pl_group_id'] > 0 ? (int)$options['pl_group_id'] : null;
    $defaultExpId  = isset($options['expense_id']) && (int)$options['expense_id'] > 0 ? (int)$options['expense_id'] : null;
    $defaultMisId  = isset($options['mis_master_id']) && (int)$options['mis_master_id'] > 0 ? (int)$options['mis_master_id'] : null;
    $defaultSch3Id = isset($options['schedule_iii_group_id']) && (int)$options['schedule_iii_group_id'] > 0 ? (int)$options['schedule_iii_group_id'] : null;
    $defaultCbId   = isset($options['costing_basis_id']) && (int)$options['costing_basis_id'] > 0 ? (int)$options['costing_basis_id'] : null;
    $defaultNotes  = trim((string)($options['notes'] ?? ''));

    $custPdo = ($options['cust_pdo'] ?? null) instanceof PDO ? $options['cust_pdo'] : null;
    $tbClassification = is_array($options['tb_classification'] ?? null) ? $options['tb_classification'] : [];
    $companyCode = trim((string)($options['company_code'] ?? ''));

    if (empty($allocations)) {
        throw new MasterValidationException("At least one classification or allocation line is required.", 'allocations');
    }

    // Preload lookup maps ONCE per call (zero N+1 queries inside allocation or bulk loops)
    $globalMaps = !empty($options['preloaded_global_maps'])
        ? $options['preloaded_global_maps']
        : fetchGlobalMasterLookupMaps($globalPdo);
    $clsMaps = !empty($options['preloaded_cls_maps'])
        ? $options['preloaded_cls_maps']
        : fetchGlobalClassificationLookupMaps($globalPdo, '');
    $tbCat = (string)($tbClassification['category'] ?? '');
    $isBsAcc = str_starts_with($tbCat, 'Balance Sheet');
    $isRevAcc = ($tbCat === 'Revenue / Income');

    $totalPercentage = 0.0;
    $hasCostCenters = false;
    $seenCostCenterIds = [];
    $validated = [];

    foreach ($allocations as $idx => $alloc) {
        $plId  = array_key_exists('pl_group_id', $alloc)
            ? ((int)$alloc['pl_group_id'] > 0 ? (int)$alloc['pl_group_id'] : null)
            : $defaultPlId;
        $ccId  = isset($alloc['cost_center_id']) && (int)$alloc['cost_center_id'] > 0 ? (int)$alloc['cost_center_id'] : null;
        if (array_key_exists('expense_id', $alloc) || array_key_exists('nature_of_expense_id', $alloc)) {
            $rawExp = $alloc['expense_id'] ?? ($alloc['nature_of_expense_id'] ?? null);
            $expId = ((int)$rawExp > 0) ? (int)$rawExp : null;
        } else {
            $expId = $defaultExpId;
        }
        $misId = array_key_exists('mis_master_id', $alloc)
            ? ((int)$alloc['mis_master_id'] > 0 ? (int)$alloc['mis_master_id'] : null)
            : $defaultMisId;
        $sch3Id = array_key_exists('schedule_iii_group_id', $alloc)
            ? ((int)$alloc['schedule_iii_group_id'] > 0 ? (int)$alloc['schedule_iii_group_id'] : null)
            : $defaultSch3Id;
        $cbId = array_key_exists('costing_basis_id', $alloc)
            ? ((int)$alloc['costing_basis_id'] > 0 ? (int)$alloc['costing_basis_id'] : null)
            : $defaultCbId;

        if (!$plId && !$ccId && !$expId && !$misId && !$sch3Id && !$cbId) {
            throw new MasterValidationException("Allocation row " . ($idx + 1) . " must specify at least one classification across the Six Masters.", 'allocations');
        }

        $pct = isset($alloc['allocation_percentage']) && $alloc['allocation_percentage'] !== ''
            ? (float)$alloc['allocation_percentage']
            : (isset($alloc['allocation_ratio']) ? ((float)$alloc['allocation_ratio'] * 100.0) : 100.0);
        $ratio = isset($alloc['allocation_ratio']) && $alloc['allocation_ratio'] !== ''
            ? (float)$alloc['allocation_ratio']
            : round($pct / 100.0, 10);
        $amount = (float)($alloc['allocated_amount'] ?? 0.0);

        if ($ccId !== null) {
            $hasCostCenters = true;
            if (isset($seenCostCenterIds[$ccId])) {
                throw new MasterValidationException("Duplicate Cost Center selected in split allocations (Cost Center ID {$ccId}). Each split row must use a distinct Cost Center.", 'allocations');
            }
            $seenCostCenterIds[$ccId] = true;
            if ($pct < 0) {
                throw new MasterValidationException("Negative allocation percentages are prohibited (Row " . ($idx + 1) . ": {$pct}%).", 'allocations');
            }
            if ($pct <= 0) {
                throw new MasterValidationException("Zero allocation percentages are prohibited (Row " . ($idx + 1) . ": {$pct}%).", 'allocations');
            }
            if ($pct > 100) {
                throw new MasterValidationException("Allocation percentage cannot exceed 100.00% on a single row (Row " . ($idx + 1) . ": {$pct}%).", 'allocations');
            }
            $totalPercentage += $pct;
        }

        if ($plId) {
            $pl = $globalMaps['pl'][$plId] ?? null;
            if (!$pl || strtoupper((string)($pl['status'] ?? '')) !== 'ACTIVE') {
                throw new MasterValidationException("Specified Global P&L Group (ID {$plId}) is not active or does not exist.", 'pl_group_id');
            }
        }
        if ($ccId) {
            $cc = $globalMaps['cc'][$ccId] ?? null;
            if (!$cc || strtoupper((string)($cc['status'] ?? '')) !== 'ACTIVE') {
                throw new MasterValidationException("Specified Global Cost Center (ID {$ccId}) is not active or does not exist.", 'allocations');
            }
        }
        if ($expId) {
            $exp = $globalMaps['noe'][$expId] ?? null;
            if (!$exp || strtoupper((string)($exp['status'] ?? '')) !== 'ACTIVE') {
                throw new MasterValidationException("Specified Global Nature of Expense (ID {$expId}) is not active or does not exist.", 'expense_id');
            }
        }

        if ($misId || $sch3Id || $cbId) {
            validateCustomerClassificationMasters($globalPdo, $misId, $sch3Id, $cbId, $tbClassification, $companyCode, $clsMaps);
        }

        $validated[] = [
            'pl_group_id'           => $plId,
            'cost_center_id'        => $ccId,
            'expense_id'            => $expId,
            'mis_master_id'         => $misId,
            'schedule_iii_group_id' => $sch3Id,
            'costing_basis_id'      => $cbId,
            'allocation_ratio'      => $ratio,
            'allocation_percentage' => $pct,
            'allocated_amount'      => $amount,
            'notes'                 => trim((string)($alloc['notes'] ?? $defaultNotes))
        ];
    }

    if ($hasCostCenters && abs($totalPercentage - 100.0) > 0.01) {
        throw new MasterValidationException("Sum of Cost Center allocation percentages must equal 100.00% (Current: " . number_format($totalPercentage, 2) . "%).", 'allocations');
    }

    return [
        'valid'              => true,
        'total_percentage'   => round($totalPercentage, 4),
        'has_cost_centers'   => $hasCostCenters,
        'allocations_count'  => count($validated),
        'allocations'        => $validated
    ];
}

/**
 * Retrieves detailed Trial Balance account & mapping state (Company Default + Plant Overrides + effective rule).
 */
function getTrialBalanceAccountMapping(PDO $custPdo, string $companyCode, string $accCode, ?string $plantCode = null, ?int $periodId = null): array {
    $desk = getTrialBalanceMappingDesk($custPdo, [
        'company_code'    => $companyCode,
        'period_id'       => $periodId,
        'plant'           => $plantCode ?? '',
        'include_headers' => true,
        'limit'           => 1000
    ]);

    $normAcc = strtoupper(trim($accCode));
    $normPlant = strtoupper(trim((string)$plantCode));
    $matchingTbRows = array_values(array_filter(
        $desk['records'] ?? [],
        fn($r) => strtoupper((string)$r['acc_code']) === $normAcc && ($normPlant === '' || strtoupper((string)$r['plant_code']) === $normPlant)
    ));

    // Fetch active rules (company default + plant overrides) directly from customer DB
    $stmt = $custPdo->prepare("
        SELECT id, location_code, period_id, period_code, pl_group_id, cost_center_id, expense_id,
               mis_master_id, schedule_iii_group_id, costing_basis_id,
               allocation_ratio, allocation_percentage, allocated_amount, mapping_status, version, notes, updated_at
        FROM public.trial_balance_mappings
        WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(acc_code) = UPPER(:acc) AND is_active = TRUE
        ORDER BY location_code NULLS FIRST, version DESC, id ASC
    ");
    $stmt->execute([':comp' => $companyCode, ':acc' => $normAcc]);
    $rawRules = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $globalMaps = fetchGlobalMasterLookupMaps();
    $custMasterMaps = fetchGlobalClassificationLookupMaps(null, $companyCode);
    $companyDefault = [];
    $plantOverrides = [];
    foreach ($rawRules as $r) {
        $pl   = !empty($r['pl_group_id']) ? ($globalMaps['pl'][(int)$r['pl_group_id']] ?? null) : null;
        $cc   = !empty($r['cost_center_id']) ? ($globalMaps['cc'][(int)$r['cost_center_id']] ?? null) : null;
        $noe  = !empty($r['expense_id']) ? ($globalMaps['noe'][(int)$r['expense_id']] ?? null) : null;
        $mis  = !empty($r['mis_master_id']) ? ($custMasterMaps['mis'][(int)$r['mis_master_id']] ?? null) : null;
        $sch3 = !empty($r['schedule_iii_group_id']) ? ($custMasterMaps['schedule_iii'][(int)$r['schedule_iii_group_id']] ?? null) : null;
        $cb   = !empty($r['costing_basis_id']) ? ($custMasterMaps['costing_basis'][(int)$r['costing_basis_id']] ?? null) : null;

        $r['pl_group_code'] = $pl['pl_group_code'] ?? null;
        $r['pl_group_name'] = $pl['pl_group_name'] ?? null;
        $r['cc_code'] = $cc['cc_code'] ?? null;
        $r['cc_name'] = $cc['cc_name'] ?? null;
        $r['expense_code'] = $noe['expense_code'] ?? null;
        $r['nature_of_expense'] = $noe['nature_of_expense'] ?? null;
        $r['mis_code'] = $mis['code'] ?? null;
        $r['mis_name'] = $mis['name'] ?? null;
        $r['mis_hierarchy_path'] = $mis['hierarchy_path'] ?? null;
        $r['schedule_iii_code'] = $sch3['code'] ?? null;
        $r['schedule_iii_name'] = $sch3['name'] ?? null;
        $r['schedule_iii_type'] = $sch3['schedule_type'] ?? null;
        $r['schedule_iii_division'] = $sch3['schedule_division'] ?? null;
        $r['schedule_iii_hierarchy_path'] = $sch3['hierarchy_path'] ?? null;
        $r['costing_basis_code'] = $cb['code'] ?? null;
        $r['costing_basis_name'] = $cb['name'] ?? null;
        $r['cb_cost_nature'] = $cb['cost_nature'] ?? null;
        $r['cb_functional_area'] = $cb['functional_area'] ?? null;

        $loc = strtoupper(trim((string)($r['location_code'] ?? '')));
        if ($loc === '' || $loc === 'COMPANY') {
            $companyDefault[] = $r;
        } else {
            $plantOverrides[$loc][] = $r;
        }
    }

    return [
        'success'         => true,
        'acc_code'        => $normAcc,
        'company_code'    => $companyCode,
        'tb_rows'         => $matchingTbRows,
        'company_default' => $companyDefault,
        'plant_overrides' => $plantOverrides
    ];
}

/**
 * Returns authoritative summary calculations for Trial Balance desk without pagination skew.
 */
function getTrialBalanceSummary(PDO $custPdo, array $filters = []): array {
    $filters['page'] = 1;
    $filters['limit'] = 1;
    $desk = getTrialBalanceMappingDesk($custPdo, $filters);
    return [
        'success'              => true,
        'summary'              => $desk['summary'],
        'available_plants'     => $desk['available_plants'],
        'conso_reconciliation' => $desk['conso_reconciliation']
    ];
}

/**
 * Returns operational Trial Balance accounts grouped cleanly by Plant code (excluding Conso).
 */
function getPlantWiseTrialBalanceAccounts(PDO $custPdo, array $filters = []): array {
    $filters['page'] = 1;
    $filters['limit'] = 1000;
    $desk = getTrialBalanceMappingDesk($custPdo, $filters);
    $grouped = [];
    foreach ($desk['records'] ?? [] as $row) {
        $p = $row['plant_code'] ?: 'DEFAULT';
        $grouped[$p][] = $row;
    }
    return [
        'success'          => true,
        'available_plants' => $desk['available_plants'],
        'plants'           => $grouped,
        'summary'          => $desk['summary']
    ];
}

/**
 * Returns deduplicated active Cost Center allocation & split rules (never double-counted per duplicate plant).
 */
function getActiveSplitRules(PDO $custPdo, string $companyCode, ?int $periodId = null, ?string $plantCode = null): array {
    ensureCustomerMappingTablesExist($custPdo);
    $sql = "
        SELECT m.id, m.acc_code, m.location_code, m.period_id, m.period_code,
               m.pl_group_id, m.cost_center_id, m.expense_id,
               m.mis_master_id, m.schedule_iii_group_id, m.costing_basis_id,
               m.allocation_ratio, m.allocation_percentage, m.mapping_status, m.version, m.notes
        FROM public.trial_balance_mappings m
        WHERE LOWER(m.company_code) = LOWER(:comp)
          AND m.is_active = TRUE
          AND m.cost_center_id IS NOT NULL
        ORDER BY m.acc_code ASC, m.location_code NULLS FIRST, m.id ASC
    ";
    $stmt = $custPdo->prepare($sql);
    $stmt->execute([':comp' => $companyCode]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $globalMaps = fetchGlobalMasterLookupMaps();
    $custMasterMaps = fetchGlobalClassificationLookupMaps(null, $companyCode);
    $rules = [];
    foreach ($rows as $r) {
        $loc = strtoupper(trim((string)($r['location_code'] ?? '')));
        if ($loc === 'COMPANY') $loc = '';
        if ($periodId !== null && $periodId > 0 && !empty($r['period_id']) && (int)$r['period_id'] !== $periodId) {
            continue;
        }
        if ($plantCode !== null && $plantCode !== '' && strtoupper($plantCode) !== 'ALL' && $loc !== '' && strcasecmp($loc, $plantCode) !== 0) {
            continue;
        }
        $key = strtoupper($r['acc_code']) . '|' . ($loc !== '' ? $loc : 'COMPANY') . '|' . (int)($r['period_id'] ?? 0);
        if (!isset($rules[$key])) {
            $pl   = !empty($r['pl_group_id']) ? ($globalMaps['pl'][(int)$r['pl_group_id']] ?? null) : null;
            $mis  = !empty($r['mis_master_id']) ? ($custMasterMaps['mis'][(int)$r['mis_master_id']] ?? null) : null;
            $sch3 = !empty($r['schedule_iii_group_id']) ? ($custMasterMaps['schedule_iii'][(int)$r['schedule_iii_group_id']] ?? null) : null;
            $cb   = !empty($r['costing_basis_id']) ? ($custMasterMaps['costing_basis'][(int)$r['costing_basis_id']] ?? null) : null;
            $rules[$key] = [
                'acc_code'       => strtoupper($r['acc_code']),
                'mapping_scope'  => $loc !== '' ? 'Plant Override' : 'Company Default',
                'location_code'  => $loc !== '' ? $loc : null,
                'period_id'      => $r['period_id'],
                'period_code'    => $r['period_code'],
                'version'        => (int)$r['version'],
                'mapping_status' => $r['mapping_status'],
                'pl_group_code'  => $pl['pl_group_code'] ?? null,
                'pl_group_name'  => $pl['pl_group_name'] ?? null,
                'mis_code'       => $mis['code'] ?? null,
                'mis_name'       => $mis['name'] ?? null,
                'schedule_iii_code' => $sch3['code'] ?? null,
                'schedule_iii_name' => $sch3['name'] ?? null,
                'costing_basis_code'=> $cb['code'] ?? null,
                'costing_basis_name'=> $cb['name'] ?? null,
                'splits'         => []
            ];
        }
        $cc = $globalMaps['cc'][(int)$r['cost_center_id']] ?? null;
        $rules[$key]['splits'][] = [
            'cost_center_id'        => (int)$r['cost_center_id'],
            'cc_code'               => $cc['cc_code'] ?? null,
            'cc_name'               => $cc['cc_name'] ?? null,
            'allocation_percentage' => (float)$r['allocation_percentage'],
            'allocation_ratio'      => (float)$r['allocation_ratio']
        ];
    }

    return [
        'success'     => true,
        'total_rules' => count($rules),
        'multi_split_rules' => count(array_filter($rules, fn($rl) => count($rl['splits']) > 1)),
        'rules'       => array_values($rules)
    ];
}

/**
 * Returns strictly unmapped Trial Balance accounts.
 */
function getUnmappedTrialBalanceAccounts(PDO $custPdo, array $filters = []): array {
    $filters['mapping_status'] = 'Unmapped';
    return getTrialBalanceMappingDesk($custPdo, $filters);
}

/**
 * Maps a Trial Balance account to P&L Group, Cost Center(s), and Nature of Expense.
 * Supports Company-Level Default (location_code = '') and Plant-Level Override (location_code = plant)
 * plus 1:1 and 1:many multi-Cost-Center splits with strict validation.
 */
function saveTrialBalanceAccountMapping(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $customerCode = trim((string)($data['customer_code'] ?? $userContext['customer_code'] ?? ''));
    $divisionCode = trim((string)($data['division_code'] ?? $userContext['division_code'] ?? ''));
    $accCode = strtoupper(trim((string)($data['acc_code'] ?? '')));
    $tbId = isset($data['tb_id']) && (int)$data['tb_id'] > 0 ? (int)$data['tb_id'] : null;
    $periodId = isset($data['period_id']) && $data['period_id'] !== '' ? (int)$data['period_id'] : null;
    $periodCode = trim((string)($data['period_code'] ?? ''));
    $notes = trim((string)($data['notes'] ?? ''));
    $userId = (int)($userContext['user_id'] ?? 0);

    // Mapping scope: COMPANY (empty location_code) vs PLANT (explicit plant location_code)
    $scopeRaw = strtoupper(trim((string)($data['mapping_scope'] ?? '')));
    $locRaw = trim((string)($data['location_code'] ?? $data['plant_code'] ?? ''));
    if ($scopeRaw === 'COMPANY' || strcasecmp($locRaw, 'COMPANY') === 0 || strcasecmp($locRaw, 'ALL') === 0 || strcasecmp($locRaw, 'DEFAULT') === 0) {
        $targetLocationCode = null;
    } elseif ($locRaw !== '') {
        if (strcasecmp($locRaw, 'Conso') === 0) {
            throw new InvalidArgumentException("Consolidated ('Conso') rows cannot be overridden directly; map company-level or plant-level records.");
        }
        $targetLocationCode = strtoupper($locRaw);
    } else {
        $targetLocationCode = null;
    }

    $reqStatus = ucfirst(strtolower(trim((string)($data['mapping_status'] ?? 'Mapped'))));
    if (!in_array($reqStatus, ['Mapped', 'Pending'], true)) {
        $reqStatus = 'Mapped';
    }
    $allowOverwrite = !array_key_exists('allow_overwrite', $data) || !empty($data['allow_overwrite']);

    if ($companyCode === '') {
        throw new InvalidArgumentException("Company context is required for Trial Balance mapping.");
    }
    if ($accCode === '') {
        throw new InvalidArgumentException("Account Code (acc_code) cannot be empty.");
    }

    // Ensure Customer DB tables exist (Migration 010 + 012)
    ensureCustomerMappingTablesExist($custPdo);

    // Fetch TB row metadata for classification rules (Non-Posting Header block & Balance Sheet vs P&L checks)
    $tbRow = null;
    try {
        if ($tbId !== null && $tbId > 0) {
            $tbStmt = $custPdo->prepare("SELECT * FROM public.trial_balance WHERE id = :tid LIMIT 1");
            $tbStmt->execute([':tid' => $tbId]);
            $tbRow = $tbStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$tbRow) {
            $tbSql = "SELECT * FROM public.trial_balance WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(acc_code) = UPPER(:acc)";
            $tbP = [':comp' => $companyCode, ':acc' => $accCode];
            if ($periodId !== null && $periodId > 0) {
                $tbSql .= " AND period_id = :pid";
                $tbP[':pid'] = $periodId;
            }
            $tbSql .= " ORDER BY id ASC LIMIT 1";
            $tbStmt = $custPdo->prepare($tbSql);
            $tbStmt->execute($tbP);
            $tbRow = $tbStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $e) {
        // Proceed gracefully if TB lookup is unavailable in synthetic isolated tests
    }

    $tbClassification = $tbRow ? classifyTbAccount($tbRow) : [];
    if (!empty($tbClassification['is_header'])) {
        throw new InvalidArgumentException("Account '{$accCode}' is a Non-Posting Header / section row and cannot be mapped.");
    }

    $scopeWhere = ($targetLocationCode === null)
        ? "COALESCE(NULLIF(UPPER(TRIM(location_code)), 'COMPANY'), '') = ''"
        : "UPPER(TRIM(location_code)) = UPPER(:loc)";

    // Load current active rows in this exact scope to support independent/partial editing cleanly
    $existingStmt = $custPdo->prepare("
        SELECT id, pl_group_id, cost_center_id, expense_id, mis_master_id, schedule_iii_group_id, costing_basis_id,
               allocation_ratio, allocation_percentage, allocated_amount, notes, approval_status
        FROM public.trial_balance_mappings
        WHERE LOWER(company_code) = LOWER(:comp)
          AND UPPER(acc_code) = UPPER(:acc)
          AND is_active = TRUE
          AND {$scopeWhere}
        ORDER BY id ASC
    ");
    $existParams = [':comp' => $companyCode, ':acc' => $accCode];
    if ($targetLocationCode !== null) {
        $existParams[':loc'] = $targetLocationCode;
    }
    $existingStmt->execute($existParams);
    $existingActiveRows = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
    $existingFirst = $existingActiveRows[0] ?? [];

    $isPartial = !empty($data['partial_update']);
    $resolveOptId = static function (array $keys, $fallback) use ($data, $isPartial) {
        foreach ($keys as $k) {
            if (array_key_exists($k, $data)) {
                $val = $data[$k];
                return ($val !== null && $val !== '' && (int)$val > 0) ? (int)$val : null;
            }
        }
        return $isPartial ? ($fallback !== null && (int)$fallback > 0 ? (int)$fallback : null) : ($fallback !== null && (int)$fallback > 0 ? (int)$fallback : null);
    };

    // Wait: if caller explicitly passed the field key with null/'' -> cleared! If omitted -> preserve existing field in same scope (for independent editing)
    $effPlId   = $resolveOptId(['pl_group_id'], $existingFirst['pl_group_id'] ?? null);
    $effExpId  = $resolveOptId(['expense_id', 'nature_of_expense_id'], $existingFirst['expense_id'] ?? null);
    $effMisId  = $resolveOptId(['mis_master_id'], $existingFirst['mis_master_id'] ?? null);
    $effSch3Id = $resolveOptId(['schedule_iii_group_id'], $existingFirst['schedule_iii_group_id'] ?? null);
    $effCbId   = $resolveOptId(['costing_basis_id'], $existingFirst['costing_basis_id'] ?? null);
    if ($notes === '' && $isPartial && !empty($existingFirst['notes'])) {
        $notes = (string)$existingFirst['notes'];
    }

    // Support explicit multi-allocations OR preserving existing CC splits when only another master was edited independently
    $allocations = [];
    if (isset($data['allocations']) && is_array($data['allocations']) && !empty($data['allocations'])) {
        $allocations = $data['allocations'];
    } elseif (array_key_exists('allocations', $data) && is_array($data['allocations']) && empty($data['allocations']) && !array_key_exists('cost_center_id', $data)) {
        // Explicit empty allocations array: keep 1 header classification row with NULL cost_center_id
        $allocations[] = [
            'pl_group_id'           => $effPlId,
            'cost_center_id'        => null,
            'expense_id'            => $effExpId,
            'mis_master_id'         => $effMisId,
            'schedule_iii_group_id' => $effSch3Id,
            'costing_basis_id'      => $effCbId,
            'allocation_ratio'      => 1.0,
            'allocation_percentage' => 100.0,
            'allocated_amount'      => 0.0,
            'notes'                 => $notes
        ];
    } elseif (array_key_exists('cost_center_id', $data)) {
        $allocations[] = [
            'pl_group_id'           => $effPlId,
            'cost_center_id'        => $data['cost_center_id'],
            'expense_id'            => $effExpId,
            'mis_master_id'         => $effMisId,
            'schedule_iii_group_id' => $effSch3Id,
            'costing_basis_id'      => $effCbId,
            'allocation_ratio'      => $data['allocation_ratio'] ?? 1.0,
            'allocation_percentage' => $data['allocation_percentage'] ?? 100.0,
            'allocated_amount'      => $data['allocated_amount'] ?? 0.0,
            'notes'                 => $notes
        ];
    } elseif (!empty($existingActiveRows)) {
        // Independent partial update (e.g. only MIS, Schedule III, Costing Basis, P&L, or Nature changed) -> preserve existing CC split rows intact!
        foreach ($existingActiveRows as $er) {
            $allocations[] = [
                'pl_group_id'           => $effPlId,
                'cost_center_id'        => $er['cost_center_id'],
                'expense_id'            => $effExpId,
                'mis_master_id'         => $effMisId,
                'schedule_iii_group_id' => $effSch3Id,
                'costing_basis_id'      => $effCbId,
                'allocation_ratio'      => $er['allocation_ratio'] ?? 1.0,
                'allocation_percentage' => $er['allocation_percentage'] ?? 100.0,
                'allocated_amount'      => $er['allocated_amount'] ?? 0.0,
                'notes'                 => $notes !== '' ? $notes : ($er['notes'] ?? '')
            ];
        }
    } else {
        $allocations[] = [
            'pl_group_id'           => $effPlId,
            'cost_center_id'        => null,
            'expense_id'            => $effExpId,
            'mis_master_id'         => $effMisId,
            'schedule_iii_group_id' => $effSch3Id,
            'costing_basis_id'      => $effCbId,
            'allocation_ratio'      => $data['allocation_ratio'] ?? 1.0,
            'allocation_percentage' => $data['allocation_percentage'] ?? 100.0,
            'allocated_amount'      => $data['allocated_amount'] ?? 0.0,
            'notes'                 => $notes
        ];
    }

    $globalPdo = getDbConnection();
    $valRes = validateCostCenterAllocations($globalPdo, $allocations, [
        'pl_group_id'           => $effPlId,
        'expense_id'            => $effExpId,
        'mis_master_id'         => $effMisId,
        'schedule_iii_group_id' => $effSch3Id,
        'costing_basis_id'      => $effCbId,
        'notes'                 => $notes,
        'cust_pdo'              => $custPdo,
        'tb_classification'     => $tbClassification,
        'company_code'          => $companyCode,
        'preloaded_global_maps' => $data['_preloaded_global_maps'] ?? [],
        'preloaded_cls_maps'    => $data['_preloaded_cls_maps'] ?? [],
    ]);
    $validatedAllocations = $valRes['allocations'];

    $custPdo->beginTransaction();
    try {
        // Optional guard against unintended overwrite of existing active mapped records
        if (!$allowOverwrite) {
            $existSql = "
                SELECT COUNT(*) FROM public.trial_balance_mappings
                WHERE LOWER(company_code) = LOWER(:comp)
                  AND UPPER(acc_code) = UPPER(:acc)
                  AND is_active = TRUE
                  AND mapping_status = 'Mapped'
                  AND {$scopeWhere}
            ";
            $existStmt = $custPdo->prepare($existSql);
            $ep = [':comp' => $companyCode, ':acc' => $accCode];
            if ($targetLocationCode !== null) $ep[':loc'] = $targetLocationCode;
            $existStmt->execute($ep);
            if ((int)$existStmt->fetchColumn() > 0) {
                throw new RuntimeException("Account '{$accCode}' already has an active mapped classification in this scope. Enable overwrite confirmation to replace it.");
            }
        }

        // Determine version across account history
        $verStmt = $custPdo->prepare("
            SELECT COALESCE(MAX(version), 0) + 1
            FROM public.trial_balance_mappings
            WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(acc_code) = UPPER(:acc)
        ");
        $verStmt->execute([':comp' => $companyCode, ':acc' => $accCode]);
        $nextVersion = (int)$verStmt->fetchColumn() ?: 1;

        // Deactivate only previous active rows for THIS account & THIS scope (keeps Company Default and Plant Override independent!)
        $deactSql = "
            UPDATE public.trial_balance_mappings
            SET is_active = FALSE,
                effective_to = CURRENT_DATE,
                updated_at = CURRENT_TIMESTAMP,
                updated_by = :uid
            WHERE LOWER(company_code) = LOWER(:comp)
              AND UPPER(acc_code) = UPPER(:acc)
              AND is_active = TRUE
              AND {$scopeWhere}
        ";
        $deact = $custPdo->prepare($deactSql);
        $deactParams = [
            ':uid'  => $userId > 0 ? $userId : null,
            ':comp' => $companyCode,
            ':acc'  => $accCode
        ];
        if ($targetLocationCode !== null) {
            $deactParams[':loc'] = $targetLocationCode;
        }
        $deact->execute($deactParams);

        $insStmt = $custPdo->prepare("
            INSERT INTO public.trial_balance_mappings (
                customer_code, company_code, division_code, location_code,
                period_id, period_code, tb_id, acc_code,
                pl_group_id, cost_center_id, expense_id,
                mis_master_id, schedule_iii_group_id, costing_basis_id,
                allocation_ratio, allocation_percentage, allocated_amount,
                mapping_status, approval_status, suggestion_metadata, is_manually_modified,
                version, effective_from, notes, is_active,
                created_by, updated_by, created_at, updated_at
            ) VALUES (
                :cust, :comp, :div, :loc,
                :pid, :pcode, :tbid, :acc,
                :pl_id, :cc_id, :exp_id,
                :mis_id, :sch3_id, :cb_id,
                :ratio, :pct, :amt,
                :mstat, :apstat, :smeta::jsonb, :mmod,
                :ver, CURRENT_DATE, :notes, TRUE,
                :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            ) RETURNING id
        ");

        $allocInsStmt = $custPdo->prepare("
            INSERT INTO public.trial_balance_cost_centre_allocations (
                mapping_id, cost_centre_global_id, allocation_percentage, allocated_amount,
                created_by, updated_by, created_at, updated_at
            ) VALUES (
                :mid, :ccid, :pct, :amt, :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            )
            ON CONFLICT (mapping_id, cost_centre_global_id) DO UPDATE SET
                allocation_percentage = EXCLUDED.allocation_percentage,
                allocated_amount      = EXCLUDED.allocated_amount,
                updated_by            = EXCLUDED.updated_by,
                updated_at            = CURRENT_TIMESTAMP
        ");

        $reqApprovalStatus = trim((string)($data['approval_status'] ?? ($reqStatus === 'Pending' ? 'Pending Approval' : 'Draft')));
        if (!in_array($reqApprovalStatus, ['Unmapped', 'Suggested', 'Draft', 'Pending Approval', 'Approved', 'Rejected'], true)) {
            $reqApprovalStatus = 'Draft';
        }
        $suggMetaJson = !empty($data['suggestion_metadata']) ? json_encode($data['suggestion_metadata']) : null;
        $isManMod = !empty($data['is_manually_modified']) ? 'true' : 'false';

        $insertedMappingIds = [];
        foreach ($validatedAllocations as $va) {
            $insStmt->execute([
                ':cust'    => $customerCode !== '' ? $customerCode : null,
                ':comp'    => $companyCode,
                ':div'     => $divisionCode !== '' ? $divisionCode : null,
                ':loc'     => $targetLocationCode,
                ':pid'     => $periodId,
                ':pcode'   => $periodCode !== '' ? $periodCode : null,
                ':tbid'    => $tbId,
                ':acc'     => $accCode,
                ':pl_id'   => $va['pl_group_id'],
                ':cc_id'   => $va['cost_center_id'],
                ':exp_id'  => $va['expense_id'],
                ':mis_id'  => $va['mis_master_id'],
                ':sch3_id' => $va['schedule_iii_group_id'],
                ':cb_id'   => $va['costing_basis_id'],
                ':ratio'   => $va['allocation_ratio'],
                ':pct'     => $va['allocation_percentage'],
                ':amt'     => $va['allocated_amount'],
                ':mstat'   => $reqStatus,
                ':apstat'  => $reqApprovalStatus,
                ':smeta'   => $suggMetaJson,
                ':mmod'    => $isManMod,
                ':ver'     => $nextVersion,
                ':notes'   => $va['notes'],
                ':uid'     => $userId > 0 ? $userId : null
            ]);
            $newMappingId = (int)$insStmt->fetchColumn();
            $insertedMappingIds[] = $newMappingId;

            if (!empty($va['cost_center_id']) && (int)$va['cost_center_id'] > 0) {
                $allocInsStmt->execute([
                    ':mid'  => $newMappingId,
                    ':ccid' => (int)$va['cost_center_id'],
                    ':pct'  => (float)($va['allocation_percentage'] ?? 100.0),
                    ':amt'  => (float)($va['allocated_amount'] ?? 0.0),
                    ':uid'  => $userId > 0 ? $userId : null,
                ]);
            }
        }

        // Write immutable field-level change records into trial_balance_mapping_history
        $firstNew = $validatedAllocations[0] ?? [];
        $firstMappingId = $insertedMappingIds[0] ?? null;
        $trackedMasters = [
            'pl_group'           => 'pl_group_id',
            'cost_center'        => 'cost_center_id',
            'nature_of_expense'  => 'expense_id',
            'mis_master'         => 'mis_master_id',
            'schedule_iii_group' => 'schedule_iii_group_id',
            'costing_basis'      => 'costing_basis_id',
        ];
        $histStmt = $custPdo->prepare("
            INSERT INTO public.trial_balance_mapping_history (
                mapping_id, tb_id, acc_code, company_code, division_code, location_code, period_id,
                master_type, previous_value, new_value, action, reason, changed_by, changed_at
            ) VALUES (
                :mid, :tbid, :acc, :comp, :div, :loc, :pid,
                :mtype, :pval, :nval, :act, :rsn, :uid, CURRENT_TIMESTAMP
            )
        ");
        foreach ($trackedMasters as $mType => $colKey) {
            $oldV = isset($existingFirst[$colKey]) && $existingFirst[$colKey] !== null ? (string)$existingFirst[$colKey] : null;
            $newV = isset($firstNew[$colKey]) && $firstNew[$colKey] !== null ? (string)$firstNew[$colKey] : null;
            if ($oldV !== $newV || empty($existingFirst)) {
                $histStmt->execute([
                    ':mid'   => $firstMappingId,
                    ':tbid'  => $tbId,
                    ':acc'   => $accCode,
                    ':comp'  => $companyCode,
                    ':div'   => $divisionCode !== '' ? $divisionCode : null,
                    ':loc'   => $targetLocationCode,
                    ':pid'   => $periodId,
                    ':mtype' => $mType,
                    ':pval'  => $oldV,
                    ':nval'  => $newV,
                    ':act'   => empty($existingFirst) ? 'CREATE' : 'UPDATE',
                    ':rsn'   => $notes !== '' ? $notes : null,
                    ':uid'   => $userId > 0 ? $userId : null,
                ]);
            }
        }

        $custPdo->commit();

        $scopeLabel = $targetLocationCode !== null ? "Plant {$targetLocationCode}" : 'Company Default';
        $firstVal = $validatedAllocations[0] ?? [];
        logMasterAudit('MAP_TRIAL_BALANCE', 'trial_balance_mappings', $accCode, [
            'company_code'          => $companyCode,
            'location_code'         => $targetLocationCode ?? 'COMPANY',
            'acc_code'              => $accCode,
            'pl_group_id'           => $firstVal['pl_group_id'] ?? null,
            'expense_id'            => $firstVal['expense_id'] ?? null,
            'mis_master_id'         => $firstVal['mis_master_id'] ?? null,
            'schedule_iii_group_id' => $firstVal['schedule_iii_group_id'] ?? null,
            'costing_basis_id'      => $firstVal['costing_basis_id'] ?? null,
            'allocations'           => count($validatedAllocations),
            'mapping_status'        => $reqStatus,
            'partial_update'        => $isPartial,
            'version'               => $nextVersion
        ]);

        return [
            'success'       => true,
            'acc_code'      => $accCode,
            'scope'         => $scopeLabel,
            'location_code' => $targetLocationCode,
            'mapping_status'=> $reqStatus,
            'version'       => $nextVersion,
            'allocations'   => count($validatedAllocations),
            'message'       => "Account '{$accCode}' mapped ({$scopeLabel}, v{$nextVersion}, {$reqStatus})."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw new RuntimeException("Failed to save Trial Balance mapping: " . $e->getMessage(), 0, $e);
    }
}

/**
 * Bulk-assigns a shared classification/allocation template across multiple TB accounts
 * with per-account SAVEPOINT isolation and overwrite protection.
 */
function bulkSaveTrialBalanceMappings(PDO $custPdo, array $items, array $templateData, array $userContext, bool $overwriteExisting = false): array {
    ensureMasterManagementTablesExist($custPdo);
    if (empty($items)) {
        throw new InvalidArgumentException("Select at least one Trial Balance account for bulk mapping.");
    }

    $globalPdo = getDbConnection();
    $preloadedGlobalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $preloadedClsMaps    = fetchGlobalClassificationLookupMaps($globalPdo, '');

    $results = [];
    $successCount = 0;
    $skippedCount = 0;
    $failureCount = 0;

    foreach ($items as $idx => $item) {
        $accCode = strtoupper(trim((string)(is_array($item) ? ($item['acc_code'] ?? '') : $item)));
        $locCode = is_array($item) ? ($item['location_code'] ?? ($item['plant_code'] ?? null)) : null;
        $scope = is_array($item) && !empty($item['mapping_scope'])
            ? $item['mapping_scope']
            : (!empty($templateData['mapping_scope']) ? $templateData['mapping_scope'] : 'COMPANY');

        if ($accCode === '') {
            $failureCount++;
            $results[] = ['row' => $idx + 1, 'acc_code' => '', 'status' => 'FAILED', 'message' => 'Missing account code.'];
            continue;
        }

        try {
            $payload = array_merge($templateData, [
                'acc_code'               => $accCode,
                'location_code'          => ($scope === 'PLANT') ? $locCode : null,
                'mapping_scope'          => $scope,
                'tb_id'                  => is_array($item) ? ($item['tb_id'] ?? null) : null,
                'period_id'              => is_array($item) ? ($item['period_id'] ?? ($templateData['period_id'] ?? null)) : ($templateData['period_id'] ?? null),
                'period_code'            => is_array($item) ? ($item['period_code'] ?? ($templateData['period_code'] ?? '')) : ($templateData['period_code'] ?? ''),
                'allow_overwrite'        => $overwriteExisting,
                '_preloaded_global_maps' => $preloadedGlobalMaps,
                '_preloaded_cls_maps'    => $preloadedClsMaps,
            ]);
            $res = saveTrialBalanceAccountMapping($custPdo, $payload, $userContext);
            $successCount++;
            $results[] = [
                'row'      => $idx + 1,
                'acc_code' => $accCode,
                'scope'    => $res['scope'] ?? $scope,
                'version'  => $res['version'],
                'status'   => 'SUCCESS',
                'message'  => $res['message']
            ];
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'already has an active mapped classification')) {
                $skippedCount++;
                $results[] = ['row' => $idx + 1, 'acc_code' => $accCode, 'status' => 'SKIPPED', 'message' => $e->getMessage()];
            } else {
                $failureCount++;
                $results[] = ['row' => $idx + 1, 'acc_code' => $accCode, 'status' => 'FAILED', 'message' => $e->getMessage()];
            }
        }
    }

    return [
        'success'       => ($failureCount === 0 || $successCount > 0),
        'total_items'   => count($items),
        'success_count' => $successCount,
        'skipped_count' => $skippedCount,
        'failure_count' => $failureCount,
        'results'       => $results,
        'message'       => "Bulk mapping finished: {$successCount} mapped, {$skippedCount} skipped (already mapped), {$failureCount} failed."
    ];
}

/**
 * Saves an array of row-wise inline edits (each row has its own independent 6-master selections).
 */
function bulkSaveInlineRowMappings(PDO $custPdo, array $rows, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    if (empty($rows)) {
        throw new InvalidArgumentException("No modified rows provided to save.");
    }

    $globalPdo = getDbConnection();
    $preloadedGlobalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $preloadedClsMaps    = fetchGlobalClassificationLookupMaps($globalPdo, '');

    $results = [];
    $successCount = 0;
    $failureCount = 0;

    foreach ($rows as $idx => $row) {
        $accCode = strtoupper(trim((string)($row['acc_code'] ?? '')));
        if ($accCode === '') {
            $failureCount++;
            $results[] = ['row' => $idx + 1, 'acc_code' => '', 'status' => 'FAILED', 'message' => 'Missing acc_code.'];
            continue;
        }
        try {
            $payload = array_merge($row, [
                'partial_update'         => true,
                'allow_overwrite'        => true,
                'is_manually_modified'   => $row['is_manually_modified'] ?? true,
                '_preloaded_global_maps' => $preloadedGlobalMaps,
                '_preloaded_cls_maps'    => $preloadedClsMaps,
            ]);
            $res = saveTrialBalanceAccountMapping($custPdo, $payload, $userContext);
            $successCount++;
            $results[] = [
                'row'            => $idx + 1,
                'acc_code'       => $accCode,
                'status'         => 'SUCCESS',
                'mapping_status' => $res['mapping_status'] ?? 'Mapped',
                'version'        => $res['version'] ?? 1,
                'message'        => $res['message'] ?? 'Saved',
            ];
        } catch (Throwable $e) {
            $failureCount++;
            $results[] = [
                'row'      => $idx + 1,
                'acc_code' => $accCode,
                'status'   => 'FAILED',
                'message'  => $e->getMessage(),
            ];
        }
    }

    return [
        'success'       => ($failureCount === 0 || $successCount > 0),
        'total_items'   => count($rows),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results,
        'message'       => "Inline bulk save: {$successCount} saved, {$failureCount} failed.",
    ];
}

/**
 * Transitions mapping review status ('Pending' <-> 'Mapped') within existing CHECK constraint
 * and writes audit details to Global DB.
 */
function reviewTrialBalanceMapping(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $accCode = strtoupper(trim((string)($data['acc_code'] ?? '')));
    $locRaw = trim((string)($data['location_code'] ?? $data['plant_code'] ?? ''));
    $decision = strtolower(trim((string)($data['decision'] ?? 'approve')));
    $reviewNote = trim((string)($data['review_note'] ?? ''));
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($companyCode === '' || $accCode === '') {
        throw new InvalidArgumentException("Company code and Account code are required for review.");
    }
    if (!in_array($decision, ['approve', 'reject', 'return_to_pending'], true)) {
        throw new InvalidArgumentException("Decision must be 'approve' or 'reject'.");
    }

    $targetStatus = ($decision === 'approve') ? 'Mapped' : 'Pending';
    $targetApprovalStatus = ($decision === 'approve') ? 'Approved' : (($decision === 'reject') ? 'Rejected' : 'Pending Approval');
    $isPlant = ($locRaw !== '' && strcasecmp($locRaw, 'COMPANY') !== 0 && strcasecmp($locRaw, 'DEFAULT') !== 0);
    $scopeWhere = $isPlant
        ? "UPPER(TRIM(location_code)) = UPPER(:loc)"
        : "COALESCE(NULLIF(UPPER(TRIM(location_code)), 'COMPANY'), '') = ''";

    $sql = "
        UPDATE public.trial_balance_mappings
        SET mapping_status = :mstat,
            approval_status = :apstat,
            notes = CASE WHEN :rnote != '' THEN TRIM(BOTH ' ' FROM COALESCE(notes, '') || ' | [Review: ' || :rnote || ']') ELSE notes END,
            updated_at = CURRENT_TIMESTAMP,
            updated_by = :uid
        WHERE LOWER(company_code) = LOWER(:comp)
          AND UPPER(acc_code) = UPPER(:acc)
          AND is_active = TRUE
          AND {$scopeWhere}
    ";
    $stmt = $custPdo->prepare($sql);
    $params = [
        ':mstat'  => $targetStatus,
        ':apstat' => $targetApprovalStatus,
        ':rnote'  => $reviewNote,
        ':uid'    => $userId > 0 ? $userId : null,
        ':comp'   => $companyCode,
        ':acc'    => $accCode
    ];
    if ($isPlant) $params[':loc'] = $locRaw;
    $stmt->execute($params);

    $affected = $stmt->rowCount();
    if ($affected === 0) {
        throw new RuntimeException("No active mapping found for Account '{$accCode}' in this scope to review.");
    }

    // Record immutable approval/rejection event in trial_balance_mapping_history
    try {
        $custPdo->prepare("
            INSERT INTO public.trial_balance_mapping_history (
                acc_code, company_code, location_code, master_type,
                previous_value, new_value, action, reason, changed_by, changed_at
            ) VALUES (?, ?, ?, 'approval', NULL, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        ")->execute([
            $accCode,
            $companyCode,
            $isPlant ? strtoupper($locRaw) : null,
            $targetApprovalStatus,
            strtoupper($decision),
            $reviewNote !== '' ? $reviewNote : null,
            $userId > 0 ? $userId : null
        ]);
    } catch (Throwable $he) {}

    $auditAction = ($decision === 'approve') ? 'APPROVE_TB_MAPPING' : 'RETURN_TB_MAPPING_FOR_REVIEW';
    logMasterAudit($auditAction, 'trial_balance_mappings', $accCode, [
        'company_code'  => $companyCode,
        'location_code' => $isPlant ? strtoupper($locRaw) : 'COMPANY',
        'decision'      => $decision,
        'new_status'    => $targetStatus,
        'review_note'   => $reviewNote
    ]);

    return [
        'success'        => true,
        'acc_code'       => $accCode,
        'mapping_status' => $targetStatus,
        'affected'       => $affected,
        'message'        => ($decision === 'approve')
            ? "Account '{$accCode}' approved / finalized as Mapped."
            : "Account '{$accCode}' returned to Pending Review."
    ];
}

/**
 * Removes or deactivates mapping for a Trial Balance account (for Company Default or specific Plant Override).
 */
function deleteTrialBalanceAccountMapping(PDO $custPdo, string $companyCode, string $accCode, array $userContext, ?string $locationCode = null): array {
    ensureMasterManagementTablesExist($custPdo);
    $userId = (int)($userContext['user_id'] ?? 0);
    $normAcc = strtoupper(trim($accCode));
    $locRaw = trim((string)$locationCode);
    $isPlant = ($locRaw !== '' && strcasecmp($locRaw, 'COMPANY') !== 0 && strcasecmp($locRaw, 'ALL') !== 0 && strcasecmp($locRaw, 'DEFAULT') !== 0);

    $scopeWhere = $isPlant
        ? "UPPER(TRIM(location_code)) = UPPER(:loc)"
        : "COALESCE(NULLIF(UPPER(TRIM(location_code)), 'COMPANY'), '') = ''";

    $sql = "
        UPDATE public.trial_balance_mappings
        SET is_active = FALSE,
            mapping_status = 'Unmapped',
            effective_to = CURRENT_DATE,
            updated_at = CURRENT_TIMESTAMP,
            updated_by = :uid
        WHERE LOWER(company_code) = LOWER(:comp)
          AND UPPER(acc_code) = UPPER(:acc)
          AND is_active = TRUE
          AND {$scopeWhere}
    ";
    $upd = $custPdo->prepare($sql);
    $params = [
        ':uid'  => $userId > 0 ? $userId : null,
        ':comp' => $companyCode,
        ':acc'  => $normAcc
    ];
    if ($isPlant) {
        $params[':loc'] = $locRaw;
    }
    $upd->execute($params);

    $affected = $upd->rowCount();
    $scopeLabel = $isPlant ? "Plant " . strtoupper($locRaw) : "Company Default";

    logMasterAudit('UNMAP_TRIAL_BALANCE', 'trial_balance_mappings', $normAcc, [
        'company_code'  => $companyCode,
        'location_code' => $isPlant ? strtoupper($locRaw) : 'COMPANY',
        'acc_code'      => $normAcc,
        'unmapped_rows' => $affected
    ]);

    return [
        'success'       => true,
        'acc_code'      => $normAcc,
        'location_code' => $isPlant ? strtoupper($locRaw) : null,
        'affected'      => $affected,
        'message'       => "Mapping ({$scopeLabel}) for Account '{$normAcc}' removed successfully."
    ];
}

/**
 * Multi-priority Automatic Master Mapping & Confidence Engine (Priorities 1-6).
 * Evaluates unmapped operational accounts against:
 *   1-4: Existing/historical verified mappings (exact scope -> company default -> prior history -> exact desc match) => High Confidence
 *   5: Dynamic token/keyword match against Active Global Masters (pl_group_master, nature_of_expense_master, explicit TB cc_code) => Medium Confidence
 *   6: Accounting category inference only (without guessing master IDs or CC %) => Low / Unmapped
 */
function previewAutoMapTrialBalanceAccounts(PDO $custPdo, string $companyCode, ?int $periodId, ?string $plantFilter = null, bool $includeLowAndUnmapped = false): array {
    ensureMasterManagementTablesExist($custPdo);

    $desk = getTrialBalanceMappingDesk($custPdo, [
        'company_code'       => $companyCode,
        'period_id'          => $periodId,
        'plant'              => $plantFilter ?? '',
        'mapping_status'     => 'Unmapped',
        'skip_suggest_count' => true,
        'limit'              => 1000
    ]);
    $unmappedRows = $desk['records'] ?? [];

    if (empty($unmappedRows)) {
        return [
            'success'           => true,
            'suggestions'       => [],
            'unmapped_count'    => 0,
            'suggested_count'   => 0,
            'confidence_summary'=> ['High' => 0, 'Medium' => 0, 'Low' => 0, 'Unmapped' => 0],
            'message'           => "No unmapped operational Trial Balance accounts require suggestions."
        ];
    }

    $ctx = buildSixMasterAutoSuggestContext($custPdo, $companyCode);
    $suggestions = [];
    $confCounts = ['High' => 0, 'Medium' => 0, 'Low' => 0, 'Unmapped' => 0];

    foreach ($unmappedRows as $u) {
        if (!empty($u['is_header']) || !empty($u['is_conso'])) {
            continue;
        }
        $eval = evaluateTbRowSixMasterSuggestions($u, $ctx);
        $confidence = $eval['confidence'];
        $confCounts[$confidence] = ($confCounts[$confidence] ?? 0) + 1;

        if (empty($eval['allocations']) && !$includeLowAndUnmapped) {
            continue;
        }
        $suggestions[] = $eval;
    }

    return [
        'success'            => true,
        'unmapped_count'     => count($unmappedRows),
        'suggested_count'    => count($suggestions),
        'confidence_summary' => $confCounts,
        'suggestions'        => $suggestions,
        'message'            => count($suggestions) . " Six-Master suggestion(s) generated across " . count($unmappedRows) . " unmapped account(s)."
    ];
}

/**
 * Applies verified High/Medium mapping suggestions ONLY to unmapped accounts (never overwrites
 * existing active mappings). Stages applied suggestions as 'Pending' for CMA review.
 */
function autoMapTrialBalanceAccounts(PDO $custPdo, string $companyCode, ?int $periodId, array $userContext, array $selectedItems = []): array {
    ensureMasterManagementTablesExist($custPdo);
    $plantFilter = trim((string)($userContext['plant'] ?? ($userContext['location_code'] ?? '')));
    $preview = previewAutoMapTrialBalanceAccounts($custPdo, $companyCode, $periodId, $plantFilter !== '' ? $plantFilter : null, false);
    $suggestions = $preview['suggestions'] ?? [];

    if (empty($suggestions)) {
        return [
            'success'            => true,
            'auto_mapped'        => 0,
            'remaining'          => $preview['unmapped_count'] ?? 0,
            'confidence_summary' => $preview['confidence_summary'] ?? ['High' => 0, 'Medium' => 0, 'Low' => 0, 'Unmapped' => 0],
            'message'            => "No eligible unmapped accounts with compatible High/Medium confidence suggestions were found."
        ];
    }

    // Optional whitelist if CMA reviewed/selected specific suggestions
    $allowedKeys = null;
    if (!empty($selectedItems)) {
        $allowedKeys = [];
        foreach ($selectedItems as $sel) {
            if (is_array($sel)) {
                $allowedKeys[strtoupper(trim((string)($sel['acc_code'] ?? ''))) . '|' . strtoupper(trim((string)($sel['plant_code'] ?? '')))] = true;
            } else {
                $allowedKeys[strtoupper(trim((string)$sel))] = true;
            }
        }
    }

    $autoMappedCount = 0;
    $appliedKeys = [];
    foreach ($suggestions as $sug) {
        if (!in_array($sug['confidence'], ['High', 'Medium'], true) || empty($sug['allocations'])) {
            continue;
        }
        $acc = $sug['acc_code'];
        $plant = strtoupper(trim((string)$sug['plant_code']));
        if ($allowedKeys !== null && !isset($allowedKeys[$acc . '|' . $plant]) && !isset($allowedKeys[$acc])) {
            continue;
        }
        $scopeLoc = ($sug['mapping_scope'] === 'Plant Override') ? $plant : 'COMPANY';
        $dedupKey = $acc . '|' . $scopeLoc;
        if (isset($appliedKeys[$dedupKey])) {
            continue;
        }

        $notePrefix = "[Auto-Mapped | Confidence: {$sug['confidence']} ({$sug['confidence_score']}%)" .
                      ($sug['source_version'] > 0 ? " | History v{$sug['source_version']}" : " | {$sug['suggestion_source']}") . "]";
        try {
            saveTrialBalanceAccountMapping($custPdo, [
                'company_code'    => $companyCode,
                'acc_code'        => $acc,
                'tb_id'           => $sug['tb_id'],
                'period_id'       => $sug['period_id'],
                'period_code'     => $sug['period_code'],
                'mapping_scope'   => ($sug['mapping_scope'] === 'Plant Override') ? 'PLANT' : 'COMPANY',
                'location_code'   => ($sug['mapping_scope'] === 'Plant Override') ? $plant : null,
                'allocations'     => $sug['allocations'],
                'mapping_status'  => 'Pending', // Staged for CMA sign-off; distinguishes suggestions from finalized Mapped records
                'allow_overwrite' => false,
                'notes'           => trim($notePrefix . ' ' . ($sug['source_notes'] ?: $sug['match_reason']))
            ], $userContext);
            $appliedKeys[$dedupKey] = true;
            $autoMappedCount++;
        } catch (Throwable $e) {
            error_log("Auto-map skipped for {$acc} ({$plant}): " . $e->getMessage());
        }
    }

    $remainingUnmapped = max(0, ($preview['unmapped_count'] ?? 0) - $autoMappedCount);

    return [
        'success'            => true,
        'auto_mapped'        => $autoMappedCount,
        'remaining'          => $remainingUnmapped,
        'confidence_summary' => $preview['confidence_summary'],
        'message'            => "Auto-mapping staged {$autoMappedCount} suggestion(s) as Pending Review without overwriting existing mappings. {$remainingUnmapped} account(s) remain unmapped."
    ];
}

/**
 * Returns historical versions and change log for an account's mapping.
 * Reads mapping history from Customer DB and enriches with Global DB master metadata + user names.
 */
function getMappingHistory(PDO $custPdo, string $companyCode, string $accCode, ?string $plantCode = null): array {
    ensureCustomerMappingTablesExist($custPdo);
    $sql = "
        SELECT m.id, m.acc_code, m.location_code, m.period_id, m.period_code,
               m.version, m.allocation_ratio, m.allocation_percentage,
               m.pl_group_id, m.cost_center_id, m.expense_id,
               m.mis_master_id, m.schedule_iii_group_id, m.costing_basis_id,
               m.mapping_status, m.is_active, m.effective_from, m.effective_to,
               m.created_at, m.created_by, m.updated_at, m.updated_by, m.notes
        FROM public.trial_balance_mappings m
        WHERE LOWER(m.company_code) = LOWER(:comp) AND UPPER(m.acc_code) = UPPER(:acc)
        ORDER BY m.version DESC, m.id DESC
    ";
    $stmt = $custPdo->prepare($sql);
    $stmt->execute([':comp' => $companyCode, ':acc' => strtoupper(trim($accCode))]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return [];
    }

    $globalPdo = getDbConnection();
    $globalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $custMasterMaps = fetchGlobalClassificationLookupMaps(null, $companyCode);

    $userMap = [];
    try {
        foreach ($globalPdo->query("SELECT user_id, email, full_name FROM public.users")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $userMap[(int)$u['user_id']] = trim((string)($u['full_name'] ?: $u['email']));
        }
    } catch (Throwable $e) {
        try {
            foreach ($globalPdo->query("SELECT user_id, email FROM public.users")->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $userMap[(int)$u['user_id']] = (string)$u['email'];
            }
        } catch (Throwable $e2) {}
    }

    foreach ($rows as &$r) {
        $pl   = !empty($r['pl_group_id']) ? ($globalMaps['pl'][(int)$r['pl_group_id']] ?? null) : null;
        $cc   = !empty($r['cost_center_id']) ? ($globalMaps['cc'][(int)$r['cost_center_id']] ?? null) : null;
        $noe  = !empty($r['expense_id']) ? ($globalMaps['noe'][(int)$r['expense_id']] ?? null) : null;
        $mis  = !empty($r['mis_master_id']) ? ($custMasterMaps['mis'][(int)$r['mis_master_id']] ?? null) : null;
        $sch3 = !empty($r['schedule_iii_group_id']) ? ($custMasterMaps['schedule_iii'][(int)$r['schedule_iii_group_id']] ?? null) : null;
        $cb   = !empty($r['costing_basis_id']) ? ($custMasterMaps['costing_basis'][(int)$r['costing_basis_id']] ?? null) : null;

        $loc = strtoupper(trim((string)($r['location_code'] ?? '')));
        if ($loc === 'COMPANY') $loc = '';
        $r['mapping_scope'] = ($loc === '') ? 'Company Default' : ('Plant Override (' . $loc . ')');
        $r['pl_group_code'] = $pl['pl_group_code'] ?? null;
        $r['pl_group_name'] = $pl['pl_group_name'] ?? null;
        $r['cc_code'] = $cc['cc_code'] ?? null;
        $r['cc_name'] = $cc['cc_name'] ?? null;
        $r['expense_code'] = $noe['expense_code'] ?? null;
        $r['nature_of_expense'] = $noe['nature_of_expense'] ?? null;
        $r['mis_code'] = $mis['code'] ?? null;
        $r['mis_name'] = $mis['name'] ?? null;
        $r['schedule_iii_code'] = $sch3['code'] ?? null;
        $r['schedule_iii_name'] = $sch3['name'] ?? null;
        $r['costing_basis_code'] = $cb['code'] ?? null;
        $r['costing_basis_name'] = $cb['name'] ?? null;
        $actorId = (int)($r['updated_by'] ?? $r['created_by'] ?? 0);
        $r['changed_by_name'] = $actorId > 0 ? ($userMap[$actorId] ?? ('User #' . $actorId)) : 'System';
        $r['source_type'] = (str_contains((string)($r['notes'] ?? ''), '[Auto-Mapped')) ? 'Historical Auto-Map' : 'Manual Entry';
        $r['rejection_reason'] = null;
        if (preg_match('/\[Review:\s*([^\]]+)\]/', (string)($r['notes'] ?? ''), $rm) && strcasecmp((string)($r['mapping_status'] ?? ''), 'Pending') === 0) {
            $r['rejection_reason'] = trim($rm[1]);
        }
        $r['approver_name'] = (strcasecmp((string)($r['mapping_status'] ?? ''), 'Mapped') === 0 && !empty($r['updated_by']))
            ? ($userMap[(int)$r['updated_by']] ?? ('User #' . (int)$r['updated_by']))
            : null;
        $r['approved_at'] = (strcasecmp((string)($r['mapping_status'] ?? ''), 'Mapped') === 0) ? ($r['updated_at'] ?? null) : null;
    }
    unset($r);

    // Enrich approval/rejection events from Global audit_logs & compute per-version field-level diffs
    $latestReviewByScope = [];
    try {
        $audStmt = $globalPdo->prepare("
            SELECT username, action, details, created_at
            FROM public.audit_logs
            WHERE entity_type = 'trial_balance_mappings'
              AND UPPER(entity_id::text) = UPPER(:acc)
              AND action IN ('APPROVE_TB_MAPPING', 'RETURN_TB_MAPPING_FOR_REVIEW')
            ORDER BY id DESC
            LIMIT 25
        ");
        $audStmt->execute([':acc' => strtoupper(trim($accCode))]);
        foreach ($audStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $det = json_decode((string)($ar['details'] ?? ''), true) ?: [];
            if (!empty($det['company_code']) && strcasecmp((string)$det['company_code'], $companyCode) !== 0) {
                continue;
            }
            $locKey = strtoupper(trim((string)($det['location_code'] ?? 'COMPANY')));
            if ($locKey === '') $locKey = 'COMPANY';
            if (!isset($latestReviewByScope[$locKey])) {
                $latestReviewByScope[$locKey] = [
                    'action'      => $ar['action'],
                    'actor'       => $ar['username'] ?: 'CMA Reviewer',
                    'review_note' => $det['review_note'] ?? '',
                    'created_at'  => $ar['created_at'] ?? null,
                ];
            }
        }
    } catch (Throwable $e) {
        // Optional audit enrichment
    }

    // Group by scope + version ascending to compute exact changed_fields between versions
    $byScopeVer = [];
    foreach ($rows as $idx => $r) {
        $sc = $r['mapping_scope'];
        $ver = (int)$r['version'];
        $byScopeVer[$sc][$ver][] = $idx;
    }
    foreach ($byScopeVer as $sc => $versMap) {
        ksort($versMap, SORT_NUMERIC);
        $prevSnap = null;
        foreach ($versMap as $ver => $idxList) {
            $firstRow = $rows[$idxList[0]];
            $ccSnap = [];
            foreach ($idxList as $iRow) {
                if (!empty($rows[$iRow]['cost_center_id'])) {
                    $ccSnap[] = ($rows[$iRow]['cc_code'] ?? $rows[$iRow]['cost_center_id']) . ':' . number_format((float)$rows[$iRow]['allocation_percentage'], 2) . '%';
                }
            }
            sort($ccSnap);
            $curSnap = [
                'P&L Group'         => $firstRow['pl_group_code'] ? "{$firstRow['pl_group_code']} — {$firstRow['pl_group_name']}" : 'None',
                'Nature of Expense' => $firstRow['nature_of_expense'] ? "{$firstRow['expense_code']} — {$firstRow['nature_of_expense']}" : 'None',
                'Cost Centre Splits'=> !empty($ccSnap) ? implode(', ', $ccSnap) : 'None',
                'MIS Group'         => $firstRow['mis_code'] ? "{$firstRow['mis_code']} — {$firstRow['mis_name']}" : 'None',
                'Schedule III'      => $firstRow['schedule_iii_code'] ? "{$firstRow['schedule_iii_code']} — {$firstRow['schedule_iii_name']}" : 'None',
                'Costing Basis'     => $firstRow['costing_basis_code'] ? "{$firstRow['costing_basis_code']} — {$firstRow['costing_basis_name']}" : 'None',
                'Approval Status'   => (string)$firstRow['mapping_status'],
            ];

            $changedFields = [];
            if ($prevSnap === null) {
                foreach ($curSnap as $lbl => $val) {
                    if ($val !== 'None') {
                        $changedFields[] = "{$lbl}: Initial ({$val})";
                    }
                }
            } else {
                foreach ($curSnap as $lbl => $val) {
                    if (($prevSnap[$lbl] ?? 'None') !== $val) {
                        $changedFields[] = "{$lbl}: {$prevSnap[$lbl]} -> {$val}";
                    }
                }
            }

            $locRaw = strtoupper(trim((string)($firstRow['location_code'] ?? '')));
            $audKey = ($locRaw === '' || $locRaw === 'COMPANY') ? 'COMPANY' : $locRaw;
            $revInfo = (!empty($firstRow['is_active']) && isset($latestReviewByScope[$audKey])) ? $latestReviewByScope[$audKey] : null;

            foreach ($idxList as $iRow) {
                $rows[$iRow]['changed_fields'] = $changedFields;
                if ($revInfo) {
                    if ($revInfo['action'] === 'APPROVE_TB_MAPPING') {
                        $rows[$iRow]['approver_name'] = $revInfo['actor'];
                        $rows[$iRow]['approved_at'] = $revInfo['created_at'];
                    } elseif ($revInfo['action'] === 'RETURN_TB_MAPPING_FOR_REVIEW' && empty($rows[$iRow]['rejection_reason']) && $revInfo['review_note'] !== '') {
                        $rows[$iRow]['rejection_reason'] = $revInfo['review_note'];
                    }
                }
            }
            $prevSnap = $curSnap;
        }
    }

    return $rows;
}

/**
 * Generates live downstream financial/costing classification aggregations strictly from
 * approved customer Trial Balance mappings + Global Six Masters (keeps Conso separate and never
 * treats mappings alone as standalone final unit product cost).
 */
function getSixMasterDownstreamSummary(PDO $custPdo, string $companyCode, ?int $periodId = null, ?string $plantCode = null): array {
    $desk = getTrialBalanceMappingDesk($custPdo, [
        'company_code'       => $companyCode,
        'period_id'          => $periodId,
        'plant'              => $plantCode ?: 'ALL',
        'skip_suggest_count' => true,
        'page'               => 1,
        'limit'              => 1000,
    ]);

    $misAgg = [];
    $sch3Agg = [];
    $costPoolAgg = [];
    $ccAgg = [];
    $approvedRows = 0;
    $unapprovedRows = 0;

    foreach ($desk['records'] ?? [] as $row) {
        if (!empty($row['is_header']) || !empty($row['is_conso'])) {
            continue;
        }
        if (empty($row['is_approved'])) {
            $unapprovedRows++;
            continue;
        }
        $approvedRows++;
        $dr = (float)($row['transacted_debit'] ?? 0);
        $cr = (float)($row['transacted_credit'] ?? 0);
        $cls = (float)($row['closing_balance'] ?? 0);

        $primary = $row['mappings'][0] ?? [];

        if (!empty($primary['mis_master_id'])) {
            $mk = (string)$primary['mis_master_id'];
            if (!isset($misAgg[$mk])) {
                $misAgg[$mk] = [
                    'mis_master_id'  => (int)$primary['mis_master_id'],
                    'mis_code'       => $primary['mis_code'] ?? '',
                    'mis_name'       => $primary['mis_name'] ?? '',
                    'hierarchy_path' => $primary['mis_hierarchy_path'] ?: ($primary['mis_name'] ?? ''),
                    'pl_group_name'  => $primary['pl_group_name'] ?: '—',
                    'account_count'  => 0,
                    'total_debit'    => 0.0,
                    'total_credit'   => 0.0,
                    'closing_sum'    => 0.0,
                ];
            }
            $misAgg[$mk]['account_count']++;
            $misAgg[$mk]['total_debit'] += $dr;
            $misAgg[$mk]['total_credit'] += $cr;
            $misAgg[$mk]['closing_sum'] += $cls;
        }

        if (!empty($primary['schedule_iii_group_id'])) {
            $sk = (string)$primary['schedule_iii_group_id'];
            if (!isset($sch3Agg[$sk])) {
                $sch3Agg[$sk] = [
                    'schedule_iii_group_id' => (int)$primary['schedule_iii_group_id'],
                    'schedule_iii_code'     => $primary['schedule_iii_code'] ?? '',
                    'schedule_iii_name'     => $primary['schedule_iii_name'] ?? '',
                    'schedule_type'         => $primary['schedule_iii_type'] ?: '',
                    'schedule_division'     => $primary['schedule_iii_division'] ?: '',
                    'account_count'         => 0,
                    'total_debit'           => 0.0,
                    'total_credit'          => 0.0,
                    'closing_sum'           => 0.0,
                ];
            }
            $sch3Agg[$sk]['account_count']++;
            $sch3Agg[$sk]['total_debit'] += $dr;
            $sch3Agg[$sk]['total_credit'] += $cr;
            $sch3Agg[$sk]['closing_sum'] += $cls;
        }

        if (!empty($primary['costing_basis_id'])) {
            $ck = (string)$primary['costing_basis_id'];
            if (!isset($costPoolAgg[$ck])) {
                $costPoolAgg[$ck] = [
                    'costing_basis_id'        => (int)$primary['costing_basis_id'],
                    'costing_basis_code'      => $primary['costing_basis_code'] ?? '',
                    'costing_basis_name'      => $primary['costing_basis_name'] ?? '',
                    'cost_nature'             => $primary['cb_cost_nature'] ?: '',
                    'cost_element'            => $primary['cb_cost_element'] ?: '',
                    'cost_behavior'           => $primary['cb_cost_behavior'] ?: '',
                    'functional_area'         => $primary['cb_functional_area'] ?: '',
                    'allocation_method'       => $primary['cb_allocation_method'] ?: '',
                    'include_in_product_cost' => !empty($primary['cb_include_in_product_cost']),
                    'include_in_cost_sheet'   => !empty($primary['cb_include_in_cost_sheet']),
                    'account_count'           => 0,
                    'closing_sum'             => 0.0,
                ];
            }
            $costPoolAgg[$ck]['account_count']++;
            $costPoolAgg[$ck]['closing_sum'] += $cls;
        }

        foreach (($row['mappings'] ?? []) as $al) {
            if (empty($al['cost_center_id'])) continue;
            $ccKey = (string)$al['cost_center_id'];
            $ratio = (float)($al['allocation_ratio'] ?? ((float)($al['allocation_percentage'] ?? 0) / 100.0));
            if (!isset($ccAgg[$ccKey])) {
                $ccAgg[$ccKey] = [
                    'cost_center_id'    => (int)$al['cost_center_id'],
                    'cc_code'           => $al['cc_code'],
                    'cc_name'           => $al['cc_name'],
                    'allocation_lines'  => 0,
                    'allocated_debit'   => 0.0,
                    'allocated_closing' => 0.0,
                ];
            }
            $ccAgg[$ccKey]['allocation_lines']++;
            $ccAgg[$ccKey]['allocated_debit'] += round($dr * $ratio, 2);
            $ccAgg[$ccKey]['allocated_closing'] += round($cls * $ratio, 2);
        }
    }

    return [
        'success' => true,
        'scope'   => [
            'company_code'             => $companyCode,
            'period_id'                => $periodId,
            'plant'                    => $plantCode ?: 'ALL',
            'approved_rows'            => $approvedRows,
            'unapproved_or_unmapped'   => $unapprovedRows,
            'conso_rows_excluded'      => (int)($desk['summary']['conso_row_count'] ?? 0),
            'product_costing_disclaimer' => 'Costing Basis identifies eligible GL cost pools only; final unit product costing combines these with BOM, Routing, Inventory, Production & Machine Hours data.',
        ],
        'mis_reporting'          => array_values($misAgg),
        'schedule_iii_reporting' => array_values($sch3Agg),
        'product_costing_pools'  => array_values($costPoolAgg),
        'cost_center_analytics'  => array_values($ccAgg),
    ];
}

/* ==========================================================================
   MASTER SPREADSHEET FILE IMPORT & PARSING ENGINE
   Supports native extraction of XLSX workbooks and CSV files without
   external dependencies, protecting the spreadsheet grid from binary corruption.
   ========================================================================== */

/**
 * Parses an uploaded spreadsheet file (.xlsx, .csv) and returns clean structured
 * master records mapped to the requested master module.
 *
 * @param string $filePath Local temporary path to the uploaded file
 * @param string $originalFilename Original uploaded filename for extension detection
 * @param string $module Target module ('pl-groups', 'cost-centers', 'nature-of-expenses')
 * @return array ['success' => bool, 'module' => string, 'total_rows' => int, 'rows' => array]
 */
function parseMasterImportFile(string $filePath, string $originalFilename, string $module): array {
    if (!file_exists($filePath)) {
        throw new Exception("Uploaded file does not exist: {$filePath}");
    }

    $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
    $rawRows = [];

    if ($ext === 'xlsx') {
        $rawRows = parseMasterXlsxWorkbook($filePath);
    } elseif ($ext === 'csv' || $ext === 'txt') {
        $rawRows = parseMasterCsvFile($filePath);
    } elseif ($ext === 'xls') {
        $handle = fopen($filePath, 'rb');
        $headerBytes = fread($handle, 8);
        fclose($handle);

        if (substr($headerBytes, 0, 4) === "\xD0\xCF\x11\xE0") {
            throw new Exception("Legacy .xls binary format detected. Please save or export your spreadsheet as modern .xlsx or .csv before importing.");
        }
        $rawRows = parseMasterCsvFile($filePath);
    } else {
        throw new Exception("Unsupported file format (.{$ext}). Supported formats are .xlsx and .csv.");
    }

    if (empty($rawRows)) {
        return [
            'success'    => true,
            'module'     => strtolower(str_replace('_', '-', $module)),
            'total_rows' => 0,
            'rows'       => []
        ];
    }

    return mapRawRowsToMasterModule($rawRows, $module);
}

/**
 * Extracts cell data rows from an XLSX archive using PHP's native ZipArchive and SimpleXML.
 */
function parseMasterXlsxWorkbook(string $filePath): array {
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new Exception("Unable to open XLSX archive. The file may be corrupted, empty, or password-protected.");
    }

    // 1. Load Shared Strings Table
    $sharedStrings = [];
    $ssContent = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssContent !== false) {
        $cleaned = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $ssContent);
        $xml = @simplexml_load_string($cleaned);
        if ($xml) {
            foreach ($xml->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } elseif (isset($si->r)) {
                    $str = '';
                    foreach ($si->r as $r) {
                        $str .= (string)$r->t;
                    }
                    $sharedStrings[] = $str;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }
    }

    // 2. Load Relationships to resolve worksheet targets
    $rels = [];
    $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($relsContent !== false) {
        $relsXml = @simplexml_load_string($relsContent);
        if ($relsXml) {
            foreach ($relsXml->Relationship as $rel) {
                $rels[(string)$rel['Id']] = (string)$rel['Target'];
            }
        }
    }

    // 3. Find primary worksheet
    $wbContent = $zip->getFromName('xl/workbook.xml');
    if ($wbContent === false) {
        $zip->close();
        throw new Exception("Invalid XLSX file: missing xl/workbook.xml.");
    }

    $wbXml = @simplexml_load_string($wbContent);
    if (!$wbXml || !isset($wbXml->sheets->sheet)) {
        $zip->close();
        throw new Exception("No worksheets found in XLSX file.");
    }

    $targetPath = null;
    foreach ($wbXml->sheets->sheet as $sheet) {
        $rId = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $rels[$rId] ?? '';
        $candidate = (strpos($target, 'xl/') !== 0 && strpos($target, '/') !== 0) ? 'xl/' . $target : ltrim($target, '/');
        if ($zip->locateName($candidate) !== false) {
            $targetPath = $candidate;
            break;
        }
    }

    if (!$targetPath) {
        $zip->close();
        throw new Exception("Could not locate active worksheet in XLSX archive.");
    }

    $sheetContent = $zip->getFromName($targetPath);
    $zip->close();

    if ($sheetContent === false) {
        throw new Exception("Unable to read worksheet content from XLSX archive.");
    }

    $sheetXml = @simplexml_load_string($sheetContent);
    if (!$sheetXml || !isset($sheetXml->sheetData->row)) {
        return [];
    }

    $colCoordToIdx = function($cellRef) {
        $letters = preg_replace('/[0-9]/', '', $cellRef);
        $col = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $col = $col * 26 + (ord(strtoupper($letters[$i])) - 64);
        }
        return $col - 1;
    };

    $rows = [];
    foreach ($sheetXml->sheetData->row as $r) {
        $rowCells = [];
        $maxCol = 0;
        foreach ($r->c as $c) {
            $ref = (string)$c['r'];
            $colIdx = $colCoordToIdx($ref);
            if ($colIdx > $maxCol) $maxCol = $colIdx;

            $t = (string)$c['t'];
            $val = isset($c->v) ? (string)$c->v : '';
            if ($t === 's' && is_numeric($val) && isset($sharedStrings[(int)$val])) {
                $val = $sharedStrings[(int)$val];
            } elseif ($t === 'inlineStr' && isset($c->is->t)) {
                $val = (string)$c->is->t;
            } elseif ($t === 'str') {
                $val = (string)$c->v;
            }
            $rowCells[$colIdx] = trim((string)$val);
        }

        $fullRow = [];
        for ($i = 0; $i <= $maxCol; $i++) {
            $fullRow[$i] = $rowCells[$i] ?? '';
        }

        if (array_filter($fullRow, fn($v) => $v !== '') !== []) {
            $rows[] = $fullRow;
        }
    }

    return $rows;
}

/**
 * Parses a CSV/TSV file with automated delimiter detection, UTF-8 BOM removal, and encoding conversion.
 */
function parseMasterCsvFile(string $filePath): array {
    $rows = [];
    $content = file_get_contents($filePath);
    if ($content === false) {
        throw new Exception("Unable to read CSV file: {$filePath}");
    }

    // Strip UTF-8 BOM
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

    // Convert Windows-1252 to UTF-8 if necessary
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
    }

    $lines = preg_split('/\r\n|\n|\r/', $content);
    if (empty($lines)) {
        return [];
    }

    $delimiter = ',';
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $commaCount = substr_count($line, ',');
        $tabCount = substr_count($line, "\t");
        $semiCount = substr_count($line, ';');
        if ($tabCount > $commaCount && $tabCount > $semiCount) {
            $delimiter = "\t";
        } elseif ($semiCount > $commaCount) {
            $delimiter = ';';
        }
        break;
    }

    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $fields = str_getcsv($line, $delimiter);
        $cleaned = array_map('trim', $fields);
        if (array_filter($cleaned, fn($v) => $v !== '') !== []) {
            $rows[] = $cleaned;
        }
    }

    return $rows;
}

/**
 * Maps raw multi-column rows into structured master records per module specifications.
 */
function mapRawRowsToMasterModule(array $rawRows, string $module): array {
    $normalizedModule = strtolower(str_replace('_', '-', $module));

    $schemaMap = [
        'pl-groups' => [
            'code_key' => 'pl_group_code',
            'name_key' => 'pl_group_name',
            'desc_key' => 'description',
            'aliases' => [
                'pl_group_code' => ['pl_group_code', 'pl group code', 'p&l group code', 'group code', 'code', 'group_code', 'p&l code', 'acode', 'acc_code', 'account_code'],
                'pl_group_name' => ['pl_group_name', 'pl group name', 'p&l group name', 'group name', 'name', 'group_name', 'p&l group', 'p&l', 'aname', 'acc_name', 'account_name'],
                'description'   => ['description', 'desc', 'remarks', 'details', 'group description'],
                'display_order' => ['display_order', 'display order', 'order', 'sort order', 'sort'],
                'status'        => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ],
        'cost-centers' => [
            'code_key' => 'cost_center_code',
            'name_key' => 'cost_center_name',
            'desc_key' => 'description',
            'aliases' => [
                'cost_center_code' => ['cost_center_code', 'cost center code', 'cost centre code', 'cost center', 'cost centre', 'cc code', 'code', 'cc_code', 'cc', 'acode', 'acc_code'],
                'cost_center_name' => ['cost_center_name', 'cost center name', 'cost centre name', 'cost center description', 'cost centre description', 'cc name', 'name', 'cc_name', 'aname', 'acc_name'],
                'description'      => ['description', 'desc', 'remarks', 'details'],
                'department'       => ['department', 'dept', 'cost center department', 'cost centre department'],
                'status'           => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ],
        'nature-of-expenses' => [
            'code_key' => 'expense_code',
            'name_key' => 'nature_of_expense',
            'desc_key' => 'description',
            'aliases' => [
                'expense_code'      => ['expense_code', 'expense code', 'code', 'exp code', 'exp_code', 'acode', 'acc_code'],
                'nature_of_expense' => ['nature_of_expense', 'nature of expense', 'expense nature', 'expense name', 'name', 'nature', 'aname', 'acc_name'],
                'description'       => ['description', 'desc', 'remarks', 'details'],
                'expense_category'  => ['expense_category', 'expense category', 'category', 'exp category'],
                'status'            => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ]
    ];

    $cfg = $schemaMap[$normalizedModule] ?? $schemaMap['pl-groups'];

    // Scan first 5 rows to locate header row
    $headerRowIdx = -1;
    $headerIndices = [];

    for ($rIdx = 0; $rIdx < min(5, count($rawRows)); $rIdx++) {
        $row = $rawRows[$rIdx];
        $matches = [];
        foreach ($row as $colIdx => $val) {
            $cleanVal = strtolower(trim(preg_replace('/[^a-zA-Z0-9&]/', ' ', (string)$val)));
            $cleanVal = preg_replace('/\s+/', ' ', $cleanVal);

            foreach ($cfg['aliases'] as $targetField => $aliasList) {
                if (in_array($cleanVal, $aliasList, true)) {
                    $matches[$targetField] = $colIdx;
                    break;
                }
            }
        }
        if (isset($matches[$cfg['code_key']]) || isset($matches[$cfg['name_key']])) {
            $headerRowIdx = $rIdx;
            $headerIndices = $matches;
            break;
        }
    }

    $hasHeader = ($headerRowIdx !== -1);
    $dataRows = $hasHeader ? array_slice($rawRows, $headerRowIdx + 1) : $rawRows;
    $parsedRecords = [];

    foreach ($dataRows as $row) {
        $record = [
            'status' => 'Active'
        ];

        if ($hasHeader) {
            foreach ($cfg['aliases'] as $targetField => $aliasList) {
                if (isset($headerIndices[$targetField])) {
                    $colIdx = $headerIndices[$targetField];
                    $record[$targetField] = trim((string)($row[$colIdx] ?? ''));
                }
            }
        } else {
            // Positional mapping
            $record[$cfg['code_key']] = trim((string)($row[0] ?? ''));
            $record[$cfg['name_key']] = trim((string)($row[1] ?? ''));
            $record[$cfg['desc_key']] = trim((string)($row[2] ?? ''));

            if ($normalizedModule === 'nature-of-expenses') {
                $record['expense_category'] = trim((string)($row[3] ?? 'Direct'));
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            } elseif ($normalizedModule === 'cost-centers') {
                $record['department'] = trim((string)($row[3] ?? ''));
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            } elseif ($normalizedModule === 'pl-groups') {
                $record['display_order'] = is_numeric($row[3] ?? '') ? (int)$row[3] : 10;
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            }
        }

        $code = strtoupper(trim((string)($record[$cfg['code_key']] ?? '')));
        $code = preg_replace('/\s+/', '_', $code);
        $record[$cfg['code_key']] = $code;

        $record[$cfg['name_key']] = trim((string)($record[$cfg['name_key']] ?? ''));
        $record[$cfg['desc_key']] = trim((string)($record[$cfg['desc_key']] ?? ''));

        $st = strtolower(trim((string)($record['status'] ?? 'Active')));
        $record['status'] = ($st === 'inactive' || $st === '0' || $st === 'false') ? 'Inactive' : 'Active';

        if ($normalizedModule === 'pl-groups') {
            $record['display_order'] = !empty($record['display_order']) && is_numeric($record['display_order']) ? (int)$record['display_order'] : 10;
        } elseif ($normalizedModule === 'nature-of-expenses') {
            $validCats = ['Direct', 'Indirect', 'Fixed', 'Variable', 'Semi-Variable', 'Administrative'];
            $cat = trim((string)($record['expense_category'] ?? 'Direct'));
            $matched = false;
            foreach ($validCats as $vc) {
                if (strcasecmp($vc, $cat) === 0) {
                    $record['expense_category'] = $vc;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $record['expense_category'] = 'Direct';
            }
        } elseif ($normalizedModule === 'cost-centers') {
            $record['department'] = trim((string)($record['department'] ?? ''));
        }

        // Guard against non-printable binary junk or empty rows
        $hasContent = !empty($record[$cfg['code_key']]) || !empty($record[$cfg['name_key']]);
        if ($hasContent) {
            $isBinaryJunk = preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $record[$cfg['code_key']]) ||
                            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $record[$cfg['name_key']]);
            if (!$isBinaryJunk) {
                $parsedRecords[] = $record;
            }
        }
    }

    return [
        'success'    => true,
        'module'     => $normalizedModule,
        'total_rows' => count($parsedRecords),
        'rows'       => $parsedRecords
    ];
}
