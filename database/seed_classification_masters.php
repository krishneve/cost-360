<?php
/**
 * COST360 - Idempotent Sample Seed Script for Phase 1 Classification Masters
 *   1. MIS Master
 *   2. Schedule III Group Master
 *   3. Costing Basis Master
 *
 * Usage (CLI):
 *   c:\xampp\php\php.exe database\seed_classification_masters.php [customer_id=1] [company_code=ABC01]
 *
 * Safe to re-run:
 *   - Uses deterministic codes per company_code.
 *   - Skips existing records (never overwrites customer-modified data).
 *   - Uses a valid system/admin user_id from public.users.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/classification_masters.php';

$customerId = isset($argv[1]) && is_numeric($argv[1]) ? (int)$argv[1] : 1;
$companyCode = isset($argv[2]) && trim($argv[2]) !== '' ? trim($argv[2]) : 'ABC01';

$globalPdo = getDbConnection();
$adminUser = $globalPdo->query("SELECT user_id, username FROM public.users ORDER BY user_id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$adminUser) {
    fwrite(STDERR, "Error: No valid user found in public.users for audit attribution.\n");
    exit(1);
}

$userContext = [
    'customer_id'  => $customerId,
    'company_code' => $companyCode,
    'user_id'      => (int)$adminUser['user_id'],
    'username'     => $adminUser['username'],
];

$custPdo = getCustomerDbConnection($customerId);
ensureClassificationMastersTablesExist($custPdo);

function seedMasterTree(PDO $custPdo, string $masterKey, array $records, array $userContext): array {
    $cfg = getClassificationMasterConfig($masterKey);
    $table = $cfg['table'];
    $companyCode = $userContext['company_code'];

    $codeToId = [];
    $inserted = 0;
    $skipped = 0;

    foreach ($records as $rec) {
        $code = $rec['code'];
        $chk = $custPdo->prepare("SELECT id FROM public.{$table} WHERE company_code = ? AND UPPER(code) = UPPER(?) AND deleted_at IS NULL LIMIT 1");
        $chk->execute([$companyCode, $code]);
        $existingId = $chk->fetchColumn();

        if ($existingId) {
            $codeToId[$code] = (int)$existingId;
            $skipped++;
            continue;
        }

        $payload = $rec;
        unset($payload['parent_code']);
        if (!empty($rec['parent_code'])) {
            if (!isset($codeToId[$rec['parent_code']])) {
                throw new RuntimeException("Parent code '{$rec['parent_code']}' not resolved for '{$code}'.");
            }
            $payload['parent_id'] = $codeToId[$rec['parent_code']];
        } else {
            $payload['parent_id'] = null;
        }

        $res = saveClassificationRecord($custPdo, $masterKey, $payload, $userContext);
        if (!$res['ok']) {
            throw new RuntimeException("Failed seeding {$masterKey} '{$code}': " . $res['message']);
        }
        $codeToId[$code] = (int)$res['data']['id'];
        $inserted++;
    }

    return ['inserted' => $inserted, 'skipped' => $skipped];
}

// 1. MIS Master Sample Hierarchy
$misSeed = [
    ['code' => 'MIS-REV', 'name' => 'Revenue', 'description' => 'Top-level MIS revenue group', 'mis_type' => 'Revenue', 'group_category' => 'Income', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Credit', 'display_order' => 10, 'is_system_defined' => true, 'is_editable' => false, 'remarks' => 'Sample seed root'],
    ['code' => 'MIS-REV-SALES', 'parent_code' => 'MIS-REV', 'name' => 'Sales Revenue', 'description' => 'Product and service sales', 'mis_type' => 'Revenue', 'group_category' => 'Income', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 11],
    ['code' => 'MIS-REV-OTHER', 'parent_code' => 'MIS-REV', 'name' => 'Other Operating Income', 'description' => 'Scrap and ancillary income', 'mis_type' => 'Revenue', 'group_category' => 'Income', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 12],

    ['code' => 'MIS-EXP', 'name' => 'Expenses', 'description' => 'Top-level MIS expense group', 'mis_type' => 'Operating Expense', 'group_category' => 'Expense', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Debit', 'display_order' => 20, 'is_system_defined' => true, 'is_editable' => false],
    ['code' => 'MIS-EXP-MFG', 'parent_code' => 'MIS-EXP', 'name' => 'Manufacturing Expenses', 'description' => 'Factory and production costs', 'mis_type' => 'Cost of Goods Sold', 'group_category' => 'Expense', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Debit', 'display_order' => 21],
    ['code' => 'MIS-EXP-MFG-DM', 'parent_code' => 'MIS-EXP-MFG', 'name' => 'Direct Material', 'description' => 'Raw material consumption', 'mis_type' => 'Cost of Goods Sold', 'group_category' => 'Expense', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 22],
    ['code' => 'MIS-EXP-MFG-DL', 'parent_code' => 'MIS-EXP-MFG', 'name' => 'Direct Labour', 'description' => 'Shop-floor wages', 'mis_type' => 'Cost of Goods Sold', 'group_category' => 'Expense', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 23],
    ['code' => 'MIS-EXP-MFG-FOH', 'parent_code' => 'MIS-EXP-MFG', 'name' => 'Factory Overheads', 'description' => 'Indirect factory costs', 'mis_type' => 'Cost of Goods Sold', 'group_category' => 'Expense', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 24],
    ['code' => 'MIS-EXP-ADM', 'parent_code' => 'MIS-EXP', 'name' => 'Administrative Expenses', 'description' => 'Corporate and admin overheads', 'mis_type' => 'Operating Expense', 'group_category' => 'Expense', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 25],
    ['code' => 'MIS-EXP-LEGACY', 'parent_code' => 'MIS-EXP', 'name' => 'Legacy Discontinued Expense', 'description' => 'Inactive sample group', 'mis_type' => 'Operating Expense', 'group_category' => 'Expense', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 29, 'is_active' => false],
];

// 2. Schedule III Group Master Sample Hierarchy
$sch3Seed = [
    ['code' => 'SCH3-BS', 'name' => 'Balance Sheet', 'description' => 'Schedule III Balance Sheet root', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Assets', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Neutral', 'display_order' => 10, 'is_system_defined' => true, 'is_editable' => false],
    ['code' => 'SCH3-BS-AST', 'parent_code' => 'SCH3-BS', 'name' => 'Assets', 'description' => 'Total Assets', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Assets', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Debit', 'display_order' => 11],
    ['code' => 'SCH3-BS-AST-NCA', 'parent_code' => 'SCH3-BS-AST', 'name' => 'Non-current Assets', 'description' => 'PPE and long-term assets', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Non-current Assets', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 12],
    ['code' => 'SCH3-BS-AST-CA', 'parent_code' => 'SCH3-BS-AST', 'name' => 'Current Assets', 'description' => 'Inventory, receivables, cash', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Current Assets', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 13],
    ['code' => 'SCH3-BS-EQL', 'parent_code' => 'SCH3-BS', 'name' => 'Equity and Liabilities', 'description' => 'Shareholders funds and liabilities', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Equity and Liabilities', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Credit', 'display_order' => 14],
    ['code' => 'SCH3-BS-EQ', 'parent_code' => 'SCH3-BS-EQL', 'name' => 'Equity', 'description' => 'Share capital and reserves', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Equity', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 15],
    ['code' => 'SCH3-BS-LIAB', 'parent_code' => 'SCH3-BS-EQL', 'name' => 'Liabilities', 'description' => 'Non-current and current liabilities', 'schedule_type' => 'Balance Sheet', 'schedule_division' => 'Division I', 'group_category' => 'Liabilities', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 16],

    ['code' => 'SCH3-PL', 'name' => 'Profit and Loss', 'description' => 'Schedule III Statement of Profit and Loss (Ind AS Div II)', 'schedule_type' => 'Profit and Loss', 'schedule_division' => 'Division II', 'group_category' => 'Profit / Loss', 'is_header' => true, 'is_posting_allowed' => false, 'normal_balance' => 'Neutral', 'display_order' => 20, 'is_system_defined' => true, 'is_editable' => false],
    ['code' => 'SCH3-PL-INC', 'parent_code' => 'SCH3-PL', 'name' => 'Income', 'description' => 'Revenue from operations & other income', 'schedule_type' => 'Profit and Loss', 'schedule_division' => 'Division II', 'group_category' => 'Income', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 21],
    ['code' => 'SCH3-PL-EXP', 'parent_code' => 'SCH3-PL', 'name' => 'Expenses', 'description' => 'Operating and finance expenses', 'schedule_type' => 'Profit and Loss', 'schedule_division' => 'Division II', 'group_category' => 'Expenses', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Debit', 'display_order' => 22],
    ['code' => 'SCH3-PL-NBFC-REV', 'name' => 'NBFC Interest Income (Div III)', 'description' => 'Division III sample inactive group', 'schedule_type' => 'Profit and Loss', 'schedule_division' => 'Division III', 'group_category' => 'Revenue', 'is_header' => false, 'is_posting_allowed' => true, 'normal_balance' => 'Credit', 'display_order' => 30, 'is_active' => false],
];

// 3. Costing Basis Master Sample Hierarchy
$cbSeed = [
    ['code' => 'CB-PROD', 'name' => 'Production Cost', 'description' => 'Total manufacturing production cost', 'cost_nature' => 'Direct', 'cost_element' => 'Other', 'cost_behavior' => 'Not applicable', 'functional_area' => 'Production', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 10, 'is_system_defined' => true, 'is_editable' => false],
    ['code' => 'CB-DIR', 'parent_code' => 'CB-PROD', 'name' => 'Direct Cost', 'description' => 'Directly attributable manufacturing costs', 'cost_nature' => 'Direct', 'cost_element' => 'Other', 'cost_behavior' => 'Variable', 'functional_area' => 'Production', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 11],
    ['code' => 'CB-DIR-MAT', 'parent_code' => 'CB-DIR', 'name' => 'Direct Material', 'description' => 'Raw materials & components', 'cost_nature' => 'Direct', 'cost_element' => 'Material', 'cost_behavior' => 'Variable', 'functional_area' => 'Production', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 12],
    ['code' => 'CB-DIR-LAB', 'parent_code' => 'CB-DIR', 'name' => 'Direct Labour', 'description' => 'Direct operator wages', 'cost_nature' => 'Direct', 'cost_element' => 'Labour', 'cost_behavior' => 'Variable', 'functional_area' => 'Production', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 13],
    ['code' => 'CB-DIR-EXP', 'parent_code' => 'CB-DIR', 'name' => 'Direct Expenses', 'description' => 'Job-work & direct process expenses', 'cost_nature' => 'Direct', 'cost_element' => 'Process / Machine', 'cost_behavior' => 'Variable', 'functional_area' => 'Production', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 14],

    ['code' => 'CB-IND', 'parent_code' => 'CB-PROD', 'name' => 'Indirect Cost', 'description' => 'Indirect manufacturing overheads', 'cost_nature' => 'Indirect', 'cost_element' => 'Overhead', 'cost_behavior' => 'Fixed', 'functional_area' => 'Production', 'allocation_required' => true, 'allocation_method' => 'Machine Hours', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 20],
    ['code' => 'CB-IND-POH', 'parent_code' => 'CB-IND', 'name' => 'Production Overheads', 'description' => 'Power, utilities, and consumables', 'cost_nature' => 'Indirect', 'cost_element' => 'Overhead', 'cost_behavior' => 'Semi-variable', 'functional_area' => 'Production', 'allocation_required' => true, 'allocation_method' => 'Machine Hours', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 21],
    ['code' => 'CB-IND-FOH', 'parent_code' => 'CB-IND', 'name' => 'Factory Overheads', 'description' => 'Plant depreciation & supervision', 'cost_nature' => 'Indirect', 'cost_element' => 'Overhead', 'cost_behavior' => 'Fixed', 'functional_area' => 'Production', 'allocation_required' => true, 'allocation_method' => 'Labour Hours', 'include_in_product_cost' => true, 'include_in_cost_sheet' => true, 'display_order' => 22],
    ['code' => 'CB-SD-EXP', 'name' => 'Selling & Distribution Overheads', 'description' => 'Freight and sales promotion (excluded from product inventory cost)', 'cost_nature' => 'Indirect', 'cost_element' => 'Overhead', 'cost_behavior' => 'Variable', 'functional_area' => 'Selling & Distribution', 'allocation_required' => true, 'allocation_method' => 'Revenue', 'include_in_product_cost' => false, 'include_in_cost_sheet' => true, 'display_order' => 30],
    ['code' => 'CB-OLD-OH', 'name' => 'Legacy Overhead Basis', 'description' => 'Inactive sample costing basis', 'cost_nature' => 'Indirect', 'cost_element' => 'Overhead', 'cost_behavior' => 'Fixed', 'functional_area' => 'Administration', 'allocation_required' => false, 'allocation_method' => 'Not applicable', 'include_in_product_cost' => false, 'include_in_cost_sheet' => false, 'display_order' => 40, 'is_active' => false],
];

$r1 = seedMasterTree($custPdo, 'mis', $misSeed, $userContext);
$r2 = seedMasterTree($custPdo, 'schedule_iii', $sch3Seed, $userContext);
$r3 = seedMasterTree($custPdo, 'costing_basis', $cbSeed, $userContext);

echo "Seed complete for Customer {$customerId} (Company: {$companyCode}) using user_id={$userContext['user_id']}:\n";
echo "  MIS Master:           inserted={$r1['inserted']}, skipped={$r1['skipped']}\n";
echo "  Schedule III Master:  inserted={$r2['inserted']}, skipped={$r2['skipped']}\n";
echo "  Costing Basis Master: inserted={$r3['inserted']}, skipped={$r3['skipped']}\n";
