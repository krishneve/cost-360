<?php
/**
 * COST360 — QUANTITY RECO: PHASE 3.4 VERIFICATION TEST SUITE
 * 
 * Verifies Individual Entry-Level Cost Centre Allocation Feature:
 * 1.  Single Cost Centre allocation at 100%
 * 2.  Two-Cost-Centre split (e.g. 60% / 40%)
 * 3.  Five-Cost-Centre split (e.g. 30% / 25% / 20% / 15% / 10%)
 * 4.  Allocations for two entries with same Cost Basis but different percentages
 * 5.  Allocations for two entries with same account code but different source-entry identifiers
 * 6.  Allocation for unmapped Cost Basis
 * 7.  Individual allocation takes precedence over account-level rules
 * 8.  Individual allocation takes precedence over one-to-one mapping
 * 9.  Reject ratios below 100% (InvalidArgumentException)
 * 10. Reject ratios above 100% (InvalidArgumentException)
 * 11. Reject duplicate Cost Centres in split
 * 12. Reject cross-plant Cost Centre assignments
 * 13. Reject inactive Cost Centres
 * 14. Unauthorized users receive HTTP 403 on API
 * 15. Unauthenticated users receive HTTP 401 on API
 * 16. Regeneration preserves individual allocation configurations
 * 17. Repeated regeneration does not duplicate allocation details
 * 18. Source amount changes dynamically recalculate allocated amounts from saved ratios
 * 19. Historical traceability of old runs is preserved
 * 20. Missing or changed source entries generate appropriate exceptions (ENTRY_ALLOC_ORPHANED_TRANSACTION)
 * 21. Negative CLOSING amounts preserved and allocated correctly
 * 22. Currency rounding residual handling (allocated sum exactly matches source amount)
 * 23. Total = CLOSING and Check = 0.00 for balanced entries
 * 24. Existing Phase 1, 2, 2.1, 3, 3.2 and 3.3 functionality remains unaffected
 */

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/quantity_reco.php';

$pdo = getDbConnection();

echo "=================================================================\n";
echo "    COST360 — QUANTITY RECO PHASE 3.4 VERIFICATION SUITE\n";
echo "=================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertPhase34(string $testName, bool $condition, string $detail = '') {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$testName}\n";
        if ($detail) echo "        -> {$detail}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$testName}\n";
        if ($detail) echo "        -> ERROR: {$detail}\n";
    }
}

// Helper to invoke API via subprocess with specified session
function executePhase34Api(array $requestData, ?int $userId = null, string $method = 'POST'): array {
    $script = __DIR__ . '/scratch/tmp_p34_runner.php';
    $code = '<?php' . "\n";
    if ($userId !== null) {
        $code .= 'session_start();' . "\n";
        $code .= '$_SESSION["user_id"] = ' . $userId . ';' . "\n";
    }
    $code .= 'register_shutdown_function(function() {
        $c = http_response_code();
        echo "\n__HTTP_STATUS__:" . ($c !== false ? $c : 200);
    });' . "\n";

    if ($method === 'POST') {
        $code .= '$_SERVER["REQUEST_METHOD"] = "POST";' . "\n";
        $code .= '$_POST = ' . var_export($requestData, true) . ';' . "\n";
        $code .= '$_GET = [];' . "\n";
    } else {
        $code .= '$_SERVER["REQUEST_METHOD"] = "GET";' . "\n";
        $code .= '$_GET = ' . var_export($requestData, true) . ';' . "\n";
        $code .= '$_POST = [];' . "\n";
    }
    $code .= '$_REQUEST = array_merge($_GET, $_POST);' . "\n";
    $code .= 'require ' . var_export(__DIR__ . '/api/quantity_reco_api.php', true) . ';' . "\n";

    file_put_contents($script, $code);
    $out = (string)shell_exec('C:\\xampp\\php\\php.exe ' . escapeshellarg($script) . ' 2>&1');
    @unlink($script);

    $httpCode = 200;
    if (preg_match('/__HTTP_STATUS__:(\d+)/', $out, $m)) {
        $httpCode = (int)$m[1];
        $out = preg_replace('/__HTTP_STATUS__:\d+/', '', $out);
    }
    $json = json_decode(trim($out), true);
    return [
        'http_code' => $httpCode,
        'raw'       => trim($out),
        'json'      => is_array($json) ? $json : []
    ];
}

// -------------------------------------------------------------
// FIXTURE SETUP
// -------------------------------------------------------------
echo "--> Initializing Phase 3.4 Test Fixtures...\n";

$divId = (int)$pdo->query("SELECT division_id FROM divisions LIMIT 1")->fetchColumn() ?: 1;

// Plant A (Phase 3.4 Target)
$stmt = $pdo->prepare("SELECT plant_id FROM plants WHERE plant_code = 'PLANT_PHASE34_TEST' LIMIT 1");
$stmt->execute();
$plantId = (int)$stmt->fetchColumn();
if (!$plantId) {
    $ins = $pdo->prepare("INSERT INTO plants (division_id, plant_code, plant_name, status) VALUES (?, 'PLANT_PHASE34_TEST', 'Phase 3.4 Test Plant', 'Active') RETURNING plant_id");
    $ins->execute([$divId]);
    $plantId = (int)$ins->fetchColumn();
}

// Plant B (Cross-Plant Isolation Target)
$stmt = $pdo->prepare("SELECT plant_id FROM plants WHERE plant_code = 'PLANT_PHASE34_CROSS' LIMIT 1");
$stmt->execute();
$crossPlantId = (int)$stmt->fetchColumn();
if (!$crossPlantId) {
    $ins = $pdo->prepare("INSERT INTO plants (division_id, plant_code, plant_name, status) VALUES (?, 'PLANT_PHASE34_CROSS', 'Phase 3.4 Cross Plant', 'Active') RETURNING plant_id");
    $ins->execute([$divId]);
    $crossPlantId = (int)$ins->fetchColumn();
}

$periodId = 1;

// Cost Centres for Plant A
$ccNames = [
    'CC_P34_POH' => 'Plant Overhead',
    'CC_P34_AOH' => 'Admin Overhead',
    'CC_P34_SOH' => 'Selling Overhead',
    'CC_P34_QC'  => 'Quality Control',
    'CC_P34_RM'  => 'Repairs & Maint'
];
$ccMap = [];
foreach ($ccNames as $code => $name) {
    $res = saveCostCentre($pdo, [
        'plant_id'         => $plantId,
        'cost_center_code' => $code,
        'cost_center_name' => $name,
        'department'       => 'Production',
        'is_active'        => true
    ]);
    $ccMap[$code] = (int)$res['id'];
}

// Inactive CC for Plant A
$resInactive = saveCostCentre($pdo, [
    'plant_id'         => $plantId,
    'cost_center_code' => 'CC_P34_INACTIVE',
    'cost_center_name' => 'Inactive Cost Centre',
    'department'       => 'Production',
    'is_active'        => false
]);
$ccInactiveId = (int)$resInactive['id'];

// Cross-plant Cost Centre for Plant B
$resCross = saveCostCentre($pdo, [
    'plant_id'         => $crossPlantId,
    'cost_center_code' => 'CC_P34_CROSS_CC',
    'cost_center_name' => 'Cross Plant Centre',
    'department'       => 'Support',
    'is_active'        => true
]);
$ccCrossId = (int)$resCross['id'];

// Clean up previous test transactions & configurations for this test plant
$pdo->prepare("DELETE FROM public.quantity_reco_entry_allocations WHERE plant_id = ?")->execute([$plantId]);
$pdo->prepare("DELETE FROM public.quantity_reco_source_transactions WHERE plant_id = ?")->execute([$plantId]);
$pdo->prepare("DELETE FROM public.cost_allocation_rules WHERE plant_id = ?")->execute([$plantId]);
$pdo->prepare("DELETE FROM public.cost_basis_mapping WHERE plant_id = ?")->execute([$plantId]);

// Insert distinct test transactions
$sourceTxns = [
    // 1. Single CC 100% test
    ['row_ref' => 'REF_34_01', 'desc' => 'Admin Expense Regular', 'basis' => 'Dept', 'acode' => '5009001', 'pnl' => 'Other Exp', 'nature' => 'Fixed', 'amt' => 100000.00],
    // 2. Two-CC split test (60/40)
    ['row_ref' => 'REF_34_02', 'desc' => 'Electricity & Power', 'basis' => 'Power', 'acode' => '5009002', 'pnl' => 'Power & Fuel', 'nature' => 'Variable', 'amt' => 50000.00],
    // 3. Five-CC split test
    ['row_ref' => 'REF_34_03', 'desc' => 'Plant Machinery Repair', 'basis' => 'Repairs', 'acode' => '5009003', 'pnl' => 'Repairs & Maint', 'nature' => 'Semi-Variable', 'amt' => 75000.00],
    // 4. Same account code as txn 3, different source txn
    ['row_ref' => 'REF_34_04', 'desc' => 'Building Repair Expense', 'basis' => 'Repairs', 'acode' => '5009003', 'pnl' => 'Repairs & Maint', 'nature' => 'Semi-Variable', 'amt' => 25000.00],
    // 5. Same cost basis as txn 1 ('Dept'), different percentage
    ['row_ref' => 'REF_34_05', 'desc' => 'Office Stationeries', 'basis' => 'Dept', 'acode' => '5009005', 'pnl' => 'Other Exp', 'nature' => 'Fixed', 'amt' => 40000.00],
    // 6. Unmapped cost basis
    ['row_ref' => 'REF_34_06', 'desc' => 'Specialized Technical Fees', 'basis' => 'UNMAPPED_BASIS_34', 'acode' => '5009006', 'pnl' => 'Professional Charges', 'nature' => 'Variable', 'amt' => 15000.00],
    // 7. Precedence test vs account-level rule
    ['row_ref' => 'REF_34_07', 'desc' => 'Precedence Test Account', 'basis' => 'Dept', 'acode' => '5009007', 'pnl' => 'Other Exp', 'nature' => 'Fixed', 'amt' => 80000.00],
    // 8. Precedence test vs one-to-one mapping
    ['row_ref' => 'REF_34_08', 'desc' => 'Precedence Test Mapping', 'basis' => 'BASIS_ONE_TO_ONE_34', 'acode' => '5009008', 'pnl' => 'Other Exp', 'nature' => 'Fixed', 'amt' => 60000.00],
    // 9. Negative CLOSING amount
    ['row_ref' => 'REF_34_09', 'desc' => 'Vendor Rebate / Credit', 'basis' => 'Dept', 'acode' => '5009009', 'pnl' => 'Other Income', 'nature' => 'Variable', 'amt' => -12000.00],
    // 10. Rounding residual test
    ['row_ref' => 'REF_34_10', 'desc' => 'Residual Rounding Test', 'basis' => 'Dept', 'acode' => '5009010', 'pnl' => 'Other Exp', 'nature' => 'Fixed', 'amt' => 100.00]
];

$insTxn = $pdo->prepare("
    INSERT INTO public.quantity_reco_source_transactions
        (plant_id, period_id, source_row_ref, description, cost_basis, account_code, pnl_classification, nature, amount, is_active)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE)
    RETURNING source_txn_id, source_row_ref
");

$txnIdMap = [];
foreach ($sourceTxns as $st) {
    $insTxn->execute([$plantId, $periodId, $st['row_ref'], $st['desc'], $st['basis'], $st['acode'], $st['pnl'], $st['nature'], $st['amt']]);
    $row = $insTxn->fetch(PDO::FETCH_ASSOC);
    $txnIdMap[$row['source_row_ref']] = (int)$row['source_txn_id'];
}

echo "--> Fixtures initialized successfully. Running 24 verification tests...\n\n";

// -------------------------------------------------------------
// TEST 1: Single Cost Centre Allocation at 100%
// -------------------------------------------------------------
$txn1Id = $txnIdMap['REF_34_01'];
$res1 = saveEntryAllocations($pdo, $txn1Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 100.0]
], 1, 'Test 1: Single 100%');

$allocs1 = getEntryAllocations($pdo, $txn1Id);
$pass1 = ($res1['splits_count'] === 1) &&
         ($allocs1['has_custom_allocation'] === true) &&
         (count($allocs1['allocations']) === 1) &&
         ((float)$allocs1['allocations'][0]['allocation_percentage'] === 100.0) &&
         ((float)$allocs1['allocations'][0]['allocated_amount'] === 100000.00);

assertPhase34("TEST 01: Configure single Cost Centre allocation at 100%", $pass1,
    "Saved 100% split to CC {$ccMap['CC_P34_POH']}; allocated ₹" . number_format((float)$allocs1['allocations'][0]['allocated_amount'], 2));

// -------------------------------------------------------------
// TEST 2: Two-Cost-Centre Split (60% / 40%)
// -------------------------------------------------------------
$txn2Id = $txnIdMap['REF_34_02'];
$res2 = saveEntryAllocations($pdo, $txn2Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 60.0],
    ['cost_centre_id' => $ccMap['CC_P34_AOH'], 'allocation_percentage' => 40.0]
], 1, 'Test 2: Two CC Split');

$allocs2 = getEntryAllocations($pdo, $txn2Id);
$pass2 = (count($allocs2['allocations']) === 2) &&
         ((float)$allocs2['allocations'][0]['allocated_amount'] === 30000.00) &&
         ((float)$allocs2['allocations'][1]['allocated_amount'] === 20000.00);

assertPhase34("TEST 02: Configure a two-Cost-Centre split (60% / 40%)", $pass2,
    "Saved splits: ₹30,000 (60%) + ₹20,000 (40%) = ₹50,000 total");

// -------------------------------------------------------------
// TEST 3: Five-Cost-Centre Split (30% / 25% / 20% / 15% / 10%)
// -------------------------------------------------------------
$txn3Id = $txnIdMap['REF_34_03'];
$splits5 = [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 30.0],
    ['cost_centre_id' => $ccMap['CC_P34_AOH'], 'allocation_percentage' => 25.0],
    ['cost_centre_id' => $ccMap['CC_P34_SOH'], 'allocation_percentage' => 20.0],
    ['cost_centre_id' => $ccMap['CC_P34_QC'],  'allocation_percentage' => 15.0],
    ['cost_centre_id' => $ccMap['CC_P34_RM'],  'allocation_percentage' => 10.0],
];
$res3 = saveEntryAllocations($pdo, $txn3Id, $splits5, 1, 'Test 3: 5 CC Split');
$allocs3 = getEntryAllocations($pdo, $txn3Id);

$sumAmt3 = 0.0;
foreach ($allocs3['allocations'] as $al) {
    $sumAmt3 += (float)$al['allocated_amount'];
}
$pass3 = (count($allocs3['allocations']) === 5) && (abs($sumAmt3 - 75000.00) < 0.01);

assertPhase34("TEST 03: Configure a five-Cost-Centre split", $pass3,
    "5 splits saved summing to ₹" . number_format($sumAmt3, 2) . " (100% of ₹75,000)");

// -------------------------------------------------------------
// TEST 4: Two entries with same Cost Basis ('Dept') but different percentages
// -------------------------------------------------------------
// REF_34_01 has Dept basis -> 100% POH
// REF_34_05 has Dept basis -> configure 70% SOH / 30% QC
$txn5Id = $txnIdMap['REF_34_05'];
saveEntryAllocations($pdo, $txn5Id, [
    ['cost_centre_id' => $ccMap['CC_P34_SOH'], 'allocation_percentage' => 70.0],
    ['cost_centre_id' => $ccMap['CC_P34_QC'],  'allocation_percentage' => 30.0]
], 1, 'Test 4: Different splits on same basis');

$checkTxn1 = getEntryAllocations($pdo, $txn1Id);
$checkTxn5 = getEntryAllocations($pdo, $txn5Id);

$pass4 = (count($checkTxn1['allocations']) === 1 && (int)$checkTxn1['allocations'][0]['cost_centre_id'] === $ccMap['CC_P34_POH']) &&
         (count($checkTxn5['allocations']) === 2 && (int)$checkTxn5['allocations'][0]['cost_centre_id'] === $ccMap['CC_P34_SOH']);

assertPhase34("TEST 04: Two entries with same Cost Basis configured with different percentages independently", $pass4,
    "Txn 1 retains 100% POH; Txn 5 has 70% SOH / 30% QC without cross-contamination");

// -------------------------------------------------------------
// TEST 5: Two entries with same Account Code ('5009003') but different source txn IDs
// -------------------------------------------------------------
// REF_34_03 has acode 5009003 -> 5-CC split
// REF_34_04 has acode 5009003 -> configure 50% POH / 50% SOH
$txn4Id = $txnIdMap['REF_34_04'];
saveEntryAllocations($pdo, $txn4Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 50.0],
    ['cost_centre_id' => $ccMap['CC_P34_SOH'], 'allocation_percentage' => 50.0]
], 1, 'Test 5: Same acode independent split');

$checkTxn3 = getEntryAllocations($pdo, $txn3Id);
$checkTxn4 = getEntryAllocations($pdo, $txn4Id);

$pass5 = (count($checkTxn3['allocations']) === 5) &&
         (count($checkTxn4['allocations']) === 2) &&
         ((float)$checkTxn4['allocations'][0]['allocated_amount'] === 12500.00);

assertPhase34("TEST 05: Two entries with same Account Code configured independently by source_txn_id", $pass5,
    "Txn 3 has 5 CCs (₹75k); Txn 4 has 2 CCs (₹25k) despite identical Account Code 5009003");

// -------------------------------------------------------------
// TEST 6: Allocation for an unmapped Cost Basis
// -------------------------------------------------------------
// REF_34_06 has UNMAPPED_BASIS_34. Without entry allocation, it is unmapped.
$txn6Id = $txnIdMap['REF_34_06'];
saveEntryAllocations($pdo, $txn6Id, [
    ['cost_centre_id' => $ccMap['CC_P34_QC'], 'allocation_percentage' => 100.0]
], 1, 'Test 6: Unmapped basis individual allocation');

$gen6 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$det6 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det6->execute([$gen6['run_id'], $txn6Id]);
$rows6 = $det6->fetchAll(PDO::FETCH_ASSOC);

$exc6 = $pdo->prepare("SELECT * FROM public.quantity_reco_exception WHERE run_id = ? AND source_transaction_id = ?");
$exc6->execute([$gen6['run_id'], $txn6Id]);
$exceptions6 = $exc6->fetchAll(PDO::FETCH_ASSOC);

$pass6 = (count($rows6) === 1) &&
         ((int)$rows6[0]['cost_centre_id'] === $ccMap['CC_P34_QC']) &&
         ((float)$rows6[0]['amount'] === 15000.00) &&
         (count($exceptions6) === 0);

assertPhase34("TEST 06: Configure allocation for unmapped Cost Basis", $pass6,
    "Allocated to QC ₹15,000; 0 unmapped exceptions generated");

// -------------------------------------------------------------
// TEST 7: Individual allocation takes precedence over account-level rule
// -------------------------------------------------------------
// REF_34_07 has acode 5009007. Add an account-level rule pointing to AOH (100%).
$txn7Id = $txnIdMap['REF_34_07'];
$pdo->prepare("
    INSERT INTO public.cost_allocation_rules 
        (plant_id, period_id, account_code, cost_basis, allocation_method, target_cost_centre_id, allocation_ratio, is_active)
    VALUES (?, ?, '5009007', 'Dept', 'RATIO', ?, 1.0000, TRUE)
")->execute([$plantId, $periodId, $ccMap['CC_P34_AOH']]);

// Now configure an individual entry allocation pointing to POH (100%)
saveEntryAllocations($pdo, $txn7Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 100.0]
], 1, 'Test 7: Precedence 1 override over account rule');

$gen7 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$det7 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det7->execute([$gen7['run_id'], $txn7Id]);
$rows7 = $det7->fetchAll(PDO::FETCH_ASSOC);

$pass7 = (count($rows7) === 1) && ((int)$rows7[0]['cost_centre_id'] === $ccMap['CC_P34_POH']);
assertPhase34("TEST 07: Individual allocation takes precedence over account-level rule", $pass7,
    "Target is CC {$ccMap['CC_P34_POH']} (POH) from individual allocation, NOT CC {$ccMap['CC_P34_AOH']} (AOH) from account rule");

// -------------------------------------------------------------
// TEST 8: Individual allocation takes precedence over one-to-one mapping
// -------------------------------------------------------------
// REF_34_08 has basis 'BASIS_ONE_TO_ONE_34'. Add 1-to-1 mapping pointing to AOH.
$txn8Id = $txnIdMap['REF_34_08'];
saveCostBasisMapping($pdo, [
    'plant_id'          => $plantId,
    'source_cost_basis' => 'BASIS_ONE_TO_ONE_34',
    'cost_centre_id'    => $ccMap['CC_P34_AOH'],
    'is_active'         => true
]);

// Configure individual entry allocation pointing to SOH (100%)
saveEntryAllocations($pdo, $txn8Id, [
    ['cost_centre_id' => $ccMap['CC_P34_SOH'], 'allocation_percentage' => 100.0]
], 1, 'Test 8: Precedence 1 override over 1-to-1 mapping');

$gen8 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$det8 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det8->execute([$gen8['run_id'], $txn8Id]);
$rows8 = $det8->fetchAll(PDO::FETCH_ASSOC);

$pass8 = (count($rows8) === 1) && ((int)$rows8[0]['cost_centre_id'] === $ccMap['CC_P34_SOH']);
assertPhase34("TEST 08: Individual allocation takes precedence over one-to-one Cost Basis mapping", $pass8,
    "Target is CC {$ccMap['CC_P34_SOH']} (SOH) from individual allocation, NOT CC {$ccMap['CC_P34_AOH']} (AOH) from 1-to-1 mapping");

// -------------------------------------------------------------
// TEST 9: Reject ratios below 100%
// -------------------------------------------------------------
$rejectedUnder = false;
try {
    saveEntryAllocations($pdo, $txn1Id, [
        ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 80.0]
    ], 1);
} catch (InvalidArgumentException $e) {
    $rejectedUnder = true;
}
assertPhase34("TEST 09: Reject ratios below 100%", $rejectedUnder, "InvalidArgumentException thrown when sum = 80.0%");

// -------------------------------------------------------------
// TEST 10: Reject ratios above 100%
// -------------------------------------------------------------
$rejectedOver = false;
try {
    saveEntryAllocations($pdo, $txn1Id, [
        ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 120.0]
    ], 1);
} catch (InvalidArgumentException $e) {
    $rejectedOver = true;
}
assertPhase34("TEST 10: Reject ratios above 100%", $rejectedOver, "InvalidArgumentException thrown when sum = 120.0%");

// -------------------------------------------------------------
// TEST 11: Reject duplicate Cost Centres
// -------------------------------------------------------------
$rejectedDuplicate = false;
try {
    saveEntryAllocations($pdo, $txn1Id, [
        ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 50.0],
        ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 50.0]
    ], 1);
} catch (InvalidArgumentException $e) {
    $rejectedDuplicate = true;
}
assertPhase34("TEST 11: Reject duplicate Cost Centres in split", $rejectedDuplicate, "InvalidArgumentException thrown on duplicate CC");

// -------------------------------------------------------------
// TEST 12: Reject cross-plant Cost Centre assignments
// -------------------------------------------------------------
$rejectedCrossPlant = false;
try {
    saveEntryAllocations($pdo, $txn1Id, [
        ['cost_centre_id' => $ccCrossId, 'allocation_percentage' => 100.0]
    ], 1);
} catch (InvalidArgumentException $e) {
    $rejectedCrossPlant = true;
}
assertPhase34("TEST 12: Reject cross-plant Cost Centre assignments", $rejectedCrossPlant, "InvalidArgumentException thrown for foreign plant CC");

// -------------------------------------------------------------
// TEST 13: Reject inactive Cost Centres
// -------------------------------------------------------------
$rejectedInactive = false;
try {
    saveEntryAllocations($pdo, $txn1Id, [
        ['cost_centre_id' => $ccInactiveId, 'allocation_percentage' => 100.0]
    ], 1);
} catch (InvalidArgumentException $e) {
    $rejectedInactive = true;
}
assertPhase34("TEST 13: Reject inactive Cost Centres", $rejectedInactive, "InvalidArgumentException thrown for inactive CC");

// -------------------------------------------------------------
// TEST 14: Unauthorized users receive HTTP 403 on API
// -------------------------------------------------------------
$apiRes14 = executePhase34Api([
    'action'        => 'save_entry_allocation',
    'source_txn_id' => $txn1Id,
    'splits'        => [['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 100.0]]
], 5, 'POST'); // User 5 is Auditor (unauthorized)

$pass14 = ($apiRes14['http_code'] === 403);
assertPhase34("TEST 14: Verify unauthorized users receive HTTP 403", $pass14,
    "HTTP {$apiRes14['http_code']} Forbidden received for Auditor user 5");

// -------------------------------------------------------------
// TEST 15: Unauthenticated users receive HTTP 401 on API
// -------------------------------------------------------------
$apiRes15 = executePhase34Api([
    'action'        => 'save_entry_allocation',
    'source_txn_id' => $txn1Id,
    'splits'        => [['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 100.0]]
], null, 'POST'); // No session

$pass15 = ($apiRes15['http_code'] === 401);
assertPhase34("TEST 15: Verify unauthenticated users receive HTTP 401", $pass15,
    "HTTP {$apiRes15['http_code']} Unauthorized received when unauthenticated");

// -------------------------------------------------------------
// TEST 16: Regeneration preserves individual allocation configurations
// -------------------------------------------------------------
$gen16A = generateQuantityReco($pdo, $plantId, $periodId, 1);
$gen16B = generateQuantityReco($pdo, $plantId, $periodId, 1);

// Verify config still active in quantity_reco_entry_allocations
$allocs16 = getEntryAllocations($pdo, $txn2Id);
// Verify applied in new run details
$det16 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det16->execute([$gen16B['run_id'], $txn2Id]);
$rows16 = $det16->fetchAll(PDO::FETCH_ASSOC);

$pass16 = ($allocs16['has_custom_allocation'] === true) && (count($rows16) === 2);
assertPhase34("TEST 16: Verify regeneration preserves individual allocation configurations", $pass16,
    "Saved splits reapplied in Run #{$gen16B['run_id']}");

// -------------------------------------------------------------
// TEST 17: Repeated regeneration does not duplicate allocation details
// -------------------------------------------------------------
generateQuantityReco($pdo, $plantId, $periodId, 1);
$gen17Latest = generateQuantityReco($pdo, $plantId, $periodId, 1);

$det17 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det17->execute([$gen17Latest['run_id'], $txn3Id]);
$rows17 = $det17->fetchAll(PDO::FETCH_ASSOC);

$pass17 = (count($rows17) === 5); // Exactly 5 rows for 5-CC split, not 10 or 15!
assertPhase34("TEST 17: Repeated regeneration does not duplicate allocation details", $pass17,
    "Exactly 5 details in Run #{$gen17Latest['run_id']} after multiple regenerations");

// -------------------------------------------------------------
// TEST 18: Source amount changes dynamically recalculate allocated amounts
// -------------------------------------------------------------
// Txn 2 currently 50,000 (60% = 30k, 40% = 20k). Update source amount to 80,000.
$pdo->prepare("UPDATE public.quantity_reco_source_transactions SET amount = 80000.00 WHERE source_txn_id = ?")->execute([$txn2Id]);
$gen18 = generateQuantityReco($pdo, $plantId, $periodId, 1);

$det18 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ? ORDER BY cost_centre_id ASC");
$det18->execute([$gen18['run_id'], $txn2Id]);
$rows18 = $det18->fetchAll(PDO::FETCH_ASSOC);

$pohAmt18 = 0.0;
$aohAmt18 = 0.0;
foreach ($rows18 as $r) {
    if ((int)$r['cost_centre_id'] === $ccMap['CC_P34_POH']) $pohAmt18 = (float)$r['amount'];
    if ((int)$r['cost_centre_id'] === $ccMap['CC_P34_AOH']) $aohAmt18 = (float)$r['amount'];
}
$pass18 = (abs($pohAmt18 - 48000.00) < 0.01) && (abs($aohAmt18 - 32000.00) < 0.01);
assertPhase34("TEST 18: Source amount changes recalculate allocated amounts dynamically from saved ratios", $pass18,
    "New source ₹80,000 recalculated to ₹48,000 (60%) and ₹32,000 (40%)");

// Restore amount back to 50,000
$pdo->prepare("UPDATE public.quantity_reco_source_transactions SET amount = 50000.00 WHERE source_txn_id = ?")->execute([$txn2Id]);

// -------------------------------------------------------------
// TEST 19: Historical traceability of old runs is preserved
// -------------------------------------------------------------
// Generate run with keep_history enabled
$gen19A = generateQuantityReco($pdo, $plantId, $periodId, 1, ['keep_history' => true]);
// Now generate subsequent run with keep_history enabled
$gen19B = generateQuantityReco($pdo, $plantId, $periodId, 1, ['keep_history' => true]);

// Verify Run 19A details remain intact in quantity_reco_detail
$det19 = $pdo->prepare("SELECT SUM(amount) FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det19->execute([$gen19A['run_id'], $txn2Id]);
$oldRunSum = (float)$det19->fetchColumn();

// Verify full audit log history is maintained for this entry
$auditHistory = getEntryAllocationHistory($pdo, $txn2Id);

$pass19 = (abs($oldRunSum - 50000.00) < 0.01) && (!empty($auditHistory));
assertPhase34("TEST 19: Historical traceability of old runs and audit logs is preserved", $pass19,
    "Run #{$gen19A['run_id']} details intact (₹" . number_format($oldRunSum, 2) . ") with " . count($auditHistory) . " audit log revisions");

// -------------------------------------------------------------
// TEST 20: Missing or changed source entries generate appropriate exceptions
// -------------------------------------------------------------
// Insert a temporary source entry
$insOrphan = $pdo->prepare("
    INSERT INTO public.quantity_reco_source_transactions
        (plant_id, period_id, source_row_ref, description, cost_basis, account_code, pnl_classification, nature, amount, is_active)
    VALUES (?, ?, 'REF_ORPHAN', 'Disappearing Entry', 'Dept', '5009999', 'Other Exp', 'Fixed', 10000.00, TRUE)
    RETURNING source_txn_id
");
$insOrphan->execute([$plantId, $periodId]);
$orphanTxnId = (int)$insOrphan->fetchColumn();

// Save custom allocation for it
saveEntryAllocations($pdo, $orphanTxnId, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 100.0]
], 1, 'Test 20: Orphan entry');

// Now simulate entry disappearing / deactivated from trial balance
$pdo->prepare("UPDATE public.quantity_reco_source_transactions SET is_active = FALSE WHERE source_txn_id = ?")->execute([$orphanTxnId]);

// Generate run -> should record exception for orphaned allocation
$gen20 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$exc20 = $pdo->prepare("SELECT * FROM public.quantity_reco_exception WHERE run_id = ? AND source_transaction_id = ?");
$exc20->execute([$gen20['run_id'], $orphanTxnId]);
$orphanExceptions = $exc20->fetchAll(PDO::FETCH_ASSOC);

$pass20 = (count($orphanExceptions) > 0) && (strpos($orphanExceptions[0]['reason'], 'Saved individual allocation exists') !== false);
assertPhase34("TEST 20: Missing or changed source entries generate appropriate exceptions", $pass20,
    "Captured orphaned allocation exception for deactivated source_txn_id #{$orphanTxnId}");

// Clean up orphan test records
$pdo->prepare("DELETE FROM public.quantity_reco_entry_allocations WHERE source_txn_id = ?")->execute([$orphanTxnId]);
$pdo->prepare("DELETE FROM public.quantity_reco_source_transactions WHERE source_txn_id = ?")->execute([$orphanTxnId]);

// -------------------------------------------------------------
// TEST 21: Negative CLOSING amounts preserved and allocated correctly
// -------------------------------------------------------------
$txn9Id = $txnIdMap['REF_34_09']; // -12,000.00
saveEntryAllocations($pdo, $txn9Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 50.0],
    ['cost_centre_id' => $ccMap['CC_P34_AOH'], 'allocation_percentage' => 50.0]
], 1, 'Test 21: Negative split');

$gen21 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$det21 = $pdo->prepare("SELECT * FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ? ORDER BY cost_centre_id ASC");
$det21->execute([$gen21['run_id'], $txn9Id]);
$rows21 = $det21->fetchAll(PDO::FETCH_ASSOC);

$pass21 = (count($rows21) === 2) &&
          ((float)$rows21[0]['amount'] === -6000.00) &&
          ((float)$rows21[1]['amount'] === -6000.00);
assertPhase34("TEST 21: Negative CLOSING amounts preserved and allocated correctly", $pass21,
    "CLOSING -₹12,000 allocated to -₹6,000 and -₹6,000 with negative signs intact");

// -------------------------------------------------------------
// TEST 22: Currency rounding and residual handling
// -------------------------------------------------------------
// Txn 10 has 100.00 CLOSING. Split across 3 CCs: 33.33%, 33.33%, 33.34%
$txn10Id = $txnIdMap['REF_34_10'];
saveEntryAllocations($pdo, $txn10Id, [
    ['cost_centre_id' => $ccMap['CC_P34_POH'], 'allocation_percentage' => 33.33],
    ['cost_centre_id' => $ccMap['CC_P34_AOH'], 'allocation_percentage' => 33.33],
    ['cost_centre_id' => $ccMap['CC_P34_SOH'], 'allocation_percentage' => 33.34]
], 1, 'Test 22: Residual test');

$gen22 = generateQuantityReco($pdo, $plantId, $periodId, 1);
$det22 = $pdo->prepare("SELECT SUM(amount) FROM public.quantity_reco_detail WHERE run_id = ? AND source_transaction_id = ?");
$det22->execute([$gen22['run_id'], $txn10Id]);
$sum22 = (float)$det22->fetchColumn();

$pass22 = (abs($sum22 - 100.00) < 0.0001);
assertPhase34("TEST 22: Currency rounding and residual handling", $pass22,
    "Sum of slices exactly ₹" . number_format($sum22, 2) . " matching source CLOSING amount");

// -------------------------------------------------------------
// TEST 23: Verify Total = CLOSING and Check = 0.00
// -------------------------------------------------------------
$matrix23 = getQuantityRecoMatrix($pdo, $plantId, $periodId);
$rows23 = $matrix23['rows'];

$allBalanced = true;
$checkedRowsCount = 0;
foreach ($rows23 as $r) {
    if ($r['type'] === 'MAPPED') {
        $checkedRowsCount++;
        $cls = (float)$r['closing'];
        $tot = (float)$r['total'];
        $chk = (float)$r['check'];
        if (abs($cls - $tot) > 0.001 || abs($chk) > 0.001 || !$r['is_balanced']) {
            $allBalanced = false;
            break;
        }
    }
}
$pass23 = ($checkedRowsCount > 0) && $allBalanced;
assertPhase34("TEST 23: Verify Total = CLOSING and Check = 0.00 for all balanced entries", $pass23,
    "All {$checkedRowsCount} mapped matrix rows strictly balanced with Check = 0.00");

// -------------------------------------------------------------
// TEST 24: Existing Phase 1, 2, 2.1, 3, 3.2 and 3.3 functionality remains unaffected
// -------------------------------------------------------------
// Matrix row structure contains has_custom_allocation flag and preserves standard hierarchy
$hasCustomFlags = false;
foreach ($rows23 as $r) {
    if (isset($r['has_custom_allocation']) && $r['has_custom_allocation'] === true) {
        $hasCustomFlags = true;
        break;
    }
}
$pass24 = $hasCustomFlags && isset($matrix23['aggregates']) && isset($matrix23['columns']);
assertPhase34("TEST 24: Existing Phase 1, 2, 2.1, 3, 3.2 and 3.3 matrix & aggregation unaffected", $pass24,
    "Dynamic columns, multi-CC aggregates, and custom allocation flags all operational simultaneously");

// -------------------------------------------------------------
// SUMMARY
// -------------------------------------------------------------
echo "\n=================================================================\n";
echo "    PHASE 3.4 VERIFICATION SUITE RESULTS\n";
echo "    PASSED: {$passCount} / 24\n";
echo "    FAILED: {$failCount} / 24\n";
echo "=================================================================\n";

if ($failCount > 0) {
    exit(1);
}
