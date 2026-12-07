with open('test_master_management_phase2.php', 'r', encoding='utf-8') as f:
    text = f.read()

# 1. userContext
old_top = """$globalPdo = getDbConnection();
$custPdo1 = getCustomerDbConnection(1);
$custPdo2 = getCustomerDbConnection('cost360_customer_cust002');"""

new_top = """$globalPdo = getDbConnection();
$custPdo1 = getCustomerDbConnection(1);
$custPdo2 = getCustomerDbConnection('cost360_customer_cust002');

$userContext = [
    'user_id'       => 1,
    'customer_id'   => 1,
    'company_code'  => 'COMP01',
    'customer_code' => 'CUST001',
    'username'      => 'admin@cost360.com'
];"""
if old_top in text:
    text = text.replace(old_top, new_top, 1)

# 2. Bulk saves with userContext
text = text.replace("bulkSaveCostCenters($custPdo1, $pastedBatch, 1);", "bulkSaveCostCenters($custPdo1, $pastedBatch, $userContext);")
text = text.replace("bulkSavePlGroups($custPdo1, $pastedBatch, 1);", "bulkSavePlGroups($custPdo1, $pastedBatch, $userContext);")
text = text.replace("bulkSaveNatureOfExpenses($custPdo1, $pastedBatch, 1);", "bulkSaveNatureOfExpenses($custPdo1, $pastedBatch, $userContext);")
text = text.replace("bulkSaveCostCenters($custPdo1, $updates, 1);", "bulkSaveCostCenters($custPdo1, $updates, $userContext);")

# 3. Single saves with userContext
text = text.replace("saveCostCenter($custPdo1, [", "saveCostCenter($custPdo1, [")
text = text.replace("], 1);", "], $userContext);")
text = text.replace("deleteCostCenter($custPdo1, $ccId, 1);", "deleteCostCenter($custPdo1, $ccId, $userContext);")
text = text.replace("saveTrialBalanceAccountMapping($custPdo1, $mappingPayload, 1);", "saveTrialBalanceAccountMapping($custPdo1, $mappingPayload, $userContext);")
text = text.replace("saveTrialBalanceAccountMapping($custPdo1, $updatePayload, 1);", "saveTrialBalanceAccountMapping($custPdo1, $updatePayload, $userContext);")

# 4. Period ID in trial balance
text = text.replace("'PERIOD_2026_01'", "1")

# 5. Fix E4 and E5
text = text.replace("getMasterMappingOptions($custPdo1)", "getMasterMappingOptions($custPdo1, 'COMP01')")
text = text.replace("SELECT cost_center_id FROM cost_center_master WHERE cost_center_code = 'CC_LIVE_SYNC_01'", "SELECT id FROM cost_center_master WHERE cc_code = 'CC_LIVE_SYNC_01' OR cost_center_code = 'CC_LIVE_SYNC_01'")
text = text.replace("SELECT status FROM cost_center_master WHERE cost_center_id = {$ccId}", "SELECT status FROM cost_center_master WHERE id = {$ccId}")

# 6. Fix F4 regex / stripos
text = text.replace("if (strpos($out, 'Passed: 12') === false)", "if (stripos($out, 'Passed: 12') === false)")

with open('test_master_management_phase2.php', 'w', encoding='utf-8', newline='\r\n') as f:
    f.write(text)

print("Applied userContext and period_id fixes")
