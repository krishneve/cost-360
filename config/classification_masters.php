<?php
/**
 * COST360 - Phase 1 Classification Masters Service
 *
 * Provides production-ready centralized Global Database (cost360-neon-local) services for:
 *   1. MIS Master (public.mis_master)
 *   2. Schedule III Group Master (public.schedule_iii_group_master)
 *   3. Costing Basis Master (public.costing_basis_master)
 *
 * Features:
 *   - Centralized Global Master storage consistent with P&L, Cost Center & Nature of Expense
 *   - Unlimited self-referencing parent-child hierarchy with cycle prevention
 *   - Automatic level calculation & transactional descendant level updates
 *   - Soft deletion (deleted_at / deleted_by) with active-child & cross-customer TB dependency guards
 *   - Effective dating, version incrementing, and UTC timestamps
 *   - Server-side search, filtering, sorting, and pagination
 *   - Centralized audit logging via logMasterAudit()
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/masters.php';

/**
 * Returns metadata & enum definitions for the three classification masters.
 */
function getClassificationMasterConfig(string $masterKey): array {
    $configs = [
        'mis' => [
            'table'       => 'mis_master',
            'entity_type' => 'MIS_MASTER',
            'menu_code'   => 'MIS_MASTER',
            'label'       => 'MIS Master',
            'specific_fields' => [
                'mis_type', 'group_category', 'is_header', 'is_posting_allowed', 'normal_balance'
            ],
            'filter_fields' => ['mis_type', 'group_category', 'is_header', 'is_posting_allowed', 'normal_balance'],
            'enums' => [
                'normal_balance' => ['Debit', 'Credit', 'Neutral'],
                'suggested_mis_types' => [
                    'Revenue', 'Cost of Goods Sold', 'Operating Expense',
                    'Non-Operating', 'Asset', 'Liability', 'Equity', 'Statistical', 'Other'
                ],
                'suggested_group_categories' => [
                    'Income', 'Expense', 'Balance Sheet', 'Operational', 'KPI', 'Other'
                ],
            ],
        ],
        'schedule_iii' => [
            'table'       => 'schedule_iii_group_master',
            'entity_type' => 'SCHEDULE_III_GROUP_MASTER',
            'menu_code'   => 'SCHEDULE_III_GROUP_MASTER',
            'label'       => 'Schedule III Group Master',
            'specific_fields' => [
                'schedule_type', 'schedule_division', 'group_category',
                'is_header', 'is_posting_allowed', 'normal_balance'
            ],
            'filter_fields' => [
                'schedule_type', 'schedule_division', 'group_category',
                'is_header', 'is_posting_allowed', 'normal_balance'
            ],
            'enums' => [
                'schedule_type'     => ['Balance Sheet', 'Profit and Loss'],
                'schedule_division' => ['Division I', 'Division II', 'Division III'],
                'normal_balance'    => ['Debit', 'Credit', 'Neutral'],
                'category_compatibility' => [
                    'Balance Sheet' => [
                        'Assets', 'Non-current Assets', 'Current Assets',
                        'Equity', 'Liabilities', 'Non-current Liabilities', 'Current Liabilities',
                        'Equity and Liabilities', 'Other Balance Sheet'
                    ],
                    'Profit and Loss' => [
                        'Income', 'Revenue', 'Other Income',
                        'Expenses', 'Cost of Materials', 'Employee Benefits',
                        'Finance Costs', 'Depreciation', 'Other Expenses',
                        'Tax', 'Profit / Loss', 'Other Comprehensive Income', 'Other P&L'
                    ],
                ],
            ],
        ],
        'costing_basis' => [
            'table'       => 'costing_basis_master',
            'entity_type' => 'COSTING_BASIS_MASTER',
            'menu_code'   => 'COSTING_BASIS_MASTER',
            'label'       => 'Costing Basis Master',
            'specific_fields' => [
                'cost_nature', 'cost_element', 'cost_behavior', 'functional_area',
                'allocation_required', 'allocation_method',
                'include_in_product_cost', 'include_in_cost_sheet'
            ],
            'filter_fields' => [
                'cost_nature', 'cost_element', 'cost_behavior', 'functional_area',
                'allocation_required', 'allocation_method',
                'include_in_product_cost', 'include_in_cost_sheet'
            ],
            'enums' => [
                'cost_nature'     => ['Direct', 'Indirect'],
                'cost_element'    => ['Material', 'Labour', 'Process / Machine', 'Overhead', 'Other'],
                'cost_behavior'   => ['Fixed', 'Variable', 'Semi-variable', 'Not applicable'],
                'functional_area' => ['Production', 'Administration', 'Selling & Distribution', 'Finance', 'Other'],
                'allocation_method' => [
                    'Labour Hours', 'Machine Hours', 'Production Quantity',
                    'Material Consumption', 'Revenue', 'Headcount', 'Area',
                    'Activity Driver', 'Custom Percentage', 'Not applicable'
                ],
            ],
        ],
    ];

    if (!isset($configs[$masterKey])) {
        throw new InvalidArgumentException("Unsupported classification master '{$masterKey}'.");
    }
    return $configs[$masterKey];
}

/**
 * Ensures the three centralized classification master tables exist in the Primary Global Database
 * (cost360-neon-local). Never creates them in any customer database.
 */
function ensureClassificationMastersTablesExist(?PDO $pdoUnusedOrGlobal = null): void {
    $globalPdo = getDbConnection();
    static $initialized = [];
    $pdoHash = spl_object_hash($globalPdo);
    if (isset($initialized[$pdoHash])) {
        return;
    }

    $cnt = (int)$globalPdo->query("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = 'public'
          AND table_name IN ('mis_master', 'schedule_iii_group_master', 'costing_basis_master')
    ")->fetchColumn();
    if ($cnt < 3) {
        $globalPdo->exec("SELECT pg_advisory_lock(8810123)");
        try {
            $migrationPath = __DIR__ . '/../database/migrations/010_mis_schedule3_costing_basis_masters.sql';
            if (file_exists($migrationPath)) {
                $sql = file_get_contents($migrationPath);
                if ($sql !== false && trim($sql) !== '') {
                    $globalPdo->exec($sql);
                }
            }
        } finally {
            $globalPdo->exec("SELECT pg_advisory_unlock(8810123)");
        }
    }
    $initialized[$pdoHash] = true;
}

/**
 * Normalizes a boolean input strictly.
 */
function cmNormalizeBool($val, bool $default = false): bool {
    if ($val === null || $val === '') {
        return $default;
    }
    if (is_bool($val)) {
        return $val;
    }
    if (is_int($val) || is_float($val)) {
        return ((int)$val) !== 0;
    }
    $str = strtolower(trim((string)$val));
    if (in_array($str, ['1', 'true', 'yes', 'y', 'on'], true)) {
        return true;
    }
    if (in_array($str, ['0', 'false', 'no', 'n', 'off'], true)) {
        return false;
    }
    return $default;
}

/**
 * Validates YYYY-MM-DD date string.
 */
function cmParseDate(?string $dateStr): ?string {
    if ($dateStr === null) {
        return null;
    }
    $trimmed = trim($dateStr);
    if ($trimmed === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $trimmed);
    if (!$dt || $dt->format('Y-m-d') !== $trimmed) {
        return '__INVALID__';
    }
    return $trimmed;
}

/**
 * Validates common + master-specific fields and resolves parent/level.
 * Returns ['ok' => bool, 'errors' => array, 'clean' => array, 'level' => int].
 */
function validateClassificationMasterPayload(
    PDO $globalPdo,
    string $masterKey,
    array $data,
    string $companyCode,
    ?array $existing = null
): array {
    $globalPdo = getDbConnection();
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];
    $errors = [];
    $isUpdate = ($existing !== null);
    $recordId = $isUpdate ? (int)$existing['id'] : null;

    $companyCode = trim($companyCode);
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
    }
    if ($isUpdate && !empty($existing['company_code'])) {
        $companyCode = (string)$existing['company_code'];
    }

    if ($isUpdate && !cmNormalizeBool($existing['is_editable'] ?? true, true)) {
        return [
            'ok'     => false,
            'errors' => ["This {$cfg['label']} record is marked non-editable and cannot be modified."],
            'clean'  => [],
            'level'  => (int)($existing['level'] ?? 1),
        ];
    }

    $code = trim((string)($data['code'] ?? ($existing['code'] ?? '')));
    $name = trim((string)($data['name'] ?? ($existing['name'] ?? '')));
    $description = array_key_exists('description', $data)
        ? ($data['description'] !== null ? trim((string)$data['description']) : null)
        : ($existing['description'] ?? null);
    $remarks = array_key_exists('remarks', $data)
        ? ($data['remarks'] !== null ? trim((string)$data['remarks']) : null)
        : ($existing['remarks'] ?? null);

    if ($code === '') {
        $errors[] = 'Code is required.';
    } elseif (strlen($code) > 100) {
        $errors[] = 'Code must not exceed 100 characters.';
    }

    if ($name === '') {
        $errors[] = 'Name is required.';
    } elseif (strlen($name) > 255) {
        $errors[] = 'Name must not exceed 255 characters.';
    }

    // Global Duplicate Code check across Global DB (case-insensitive, non-deleted)
    if ($code !== '') {
        $dupSql = "SELECT id FROM public.{$table} WHERE UPPER(code) = UPPER(?) AND deleted_at IS NULL";
        $dupParams = [$code];
        if ($isUpdate) {
            $dupSql .= " AND id <> ?";
            $dupParams[] = $recordId;
        }
        $dupStmt = $globalPdo->prepare($dupSql);
        $dupStmt->execute($dupParams);
        if ($dupStmt->fetchColumn()) {
            $errors[] = "Duplicate code '{$code}' already exists in global {$cfg['label']}.";
        }
    }

    // Display order
    $displayOrder = array_key_exists('display_order', $data)
        ? (int)$data['display_order']
        : (int)($existing['display_order'] ?? 0);

    // Flags
    $isActive = array_key_exists('is_active', $data)
        ? cmNormalizeBool($data['is_active'], true)
        : cmNormalizeBool($existing['is_active'] ?? true, true);

    $isSystemDefined = $isUpdate
        ? cmNormalizeBool($existing['is_system_defined'] ?? false, false)
        : cmNormalizeBool($data['is_system_defined'] ?? false, false);

    $isEditable = $isUpdate
        ? (array_key_exists('is_editable', $data) ? cmNormalizeBool($data['is_editable'], true) : cmNormalizeBool($existing['is_editable'] ?? true, true))
        : cmNormalizeBool($data['is_editable'] ?? true, true);

    // Effective dates
    $effFromRaw = array_key_exists('effective_from', $data)
        ? $data['effective_from']
        : ($existing['effective_from'] ?? gmdate('Y-m-d'));
    $effFrom = cmParseDate($effFromRaw === null ? '' : (string)$effFromRaw);
    if ($effFrom === null || $effFrom === '__INVALID__') {
        $errors[] = 'effective_from must be a valid YYYY-MM-DD date.';
        $effFrom = gmdate('Y-m-d');
    }

    $effToRaw = array_key_exists('effective_to', $data)
        ? $data['effective_to']
        : ($existing['effective_to'] ?? null);
    $effTo = cmParseDate($effToRaw === null ? null : (string)$effToRaw);
    if ($effTo === '__INVALID__') {
        $errors[] = 'effective_to must be a valid YYYY-MM-DD date or null.';
        $effTo = null;
    } elseif ($effTo !== null && $effFrom !== '__INVALID__' && $effTo < $effFrom) {
        $errors[] = 'effective_to cannot be earlier than effective_from.';
    }

    // Deactivation guard when active children exist
    $cascadeDeactivate = cmNormalizeBool($data['cascade_deactivate'] ?? false, false);
    if ($isUpdate && cmNormalizeBool($existing['is_active'] ?? true, true) && !$isActive && !$cascadeDeactivate) {
        $actChildStmt = $globalPdo->prepare("
            SELECT COUNT(*) FROM public.{$table}
            WHERE parent_id = ? AND is_active = TRUE AND deleted_at IS NULL
        ");
        $actChildStmt->execute([$recordId]);
        if ((int)$actChildStmt->fetchColumn() > 0) {
            $errors[] = 'Cannot deactivate a group that has active child groups. Deactivate children first or pass cascade_deactivate=true.';
        }
    }

    // Parent validation & circular hierarchy detection
    $parentId = null;
    if (array_key_exists('parent_id', $data)) {
        if ($data['parent_id'] !== null && $data['parent_id'] !== '' && $data['parent_id'] !== 0 && $data['parent_id'] !== '0') {
            if (!is_numeric($data['parent_id']) || (int)$data['parent_id'] <= 0) {
                $errors[] = 'parent_id must be a positive integer or null.';
            } else {
                $parentId = (int)$data['parent_id'];
            }
        }
    } elseif ($isUpdate && $existing['parent_id'] !== null) {
        $parentId = (int)$existing['parent_id'];
    }

    $level = 1;
    if ($parentId !== null) {
        if ($isUpdate && $parentId === $recordId) {
            $errors[] = 'A group cannot be its own parent (self-referencing circular hierarchy).';
        } else {
            $pStmt = $globalPdo->prepare("
                SELECT id, company_code, level, is_active, deleted_at
                FROM public.{$table}
                WHERE id = ?
            ");
            $pStmt->execute([$parentId]);
            $parentRow = $pStmt->fetch(PDO::FETCH_ASSOC);

            if (!$parentRow || $parentRow['deleted_at'] !== null) {
                $errors[] = "Parent group ID {$parentId} does not exist or has been deleted in {$cfg['label']}.";
            } else {
                $parentChanged = !$isUpdate || ((int)($existing['parent_id'] ?? 0) !== $parentId);
                if ($parentChanged && !cmNormalizeBool($parentRow['is_active'], false)) {
                    $errors[] = "Cannot assign to inactive parent group ID {$parentId}.";
                }
                $level = (int)$parentRow['level'] + 1;

                // Walk ancestors to prevent circular hierarchy
                if ($isUpdate) {
                    $visited = [$recordId => true];
                    $curr = $parentId;
                    while ($curr !== null) {
                        if (isset($visited[$curr])) {
                            $errors[] = 'Circular parent-child hierarchy detected.';
                            break;
                        }
                        $visited[$curr] = true;
                        $ancStmt = $globalPdo->prepare("SELECT parent_id FROM public.{$table} WHERE id = ? AND deleted_at IS NULL");
                        $ancStmt->execute([$curr]);
                        $nextParent = $ancStmt->fetchColumn();
                        $curr = ($nextParent !== false && $nextParent !== null) ? (int)$nextParent : null;
                    }
                }
            }
        }
    }

    $clean = [
        'company_code'      => $companyCode,
        'code'              => $code,
        'name'              => $name,
        'description'       => $description,
        'parent_id'         => $parentId,
        'level'             => $level,
        'display_order'     => $displayOrder,
        'is_active'         => $isActive,
        'is_system_defined' => $isSystemDefined,
        'is_editable'       => $isEditable,
        'effective_from'    => $effFrom,
        'effective_to'      => $effTo,
        'remarks'           => $remarks,
    ];

    // Master-specific validations
    if ($masterKey === 'mis') {
        $misType = trim((string)($data['mis_type'] ?? ($existing['mis_type'] ?? '')));
        $groupCat = trim((string)($data['group_category'] ?? ($existing['group_category'] ?? '')));
        $isHeader = array_key_exists('is_header', $data)
            ? cmNormalizeBool($data['is_header'], false)
            : cmNormalizeBool($existing['is_header'] ?? false, false);
        $isPostingAllowed = array_key_exists('is_posting_allowed', $data)
            ? cmNormalizeBool($data['is_posting_allowed'], !$isHeader)
            : ($isHeader ? false : cmNormalizeBool($existing['is_posting_allowed'] ?? true, true));
        $normalBalance = trim((string)($data['normal_balance'] ?? ($existing['normal_balance'] ?? 'Debit')));

        if ($misType === '') {
            $errors[] = 'mis_type is required.';
        } elseif (strlen($misType) > 100) {
            $errors[] = 'mis_type must not exceed 100 characters.';
        }
        if ($groupCat === '') {
            $errors[] = 'group_category is required.';
        } elseif (strlen($groupCat) > 100) {
            $errors[] = 'group_category must not exceed 100 characters.';
        }
        if (!in_array($normalBalance, $cfg['enums']['normal_balance'], true)) {
            $errors[] = "Invalid normal_balance '{$normalBalance}'. Allowed: " . implode(', ', $cfg['enums']['normal_balance']) . '.';
        }
        if ($isHeader && $isPostingAllowed) {
            $errors[] = 'A header group (is_header=true) cannot allow direct account postings (is_posting_allowed must be false).';
        }

        $clean['mis_type'] = $misType;
        $clean['group_category'] = $groupCat;
        $clean['is_header'] = $isHeader;
        $clean['is_posting_allowed'] = $isPostingAllowed;
        $clean['normal_balance'] = $normalBalance;
    } elseif ($masterKey === 'schedule_iii') {
        $schedType = trim((string)($data['schedule_type'] ?? ($existing['schedule_type'] ?? '')));
        $schedDiv = trim((string)($data['schedule_division'] ?? ($existing['schedule_division'] ?? '')));
        $groupCat = trim((string)($data['group_category'] ?? ($existing['group_category'] ?? '')));
        $isHeader = array_key_exists('is_header', $data)
            ? cmNormalizeBool($data['is_header'], false)
            : cmNormalizeBool($existing['is_header'] ?? false, false);
        $isPostingAllowed = array_key_exists('is_posting_allowed', $data)
            ? cmNormalizeBool($data['is_posting_allowed'], !$isHeader)
            : ($isHeader ? false : cmNormalizeBool($existing['is_posting_allowed'] ?? true, true));
        $normalBalance = trim((string)($data['normal_balance'] ?? ($existing['normal_balance'] ?? 'Debit')));

        if (!in_array($schedType, $cfg['enums']['schedule_type'], true)) {
            $errors[] = "Invalid schedule_type '{$schedType}'. Allowed: " . implode(', ', $cfg['enums']['schedule_type']) . '.';
        }
        if (!in_array($schedDiv, $cfg['enums']['schedule_division'], true)) {
            $errors[] = "Invalid schedule_division '{$schedDiv}'. Allowed: " . implode(', ', $cfg['enums']['schedule_division']) . '.';
        }
        if ($groupCat === '') {
            $errors[] = 'group_category is required.';
        } elseif (isset($cfg['enums']['category_compatibility'][$schedType])) {
            $allowedCats = $cfg['enums']['category_compatibility'][$schedType];
            if (!in_array($groupCat, $allowedCats, true)) {
                $errors[] = "group_category '{$groupCat}' is not compatible with schedule_type '{$schedType}'. Allowed: " . implode(', ', $allowedCats) . '.';
            }
        }
        if (!in_array($normalBalance, $cfg['enums']['normal_balance'], true)) {
            $errors[] = "Invalid normal_balance '{$normalBalance}'. Allowed: " . implode(', ', $cfg['enums']['normal_balance']) . '.';
        }
        if ($isHeader && $isPostingAllowed) {
            $errors[] = 'A header group (is_header=true) cannot allow direct account postings (is_posting_allowed must be false).';
        }

        $clean['schedule_type'] = $schedType;
        $clean['schedule_division'] = $schedDiv;
        $clean['group_category'] = $groupCat;
        $clean['is_header'] = $isHeader;
        $clean['is_posting_allowed'] = $isPostingAllowed;
        $clean['normal_balance'] = $normalBalance;
    } elseif ($masterKey === 'costing_basis') {
        $costNature = trim((string)($data['cost_nature'] ?? ($existing['cost_nature'] ?? '')));
        $costElement = trim((string)($data['cost_element'] ?? ($existing['cost_element'] ?? '')));
        $costBehavior = trim((string)($data['cost_behavior'] ?? ($existing['cost_behavior'] ?? '')));
        $functionalArea = trim((string)($data['functional_area'] ?? ($existing['functional_area'] ?? '')));
        $allocReq = array_key_exists('allocation_required', $data)
            ? cmNormalizeBool($data['allocation_required'], false)
            : cmNormalizeBool($existing['allocation_required'] ?? false, false);
        $allocMethodRaw = array_key_exists('allocation_method', $data)
            ? trim((string)($data['allocation_method'] ?? ''))
            : trim((string)($existing['allocation_method'] ?? 'Not applicable'));

        $incProdCost = array_key_exists('include_in_product_cost', $data)
            ? cmNormalizeBool($data['include_in_product_cost'], true)
            : cmNormalizeBool($existing['include_in_product_cost'] ?? true, true);
        $incCostSheet = array_key_exists('include_in_cost_sheet', $data)
            ? cmNormalizeBool($data['include_in_cost_sheet'], true)
            : cmNormalizeBool($existing['include_in_cost_sheet'] ?? true, true);

        if (!in_array($costNature, $cfg['enums']['cost_nature'], true)) {
            $errors[] = "Invalid cost_nature '{$costNature}'. Allowed: " . implode(', ', $cfg['enums']['cost_nature']) . '.';
        }
        if (!in_array($costElement, $cfg['enums']['cost_element'], true)) {
            $errors[] = "Invalid cost_element '{$costElement}'. Allowed: " . implode(', ', $cfg['enums']['cost_element']) . '.';
        }
        if (!in_array($costBehavior, $cfg['enums']['cost_behavior'], true)) {
            $errors[] = "Invalid cost_behavior '{$costBehavior}'. Allowed: " . implode(', ', $cfg['enums']['cost_behavior']) . '.';
        }
        if (!in_array($functionalArea, $cfg['enums']['functional_area'], true)) {
            $errors[] = "Invalid functional_area '{$functionalArea}'. Allowed: " . implode(', ', $cfg['enums']['functional_area']) . '.';
        }

        if ($costNature === 'Direct' && $costElement === 'Overhead') {
            $errors[] = "Incompatible classification: cost_nature 'Direct' cannot be paired with cost_element 'Overhead'.";
        }

        if ($allocReq) {
            if ($allocMethodRaw === '' || $allocMethodRaw === 'Not applicable') {
                $errors[] = 'allocation_method is required and cannot be "Not applicable" when allocation_required is true.';
            } elseif (!in_array($allocMethodRaw, $cfg['enums']['allocation_method'], true)) {
                $errors[] = "Invalid allocation_method '{$allocMethodRaw}'.";
            }
            $allocMethod = $allocMethodRaw;
        } else {
            if ($allocMethodRaw !== '' && $allocMethodRaw !== 'Not applicable') {
                $errors[] = 'allocation_method must be "Not applicable" or empty when allocation_required is false.';
            }
            $allocMethod = 'Not applicable';
        }

        $clean['cost_nature'] = $costNature;
        $clean['cost_element'] = $costElement;
        $clean['cost_behavior'] = $costBehavior;
        $clean['functional_area'] = $functionalArea;
        $clean['allocation_required'] = $allocReq;
        $clean['allocation_method'] = $allocMethod;
        $clean['include_in_product_cost'] = $incProdCost;
        $clean['include_in_cost_sheet'] = $incCostSheet;
    }

    return [
        'ok'                 => empty($errors),
        'errors'             => $errors,
        'clean'              => $clean,
        'level'              => $level,
        'cascade_deactivate' => $cascadeDeactivate,
    ];
}

/**
 * Formats a DB row cleanly (casts booleans and integers consistently).
 */
function formatClassificationRow(array $row): array {
    $intCols = ['id', 'parent_id', 'level', 'display_order', 'version', 'created_by', 'updated_by', 'deleted_by', 'child_count'];
    $boolCols = [
        'is_active', 'is_system_defined', 'is_editable',
        'is_header', 'is_posting_allowed',
        'allocation_required', 'include_in_product_cost', 'include_in_cost_sheet'
    ];
    foreach ($intCols as $ic) {
        if (array_key_exists($ic, $row) && $row[$ic] !== null) {
            $row[$ic] = (int)$row[$ic];
        }
    }
    foreach ($boolCols as $bc) {
        if (array_key_exists($bc, $row) && $row[$bc] !== null) {
            $row[$bc] = cmNormalizeBool($row[$bc], false);
        }
    }
    return $row;
}

/**
 * Retrieves a single non-deleted record by ID from Global DB.
 */
function getClassificationRecord(PDO $globalPdo, string $masterKey, int $id, string $companyCode = ''): ?array {
    $globalPdo = getDbConnection();
    ensureClassificationMastersTablesExist($globalPdo);
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];

    $stmt = $globalPdo->prepare("
        SELECT m.*,
               (SELECT COUNT(*) FROM public.{$table} c WHERE c.parent_id = m.id AND c.deleted_at IS NULL) AS child_count
        FROM public.{$table} m
        WHERE m.id = ? AND m.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? formatClassificationRow($row) : null;
}

/**
 * Lists shared global classification records with search, filtering, sorting, and server-side pagination.
 */
function listClassificationRecords(PDO $globalPdo, string $masterKey, array $filters = []): array {
    $globalPdo = getDbConnection();
    ensureClassificationMastersTablesExist($globalPdo);
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];

    $where = ['m.deleted_at IS NULL'];
    $params = [];

    if (!empty($filters['company_filter']) && strtoupper((string)$filters['company_filter']) !== 'ALL') {
        $where[] = "(UPPER(m.company_code) IN ('GLOBAL', 'ALL', '') OR UPPER(m.company_code) = UPPER(?))";
        $params[] = trim((string)$filters['company_filter']);
    }

    if (!empty($filters['search'])) {
        $term = '%' . trim((string)$filters['search']) . '%';
        $where[] = '(m.code ILIKE ? OR m.name ILIKE ? OR COALESCE(m.description, \'\') ILIKE ?)';
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
    }

    if (array_key_exists('is_active', $filters) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
        $where[] = 'm.is_active = ?';
        $params[] = cmNormalizeBool($filters['is_active'], true) ? 'true' : 'false';
    }

    if (array_key_exists('parent_id', $filters) && $filters['parent_id'] !== '') {
        if ($filters['parent_id'] === null || strtolower((string)$filters['parent_id']) === 'null' || strtolower((string)$filters['parent_id']) === 'root') {
            $where[] = 'm.parent_id IS NULL';
        } else {
            $where[] = 'm.parent_id = ?';
            $params[] = (int)$filters['parent_id'];
        }
    }

    if (!empty($filters['level'])) {
        $where[] = 'm.level = ?';
        $params[] = (int)$filters['level'];
    }

    if (!empty($filters['effective_on'])) {
        $effOn = cmParseDate((string)$filters['effective_on']);
        if ($effOn !== null && $effOn !== '__INVALID__') {
            $where[] = 'm.effective_from <= ? AND (m.effective_to IS NULL OR m.effective_to >= ?)';
            $params[] = $effOn;
            $params[] = $effOn;
        }
    }

    // Master-specific filters
    foreach ($cfg['filter_fields'] as $ff) {
        if (array_key_exists($ff, $filters) && $filters[$ff] !== '' && $filters[$ff] !== null) {
            if (in_array($ff, ['is_header', 'is_posting_allowed', 'allocation_required', 'include_in_product_cost', 'include_in_cost_sheet'], true)) {
                $where[] = "m.{$ff} = ?";
                $params[] = cmNormalizeBool($filters[$ff], false) ? 'true' : 'false';
            } else {
                $where[] = "m.{$ff} = ?";
                $params[] = trim((string)$filters[$ff]);
            }
        }
    }

    $whereSql = implode(' AND ', $where);

    // Sorting whitelist
    $sortMap = [
        'code'          => 'm.code',
        'name'          => 'm.name',
        'display_order' => 'm.display_order',
        'created_at'    => 'm.created_at',
        'updated_at'    => 'm.updated_at',
        'level'         => 'm.level',
        'id'            => 'm.id',
    ];
    $sortBy = $sortMap[strtolower((string)($filters['sort_by'] ?? 'display_order'))] ?? 'm.display_order';
    $sortDir = strtoupper((string)($filters['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

    $page = max(1, (int)($filters['page'] ?? 1));
    $perPage = max(1, min(200, (int)($filters['per_page'] ?? 25)));
    $offset = ($page - 1) * $perPage;

    $cntStmt = $globalPdo->prepare("SELECT COUNT(*) FROM public.{$table} m WHERE {$whereSql}");
    $cntStmt->execute($params);
    $total = (int)$cntStmt->fetchColumn();

    $sql = "
        SELECT m.*,
               (SELECT COUNT(*) FROM public.{$table} c WHERE c.parent_id = m.id AND c.deleted_at IS NULL) AS child_count
        FROM public.{$table} m
        WHERE {$whereSql}
        ORDER BY {$sortBy} {$sortDir}, m.id ASC
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $stmt = $globalPdo->prepare($sql);
    $stmt->execute($params);
    $items = array_map('formatClassificationRow', $stmt->fetchAll(PDO::FETCH_ASSOC));

    return [
        'items' => $items,
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => (int)ceil($total / $perPage),
        ],
    ];
}

/**
 * Builds nested parent-child tree for the master.
 */
function getClassificationHierarchy(PDO $globalPdo, string $masterKey, array $filters = []): array {
    $globalPdo = getDbConnection();
    $filters['page'] = 1;
    $filters['per_page'] = 5000;
    $filters['sort_by'] = $filters['sort_by'] ?? 'display_order';
    $filters['sort_dir'] = $filters['sort_dir'] ?? 'ASC';

    // Temporarily fetch all matching rows (without parent_id filter so tree can assemble)
    unset($filters['parent_id']);
    $res = listClassificationRecords($globalPdo, $masterKey, $filters);
    $rows = $res['items'];

    $byId = [];
    foreach ($rows as $r) {
        $r['children'] = [];
        $byId[$r['id']] = $r;
    }

    $tree = [];
    foreach ($byId as $id => &$node) {
        $pid = $node['parent_id'];
        if ($pid !== null && isset($byId[$pid])) {
            $byId[$pid]['children'][] = &$node;
        } else {
            $tree[] = &$node;
        }
    }
    unset($node);

    return $tree;
}

/**
 * Retrieves all non-deleted descendants of a global group using a recursive CTE.
 */
function getClassificationDescendants(PDO $globalPdo, string $masterKey, int $parentId, string $companyCode = ''): array {
    $globalPdo = getDbConnection();
    ensureClassificationMastersTablesExist($globalPdo);
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];

    $stmt = $globalPdo->prepare("
        WITH RECURSIVE tree AS (
            SELECT m.* FROM public.{$table} m
            WHERE m.parent_id = ? AND m.deleted_at IS NULL
            UNION ALL
            SELECT c.* FROM public.{$table} c
            INNER JOIN tree t ON c.parent_id = t.id
            WHERE c.deleted_at IS NULL
        )
        SELECT * FROM tree ORDER BY level ASC, display_order ASC, id ASC
    ");
    $stmt->execute([$parentId]);
    return array_map('formatClassificationRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Creates or updates a global classification master record within a transaction.
 * Derives created_by / updated_by strictly from authenticated $userContext.
 */
function saveClassificationRecord(PDO $globalPdo, string $masterKey, array $data, array $userContext): array {
    $globalPdo = getDbConnection();
    ensureClassificationMastersTablesExist($globalPdo);
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];

    $companyCode = trim((string)($userContext['company_code'] ?? ''));
    if ($companyCode === '') {
        $companyCode = 'GLOBAL';
    }
    $userId = (int)($userContext['user_id'] ?? 0);
    $id = isset($data['id']) && is_numeric($data['id']) && (int)$data['id'] > 0 ? (int)$data['id'] : null;

    $existing = null;
    if ($id !== null) {
        $existing = getClassificationRecord($globalPdo, $masterKey, $id, $companyCode);
        if (!$existing) {
            return ['ok' => false, 'status_code' => 404, 'message' => "{$cfg['label']} record ID {$id} not found."];
        }
    }

    $valRes = validateClassificationMasterPayload($globalPdo, $masterKey, $data, $companyCode, $existing);
    if (!$valRes['ok']) {
        return [
            'ok'          => false,
            'status_code' => 422,
            'message'     => implode(' ', $valRes['errors']),
            'errors'      => $valRes['errors'],
        ];
    }

    $clean = $valRes['clean'];
    $nowUtc = gmdate('Y-m-d H:i:sP');

    $globalPdo->beginTransaction();
    try {
        if ($existing === null) {
            // INSERT
            $clean['version'] = 1;
            $clean['created_at'] = $nowUtc;
            $clean['created_by'] = $userId > 0 ? $userId : null;
            $clean['updated_at'] = $nowUtc;
            $clean['updated_by'] = $userId > 0 ? $userId : null;

            $cols = array_keys($clean);
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $colList = implode(', ', $cols);

            $sql = "INSERT INTO public.{$table} ({$colList}) VALUES ({$placeholders}) RETURNING id";
            $stmt = $globalPdo->prepare($sql);
            $stmt->execute(array_map(fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, array_values($clean)));
            $newId = (int)$stmt->fetchColumn();

            $globalPdo->commit();

            $created = getClassificationRecord($globalPdo, $masterKey, $newId, $companyCode);
            logMasterAudit('CREATE', $cfg['entity_type'], $newId, [
                'company_code' => $clean['company_code'],
                'code'         => $clean['code'],
                'name'         => $clean['name'],
                'scope'        => 'GLOBAL',
            ], null, $created);

            return [
                'ok'          => true,
                'status_code' => 201,
                'message'     => "{$cfg['label']} created successfully.",
                'data'        => $created,
            ];
        } else {
            // UPDATE
            $clean['version'] = (int)$existing['version'] + 1;
            $clean['updated_at'] = $nowUtc;
            $clean['updated_by'] = $userId > 0 ? $userId : null;

            $setParts = [];
            $vals = [];
            foreach ($clean as $col => $val) {
                $setParts[] = "{$col} = ?";
                $vals[] = is_bool($val) ? ($val ? 'true' : 'false') : $val;
            }
            $vals[] = $id;

            $sql = "UPDATE public.{$table} SET " . implode(', ', $setParts) . " WHERE id = ? AND deleted_at IS NULL";
            $stmt = $globalPdo->prepare($sql);
            $stmt->execute($vals);

            // Recalculate descendant levels if parent/level changed
            if ((int)$existing['level'] !== (int)$clean['level']) {
                $recalcStmt = $globalPdo->prepare("
                    WITH RECURSIVE tree AS (
                        SELECT id, ?::int AS new_level
                        FROM public.{$table}
                        WHERE id = ? AND deleted_at IS NULL
                        UNION ALL
                        SELECT c.id, t.new_level + 1
                        FROM public.{$table} c
                        INNER JOIN tree t ON c.parent_id = t.id
                        WHERE c.deleted_at IS NULL
                    )
                    UPDATE public.{$table} m
                    SET level = tree.new_level, updated_at = ?, updated_by = ?
                    FROM tree
                    WHERE m.id = tree.id AND m.id <> ?
                ");
                $recalcStmt->execute([(int)$clean['level'], $id, $nowUtc, $userId > 0 ? $userId : null, $id]);
            }

            // Optional cascade deactivation
            if (!empty($valRes['cascade_deactivate']) && !$clean['is_active']) {
                $deactStmt = $globalPdo->prepare("
                    WITH RECURSIVE tree AS (
                        SELECT id FROM public.{$table} WHERE parent_id = ? AND deleted_at IS NULL
                        UNION ALL
                        SELECT c.id FROM public.{$table} c INNER JOIN tree t ON c.parent_id = t.id WHERE c.deleted_at IS NULL
                    )
                    UPDATE public.{$table}
                    SET is_active = FALSE, updated_at = ?, updated_by = ?
                    WHERE id IN (SELECT id FROM tree)
                ");
                $deactStmt->execute([$id, $nowUtc, $userId > 0 ? $userId : null]);
            }

            $globalPdo->commit();

            $updated = getClassificationRecord($globalPdo, $masterKey, $id, $companyCode);
            logMasterAudit('UPDATE', $cfg['entity_type'], $id, [
                'company_code' => $updated['company_code'] ?? $companyCode,
                'code'         => $clean['code'],
                'version'      => $clean['version'],
                'scope'        => 'GLOBAL',
            ], $existing, $updated);

            $affected = 0; $warning = null;
            if (cmNormalizeBool($existing['is_active'], true) && !$clean['is_active']) {
                $fkCol = [
                    'mis'           => 'mis_master_id',
                    'schedule_iii'  => 'schedule_iii_group_id',
                    'costing_basis' => 'costing_basis_id',
                ][$masterKey] ?? '';
                if ($fkCol !== '' && function_exists('countMasterReferencesAcrossCustomers')) {
                    $affected = countMasterReferencesAcrossCustomers($globalPdo, $fkCol, $id, $userContext);
                    if ($affected > 0) {
                        $warning = "Warning: {$cfg['label']} '{$clean['code']}' was deactivated, but {$affected} active Trial Balance mapping(s) still reference it. Review and replace affected assignments in Trial Balance Mapping.";
                    }
                }
            }

            return [
                'ok'                => true,
                'status_code'       => 200,
                'affected_mappings' => $affected,
                'warning'           => $warning,
                'message'           => $warning ?: "{$cfg['label']} updated successfully.",
                'data'              => $updated,
            ];
        }
    } catch (Throwable $e) {
        if ($globalPdo->inTransaction()) {
            $globalPdo->rollBack();
        }
        return [
            'ok'          => false,
            'status_code' => 500,
            'message'     => "Database error saving {$cfg['label']}: " . $e->getMessage(),
        ];
    }
}

/**
 * Checks whether any child groups (Global DB) or active customer mapping records
 * across registered Customer DBs reference this Global master ID.
 */
function checkClassificationDependencies(PDO $globalPdo, string $masterKey, int $id, array $userContext = []): array {
    $globalPdo = getDbConnection();
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];

    // 1. Active or non-deleted child groups in Global DB
    $childStmt = $globalPdo->prepare("SELECT COUNT(*) FROM public.{$table} WHERE parent_id = ? AND deleted_at IS NULL");
    $childStmt->execute([$id]);
    $childCount = (int)$childStmt->fetchColumn();
    if ($childCount > 0) {
        return ['blocked' => true, 'reason' => "Cannot delete: {$childCount} child group(s) reference this {$cfg['label']}."];
    }

    // 2. Check references across all active Customer Databases (trial_balance_mappings & saved_mappings)
    $fkColCandidates = [
        'mis'           => ['mis_master_id', 'mis_id'],
        'schedule_iii'  => ['schedule_iii_group_id', 'schedule_iii_id'],
        'costing_basis' => ['costing_basis_id'],
    ][$masterKey] ?? [];

    if (!empty($fkColCandidates)) {
        $primaryFk = $fkColCandidates[0];
        if (function_exists('countMasterReferencesAcrossCustomers')) {
            $cnt = countMasterReferencesAcrossCustomers($globalPdo, $primaryFk, $id, $userContext, null, true);
            if ($cnt > 0) {
                return ['blocked' => true, 'reason' => "Cannot delete: {$cnt} active customer Trial Balance mapping(s) reference this {$cfg['label']}."];
            }
        }
    }

    return ['blocked' => false, 'reason' => null];
}

/**
 * Soft-deletes a global classification master record (never physically deletes).
 */
function softDeleteClassificationRecord(PDO $globalPdo, string $masterKey, int $id, array $userContext): array {
    $globalPdo = getDbConnection();
    ensureClassificationMastersTablesExist($globalPdo);
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];
    $companyCode = trim((string)($userContext['company_code'] ?? 'GLOBAL')) ?: 'GLOBAL';
    $userId = (int)($userContext['user_id'] ?? 0);

    $existing = getClassificationRecord($globalPdo, $masterKey, $id, $companyCode);
    if (!$existing) {
        return ['ok' => false, 'status_code' => 404, 'message' => "{$cfg['label']} record ID {$id} not found."];
    }

    if (cmNormalizeBool($existing['is_system_defined'], false) && !cmNormalizeBool($existing['is_editable'], true)) {
        return ['ok' => false, 'status_code' => 422, 'message' => "System-defined non-editable {$cfg['label']} cannot be deleted."];
    }

    $dep = checkClassificationDependencies($globalPdo, $masterKey, $id, $userContext);
    if ($dep['blocked']) {
        return ['ok' => false, 'status_code' => 422, 'message' => $dep['reason']];
    }

    $nowUtc = gmdate('Y-m-d H:i:sP');
    $stmt = $globalPdo->prepare("
        UPDATE public.{$table}
        SET deleted_at = ?, deleted_by = ?, is_active = FALSE, updated_at = ?, updated_by = ?
        WHERE id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([
        $nowUtc,
        $userId > 0 ? $userId : null,
        $nowUtc,
        $userId > 0 ? $userId : null,
        $id,
    ]);

    logMasterAudit('DELETE', $cfg['entity_type'], $id, [
        'company_code' => $existing['company_code'] ?? $companyCode,
        'code'         => $existing['code'],
        'soft_delete'  => true,
        'scope'        => 'GLOBAL',
    ], $existing, null);

    return [
        'ok'          => true,
        'status_code' => 200,
        'message'     => "{$cfg['label']} soft-deleted successfully.",
        'data'        => ['id' => $id, 'deleted_at' => $nowUtc],
    ];
}
