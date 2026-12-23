<?php
/**
 * Cost360 - Master Management & Trial Balance Mapping Engine
 * 
 * Provides robust, enterprise-grade backend services for:
 *   1. P&L Group Master (pl_group_master)
 *   2. Cost Center Master (cost_center_master)
 *   3. Nature of Expense Master (nature_of_expense_master)
 *   4. Trial Balance Multi-Granularity Mapping Engine (trial_balance_mappings)
 * 
 * Principles:
 *   - Strict physical tenant isolation (Customer Dedicated PostgreSQL DB).
 *   - Fail-closed security and organization scoping.
 *   - Non-destructive deletion (soft-delete / reference guard).
 *   - Row-wise bulk validation with transaction boundaries.
 *   - Enterprise audit logging to Global DB audit_logs / audit_log.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';

/**
 * Ensures that master management tables exist in the dedicated Customer Database.
 * Auto-heals missing schema elements without dropping existing data.
 */
function ensureMasterManagementTablesExist(PDO $custPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($custPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $ddl = "
        -- 1. P&L Group Master
        CREATE TABLE IF NOT EXISTS public.pl_group_master (
            id            BIGSERIAL PRIMARY KEY,
            customer_code VARCHAR(100),
            company_code  VARCHAR(100) NOT NULL,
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
        CREATE UNIQUE INDEX IF NOT EXISTS uq_pl_group_comp_code ON public.pl_group_master (company_code, pl_group_code);
        CREATE INDEX IF NOT EXISTS idx_pl_group_comp ON public.pl_group_master (company_code);
        CREATE INDEX IF NOT EXISTS idx_pl_group_status ON public.pl_group_master (status);

        -- 2. Cost Center Master (Harmonize existing or create)
        CREATE TABLE IF NOT EXISTS public.cost_center_master (
            id                           BIGSERIAL PRIMARY KEY,
            customer_code                VARCHAR(100),
            company_code                 VARCHAR(100),
            division_code                VARCHAR(100),
            location_code                VARCHAR(100),
            cc_code                      VARCHAR(100) NOT NULL,
            cc_name                      VARCHAR(255),
            cost_center_code             VARCHAR(100),
            cost_center_name             VARCHAR(255),
            name                         VARCHAR(255),
            department                   VARCHAR(100),
            cc_type                      VARCHAR(100) DEFAULT 'Production',
            is_production                INT DEFAULT 1,
            shift_capacity_hrs_per_month NUMERIC(15,4) DEFAULT 0,
            shift_capacity_hrs_month     NUMERIC(15,4) DEFAULT 0,
            description                  TEXT,
            effective_from               DATE DEFAULT CURRENT_DATE,
            effective_to                 DATE,
            status                       VARCHAR(50) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active', 'Inactive')),
            created_at                   TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by                   BIGINT,
            modified_at                  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            modified_by                  BIGINT,
            updated_at                   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
            updated_by                   BIGINT
        );
        ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS description TEXT;
        ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS effective_from DATE DEFAULT CURRENT_DATE;
        ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS effective_to DATE;
        ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP;
        ALTER TABLE public.cost_center_master ADD COLUMN IF NOT EXISTS updated_by BIGINT;
        CREATE INDEX IF NOT EXISTS idx_cc_master_cc_code ON public.cost_center_master (cc_code);
        CREATE INDEX IF NOT EXISTS idx_cc_master_comp ON public.cost_center_master (company_code);
        CREATE INDEX IF NOT EXISTS idx_cc_master_status ON public.cost_center_master (status);

        -- 3. Nature of Expense Master
        CREATE TABLE IF NOT EXISTS public.nature_of_expense_master (
            id                BIGSERIAL PRIMARY KEY,
            customer_code     VARCHAR(100),
            company_code      VARCHAR(100) NOT NULL,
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
        CREATE UNIQUE INDEX IF NOT EXISTS uq_noe_comp_code ON public.nature_of_expense_master (company_code, expense_code);
        CREATE INDEX IF NOT EXISTS idx_noe_comp ON public.nature_of_expense_master (company_code);
        CREATE INDEX IF NOT EXISTS idx_noe_status ON public.nature_of_expense_master (status);
        CREATE INDEX IF NOT EXISTS idx_noe_nature ON public.nature_of_expense_master (nature_of_expense);

        -- 4. Trial Balance Mappings (Multi-granularity 1:many mapping engine)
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
            pl_group_id           BIGINT REFERENCES public.pl_group_master(id) ON DELETE RESTRICT,
            cost_center_id        BIGINT REFERENCES public.cost_center_master(id) ON DELETE RESTRICT,
            expense_id            BIGINT REFERENCES public.nature_of_expense_master(id) ON DELETE RESTRICT,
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
    $initialized[$pdoHash] = true;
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
   A. P&L GROUP MASTER
   ========================================================================= */

function listPlGroups(PDO $custPdo, array $filters = []): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($filters['company_code'] ?? ''));
    $search = trim((string)($filters['search'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $sortBy = in_array(strtolower($filters['sort_by'] ?? ''), ['id', 'pl_group_code', 'pl_group_name', 'status', 'created_at']) 
        ? strtolower($filters['sort_by']) : 'pl_group_code';
    $sortDir = strtoupper($filters['sort_dir'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = ["1=1"];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }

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
    $cntStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.pl_group_master WHERE {$whereSql}");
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
    $stmt = $custPdo->prepare($sql);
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

function getPlGroup(PDO $custPdo, int $id, string $companyCode = ''): ?array {
    ensureMasterManagementTablesExist($custPdo);
    $sql = "SELECT * FROM public.pl_group_master WHERE id = :id";
    $params = [':id' => $id];
    if ($companyCode !== '') {
        $sql .= " AND LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }
    $stmt = $custPdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function savePlGroup(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $code = strtoupper(trim((string)($data['pl_group_code'] ?? '')));
    $name = trim((string)($data['pl_group_name'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $status = ucfirst(strtolower(trim((string)($data['status'] ?? 'Active'))));
    $displayOrder = (int)($data['display_order'] ?? 0);
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($companyCode === '') {
        throw new InvalidArgumentException("Company context is required for P&L Group.");
    }
    if ($code === '') {
        throw new InvalidArgumentException("P&L Group Code cannot be empty.");
    }
    if ($name === '') {
        throw new InvalidArgumentException("P&L Group Name cannot be empty.");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    // Duplicate Code check within same company
    $dupSql = "SELECT id, pl_group_code FROM public.pl_group_master WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(pl_group_code) = UPPER(:code)";
    $dupParams = [':comp' => $companyCode, ':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $custPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("P&L Group Code '{$code}' already exists for company '{$companyCode}'.");
    }

    if ($id === null) {
        // INSERT
        $stmt = $custPdo->prepare("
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
            'company_code'  => $companyCode
        ], null, ['id' => $newId, 'pl_group_code' => $code, 'pl_group_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "P&L Group '{$code}' created successfully."];
    } else {
        // UPDATE
        $existing = getPlGroup($custPdo, $id, $companyCode);
        if (!$existing) {
            throw new RuntimeException("P&L Group record ID {$id} not found.");
        }

        $stmt = $custPdo->prepare("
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
            'company_code'  => $companyCode
        ], $existing, ['id' => $id, 'pl_group_code' => $code, 'pl_group_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $id, 'action' => 'updated', 'message' => "P&L Group '{$code}' updated successfully."];
    }
}

function deletePlGroup(PDO $custPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureMasterManagementTablesExist($custPdo);
    $existing = getPlGroup($custPdo, $id);
    if (!$existing) {
        throw new RuntimeException("P&L Group record ID {$id} not found.");
    }

    // Reference Check in trial_balance_mappings
    $refStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.trial_balance_mappings WHERE pl_group_id = :id AND is_active = TRUE");
    $refStmt->execute([':id' => $id]);
    $refCount = (int)$refStmt->fetchColumn();

    if ($refCount > 0 && !$forceDeactivate) {
        // Protect financial integrity: Deactivate instead of physical delete
        $upd = $custPdo->prepare("UPDATE public.pl_group_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $upd->execute([':id' => $id]);

        logMasterAudit('DEACTIVATE_PL_GROUP', 'pl_group_master', $id, [
            'reason'    => 'Referenced by ' . $refCount . ' active Trial Balance mapping(s). Safely deactivated.',
            'code'      => $existing['pl_group_code']
        ], $existing, ['id' => $id, 'status' => 'Inactive']);

        return [
            'success'     => true,
            'action'      => 'deactivated',
            'referenced'  => true,
            'ref_count'   => $refCount,
            'message'     => "P&L Group '{$existing['pl_group_code']}' is referenced by {$refCount} Trial Balance mapping(s). It has been safely deactivated instead of physically deleted."
        ];
    }

    // If completely unreferenced, can soft-delete or physical delete
    $upd = $custPdo->prepare("UPDATE public.pl_group_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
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

function bulkSavePlGroups(PDO $custPdo, array $rows, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $results = [];
    $successCount = 0;
    $failureCount = 0;
    $seenCodes = [];

    $custPdo->beginTransaction();
    try {
        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 1;
            $code = strtoupper(trim((string)($row['pl_group_code'] ?? '')));

            // Intra-batch duplicate detection
            if ($code !== '' && isset($seenCodes[$code])) {
                $failureCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'status'  => 'FAILED',
                    'message' => "Duplicate P&L Group Code '{$code}' encountered within the same upload batch (first seen at row {$seenCodes[$code]})."
                ];
                continue;
            }

            try {
                $saveRes = savePlGroup($custPdo, $row, $userContext);
                $seenCodes[$code] = $rowNum;
                $successCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'id'      => $saveRes['id'],
                    'status'  => 'SUCCESS',
                    'action'  => $saveRes['action'],
                    'message' => $saveRes['message']
                ];
            } catch (Throwable $re) {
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
   B. COST CENTER MASTER
   ========================================================================= */

function listCostCenters(PDO $custPdo, array $filters = []): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($filters['company_code'] ?? ''));
    $search = trim((string)($filters['search'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $department = trim((string)($filters['department'] ?? ''));
    $ccType = trim((string)($filters['cc_type'] ?? ''));
    $sortBy = in_array(strtolower($filters['sort_by'] ?? ''), ['id', 'cc_code', 'cc_name', 'department', 'status', 'created_at'])
        ? strtolower($filters['sort_by']) : 'cc_code';
    $sortDir = strtoupper($filters['sort_dir'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = ["1=1"];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }

    if ($search !== '') {
        $where[] = "(cc_code ILIKE :search OR cc_name ILIKE :search OR cost_center_code ILIKE :search OR cost_center_name ILIKE :search OR department ILIKE :search)";
        $params[':search'] = "%{$search}%";
    }

    if ($status !== '' && strtoupper($status) !== 'ALL') {
        $where[] = "UPPER(status) = UPPER(:status)";
        $params[':status'] = $status;
    }

    if ($department !== '') {
        $where[] = "LOWER(department) = LOWER(:dept)";
        $params[':dept'] = $department;
    }

    if ($ccType !== '') {
        $where[] = "LOWER(cc_type) = LOWER(:cctype)";
        $params[':cctype'] = $ccType;
    }

    $whereSql = implode(' AND ', $where);

    $cntStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.cost_center_master WHERE {$whereSql}");
    $cntStmt->execute($params);
    $totalRecords = (int)$cntStmt->fetchColumn();

    $sql = "
        SELECT id, customer_code, company_code, division_code, location_code,
               COALESCE(cc_code, cost_center_code) AS cc_code,
               COALESCE(cc_name, cost_center_name, name) AS cc_name,
               department, cc_type, is_production,
               COALESCE(shift_capacity_hrs_per_month, shift_capacity_hrs_month, 0) AS shift_capacity_hrs_per_month,
               description, effective_from, effective_to, status,
               created_at, created_by, updated_at, updated_by
        FROM public.cost_center_master
        WHERE {$whereSql}
        ORDER BY {$sortBy} {$sortDir}, id ASC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmt = $custPdo->prepare($sql);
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

function getCostCenter(PDO $custPdo, int $id, string $companyCode = ''): ?array {
    ensureMasterManagementTablesExist($custPdo);
    $sql = "SELECT id, customer_code, company_code, division_code, location_code,
                   COALESCE(cc_code, cost_center_code) AS cc_code,
                   COALESCE(cc_name, cost_center_name, name) AS cc_name,
                   department, cc_type, is_production,
                   COALESCE(shift_capacity_hrs_per_month, shift_capacity_hrs_month, 0) AS shift_capacity_hrs_per_month,
                   description, effective_from, effective_to, status,
                   created_at, created_by, updated_at, updated_by
            FROM public.cost_center_master WHERE id = :id";
    $params = [':id' => $id];
    if ($companyCode !== '') {
        $sql .= " AND LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }
    $stmt = $custPdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function saveCostCenter(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $code = strtoupper(trim((string)($data['cc_code'] ?? $data['cost_center_code'] ?? '')));
    $name = trim((string)($data['cc_name'] ?? $data['cost_center_name'] ?? $data['name'] ?? ''));
    $department = trim((string)($data['department'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $ccType = trim((string)($data['cc_type'] ?? 'Production'));
    $isProd = isset($data['is_production']) ? (int)$data['is_production'] : 1;
    $capacity = (float)($data['shift_capacity_hrs_per_month'] ?? 0.0);
    $status = ucfirst(strtolower(trim((string)($data['status'] ?? 'Active'))));
    $effectiveFrom = !empty($data['effective_from']) ? $data['effective_from'] : date('Y-m-d');
    $effectiveTo = !empty($data['effective_to']) ? $data['effective_to'] : null;
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($companyCode === '') {
        throw new InvalidArgumentException("Company context is required for Cost Center.");
    }
    if ($code === '') {
        throw new InvalidArgumentException("Cost Center Code cannot be empty.");
    }
    if ($name === '') {
        throw new InvalidArgumentException("Cost Center Name cannot be empty.");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    // Duplicate Check
    $dupSql = "SELECT id FROM public.cost_center_master WHERE LOWER(company_code) = LOWER(:comp) AND (UPPER(cc_code) = UPPER(:code) OR UPPER(cost_center_code) = UPPER(:code))";
    $dupParams = [':comp' => $companyCode, ':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $custPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("Cost Center Code '{$code}' already exists for company '{$companyCode}'.");
    }

    if ($id === null) {
        $stmt = $custPdo->prepare("
            INSERT INTO public.cost_center_master (
                company_code, cc_code, cost_center_code, cc_name, cost_center_name, name,
                department, cc_type, is_production, shift_capacity_hrs_per_month, shift_capacity_hrs_month,
                description, effective_from, effective_to, status,
                created_by, updated_by, created_at, updated_at
            ) VALUES (
                :comp, :code, :code, :name, :name, :name,
                :dept, :cctype, :isprod, :cap, :cap,
                :desc, :eff_from, :eff_to, :status,
                :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            ) RETURNING id
        ");
        $stmt->execute([
            ':comp'     => $companyCode,
            ':code'     => $code,
            ':name'     => $name,
            ':dept'     => $department,
            ':cctype'   => $ccType,
            ':isprod'   => $isProd,
            ':cap'      => $capacity,
            ':desc'     => $desc,
            ':eff_from' => $effectiveFrom,
            ':eff_to'   => $effectiveTo,
            ':status'   => $status,
            ':uid'      => $userId > 0 ? $userId : null
        ]);
        $newId = (int)$stmt->fetchColumn();

        logMasterAudit('CREATE_COST_CENTER', 'cost_center_master', $newId, [
            'cc_code'      => $code,
            'cc_name'      => $name,
            'department'   => $department,
            'company_code' => $companyCode
        ], null, ['id' => $newId, 'cc_code' => $code, 'cc_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "Cost Center '{$code}' created successfully."];
    } else {
        $existing = getCostCenter($custPdo, $id, $companyCode);
        if (!$existing) {
            throw new RuntimeException("Cost Center record ID {$id} not found.");
        }

        $stmt = $custPdo->prepare("
            UPDATE public.cost_center_master
            SET cc_code                      = :code,
                cost_center_code             = :code,
                cc_name                      = :name,
                cost_center_name             = :name,
                name                         = :name,
                department                   = :dept,
                cc_type                      = :cctype,
                is_production                = :isprod,
                shift_capacity_hrs_per_month = :cap,
                shift_capacity_hrs_month     = :cap,
                description                  = :desc,
                effective_from               = :eff_from,
                effective_to                 = :eff_to,
                status                       = :status,
                updated_by                   = :uid,
                updated_at                   = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $stmt->execute([
            ':code'     => $code,
            ':name'     => $name,
            ':dept'     => $department,
            ':cctype'   => $ccType,
            ':isprod'   => $isProd,
            ':cap'      => $capacity,
            ':desc'     => $desc,
            ':eff_from' => $effectiveFrom,
            ':eff_to'   => $effectiveTo,
            ':status'   => $status,
            ':uid'      => $userId > 0 ? $userId : null,
            ':id'       => $id
        ]);

        logMasterAudit('UPDATE_COST_CENTER', 'cost_center_master', $id, [
            'cc_code'      => $code,
            'company_code' => $companyCode
        ], $existing, ['id' => $id, 'cc_code' => $code, 'cc_name' => $name, 'status' => $status]);

        return ['success' => true, 'id' => $id, 'action' => 'updated', 'message' => "Cost Center '{$code}' updated successfully."];
    }
}

function deleteCostCenter(PDO $custPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureMasterManagementTablesExist($custPdo);
    $existing = getCostCenter($custPdo, $id);
    if (!$existing) {
        throw new RuntimeException("Cost Center record ID {$id} not found.");
    }

    // Check references in trial_balance_mappings
    $refStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.trial_balance_mappings WHERE cost_center_id = :id AND is_active = TRUE");
    $refStmt->execute([':id' => $id]);
    $refCount = (int)$refStmt->fetchColumn();

    // Check references in routing if legacy cc_code column exists
    $ccCode = $existing['cc_code'];
    $routingCount = 0;
    try {
        $hasRoutingCc = $custPdo->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = 'routing' AND column_name = 'cc_code'
            LIMIT 1
        ")->fetchColumn();
        if ($hasRoutingCc) {
            $rStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.routing WHERE cc_code = :code");
            $rStmt->execute([':code' => $ccCode]);
            $routingCount = (int)$rStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $routingCount = 0;
    }

    $totalRefs = $refCount + $routingCount;

    if ($totalRefs > 0 && !$forceDeactivate) {
        $upd = $custPdo->prepare("UPDATE public.cost_center_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $upd->execute([':id' => $id]);

        logMasterAudit('DEACTIVATE_COST_CENTER', 'cost_center_master', $id, [
            'reason' => "Referenced by {$totalRefs} record(s) ({$refCount} TB mapping(s), {$routingCount} routing operations). Deactivated.",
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

    $upd = $custPdo->prepare("UPDATE public.cost_center_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
    $upd->execute([':id' => $id]);

    logMasterAudit('DEACTIVATE_COST_CENTER', 'cost_center_master', $id, ['code' => $ccCode], $existing, ['id' => $id, 'status' => 'Inactive']);

    return [
        'success'    => true,
        'action'     => 'deactivated',
        'referenced' => false,
        'message'    => "Cost Center '{$ccCode}' deactivated successfully."
    ];
}

function bulkSaveCostCenters(PDO $custPdo, array $rows, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $results = [];
    $successCount = 0;
    $failureCount = 0;
    $seenCodes = [];

    $custPdo->beginTransaction();
    try {
        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 1;
            $code = strtoupper(trim((string)($row['cc_code'] ?? $row['cost_center_code'] ?? '')));

            if ($code !== '' && isset($seenCodes[$code])) {
                $failureCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'status'  => 'FAILED',
                    'message' => "Duplicate Cost Center Code '{$code}' encountered within the same upload batch (first seen at row {$seenCodes[$code]})."
                ];
                continue;
            }

            try {
                $saveRes = saveCostCenter($custPdo, $row, $userContext);
                $seenCodes[$code] = $rowNum;
                $successCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'id'      => $saveRes['id'],
                    'status'  => 'SUCCESS',
                    'action'  => $saveRes['action'],
                    'message' => $saveRes['message']
                ];
            } catch (Throwable $re) {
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
   C. NATURE OF EXPENSE MASTER
   ========================================================================= */

function listNatureOfExpenses(PDO $custPdo, array $filters = []): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($filters['company_code'] ?? ''));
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

    if ($companyCode !== '') {
        $where[] = "LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }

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

    $cntStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.nature_of_expense_master WHERE {$whereSql}");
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
    $stmt = $custPdo->prepare($sql);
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

function getNatureOfExpense(PDO $custPdo, int $id, string $companyCode = ''): ?array {
    ensureMasterManagementTablesExist($custPdo);
    $sql = "SELECT * FROM public.nature_of_expense_master WHERE id = :id";
    $params = [':id' => $id];
    if ($companyCode !== '') {
        $sql .= " AND LOWER(company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }
    $stmt = $custPdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function saveNatureOfExpense(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $id = isset($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $code = strtoupper(trim((string)($data['expense_code'] ?? '')));
    $nature = trim((string)($data['nature_of_expense'] ?? ''));
    $category = trim((string)($data['expense_category'] ?? ''));
    $desc = trim((string)($data['description'] ?? ''));
    $status = ucfirst(strtolower(trim((string)($data['status'] ?? 'Active'))));
    $displayOrder = (int)($data['display_order'] ?? 0);
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($companyCode === '') {
        throw new InvalidArgumentException("Company context is required for Nature of Expense.");
    }
    if ($code === '') {
        throw new InvalidArgumentException("Expense Code cannot be empty.");
    }
    if ($nature === '') {
        throw new InvalidArgumentException("Nature of Expense cannot be empty (e.g. 'Variable', 'Fixed', 'Semi-Variable').");
    }
    if (!in_array($status, ['Active', 'Inactive'])) {
        throw new InvalidArgumentException("Status must be either 'Active' or 'Inactive'.");
    }

    // Duplicate Check
    $dupSql = "SELECT id FROM public.nature_of_expense_master WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(expense_code) = UPPER(:code)";
    $dupParams = [':comp' => $companyCode, ':code' => $code];
    if ($id !== null) {
        $dupSql .= " AND id != :id";
        $dupParams[':id'] = $id;
    }
    $dupStmt = $custPdo->prepare($dupSql);
    $dupStmt->execute($dupParams);
    if ($dupStmt->fetch()) {
        throw new InvalidArgumentException("Expense Code '{$code}' already exists for company '{$companyCode}'.");
    }

    if ($id === null) {
        $stmt = $custPdo->prepare("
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
            'company_code'      => $companyCode
        ], null, ['id' => $newId, 'expense_code' => $code, 'nature_of_expense' => $nature, 'status' => $status]);

        return ['success' => true, 'id' => $newId, 'action' => 'created', 'message' => "Nature of Expense '{$code}' created successfully."];
    } else {
        $existing = getNatureOfExpense($custPdo, $id, $companyCode);
        if (!$existing) {
            throw new RuntimeException("Nature of Expense record ID {$id} not found.");
        }

        $stmt = $custPdo->prepare("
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
            'company_code' => $companyCode
        ], $existing, ['id' => $id, 'expense_code' => $code, 'nature_of_expense' => $nature, 'status' => $status]);

        return ['success' => true, 'id' => $id, 'action' => 'updated', 'message' => "Nature of Expense '{$code}' updated successfully."];
    }
}

function deleteNatureOfExpense(PDO $custPdo, int $id, array $userContext, bool $forceDeactivate = false): array {
    ensureMasterManagementTablesExist($custPdo);
    $existing = getNatureOfExpense($custPdo, $id);
    if (!$existing) {
        throw new RuntimeException("Nature of Expense record ID {$id} not found.");
    }

    $refStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.trial_balance_mappings WHERE expense_id = :id AND is_active = TRUE");
    $refStmt->execute([':id' => $id]);
    $refCount = (int)$refStmt->fetchColumn();

    if ($refCount > 0 && !$forceDeactivate) {
        $upd = $custPdo->prepare("UPDATE public.nature_of_expense_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $upd->execute([':id' => $id]);

        logMasterAudit('DEACTIVATE_NATURE_OF_EXPENSE', 'nature_of_expense_master', $id, [
            'reason' => "Referenced by {$refCount} active Trial Balance mapping(s). Deactivated.",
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

    $upd = $custPdo->prepare("UPDATE public.nature_of_expense_master SET status = 'Inactive', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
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
    ensureMasterManagementTablesExist($custPdo);
    $results = [];
    $successCount = 0;
    $failureCount = 0;
    $seenCodes = [];

    $custPdo->beginTransaction();
    try {
        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 1;
            $code = strtoupper(trim((string)($row['expense_code'] ?? '')));

            if ($code !== '' && isset($seenCodes[$code])) {
                $failureCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'status'  => 'FAILED',
                    'message' => "Duplicate Expense Code '{$code}' encountered within the same upload batch (first seen at row {$seenCodes[$code]})."
                ];
                continue;
            }

            try {
                $saveRes = saveNatureOfExpense($custPdo, $row, $userContext);
                $seenCodes[$code] = $rowNum;
                $successCount++;
                $results[] = [
                    'row'     => $rowNum,
                    'code'    => $code,
                    'id'      => $saveRes['id'],
                    'status'  => 'SUCCESS',
                    'action'  => $saveRes['action'],
                    'message' => $saveRes['message']
                ];
            } catch (Throwable $re) {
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
   ========================================================================= */

/**
 * Returns Trial Balance mapping options (active masters only).
 * Inactive masters are strictly prohibited from new mappings.
 */
function getMasterMappingOptions(PDO $custPdo, string $companyCode): array {
    ensureMasterManagementTablesExist($custPdo);

    // Active P&L Groups
    $plStmt = $custPdo->prepare("
        SELECT id, pl_group_code, pl_group_name, description
        FROM public.pl_group_master
        WHERE LOWER(company_code) = LOWER(:comp) AND status = 'Active'
        ORDER BY display_order ASC, pl_group_name ASC
    ");
    $plStmt->execute([':comp' => $companyCode]);
    $plGroups = $plStmt->fetchAll(PDO::FETCH_ASSOC);

    // Active Cost Centers
    $ccStmt = $custPdo->prepare("
        SELECT id, COALESCE(cc_code, cost_center_code) AS cc_code,
               COALESCE(cc_name, cost_center_name, name) AS cc_name,
               department, cc_type
        FROM public.cost_center_master
        WHERE LOWER(company_code) = LOWER(:comp) AND status = 'Active'
        ORDER BY cc_code ASC
    ");
    $ccStmt->execute([':comp' => $companyCode]);
    $costCenters = $ccStmt->fetchAll(PDO::FETCH_ASSOC);

    // Active Nature of Expenses
    $noeStmt = $custPdo->prepare("
        SELECT id, expense_code, nature_of_expense, expense_category
        FROM public.nature_of_expense_master
        WHERE LOWER(company_code) = LOWER(:comp) AND status = 'Active'
        ORDER BY display_order ASC, expense_code ASC
    ");
    $noeStmt->execute([':comp' => $companyCode]);
    $expenses = $noeStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'company_code'       => $companyCode,
        'pl_groups'          => $plGroups,
        'cost_centers'       => $costCenters,
        'nature_of_expenses' => $expenses
    ];
}

/**
 * Retrieves the comprehensive Trial Balance mapping workbench.
 * Identifies Mapped, Unmapped, Pending, and Invalid mapping statuses.
 */
function getTrialBalanceMappingDesk(PDO $custPdo, array $filters = []): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($filters['company_code'] ?? ''));
    $periodId = isset($filters['period_id']) && $filters['period_id'] !== '' ? (int)$filters['period_id'] : null;
    $mappingStatus = trim((string)($filters['mapping_status'] ?? ''));
    $search = trim((string)($filters['search'] ?? ''));
    $page = max(1, (int)($filters['page'] ?? 1));
    $limit = max(1, min(1000, (int)($filters['limit'] ?? 100)));
    $offset = ($page - 1) * $limit;

    // Check if trial_balance table exists
    $chk = $custPdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema='public' AND table_name='trial_balance'");
    if (!$chk->fetch()) {
        return [
            'summary' => ['total' => 0, 'mapped' => 0, 'unmapped' => 0, 'pending' => 0, 'invalid' => 0],
            'records' => [],
            'page'    => $page,
            'limit'   => $limit,
            'pages'   => 0
        ];
    }

    $where = ["1=1"];
    $params = [];

    if ($companyCode !== '') {
        $where[] = "LOWER(tb.company_code) = LOWER(:comp)";
        $params[':comp'] = $companyCode;
    }

    if ($periodId !== null) {
        $where[] = "tb.period_id = :period";
        $params[':period'] = $periodId;
    }

    if ($search !== '') {
        $where[] = "(tb.acc_code ILIKE :search OR tb.description ILIKE :search)";
        $params[':search'] = "%{$search}%";
    }

    $whereSql = implode(' AND ', $where);

    // Fetch distinct accounts with their balance from trial_balance
    $baseSql = "
        SELECT tb.id AS tb_id,
               tb.acc_code,
               tb.description AS account_description,
               tb.company_code,
               tb.division_code,
               tb.location_code,
               tb.period_id,
               tb.period_code,
               tb.closing_balance,
               tb.closing_balance_sign_d_c,
               tb.transacted_debit,
               tb.transacted_credit
        FROM public.trial_balance tb
        WHERE {$whereSql}
        ORDER BY tb.acc_code ASC, tb.id ASC
    ";

    $stmt = $custPdo->prepare($baseSql);
    $stmt->execute($params);
    $tbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch active mappings for this company
    $mapSql = "
        SELECT m.id AS mapping_id,
               m.acc_code,
               m.tb_id,
               m.pl_group_id,
               m.cost_center_id,
               m.expense_id,
               m.allocation_ratio,
               m.allocation_percentage,
               m.allocated_amount,
               m.mapping_status,
               m.version,
               m.notes,
               pl.pl_group_code,
               pl.pl_group_name,
               pl.status AS pl_status,
               COALESCE(cc.cc_code, cc.cost_center_code) AS cc_code,
               COALESCE(cc.cc_name, cc.cost_center_name) AS cc_name,
               cc.status AS cc_status,
               noe.expense_code,
               noe.nature_of_expense,
               noe.expense_category,
               noe.status AS noe_status
        FROM public.trial_balance_mappings m
        LEFT JOIN public.pl_group_master pl ON m.pl_group_id = pl.id
        LEFT JOIN public.cost_center_master cc ON m.cost_center_id = cc.id
        LEFT JOIN public.nature_of_expense_master noe ON m.expense_id = noe.id
        WHERE LOWER(m.company_code) = LOWER(:comp) AND m.is_active = TRUE
    ";
    $mapStmt = $custPdo->prepare($mapSql);
    $mapStmt->execute([':comp' => $companyCode]);
    $allMappings = $mapStmt->fetchAll(PDO::FETCH_ASSOC);

    // Group mappings by account code
    $mappingByAcc = [];
    foreach ($allMappings as $m) {
        $acc = strtoupper(trim($m['acc_code']));
        if (!isset($mappingByAcc[$acc])) {
            $mappingByAcc[$acc] = [];
        }
        $mappingByAcc[$acc][] = $m;
    }

    $summary = [
        'total_accounts' => count($tbRows),
        'mapped'         => 0,
        'unmapped'       => 0,
        'pending'        => 0,
        'invalid'        => 0
    ];

    $deskRows = [];

    foreach ($tbRows as $r) {
        $accCode = strtoupper(trim($r['acc_code']));
        $mappings = $mappingByAcc[$accCode] ?? [];

        $computedStatus = 'Unmapped';
        if (!empty($mappings)) {
            $hasInvalidMaster = false;
            $hasPending = false;
            foreach ($mappings as $m) {
                if (($m['pl_status'] && $m['pl_status'] !== 'Active') ||
                    ($m['cc_status'] && $m['cc_status'] !== 'Active') ||
                    ($m['noe_status'] && $m['noe_status'] !== 'Active')) {
                    $hasInvalidMaster = true;
                }
                if ($m['mapping_status'] === 'Pending') {
                    $hasPending = true;
                }
            }

            if ($hasInvalidMaster) {
                $computedStatus = 'Invalid';
            } elseif ($hasPending) {
                $computedStatus = 'Pending';
            } else {
                $computedStatus = 'Mapped';
            }
        }

        // Increment summary
        if ($computedStatus === 'Mapped') $summary['mapped']++;
        elseif ($computedStatus === 'Unmapped') $summary['unmapped']++;
        elseif ($computedStatus === 'Pending') $summary['pending']++;
        elseif ($computedStatus === 'Invalid') $summary['invalid']++;

        if ($mappingStatus !== '' && strtoupper($mappingStatus) !== 'ALL') {
            if (strtoupper($mappingStatus) !== strtoupper($computedStatus)) {
                continue;
            }
        }

        $deskRows[] = [
            'tb_id'               => (int)$r['tb_id'],
            'acc_code'            => $accCode,
            'account_description' => $r['account_description'],
            'closing_balance'     => (float)$r['closing_balance'],
            'closing_sign'        => $r['closing_balance_sign_d_c'],
            'transacted_debit'    => (float)$r['transacted_debit'],
            'transacted_credit'   => (float)$r['transacted_credit'],
            'period_id'           => $r['period_id'],
            'period_code'         => $r['period_code'],
            'status'              => $computedStatus,
            'mapping_count'       => count($mappings),
            'mappings'            => $mappings
        ];
    }

    $totalFiltered = count($deskRows);
    $paginatedRows = array_slice($deskRows, $offset, $limit);

    return [
        'summary'       => $summary,
        'records'       => $paginatedRows,
        'total_records' => $totalFiltered,
        'page'          => $page,
        'limit'         => $limit,
        'total_pages'   => ceil($totalFiltered / $limit) ?: 1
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
 * Fully supports 1:1 and 1:many multi-Cost-Center allocations.
 */
function saveTrialBalanceAccountMapping(PDO $custPdo, array $data, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $companyCode = trim((string)($data['company_code'] ?? $userContext['company_code'] ?? ''));
    $accCode = strtoupper(trim((string)($data['acc_code'] ?? '')));
    $tbId = isset($data['tb_id']) && (int)$data['tb_id'] > 0 ? (int)$data['tb_id'] : null;
    $periodId = isset($data['period_id']) ? (int)$data['period_id'] : null;
    $periodCode = trim((string)($data['period_code'] ?? ''));
    $notes = trim((string)($data['notes'] ?? ''));
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($companyCode === '') {
        throw new InvalidArgumentException("Company context is required for Trial Balance mapping.");
    }
    if ($accCode === '') {
        throw new InvalidArgumentException("Account Code (acc_code) cannot be empty.");
    }

    // Support single mapping OR multiple allocations
    $allocations = [];
    if (isset($data['allocations']) && is_array($data['allocations']) && !empty($data['allocations'])) {
        $allocations = $data['allocations'];
    } else {
        // Single 1:1 mapping structure
        $allocations[] = [
            'pl_group_id'           => $data['pl_group_id'] ?? null,
            'cost_center_id'        => $data['cost_center_id'] ?? null,
            'expense_id'            => $data['expense_id'] ?? null,
            'allocation_ratio'      => $data['allocation_ratio'] ?? 1.0,
            'allocation_percentage' => $data['allocation_percentage'] ?? 100.0,
            'allocated_amount'      => $data['allocated_amount'] ?? 0.0,
            'notes'                 => $notes
        ];
    }

    // Validate allocations
    $totalPercentage = 0.0;
    $validatedAllocations = [];

    foreach ($allocations as $idx => $alloc) {
        $plId = isset($alloc['pl_group_id']) && (int)$alloc['pl_group_id'] > 0 ? (int)$alloc['pl_group_id'] : null;
        $ccId = isset($alloc['cost_center_id']) && (int)$alloc['cost_center_id'] > 0 ? (int)$alloc['cost_center_id'] : null;
        $expId = isset($alloc['expense_id']) && (int)$alloc['expense_id'] > 0 ? (int)$alloc['expense_id'] : null;
        $ratio = isset($alloc['allocation_ratio']) ? (float)$alloc['allocation_ratio'] : 1.0;
        $pct = isset($alloc['allocation_percentage']) ? (float)$alloc['allocation_percentage'] : ($ratio * 100.0);
        $amount = (float)($alloc['allocated_amount'] ?? 0.0);

        if (!$plId && !$ccId && !$expId) {
            throw new InvalidArgumentException("Allocation row " . ($idx + 1) . " must specify at least one master (P&L Group, Cost Center, or Nature of Expense).");
        }

        // Verify active status of referenced masters
        if ($plId) {
            $pl = getPlGroup($custPdo, $plId);
            if (!$pl || $pl['status'] !== 'Active') {
                throw new InvalidArgumentException("Specified P&L Group (ID {$plId}) is not active or does not exist.");
            }
        }
        if ($ccId) {
            $cc = getCostCenter($custPdo, $ccId);
            if (!$cc || $cc['status'] !== 'Active') {
                throw new InvalidArgumentException("Specified Cost Center (ID {$ccId}) is not active or does not exist.");
            }
        }
        if ($expId) {
            $exp = getNatureOfExpense($custPdo, $expId);
            if (!$exp || $exp['status'] !== 'Active') {
                throw new InvalidArgumentException("Specified Nature of Expense (ID {$expId}) is not active or does not exist.");
            }
        }

        $totalPercentage += $pct;
        $validatedAllocations[] = [
            'pl_group_id'           => $plId,
            'cost_center_id'        => $ccId,
            'expense_id'            => $expId,
            'allocation_ratio'      => $ratio,
            'allocation_percentage' => $pct,
            'allocated_amount'      => $amount,
            'notes'                 => trim((string)($alloc['notes'] ?? $notes))
        ];
    }

    if (count($validatedAllocations) > 1 && abs($totalPercentage - 100.0) > 0.05) {
        throw new InvalidArgumentException("Sum of multi-Cost-Center allocation percentages must equal 100.0% (Current: {$totalPercentage}%).");
    }

    $custPdo->beginTransaction();
    try {
        // Determine version
        $verStmt = $custPdo->prepare("
            SELECT COALESCE(MAX(version), 0) + 1 
            FROM public.trial_balance_mappings 
            WHERE LOWER(company_code) = LOWER(:comp) AND UPPER(acc_code) = UPPER(:acc)
        ");
        $verStmt->execute([':comp' => $companyCode, ':acc' => $accCode]);
        $nextVersion = (int)$verStmt->fetchColumn() ?: 1;

        // Archive / deactivate previous active mappings for this account in this company
        $deact = $custPdo->prepare("
            UPDATE public.trial_balance_mappings
            SET is_active = FALSE,
                effective_to = CURRENT_DATE,
                updated_at = CURRENT_TIMESTAMP,
                updated_by = :uid
            WHERE LOWER(company_code) = LOWER(:comp) 
              AND UPPER(acc_code) = UPPER(:acc)
              AND is_active = TRUE
        ");
        $deact->execute([
            ':uid'  => $userId > 0 ? $userId : null,
            ':comp' => $companyCode,
            ':acc'  => $accCode
        ]);

        $insStmt = $custPdo->prepare("
            INSERT INTO public.trial_balance_mappings (
                company_code, period_id, period_code, tb_id, acc_code,
                pl_group_id, cost_center_id, expense_id,
                allocation_ratio, allocation_percentage, allocated_amount,
                mapping_status, version, effective_from, notes, is_active,
                created_by, updated_by, created_at, updated_at
            ) VALUES (
                :comp, :pid, :pcode, :tbid, :acc,
                :pl_id, :cc_id, :exp_id,
                :ratio, :pct, :amt,
                'Mapped', :ver, CURRENT_DATE, :notes, TRUE,
                :uid, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            )
        ");

        foreach ($validatedAllocations as $va) {
            $insStmt->execute([
                ':comp'   => $companyCode,
                ':pid'    => $periodId,
                ':pcode'  => $periodCode,
                ':tbid'   => $tbId,
                ':acc'    => $accCode,
                ':pl_id'  => $va['pl_group_id'],
                ':cc_id'  => $va['cost_center_id'],
                ':exp_id' => $va['expense_id'],
                ':ratio'  => $va['allocation_ratio'],
                ':pct'    => $va['allocation_percentage'],
                ':amt'    => $va['allocated_amount'],
                ':ver'    => $nextVersion,
                ':notes'  => $va['notes'],
                ':uid'    => $userId > 0 ? $userId : null
            ]);
        }

        $custPdo->commit();

        logMasterAudit('MAP_TRIAL_BALANCE', 'trial_balance_mappings', $accCode, [
            'company_code' => $companyCode,
            'acc_code'     => $accCode,
            'allocations'  => count($validatedAllocations),
            'version'      => $nextVersion
        ]);

        return [
            'success'     => true,
            'acc_code'    => $accCode,
            'version'     => $nextVersion,
            'allocations' => count($validatedAllocations),
            'message'     => "Account '{$accCode}' mapped successfully (Version {$nextVersion}, " . count($validatedAllocations) . " allocation lines)."
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw new RuntimeException("Failed to save Trial Balance mapping: " . $e->getMessage());
    }
}

/**
 * Removes or deactivates mapping for a Trial Balance account.
 */
function deleteTrialBalanceAccountMapping(PDO $custPdo, string $companyCode, string $accCode, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $userId = (int)($userContext['user_id'] ?? 0);

    $upd = $custPdo->prepare("
        UPDATE public.trial_balance_mappings
        SET is_active = FALSE,
            mapping_status = 'Unmapped',
            effective_to = CURRENT_DATE,
            updated_at = CURRENT_TIMESTAMP,
            updated_by = :uid
        WHERE LOWER(company_code) = LOWER(:comp) 
          AND UPPER(acc_code) = UPPER(:acc)
          AND is_active = TRUE
    ");
    $upd->execute([
        ':uid'  => $userId > 0 ? $userId : null,
        ':comp' => $companyCode,
        ':acc'  => strtoupper(trim($accCode))
    ]);

    $affected = $upd->rowCount();

    logMasterAudit('UNMAP_TRIAL_BALANCE', 'trial_balance_mappings', $accCode, [
        'company_code' => $companyCode,
        'acc_code'     => $accCode,
        'unmapped_rows' => $affected
    ]);

    return [
        'success'  => true,
        'acc_code' => $accCode,
        'affected' => $affected,
        'message'  => "Mapping for Account '{$accCode}' removed successfully."
    ];
}

/**
 * Automatically applies reusable approved mappings from historical periods
 * to unmapped accounts in the active period.
 */
function autoMapTrialBalanceAccounts(PDO $custPdo, string $companyCode, ?int $periodId, array $userContext): array {
    ensureMasterManagementTablesExist($custPdo);
    $userId = (int)($userContext['user_id'] ?? 0);

    // 1. Find all currently unmapped accounts in trial_balance
    $tbStmt = $custPdo->prepare("
        SELECT DISTINCT tb.acc_code, tb.id AS tb_id, tb.period_id, tb.period_code
        FROM public.trial_balance tb
        WHERE LOWER(tb.company_code) = LOWER(:comp)
          " . ($periodId ? "AND tb.period_id = :pid" : "") . "
          AND NOT EXISTS (
              SELECT 1 FROM public.trial_balance_mappings m
              WHERE LOWER(m.company_code) = LOWER(tb.company_code)
                AND UPPER(m.acc_code) = UPPER(tb.acc_code)
                AND m.is_active = TRUE
          )
    ");
    $tbParams = [':comp' => $companyCode];
    if ($periodId) $tbParams[':pid'] = $periodId;
    $tbStmt->execute($tbParams);
    $unmapped = $tbStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($unmapped)) {
        return [
            'success'      => true,
            'auto_mapped'  => 0,
            'remaining'    => 0,
            'message'      => "All Trial Balance accounts in Company '{$companyCode}' are already mapped."
        ];
    }

    // 2. Search for approved historical mappings in trial_balance_mappings
    $histStmt = $custPdo->prepare("
        SELECT m.acc_code, m.pl_group_id, m.cost_center_id, m.expense_id,
               m.allocation_ratio, m.allocation_percentage, m.notes
        FROM public.trial_balance_mappings m
        WHERE LOWER(m.company_code) = LOWER(:comp)
          AND m.mapping_status = 'Mapped'
        ORDER BY m.id DESC
    ");
    $histStmt->execute([':comp' => $companyCode]);
    $historyRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    $histByAcc = [];
    foreach ($historyRows as $hr) {
        $acc = strtoupper(trim($hr['acc_code']));
        if (!isset($histByAcc[$acc])) {
            $histByAcc[$acc] = [];
        }
        $histByAcc[$acc][] = $hr;
    }

    $autoMappedCount = 0;
    foreach ($unmapped as $u) {
        $acc = strtoupper(trim($u['acc_code']));
        if (isset($histByAcc[$acc])) {
            $allocs = $histByAcc[$acc];
            try {
                saveTrialBalanceAccountMapping($custPdo, [
                    'company_code' => $companyCode,
                    'acc_code'     => $acc,
                    'tb_id'        => $u['tb_id'],
                    'period_id'    => $u['period_id'],
                    'period_code'  => $u['period_code'],
                    'allocations'  => $allocs,
                    'notes'        => 'Auto-mapped from historical approved mapping.'
                ], $userContext);
                $autoMappedCount++;
            } catch (Throwable $e) {
                // If referenced master was deactivated, skip and leave unmapped
                error_log("Auto-map failed for {$acc}: " . $e->getMessage());
            }
        }
    }

    $remainingUnmapped = count($unmapped) - $autoMappedCount;

    return [
        'success'      => true,
        'auto_mapped'  => $autoMappedCount,
        'remaining'    => $remainingUnmapped,
        'message'      => "Auto-mapping completed: {$autoMappedCount} account(s) recognized and mapped from history. {$remainingUnmapped} account(s) remain unmapped."
    ];
}

/**
 * Returns historical versions and change log for an account's mapping.
 */
function getMappingHistory(PDO $custPdo, string $companyCode, string $accCode): array {
    ensureMasterManagementTablesExist($custPdo);
    $stmt = $custPdo->prepare("
        SELECT m.id, m.acc_code, m.version, m.allocation_ratio, m.allocation_percentage,
               m.mapping_status, m.is_active, m.effective_from, m.effective_to, m.created_at, m.notes,
               pl.pl_group_code, pl.pl_group_name,
               COALESCE(cc.cc_code, cc.cost_center_code) AS cc_code,
               COALESCE(cc.cc_name, cc.cost_center_name) AS cc_name,
               noe.expense_code, noe.nature_of_expense
        FROM public.trial_balance_mappings m
        LEFT JOIN public.pl_group_master pl ON m.pl_group_id = pl.id
        LEFT JOIN public.cost_center_master cc ON m.cost_center_id = cc.id
        LEFT JOIN public.nature_of_expense_master noe ON m.expense_id = noe.id
        WHERE LOWER(m.company_code) = LOWER(:comp) AND UPPER(m.acc_code) = UPPER(:acc)
        ORDER BY m.version DESC, m.id DESC
    ");
    $stmt->execute([':comp' => $companyCode, ':acc' => strtoupper(trim($accCode))]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
                'cost_center_code' => ['cost_center_code', 'cost center code', 'cost center', 'cc code', 'code', 'cc_code', 'cc', 'acode', 'acc_code'],
                'cost_center_name' => ['cost_center_name', 'cost center name', 'cost center description', 'cc name', 'name', 'cc_name', 'aname', 'acc_name'],
                'description'      => ['description', 'desc', 'remarks', 'details'],
                'department'       => ['department', 'dept', 'cost center department'],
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
