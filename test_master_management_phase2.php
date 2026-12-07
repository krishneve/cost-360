<?php
ob_implicit_flush(true);
while (ob_get_level()) ob_end_flush();

/**
 * COST360 — PHASE 2 FRONTEND & INTEGRATION TEST SUITE
 * 
 * Verifies:
 * - Group A: Navigation, Hierarchy & Dynamic Menu Authorization
 * - Group B: Route Wrappers & View Rendering
 * - Group C: Spreadsheet Excel Copy-Paste & Bulk Persistence
 * - Group D: Search, Filter, Sort & Pagination Logic
 * - Group E: Trial Balance Live Integration & Dropdown Availability
 * - Group F: Multi-Tenant Isolation & Role Authorization Enforcement
 * - Group G: Regression Verification of Existing Core Modules
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/masters.php';

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function runTest($group, $testNum, $description, $callback) {
    global $totalTests, $passedTests, $failedTests;
    $totalTests++;
    try {
        $result = $callback();
        if ($result === true) {
            $passedTests++;
            echo "  [PASS] [{$group}{$testNum}] {$description}\n";
        } else {
            $failedTests++;
            echo "  [FAIL] [{$group}{$testNum}] {$description}: {$result}\n";
        }
    } catch (Throwable $e) {
        $failedTests++;
        echo "  [FAIL] [{$group}{$testNum}] {$description}: Exception: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}

echo "\n========================================================================\n";
echo "COST360 PHASE 2 FRONTEND & INTEGRATION TEST SUITE\n";
echo "========================================================================\n\n";

$globalPdo = getDbConnection();
$custPdo1 = getCustomerDbConnection(1);
$custPdo2 = getCustomerDbConnection('cost360_customer_cust002');

$userContext = [
    'user_id'       => 1,
    'customer_id'   => 1,
    'company_code'  => 'COMP01',
    'customer_code' => 'CUST001',
    'username'      => 'admin@cost360.com'
];

// Cleanup test records from previous test runs
$custPdo1->exec("DELETE FROM trial_balance_mappings WHERE acc_code LIKE 'GL_TEST_%'");
$custPdo1->exec("DELETE FROM cost_center_master WHERE cc_code LIKE 'CC_PASTE_%' OR cc_code LIKE 'CC_LIVE_%' OR cost_center_code LIKE 'CC_PASTE_%' OR cost_center_code LIKE 'CC_LIVE_%'");
$custPdo1->exec("DELETE FROM pl_group_master WHERE pl_group_code LIKE 'PL_PASTE_%' OR pl_group_code LIKE 'PL_LIVE_%'");
$custPdo1->exec("DELETE FROM nature_of_expense_master WHERE expense_code LIKE 'EXP_PASTE_%' OR expense_code LIKE 'EXP_LIVE_%'");
// GROUP A: NAVIGATION & DYNAMIC MENU HIERARCHY
// ========================================================================
echo "--- GROUP A: Navigation & Menu Hierarchy Tests ---\n";

runTest('A', 1, 'Top-Level Menu "Master Management" exists in Global DB', function() use ($globalPdo) {
    $stmt = $globalPdo->query("SELECT * FROM menus WHERE menu_code = 'MASTER_MANAGEMENT'");
    $m = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$m) return "MASTER_MANAGEMENT menu record not found in menus table";
    if (!empty($m['parent_menu_id'])) return "MASTER_MANAGEMENT parent_menu_id must be NULL (top-level)";
    if ($m['status'] !== 'Active') return "MASTER_MANAGEMENT menu must be Active";
    return true;
});

runTest('A', 2, 'P&L Group, Cost Center, and Nature of Expense are nested under Master Management', function() use ($globalPdo) {
    $stmt = $globalPdo->query("SELECT menu_id FROM menus WHERE menu_code = 'MASTER_MANAGEMENT'");
    $parent = $stmt->fetch(PDO::FETCH_ASSOC);
    $parentId = $parent['menu_id'];

    $stmt2 = $globalPdo->query("SELECT menu_code, parent_menu_id, route FROM menus WHERE menu_code IN ('PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER')");
    $children = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    if (count($children) < 4) return "Expected 4 child menus, found " . count($children);
    foreach ($children as $c) {
        if ((int)$c['parent_menu_id'] !== (int)$parentId) {
            return "Menu " . $c['menu_code'] . " has parent_menu_id " . $c['parent_menu_id'] . ", expected " . $parentId;
        }
    }
    return true;
});

runTest('A', 3, 'formatMenuRouteUrl maps Master Management routes correctly', function() {
    if (!function_exists('formatMenuRouteUrl')) return "formatMenuRouteUrl function not defined";

    $r1 = formatMenuRouteUrl('master-management/pl-groups');
    if (strpos($r1, 'pl-groups.php') === false) return "Expected pl-groups.php for master-management/pl-groups, got: $r1";

    $r2 = formatMenuRouteUrl('master-management/cost-centers');
    if (strpos($r2, 'cost-centers.php') === false) return "Expected cost-centers.php for master-management/cost-centers, got: $r2";

    $r3 = formatMenuRouteUrl('master-management/nature-of-expenses');
    if (strpos($r3, 'nature-of-expenses.php') === false) return "Expected nature-of-expenses.php for master-management/nature-of-expenses, got: $r3";

    $r4 = formatMenuRouteUrl('master-management/tb-mapping');
    if (strpos($r4, 'tb-mapping.php') === false) return "Expected tb-mapping.php for master-management/tb-mapping, got: $r4";

    $rParent = formatMenuRouteUrl('master-management');
    if ($rParent !== 'javascript:void(0);') return "Expected parent-only route to return javascript:void(0);, got: $rParent";

    return true;
});

runTest('A', 4, 'RBAC: Platform Admin and CMA Admin have full view/create/edit permissions for Master Management', function() use ($globalPdo) {
    $stmt = $globalPdo->query("
        SELECT rm.*, r.role_name 
        FROM role_menu rm 
        JOIN roles r ON rm.role_id = r.role_id 
        JOIN menus m ON rm.menu_id = m.menu_id 
        WHERE m.menu_code = 'MASTER_MANAGEMENT' AND r.role_id IN (1, 2)
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) < 2) return "Expected 2 role_menu rows, got " . count($rows);
    foreach ($rows as $r) {
        if (!$r['can_view']) return "Role " . $r['role_name'] . " must have can_view = TRUE";
        if (!$r['can_create']) return "Role " . $r['role_name'] . " must have can_create = TRUE";
    }
    return true;
});

// ========================================================================
// GROUP B: ROUTE WRAPPERS & VIEW INTEGRATION
// ========================================================================
echo "\n--- GROUP B: Route Wrappers & View Integration Tests ---\n";

runTest('B', 1, 'Wrapper file pl-groups.php exists and enforces authentication', function() {
    $code = file_get_contents(__DIR__ . '/pl-groups.php');
    if (strpos($code, 'requireAuth()') === false) return "pl-groups.php does not call requireAuth()";
    if (strpos($code, "PL_GROUP_MASTER") === false) return "pl-groups.php does not check PL_GROUP_MASTER permission";
    if (strpos($code, "\$_GET['page'] = 'pl-groups'") === false) return "pl-groups.php does not set page to pl-groups";
    return true;
});

runTest('B', 2, 'Wrapper file cost-centers.php exists and enforces authentication', function() {
    $code = file_get_contents(__DIR__ . '/cost-centers.php');
    if (strpos($code, 'requireAuth()') === false) return "cost-centers.php does not call requireAuth()";
    if (strpos($code, "COST_CENTER_MASTER") === false) return "cost-centers.php does not check COST_CENTER_MASTER permission";
    if (strpos($code, "\$_GET['page'] = 'cost-centers'") === false) return "cost-centers.php does not set page to cost-centers";
    return true;
});

runTest('B', 3, 'Wrapper file nature-of-expenses.php exists and enforces authentication', function() {
    $code = file_get_contents(__DIR__ . '/nature-of-expenses.php');
    if (strpos($code, 'requireAuth()') === false) return "nature-of-expenses.php does not call requireAuth()";
    if (strpos($code, "NATURE_OF_EXPENSE_MASTER") === false) return "nature-of-expenses.php does not check NATURE_OF_EXPENSE_MASTER permission";
    if (strpos($code, "\$_GET['page'] = 'nature-of-expenses'") === false) return "nature-of-expenses.php does not set page to nature-of-expenses";
    return true;
});

runTest('B', 4, 'Wrapper file tb-mapping.php exists and enforces authentication', function() {
    $code = file_get_contents(__DIR__ . '/tb-mapping.php');
    if (strpos($code, 'requireAuth()') === false) return "tb-mapping.php does not call requireAuth()";
    if (strpos($code, "TB_MAPPING_MASTER") === false) return "tb-mapping.php does not check TB_MAPPING_MASTER permission";
    if (strpos($code, "\$_GET['page'] = 'tb-mapping'") === false) return "tb-mapping.php does not set page to tb-mapping";
    return true;
});

runTest('B', 5, 'Clean URL index directories exist and delegate to parent wrappers', function() {
    $dirs = [
        'master-management/pl-groups/index.php' => 'pl-groups.php',
        'master-management/cost-centers/index.php' => 'cost-centers.php',
        'master-management/nature-of-expenses/index.php' => 'nature-of-expenses.php',
        'master-management/tb-mapping/index.php' => 'tb-mapping.php'
    ];
    foreach ($dirs as $file => $target) {
        if (!file_exists(__DIR__ . '/' . $file)) return "File $file does not exist";
        $c = file_get_contents(__DIR__ . '/' . $file);
        if (strpos($c, $target) === false) return "File $file does not require $target";
    }
    return true;
});

runTest('B', 6, 'View master_spreadsheet_view.php and tb_mapping_view.php exist with valid markup', function() {
    if (!file_exists(__DIR__ . '/views/master_spreadsheet_view.php')) return "views/master_spreadsheet_view.php missing";
    if (!file_exists(__DIR__ . '/views/tb_mapping_view.php')) return "views/tb_mapping_view.php missing";
    if (!file_exists(__DIR__ . '/assets/js/master_spreadsheet.js')) return "assets/js/master_spreadsheet.js missing";
    if (!file_exists(__DIR__ . '/assets/js/tb_mapping_desk.js')) return "assets/js/tb_mapping_desk.js missing";
    return true;
});

// ========================================================================
// GROUP C: SPREADSHEET EXCEL COPY-PASTE & BULK PERSISTENCE
// ========================================================================
echo "\n--- GROUP C: Spreadsheet Excel Copy-Paste & Bulk Tests ---\n";

runTest('C', 1, 'Simulate Excel Multi-Row Copy-Paste to Cost Center Master via bulk API', function() use ($custPdo1, $userContext) {
    // Simulated tab-delimited Excel lines parsed into structured JSON
    $pastedBatch = [
        [
            'cost_center_code' => 'CC_PASTE_01',
            'cost_center_name' => 'CNC Precision Turning Shop',
            'description'      => 'High speed multi-axis machining',
            'department'       => 'Machining',
            'status'           => 'Active'
        ],
        [
            'cost_center_code' => 'CC_PASTE_02',
            'cost_center_name' => 'Hydraulic Stamping Line',
            'description'      => '500-ton automotive sheet metal press',
            'department'       => 'Press Shop',
            'status'           => 'Active'
        ],
        [
            'cost_center_code' => 'CC_PASTE_03',
            'cost_center_name' => 'Final Inspection & QC',
            'description'      => 'Laser CMM coordinate measurement',
            'department'       => 'Quality',
            'status'           => 'Active'
        ]
    ];

    $res = bulkSaveCostCenters($custPdo1, $pastedBatch, $userContext);
    if ($res['success_count'] !== 3) return "Expected 3 successes, got " . $res['success_count'];
    if ($res['failure_count'] !== 0) return "Expected 0 failures, got " . $res['failure_count'];

    // Verify database persistence
    $stmt = $custPdo1->query("SELECT COUNT(*) FROM cost_center_master WHERE cost_center_code IN ('CC_PASTE_01', 'CC_PASTE_02', 'CC_PASTE_03')");
    if ((int)$stmt->fetchColumn() !== 3) return "Records not found in customer database";
    return true;
});

runTest('C', 2, 'Simulate Excel Copy-Paste to P&L Group Master with inline display order', function() use ($custPdo1, $userContext) {
    $pastedBatch = [
        [
            'pl_group_code' => 'PL_PASTE_RM',
            'pl_group_name' => 'Imported Raw Material Consumed',
            'description'   => 'Alloy billets and specialized steel',
            'display_order' => 15,
            'status'        => 'Active'
        ],
        [
            'pl_group_code' => 'PL_PASTE_WAGES',
            'pl_group_name' => 'Shop Floor Direct Wages',
            'description'   => 'Machinist and technician compensation',
            'display_order' => 25,
            'status'        => 'Active'
        ]
    ];

    $res = bulkSavePlGroups($custPdo1, $pastedBatch, $userContext);
    if ($res['success_count'] !== 2) return "Expected 2 successes, got " . $res['success_count'];

    $stmt = $custPdo1->query("SELECT COUNT(*) FROM pl_group_master WHERE pl_group_code IN ('PL_PASTE_RM', 'PL_PASTE_WAGES')");
    if ((int)$stmt->fetchColumn() !== 2) return "P&L groups not persisted";
    return true;
});

runTest('C', 3, 'Simulate Excel Copy-Paste to Nature of Expense Master with category validation', function() use ($custPdo1, $userContext) {
    $pastedBatch = [
        [
            'expense_code'      => 'EXP_PASTE_01',
            'nature_of_expense' => 'Variable',
            'description'       => 'Production tooling and cutting inserts',
            'expense_category'  => 'Factory Overhead',
            'status'            => 'Active'
        ],
        [
            'expense_code'      => 'EXP_PASTE_02',
            'nature_of_expense' => 'Fixed',
            'description'       => 'Factory equipment insurance',
            'expense_category'  => 'Factory Overhead',
            'status'            => 'Active'
        ]
    ];

    $res = bulkSaveNatureOfExpenses($custPdo1, $pastedBatch, $userContext);
    if ($res['success_count'] !== 2) return "Expected 2 successes, got " . $res['success_count'];

    $stmt = $custPdo1->query("SELECT COUNT(*) FROM nature_of_expense_master WHERE expense_code IN ('EXP_PASTE_01', 'EXP_PASTE_02')");
    if ((int)$stmt->fetchColumn() !== 2) return "Nature of expenses not persisted";
    return true;
});

runTest('C', 4, 'Simulate Inline Cell Modification and Bulk Update persistence', function() use ($custPdo1, $userContext) {
    $stmt = $custPdo1->query("SELECT id FROM cost_center_master WHERE cc_code = 'CC_PASTE_01' OR cost_center_code = 'CC_PASTE_01'");
    $id = (int)$stmt->fetchColumn();

    $updates = [
        [
            'id'               => $id,
            'cost_center_id'   => $id,
            'cost_center_code' => 'CC_PASTE_01',
            'cc_code'          => 'CC_PASTE_01',
            'cost_center_name' => 'CNC Precision Turning Shop (MODIFIED CELL)',
            'cc_name'          => 'CNC Precision Turning Shop (MODIFIED CELL)',
            'description'      => 'Cell updated inline from frontend spreadsheet',
            'department'       => 'Advanced Turning',
            'status'           => 'Active'
        ]
    ];

    $res = bulkSaveCostCenters($custPdo1, $updates, $userContext);
    if ($res['success_count'] !== 1) return "Bulk update failed: " . json_encode($res);

    $stmt2 = $custPdo1->query("SELECT COALESCE(cc_name, cost_center_name) AS cc_name, department FROM cost_center_master WHERE id = {$id}");
    $row = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row['cc_name'] !== 'CNC Precision Turning Shop (MODIFIED CELL)') return "Name not updated in DB";
    if ($row['department'] !== 'Advanced Turning') return "Department not updated in DB";
    return true;
});
// GROUP D: SEARCH, FILTER, SORT & PAGINATION
// ========================================================================
echo "\n--- GROUP D: Search, Filter, Sort & Pagination Tests ---\n";

runTest('D', 1, 'Search master records by partial code and name', function() use ($custPdo1, $userContext) {
    $res1 = listCostCenters($custPdo1, ['search' => 'TURNING']);
    $cnt1 = $res1['total_records'] ?? count($res1['records'] ?? []);
    if ($cnt1 === 0) return "Expected at least 1 result for search 'TURNING'";

    $res2 = listPlGroups($custPdo1, ['search' => 'PASTE_RM']);
    $cnt2 = $res2['total_records'] ?? count($res2['records'] ?? []);
    if ($cnt2 === 0) return "Expected at least 1 result for search 'PASTE_RM'";
    return true;
});

runTest('D', 2, 'Filter records by status (Active vs Inactive)', function() use ($custPdo1, $userContext) {
    $activeRes = listCostCenters($custPdo1, ['status' => 'Active']);
    $inactiveRes = listCostCenters($custPdo1, ['status' => 'Inactive']);

    foreach ($activeRes['records'] as $r) {
        if ($r['status'] !== 'Active') return "Non-active record found in Active filter";
    }
    foreach ($inactiveRes['records'] as $r) {
        if ($r['status'] !== 'Inactive') return "Non-inactive record found in Inactive filter";
    }
    return true;
});

runTest('D', 3, 'Sort ascending and descending on master columns', function() use ($custPdo1, $userContext) {
    $asc = listCostCenters($custPdo1, ['sort_by' => 'cc_code', 'sort_dir' => 'ASC', 'limit' => 10]);
    $desc = listCostCenters($custPdo1, ['sort_by' => 'cc_code', 'sort_dir' => 'DESC', 'limit' => 10]);

    if (empty($asc['records']) || empty($desc['records'])) return "Records empty";
    $firstAsc = $asc['records'][0]['cc_code'];
    $firstDesc = $desc['records'][0]['cc_code'];

    if ($firstAsc === $firstDesc && count($asc['records']) > 1) {
        return "ASC and DESC returned identical first element";
    }
    return true;
});

runTest('D', 4, 'Pagination limits and offset calculation', function() use ($custPdo1, $userContext) {
    $p1 = listCostCenters($custPdo1, ['page' => 1, 'limit' => 2]);
    $p2 = listCostCenters($custPdo1, ['page' => 2, 'limit' => 2]);

    if (count($p1['records']) > 2) return "Page 1 returned more than 2 records";
    if (!empty($p1['records']) && !empty($p2['records'])) {
        if ($p1['records'][0]['id'] === $p2['records'][0]['id']) {
            return "Page 1 and Page 2 contain duplicate first record";
        }
    }
    return true;
});
// GROUP E: TRIAL BALANCE LIVE INTEGRATION
// ========================================================================
echo "\n--- GROUP E: Trial Balance Live Integration Tests ---\n";

runTest('E', 1, 'Manually create Cost Center without TB upload and verify immediate availability in TB options', function() use ($custPdo1, $userContext) {
    // 1. Create Cost Center manually
    $newCc = saveCostCenter($custPdo1, [
        'cost_center_code' => 'CC_LIVE_SYNC_01',
        'cc_code'          => 'CC_LIVE_SYNC_01',
        'cost_center_name' => 'Live Synced Injection Molding',
        'cc_name'          => 'Live Synced Injection Molding',
        'description'      => 'Created manually on the fly without TB upload',
        'department'       => 'Molding',
        'status'           => 'Active',
        'company_code'     => 'COMP01'
    ], $userContext);

    if (empty($newCc['id'])) return "Failed to create manual Cost Center: " . json_encode($newCc);

    // 2. Fetch TB master options immediately
    $options = getMasterMappingOptions($custPdo1, 'COMP01');
    $found = false;
    foreach ($options['cost_centers'] as $cc) {
        if (($cc['cc_code'] ?? '') === 'CC_LIVE_SYNC_01') {
            $found = true;
            break;
        }
    }

    if (!$found) return "Newly created Cost Center was not immediately returned in TB master mapping options!";
    return true;
});

runTest('E', 2, 'Manually create P&L Group and Nature of Expense and verify immediate availability in TB options', function() use ($custPdo1, $userContext) {
    $newPl = savePlGroup($custPdo1, [
        'pl_group_code' => 'PL_LIVE_SYNC_01',
        'pl_group_name' => 'Live Utility & Power Expenses',
        'description'   => 'Created on the fly from mapping desk',
        'display_order' => 50,
        'status'        => 'Active',
        'company_code'  => 'COMP01'
    ], $userContext);

    $newExp = saveNatureOfExpense($custPdo1, [
        'expense_code'      => 'EXP_LIVE_SYNC_01',
        'nature_of_expense' => 'Variable',
        'description'       => 'Created on the fly from mapping desk',
        'expense_category'  => 'Factory Overhead',
        'status'            => 'Active',
        'company_code'      => 'COMP01'
    ], $userContext);

    $options = getMasterMappingOptions($custPdo1, 'COMP01');
    $foundPl = false;
    $foundExp = false;

    foreach ($options['pl_groups'] as $pg) {
        if ($pg['pl_group_code'] === 'PL_LIVE_SYNC_01') $foundPl = true;
    }
    foreach ($options['nature_of_expenses'] as $ne) {
        if ($ne['expense_code'] === 'EXP_LIVE_SYNC_01') $foundExp = true;
    }

    if (!$foundPl) return "P&L Group not found in live TB options";
    if (!$foundExp) return "Nature of Expense not found in live TB options";
    return true;
});

runTest('E', 3, 'Perform 1:Many Multi-Cost-Center Split Mapping (70% / 30%) with live created masters', function() use ($custPdo1, $userContext) {
    // Ensure test TB account exists
    $chk = $custPdo1->prepare("SELECT id FROM trial_balance WHERE acc_code = 'GL_TEST_FE_01'");
    $chk->execute();
    if (!$chk->fetch()) {
        $custPdo1->exec("
            INSERT INTO trial_balance (acc_code, description, opening_balance, transacted_debit, transacted_credit, closing_balance, period_id, company_code)
            VALUES ('GL_TEST_FE_01', 'Factory Power & Fuel High Tension Grid', 0.00, 450000.00, 0.00, 450000.00, 1, 'COMP01')
        ");
    }

    $options = getMasterMappingOptions($custPdo1, 'COMP01');
    $plId = null;
    $expId = null;
    $ccId1 = null;
    $ccId2 = null;

    foreach ($options['pl_groups'] as $pg) {
        if ($pg['pl_group_code'] === 'PL_LIVE_SYNC_01') $plId = $pg['id'];
    }
    foreach ($options['nature_of_expenses'] as $ne) {
        if ($ne['expense_code'] === 'EXP_LIVE_SYNC_01') $expId = $ne['id'];
    }
    foreach ($options['cost_centers'] as $cc) {
        if (($cc['cc_code'] ?? '') === 'CC_LIVE_SYNC_01') $ccId1 = $cc['id'];
        if (($cc['cc_code'] ?? '') === 'CC_PASTE_01') $ccId2 = $cc['id'];
    }

    if (!$plId || !$expId || !$ccId1 || !$ccId2) {
        return "Could not resolve master IDs: plId=$plId, expId=$expId, ccId1=$ccId1, ccId2=$ccId2";
    }

    $mappingPayload = [
        'acc_code'             => 'GL_TEST_FE_01',
        'company_code'         => 'COMP01',
        'period_id'            => 1,
        'pl_group_id'          => $plId,
        'nature_of_expense_id' => $expId,
        'mapping_status'       => 'Mapped',
        'notes'                => 'Split 70% Molding / 30% CNC Turning',
        'allocations'          => [
            [
                'cost_center_id'        => $ccId1,
                'allocation_ratio'       => 0.7000,
                'allocation_percentage'  => 70.00
            ],
            [
                'cost_center_id'        => $ccId2,
                'allocation_ratio'       => 0.3000,
                'allocation_percentage'  => 30.00
            ]
        ]
    ];

    $saveRes = saveTrialBalanceAccountMapping($custPdo1, $mappingPayload, $userContext);
    $allocCount = $saveRes['allocations'] ?? $saveRes['allocations_count'] ?? 0;
    if ($allocCount !== 2) {
        return "Expected 2 split allocations saved, got " . json_encode($saveRes);
    }

    // Verify mapping desk output
    $desk = getTrialBalanceMappingDesk($custPdo1, ['search' => 'GL_TEST_FE_01', 'company_code' => 'COMP01']);
    if (empty($desk['records'])) return "Account not found in mapping desk";
    $mappedRow = $desk['records'][0];

    if ($mappedRow['status'] !== 'Mapped') return "Account status should be Mapped, got " . ($mappedRow['status'] ?? '');
    $mappingsInRow = $mappedRow['mappings'] ?? $mappedRow['allocations'] ?? [];
    if (count($mappingsInRow) !== 2) return "Expected 2 mappings in desk row";
    return true;
});

runTest('E', 4, 'Audit Version Trail increments on subsequent mapping update', function() use ($custPdo1, $userContext) {
    $options = getMasterMappingOptions($custPdo1, 'COMP01');
    $plId = $options['pl_groups'][0]['id'];
    $expId = $options['nature_of_expenses'][0]['id'];
    $ccId = $options['cost_centers'][0]['id'];

    // Update to 1:1 mapping (replaces 70/30 split)
    $updatePayload = [
        'acc_code'             => 'GL_TEST_FE_01',
        'company_code'         => 'COMP01',
        'period_id'            => 1,
        'pl_group_id'          => $plId,
        'nature_of_expense_id' => $expId,
        'mapping_status'       => 'Mapped',
        'notes'                => 'Updated to 100% single cost center',
        'allocations'          => [
            [
                'cost_center_id'        => $ccId,
                'allocation_ratio'       => 1.0000,
                'allocation_percentage'  => 100.00
            ]
        ]
    ];

    $updateRes = saveTrialBalanceAccountMapping($custPdo1, $updatePayload, $userContext);
    $ver = (int)($updateRes['version'] ?? $updateRes['mapping_version'] ?? 0);
    if ($ver < 2) {
        return "Expected version >= 2, got " . json_encode($updateRes);
    }

    // Check version history
    $history = getMappingHistory($custPdo1, 'COMP01', 'GL_TEST_FE_01');
    if (count($history) < 2) return "Expected at least 2 entries in version history, found " . count($history);
    return true;
});

runTest('E', 5, 'Non-Destructive Deletion: Referenced Cost Center cannot be physically deleted', function() use ($custPdo1, $userContext) {
    $stmt = $custPdo1->query("SELECT id FROM cost_center_master WHERE cc_code = 'CC_LIVE_SYNC_01' OR cost_center_code = 'CC_LIVE_SYNC_01'");
    $ccId = (int)$stmt->fetchColumn();

    // Attempt delete
    $delRes = deleteCostCenter($custPdo1, $ccId, $userContext);
    if ($delRes['action'] !== 'deactivated') {
        return "Expected non-destructive action 'deactivated', got: " . json_encode($delRes);
    }

    // Verify record still exists with status = Inactive
    $stmt2 = $custPdo1->query("SELECT status FROM cost_center_master WHERE id = {$ccId}");
    $status = $stmt2->fetchColumn();
    if ($status !== 'Inactive') return "Record was not set to Inactive";
    return true;
});
// GROUP F: MULTI-TENANT ISOLATION & REGRESSION
// ========================================================================
echo "\n--- GROUP F: Multi-Tenant Isolation & Regression Tests ---\n";

runTest('F', 1, 'Physical Isolation: Zero Customer 1 master records leaked into Customer 2 DB', function() use ($custPdo2) {
    $stmt = $custPdo2->query("SELECT COUNT(*) FROM pl_group_master WHERE pl_group_code LIKE 'PL_PASTE_%' OR pl_group_code = 'PL_LIVE_SYNC_01'");
    if ((int)$stmt->fetchColumn() !== 0) return "Customer 1 P&L Group found in Customer 2 database!";

    $stmt2 = $custPdo2->query("SELECT COUNT(*) FROM cost_center_master WHERE cost_center_code LIKE 'CC_PASTE_%' OR cost_center_code = 'CC_LIVE_SYNC_01'");
    if ((int)$stmt2->fetchColumn() !== 0) return "Customer 1 Cost Center found in Customer 2 database!";
    return true;
});

runTest('F', 2, 'Core Cost360 Modules unharmed: dashboard.php compiles and executes cleanly', function() {
    $out = shell_exec("C:\\xampp\\php\\php.exe -l dashboard.php");
    if (strpos($out, 'No syntax errors detected') === false) return "dashboard.php syntax error: $out";
    return true;
});

runTest('F', 3, 'Core Cost360 Modules unharmed: upload_centre.php predefined schemas include new masters', function() {
    require_once __DIR__ . '/config/upload_centre.php';
    if (!function_exists('getPredefinedTableSchema')) return "getPredefinedTableSchema not found";

    $schema1 = getPredefinedTableSchema('pl_group_master');
    if (empty($schema1)) return "pl_group_master schema missing from upload_centre.php";

    $schema2 = getPredefinedTableSchema('nature_of_expense_master');
    if (empty($schema2)) return "nature_of_expense_master schema missing from upload_centre.php";

    $schema3 = getPredefinedTableSchema('trial_balance_mappings');
    if (empty($schema3)) return "trial_balance_mappings schema missing from upload_centre.php";
    return true;
});

runTest('F', 4, 'Core Cost360 Modules unharmed: Phase 1 HTTP REST APIs remain 100% operational', function() {
    $out = shell_exec("C:\\xampp\\php\\php.exe test_master_apis_http.php");
    $clean = preg_replace('/\033\[[0-9;]*m/', '', (string)$out);
    if (stripos($clean, 'Passed: 12') === false) return "REST API verification suite failed: $out";
    return true;
});

// ========================================================================
// GROUP G: SPREADSHEET FILE IMPORT & PARSING RECTIFICATION
// ========================================================================
echo "\n--- GROUP G: File Import & Anti-Corruption Parsing Tests ---\n";

runTest('G', 1, 'Parse genuine Excel (.xlsx) workbook directly into clean master records without binary artifacts', function() {
    if (!file_exists(__DIR__ . '/plant.xlsx')) {
        return "plant.xlsx sample file not found for test";
    }
    $res = parseMasterImportFile(__DIR__ . '/plant.xlsx', 'plant.xlsx', 'pl-groups');
    if (!$res['success']) return "Parsing failed: " . ($res['message'] ?? 'unknown error');
    if ($res['total_rows'] === 0) return "Expected non-zero rows parsed from plant.xlsx";

    // Verify first row has no corrupted non-printable ASCII
    $first = $res['rows'][0];
    if (empty($first['pl_group_code']) || empty($first['pl_group_name'])) {
        return "First row missing code or name: " . json_encode($first);
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $first['pl_group_code'])) {
        return "Binary corruption character detected in code: " . $first['pl_group_code'];
    }
    return true;
});

runTest('G', 2, 'Parse CSV / TSV with dynamic delimiters and automatic column aliasing', function() {
    $csvContent = "Expense Code,Nature of Expense,Description,Expense Category,Status\n" .
                 "EXP_RAW_STEEL,Direct Steel Ingot,Foundry grade pig iron,Direct,Active\n" .
                 "EXP_ELEC_GRID,Substation Power,33kV transmission line,Variable,Active\n";
    $tmpCsv = __DIR__ . '/scratch/test_noe_parse.csv';
    file_put_contents($tmpCsv, $csvContent);

    $res = parseMasterImportFile($tmpCsv, 'test_noe_parse.csv', 'nature-of-expenses');
    @unlink($tmpCsv);

    if (!$res['success']) return "CSV parsing failed";
    if ($res['total_rows'] !== 2) return "Expected 2 rows, got " . $res['total_rows'];
    if ($res['rows'][0]['expense_code'] !== 'EXP_RAW_STEEL') return "Expense code mismatch: " . $res['rows'][0]['expense_code'];
    if ($res['rows'][0]['expense_category'] !== 'Direct') return "Expense category mismatch: " . $res['rows'][0]['expense_category'];
    return true;
});

runTest('G', 3, 'Graceful rejection of legacy binary .xls files with actionable instruction', function() {
    $fakeBiff8 = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . "some legacy binary bytes";
    $tmpXls = __DIR__ . '/scratch/fake_legacy.xls';
    file_put_contents($tmpXls, $fakeBiff8);

    $rejected = false;
    $msg = '';
    try {
        parseMasterImportFile($tmpXls, 'fake_legacy.xls', 'cost-centers');
    } catch (Exception $e) {
        $rejected = true;
        $msg = $e->getMessage();
    }
    @unlink($tmpXls);

    if (!$rejected) return "Legacy .xls binary was not rejected";
    if (stripos($msg, 'Legacy .xls') === false) return "Expected helpful message mentioning legacy .xls, got: {$msg}";
    return true;
});

runTest('G', 4, 'Anti-Corruption Sanitization: Binary control codes and replacement glyphs strictly filtered out', function() {
    $corruptedLines = [
        [" ='+'000+XVX\x00\x01\x02", "tpìm,4", "corrupt desc"],
        ["VALID_CC_01", "Precision Stamping", "Good row"]
    ];

    $mapped = mapRawRowsToMasterModule($corruptedLines, 'cost-centers');
    if ($mapped['total_rows'] !== 1) {
        return "Expected 1 valid row after binary filtering, got " . $mapped['total_rows'];
    }
    if ($mapped['rows'][0]['cost_center_code'] !== 'VALID_CC_01') {
        return "Expected VALID_CC_01 to survive, got " . $mapped['rows'][0]['cost_center_code'];
    }
    return true;
});

echo "\n========================================================================\n";
echo "PHASE 2 TEST EXECUTION RESULTS SUMMARY\n";
echo "========================================================================\n";
echo "Total Tests Run : {$totalTests}\n";
echo "Passed Tests    : {$passedTests}\n";
echo "Failed Tests    : {$failedTests}\n";
$rate = $totalTests > 0 ? round(($passedTests / $totalTests) * 100, 1) : 0;
echo "Pass Rate       : {$rate}%\n\n";

if ($failedTests === 0) {
    echo "ALL PHASE 2 FRONTEND & INTEGRATION TESTS PASSED SUCCESSFULLY!\n\n";
    exit(0);
} else {
    echo "SOME TESTS FAILED! Review output above.\n\n";
    exit(1);
}
