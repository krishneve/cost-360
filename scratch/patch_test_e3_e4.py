path = 'test_master_management_phase2.php'
with open(path, 'r', encoding='utf-8') as f:
    c = f.read()

old_e3_e4 = '''runTest(\'E\', 3, \'Perform 1:Many Multi-Cost-Center Split Mapping (70% / 30%) with live created masters\', function() use ($custPdo1, $userContext) {
    // Ensure test TB account exists
    $custPdo1->exec("
        INSERT INTO trial_balance (acc_code, description, opening_balance, transacted_debit, transacted_credit, closing_balance, period_id, company_code)
        VALUES (\'GL_TEST_FE_01\', \'Factory Power & Fuel High Tension Grid\', 0.00, 450000.00, 0.00, 450000.00, 1, \'COMP01\')
        ON CONFLICT (acc_code) DO NOTHING
    ");

    $options = getMasterMappingOptions($custPdo1, \'COMP01\');
    $plId = null;
    $expId = null;
    $ccId1 = null;
    $ccId2 = null;

    foreach ($options[\'pl_groups\'] as $pg) {
        if ($pg[\'pl_group_code\'] === \'PL_LIVE_SYNC_01\') $plId = $pg[\'id\'];
    }
    foreach ($options[\'nature_of_expenses\'] as $ne) {
        if ($ne[\'expense_code\'] === \'EXP_LIVE_SYNC_01\') $expId = $ne[\'id\'];
    }
    foreach ($options[\'cost_centers\'] as $cc) {
        if (($cc[\'cc_code\'] ?? \'\') === \'CC_LIVE_SYNC_01\') $ccId1 = $cc[\'id\'];
        if (($cc[\'cc_code\'] ?? \'\') === \'CC_PASTE_01\') $ccId2 = $cc[\'id\'];
    }

    if (!$plId || !$expId || !$ccId1 || !$ccId2) {
        return "Could not resolve master IDs: plId=$plId, expId=$expId, ccId1=$ccId1, ccId2=$ccId2";
    }

    $mappingPayload = [
        \'acc_code\'             => \'GL_TEST_FE_01\',
        \'company_code\'         => \'COMP01\',
        \'period_id\'            => 1,
        \'pl_group_id\'          => $plId,
        \'nature_of_expense_id\' => $expId,
        \'mapping_status\'       => \'Mapped\',
        \'notes\'                => \'Split 70% Molding / 30% CNC Turning\',
        \'allocations\'          => [
            [
                \'cost_center_id\'        => $ccId1,
                \'allocation_ratio\'       => 0.7000,
                \'allocation_percentage\'  => 70.00
            ],
            [
                \'cost_center_id\'        => $ccId2,
                \'allocation_ratio\'       => 0.3000,
                \'allocation_percentage\'  => 30.00
            ]
        ]
    ];

    $saveRes = saveTrialBalanceAccountMapping($custPdo1, $mappingPayload, $userContext);
    if (empty($saveRes[\'allocations_count\']) || $saveRes[\'allocations_count\'] !== 2) {
        return "Expected 2 split allocations saved, got " . json_encode($saveRes);
    }

    // Verify mapping desk output
    $desk = getTrialBalanceMappingDesk($custPdo1, [\'search\' => \'GL_TEST_FE_01\', \'company_code\' => \'COMP01\']);
    if (empty($desk[\'records\'])) return "Account not found in mapping desk";
    $mappedRow = $desk[\'records\'][0];

    if (!$mappedRow[\'is_mapped\']) return "Account is_mapped flag should be true";
    if (count($mappedRow[\'allocations\']) !== 2) return "Expected 2 allocations in desk row";
    return true;
});

runTest(\'E\', 4, \'Audit Version Trail increments on subsequent mapping update\', function() use ($custPdo1, $userContext) {
    $options = getMasterMappingOptions($custPdo1, \'COMP01\');
    $plId = $options[\'pl_groups\'][0][\'id\'];
    $expId = $options[\'nature_of_expenses\'][0][\'id\'];
    $ccId = $options[\'cost_centers\'][0][\'id\'];

    // Update to 1:1 mapping (replaces 70/30 split)
    $updatePayload = [
        \'acc_code\'             => \'GL_TEST_FE_01\',
        \'company_code\'         => \'COMP01\',
        \'period_id\'            => 1,
        \'pl_group_id\'          => $plId,
        \'nature_of_expense_id\' => $expId,
        \'mapping_status\'       => \'Mapped\',
        \'notes\'                => \'Updated to 100% single cost center\',
        \'allocations\'          => [
            [
                \'cost_center_id\'        => $ccId,
                \'allocation_ratio\'       => 1.0000,
                \'allocation_percentage\'  => 100.00
            ]
        ]
    ];

    $updateRes = saveTrialBalanceAccountMapping($custPdo1, $updatePayload, $userContext);
    if ((int)$updateRes[\'mapping_version\'] < 2) {
        return "Expected mapping_version >= 2, got " . $updateRes[\'mapping_version\'];
    }

    // Check version history
    $history = getMappingHistory($custPdo1, \'GL_TEST_FE_01\');
    if (count($history) < 2) return "Expected at least 2 entries in version history, found " . count($history);
    return true;
});'''

new_e3_e4 = '''runTest(\'E\', 3, \'Perform 1:Many Multi-Cost-Center Split Mapping (70% / 30%) with live created masters\', function() use ($custPdo1, $userContext) {
    // Ensure test TB account exists
    $chk = $custPdo1->prepare("SELECT id FROM trial_balance WHERE acc_code = \'GL_TEST_FE_01\'");
    $chk->execute();
    if (!$chk->fetch()) {
        $custPdo1->exec("
            INSERT INTO trial_balance (acc_code, description, opening_balance, transacted_debit, transacted_credit, closing_balance, period_id, company_code)
            VALUES (\'GL_TEST_FE_01\', \'Factory Power & Fuel High Tension Grid\', 0.00, 450000.00, 0.00, 450000.00, 1, \'COMP01\')
        ");
    }

    $options = getMasterMappingOptions($custPdo1, \'COMP01\');
    $plId = null;
    $expId = null;
    $ccId1 = null;
    $ccId2 = null;

    foreach ($options[\'pl_groups\'] as $pg) {
        if ($pg[\'pl_group_code\'] === \'PL_LIVE_SYNC_01\') $plId = $pg[\'id\'];
    }
    foreach ($options[\'nature_of_expenses\'] as $ne) {
        if ($ne[\'expense_code\'] === \'EXP_LIVE_SYNC_01\') $expId = $ne[\'id\'];
    }
    foreach ($options[\'cost_centers\'] as $cc) {
        if (($cc[\'cc_code\'] ?? \'\') === \'CC_LIVE_SYNC_01\') $ccId1 = $cc[\'id\'];
        if (($cc[\'cc_code\'] ?? \'\') === \'CC_PASTE_01\') $ccId2 = $cc[\'id\'];
    }

    if (!$plId || !$expId || !$ccId1 || !$ccId2) {
        return "Could not resolve master IDs: plId=$plId, expId=$expId, ccId1=$ccId1, ccId2=$ccId2";
    }

    $mappingPayload = [
        \'acc_code\'             => \'GL_TEST_FE_01\',
        \'company_code\'         => \'COMP01\',
        \'period_id\'            => 1,
        \'pl_group_id\'          => $plId,
        \'nature_of_expense_id\' => $expId,
        \'mapping_status\'       => \'Mapped\',
        \'notes\'                => \'Split 70% Molding / 30% CNC Turning\',
        \'allocations\'          => [
            [
                \'cost_center_id\'        => $ccId1,
                \'allocation_ratio\'       => 0.7000,
                \'allocation_percentage\'  => 70.00
            ],
            [
                \'cost_center_id\'        => $ccId2,
                \'allocation_ratio\'       => 0.3000,
                \'allocation_percentage\'  => 30.00
            ]
        ]
    ];

    $saveRes = saveTrialBalanceAccountMapping($custPdo1, $mappingPayload, $userContext);
    $allocCount = $saveRes[\'allocations\'] ?? $saveRes[\'allocations_count\'] ?? 0;
    if ($allocCount !== 2) {
        return "Expected 2 split allocations saved, got " . json_encode($saveRes);
    }

    // Verify mapping desk output
    $desk = getTrialBalanceMappingDesk($custPdo1, [\'search\' => \'GL_TEST_FE_01\', \'company_code\' => \'COMP01\']);
    if (empty($desk[\'records\'])) return "Account not found in mapping desk";
    $mappedRow = $desk[\'records\'][0];

    if ($mappedRow[\'status\'] !== \'Mapped\') return "Account status should be Mapped, got " . ($mappedRow[\'status\'] ?? \'\');
    $mappingsInRow = $mappedRow[\'mappings\'] ?? $mappedRow[\'allocations\'] ?? [];
    if (count($mappingsInRow) !== 2) return "Expected 2 mappings in desk row";
    return true;
});

runTest(\'E\', 4, \'Audit Version Trail increments on subsequent mapping update\', function() use ($custPdo1, $userContext) {
    $options = getMasterMappingOptions($custPdo1, \'COMP01\');
    $plId = $options[\'pl_groups\'][0][\'id\'];
    $expId = $options[\'nature_of_expenses\'][0][\'id\'];
    $ccId = $options[\'cost_centers\'][0][\'id\'];

    // Update to 1:1 mapping (replaces 70/30 split)
    $updatePayload = [
        \'acc_code\'             => \'GL_TEST_FE_01\',
        \'company_code\'         => \'COMP01\',
        \'period_id\'            => 1,
        \'pl_group_id\'          => $plId,
        \'nature_of_expense_id\' => $expId,
        \'mapping_status\'       => \'Mapped\',
        \'notes\'                => \'Updated to 100% single cost center\',
        \'allocations\'          => [
            [
                \'cost_center_id\'        => $ccId,
                \'allocation_ratio\'       => 1.0000,
                \'allocation_percentage\'  => 100.00
            ]
        ]
    ];

    $updateRes = saveTrialBalanceAccountMapping($custPdo1, $updatePayload, $userContext);
    $ver = (int)($updateRes[\'version\'] ?? $updateRes[\'mapping_version\'] ?? 0);
    if ($ver < 2) {
        return "Expected version >= 2, got " . json_encode($updateRes);
    }

    // Check version history
    $history = getMappingHistory($custPdo1, \'GL_TEST_FE_01\');
    if (count($history) < 2) return "Expected at least 2 entries in version history, found " . count($history);
    return true;
});'''

# Normalize newlines
c_norm = c.replace('\r\n', '\n')
old_norm = old_e3_e4.replace('\r\n', '\n')
new_norm = new_e3_e4.replace('\r\n', '\n')

if old_norm in c_norm:
    c_norm = c_norm.replace(old_norm, new_norm)
    with open(path, 'w', encoding='utf-8', newline='\r\n') as f:
        f.write(c_norm)
    print("Replaced E3 and E4 successfully!")
else:
    print("Could not find old E3/E4 block")

