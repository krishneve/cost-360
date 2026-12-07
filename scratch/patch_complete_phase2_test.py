with open('test_master_management_phase2.php', 'r', encoding='utf-8') as f:
    lines = f.readlines()

out = []
i = 0
while i < len(lines):
    line = lines[i]

    # Add DB cleanup after $userContext definition
    if "'username'      => 'admin@cost360.com'" in line:
        out.append(line)
        out.append("];\n\n")
        out.append("// Cleanup test records from previous test runs\n")
        out.append("$custPdo1->exec(\"DELETE FROM trial_balance_mappings WHERE acc_code LIKE 'GL_TEST_%'\");\n")
        out.append("$custPdo1->exec(\"DELETE FROM cost_center_master WHERE cc_code LIKE 'CC_PASTE_%' OR cc_code LIKE 'CC_LIVE_%' OR cost_center_code LIKE 'CC_PASTE_%' OR cost_center_code LIKE 'CC_LIVE_%'\");\n")
        out.append("$custPdo1->exec(\"DELETE FROM pl_group_master WHERE pl_group_code LIKE 'PL_PASTE_%' OR pl_group_code LIKE 'PL_LIVE_%'\");\n")
        out.append("$custPdo1->exec(\"DELETE FROM nature_of_expense_master WHERE expense_code LIKE 'EXP_PASTE_%' OR expense_code LIKE 'EXP_LIVE_%'\");\n")
        # skip lines until // GROUP A
        i += 1
        while i < len(lines) and "// GROUP A:" not in lines[i]:
            i += 1
        continue

    # Fix C4
    if "runTest('C', 4" in line:
        c4_code = """runTest('C', 4, 'Simulate Inline Cell Modification and Bulk Update persistence', function() use ($custPdo1, $userContext) {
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
"""
        out.append(c4_code)
        # skip until GROUP D
        while i < len(lines) and "// GROUP D:" not in lines[i]:
            i += 1
        continue

    # Fix Group D
    if "runTest('D', 1" in line:
        d_code = """runTest('D', 1, 'Search master records by partial code and name', function() use ($custPdo1, $userContext) {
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
"""
        out.append(d_code)
        # skip until GROUP E
        while i < len(lines) and "// GROUP E:" not in lines[i]:
            i += 1
        continue

    # Fix Group E
    if "runTest('E', 1" in line:
        e_code = """runTest('E', 1, 'Manually create Cost Center without TB upload and verify immediate availability in TB options', function() use ($custPdo1, $userContext) {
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
    $custPdo1->exec("
        INSERT INTO trial_balance (acc_code, description, opening_balance, transacted_debit, transacted_credit, closing_balance, period_id, company_code)
        VALUES ('GL_TEST_FE_01', 'Factory Power & Fuel High Tension Grid', 0.00, 450000.00, 0.00, 450000.00, 1, 'COMP01')
        ON CONFLICT (acc_code) DO NOTHING
    ");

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
    if (empty($saveRes['allocations_count']) || $saveRes['allocations_count'] !== 2) {
        return "Expected 2 split allocations saved, got " . json_encode($saveRes);
    }

    // Verify mapping desk output
    $desk = getTrialBalanceMappingDesk($custPdo1, ['search' => 'GL_TEST_FE_01', 'company_code' => 'COMP01']);
    if (empty($desk['records'])) return "Account not found in mapping desk";
    $mappedRow = $desk['records'][0];

    if (!$mappedRow['is_mapped']) return "Account is_mapped flag should be true";
    if (count($mappedRow['allocations']) !== 2) return "Expected 2 allocations in desk row";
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
    if ((int)$updateRes['mapping_version'] < 2) {
        return "Expected mapping_version >= 2, got " . $updateRes['mapping_version'];
    }

    // Check version history
    $history = getMappingHistory($custPdo1, 'GL_TEST_FE_01');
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
"""
        out.append(e_code)
        # skip until GROUP F
        while i < len(lines) and "// GROUP F:" not in lines[i]:
            i += 1
        continue

    # Fix F4
    if "Passed: 12" in line:
        line = "    if (stripos($out, 'Passed: 12') === false) return \"REST API verification suite failed: $out\";\n"

    out.append(line)
    i += 1

with open('test_master_management_phase2.php', 'w', encoding='utf-8', newline='\r\n') as f:
    f.writelines(out)

print("test_master_management_phase2.php completely rewritten and standardized")

