<?php
/**
 * COST360 - Costing Allocation & Dynamic Cost Centre Splits Service
 *
 * Manages normalized Cost Centre allocations in Customer DB (public.costing_allocation
 * and public.costing_allocation_history) while reading authoritative Cost Centre,
 * Costing Basis, P&L Group, and Nature of Expense definitions from the Global DB.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/masters.php';

/**
 * Ensures costing_allocation and costing_allocation_history exist in Customer DB.
 */
function ensureCostingAllocationTablesExist(PDO $custPdo): void {
    static $initialized = [];
    $pdoHash = spl_object_hash($custPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $cnt = (int)$custPdo->query("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = 'public'
          AND table_name IN ('costing_allocation', 'costing_allocation_history')
    ")->fetchColumn();

    if ($cnt < 2) {
        $custPdo->exec("SELECT pg_advisory_lock(8810140)");
        try {
            $migPath = __DIR__ . '/../database/migrations/014_costing_allocation.sql';
            if (file_exists($migPath)) {
                $sql = file_get_contents($migPath);
                if ($sql !== false && trim($sql) !== '') {
                    $custPdo->exec($sql);
                }
            }
        } finally {
            $custPdo->exec("SELECT pg_advisory_unlock(8810140)");
        }
    }

    if (function_exists('ensureCustomerObjectPrivileges')) {
        ensureCustomerObjectPrivileges($custPdo, 'costing_allocation');
        ensureCustomerObjectPrivileges($custPdo, 'costing_allocation_history');
    }
    $initialized[$pdoHash] = true;
}

/**
 * Computes exact paise-reconciled split amounts and validates 100.00% allocation.
 * Supports positive, negative, and zero closing amounts, plus decimal percentages.
 */
function calculateAndValidateCostingSplits(float $originalClosingAmount, array $rawSplits, ?array $globalCcMap = null): array {
    if (empty($rawSplits)) {
        throw new InvalidArgumentException('At least one Cost Centre allocation split is required.');
    }

    if ($globalCcMap === null) {
        $globalMaps = fetchGlobalMasterLookupMaps(getDbConnection());
        $globalCcMap = $globalMaps['cc'] ?? [];
    }

    $seenCc = [];
    $totalPct = 0.0;
    $normalized = [];

    foreach ($rawSplits as $idx => $sp) {
        $ccId = isset($sp['cost_centre_id']) ? (int)$sp['cost_centre_id'] : (int)($sp['cost_center_id'] ?? 0);
        if ($ccId <= 0) {
            throw new InvalidArgumentException("Row " . ($idx + 1) . ": A valid Target Cost Centre is required.");
        }
        if (isset($seenCc[$ccId])) {
            throw new InvalidArgumentException("Duplicate Cost Centre selected in allocation splits (Cost Centre ID {$ccId}).");
        }
        $seenCc[$ccId] = true;

        $ccInfo = $globalCcMap[$ccId] ?? null;
        if (!$ccInfo || strtoupper((string)($ccInfo['status'] ?? '')) !== 'ACTIVE') {
            throw new InvalidArgumentException("Selected Cost Centre ID {$ccId} is inactive or does not exist in Global Masters.");
        }

        $pctRaw = $sp['allocation_percentage'] ?? ($sp['percentage'] ?? null);
        if ($pctRaw === null || $pctRaw === '' || !is_numeric($pctRaw)) {
            throw new InvalidArgumentException("Row " . ($idx + 1) . ": Allocation percentage must be a valid number.");
        }
        $pct = round((float)$pctRaw, 4);
        if ($pct <= 0 || $pct > 100) {
            throw new InvalidArgumentException("Row " . ($idx + 1) . ": Allocation percentage must be greater than 0% and at most 100%.");
        }

        $totalPct = round($totalPct + $pct, 4);
        $normalized[] = [
            'cost_centre_id'        => $ccId,
            'cc_code'               => $ccInfo['cc_code'] ?? '',
            'cc_name'               => $ccInfo['cc_name'] ?? '',
            'allocation_percentage' => $pct,
        ];
    }

    if (abs($totalPct - 100.0) > 0.0001) {
        $diff = round(100.0 - $totalPct, 4);
        $msg = ($totalPct < 100.0)
            ? "Allocation total is " . number_format($totalPct, 2) . "% (Remaining unallocated: " . number_format($diff, 2) . "%). Total must equal 100.00%."
            : "Allocation total is " . number_format($totalPct, 2) . "% (Exceeds 100% by " . number_format(abs($diff), 2) . "%). Total must equal 100.00%.";
        throw new InvalidArgumentException($msg);
    }

    // Exact integer-paise arithmetic with final-row rounding reconciliation
    $totalPaise = (int)round($originalClosingAmount * 100);
    $allocatedPaiseSum = 0;
    $count = count($normalized);

    for ($i = 0; $i < $count; $i++) {
        if ($totalPaise === 0) {
            $rowPaise = 0;
        } elseif ($i === $count - 1) {
            $rowPaise = $totalPaise - $allocatedPaiseSum;
        } else {
            $rowPaise = (int)round($totalPaise * ($normalized[$i]['allocation_percentage'] / 100.0));
            $allocatedPaiseSum += $rowPaise;
        }
        $normalized[$i]['allocated_amount'] = round($rowPaise / 100.0, 2);
    }

    $totalAllocatedAmount = round(array_sum(array_column($normalized, 'allocated_amount')), 2);
    $origRounded = round($totalPaise / 100.0, 2);
    $remainingAmount = round($origRounded - $totalAllocatedAmount, 2);

    if (abs($remainingAmount) > 0.009) {
        throw new InvalidArgumentException("Allocated amount ({$totalAllocatedAmount}) does not reconcile with Original Closing Amount ({$origRounded}).");
    }

    return [
        'valid'                      => true,
        'balanced'                   => true,
        'original_closing_amount'    => $origRounded,
        'total_percentage'           => 100.00,
        'total_allocated_amount'     => $totalAllocatedAmount,
        'remaining_unallocated'      => 0.00,
        'splits'                     => $normalized,
    ];
}

/**
 * Saves or updates a Costing Allocation group for a single Trial Balance record.
 */
function saveCostingAllocation(PDO $custPdo, array $data, array $userContext): array {
    ensureCostingAllocationTablesExist($custPdo);

    $tbId = (int)($data['trial_balance_id'] ?? ($data['tb_id'] ?? 0));
    if ($tbId <= 0) {
        throw new InvalidArgumentException('Valid trial_balance_id is required.');
    }

    $companyCode = trim((string)($userContext['company_code'] ?? ''));
    $userId = (int)($userContext['user_id'] ?? 0);
    if ($companyCode === '') {
        throw new InvalidArgumentException('Active company context is required.');
    }

    // Fetch authoritative Trial Balance row from Customer DB (never trust frontend amounts)
    $tbStmt = $custPdo->prepare("
        SELECT id, customer_code, company_code, division_code, location_code,
               period_id, period_code, acc_code, description, closing_balance, closing_balance_sign_d_c
        FROM public.trial_balance
        WHERE id = ? AND LOWER(company_code) = LOWER(?)
        LIMIT 1
    ");
    $tbStmt->execute([$tbId, $companyCode]);
    $tbRow = $tbStmt->fetch(PDO::FETCH_ASSOC);
    if (!$tbRow) {
        throw new InvalidArgumentException("Trial Balance record #{$tbId} not found in company '{$companyCode}'.");
    }

    $origClosing = (float)($tbRow['closing_balance'] ?? 0);
    $splitsInput = $data['splits'] ?? ($data['allocations'] ?? []);

    $globalPdo = getDbConnection();
    $globalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $calc = calculateAndValidateCostingSplits($origClosing, is_array($splitsInput) ? $splitsInput : [], $globalMaps['cc'] ?? []);

    // Fetch linked 6-master IDs from active trial_balance_mappings if available
    $mapStmt = $custPdo->prepare("
        SELECT pl_group_id, expense_id, costing_basis_id
        FROM public.trial_balance_mappings
        WHERE LOWER(company_code) = LOWER(?) AND UPPER(acc_code) = UPPER(?) AND is_active = TRUE
        ORDER BY CASE WHEN UPPER(COALESCE(location_code,'')) = UPPER(?) THEN 0 ELSE 1 END, id DESC
        LIMIT 1
    ");
    $mapStmt->execute([$companyCode, $tbRow['acc_code'], (string)($tbRow['location_code'] ?? '')]);
    $mapRow = $mapStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $plGroupId = isset($data['pl_group_id']) && (int)$data['pl_group_id'] > 0 ? (int)$data['pl_group_id'] : (!empty($mapRow['pl_group_id']) ? (int)$mapRow['pl_group_id'] : null);
    $expenseId = isset($data['expense_id']) && (int)$data['expense_id'] > 0 ? (int)$data['expense_id'] : (!empty($mapRow['expense_id']) ? (int)$mapRow['expense_id'] : null);
    $costingBasisId = isset($data['costing_basis_id']) && (int)$data['costing_basis_id'] > 0 ? (int)$data['costing_basis_id'] : (!empty($mapRow['costing_basis_id']) ? (int)$mapRow['costing_basis_id'] : null);

    $reqStatus = trim((string)($data['allocation_status'] ?? 'Saved'));
    if (!in_array($reqStatus, ['Draft', 'Saved', 'Approved'], true)) {
        $reqStatus = 'Saved';
    }
    $remarks = trim((string)($data['remarks'] ?? ''));
    $allowOverwrite = !array_key_exists('allow_overwrite', $data) || !empty($data['allow_overwrite']);

    $custPdo->beginTransaction();
    try {
        $prevStmt = $custPdo->prepare("
            SELECT id, allocation_group_id, cost_centre_id, allocation_percentage, allocated_amount, allocation_status, version
            FROM public.costing_allocation
            WHERE trial_balance_id = ? AND is_active = TRUE AND deleted_at IS NULL
            ORDER BY id ASC
        ");
        $prevStmt->execute([$tbId]);
        $prevRows = $prevStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($prevRows)) {
            foreach ($prevRows as $pr) {
                if (($pr['allocation_status'] ?? '') === 'Approved' && !$allowOverwrite) {
                    throw new InvalidArgumentException("Approved Costing Allocation for Trial Balance #{$tbId} cannot be silently overwritten.");
                }
            }
            $custPdo->prepare("
                UPDATE public.costing_allocation
                SET is_active = FALSE,
                    allocation_status = 'Inactive',
                    updated_at = CURRENT_TIMESTAMP,
                    updated_by = ?
                WHERE trial_balance_id = ? AND is_active = TRUE AND deleted_at IS NULL
            ")->execute([$userId > 0 ? $userId : null, $tbId]);
        }

        $verStmt = $custPdo->prepare("SELECT COALESCE(MAX(version), 0) + 1 FROM public.costing_allocation WHERE trial_balance_id = ?");
        $verStmt->execute([$tbId]);
        $nextVersion = (int)$verStmt->fetchColumn() ?: 1;
        $groupId = 'ALLOC-' . $tbId . '-V' . $nextVersion . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

        $insStmt = $custPdo->prepare("
            INSERT INTO public.costing_allocation (
                allocation_group_id, trial_balance_id, customer_code,
                company_id, company_code, division_id, division_code,
                plant_id, location_code, period_id, period_code,
                account_code, account_name, pl_group_id, expense_id, costing_basis_id,
                cost_centre_id, allocation_percentage, allocated_amount, original_closing_amount,
                allocation_status, version, is_active, remarks,
                created_at, created_by, updated_at, updated_by
            ) VALUES (
                ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, TRUE, ?,
                CURRENT_TIMESTAMP, ?, CURRENT_TIMESTAMP, ?
            )
        ");

        $companyId = !empty($userContext['company_id']) ? (int)$userContext['company_id'] : null;
        $divisionId = !empty($userContext['division_id']) ? (int)$userContext['division_id'] : null;
        $plantId = !empty($userContext['plant_id']) ? (int)$userContext['plant_id'] : null;

        foreach ($calc['splits'] as $sp) {
            $insStmt->execute([
                $groupId,
                $tbId,
                $tbRow['customer_code'] ?? null,
                $companyId,
                $tbRow['company_code'],
                $divisionId,
                $tbRow['division_code'] ?? null,
                $plantId,
                $tbRow['location_code'] ?? null,
                (int)$tbRow['period_id'],
                $tbRow['period_code'] ?? null,
                $tbRow['acc_code'],
                $tbRow['description'] ?: $tbRow['acc_code'],
                $plGroupId,
                $expenseId,
                $costingBasisId,
                $sp['cost_centre_id'],
                $sp['allocation_percentage'],
                $sp['allocated_amount'],
                $calc['original_closing_amount'],
                $reqStatus,
                $nextVersion,
                $remarks !== '' ? $remarks : null,
                $userId > 0 ? $userId : null,
                $userId > 0 ? $userId : null,
            ]);
        }

        // Write immutable audit history
        $custPdo->prepare("
            INSERT INTO public.costing_allocation_history (
                allocation_group_id, trial_balance_id, company_code, location_code, period_id,
                account_code, version, action, previous_allocations, new_allocations, reason, changed_by, changed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, CURRENT_TIMESTAMP)
        ")->execute([
            $groupId,
            $tbId,
            $tbRow['company_code'],
            $tbRow['location_code'] ?? null,
            (int)$tbRow['period_id'],
            $tbRow['acc_code'],
            $nextVersion,
            empty($prevRows) ? 'CREATE' : 'UPDATE',
            !empty($prevRows) ? json_encode($prevRows) : null,
            json_encode($calc['splits']),
            $remarks !== '' ? $remarks : null,
            $userId > 0 ? $userId : null,
        ]);

        $custPdo->commit();

        logMasterAudit('SAVE_COSTING_ALLOCATION', 'costing_allocation', $tbId, [
            'allocation_group_id' => $groupId,
            'company_code'        => $tbRow['company_code'],
            'location_code'       => $tbRow['location_code'] ?? '',
            'period_id'           => (int)$tbRow['period_id'],
            'acc_code'            => $tbRow['acc_code'],
            'version'             => $nextVersion,
            'splits_count'        => count($calc['splits']),
            'total_amount'        => $calc['total_allocated_amount'],
        ]);

        return [
            'success'             => true,
            'allocation_group_id' => $groupId,
            'trial_balance_id'    => $tbId,
            'version'             => $nextVersion,
            'allocation_status'   => $reqStatus,
            'summary'             => $calc,
            'message'             => "Costing Allocation saved ({$groupId}, v{$nextVersion}).",
        ];
    } catch (Throwable $e) {
        if ($custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Bulk saves Costing Allocations for multiple Trial Balance rows in an atomic transaction.
 */
function bulkSaveCostingAllocations(PDO $custPdo, array $items, array $userContext): array {
    ensureCostingAllocationTablesExist($custPdo);
    if (empty($items)) {
        throw new InvalidArgumentException('No costing allocations provided.');
    }

    $results = [];
    $successCount = 0;
    $failureCount = 0;

    foreach ($items as $idx => $item) {
        try {
            $res = saveCostingAllocation($custPdo, $item, $userContext);
            $successCount++;
            $results[] = [
                'index'               => $idx + 1,
                'trial_balance_id'    => $res['trial_balance_id'],
                'allocation_group_id' => $res['allocation_group_id'],
                'status'              => 'SUCCESS',
                'message'             => $res['message'],
            ];
        } catch (Throwable $e) {
            $failureCount++;
            $results[] = [
                'index'            => $idx + 1,
                'trial_balance_id' => (int)($item['trial_balance_id'] ?? ($item['tb_id'] ?? 0)),
                'status'           => 'FAILED',
                'message'          => $e->getMessage(),
            ];
        }
    }

    return [
        'success'       => ($failureCount === 0 || $successCount > 0),
        'total_items'   => count($items),
        'success_count' => $successCount,
        'failure_count' => $failureCount,
        'results'       => $results,
        'message'       => "Saved {$successCount} costing allocation(s)" . ($failureCount > 0 ? ", {$failureCount} failed." : "."),
    ];
}

/**
 * Returns dynamic Cost Centre columns actually used in costing_allocation for the selected scope,
 * along with per-TB-row allocation amounts & percentages.
 */
function getDynamicCostCentreColumnsAndValues(PDO $custPdo, array $filters): array {
    ensureCostingAllocationTablesExist($custPdo);

    $companyCode = trim((string)($filters['company_code'] ?? ''));
    $divisionCode = trim((string)($filters['division_code'] ?? ''));
    $plant = trim((string)($filters['plant'] ?? ($filters['location_code'] ?? '')));
    $periodId = isset($filters['period_id']) && $filters['period_id'] !== '' && strtoupper((string)$filters['period_id']) !== 'ALL'
        ? (int)$filters['period_id'] : null;

    $where = ['ca.is_active = TRUE', 'ca.deleted_at IS NULL'];
    $params = [];

    if ($companyCode !== '') {
        $where[] = 'LOWER(ca.company_code) = LOWER(?)';
        $params[] = $companyCode;
    }
    if ($divisionCode !== '' && strtoupper($divisionCode) !== 'ALL') {
        $where[] = 'LOWER(COALESCE(ca.division_code, \'\')) = LOWER(?)';
        $params[] = $divisionCode;
    }
    if ($plant !== '' && strtoupper($plant) !== 'ALL' && strtoupper($plant) !== 'CONSO') {
        $where[] = 'UPPER(COALESCE(ca.location_code, \'\')) = UPPER(?)';
        $params[] = $plant;
    }
    if ($periodId !== null && $periodId > 0) {
        $where[] = 'ca.period_id = ?';
        $params[] = $periodId;
    }

    $whereSql = implode(' AND ', $where);
    $stmt = $custPdo->prepare("
        SELECT ca.trial_balance_id, ca.allocation_group_id, ca.cost_centre_id,
               ca.allocation_percentage, ca.allocated_amount, ca.original_closing_amount,
               ca.allocation_status, ca.version
        FROM public.costing_allocation ca
        WHERE {$whereSql}
        ORDER BY ca.trial_balance_id ASC, ca.id ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $globalMaps = fetchGlobalMasterLookupMaps(getDbConnection());
    $ccMap = $globalMaps['cc'] ?? [];

    $columnsMap = [];
    $byTbId = [];

    foreach ($rows as $r) {
        $ccId = (int)$r['cost_centre_id'];
        $tbId = (int)$r['trial_balance_id'];
        $ccInfo = $ccMap[$ccId] ?? ['cc_code' => "CC-{$ccId}", 'cc_name' => "Cost Centre #{$ccId}"];

        if (!isset($columnsMap[$ccId])) {
            $columnsMap[$ccId] = [
                'cost_centre_id' => $ccId,
                'cc_code'        => $ccInfo['cc_code'] ?? '',
                'cc_name'        => $ccInfo['cc_name'] ?? '',
            ];
        }

        if (!isset($byTbId[$tbId])) {
            $byTbId[$tbId] = [
                'allocation_group_id'     => $r['allocation_group_id'],
                'allocation_status'       => $r['allocation_status'],
                'version'                 => (int)$r['version'],
                'original_closing_amount' => (float)$r['original_closing_amount'],
                'splits'                  => [],
            ];
        }

        $byTbId[$tbId]['splits'][] = [
            'cost_centre_id'        => $ccId,
            'cc_code'               => $ccInfo['cc_code'] ?? '',
            'cc_name'               => $ccInfo['cc_name'] ?? '',
            'allocation_percentage' => (float)$r['allocation_percentage'],
            'allocated_amount'      => (float)$r['allocated_amount'],
        ];
    }

    $columns = array_values($columnsMap);
    usort($columns, fn($a, $b) => strcmp($a['cc_code'] . $a['cc_name'], $b['cc_code'] . $b['cc_name']));

    return [
        'success'            => true,
        'columns'            => $columns,
        'allocations_by_tb'  => $byTbId,
    ];
}

/**
 * Lists saved costing allocations for the dedicated Costing Allocation page with
 * multi-dimensional filters, server-side pagination, and deduplicated summary KPIs.
 */
function listCostingAllocations(PDO $custPdo, array $filters = []): array {
    ensureCostingAllocationTablesExist($custPdo);

    $where = ['ca.deleted_at IS NULL', 'ca.is_active = TRUE'];
    $params = [];

    if (!empty($filters['company_code']) && strtoupper((string)$filters['company_code']) !== 'ALL') {
        $where[] = 'LOWER(ca.company_code) = LOWER(?)';
        $params[] = trim((string)$filters['company_code']);
    }
    if (!empty($filters['division_code']) && strtoupper((string)$filters['division_code']) !== 'ALL') {
        $where[] = 'LOWER(COALESCE(ca.division_code, \'\')) = LOWER(?)';
        $params[] = trim((string)$filters['division_code']);
    }
    $plant = trim((string)($filters['plant'] ?? ($filters['location_code'] ?? '')));
    if ($plant !== '' && strtoupper($plant) !== 'ALL') {
        $where[] = 'UPPER(COALESCE(ca.location_code, \'\')) = UPPER(?)';
        $params[] = $plant;
    }
    if (!empty($filters['period_id']) && strtoupper((string)$filters['period_id']) !== 'ALL') {
        $where[] = 'ca.period_id = ?';
        $params[] = (int)$filters['period_id'];
    }
    if (!empty($filters['account_code'])) {
        $where[] = 'ca.account_code ILIKE ?';
        $params[] = '%' . trim((string)$filters['account_code']) . '%';
    }
    if (!empty($filters['account_name'])) {
        $where[] = 'ca.account_name ILIKE ?';
        $params[] = '%' . trim((string)$filters['account_name']) . '%';
    }
    if (!empty($filters['costing_basis_id']) && strtoupper((string)$filters['costing_basis_id']) !== 'ALL') {
        $where[] = 'ca.costing_basis_id = ?';
        $params[] = (int)$filters['costing_basis_id'];
    }
    if (!empty($filters['cost_centre_id']) && strtoupper((string)$filters['cost_centre_id']) !== 'ALL') {
        $where[] = 'ca.cost_centre_id = ?';
        $params[] = (int)$filters['cost_centre_id'];
    }
    if (!empty($filters['allocation_status']) && strtoupper((string)$filters['allocation_status']) !== 'ALL') {
        $where[] = 'ca.allocation_status = ?';
        $params[] = trim((string)$filters['allocation_status']);
    }
    if (!empty($filters['search'])) {
        $term = '%' . trim((string)$filters['search']) . '%';
        $where[] = '(ca.account_code ILIKE ? OR ca.account_name ILIKE ? OR ca.allocation_group_id ILIKE ?)';
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
    }

    $whereSql = implode(' AND ', $where);

    // Summary KPIs (counting each trial_balance_id once so original_closing_amount is never duplicated)
    $sumStmt = $custPdo->prepare("
        SELECT
            COUNT(DISTINCT ca.trial_balance_id) AS total_allocations,
            COALESCE(SUM(ca.allocated_amount), 0) AS total_allocated_amount,
            COUNT(DISTINCT ca.cost_centre_id) AS total_cost_centres_used,
            COUNT(DISTINCT CASE WHEN ca.allocation_status IN ('Saved', 'Approved') THEN ca.trial_balance_id END) AS fully_allocated_records,
            COUNT(DISTINCT CASE WHEN ca.allocation_status = 'Draft' THEN ca.trial_balance_id END) AS pending_allocations
        FROM public.costing_allocation ca
        WHERE {$whereSql}
    ");
    $sumStmt->execute($params);
    $summary = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $sortMap = [
        'account_code'     => 'ca.account_code',
        'account_name'     => 'ca.account_name',
        'allocated_amount' => 'ca.allocated_amount',
        'updated_at'       => 'ca.updated_at',
        'location_code'    => 'ca.location_code',
        'id'               => 'ca.id',
    ];
    $sortBy = $sortMap[strtolower((string)($filters['sort_by'] ?? 'updated_at'))] ?? 'ca.updated_at';
    $sortDir = strtoupper((string)($filters['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

    $page = max(1, (int)($filters['page'] ?? 1));
    $perPage = max(1, min(200, (int)($filters['per_page'] ?? 25)));
    $offset = ($page - 1) * $perPage;

    $cntStmt = $custPdo->prepare("SELECT COUNT(*) FROM public.costing_allocation ca WHERE {$whereSql}");
    $cntStmt->execute($params);
    $totalRows = (int)$cntStmt->fetchColumn();

    $stmt = $custPdo->prepare("
        SELECT ca.*
        FROM public.costing_allocation ca
        WHERE {$whereSql}
        ORDER BY {$sortBy} {$sortDir}, ca.trial_balance_id ASC, ca.id ASC
        LIMIT {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Enrich with Global DB names
    $globalPdo = getDbConnection();
    $globalMaps = fetchGlobalMasterLookupMaps($globalPdo);
    $clsMaps = fetchGlobalClassificationLookupMaps($globalPdo, '');
    $userMap = [];
    try {
        foreach ($globalPdo->query("SELECT user_id, username, full_name FROM public.users")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $userMap[(int)$u['user_id']] = trim((string)($u['full_name'] ?: $u['username']));
        }
    } catch (Throwable $e) {}

    $periodMap = [];
    try {
        foreach ($globalPdo->query("SELECT period_id, period_name, period_code FROM public.periods")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $periodMap[(int)$p['period_id']] = $p['period_name'] ?: $p['period_code'];
        }
    } catch (Throwable $e) {}

    foreach ($rows as &$r) {
        $pl = !empty($r['pl_group_id']) ? ($globalMaps['pl'][(int)$r['pl_group_id']] ?? null) : null;
        $noe = !empty($r['expense_id']) ? ($globalMaps['noe'][(int)$r['expense_id']] ?? null) : null;
        $cc = !empty($r['cost_centre_id']) ? ($globalMaps['cc'][(int)$r['cost_centre_id']] ?? null) : null;
        $cb = !empty($r['costing_basis_id']) ? ($clsMaps['costing_basis'][(int)$r['costing_basis_id']] ?? null) : null;

        $r['pl_group_name'] = $pl['pl_group_name'] ?? '—';
        $r['nature_of_expense'] = $noe['nature_of_expense'] ?? '—';
        $r['cost_centre_code'] = $cc['cc_code'] ?? '';
        $r['cost_centre_name'] = $cc['cc_name'] ?? ('CC #' . $r['cost_centre_id']);
        $r['costing_basis_name'] = $cb['name'] ?? '—';
        $r['period_name'] = $periodMap[(int)$r['period_id']] ?? ($r['period_code'] ?: ('Period #' . $r['period_id']));
        $r['updated_by_name'] = !empty($r['updated_by']) ? ($userMap[(int)$r['updated_by']] ?? ('User #' . $r['updated_by'])) : 'System';
        $r['allocation_percentage'] = (float)$r['allocation_percentage'];
        $r['allocated_amount'] = (float)$r['allocated_amount'];
        $r['original_closing_amount'] = (float)$r['original_closing_amount'];
    }
    unset($r);

    return [
        'success'    => true,
        'summary'    => [
            'total_allocations'       => (int)($summary['total_allocations'] ?? 0),
            'total_allocated_amount'  => round((float)($summary['total_allocated_amount'] ?? 0), 2),
            'total_cost_centres_used' => (int)($summary['total_cost_centres_used'] ?? 0),
            'fully_allocated_records' => (int)($summary['fully_allocated_records'] ?? 0),
            'pending_allocations'     => (int)($summary['pending_allocations'] ?? 0),
        ],
        'records'    => $rows,
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $totalRows,
            'total_pages' => (int)ceil($totalRows / $perPage) ?: 1,
        ],
    ];
}

/**
 * Soft-deletes a Costing Allocation group by trial_balance_id or allocation_group_id.
 */
function softDeleteCostingAllocation(PDO $custPdo, array $data, array $userContext): array {
    ensureCostingAllocationTablesExist($custPdo);
    $tbId = (int)($data['trial_balance_id'] ?? 0);
    $groupId = trim((string)($data['allocation_group_id'] ?? ''));
    $companyCode = trim((string)($userContext['company_code'] ?? ''));
    $userId = (int)($userContext['user_id'] ?? 0);

    if ($tbId <= 0 && $groupId === '') {
        throw new InvalidArgumentException('trial_balance_id or allocation_group_id is required.');
    }

    $where = $groupId !== '' ? 'allocation_group_id = ?' : 'trial_balance_id = ? AND is_active = TRUE';
    $param = $groupId !== '' ? $groupId : $tbId;

    $stmt = $custPdo->prepare("
        UPDATE public.costing_allocation
        SET deleted_at = CURRENT_TIMESTAMP,
            deleted_by = ?,
            is_active = FALSE,
            allocation_status = 'Inactive',
            updated_at = CURRENT_TIMESTAMP,
            updated_by = ?
        WHERE {$where} AND LOWER(company_code) = LOWER(?) AND deleted_at IS NULL
    ");
    $stmt->execute([$userId > 0 ? $userId : null, $userId > 0 ? $userId : null, $param, $companyCode]);
    $affected = $stmt->rowCount();

    return [
        'success'       => true,
        'deleted_count' => $affected,
        'message'       => $affected > 0 ? 'Costing allocation soft-deleted.' : 'No active allocation found to delete.',
    ];
}

/**
 * Fetches immutable costing allocation history for a Trial Balance ID or group.
 */
function getCostingAllocationHistory(PDO $custPdo, int $tbId, string $companyCode): array {
    ensureCostingAllocationTablesExist($custPdo);
    $stmt = $custPdo->prepare("
        SELECT * FROM public.costing_allocation_history
        WHERE trial_balance_id = ? AND LOWER(company_code) = LOWER(?)
        ORDER BY version DESC, history_id DESC
    ");
    $stmt->execute([$tbId, $companyCode]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
