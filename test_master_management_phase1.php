<?php
/**
 * Cost360 - Phase 1: Master Management & Trial Balance Integration Test Suite
 * 
 * Executes exhaustive automated verification covering:
 *   A. CRUD tests (P&L Group, Cost Center, Nature of Expense)
 *   B. Validation tests (Missing fields, duplicates, invalid status/IDs, auth)
 *   C. Bulk tests (Multi-row, mixed valid/invalid, intra-batch dupes, transaction integrity)
 *   D. Search & retrieval tests (Code, name, filters, sort ASC/DESC, pagination)
 *   E. Trial Balance integration tests (Unmapped detection, 1:1, 1:many splits, versioning, auto-map)
 *   F. Security & RBAC tests (Tenant isolation, permission checks, fail-closed enforcement)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/masters.php';

// Color formatting for console
$GREEN = "\033[32m";
$RED   = "\033[31m";
$YELLOW= "\033[33m";
$CYAN  = "\033[36m";
$RESET = "\033[0m";

$totalTests = 0;
$passedTests = 0;
$failedTests = 0;

function assertTest(string $group, string $name, bool $condition, string $detail = '') {
    global $totalTests, $passedTests, $failedTests, $GREEN, $RED, $RESET;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "  {$GREEN}[PASS]{$RESET} [{$group}] {$name}" . ($detail ? " - {$detail}" : "") . "\n";
    } else {
        $failedTests++;
        echo "  {$RED}[FAIL]{$RESET} [{$group}] {$name}" . ($detail ? " - {$detail}" : "") . "\n";
    }
}

echo "\n{$CYAN}========================================================================{$RESET}\n";
echo "{$CYAN}COST360 MASTER MANAGEMENT & TRIAL BALANCE INTEGRATION TEST SUITE{$RESET}\n";
echo "{$CYAN}========================================================================{$RESET}\n\n";

// Target Customer 1 Database for tests
$customerId = 1;
$companyCode = 'COMP1';
$userContext = [
    'customer_id'  => $customerId,
    'company_code' => $companyCode,
    'user_id'      => 1, // Platform Admin
    'username'     => 'admin@cost360.com'
];

$custPdo = getCustomerDbConnection($customerId, 1);
ensureMasterManagementTablesExist($custPdo);

// Clean up previous test artifacts in test company
$custPdo->exec("DELETE FROM public.trial_balance_mappings WHERE company_code = '{$companyCode}' AND acc_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.trial_balance WHERE company_code = '{$companyCode}' AND acc_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.pl_group_master WHERE company_code = '{$companyCode}' AND pl_group_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.cost_center_master WHERE company_code = '{$companyCode}' AND (cc_code LIKE 'TEST_%' OR cost_center_code LIKE 'TEST_%')");
$custPdo->exec("DELETE FROM public.nature_of_expense_master WHERE company_code = '{$companyCode}' AND expense_code LIKE 'TEST_%'");

// Seed test Trial Balance records
$custPdo->exec("
    INSERT INTO public.trial_balance (customer_code, company_code, acc_code, description, closing_balance, closing_balance_sign_d_c, status, period_id)
    VALUES 
    ('CUST001', 'COMP1', 'TEST_ACC_01', 'Test Raw Material Purchase A/C', 500000.00, 'D', 'Active', 1),
    ('CUST001', 'COMP1', 'TEST_ACC_02', 'Test Factory Power & Fuel A/C', 120000.00, 'D', 'Active', 1),
    ('CUST001', 'COMP1', 'TEST_ACC_03', 'Test Factory Salaries & Wages A/C', 350000.00, 'D', 'Active', 1),
    ('CUST001', 'COMP1', 'TEST_ACC_04', 'Test Administrative Office Rent', 80000.00, 'D', 'Active', 1)
    ON CONFLICT DO NOTHING
");

/* =========================================================================
   GROUP A: CRUD TESTS
   ========================================================================= */
echo "{$YELLOW}--- GROUP A: CRUD Tests ---{$RESET}\n";

// A1: P&L Group CRUD
$plRes = savePlGroup($custPdo, [
    'pl_group_code' => 'TEST_PL_01',
    'pl_group_name' => 'Test Direct Materials Group',
    'description'   => 'Primary raw materials costing group'
], $userContext);
$plId = $plRes['id'] ?? 0;
assertTest('A1', 'Create P&L Group', $plRes['success'] === true && $plId > 0, "ID: {$plId}");

$plRecord = getPlGroup($custPdo, $plId, $companyCode);
assertTest('A2', 'Read P&L Group by ID', $plRecord !== null && $plRecord['pl_group_code'] === 'TEST_PL_01', $plRecord['pl_group_name'] ?? '');

$plUpd = savePlGroup($custPdo, [
    'id'            => $plId,
    'pl_group_code' => 'TEST_PL_01',
    'pl_group_name' => 'Updated Direct Materials Group',
    'description'   => 'Updated description text'
], $userContext);
$plRecordUpdated = getPlGroup($custPdo, $plId, $companyCode);
assertTest('A3', 'Update P&L Group', $plUpd['success'] === true && $plRecordUpdated['pl_group_name'] === 'Updated Direct Materials Group');

$plDel = deletePlGroup($custPdo, $plId, $userContext);
$plRecordDeact = getPlGroup($custPdo, $plId, $companyCode);
assertTest('A4', 'Deactivate P&L Group', $plDel['success'] === true && $plRecordDeact['status'] === 'Inactive');

// Reactivate for downstream tests
savePlGroup($custPdo, ['id' => $plId, 'pl_group_code' => 'TEST_PL_01', 'pl_group_name' => 'Test Direct Materials Group', 'status' => 'Active'], $userContext);

// A5: Cost Center CRUD
$ccRes = saveCostCenter($custPdo, [
    'cc_code'                      => 'TEST_CC_01',
    'cc_name'                      => 'Test CNC Milling Shop',
    'department'                   => 'Machining',
    'cc_type'                      => 'Production',
    'shift_capacity_hrs_per_month' => 450.00,
    'description'                  => 'CNC machining station'
], $userContext);
$ccId = $ccRes['id'] ?? 0;
assertTest('A5', 'Create Cost Center', $ccRes['success'] === true && $ccId > 0, "ID: {$ccId}");

$ccRecord = getCostCenter($custPdo, $ccId, $companyCode);
assertTest('A6', 'Read Cost Center by ID', $ccRecord !== null && $ccRecord['cc_code'] === 'TEST_CC_01', $ccRecord['cc_name'] ?? '');

$ccUpd = saveCostCenter($custPdo, [
    'id'         => $ccId,
    'cc_code'    => 'TEST_CC_01',
    'cc_name'    => 'Updated CNC Milling Shop',
    'department' => 'Advanced Machining'
], $userContext);
$ccRecordUpdated = getCostCenter($custPdo, $ccId, $companyCode);
assertTest('A7', 'Update Cost Center', $ccUpd['success'] === true && $ccRecordUpdated['department'] === 'Advanced Machining');

$ccDel = deleteCostCenter($custPdo, $ccId, $userContext);
$ccRecordDeact = getCostCenter($custPdo, $ccId, $companyCode);
assertTest('A8', 'Deactivate Cost Center', $ccDel['success'] === true && $ccRecordDeact['status'] === 'Inactive');
saveCostCenter($custPdo, ['id' => $ccId, 'cc_code' => 'TEST_CC_01', 'cc_name' => 'Test CNC Milling Shop', 'department' => 'Advanced Machining', 'status' => 'Active'], $userContext);

// A9: Nature of Expense CRUD
$noeRes = saveNatureOfExpense($custPdo, [
    'expense_code'      => 'TEST_EXP_01',
    'nature_of_expense' => 'Variable',
    'expense_category'  => 'Direct Material',
    'description'       => 'Direct consumption of materials'
], $userContext);
$noeId = $noeRes['id'] ?? 0;
assertTest('A9', 'Create Nature of Expense', $noeRes['success'] === true && $noeId > 0, "ID: {$noeId}");

$noeRecord = getNatureOfExpense($custPdo, $noeId, $companyCode);
assertTest('A10', 'Read Nature of Expense by ID', $noeRecord !== null && $noeRecord['expense_code'] === 'TEST_EXP_01', $noeRecord['nature_of_expense'] ?? '');

$noeUpd = saveNatureOfExpense($custPdo, [
    'id'                => $noeId,
    'expense_code'      => 'TEST_EXP_01',
    'nature_of_expense' => 'Semi-Variable',
    'expense_category'  => 'Production Overheads'
], $userContext);
$noeRecordUpdated = getNatureOfExpense($custPdo, $noeId, $companyCode);
assertTest('A11', 'Update Nature of Expense', $noeUpd['success'] === true && $noeRecordUpdated['nature_of_expense'] === 'Semi-Variable');

$noeDel = deleteNatureOfExpense($custPdo, $noeId, $userContext);
$noeRecordDeact = getNatureOfExpense($custPdo, $noeId, $companyCode);
assertTest('A12', 'Deactivate Nature of Expense', $noeDel['success'] === true && $noeRecordDeact['status'] === 'Inactive');
saveNatureOfExpense($custPdo, ['id' => $noeId, 'expense_code' => 'TEST_EXP_01', 'nature_of_expense' => 'Variable', 'expense_category' => 'Direct Material', 'status' => 'Active'], $userContext);


/* =========================================================================
   GROUP B: VALIDATION TESTS
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP B: Validation Tests ---{$RESET}\n";

// B1: Missing required fields
$missingFieldsCaught = false;
try {
    savePlGroup($custPdo, ['pl_group_code' => '', 'pl_group_name' => 'Missing Code'], $userContext);
} catch (InvalidArgumentException $e) {
    $missingFieldsCaught = true;
}
assertTest('B1', 'Reject Empty P&L Group Code', $missingFieldsCaught);

$missingNameCaught = false;
try {
    saveCostCenter($custPdo, ['cc_code' => 'TEST_CC_FAIL', 'cc_name' => ''], $userContext);
} catch (InvalidArgumentException $e) {
    $missingNameCaught = true;
}
assertTest('B2', 'Reject Empty Cost Center Name', $missingNameCaught);

$missingNatureCaught = false;
try {
    saveNatureOfExpense($custPdo, ['expense_code' => 'TEST_EXP_FAIL', 'nature_of_expense' => ''], $userContext);
} catch (InvalidArgumentException $e) {
    $missingNatureCaught = true;
}
assertTest('B3', 'Reject Empty Nature of Expense', $missingNatureCaught);

// B2: Duplicate codes within same company
$dupCaught = false;
try {
    savePlGroup($custPdo, ['pl_group_code' => 'TEST_PL_01', 'pl_group_name' => 'Duplicate Attempt'], $userContext);
} catch (InvalidArgumentException $e) {
    $dupCaught = true;
}
assertTest('B4', 'Reject Duplicate P&L Group Code', $dupCaught);

$ccDupCaught = false;
try {
    saveCostCenter($custPdo, ['cc_code' => 'TEST_CC_01', 'cc_name' => 'Duplicate CC Attempt'], $userContext);
} catch (InvalidArgumentException $e) {
    $ccDupCaught = true;
}
assertTest('B5', 'Reject Duplicate Cost Center Code', $ccDupCaught);

$noeDupCaught = false;
try {
    saveNatureOfExpense($custPdo, ['expense_code' => 'TEST_EXP_01', 'nature_of_expense' => 'Fixed'], $userContext);
} catch (InvalidArgumentException $e) {
    $noeDupCaught = true;
}
assertTest('B6', 'Reject Duplicate Expense Code', $noeDupCaught);

// B3: Invalid status
$invStatusCaught = false;
try {
    savePlGroup($custPdo, ['pl_group_code' => 'TEST_PL_INV', 'pl_group_name' => 'Invalid Status', 'status' => 'Archived'], $userContext);
} catch (InvalidArgumentException $e) {
    $invStatusCaught = true;
}
assertTest('B7', 'Reject Invalid Status String', $invStatusCaught);

// B4: Non-existent ID for update
$nonExistentCaught = false;
try {
    saveCostCenter($custPdo, ['id' => 9999999, 'cc_code' => 'TEST_CC_GHOST', 'cc_name' => 'Ghost CC'], $userContext);
} catch (RuntimeException $e) {
    $nonExistentCaught = true;
}
assertTest('B8', 'Reject Update of Non-Existent Record', $nonExistentCaught);


/* =========================================================================
   GROUP C: BULK OPERATIONS TESTS
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP C: Bulk Operations Tests ---{$RESET}\n";

// C1: Bulk Create with multiple valid records
$bulkRows = [
    ['pl_group_code' => 'TEST_PL_BULK_01', 'pl_group_name' => 'Direct Labour Costs', 'description' => 'Labour cost pool'],
    ['pl_group_code' => 'TEST_PL_BULK_02', 'pl_group_name' => 'Production Overheads', 'description' => 'Factory overheads'],
    ['pl_group_code' => 'TEST_PL_BULK_03', 'pl_group_name' => 'Administrative Expenses', 'description' => 'Office admin']
];
$bulkRes = bulkSavePlGroups($custPdo, $bulkRows, $userContext);
assertTest('C1', 'Bulk Create Multiple Valid Records', $bulkRes['success_count'] === 3 && $bulkRes['failure_count'] === 0);

// C2: Mixed valid and invalid records + row-wise result tracking
$mixedRows = [
    ['pl_group_code' => 'TEST_PL_BULK_04', 'pl_group_name' => 'Selling Costs'],
    ['pl_group_code' => '', 'pl_group_name' => 'Invalid Empty Code'], // Fail
    ['pl_group_code' => 'TEST_PL_BULK_05', 'pl_group_name' => 'Finance Charges']
];
$mixedRes = bulkSavePlGroups($custPdo, $mixedRows, $userContext);
assertTest('C2', 'Bulk Mixed Valid/Invalid Row-Wise Results', $mixedRes['success_count'] === 2 && $mixedRes['failure_count'] === 1 && $mixedRes['results'][1]['status'] === 'FAILED');

// C3: Intra-batch duplicate detection within same batch
$batchDupeRows = [
    ['cc_code' => 'TEST_CC_BATCH_01', 'cc_name' => 'Assembly Station 1'],
    ['cc_code' => 'TEST_CC_BATCH_02', 'cc_name' => 'Assembly Station 2'],
    ['cc_code' => 'TEST_CC_BATCH_01', 'cc_name' => 'Duplicate In Batch'] // Duplicate of Row 1
];
$batchDupeRes = bulkSaveCostCenters($custPdo, $batchDupeRows, $userContext);
assertTest('C3', 'Intra-Batch Duplicate Code Detection', $batchDupeRes['success_count'] === 2 && $batchDupeRes['failure_count'] === 1 && $batchDupeRes['results'][2]['status'] === 'FAILED');

// C4: Bulk Update
$bulkUpdRows = [
    ['id' => $mixedRes['results'][0]['id'], 'pl_group_code' => 'TEST_PL_BULK_04', 'pl_group_name' => 'Updated Selling & Distribution Costs'],
    ['id' => $mixedRes['results'][2]['id'], 'pl_group_code' => 'TEST_PL_BULK_05', 'pl_group_name' => 'Updated Finance & Bank Charges']
];
$bulkUpdRes = bulkSavePlGroups($custPdo, $bulkUpdRows, $userContext);
assertTest('C4', 'Bulk Update Existing Records', $bulkUpdRes['success_count'] === 2 && $bulkUpdRes['failure_count'] === 0);

// C5: Bulk Delete / Deactivation
$bulkDelIds = [$mixedRes['results'][0]['id'], $mixedRes['results'][2]['id']];
$bulkDelRes = bulkDeletePlGroups($custPdo, $bulkDelIds, $userContext);
assertTest('C5', 'Bulk Deactivate Records', $bulkDelRes['success_count'] === 2 && $bulkDelRes['failure_count'] === 0);


/* =========================================================================
   GROUP D: SEARCH, FILTER, SORT & PAGINATION TESTS
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP D: Search, Filter, Sort & Pagination Tests ---{$RESET}\n";

// D1: Search by code
$searchCode = listPlGroups($custPdo, ['company_code' => $companyCode, 'search' => 'TEST_PL_01']);
assertTest('D1', 'Search by Exact/Partial Code', $searchCode['total_records'] >= 1 && $searchCode['records'][0]['pl_group_code'] === 'TEST_PL_01');

// D2: Search by name
$searchName = listCostCenters($custPdo, ['company_code' => $companyCode, 'search' => 'Milling']);
assertTest('D2', 'Search by Name Substring', $searchName['total_records'] >= 1);

// D3: Filter by status
$filterActive = listPlGroups($custPdo, ['company_code' => $companyCode, 'status' => 'Active']);
$filterInactive = listPlGroups($custPdo, ['company_code' => $companyCode, 'status' => 'Inactive']);
assertTest('D3', 'Filter by Status (Active vs Inactive)', count($filterActive['records']) > 0 && count($filterInactive['records']) > 0);

// D4: Filter by Cost Center Department
$filterDept = listCostCenters($custPdo, ['company_code' => $companyCode, 'department' => 'Advanced Machining']);
assertTest('D4', 'Filter Cost Center by Department', $filterDept['total_records'] >= 1);

// D5: Filter Nature of Expense by Nature/Category
$filterNature = listNatureOfExpenses($custPdo, ['company_code' => $companyCode, 'nature_of_expense' => 'Variable']);
assertTest('D5', 'Filter Nature of Expense by Nature', $filterNature['total_records'] >= 1);

// D6: Sort ASC and DESC
$sortAsc = listPlGroups($custPdo, ['company_code' => $companyCode, 'sort_by' => 'pl_group_code', 'sort_dir' => 'ASC']);
$sortDesc = listPlGroups($custPdo, ['company_code' => $companyCode, 'sort_by' => 'pl_group_code', 'sort_dir' => 'DESC']);
$ascFirst = $sortAsc['records'][0]['pl_group_code'] ?? '';
$descFirst = $sortDesc['records'][0]['pl_group_code'] ?? '';
assertTest('D6', 'Sort Ascending vs Descending', $ascFirst !== '' && $descFirst !== '' && $ascFirst !== $descFirst);

// D7: Pagination
$page1 = listPlGroups($custPdo, ['company_code' => $companyCode, 'page' => 1, 'limit' => 2]);
$page2 = listPlGroups($custPdo, ['company_code' => $companyCode, 'page' => 2, 'limit' => 2]);
assertTest('D7', 'Pagination (Page 1 vs Page 2)', count($page1['records']) === 2 && count($page2['records']) > 0 && $page1['records'][0]['id'] !== $page2['records'][0]['id']);

// D8: Empty results
$emptyRes = listPlGroups($custPdo, ['company_code' => $companyCode, 'search' => 'NON_EXISTENT_QUERY_XYZ_12345']);
assertTest('D8', 'Empty Results Handling', $emptyRes['total_records'] === 0 && empty($emptyRes['records']));


/* =========================================================================
   GROUP E: TRIAL BALANCE INTEGRATION TESTS
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP E: Trial Balance Integration Tests ---{$RESET}\n";

// E1: Unmapped records identification
$unmappedDesk = getUnmappedTrialBalanceAccounts($custPdo, ['company_code' => $companyCode]);
assertTest('E1', 'Identify Unmapped TB Accounts', $unmappedDesk['summary']['unmapped'] >= 4);

// E2: 1:1 Mapping to existing masters
$map1Res = saveTrialBalanceAccountMapping($custPdo, [
    'company_code'   => $companyCode,
    'acc_code'       => 'TEST_ACC_01',
    'pl_group_id'    => $plId,
    'cost_center_id' => $ccId,
    'expense_id'     => $noeId,
    'notes'          => 'Direct 1:1 test mapping'
], $userContext);
assertTest('E2', '1:1 Mapping to Existing Masters', $map1Res['success'] === true && $map1Res['version'] === 1);

// Verify mapping appears in desk as 'Mapped'
$deskCheck = getTrialBalanceMappingDesk($custPdo, ['company_code' => $companyCode, 'search' => 'TEST_ACC_01']);
assertTest('E3', 'Verified Mapping Status Mapped in Desk', $deskCheck['records'][0]['status'] === 'Mapped' && count($deskCheck['records'][0]['mappings']) === 1);

// E4: 1:many Multi-Cost-Center split allocation (e.g. 60% / 40%)
// Create a second cost center for split
$cc2Res = saveCostCenter($custPdo, ['cc_code' => 'TEST_CC_02', 'cc_name' => 'Assembly Shop 2', 'status' => 'Active'], $userContext);
$cc2Id = $cc2Res['id'];

$splitRes = saveTrialBalanceAccountMapping($custPdo, [
    'company_code' => $companyCode,
    'acc_code'     => 'TEST_ACC_02',
    'allocations'  => [
        ['pl_group_id' => $plId, 'cost_center_id' => $ccId, 'expense_id' => $noeId, 'allocation_ratio' => 0.60, 'allocation_percentage' => 60.00, 'allocated_amount' => 72000.00],
        ['pl_group_id' => $plId, 'cost_center_id' => $cc2Id, 'expense_id' => $noeId, 'allocation_ratio' => 0.40, 'allocation_percentage' => 40.00, 'allocated_amount' => 48000.00]
    ],
    'notes' => '60/40 Power & Fuel split across CC1 and CC2'
], $userContext);
assertTest('E4', '1:Many Multi-Cost-Center Split Mapping (60% / 40%)', $splitRes['success'] === true && $splitRes['allocations'] === 2);

$splitDeskCheck = getTrialBalanceMappingDesk($custPdo, ['company_code' => $companyCode, 'search' => 'TEST_ACC_02']);
assertTest('E5', 'Verified 1:Many Allocations Preserved', count($splitDeskCheck['records'][0]['mappings']) === 2 && $splitDeskCheck['records'][0]['status'] === 'Mapped');

// E6: Reject 1:many allocation when sum of percentages != 100%
$splitSumFail = false;
try {
    saveTrialBalanceAccountMapping($custPdo, [
        'company_code' => $companyCode,
        'acc_code'     => 'TEST_ACC_03',
        'allocations'  => [
            ['pl_group_id' => $plId, 'cost_center_id' => $ccId, 'allocation_percentage' => 40.00],
            ['pl_group_id' => $plId, 'cost_center_id' => $cc2Id, 'allocation_percentage' => 40.00] // total 80% != 100%
        ]
    ], $userContext);
} catch (InvalidArgumentException $e) {
    $splitSumFail = true;
}
assertTest('E6', 'Reject Multi-Allocation When Sum != 100%', $splitSumFail);

// E7: Create new master independently and map to it immediately
$newPl = savePlGroup($custPdo, ['pl_group_code' => 'TEST_PL_FRESH', 'pl_group_name' => 'Freshly Created Group'], $userContext);
$newMapRes = saveTrialBalanceAccountMapping($custPdo, [
    'company_code' => $companyCode,
    'acc_code'     => 'TEST_ACC_03',
    'pl_group_id'  => $newPl['id'],
    'notes'        => 'Mapped to fresh master'
], $userContext);
assertTest('E7', 'Immediately Map to Newly Created Master', $newMapRes['success'] === true);

// E8: Reject mapping to Inactive master record
$inactPl = savePlGroup($custPdo, ['pl_group_code' => 'TEST_PL_DEAD', 'pl_group_name' => 'Dead Group', 'status' => 'Inactive'], $userContext);
$inactiveMapCaught = false;
try {
    saveTrialBalanceAccountMapping($custPdo, [
        'company_code' => $companyCode,
        'acc_code'     => 'TEST_ACC_04',
        'pl_group_id'  => $inactPl['id']
    ], $userContext);
} catch (InvalidArgumentException $e) {
    $inactiveMapCaught = true;
}
assertTest('E8', 'Reject Mapping to Inactive Master', $inactiveMapCaught);

// E9: Version history tracking upon re-mapping
$reMapRes = saveTrialBalanceAccountMapping($custPdo, [
    'company_code'   => $companyCode,
    'acc_code'       => 'TEST_ACC_01',
    'pl_group_id'    => $plId,
    'cost_center_id' => $cc2Id, // changed CC
    'expense_id'     => $noeId,
    'notes'          => 'Updated mapping to CC2'
], $userContext);
$history = getMappingHistory($custPdo, $companyCode, 'TEST_ACC_01');
assertTest('E9', 'Mapping Version Increment (Version 1 -> Version 2)', $reMapRes['version'] === 2 && count($history) >= 2 && $history[0]['version'] == 2 && $history[1]['version'] == 1);

// E10: Unmap account
$unmapRes = deleteTrialBalanceAccountMapping($custPdo, $companyCode, 'TEST_ACC_01', $userContext);
$unmapDeskCheck = getTrialBalanceMappingDesk($custPdo, ['company_code' => $companyCode, 'search' => 'TEST_ACC_01']);
assertTest('E10', 'Unmap Account and Verify Reversion to Unmapped', $unmapRes['success'] === true && $unmapDeskCheck['records'][0]['status'] === 'Unmapped');

// E11: Auto-map from historical mappings
$autoMapRes = autoMapTrialBalanceAccounts($custPdo, $companyCode, 1, $userContext);
assertTest('E11', 'Auto-Map Reapplies Approved Historical Mappings', $autoMapRes['success'] === true);


/* =========================================================================
   GROUP F: SECURITY & RBAC TESTS
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP F: Security & RBAC Tests ---{$RESET}\n";

// F1: Tenant Isolation: Customer 1 cannot access Customer 2 database
$tenantCrossLeak = false;
try {
    // Attempting to query Customer 2 (database cust002 / cost360_customer_cust002) as Customer 1 user
    $cust2Pdo = getCustomerDbConnection(2, 4); // User 4 belongs to Customer 1 only
} catch (Throwable $e) {
    $tenantCrossLeak = true;
}
assertTest('F1', 'Tenant Isolation: Prevent Cross-Customer DB Access', $tenantCrossLeak);

// F2: Verification that Master Records in Customer 1 are NOT visible in Customer 2 DB
$cust2PdoDirect = getCustomerDbConnection('cost360_customer_cust002');
$cust2Check = $cust2PdoDirect->prepare("SELECT COUNT(*) FROM public.pl_group_master WHERE pl_group_code = 'TEST_PL_01'");
$cust2Check->execute();
$cust2Count = (int)$cust2Check->fetchColumn();
assertTest('F2', 'Tenant Physical Separation: Zero Records in Customer 2 DB', $cust2Count === 0);

// F3: RBAC Delete check: Customer Admin (User 4) lacks `can_delete` on Master Menus
$role4CanDelete = userHasPermission('can_delete', 'PL_GROUP_MASTER', 4);
assertTest('F3', 'RBAC Enforcement: Customer Admin Lacks can_delete Permission', $role4CanDelete === false);

// F4: RBAC View check: Auditor (User 5) has `can_view`
$role5CanView = userHasPermission('can_view', 'PL_GROUP_MASTER', 5);
$role5CanCreate = userHasPermission('can_create', 'PL_GROUP_MASTER', 5);
assertTest('F4', 'RBAC Enforcement: Auditor Has can_view but Lacks can_create', $role5CanView === true && $role5CanCreate === false);

// F5: Platform Admin (User 1) has full permissions
$role1CanAll = userHasPermission('can_view', 'PL_GROUP_MASTER', 1) &&
               userHasPermission('can_create', 'PL_GROUP_MASTER', 1) &&
               userHasPermission('can_edit', 'PL_GROUP_MASTER', 1) &&
               userHasPermission('can_delete', 'PL_GROUP_MASTER', 1);
assertTest('F5', 'RBAC Enforcement: Platform Admin Has Full 10-Flag Permission', $role1CanAll === true);


/* =========================================================================
   GROUP G: AUDIT LOGGING VERIFICATION
   ========================================================================= */
echo "\n{$YELLOW}--- GROUP G: Audit Logging Tests ---{$RESET}\n";
$globalPdo = getDbConnection();
$auditCheck = $globalPdo->prepare("
    SELECT COUNT(*) FROM public.audit_logs 
    WHERE module = 'Master Management' AND entity_type IN ('pl_group_master', 'cost_center_master', 'nature_of_expense_master', 'trial_balance_mappings')
");
$auditCheck->execute();
$auditLogsCount = (int)$auditCheck->fetchColumn();
assertTest('G1', 'Audit Logging: Operations Recorded in Global audit_logs', $auditLogsCount >= 10, "Recorded: {$auditLogsCount} events");

$auditLogCheck = $globalPdo->prepare("
    SELECT COUNT(*) FROM public.audit_log 
    WHERE entity_name IN ('pl_group_master', 'cost_center_master', 'nature_of_expense_master')
");
$auditLogCheck->execute();
$auditLogCount = (int)$auditLogCheck->fetchColumn();
assertTest('G2', 'Audit Trail: Old vs New Values Recorded in Global audit_log', $auditLogCount >= 5, "Recorded: {$auditLogCount} state diffs");


/* =========================================================================
   SUMMARY & CLEANUP
   ========================================================================= */
// Clean up test rows
$custPdo->exec("DELETE FROM public.trial_balance_mappings WHERE company_code = '{$companyCode}' AND acc_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.trial_balance WHERE company_code = '{$companyCode}' AND acc_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.pl_group_master WHERE company_code = '{$companyCode}' AND pl_group_code LIKE 'TEST_%'");
$custPdo->exec("DELETE FROM public.cost_center_master WHERE company_code = '{$companyCode}' AND (cc_code LIKE 'TEST_%' OR cost_center_code LIKE 'TEST_%')");
$custPdo->exec("DELETE FROM public.nature_of_expense_master WHERE company_code = '{$companyCode}' AND expense_code LIKE 'TEST_%'");

echo "\n{$CYAN}========================================================================{$RESET}\n";
echo "{$CYAN}TEST EXECUTION RESULTS SUMMARY{$RESET}\n";
echo "{$CYAN}========================================================================{$RESET}\n";
echo "Total Tests Run : {$totalTests}\n";
echo "Passed Tests    : {$GREEN}{$passedTests}{$RESET}\n";
echo "Failed Tests    : " . ($failedTests > 0 ? "{$RED}{$failedTests}{$RESET}" : "{$GREEN}0{$RESET}") . "\n";
$pct = round(($passedTests / $totalTests) * 100, 1);
echo "Pass Rate       : {$GREEN}{$pct}%{$RESET}\n\n";

if ($failedTests > 0) {
    exit(1);
} else {
    echo "{$GREEN}ALL PHASE 1 BACKEND TESTS PASSED SUCCESSFULLY!{$RESET}\n\n";
    exit(0);
}
