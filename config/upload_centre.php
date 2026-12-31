<?php

/**

 * Cost360 - Upload Centre Core Service & Helpers

 * Supports the finalized 11-category Excel structure from EXCEL For Upload center (1).xlsx.

 * Handles multi-sheet XLSX workbook parsing, keyword and signature classification,

 * customer database resolution, column mapping, data validation, pre-flight profiling,

 * controlled atomic importing into dedicated customer databases (cust<ID>),

 * duplicate handling, organization & audit field enforcement, and row-level error traceability.

 */



require_once __DIR__ . '/database.php';

require_once __DIR__ . '/auth.php';

require_once __DIR__ . '/financial_reconciliation.php';



// Helper function for global database execution

if (!function_exists('dbQuery')) {

    function dbQuery($sql, $params = []) {

        $pdo = getDbConnection();

        $stmt = $pdo->prepare($sql);

        $stmt->execute($params);

        return $stmt;

    }

}



// Audit Logger

if (!function_exists('logUploadAudit')) {

    function logUploadAudit($userId, $username, $action, $module = 'Upload Centre', $fileName = null, $status = 'Success', $details = []) {

        try {

            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

            dbQuery(

                "INSERT INTO public.audit_logs(user_id, username, action, module, file_name, status, details, ip_address) 

                 VALUES(?, ?, ?, ?, ?, ?, ?::jsonb, ?::inet)",

                [$userId, $username, $action, $module, $fileName, $status, json_encode($details), $ip]

            );

        } catch (Throwable $e) {

            error_log("Upload Centre Audit Log Error: " . $e->getMessage());

        }

    }

}



function clearUploadCentreCache() {

    unset($_SESSION['upload_stats_cache'], $_SESSION['upload_stats_cache_time']);

    foreach (array_keys($_SESSION) as $key) {

        if (strpos($key, 'recent_uploads_cache_') === 0) {

            unset($_SESSION[$key]);

        }

    }

}



/**

 * Resolves the authenticated user's dedicated Customer Database context.

 * Performs secure backend resolution exclusively from session/user context.

 * Never trusts frontend-supplied customer_id or database_name.

 */

if (!function_exists('getUserCustomerDbContext')) {

    function getUserCustomerDbContext(?array $user = null, ?int $fallbackCustomerId = null): array {

        if (!$user) {

            $user = getAuthUser();

        }

        $userId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));



        $globalPdo = getDbConnection();



        // 1. Resolve Customer ID

        $customerId = null;

        if (isset($_SESSION['active_customer_id']) && $_SESSION['active_customer_id'] !== 'ALL' && is_numeric($_SESSION['active_customer_id'])) {

            $customerId = (int)$_SESSION['active_customer_id'];

        }



        if (!$customerId && $fallbackCustomerId && $fallbackCustomerId > 0) {

            $customerId = (int)$fallbackCustomerId;

        }



        if (!$customerId && $userId > 0) {

            $stmt = $globalPdo->prepare("

                SELECT uoa.customer_id

                FROM user_organization_access uoa

                WHERE uoa.user_id = :uid AND UPPER(uoa.status) = 'ACTIVE' AND uoa.customer_id IS NOT NULL

                ORDER BY uoa.access_id ASC LIMIT 1

            ");

            $stmt->execute([':uid' => $userId]);

            $customerId = (int)($stmt->fetchColumn() ?: 0);

        }



        if (!$customerId || $customerId <= 0) {

            if ($fallbackCustomerId && $fallbackCustomerId > 0) {

                $customerId = (int)$fallbackCustomerId;

            } else {

                throw new Exception("No active customer selected. Please select a customer before proceeding.");

            }

        }

        if ($userId > 0 && function_exists('userCanAccessCustomerDb') && !userCanAccessCustomerDb($userId, $customerId)) {

            throw new Exception("Access Denied: You are not authorized to access the selected customer database.");

        }



        // 2. Retrieve database_name from customer_databases table in Global DB

        $stmtDb = $globalPdo->prepare("

            SELECT database_name, status

            FROM customer_databases

            WHERE customer_id = :cid AND UPPER(status) = 'ACTIVE'

            LIMIT 1

        ");

        $stmtDb->execute([':cid' => $customerId]);

        $dbRecord = $stmtDb->fetch(PDO::FETCH_ASSOC);



        if (!$dbRecord || empty($dbRecord['database_name'])) {

            // Auto-provision if missing

            $provisionRes = provisionCustomerDatabase($globalPdo, $customerId);

            if ($provisionRes['success']) {

                $dbName = $provisionRes['database_name'];

            } else {

                throw new Exception("Customer database is not provisioned or active for Customer ID {$customerId}: " . ($provisionRes['error'] ?? ''));

            }

        } else {

            $dbName = $dbRecord['database_name'];

        }



        // 3. Connect to dedicated Customer Database

        $custPdo = getCustomerDbConnection($dbName);



        return [

            'customer_id'   => $customerId,

            'database_name' => $dbName,

            'pdo'           => $custPdo

        ];

    }

}



/**

 * Returns the 11 finalized data category definitions from EXCEL For Upload center (1).xlsx

 */

function getFinalizedCategoryDefinitions(): array {

    return [

        '01_ITEM_PRODUCT_MASTER' => [

            'key'             => '01_ITEM_PRODUCT_MASTER',

            'dataset_type'    => 'MASTER',

            'name'            => 'Item Master Product Master',

            'sheet_name'      => '01.ITEM MASTER PRODUCT MASTER',

            'group_code'      => 'ITEM_PRODUCT_MASTER',

            'group_name'      => 'Item Master & Product Master',

            'target_table'    => 'items',

            'business_key'    => ['item_code'],

            'required_fields' => ['item_code'],

            'numeric_fields'  => ['std_rate', 'material_rate', 'labour_rate', 'overheads', 'actual_rate', 'total', 'net_weight_kg', 'gross_weight_kg', 'std_yield_pct'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'item_type',

                'item_group_code', 'item_group_name', 'item_code', 'item_name', 'unit_of_measure',

                'std_rate', 'material_rate', 'labour_rate', 'overheads', 'actual_rate', 'total',

                'grade', 'net_weight_kg', 'gross_weight_kg', 'upload', 'raw_material', 'product',

                'std_yield_pct', 'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        'RAW_MATERIAL_MASTER' => [

            'key'             => 'RAW_MATERIAL_MASTER',

            'dataset_type'    => 'MASTER',

            'name'            => 'Raw Material Master',

            'sheet_name'      => '',

            'group_code'      => 'ITEM_PRODUCT_MASTER',

            'group_name'      => 'Item Master & Product Master',

            'target_table'    => 'items',

            'business_key'    => ['item_code'],

            'required_fields' => ['item_code', 'item_name'],

            'numeric_fields'  => ['net_weight_kg', 'gross_weight_kg', 'std_yield_pct', 'material_rate', 'std_rate'],

            'date_fields'     => [],

            'headers'         => [

                'item_code', 'item_name', 'item_type', 'item_group_code', 'item_group_name',

                'category', 'unit_of_measure', 'grade', 'net_weight_kg', 'gross_weight_kg',

                'std_yield_pct', 'material_rate', 'std_rate', 'status'

            ]

        ],

        '02_WORK_CENTER_MASTER' => [

            'key'             => '02_WORK_CENTER_MASTER',

            'dataset_type'    => 'MASTER',

            'name'            => 'Work Center Master',

            'sheet_name'      => '02.WORK CENTER MASTER',

            'group_code'      => 'WORK_CENTER_MASTER',

            'group_name'      => 'Work Center Master',

            'target_table'    => 'work_centers',

            'business_key'    => ['wc_code'],

            'required_fields' => ['wc_code'],

            'numeric_fields'  => ['std_mhr', 'rated_hrs_day', 'hourly_rate'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'wc_code',

                'wc_name', 'wc_group_code', 'wc_group_name', 'cc_code', 'cc_name', 'std_mhr',

                'rated_hrs_day', 'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '03_PARTY_MASTER' => [

            'key'             => '03_PARTY_MASTER',

            'dataset_type'    => 'MASTER',

            'name'            => 'Party Master',

            'sheet_name'      => '03.PARTY MASTER',

            'group_code'      => 'PARTY_MASTER',

            'group_name'      => 'Party Master',

            'target_table'    => 'party_master',

            'business_key'    => ['party_code'],

            'required_fields' => ['party_code'],

            'numeric_fields'  => ['payment_terms_days'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'type',

                'party_code', 'party_name', 'party_pan', 'party_account', 'state',

                'payment_terms_days', 'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '04_COST_CENTER_MASTER' => [

            'key'             => '04_COST_CENTER_MASTER',

            'dataset_type'    => 'MASTER',

            'name'            => 'Cost Center Master',

            'sheet_name'      => '04.COST_CENTER_MASTER',

            'group_code'      => 'COST_CENTER_MASTER',

            'group_name'      => 'Cost Center Master',

            'target_table'    => 'cost_center_master',

            'business_key'    => ['cc_code'],

            'required_fields' => ['cc_code'],

            'numeric_fields'  => ['shift_capacity_hrs_per_month', 'is_production'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'cc_code',

                'cc_name', 'cc_type', 'is_production', 'shift_capacity_hrs_per_month',

                'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '05_STANDARD_COST' => [

            'key'             => '05_STANDARD_COST',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Standard Cost',

            'sheet_name'      => '05. STANDARD_COST',

            'group_code'      => 'STANDARD_COST',

            'group_name'      => 'Standard Cost',

            'target_table'    => 'standard_cost',

            'business_key'    => ['product_code', 'std_revision_date'],

            'required_fields' => ['product_code'],

            'numeric_fields'  => ['std_material', 'std_conversion', 'std_total_cost', 'processed_material', 'processed_conversion', 'processed_total_cost'],

            'date_fields'     => ['std_revision_date'],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'product_code',

                'std_material', 'std_conversion', 'std_total_cost', 'std_revision_date',

                'processed_material', 'processed_conversion', 'processed_total_cost',

                'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '05A_BOM' => [

            'key'             => '05A_BOM',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Bill of Materials',

            'sheet_name'      => '05.A_BOM',

            'group_code'      => 'BOM',

            'group_name'      => 'BOM',

            'target_table'    => 'bom',

            'business_key'    => ['parent_item_code', 'item_code'],

            'required_fields' => ['parent_item_code', 'item_code'],

            'numeric_fields'  => ['parent_item_qty', 'child_item_qty', 'material_rate', 'labour_rate', 'std_rate', 'processed_material_rate', 'processed_labour_rate', 'processed_std_rate', 'scrap_qty', 'byproduct_qty'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'parent_item_code',

                'item_code', 'parent_item_qty', 'child_item_qty', 'uom', 'material_rate',

                'labour_rate', 'std_rate', 'processed_material_rate', 'processed_labour_rate',

                'processed_std_rate', 'scrap_item_code', 'scrap_qty', 'scrap_unit',

                'byproduct_item_code', 'byproduct_qty', 'byproduct_unit', 'wc_code',

                'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '05B_ROUTING' => [

            'key'             => '05B_ROUTING',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Routing',

            'sheet_name'      => '05.B_ROUTING',

            'group_code'      => 'ROUTING',

            'group_name'      => 'Routing',

            'target_table'    => 'routing',

            'business_key'    => ['product_code', 'cc_code', 'machine_code'],

            'required_fields' => ['product_code', 'cc_code'],

            'numeric_fields'  => ['std_machine_hrs', 'std_labour_hrs', 'std_machine_hr_rate', 'std_labour_rate', 'std_conversion_cost'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'product_code',

                'cc_code', 'machine_code', 'std_machine_hrs', 'std_labour_hrs', 'std_machine_hr_rate',

                'std_labour_rate', 'std_conversion_cost', 'created_at', 'created_by',

                'modified_at', 'modified_by'

            ]

        ],

        '06_MATERIAL_TRANSACTION' => [

            'key'             => '06_MATERIAL_TRANSACTION',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Material Transaction',

            'sheet_name'      => '06.MATERIAL TRANSACTION',

            'group_code'      => 'MATERIAL_TRANSACTION',

            'group_name'      => 'Material Transaction',

            'target_table'    => 'material_transaction',

            'business_key'    => ['doc_no', 'item_code'],

            'required_fields' => ['doc_no', 'item_code'],

            'numeric_fields'  => ['qty', 'rejected_qty', 'gross_weight', 'net_weight', 'actual_yield', 'std_yield', 'rate', 'amount', 'std_rate', 'actual_rate', 'std_realisation_rate'],

            'date_fields'     => ['doc_date'],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'doc_type',

                'doc_no', 'doc_date', 'party_code', 'party_name', 'item_code', 'item_name',

                'uom', 'qty', 'rejected_qty', 'gross_weight', 'net_weight', 'weight_unit',

                'actual_yield', 'std_yield', 'rate', 'amount', 'std_rate', 'actual_rate',

                'std_realisation_rate', 'approval_ref', 'remarks', 'cc_code', 'product_code',

                'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '07_DOWNTIME' => [

            'key'             => '07_DOWNTIME',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Downtime',

            'sheet_name'      => '07.DOWNTIME',

            'group_code'      => 'DOWNTIME',

            'group_name'      => 'Downtime',

            'target_table'    => 'downtime',

            'business_key'    => ['log_date', 'machine_code'],

            'required_fields' => ['log_date', 'machine_code'],

            'numeric_fields'  => ['rated_hrs', 'run_hrs', 'breakdown_hrs', 'idle_hrs', 'power_units_kwh'],

            'date_fields'     => ['log_date'],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'log_date',

                'machine_code', 'machine_name', 'cc_code', 'rated_hrs', 'run_hrs',

                'breakdown_hrs', 'idle_hrs', 'power_units_kwh', 'created_at', 'created_by',

                'modified_at', 'modified_by'

            ]

        ],

        '08_FINANCE_TRANSACTION' => [

            'key'             => '08_FINANCE_TRANSACTION',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Finance Transaction',

            'sheet_name'      => '08.FINANCE TRANSACTION',

            'group_code'      => 'FINANCE_TRANSACTION',

            'group_name'      => 'Finance Transaction',

            'target_table'    => 'finance_transaction',

            'business_key'    => ['no', 'date', 'oh_code'],

            'required_fields' => ['no', 'amount'],

            'numeric_fields'  => ['amount'],

            'date_fields'     => ['date'],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'no',

                'date', 'oh_code', 'oh_name', 'oh_behaviour', 'cc_code', 'cc_name',

                'amount', 'remarks', 'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '09_TRIAL_BALANCE' => [

            'key'             => '09_TRIAL_BALANCE',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Trial Balance',

            'sheet_name'      => '09.TRIAL BALANCE',

            'group_code'      => 'TRIAL_BALANCE',

            'group_name'      => 'Trial Balance',

            'target_table'    => 'trial_balance',

            'business_key'    => ['acc_code'],

            'required_fields' => ['acc_code'],

            'numeric_fields'  => ['opening_balance', 'opening_debit_opening_credit', 'transacted_debit', 'transacted_credit', 'closing_balance', 'closing_debit_closing_credit'],

            'date_fields'     => [],

            'headers'         => [

                'customer_code', 'company_code', 'division_code', 'location_code', 'acc_code',

                'description', 'opening_balance', 'opening_balance_sign_d_c',

                'opening_debit_opening_credit', 'transacted_debit', 'transacted_credit',

                'closing_balance', 'closing_balance_sign_d_c', 'closing_debit_closing_credit',

                'created_at', 'created_by', 'modified_at', 'modified_by'

            ]

        ],

        '10_SALES' => [

            'key'             => '10_SALES',

            'dataset_type'    => 'TRANSACTION',

            'name'            => 'Sales',

            'sheet_name'      => '', // Intentionally empty: Sales requires manual worksheet selection

            'group_code'      => 'SALES',

            'group_name'      => 'Sales',

            'target_table'    => 'sales',

            'business_key'    => [], // Multiple invoice line items share inv_no; never deduplicate on inv_no

            'required_fields' => [], // All 24 business columns are nullable per Phase 1 schema

            'numeric_fields'  => [

                'iqtyout', 'irate', 'disc',

                'invoice_amt', 'iamount', 'tool_cost', 'transport_cost',

                'cgst_rt', 'cgst_amt', 'sgst_rate', 'sgst_amt', 'igst_rt', 'igst_amt'

            ],

            'date_fields'     => ['inv_dt'],

            'headers'         => [

                'inv_no', 'inv_dt', 'customer', 'gst_no', 'staten', 'iname', 'hscode',

                'iqtyout', 'unit', 'irate', 'disc', 'invoice_amt', 'iamount', 'tool_cost',

                'cgst_rt', 'cgst_amt', 'sgst_rate', 'sgst_amt', 'igst_rt', 'igst_amt',

                'transport_cost', 'sales_type', 'cpartno', 'fg_code'

            ]

        ]

    ];

}



/**

 * Native, memory-efficient XLSX Workbook Parser.

 * Returns metadata and headers for all worksheets in the XLSX archive.

 */

function normalizeBlankHeaders(array $headers): array {
    $out = [];
    foreach ($headers as $idx => $h) {
        $trimmed = trim((string)$h);
        if ($trimmed === '') {
            $n = (int)$idx;
            $letters = '';
            do {
                $letters = chr(65 + ($n % 26)) . $letters;
                $n = intdiv($n, 26) - 1;
            } while ($n >= 0);
            $out[$idx] = 'Col_' . $letters;
        } else {
            $out[$idx] = $trimmed;
        }
    }
    return $out;
}

function parseXlsxWorkbook(string $filePath): array {

    if (!file_exists($filePath)) {

        throw new Exception("File not found: {$filePath}");

    }



    $zip = new ZipArchive();

    if ($zip->open($filePath) !== true) {

        throw new Exception("Unable to open XLSX spreadsheet archive: {$filePath}");

    }



    // 1. Shared Strings Table

    $sharedStrings = [];

    $ssContent = $zip->getFromName('xl/sharedStrings.xml');

    if ($ssContent !== false) {

        $cleanedSs = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $ssContent);

        $xml = simplexml_load_string($cleanedSs);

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



    // 2. Workbook Relationships

    $rels = [];

    $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');

    if ($relsContent !== false) {

        $relsXml = simplexml_load_string($relsContent);

        if ($relsXml) {

            foreach ($relsXml->Relationship as $rel) {

                $rels[(string)$rel['Id']] = (string)$rel['Target'];

            }

        }

    }



    // 3. Workbook definition & Sheets

    $wbContent = $zip->getFromName('xl/workbook.xml');

    if ($wbContent === false) {

        $zip->close();

        throw new Exception("Invalid XLSX file: missing xl/workbook.xml");

    }



    $wbXml = simplexml_load_string($wbContent);

    if (!$wbXml || !isset($wbXml->sheets->sheet)) {

        $zip->close();

        throw new Exception("No sheets found in workbook");

    }



    $sheets = [];

    $sheetIndex = 0;



    $colIndexFromCoord = function($cellRef) {

        $colLetters = preg_replace('/[0-9]/', '', $cellRef);

        $col = 0;

        for ($i = 0; $i < strlen($colLetters); $i++) {

            $col = $col * 26 + (ord(strtoupper($colLetters[$i])) - 64);

        }

        return $col - 1;

    };



    foreach ($wbXml->sheets->sheet as $s) {

        $sheetName = (string)$s['name'];

        $rId = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];

        $target = $rels[$rId] ?? '';

        if (strpos($target, 'xl/') !== 0 && strpos($target, '/') !== 0) {

            $target = 'xl/' . $target;

        } else {

            $target = ltrim($target, '/');

        }



        $sheetContent = $zip->getFromName($target);

        if ($sheetContent === false) {

            continue;

        }



        $cleanedSheet = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $sheetContent);

        $sheetXml = simplexml_load_string($cleanedSheet);

        if (!$sheetXml || !isset($sheetXml->sheetData->row)) {

            $sheets[] = [

                'sheet_name'    => $sheetName,

                'sheet_index'   => $sheetIndex++,

                'headers'       => [],

                'rows_count'    => 0,

                'columns_count' => 0,

                'sample_rows'   => []

            ];

            continue;

        }



        $headers = [];

        $sampleRows = [];

        $dataRowCount = 0;



        foreach ($sheetXml->sheetData->row as $r) {

            $rowVals = [];

            $maxCol = 0;

            $currCol = 0;



            foreach ($r->c as $c) {

                $ref = (string)$c['r'];

                if ($ref !== '') {

                    $colIdx = $colIndexFromCoord($ref);

                    $currCol = $colIdx + 1;

                } else {

                    $colIdx = $currCol++;

                }

                if ($colIdx > $maxCol) $maxCol = $colIdx;

                $t = (string)$c['t'];

                $val = isset($c->v) ? (string)$c->v : '';

                if ($t === 's' && is_numeric($val) && isset($sharedStrings[(int)$val])) {

                    $val = $sharedStrings[(int)$val];

                } elseif ($t === 'inlineStr' && isset($c->is->t)) {

                    $val = (string)$c->is->t;

                }

                $rowVals[$colIdx] = trim($val);

            }



            $fullRow = [];

            for ($i = 0; $i <= $maxCol; $i++) {

                $fullRow[$i] = $rowVals[$i] ?? '';

            }



            if (empty($headers)) {

                while (!empty($fullRow) && end($fullRow) === '') {

                    array_pop($fullRow);

                }

                $headers = normalizeBlankHeaders($fullRow);

            } else {

                $hasData = false;

                foreach ($fullRow as $v) {

                    if ($v !== '') {

                        $hasData = true;

                        break;

                    }

                }

                if ($hasData) {

                    $nonEmpty = array_values(array_filter($fullRow, fn($v) => $v !== ''));

                    // Skip instructional template hints like '(supplier/customer)' or '(percentage)'

                    $isInstructionRow = (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')'));

                    if (!$isInstructionRow) {

                        $dataRowCount++;

                        if (count($sampleRows) < 25) {

                            $sampleRows[] = $fullRow;

                        }

                    }

                }

            }

        }



        $sheets[] = [

            'sheet_name'    => $sheetName,

            'sheet_index'   => $sheetIndex++,

            'headers'       => $headers,

            'rows_count'    => $dataRowCount,

            'columns_count' => count($headers),

            'sample_rows'   => $sampleRows

        ];

    }



    $zip->close();

    return $sheets;

}



/**

 * Reads data rows for a specific worksheet in an XLSX archive.

 */

function parseXlsxSheetRows(string $filePath, string $targetSheetName, ?int $maxRows = null): array {

    $zip = new ZipArchive();

    if ($zip->open($filePath) !== true) {

        return [];

    }



    $sharedStrings = [];

    $ssContent = $zip->getFromName('xl/sharedStrings.xml');

    if ($ssContent !== false) {

        $cleanedSs = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $ssContent);

        $xml = simplexml_load_string($cleanedSs);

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



    $rels = [];

    $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');

    if ($relsContent !== false) {

        $relsXml = simplexml_load_string($relsContent);

        if ($relsXml) {

            foreach ($relsXml->Relationship as $rel) {

                $rels[(string)$rel['Id']] = (string)$rel['Target'];

            }

        }

    }



    $wbContent = $zip->getFromName('xl/workbook.xml');

    if ($wbContent === false) {

        $zip->close();

        return [];

    }



    $wbXml = simplexml_load_string($wbContent);

    $targetPath = null;



    foreach ($wbXml->sheets->sheet as $s) {

        if (trim(strtolower((string)$s['name'])) === trim(strtolower($targetSheetName))) {

            $rId = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];

            $target = $rels[$rId] ?? '';

            $targetPath = (strpos($target, 'xl/') !== 0 && strpos($target, '/') !== 0) ? 'xl/' . $target : ltrim($target, '/');

            break;

        }

    }



    if (!$targetPath) {

        // Fallback: search by prefix or index if exact match not found

        foreach ($wbXml->sheets->sheet as $s) {

            $sName = (string)$s['name'];

            if (stripos($sName, $targetSheetName) !== false || stripos($targetSheetName, $sName) !== false) {

                $rId = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];

                $target = $rels[$rId] ?? '';

                $targetPath = (strpos($target, 'xl/') !== 0 && strpos($target, '/') !== 0) ? 'xl/' . $target : ltrim($target, '/');

                break;

            }

        }

    }



    if (!$targetPath) {

        $zip->close();

        return [];

    }



    $sheetContent = $zip->getFromName($targetPath);

    if ($sheetContent === false) {

        $zip->close();

        return [];

    }



    $cleanedSheet = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $sheetContent);

    $sheetXml = simplexml_load_string($cleanedSheet);

    $rows = [];

    $rowNumbers = [];

    $emptyRowsCount = 0;

    $headers = [];



    if (!$sheetXml || !isset($sheetXml->sheetData->row)) {

        $zip->close();

        return ['headers' => [], 'rows' => [], 'row_numbers' => [], 'empty_rows_count' => 0];

    }



    $colIndexFromCoord = function($cellRef) {

        $colLetters = preg_replace('/[0-9]/', '', $cellRef);

        $col = 0;

        for ($i = 0; $i < strlen($colLetters); $i++) {

            $col = $col * 26 + (ord(strtoupper($colLetters[$i])) - 64);

        }

        return $col - 1;

    };



    $fallbackRowSeq = 0;

    foreach ($sheetXml->sheetData->row as $r) {

        $xmlRowAttr = (int)$r['r'];
        if ($xmlRowAttr > 0) {
            $excelRowNum = $xmlRowAttr;
            $fallbackRowSeq = $xmlRowAttr;
        } else {
            $fallbackRowSeq++;
            $excelRowNum = $fallbackRowSeq;
        }

        $rowVals = [];

        $maxCol = 0;

        $currCol = 0;



        foreach ($r->c as $c) {

            $ref = (string)$c['r'];

            if ($ref !== '') {

                $colIdx = $colIndexFromCoord($ref);

                $currCol = $colIdx + 1;

            } else {

                $colIdx = $currCol++;

            }

            if ($colIdx > $maxCol) $maxCol = $colIdx;

            $t = (string)$c['t'];

            $val = isset($c->v) ? (string)$c->v : '';

            if ($t === 's' && is_numeric($val) && isset($sharedStrings[(int)$val])) {

                $val = $sharedStrings[(int)$val];

            } elseif ($t === 'inlineStr' && isset($c->is->t)) {

                $val = (string)$c->is->t;

            }

            $rowVals[$colIdx] = trim($val);

        }



        $fullRow = [];

        for ($i = 0; $i <= $maxCol; $i++) {

            $fullRow[$i] = $rowVals[$i] ?? '';

        }



        if (empty($headers)) {

            while (!empty($fullRow) && end($fullRow) === '') {

                array_pop($fullRow);

            }

            $headers = normalizeBlankHeaders($fullRow);

        } else {

            $hasData = false;

            foreach ($fullRow as $v) {

                if ($v !== '') {

                    $hasData = true;

                    break;

                }

            }

            if ($hasData) {

                $nonEmpty = array_values(array_filter($fullRow, fn($v) => $v !== ''));

                $isInstructionRow = (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')'));

                if (!$isInstructionRow) {

                    $rows[] = $fullRow;

                    $rowNumbers[] = $excelRowNum;

                    if ($maxRows !== null && count($rows) >= $maxRows) {

                        break;

                    }

                }

            } else {

                $emptyRowsCount++;

            }

        }

    }



    $zip->close();

    return [
        'headers'          => $headers,
        'rows'             => $rows,
        'row_numbers'      => $rowNumbers,
        'empty_rows_count' => $emptyRowsCount,
    ];

}



/**

 * Normalizes Excel dates (converting serial numbers like 45210 or various date strings into YYYY-MM-DD).

 */

function normalizeExcelDate($val): ?string {

    if ($val === null || $val === '') {

        return null;

    }

    $clean = trim((string)$val);

    if (is_numeric($clean) && (float)$clean > 20000 && (float)$clean < 90000) {

        // Excel serial date to UNIX timestamp

        $unixTimestamp = ((float)$clean - 25569) * 86400;

        return gmdate('Y-m-d', (int)$unixTimestamp);

    }

    $ts = strtotime($clean);

    if ($ts !== false && $ts > 0) {

        return date('Y-m-d', $ts);

    }

    return null;

}



/**

 * Normalizes material transaction type across all 5 canonical types:

 * Purchase, Consumption, Production, Issue, Scrap Sales

 */

function normalizeMaterialTransactionType(string $rawType, string $sheetName = '', string $fileName = '', string $subCode = ''): string {

    $sources = [$rawType, $subCode, $sheetName, $fileName];

    foreach ($sources as $src) {

        $s = strtolower(trim($src));

        if ($s === '') continue;

        if (strpos($s, 'purch') !== false || strpos($s, 'grn') !== false || strpos($s, 'po') !== false || strpos($s, 'receipt') !== false || strpos($s, 'inward') !== false || strpos($s, 'mrn') !== false) {

            return 'Purchase';

        }

        if (strpos($s, 'consum') !== false || strpos($s, 'used') !== false) {

            return 'Consumption';

        }

        if (strpos($s, 'product') !== false || strpos($s, 'fg') !== false || strpos($s, 'wo') !== false || strpos($s, 'output') !== false) {

            return 'Production';

        }

        if (strpos($s, 'scrap') !== false || strpos($s, 'waste') !== false || strpos($s, 'byproduct') !== false) {

            return 'Scrap Sales';

        }

        if (strpos($s, 'issue') !== false || strpos($s, 'transfer') !== false || strpos($s, 'dispatch') !== false || strpos($s, 'outward') !== false) {

            return 'Issue';

        }

    }

    return !empty($rawType) ? ucfirst(strtolower(trim($rawType))) : 'Purchase';

}



/**

 * High-precision worksheet classification into one of the 11 finalized categories.

 */



/**

 * Explicit, centralized worksheet-to-dataset classification configuration.

 * Only these four worksheets are Master Data:

 * 1. 01.ITEM MASTER PRODUCT MASTER (items)

 * 2. 02.WORK CENTER MASTER (work_centers)

 * 3. 03.PARTY MASTER (party_master)

 * 4. 04.COST_CENTER_MASTER (cost_center_master)

 * All remaining seven worksheets are Period-Dependent / Transaction data.

 */

function isMasterDataset(string $categoryKeyOrTable): bool {

    $clean = strtolower(trim($categoryKeyOrTable));

    $masterKeys = ['01_item_product_master', 'raw_material_master', '02_work_center_master', '03_party_master', '04_cost_center_master'];

    $masterTables = ['items', 'item_master', 'work_centers', 'party_master', 'cost_center_master', 'cost_centers'];

    if (in_array($clean, $masterKeys, true) || in_array($clean, $masterTables, true)) {

        return true;

    }

    $defs = getFinalizedCategoryDefinitions();

    foreach ($defs as $k => $d) {

        if (strtolower($k) === $clean || strtolower($d['target_table']) === $clean || strtolower($d['sheet_name']) === $clean) {

            return ($d['dataset_type'] ?? '') === 'MASTER';

        }

    }

    return false;

}



/**

 * Normalizes entity table names to canonical Customer DB table names.

 */

function normalizeCanonicalTableName(string $tableName): string {

    $clean = strtolower(trim($tableName));

    if ($clean === 'item_master' || $clean === '01_item_product_master' || $clean === 'raw_material_master') return 'items';

    if ($clean === 'cost_centers' || $clean === '04_cost_center_master') return 'cost_center_master';

    if ($clean === 'work_center_master' || $clean === '02_work_center_master') return 'work_centers';

    if ($clean === '03_party_master') return 'party_master';

    if ($clean === '05_standard_cost') return 'standard_cost';

    if ($clean === '05a_bom') return 'bom';

    if ($clean === '05b_routing') return 'routing';

    if ($clean === '06_material_transaction') return 'material_transaction';

    if ($clean === '07_downtime') return 'downtime';

    if ($clean === '08_finance_transaction') return 'finance_transaction';

    if ($clean === '09_trial_balance') return 'trial_balance';

    if ($clean === '10_sales' || $clean === 'sales_master') return 'sales';

    return $clean;

}



/**

 * Returns the 11 canonical target datasets supported by COST360.

 */

function getCanonicalTargetDatasets(): array {

    return [

        [

            'key'           => '01_ITEM_PRODUCT_MASTER',

            'table_name'    => 'items',

            'dataset_type'  => 'MASTER',

            'name'          => 'Item / Product Master',

            'display_label' => 'Item / Product Master (items)',

            'sheet_name'    => '01.ITEM MASTER PRODUCT MASTER'

        ],

        [

            'key'           => 'RAW_MATERIAL_MASTER',

            'table_name'    => 'items',

            'dataset_type'  => 'MASTER',

            'name'          => 'Raw Material Master',

            'display_label' => 'Raw Material Master (items)',

            'sheet_name'    => ''

        ],

        [

            'key'           => '02_WORK_CENTER_MASTER',

            'table_name'    => 'work_centers',

            'dataset_type'  => 'MASTER',

            'name'          => 'Work Center Master',

            'display_label' => 'Work Center Master (work_centers)',

            'sheet_name'    => '02.WORK CENTER MASTER'

        ],

        [

            'key'           => '03_PARTY_MASTER',

            'table_name'    => 'party_master',

            'dataset_type'  => 'MASTER',

            'name'          => 'Party Master',

            'display_label' => 'Party Master (party_master)',

            'sheet_name'    => '03.PARTY MASTER'

        ],

        [

            'key'           => '04_COST_CENTER_MASTER',

            'table_name'    => 'cost_center_master',

            'dataset_type'  => 'MASTER',

            'name'          => 'Cost Center Master',

            'display_label' => 'Cost Center Master (cost_center_master)',

            'sheet_name'    => '04.COST_CENTER_MASTER'

        ],

        [

            'key'           => '05_STANDARD_COST',

            'table_name'    => 'standard_cost',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Standard Cost',

            'display_label' => 'Standard Cost (standard_cost)',

            'sheet_name'    => '05. STANDARD_COST'

        ],

        [

            'key'           => '05A_BOM',

            'table_name'    => 'bom',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Bill of Materials',

            'display_label' => 'BOM (bom)',

            'sheet_name'    => '05.A_BOM'

        ],

        [

            'key'           => '05B_ROUTING',

            'table_name'    => 'routing',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Routing',

            'display_label' => 'Routing (routing)',

            'sheet_name'    => '05.B_ROUTING'

        ],

        [

            'key'           => '06_MATERIAL_TRANSACTION',

            'table_name'    => 'material_transaction',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Material Transaction',

            'display_label' => 'Material Transaction (material_transaction)',

            'sheet_name'    => '06.MATERIAL TRANSACTION'

        ],

        [

            'key'           => '07_DOWNTIME',

            'table_name'    => 'downtime',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Downtime',

            'display_label' => 'Downtime (downtime)',

            'sheet_name'    => '07.DOWNTIME'

        ],

        [

            'key'           => '08_FINANCE_TRANSACTION',

            'table_name'    => 'finance_transaction',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Finance Transaction',

            'display_label' => 'Finance Transaction (finance_transaction)',

            'sheet_name'    => '08.FINANCE TRANSACTION'

        ],

        [

            'key'           => '09_TRIAL_BALANCE',

            'table_name'    => 'trial_balance',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Trial Balance',

            'display_label' => 'Trial Balance (trial_balance)',

            'sheet_name'    => '09.TRIAL BALANCE'

        ],

        [

            'key'           => '10_SALES',

            'table_name'    => 'sales',

            'dataset_type'  => 'TRANSACTION',

            'name'          => 'Sales',

            'display_label' => 'Sales (sales)',

            'sheet_name'    => '' // Never auto-select a worksheet for Sales

        ]

    ];

}



/**

 * Resolves accounting period context from request, session, or latest open period.

 */

function getAccountingPeriodContext(?int $periodId = null): ?array {

    $globalPdo = getDbConnection();

    if ($periodId && $periodId > 0) {

        $stmt = $globalPdo->prepare("SELECT * FROM public.periods WHERE period_id = ?");

        $stmt->execute([$periodId]);

        $p = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($p) return $p;

    }

    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['active_period_id'])) {

        $stmt = $globalPdo->prepare("SELECT * FROM public.periods WHERE period_id = ?");

        $stmt->execute([(int)$_SESSION['active_period_id']]);

        $p = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($p) return $p;

    }

    // Fallback to latest active period

    $stmt = $globalPdo->query("SELECT * FROM public.periods WHERE UPPER(status) = 'ACTIVE' ORDER BY start_date DESC LIMIT 1");

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

}



/**

 * Authoritatively resolves the active accounting period from global scope/session.

 * Validates scope authorization, existence, locking, and status.

 * Prevents stale preview scope drift. Never auto-creates new periods on upload.

 */

function getAuthoritativeUploadPeriod(?int $expectedPeriodId = null, ?array $user = null): array {

    $userId = $user['user_id'] ?? ($_SESSION['user_id'] ?? null);



    // 1. Resolve active period from authoritative session / global context

    $orgContext = function_exists('getActiveOrganizationContext') ? getActiveOrganizationContext() : [];

    $periodId = $orgContext['period_id'] ?? ($_SESSION['active_period_id'] ?? null);



    // If frontend passed an expected period ID from preview, verify no scope change occurred

    if (!empty($expectedPeriodId) && !empty($periodId) && (int)$expectedPeriodId !== (int)$periodId) {

        return [

            'ok'        => false,

            'is_drift'  => true,

            'message'   => "Scope Conflict: The active accounting period was switched in the global scope selector since preview was generated. Please refresh and re-confirm with the current active period."

        ];

    }



    if (empty($periodId) || $periodId === 'ALL') {

        return [

            'ok'      => false,

            'message' => "Accounting Period Required: No active accounting period is selected in the global scope. Please select an accounting period using the global scope selector in the top header before uploading or importing transaction worksheets."

        ];

    }



    // 2. Fetch period from Neon PostgreSQL periods table

    $globalPdo = getDbConnection();

    $stmt = $globalPdo->prepare("SELECT * FROM public.periods WHERE period_id = ?");

    $stmt->execute([(int)$periodId]);

    $p = $stmt->fetch(PDO::FETCH_ASSOC);



    if (!$p) {

        return [

            'ok'      => false,

            'message' => "Invalid Accounting Period: The selected period (ID: {$periodId}) does not exist. Please select a valid period from the global scope selector."

        ];

    }



    // 3. Authorization check

    if ($userId && function_exists('userCanAccessPeriod') && !userCanAccessPeriod((int)$periodId, $userId)) {

        return [

            'ok'      => false,

            'message' => "Authorization Error: You are not authorized to upload or import data into accounting period '{$p['period_name']}'."

        ];

    }



    // 4. Check period locking

    $isLocked = !empty($p['is_locked']) && ($p['is_locked'] === true || $p['is_locked'] === 't' || $p['is_locked'] == 1);

    if ($isLocked) {

        return [

            'ok'        => false,

            'is_locked' => true,

            'period'    => $p,

            'message'   => "The active accounting period '{$p['period_name']}' is LOCKED. Transaction data cannot be imported into a locked period. Please unlock it or switch periods in the global scope selector."

        ];

    }



    // 5. Check period status

    $status = strtoupper(trim($p['status'] ?? 'ACTIVE'));

    if ($status !== 'ACTIVE') {

        return [

            'ok'      => false,

            'period'  => $p,

            'message' => "The active accounting period '{$p['period_name']}' is CLOSED or INACTIVE. Please select an active open period from the global scope selector."

        ];

    }



    return [

        'ok'          => true,

        'period'      => $p,

        'period_id'   => (int)$p['period_id'],

        'period_code' => $p['period_code'] ?? ($p['period_name'] ?? ('P_' . $p['period_id'])),

        'period_name' => $p['period_name'],

        'start_date'  => $p['start_date'] ?? null,

        'end_date'    => $p['end_date'] ?? null,

        'is_locked'   => false

    ];

}



/**

 * Backward-compatible helper that delegates to authoritative period resolution.

 */

function resolveOrRegisterPeriod(?int $periodId = null, ?string $startDate = null, ?string $endDate = null, ?string $periodName = null, ?array $user = null): array {

    if ($periodId || empty($startDate) || empty($endDate)) {

        return getAuthoritativeUploadPeriod($periodId, $user);

    }

    // If explicit start and end dates match an existing period, reuse it

    $globalPdo = getDbConnection();

    $stmt = $globalPdo->prepare("SELECT * FROM public.periods WHERE start_date = ? AND end_date = ? ORDER BY period_id DESC LIMIT 1");

    $stmt->execute([$startDate, $endDate]);

    $p = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($p) {

        if (!empty($p['is_locked']) && ($p['is_locked'] === true || $p['is_locked'] === 't' || $p['is_locked'] == 1)) {

            return ['ok' => false, 'is_locked' => true, 'period' => $p, 'message' => "Selected accounting period '{$p['period_name']}' is LOCKED."];

        }

        return [

            'ok'          => true,

            'period'      => $p,

            'period_id'   => (int)$p['period_id'],

            'period_code' => $p['period_code'] ?? $p['period_name'],

            'period_name' => $p['period_name'],

            'start_date'  => $p['start_date'],

            'end_date'    => $p['end_date'],

            'reused'      => true

        ];

    }

    return getAuthoritativeUploadPeriod($periodId, $user);

}



/**

 * Automatically ensures public.saved_mappings exists within the customer's dedicated database.

 */

function ensureCustomerSavedMappingsTable(PDO $custPdo): void {

    static $ensured = [];

    $hash = spl_object_hash($custPdo);

    if (isset($ensured[$hash])) return;



    try {

        $custPdo->exec("

            CREATE TABLE IF NOT EXISTS public.saved_mappings (

                id BIGSERIAL PRIMARY KEY,

                company_code VARCHAR(50) NOT NULL DEFAULT '',

                target_table VARCHAR(100) NOT NULL,

                sheet_name VARCHAR(255) NOT NULL DEFAULT '',

                mapping JSONB NOT NULL,

                created_by BIGINT,

                created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP

            );



            CREATE UNIQUE INDEX IF NOT EXISTS idx_cust_saved_mappings_lookup 

            ON public.saved_mappings (LOWER(company_code), LOWER(target_table), LOWER(sheet_name));

        ");

        $ensured[$hash] = true;

    } catch (Throwable $e) {

        error_log("ensureCustomerSavedMappingsTable error: " . $e->getMessage());

    }

}



/**

 * Look up persistent saved column mapping strictly from the active customer's dedicated database,

 * scoped by company_code, target_table, and worksheet name.

 */

function getSavedMapping(?int $customerId, string $targetTable, ?string $sheetName = null, ?int $subCatId = null, ?string $companyCode = null, ?array $user = null): ?array {

    $targetTable = strtolower(trim($targetTable));

    $cleanSheet = $sheetName ? trim($sheetName) : '';



    try {

        $custDbContext = getUserCustomerDbContext($user, $customerId);

        $custPdo = $custDbContext['pdo'] ?? null;

        if (!$custPdo) return null;



        ensureCustomerSavedMappingsTable($custPdo);



        if (!$companyCode) {

            $orgContext = getActiveOrganizationContext();

            $companyCode = $orgContext['company_code'] ?? ($_SESSION['active_company_code'] ?? '');

        }

        $compCode = trim((string)$companyCode);



        // 1. Try exact match in customer DB: company_code + target_table + sheet_name

        if ($compCode !== '') {

            $stmt = $custPdo->prepare("

                SELECT mapping 

                FROM public.saved_mappings 

                WHERE LOWER(company_code) = LOWER(?) 

                  AND LOWER(target_table) = LOWER(?) 

                  AND (LOWER(COALESCE(sheet_name, '')) = LOWER(?) OR LOWER(COALESCE(sheet_name, '')) = LOWER(?))

                ORDER BY updated_at DESC 

                LIMIT 1

            ");

            $stmt->execute([$compCode, $targetTable, $cleanSheet, pathinfo($cleanSheet, PATHINFO_FILENAME)]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['mapping'])) {

                $m = is_array($row['mapping']) ? $row['mapping'] : json_decode($row['mapping'], true);

                if (!empty($m)) return $m;

            }



            // 2. Try match in customer DB: company_code + target_table (generic for this company)

            $stmt = $custPdo->prepare("

                SELECT mapping 

                FROM public.saved_mappings 

                WHERE LOWER(company_code) = LOWER(?) 

                  AND LOWER(target_table) = LOWER(?)

                ORDER BY updated_at DESC 

                LIMIT 1

            ");

            $stmt->execute([$compCode, $targetTable]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['mapping'])) {

                $m = is_array($row['mapping']) ? $row['mapping'] : json_decode($row['mapping'], true);

                if (!empty($m)) return $m;

            }

        } else {

            // Generic fallbacks only when company_code is not specified

            // 3. Fallback within this customer DB: target_table + sheet_name

            $stmt = $custPdo->prepare("

                SELECT mapping 

                FROM public.saved_mappings 

                WHERE LOWER(target_table) = LOWER(?)

                  AND (LOWER(COALESCE(sheet_name, '')) = LOWER(?) OR LOWER(COALESCE(sheet_name, '')) = LOWER(?))

                ORDER BY updated_at DESC 

                LIMIT 1

            ");

            $stmt->execute([$targetTable, $cleanSheet, pathinfo($cleanSheet, PATHINFO_FILENAME)]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['mapping'])) {

                $m = is_array($row['mapping']) ? $row['mapping'] : json_decode($row['mapping'], true);

                if (!empty($m)) return $m;

            }



            // 4. Fallback within this customer DB: target_table generic

            $stmt = $custPdo->prepare("

                SELECT mapping 

                FROM public.saved_mappings 

                WHERE LOWER(target_table) = LOWER(?)

                ORDER BY updated_at DESC 

                LIMIT 1

            ");

            $stmt->execute([$targetTable]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['mapping'])) {

                $m = is_array($row['mapping']) ? $row['mapping'] : json_decode($row['mapping'], true);

                if (!empty($m)) return $m;

            }

        }

    } catch (Throwable $e) {

        error_log("getSavedMapping customer DB error: " . $e->getMessage());

    }



    return null;

}



/**

 * Validates that no two source columns are mapped to the same canonical target column,

 * excluding '__IGNORE__'.

 *

 * @param array $mapping Associative array of [source_column => target_column]

 * @return array ['valid' => bool, 'duplicates' => array, 'message' => string]

 */

function validateMappingDuplicateTargets(array $mapping): array {

    $targetToSources = [];

    $duplicates = [];



    foreach ($mapping as $sourceCol => $targetCol) {

        $cleanTarget = trim((string)$targetCol);

        if ($cleanTarget === '' || $cleanTarget === '__IGNORE__') {

            continue;

        }



        $targetKey = strtolower($cleanTarget);

        if (!isset($targetToSources[$targetKey])) {

            $targetToSources[$targetKey] = [];

        }

        $targetToSources[$targetKey][] = (string)$sourceCol;

    }



    foreach ($targetToSources as $targetKey => $sources) {

        if (count($sources) > 1) {

            $duplicates[$targetKey] = $sources;

        }

    }



    if (!empty($duplicates)) {

        $details = [];

        foreach ($duplicates as $tgt => $srcs) {

            $details[] = "target '{$tgt}' assigned to multiple source columns (" . implode(', ', array_map(fn($s) => "'{$s}'", $srcs)) . ")";

        }

        return [

            'valid'      => false,

            'duplicates' => $duplicates,

            'message'    => 'Conflicting target column assignment detected: ' . implode('; ', $details) . '. Each canonical target column can only be mapped to one source column (or marked as __IGNORE__).'

        ];

    }



    return [

        'valid'      => true,

        'duplicates' => [],

        'message'    => ''

    ];

}



/**

 * =========================================================================

 * PHASE 2B — DATA INTEGRITY AND VALIDATION FUNCTIONS

 * =========================================================================

 */



/**

 * Validates a single numeric value against formatting rules and domain constraints.

 * Empty values (null, empty string, whitespace) are permitted unless the field is a business key.

 *

 * @param mixed $val Raw cell value

 * @param string $fieldName Target canonical field name

 * @param string $datasetKey Dataset key (e.g. '05A_BOM', '05B_ROUTING')

 * @param int $rowNum 1-based data row number

 * @param string $sheetName Sheet or file name

 * @param int|null $fileId File ID

 * @return array ['valid' => bool, 'is_empty' => bool, 'value' => mixed, 'error' => ?array]

 */

function cleanAndValidateNumericValue($val, string $fieldName, string $datasetKey, int $rowNum, string $sheetName, ?int $fileId = null): array {

    if ($val === null || trim((string)$val) === '') {

        return ['valid' => true, 'is_empty' => true, 'value' => null, 'error' => null];

    }



    $raw = trim((string)$val);

    // Strip standard thousands separators and currency symbols

    $clean = str_replace([',', ' ', '$', '€', '£', '₹'], '', $raw);



    if (!is_numeric($clean)) {

        return [

            'valid'    => false,

            'is_empty' => false,

            'value'    => $val,

            'error'    => [

                'upload_file_id' => $fileId,

                'sheet_name'     => $sheetName,

                'row_number'     => $rowNum,

                'field'          => $fieldName,

                'target_field'   => $fieldName,

                'source_value'   => $raw,

                'error_type'     => 'Malformed Numeric Value',

                'error_message'  => "Field '{$fieldName}' in row {$rowNum} contains malformed numeric value: '{$raw}'",

                'severity'       => 'Critical'

            ]

        ];

    }



    $num = (float)$clean;



    // Domain constraints

    // 1. BOM quantities: component quantity and parent quantity must be > 0

    if ($datasetKey === '05A_BOM') {

        if (in_array($fieldName, ['child_item_qty', 'quantity'], true) && $num <= 0) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $clean,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Quantity',

                    'error_message'  => "BOM component quantity for '{$fieldName}' in row {$rowNum} must be strictly greater than zero (found: {$raw})",

                    'severity'       => 'Critical'

                ]

            ];

        }

        if ($fieldName === 'parent_item_qty' && $num <= 0) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $clean,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Quantity',

                    'error_message'  => "BOM parent item quantity for '{$fieldName}' in row {$rowNum} must be strictly greater than zero (found: {$raw})",

                    'severity'       => 'Critical'

                ]

            ];

        }

    }



    // 2. Routing: hours and rates cannot be negative (< 0)

    if ($datasetKey === '05B_ROUTING') {

        if (in_array($fieldName, ['std_machine_hrs', 'std_labour_hrs', 'std_machine_hr_rate', 'std_labour_rate', 'std_conversion_cost'], true) && $num < 0) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $clean,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Routing Value',

                    'error_message'  => "Routing parameter '{$fieldName}' in row {$rowNum} cannot be negative (found: {$raw})",

                    'severity'       => 'Critical'

                ]

            ];

        }

    }



    // 3. Material Transaction: rates cannot be negative (< 0)

    if ($datasetKey === '06_MATERIAL_TRANSACTION') {

        if (in_array($fieldName, ['rate', 'std_rate', 'actual_rate', 'std_realisation_rate'], true) && $num < 0) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $clean,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Unit Rate',

                    'error_message'  => "Material transaction rate for '{$fieldName}' in row {$rowNum} cannot be negative (found: {$raw})",

                    'severity'       => 'Critical'

                ]

            ];

        }

    }



    // 4. Downtime: operating hours cannot be negative (< 0)

    if ($datasetKey === '07_DOWNTIME') {

        if (in_array($fieldName, ['rated_hrs', 'run_hrs', 'breakdown_hrs', 'idle_hrs', 'power_units_kwh'], true) && $num < 0) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $clean,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Downtime Value',

                    'error_message'  => "Downtime field '{$fieldName}' in row {$rowNum} cannot be negative (found: {$raw})",

                    'severity'       => 'Critical'

                ]

            ];

        }

    }



    // Sales dataset numeric precision / overflow validation (migration 018 public.sales schema)
    if ($datasetKey === '10_SALES') {
        $precisionMap = [
            'iqtyout'        => [20, 6],
            'irate'          => [20, 6],
            'disc'           => [20, 6],
            'invoice_amt'    => [20, 6],
            'iamount'        => [20, 6],
            'tool_cost'      => [20, 6],
            'transport_cost' => [20, 6],
            'cgst_amt'       => [20, 6],
            'sgst_amt'       => [20, 6],
            'igst_amt'       => [20, 6],
            'cgst_rt'        => [12, 6],
            'sgst_rate'      => [12, 6],
            'igst_rt'        => [12, 6],
        ];
        if (isset($precisionMap[$fieldName])) {
            [$prec, $scale] = $precisionMap[$fieldName];
            $maxIntDigits = $prec - $scale;

            // Pure decimal-string normalization (no PHP float rounding/truncation)
            $norm = normalizeSalesDecimalString($clean);
            if ($norm === null) {
                return [
                    'valid'    => false,
                    'is_empty' => false,
                    'value'    => $raw,
                    'error'    => [
                        'upload_file_id' => $fileId,
                        'sheet_name'     => $sheetName,
                        'row_number'     => $rowNum,
                        'field'          => $fieldName,
                        'target_field'   => $fieldName,
                        'source_value'   => $raw,
                        'error_type'     => 'Malformed Numeric Value',
                        'error_message'  => "Field '{$fieldName}' in row {$rowNum} contains malformed numeric value: '{$raw}'",
                        'severity'       => 'Critical'
                    ]
                ];
            }

            $unsignedNorm = ltrim($norm, '+-');
            $normParts = explode('.', $unsignedNorm, 2);
            $intDigits = ltrim($normParts[0], '0');
            if ($intDigits === '') {
                $intDigits = '0';
            }
            $fracDigitsRaw = $normParts[1] ?? '';
            $meaningfulFrac = rtrim($fracDigitsRaw, '0');

            // Reject integer overflow using exact string digit count (never float pow)
            if ($intDigits !== '0' && strlen($intDigits) > $maxIntDigits) {
                return [
                    'valid'    => false,
                    'is_empty' => false,
                    'value'    => $raw,
                    'error'    => [
                        'upload_file_id' => $fileId,
                        'sheet_name'     => $sheetName,
                        'row_number'     => $rowNum,
                        'field'          => $fieldName,
                        'target_field'   => $fieldName,
                        'source_value'   => $raw,
                        'error_type'     => 'Numeric Overflow',
                        'error_message'  => "Field '{$fieldName}' in row {$rowNum} exceeds NUMERIC({$prec},{$scale}) range (found: {$raw})",
                        'severity'       => 'Critical'
                    ]
                ];
            }

            // Reject genuine excess decimal places (never silently round or truncate)
            if (strlen($meaningfulFrac) > $scale) {
                return [
                    'valid'    => false,
                    'is_empty' => false,
                    'value'    => $raw,
                    'error'    => [
                        'upload_file_id' => $fileId,
                        'sheet_name'     => $sheetName,
                        'row_number'     => $rowNum,
                        'field'          => $fieldName,
                        'target_field'   => $fieldName,
                        'source_value'   => $raw,
                        'error_type'     => 'Precision Exceeded',
                        'error_message'  => "Field '{$fieldName}' in row {$rowNum} exceeds the maximum supported {$scale} decimal places for NUMERIC({$prec},{$scale}) (found: {$raw})",
                        'severity'       => 'Critical'
                    ]
                ];
            }

            // Preserve trailing zeros up to column scale when no IEEE-754 noise was stripped
            $clean = $norm;
            if (strlen($fracDigitsRaw) > $scale) {
                $signPrefix = str_starts_with($norm, '-') ? '-' : '';
                $clean = $signPrefix . $intDigits . ($meaningfulFrac !== '' ? ('.' . $meaningfulFrac) : '');
            }
        }
    }

    return ['valid' => true, 'is_empty' => false, 'value' => $clean, 'error' => null];

}

/**
 * Pure decimal-string normalizer for Excel XML numeric values (zero binary float arithmetic).
 *   1. Expands scientific notation (e.g. 1.5E-5 -> 0.000015) using exact digit shifting.
 *   2. Distinguishes IEEE-754 binary64 serialization artefacts from real decimal digits:
 *      ONLY when total significant digits >= 15 and the fractional tail ends in either:
 *        - 5+ zeros followed by 1..2 noise digits (e.g. 2136.1655000000001 -> 2136.1655)
 *        - 5+ nines followed by optional digit   (e.g. 17687.450339999999 -> 17687.45034)
 *      Genuine excess decimals (e.g. 123.1234567) are NEVER rounded or truncated.
 *   3. Preserves trailing zeros when no artefact stripping occurs (e.g. 2136.165500).
 */
function normalizeSalesDecimalString(string $input): ?string {
    $s = trim($input);
    if ($s === '') {
        return null;
    }

    // Match optional sign, decimal digits, optional exponent
    if (!preg_match('/^([+-])?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $s, $m)) {
        return null;
    }

    $sign = ($m[1] ?? '') === '-' ? '-' : '';
    $intRaw = $m[2] !== '' ? $m[2] : '0';
    $fracRaw = ($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? '');
    $exp = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0;

    if ($exp !== 0) {
        if (abs($exp) > 100) {
            return null;
        }
        $digits = $intRaw . $fracRaw;
        $decPos = strlen($intRaw) + $exp;
        if ($decPos <= 0) {
            $intPart = '0';
            $fracPart = str_repeat('0', -$decPos) . $digits;
        } elseif ($decPos >= strlen($digits)) {
            $intPart = $digits . str_repeat('0', $decPos - strlen($digits));
            $fracPart = '';
        } else {
            $intPart = substr($digits, 0, $decPos);
            $fracPart = substr($digits, $decPos);
        }
    } else {
        $intPart = $intRaw;
        $fracPart = $fracRaw;
    }

    $intNorm = ltrim($intPart, '0');
    if ($intNorm === '') {
        $intNorm = '0';
    }

    // Count total significant decimal digits (IEEE-754 double serialization carries ~15-17 digits)
    $sigDigits = strlen(($intNorm === '0' ? '' : $intNorm) . ($intNorm === '0' ? ltrim($fracPart, '0') : $fracPart));
    if ($sigDigits >= 15 && $fracPart !== '') {
        // Case A: ...00000[1-9]{1,2} tail noise
        if (preg_match('/^(.*?)0{5,}[1-9]{1,2}$/', $fracPart, $zm)) {
            $fracPart = rtrim($zm[1], '0');
        }
        // Case B: ...99999[0-9]? tail noise -> exact decimal-string +1 carry (no float!)
        elseif (preg_match('/^(.*?)9{5,}[0-9]?$/', $fracPart, $nm)) {
            $prefix = $nm[1];
            $carry = 1;
            $fracChars = str_split($prefix);
            for ($i = count($fracChars) - 1; $i >= 0 && $carry > 0; $i--) {
                $d = (int)$fracChars[$i] + $carry;
                if ($d === 10) {
                    $fracChars[$i] = '0';
                    $carry = 1;
                } else {
                    $fracChars[$i] = (string)$d;
                    $carry = 0;
                }
            }
            $fracPart = rtrim(implode('', $fracChars), '0');
            if ($carry > 0) {
                $intChars = str_split($intNorm);
                for ($i = count($intChars) - 1; $i >= 0 && $carry > 0; $i--) {
                    $d = (int)$intChars[$i] + $carry;
                    if ($d === 10) {
                        $intChars[$i] = '0';
                        $carry = 1;
                    } else {
                        $intChars[$i] = (string)$d;
                        $carry = 0;
                    }
                }
                $intNorm = ($carry > 0 ? '1' : '') . implode('', $intChars);
            }
        }
    }

    // Avoid "-0"
    if ($intNorm === '0' && ($fracPart === '' || trim($fracPart, '0') === '')) {
        $sign = '';
    }

    return $sign . $intNorm . ($fracPart !== '' ? ('.' . $fracPart) : '');
}



/**

 * Validates a date value and checks accounting-period boundaries for transaction datasets.

 *

 * @param mixed $val Raw date value

 * @param string $fieldName Field name

 * @param array|null $accountingPeriod Active period array

 * @param bool $isTransactionSheet Whether this dataset is a transaction dataset

 * @param int $rowNum 1-based data row number

 * @param string $sheetName Sheet or file name

 * @param int|null $fileId File ID

 * @return array ['valid' => bool, 'is_empty' => bool, 'value' => ?string, 'error' => ?array]

 */

function cleanAndValidateDateValue($val, string $fieldName, ?array $accountingPeriod, bool $isTransactionSheet, int $rowNum, string $sheetName, ?int $fileId = null): array {

    if ($val === null || trim((string)$val) === '') {

        return ['valid' => true, 'is_empty' => true, 'value' => null, 'error' => null];

    }



    $raw = trim((string)$val);

    $normalized = null;



    // Excel serial date integer (e.g. 45123)

    if (is_numeric($raw) && (float)$raw > 20000 && (float)$raw < 90000 && strpos($raw, '.') === false) {

        $ts = ((float)$raw - 25569) * 86400;

        $normalized = gmdate('Y-m-d', (int)$ts);

    } else {

        // Match YYYY-MM-DD or YYYY/MM/DD

        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $raw, $m)) {

            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {

                $normalized = sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);

            }

        } elseif (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $raw, $m)) {

            // Assume DD-MM-YYYY or DD/MM/YYYY

            if (checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {

                $normalized = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);

            }

        } else {

            $norm = normalizeExcelDate($raw);

            if ($norm && preg_match('/^\d{4}-\d{2}-\d{2}$/', $norm)) {

                $parts = explode('-', $norm);

                if (checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {

                    $normalized = $norm;

                }

            }

        }

    }



    if (!$normalized) {

        return [

            'valid'    => false,

            'is_empty' => false,

            'value'    => $raw,

            'error'    => [

                'upload_file_id' => $fileId,

                'sheet_name'     => $sheetName,

                'row_number'     => $rowNum,

                'field'          => $fieldName,

                'target_field'   => $fieldName,

                'source_value'   => $raw,

                'error_type'     => 'Malformed Date Format',

                'error_message'  => "Field '{$fieldName}' in row {$rowNum} contains malformed or unparseable date value: '{$raw}'",

                'severity'       => 'Critical'

            ]

        ];

    }



    // Check accounting period boundaries for transaction sheets (exempt master data and standard cost revision dates)

    if ($isTransactionSheet && $fieldName !== 'std_revision_date' && $fieldName !== 'inv_dt' && $accountingPeriod && !empty($accountingPeriod['start_date']) && !empty($accountingPeriod['end_date'])) {

        $pStart = $accountingPeriod['start_date'];

        $pEnd = $accountingPeriod['end_date'];

        if ($normalized < $pStart || $normalized > $pEnd) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $normalized,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Date Outside Period Range',

                    'error_message'  => "Transaction date '{$raw}' ({$normalized}) in row {$rowNum} falls outside active accounting period ({$pStart} to {$pEnd})",

                    'severity'       => 'Critical'

                ]

            ];

        }

    }



    return ['valid' => true, 'is_empty' => false, 'value' => $normalized, 'error' => null];

}



/**

 * Validates domain enumerations where defined in canonical models.

 */

function cleanAndValidateEnumeration($val, string $fieldName, string $datasetKey, int $rowNum, string $sheetName, ?int $fileId = null): array {

    if ($val === null || trim((string)$val) === '') {

        return ['valid' => true, 'is_empty' => true, 'value' => null, 'error' => null];

    }



    $raw = trim((string)$val);



    if ($datasetKey === '08_FINANCE_TRANSACTION' && $fieldName === 'oh_behaviour') {

        $allowed = ['fixed', 'variable', 'semi-variable'];

        $clean = strtolower($raw);

        if (!in_array($clean, $allowed, true)) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $raw,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Enumeration Value',

                    'error_message'  => "Overhead behaviour '{$raw}' in row {$rowNum} is invalid. Allowed values: Fixed, Variable, Semi-Variable",

                    'severity'       => 'Critical'

                ]

            ];

        }

        return ['valid' => true, 'is_empty' => false, 'value' => ucwords($clean), 'error' => null];

    }



    if ($datasetKey === '09_TRIAL_BALANCE' && in_array($fieldName, ['opening_balance_sign_d_c', 'closing_balance_sign_d_c'], true)) {

        $allowed = ['d', 'c', 'dr', 'cr'];

        $clean = strtolower($raw);

        if (!in_array($clean, $allowed, true)) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $raw,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Enumeration Value',

                    'error_message'  => "Balance sign '{$raw}' in row {$rowNum} is invalid. Expected 'D' or 'C'",

                    'severity'       => 'Critical'

                ]

            ];

        }

        return ['valid' => true, 'is_empty' => false, 'value' => strtoupper($raw), 'error' => null];

    }



    if ($datasetKey === '04_COST_CENTER_MASTER' && $fieldName === 'is_production') {

        $clean = strtolower($raw);

        if (!in_array($clean, ['0', '1', 'true', 'false', 'yes', 'no'], true)) {

            return [

                'valid'    => false,

                'is_empty' => false,

                'value'    => $raw,

                'error'    => [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => $fieldName,

                    'target_field'   => $fieldName,

                    'source_value'   => $raw,

                    'error_type'     => 'Invalid Boolean Value',

                    'error_message'  => "Production flag '{$raw}' in row {$rowNum} is invalid. Expected 1/0 or Yes/No",

                    'severity'       => 'Critical'

                ]

            ];

        }

        $valBool = in_array($clean, ['1', 'true', 'yes'], true) ? 1 : 0;

        return ['valid' => true, 'is_empty' => false, 'value' => $valBool, 'error' => null];

    }



    return ['valid' => true, 'is_empty' => false, 'value' => $raw, 'error' => null];

}



/**

 * Detects circular references in BOMs using a directed graph DFS algorithm.

 * Checks immediate self-loops and multi-node cycles without starting recursive costing calculations.

 * Allows Diamond DAGs (shared components) without false positives.

 *

 * @param array $bomEdges Array of ['parent' => string, 'child' => string, 'row' => int, 'sheet' => string, 'file_id' => int]

 * @param PDO|null $custPdo Optional customer DB connection to include existing BOM edges

 * @param string $companyCode Optional active company code

 * @return array ['has_cycle' => bool, 'cycle' => array, 'error' => string, 'detail' => ?array]

 */

function detectCircularBomReferences(array $bomEdges, ?PDO $custPdo = null, string $companyCode = ''): array {

    $adj = [];

    $edgeMeta = [];



    // Load existing customer DB BOM edges if available

    if ($custPdo !== null && !empty($companyCode)) {

        try {

            $chkTable = $custPdo->query("SELECT to_regclass('public.bom')")->fetchColumn();

            if ($chkTable) {

                $stmt = $custPdo->prepare("SELECT parent_item_code, item_code FROM public.bom WHERE company_code = ?");

                $stmt->execute([$companyCode]);

                while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {

                    $p = trim((string)($r['parent_item_code'] ?? ''));

                    $c = trim((string)($r['item_code'] ?? ''));

                    if ($p !== '' && $c !== '') {

                        $adj[$p][] = $c;

                    }

                }

            }

        } catch (Throwable $e) {

            // Table might not exist yet, which is normal for initial customer provisioning

        }

    }



    // Add edges from current upload batch

    foreach ($bomEdges as $e) {

        $p = trim((string)($e['parent'] ?? ''));

        $c = trim((string)($e['child'] ?? ''));

        if ($p === '' || $c === '') {

            continue;

        }



        // Direct self-loop detection

        if ($p === $c) {

            return [

                'has_cycle' => true,

                'cycle'     => [$p, $p],

                'error'     => "Circular BOM reference detected: Item '{$p}' references itself directly as a component.",

                'detail'    => [

                    'upload_file_id' => $e['file_id'] ?? null,

                    'sheet_name'     => $e['sheet'] ?? '05.A_BOM',

                    'row_number'     => $e['row'] ?? 0,

                    'field'          => 'item_code',

                    'target_field'   => 'item_code',

                    'source_value'   => $c,

                    'error_type'     => 'Circular BOM Reference',

                    'error_message'  => "Circular BOM reference detected in row " . ($e['row'] ?? 0) . ": Item '{$p}' references itself directly.",

                    'severity'       => 'Critical'

                ]

            ];

        }



        $adj[$p][] = $c;

        $edgeKey = "{$p}->{$c}";

        if (!isset($edgeMeta[$edgeKey])) {

            $edgeMeta[$edgeKey] = $e;

        }

    }



    // DFS with 3-state tracking: unvisited (not in $visited), in current recursion stack ($recStack), fully processed ($visited)

    $visited = [];

    $recStack = [];

    $cycleFound = null;



    $dfs = function($node, &$visited, &$recStack, &$path) use (&$dfs, $adj, &$cycleFound) {

        $visited[$node] = true;

        $recStack[$node] = true;

        $path[] = $node;



        if (!empty($adj[$node])) {

            foreach ($adj[$node] as $child) {

                if (!isset($visited[$child])) {

                    if ($dfs($child, $visited, $recStack, $path)) {

                        return true;

                    }

                } elseif (!empty($recStack[$child])) {

                    // Cycle detected!

                    $idx = array_search($child, $path, true);

                    $cyclePath = array_slice($path, $idx);

                    $cyclePath[] = $child;

                    $cycleFound = $cyclePath;

                    return true;

                }

            }

        }



        array_pop($path);

        $recStack[$node] = false;

        return false;

    };



    foreach (array_keys($adj) as $node) {

        if (!isset($visited[$node])) {

            $path = [];

            if ($dfs($node, $visited, $recStack, $path)) {

                $cycleStr = implode(' -> ', $cycleFound);

                $firstEdgeKey = ($cycleFound[0] ?? '') . '->' . ($cycleFound[1] ?? '');

                $meta = $edgeMeta[$firstEdgeKey] ?? ($bomEdges[0] ?? []);



                return [

                    'has_cycle' => true,

                    'cycle'     => $cycleFound,

                    'error'     => "Circular BOM reference detected: {$cycleStr}",

                    'detail'    => [

                        'upload_file_id' => $meta['file_id'] ?? null,

                        'sheet_name'     => $meta['sheet'] ?? '05.A_BOM',

                        'row_number'     => $meta['row'] ?? 0,

                        'field'          => 'item_code',

                        'target_field'   => 'item_code',

                        'source_value'   => $cycleFound[1] ?? '',

                        'error_type'     => 'Circular BOM Reference',

                        'error_message'  => "Circular BOM cycle detected: {$cycleStr}. Costing recursion blocked.",

                        'severity'       => 'Critical'

                    ]

                ];

            }

        }

    }



    return ['has_cycle' => false, 'cycle' => [], 'error' => '', 'detail' => null];

}



/**

 * Validates master-data relationships and produces non-blocking Warnings.

 * Legitimate import dependencies are respected: missing master records in phased imports

 * produce actionable warnings alerting users that downstream costing requires them,

 * without aborting the import.

 *

 * @param array $rows Mapped row data

 * @param string $targetTable Canonical target table name

 * @param PDO|null $custPdo Customer database PDO

 * @param string $companyCode Active company code

 * @param array $batchMasterItems Item Master items present in the current upload batch ['ITEM_CODE' => ['uom' => ...]]

 * @param int $fileId File ID

 * @param string $sheetName Sheet name

 * @return array Array of warning arrays

 */

function validateDatasetRelationships(array $rows, string $targetTable, ?PDO $custPdo, string $companyCode, array $batchMasterItems, int $fileId, string $sheetName): array {

    $warnings = [];



    // Pre-query existing customer database master records if available

    $existingItems = [];

    $existingWorkCenters = [];

    $existingCostCenters = [];

    $existingParties = [];

    $existingRoutings = [];



    if ($custPdo !== null) {

        try {

            if ($custPdo->query("SELECT to_regclass('public.items')")->fetchColumn()) {

                $q = $custPdo->prepare("SELECT item_code, unit_of_measure FROM public.items WHERE company_code = ?");

                $q->execute([$companyCode]);

                while ($r = $q->fetch(PDO::FETCH_ASSOC)) {

                    $existingItems[strtoupper(trim($r['item_code']))] = [

                        'uom' => trim((string)($r['unit_of_measure'] ?? ''))

                    ];

                }

            }

            if ($custPdo->query("SELECT to_regclass('public.work_centers')")->fetchColumn()) {

                $q = $custPdo->prepare("SELECT wc_code FROM public.work_centers WHERE company_code = ?");

                $q->execute([$companyCode]);

                while ($r = $q->fetch(PDO::FETCH_ASSOC)) {

                    $existingWorkCenters[strtoupper(trim($r['wc_code']))] = true;

                }

            }

            // Shared global Cost Center Master lives centrally in cost360-neon-local (plant_id IS NULL)
            try {
                $globalCcPdo = getDbConnection();
                if ($globalCcPdo->query("SELECT to_regclass('public.cost_center_master')")->fetchColumn()) {
                    $q = $globalCcPdo->query("SELECT cost_center_code AS cc_code FROM public.cost_center_master WHERE plant_id IS NULL");
                    while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                        $existingCostCenters[strtoupper(trim((string)$r['cc_code']))] = true;
                    }
                }
            } catch (Throwable $ccErr) {
                error_log("Global cost_center_master check skipped: " . $ccErr->getMessage());
            }

            if ($custPdo->query("SELECT to_regclass('public.party_master')")->fetchColumn()) {

                $q = $custPdo->prepare("SELECT party_code FROM public.party_master WHERE company_code = ?");

                $q->execute([$companyCode]);

                while ($r = $q->fetch(PDO::FETCH_ASSOC)) {

                    $existingParties[strtoupper(trim($r['party_code']))] = true;

                }

            }

            if ($custPdo->query("SELECT to_regclass('public.routing')")->fetchColumn()) {

                $q = $custPdo->prepare("SELECT DISTINCT product_code FROM public.routing WHERE company_code = ?");

                $q->execute([$companyCode]);

                while ($r = $q->fetch(PDO::FETCH_ASSOC)) {

                    $existingRoutings[strtoupper(trim($r['product_code']))] = true;

                }

            }

        } catch (Throwable $e) {

            // Customer tables may not yet be provisioned

        }

    }



    // Merge batch items with existing customer DB items

    $allKnownItems = array_merge($existingItems, $batchMasterItems);



    foreach ($rows as $r) {

        $rowNum = $r['_row_number'] ?? 0;

        $data = $r['_mapped_data'] ?? [];



        if ($targetTable === 'bom') {

            $parentCode = strtoupper(trim((string)($data['parent_item_code'] ?? '')));

            $childCode = strtoupper(trim((string)($data['item_code'] ?? '')));

            $bomUom = trim((string)($data['uom'] ?? ''));



            // Check component item in Item Master

            if ($childCode !== '' && !isset($allKnownItems[$childCode])) {

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'item_code',

                    'target_field'   => 'item_code',

                    'source_value'   => $childCode,

                    'error_type'     => 'Missing Master Reference',

                    'error_message'  => "BOM component item '{$childCode}' in row {$rowNum} does not exist in Item Master. Ensure master record is uploaded prior to running downstream costing.",

                    'severity'       => 'Warning'

                ];

            } elseif ($childCode !== '' && isset($allKnownItems[$childCode])) {

                // Check UOM consistency

                $masterUom = trim((string)($allKnownItems[$childCode]['uom'] ?? ''));

                if ($bomUom !== '' && $masterUom !== '' && strtolower($bomUom) !== strtolower($masterUom)) {

                    $warnings[] = [

                        'upload_file_id' => $fileId,

                        'sheet_name'     => $sheetName,

                        'row_number'     => $rowNum,

                        'field'          => 'uom',

                        'target_field'   => 'uom',

                        'source_value'   => $bomUom,

                        'error_type'     => 'Inconsistent Unit of Measure',

                        'error_message'  => "UOM inconsistency for component '{$childCode}' in row {$rowNum}: BOM specifies '{$bomUom}', Item Master specifies '{$masterUom}'.",

                        'severity'       => 'Warning'

                    ];

                }

            }



            // Check parent routing

            if ($parentCode !== '' && !isset($existingRoutings[$parentCode])) {

                $existingRoutings[$parentCode] = true;

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'parent_item_code',

                    'target_field'   => 'parent_item_code',

                    'source_value'   => $parentCode,

                    'error_type'     => 'Missing Routing Input',

                    'error_message'  => "Parent item '{$parentCode}' in row {$rowNum} does not have a routing defined in customer database. Downstream costing will require routing inputs.",

                    'severity'       => 'Warning'

                ];

            }

        } elseif ($targetTable === 'routing') {

            $productCode = strtoupper(trim((string)($data['product_code'] ?? '')));

            $ccCode = strtoupper(trim((string)($data['cc_code'] ?? '')));



            if ($productCode !== '' && !isset($allKnownItems[$productCode])) {

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'product_code',

                    'target_field'   => 'product_code',

                    'source_value'   => $productCode,

                    'error_type'     => 'Missing Master Reference',

                    'error_message'  => "Routing product '{$productCode}' in row {$rowNum} does not exist in Item Master. Ensure master record is uploaded prior to running downstream costing.",

                    'severity'       => 'Warning'

                ];

            }

            if ($ccCode !== '' && !empty($existingCostCenters) && !isset($existingCostCenters[$ccCode])) {

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'cc_code',

                    'target_field'   => 'cc_code',

                    'source_value'   => $ccCode,

                    'error_type'     => 'Missing Master Reference',

                    'error_message'  => "Referenced cost center '{$ccCode}' in row {$rowNum} does not exist in Cost Center Master.",

                    'severity'       => 'Warning'

                ];

            }

        } elseif ($targetTable === 'material_transaction') {

            $itemCode = strtoupper(trim((string)($data['item_code'] ?? '')));

            $partyCode = strtoupper(trim((string)($data['party_code'] ?? '')));



            if ($itemCode !== '' && !isset($allKnownItems[$itemCode])) {

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'item_code',

                    'target_field'   => 'item_code',

                    'source_value'   => $itemCode,

                    'error_type'     => 'Missing Master Reference',

                    'error_message'  => "Material transaction item '{$itemCode}' in row {$rowNum} does not exist in Item Master.",

                    'severity'       => 'Warning'

                ];

            }

            if ($partyCode !== '' && !empty($existingParties) && !isset($existingParties[$partyCode])) {

                $warnings[] = [

                    'upload_file_id' => $fileId,

                    'sheet_name'     => $sheetName,

                    'row_number'     => $rowNum,

                    'field'          => 'party_code',

                    'target_field'   => 'party_code',

                    'source_value'   => $partyCode,

                    'error_type'     => 'Missing Master Reference',

                    'error_message'  => "Referenced party '{$partyCode}' in row {$rowNum} does not exist in Party Master.",

                    'severity'       => 'Warning'

                ];

            }

        }

    }



    return $warnings;

}



/**

 * Comprehensive pre-import data integrity validation across all files selected in an import run.

 * Executes BEFORE any writes to customer business tables.

 *

 * @param PDO $custPdo Customer database PDO

 * @param int $uploadId Upload ID

 * @param array $files Selected upload_files records

 * @param array $user Authenticated user

 * @param array $orgContext Organization context (company_code, customer_code, etc.)

 * @param array|null $accountingPeriod Active period array

 * @return array ['valid' => bool, 'blocking_errors' => array, 'warnings' => array, 'bom_edges' => array]

 */

function validateImportBatchIntegrity(PDO $custPdo, int $uploadId, array $files, array $user, array $orgContext, ?array $accountingPeriod, array $groupClassificationsByFile = []): array {

    $defs = getFinalizedCategoryDefinitions();

    $companyCode = $orgContext['company_code'] ?? '';

    $customerId = (int)($user['customer_id'] ?? 1);



    $blockingErrors = [];

    $warnings = [];

    $bomEdges = [];

    $batchMasterItems = [];

    $parsedFileBatches = [];



    // PASS 1: Parse all files, extract headers, apply mappings, and collect Item Master items

    foreach ($files as $f) {

        $fileId = (int)$f['id'];

        $storagePath = $f['storage_path'] ?? '';

        $sheetName = $f['sheet_name'] ?: pathinfo($f['original_name'], PATHINFO_FILENAME);

        $subCatId = $f['sub_category_id'] ? (int)$f['sub_category_id'] : null;



        if (!file_exists($storagePath)) {

            continue;

        }



        // Determine target entity table

        $targetTable = 'items';

        if ($subCatId) {

            $tName = dbQuery("

                SELECT te.table_name 

                FROM public.sub_categories sc 

                JOIN public.target_entities te ON te.id = sc.target_entity_id 

                WHERE sc.id = ?

            ", [$subCatId])->fetchColumn();

            if ($tName) {

                $targetTable = normalizeCanonicalTableName($tName);

            }

        }



        // Match category definition

        $catDef = null;

        foreach ($defs as $d) {

            if ($d['target_table'] === $targetTable || $d['sheet_name'] === $sheetName) {

                $catDef = $d;

                break;

            }

        }

        if (!$catDef) {

            $catDef = $defs['01_ITEM_PRODUCT_MASTER'];

        }



        $datasetKey = $catDef['key'] ?? '';

        $isTransaction = !isMasterDataset($targetTable);



        // Load custom mapping or exact contract

        $fileMapping = json_decode($f['column_mappings'] ?? '[]', true) ?: [];

        if (empty($fileMapping)) {

            $saved = getSavedMapping($customerId, $targetTable, $sheetName, $subCatId, $companyCode, $user) ?: [];

            if (!empty($saved) && !empty($headers)) {

                $cleanHeaders = array_map(fn($h) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $h)))), $headers);

                $savedKeys = array_map(fn($k) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $k)))), array_keys($saved));

                if (!empty(array_intersect($cleanHeaders, $savedKeys))) {

                    $fileMapping = $saved;

                }

            }

        }



        // Parse rows

        $ext = strtolower($f['file_type'] ?? pathinfo($storagePath, PATHINFO_EXTENSION));

        $rawRows = [];

        $headers = json_decode($f['headers'] ?? '[]', true) ?: [];



        $rawRows = [];
        $rowNumbers = [];

        if ($ext === 'xlsx' || $ext === 'xls') {

            $parsed = parseXlsxSheetRows($storagePath, $sheetName);

            if (!empty($parsed['headers'])) {

                $headers = $parsed['headers'];

            }

            $rawRows = $parsed['rows'];
            $rowNumbers = $parsed['row_numbers'] ?? [];

        } elseif ($ext === 'csv') {

            $h = fopen($storagePath, 'rb');

            if ($h !== false) {

                $rHeaders = fgetcsv($h);

                if ($rHeaders !== false) {

                    $headers = array_map('trim', $rHeaders);

                }

                while (($line = fgetcsv($h)) !== false) {

                    $rawRows[] = $line;

                }

                fclose($h);

            }

        }



        if (empty($rawRows)) {

            continue;

        }



        $fileGroupCls = $groupClassificationsByFile[$fileId] ?? null;
        $mappedRows = [];

        foreach ($rawRows as $rowIdx => $row) {

            $rowNum = $rowNumbers[$rowIdx] ?? ($rowIdx + 2);
            if (!empty($fileGroupCls) && isset($fileGroupCls[$rowNum])) {
                $clsType = $fileGroupCls[$rowNum]['classification'] ?? 'VALID';
                if ($clsType === 'GROUP_HEADER' || $clsType === 'EXCLUDED') {
                    continue;
                }
            }



            // Skip empty rows

            if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {

                continue;

            }

            // Skip instruction rows

            $nonEmpty = array_values(array_filter($row, fn($v) => trim((string)$v) !== ''));

            if (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')')) {

                continue;

            }



            $mappedData = [];

            $sourceRowMap = [];



            foreach ($headers as $colIdx => $hName) {

                $cleanH = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $hName))));

                $val = isset($row[$colIdx]) ? trim((string)$row[$colIdx]) : null;

                if ($val === '') {

                    $val = null;

                }

                $sourceRowMap[$cleanH] = $val;

                $sourceRowMap[$hName] = $val;



                $destCol = $fileMapping[$hName] ?? ($fileMapping[$cleanH] ?? $cleanH);

                if ($destCol === '__IGNORE__') {

                    continue;

                }

                $mappedData[$destCol] = $val;

            }



            // Compatibility aliases

            if ($targetTable === 'bom') {

                if (empty($mappedData['item_code']) && !empty($sourceRowMap['child_item_code'])) {

                    $mappedData['item_code'] = $sourceRowMap['child_item_code'];

                }

            } elseif ($targetTable === 'routing') {

                if (empty($mappedData['product_code']) && !empty($sourceRowMap['item_code'])) {

                    $mappedData['product_code'] = $sourceRowMap['item_code'];

                }

            }



            $mappedRows[] = [

                '_row_number'   => $rowNum,

                '_raw_row'      => $row,

                '_source_map'   => $sourceRowMap,

                '_mapped_data'  => $mappedData

            ];



            // If Item Master, collect item_code and uom

            if ($targetTable === 'items' && !empty($mappedData['item_code'])) {

                $codeKey = strtoupper(trim((string)$mappedData['item_code']));

                $batchMasterItems[$codeKey] = [

                    'uom' => trim((string)($mappedData['unit_of_measure'] ?? ''))

                ];

            }

        }



        $parsedFileBatches[] = [

            'file'          => $f,

            'file_id'       => $fileId,

            'sheet_name'    => $sheetName,

            'target_table'  => $targetTable,

            'cat_def'       => $catDef,

            'dataset_key'   => $datasetKey,

            'is_transaction'=> $isTransaction,

            'headers'       => $headers,

            'file_mapping'  => $fileMapping,

            'mapped_rows'   => $mappedRows

        ];

    }



    // PASS 2: Validate each row's data integrity

    foreach ($parsedFileBatches as $batch) {

        $fileId = $batch['file_id'];

        $sheetName = $batch['sheet_name'];

        $targetTable = $batch['target_table'];

        $catDef = $batch['cat_def'];

        $datasetKey = $batch['dataset_key'];

        $isTransaction = $batch['is_transaction'];

        $numericFields = $catDef['numeric_fields'] ?? [];

        $dateFields = $catDef['date_fields'] ?? [];

        $businessKeys = $catDef['business_key'] ?? [];



        foreach ($batch['mapped_rows'] as $r) {

            $rowNum = $r['_row_number'];

            $data = $r['_mapped_data'];



            // 1. Business key presence on actual data row:

            // If primary business key is completely blank on the row, reject row

            foreach ($businessKeys as $bk) {

                if ($bk === 'period_id') continue;

                if (!isset($data[$bk]) || trim((string)$data[$bk]) === '') {

                    $blockingErrors[] = [

                        'upload_file_id' => $fileId,

                        'sheet_name'     => $sheetName,

                        'row_number'     => $rowNum,

                        'field'          => $bk,

                        'target_field'   => $bk,

                        'source_value'   => null,

                        'error_type'     => 'Missing Business Key',

                        'error_message'  => "Business key '{$bk}' in row {$rowNum} is empty or missing.",

                        'severity'       => 'Critical'

                    ];

                }

            }



            // 2. Numeric fields validation

            foreach ($numericFields as $numField) {

                if (isset($data[$numField])) {

                    $numValRes = cleanAndValidateNumericValue($data[$numField], $numField, $datasetKey, $rowNum, $sheetName, $fileId);

                    if (!$numValRes['valid']) {

                        $blockingErrors[] = $numValRes['error'];

                    }

                }

            }



            // 3. Date fields validation

            foreach ($dateFields as $dtField) {

                if (isset($data[$dtField])) {

                    $dtValRes = cleanAndValidateDateValue($data[$dtField], $dtField, $accountingPeriod, $isTransaction, $rowNum, $sheetName, $fileId);

                    if (!$dtValRes['valid']) {

                        $blockingErrors[] = $dtValRes['error'];

                    }

                }

            }



            // 4. Enumeration fields validation

            $enumValRes = cleanAndValidateEnumeration($data['oh_behaviour'] ?? null, 'oh_behaviour', $datasetKey, $rowNum, $sheetName, $fileId);

            if (!$enumValRes['valid']) {

                $blockingErrors[] = $enumValRes['error'];

            }

            $enumValRes2 = cleanAndValidateEnumeration($data['opening_balance_sign_d_c'] ?? null, 'opening_balance_sign_d_c', $datasetKey, $rowNum, $sheetName, $fileId);

            if (!$enumValRes2['valid']) {

                $blockingErrors[] = $enumValRes2['error'];

            }

            $enumValRes3 = cleanAndValidateEnumeration($data['is_production'] ?? null, 'is_production', $datasetKey, $rowNum, $sheetName, $fileId);

            if (!$enumValRes3['valid']) {

                $blockingErrors[] = $enumValRes3['error'];

            }



            // Collect BOM edges

            if ($targetTable === 'bom') {

                $parentCode = trim((string)($data['parent_item_code'] ?? ''));

                $childCode = trim((string)($data['item_code'] ?? ''));

                if ($parentCode !== '' && $childCode !== '') {

                    $bomEdges[] = [

                        'parent'  => $parentCode,

                        'child'   => $childCode,

                        'row'     => $rowNum,

                        'sheet'   => $sheetName,

                        'file_id' => $fileId

                    ];

                }

            }

        }



        // Master-data relationship validation (non-blocking Warnings)

        if (in_array($targetTable, ['bom', 'routing', 'material_transaction'], true)) {

            $relWarnings = validateDatasetRelationships(

                $batch['mapped_rows'],

                $targetTable,

                $custPdo,

                $companyCode,

                $batchMasterItems,

                $fileId,

                $sheetName

            );

            foreach ($relWarnings as $rw) {

                $warnings[] = $rw;

            }

        }

    }



    // Circular BOM reference check across all edges

    if (!empty($bomEdges)) {

        $cycleRes = detectCircularBomReferences($bomEdges, $custPdo, $companyCode);

        if ($cycleRes['has_cycle']) {

            $blockingErrors[] = $cycleRes['detail'];

        }

    }



    return [

        'valid'           => empty($blockingErrors),

        'blocking_errors' => $blockingErrors,

        'warnings'        => $warnings,

        'bom_edges'       => $bomEdges

    ];

}



/**

 * Persists user-defined column mapping strictly in the CUSTOMER-SPECIFIC database,

 * verified against the user's company membership.

 */

function saveCustomMapping(int $fileId, array $mapping, int $userId, ?array $user = null): array {

    // Validate Duplicate Target Column Assignments (Phase 2A - Change 1)

    $dupCheck = validateMappingDuplicateTargets($mapping);

    if (!$dupCheck['valid']) {

        return [

            'ok'         => false,

            'code'       => 'DUPLICATE_TARGET_ASSIGNMENT',

            'message'    => $dupCheck['message'],

            'duplicates' => $dupCheck['duplicates']

        ];

    }



    $file = dbQuery("SELECT * FROM public.upload_files WHERE id = ?", [$fileId])->fetch(PDO::FETCH_ASSOC);

    if (!$file) {

        return ['ok' => false, 'message' => 'Upload file record not found.'];

    }



    $uploadId = (int)$file['upload_id'];

    $subCatId = $file['sub_category_id'] ? (int)$file['sub_category_id'] : null;

    $sheetName = $file['sheet_name'] ?: pathinfo($file['original_name'], PATHINFO_FILENAME);



    // Determine target table (keep saved_mappings key isolated for RAW_MATERIAL_MASTER)

    $targetTable = 'items';

    if ($subCatId) {

        $scMeta = dbQuery("

            SELECT sc.code AS sub_cat_code, te.table_name

            FROM public.sub_categories sc

            JOIN public.target_entities te ON te.id = sc.target_entity_id

            WHERE sc.id = ?

        ", [$subCatId])->fetch(PDO::FETCH_ASSOC);

        if ($scMeta) {

            $scCode = strtoupper(trim((string)($scMeta['sub_cat_code'] ?? '')));

            $tName = strtolower(trim((string)($scMeta['table_name'] ?? '')));

            if ($scCode === 'RAW_MATERIAL_MASTER') {

                $targetTable = 'raw_material_master';

            } elseif ($tName !== '') {

                $targetTable = $tName;

            }

        }

    }



    // Resolve Active Scope Context

    $orgContext = getActiveOrganizationContext();

    $companyCode = trim($orgContext['company_code'] ?? ($_SESSION['active_company_code'] ?? ''));

    $companyId = $orgContext['company_id'] ?? ($_SESSION['active_company_id'] ?? null);



    // If companyId / companyCode is not in session orgContext, resolve from upload_scopes of this upload

    if (empty($companyId) || empty($companyCode)) {

        try {

            $scopeStmt = dbQuery("

                SELECT us.company_id, c.company_code 

                FROM public.upload_scopes us 

                LEFT JOIN public.companies c ON c.company_id = us.company_id 

                WHERE us.upload_id = ? 

                LIMIT 1

            ", [$uploadId]);

            $scopeRow = $scopeStmt->fetch(PDO::FETCH_ASSOC);

            if ($scopeRow) {

                if (empty($companyId) && !empty($scopeRow['company_id'])) {

                    $companyId = (int)$scopeRow['company_id'];

                }

                if (empty($companyCode) && !empty($scopeRow['company_code'])) {

                    $companyCode = trim($scopeRow['company_code']);

                }

            }

        } catch (Throwable $e) {}

    }



    if (empty($companyCode) && !empty($companyId)) {

        $cStmt = dbQuery("SELECT company_code FROM companies WHERE company_id = ?", [$companyId]);

        $companyCode = trim($cStmt->fetchColumn() ?: '');

    }



    if (!empty($companyCode) && empty($companyId)) {

        $cStmt = dbQuery("SELECT company_id FROM companies WHERE LOWER(company_code) = LOWER(?)", [$companyCode]);

        $cid = $cStmt->fetchColumn();

        if ($cid) {

            $companyId = (int)$cid;

        }

    }



    // Fallback if still empty to user's first accessible company

    if (empty($companyCode) && $userId && function_exists('getUserAccessibleCompanies')) {

        $userComps = getUserAccessibleCompanies($userId);

        if (!empty($userComps)) {

            $companyCode = trim($userComps[0]['company_code'] ?? '');

            $companyId = (int)($userComps[0]['company_id'] ?? 0);

        }

    }



    // Phase 2A (Change 3): Safe fail if company context cannot be resolved; no hardcoded fallbacks

    if (empty($companyCode)) {

        return [

            'ok'      => false,

            'code'    => 'MISSING_COMPANY_CONTEXT',

            'message' => 'Unable to resolve active company context. Please select an active company before saving column mappings.'

        ];

    }



    // Security Check: Verify that the user belongs to that company

    if ($userId && !isPlatformAdmin($userId) && !isCmaAdmin($userId)) {

        $hasAccess = false;

        if ($companyId && function_exists('userCanAccessCompany')) {

            $hasAccess = userCanAccessCompany($userId, $companyId);

        }

        if (!$hasAccess && !empty($companyCode) && function_exists('getUserAccessibleCompanies')) {

            $userComps = getUserAccessibleCompanies($userId);

            foreach ($userComps as $uc) {

                if (strcasecmp(trim($uc['company_code'] ?? ''), $companyCode) === 0) {

                    $hasAccess = true;

                    break;

                }

            }

        }

        if (!$hasAccess) {

            return [

                'ok'      => false,

                'message' => "Authorization Error: You are only allowed to modify mappings for companies you belong to ({$companyCode})."

            ];

        }

    }



    // Connect to the specific Customer Database

    $custDbContext = getUserCustomerDbContext($user);

    $custPdo = $custDbContext['pdo'];

    $custDbName = $custDbContext['database_name'];

    ensureCustomerSavedMappingsTable($custPdo);



    $jsonMapping = json_encode($mapping);



    // 1. Update current file in global upload_files (for active upload run tracking)

    dbQuery("

        UPDATE public.upload_files 

        SET column_mappings = ?::jsonb, 

            validation_status = 'Validated (Saved Mapping Applied)' 

        WHERE id = ?

    ", [$jsonMapping, $fileId]);



    // 2. Upsert permanently into the CUSTOMER-SPECIFIC database

    try {

        $upsertStmt = $custPdo->prepare("

            INSERT INTO public.saved_mappings (

                company_code, target_table, sheet_name, mapping, created_by, created_at, updated_at

            ) VALUES (?, ?, ?, ?::jsonb, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)

            ON CONFLICT (LOWER(company_code), LOWER(target_table), LOWER(sheet_name))

            DO UPDATE SET 

                mapping = EXCLUDED.mapping,

                updated_at = CURRENT_TIMESTAMP,

                created_by = EXCLUDED.created_by

        ");

        $upsertStmt->execute([$companyCode, $targetTable, $sheetName, $jsonMapping, $userId]);

    } catch (Throwable $e) {

        error_log("saveCustomMapping upsert error in customer DB ({$custDbName}): " . $e->getMessage());

        try {

            $chk = $custPdo->prepare("

                SELECT id FROM public.saved_mappings 

                WHERE LOWER(company_code) = LOWER(?) 

                  AND LOWER(target_table) = LOWER(?) 

                  AND LOWER(sheet_name) = LOWER(?)

            ");

            $chk->execute([$companyCode, $targetTable, $sheetName]);

            $exists = $chk->fetchColumn();



            if ($exists) {

                $upd = $custPdo->prepare("UPDATE public.saved_mappings SET mapping = ?::jsonb, updated_at = CURRENT_TIMESTAMP, created_by = ? WHERE id = ?");

                $upd->execute([$jsonMapping, $userId, $exists]);

            } else {

                $ins = $custPdo->prepare("

                    INSERT INTO public.saved_mappings (company_code, target_table, sheet_name, mapping, created_by, created_at, updated_at)

                    VALUES (?, ?, ?, ?::jsonb, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)

                ");

                $ins->execute([$companyCode, $targetTable, $sheetName, $jsonMapping, $userId]);

            }

        } catch (Throwable $e2) {

            error_log("saveCustomMapping fallback error: " . $e2->getMessage());

            return ['ok' => false, 'message' => 'Failed to save mapping to customer database: ' . $e2->getMessage()];

        }

    }



    logUploadAudit($userId, $user['username'] ?? 'User', 'MAPPING_APPROVED_AND_SAVED', 'Upload Centre', $file['original_name'], 'Success', [

        'file_id'       => $fileId,

        'database_name' => $custDbName,

        'company_code'  => $companyCode,

        'target_table'  => $targetTable,

        'sheet_name'    => $sheetName,

        'columns'       => count($mapping)

    ]);



    return [

        'ok'            => true,

        'message'       => "Column mapping approved and saved permanently in customer database ({$custDbName}) for company '{$companyCode}'.",

        'database_name' => $custDbName,

        'company_code'  => $companyCode,

        'target_table'  => $targetTable,

        'sheet_name'    => $sheetName,

        'mapping'       => $mapping

    ];

}



/**

 * Validates transaction dates across uploaded worksheets against the selected period range.

 * If any transaction date falls outside the selected range, flags a validation error.

 */

function validateUploadPeriodDates(int $uploadId, array $fileIds, string $startDate, string $endDate): array {

    $normStart = normalizeExcelDate($startDate) ?: $startDate;

    $normEnd = normalizeExcelDate($endDate) ?: $endDate;



    if (!$normStart || !$normEnd || strtotime($normStart) > strtotime($normEnd)) {

        return [

            'ok'             => false,

            'has_violations' => true,

            'message'        => "Invalid date range: End Date ({$normEnd}) cannot be earlier than Start Date ({$normStart}).",

            'violations'     => []

        ];

    }



    $files = dbQuery("SELECT * FROM public.upload_files WHERE upload_id = ?", [$uploadId])->fetchAll(PDO::FETCH_ASSOC);

    $violations = [];



    foreach ($files as $f) {

        if (!empty($fileIds) && !in_array((int)$f['id'], array_map('intval', $fileIds), true)) {

            continue;

        }



        $sheetName = $f['sheet_name'] ?: $f['original_name'];

        $targetTable = 'items';

        if (!empty($f['sub_category_id'])) {

            $tName = dbQuery("SELECT te.table_name FROM public.sub_categories sc JOIN public.target_entities te ON te.id = sc.target_entity_id WHERE sc.id = ?", [$f['sub_category_id']])->fetchColumn();

            if ($tName) $targetTable = strtolower(trim($tName));

        }



        // Master data worksheets and standard cost baseline revision sheets are not bounded by period transaction dates

        if (isMasterDataset($targetTable) || $targetTable === 'standard_cost') {

            continue;

        }



        if (!file_exists($f['storage_path'])) continue;



        $ext = strtolower($f['file_type']);

        $rawRows = [];

        $headers = json_decode($f['headers'] ?? '[]', true) ?: [];



        $rowNumbers = [];

        if ($ext === 'xlsx' || $ext === 'xls') {

            $parsed = parseXlsxSheetRows($f['storage_path'], $f['sheet_name'] ?: '');

            if (!empty($parsed['headers'])) $headers = $parsed['headers'];

            $rawRows = $parsed['rows'];
            $rowNumbers = $parsed['row_numbers'] ?? [];

        } elseif ($ext === 'csv') {

            $h = fopen($f['storage_path'], 'rb');

            if ($h !== false) {

                $rh = fgetcsv($h);

                if ($rh !== false) $headers = array_map('trim', $rh);

                while (($r = fgetcsv($h)) !== false) $rawRows[] = $r;

                fclose($h);

            }

        }



        $dateColIndices = [];

        foreach ($headers as $cIdx => $h) {

            $cleanH = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $h))));

            if (in_array($cleanH, ['doc_date', 'log_date', 'date', 'txn_date', 'std_revision_date', 'effective_date', 'std_rev_date'], true)) {

                $dateColIndices[$cIdx] = $cleanH;

            }

        }



        if (empty($dateColIndices)) continue;



        foreach ($rawRows as $rIdx => $row) {

            $rowNum = $rowNumbers[$rIdx] ?? ($rIdx + 2);

            foreach ($dateColIndices as $colIdx => $colName) {

                $rawVal = isset($row[$colIdx]) ? trim((string)$row[$colIdx]) : '';

                if ($rawVal === '') continue;



                $normDate = normalizeExcelDate($rawVal);

                if ($normDate && ($normDate < $normStart || $normDate > $normEnd)) {

                    $violations[] = [

                        'file_id'         => $f['id'],

                        'sheet_name'      => $sheetName,

                        'row_number'      => $rowNum,

                        'field'           => $colName,

                        'date_value'      => $rawVal,

                        'normalized_date' => $normDate,

                        'start_date'      => $normStart,

                        'end_date'        => $normEnd,

                        'message'         => "Transaction date '{$rawVal}' in worksheet '{$sheetName}' row {$rowNum} falls outside the selected period range ({$normStart} to {$normEnd})."

                    ];

                    if (count($violations) >= 20) break 2;

                }

            }

        }

    }



    return [

        'ok'             => true,

        'has_violations' => !empty($violations),

        'violations'     => $violations,

        'message'        => !empty($violations) ? $violations[0]['message'] : 'All transaction dates are valid within the selected period.'

    ];

}



/**

 * Validates accounting period before transaction import.

 * Ensures period is not locked and is currently active.

 */

function validateAccountingPeriodForImport(?array $period): array {

    if (!$period) {

        return ['valid' => false, 'error' => 'No active accounting period selected or resolved for transaction import.'];

    }

    if (!empty($period['is_locked']) || $period['is_locked'] === true || $period['is_locked'] === 't' || $period['is_locked'] === 'true' || $period['is_locked'] == 1) {

        return ['valid' => false, 'error' => "Accounting period '{$period['period_name']}' is LOCKED. Transaction data imports are strictly prohibited into locked periods."];

    }

    if (strtoupper($period['status'] ?? '') !== 'ACTIVE') {

        return ['valid' => false, 'error' => "Accounting period '{$period['period_name']}' is not Active (Status: {$period['status']}). Transactions cannot be imported."];

    }

    return ['valid' => true, 'period' => $period];

}



function classifyWorksheet(string $nameOrSheet, array $headers): array {

    $defs = getFinalizedCategoryDefinitions();

    $cleanName = strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $nameOrSheet)));

    $cleanHeaders = array_map(fn($h) => strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $h))), $headers);



    $bestMatch = null;

    $bestScore = 0;



    foreach ($defs as $key => $def) {

        // Never auto-classify worksheets as Sales or Raw Material Master; both use manual worksheet selection
        if ($key === '10_SALES' || $key === 'RAW_MATERIAL_MASTER') {
            continue;
        }

        $score = 0;

        $defCleanSheet = strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $def['sheet_name'])));

        $defCleanName = strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $def['name'])));



        // 1. Sheet name match

        if ($cleanName === $defCleanSheet || strpos($cleanName, $defCleanSheet) !== false || strpos($defCleanSheet, $cleanName) !== false) {

            $score += 60;

        } elseif (strpos($cleanName, $defCleanName) !== false || strpos($defCleanName, $cleanName) !== false) {

            $score += 45;

        }



        // 2. Specific distinctive key phrases in sheet name

        if ($key === '01_ITEM_PRODUCT_MASTER' && (strpos($cleanName, 'itemmaster') !== false || strpos($cleanName, 'productmaster') !== false || strpos($cleanName, '01item') !== false)) {

            $score += 35;

        } elseif ($key === '02_WORK_CENTER_MASTER' && (strpos($cleanName, 'workcenter') !== false || strpos($cleanName, '02work') !== false)) {

            $score += 35;

        } elseif ($key === '03_PARTY_MASTER' && (strpos($cleanName, 'party') !== false || strpos($cleanName, '03party') !== false)) {

            $score += 35;

        } elseif ($key === '04_COST_CENTER_MASTER' && (strpos($cleanName, 'costcenter') !== false || strpos($cleanName, '04cost') !== false)) {

            $score += 35;

        } elseif ($key === '05_STANDARD_COST' && (strpos($cleanName, 'standardcost') !== false || strpos($cleanName, 'stdcost') !== false || strpos($cleanName, '05standard') !== false)) {

            $score += 35;

        } elseif ($key === '05A_BOM' && (strpos($cleanName, 'bom') !== false || strpos($cleanName, '05abom') !== false)) {

            $score += 35;

        } elseif ($key === '05B_ROUTING' && (strpos($cleanName, 'routing') !== false || strpos($cleanName, '05brouting') !== false)) {

            $score += 35;

        } elseif ($key === '06_MATERIAL_TRANSACTION' && (

            strpos($cleanName, 'materialtransaction') !== false ||

            strpos($cleanName, '06material') !== false ||

            strpos($cleanName, 'material') !== false ||

            strpos($cleanName, 'purchase') !== false ||

            strpos($cleanName, 'consumption') !== false ||

            strpos($cleanName, 'production') !== false ||

            strpos($cleanName, 'issue') !== false ||

            strpos($cleanName, 'scrapsales') !== false ||

            strpos($cleanName, 'scrap') !== false ||

            strpos($cleanName, 'grn') !== false

        )) {

            $score += 35;

        } elseif ($key === '07_DOWNTIME' && (strpos($cleanName, 'downtime') !== false || strpos($cleanName, '07down') !== false)) {

            $score += 35;

        } elseif ($key === '08_FINANCE_TRANSACTION' && (strpos($cleanName, 'financetransaction') !== false || strpos($cleanName, '08finance') !== false)) {

            $score += 35;

        } elseif ($key === '09_TRIAL_BALANCE' && (strpos($cleanName, 'trialbalance') !== false || strpos($cleanName, '09trial') !== false || (in_array('opening', $cleanHeaders, true) && in_array('closing', $cleanHeaders, true) && (in_array('transactiondebit', $cleanHeaders, true) || in_array('transactioncredit', $cleanHeaders, true) || in_array('transacteddebit', $cleanHeaders, true) || in_array('transactedcredit', $cleanHeaders, true))))) {
            $score += 75;

            $score += 35;

        }



        // 3. Header signature match

        $defCleanHeaders = array_map(fn($h) => strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $h))), $def['headers']);

        $matchedHeadersCount = 0;

        foreach ($cleanHeaders as $ch) {

            if (in_array($ch, $defCleanHeaders, true)) {

                $matchedHeadersCount++;

            }

        }



        if (count($defCleanHeaders) > 0) {

            $headerRatio = $matchedHeadersCount / count($defCleanHeaders);

            $score += ($headerRatio * 50);

        }



        if ($score > $bestScore) {

            $bestScore = $score;

            $bestMatch = $def;

        }

    }



    $confidence = min(99, (int)round($bestScore));

    if (!$bestMatch || $confidence < 30) {

        $bestMatch = $defs['01_ITEM_PRODUCT_MASTER'];

        $confidence = 40;

    }



    return [

        'category'   => $bestMatch,

        'confidence' => $confidence

    ];

}



// Fetch Summary Statistics

function getUploadCentreStats($userId = null) {

    if (isset($_SESSION['upload_stats_cache']) && (time() - ($_SESSION['upload_stats_cache_time'] ?? 0)) < 30) {

        return $_SESSION['upload_stats_cache'];

    }



    $stats = [

        'files' => 0,

        'imports' => 0,

        'rows' => 0,

        'warnings' => 0,

        'errors' => 0,

        'pending' => 0

    ];



    try {

        $userClause = "";

        $params = [];

        if ($userId) {

            $userClause = " WHERE uploaded_by = ? ";

            $params[] = $userId;

        }



        $r = dbQuery("

            SELECT count(*) as files, 

                   coalesce(sum(total_rows), 0) as rows, 

                   coalesce(sum(warning_rows), 0) as warnings, 

                   coalesce(sum(error_rows), 0) as errors,

                   count(*) FILTER (WHERE status LIKE 'Completed%') as imports,

                   (SELECT count(*) FROM public.upload_files WHERE validation_status = 'Pending' OR status='Pending') as pending

            FROM public.uploads

            $userClause

        ", $params)->fetch(PDO::FETCH_ASSOC);



        if ($r) {

            $stats['files'] = (int)$r['files'];

            $stats['rows'] = (int)$r['rows'];

            $stats['warnings'] = (int)$r['warnings'];

            $stats['errors'] = (int)$r['errors'];

            $stats['imports'] = (int)$r['imports'];

            $stats['pending'] = (int)$r['pending'];

        }



        $_SESSION['upload_stats_cache'] = $stats;

        $_SESSION['upload_stats_cache_time'] = time();

    } catch (Throwable $e) {

        error_log("Error getting Upload Centre stats: " . $e->getMessage());

    }



    return $stats;

}



// Fetch Recent Imports List

function getRecentUploads($userId = null, $limit = 8) {

    $cacheKey = 'recent_uploads_cache_' . ($userId ?: 'all') . '_' . (int)$limit;

    if (isset($_SESSION[$cacheKey]) && (time() - ($_SESSION[$cacheKey . '_time'] ?? 0)) < 30) {

        return $_SESSION[$cacheKey];

    }



    $recent = [];

    try {

        $userClause = "";

        $params = [];

        if ($userId) {

            $userClause = " WHERE u.uploaded_by = ? ";

            $params[] = $userId;

        }



        $sql = "

            SELECT u.id, u.import_code, u.username, u.created_at, u.status, 

                   u.total_rows, u.success_rows, u.warning_rows, u.error_rows, 

                   u.inserted_rows, u.updated_rows, u.unchanged_rows, u.period_id, u.period_code,

                   string_agg(DISTINCT f.original_name, ', ') as files

            FROM public.uploads u 

            LEFT JOIN public.upload_files f ON f.upload_id = u.id 

            $userClause

            GROUP BY u.id 

            ORDER BY u.created_at DESC 

            LIMIT " . (int)$limit;



        $stmt = dbQuery($sql, $params);

        $recent = $stmt->fetchAll(PDO::FETCH_ASSOC);



        $_SESSION[$cacheKey] = $recent;

        $_SESSION[$cacheKey . '_time'] = time();

    } catch (Throwable $e) {

        error_log("Error getting recent uploads: " . $e->getMessage());

    }



    return $recent;

}



/**

 * Returns predefined table schema DDL for all 11 business entities in Customer DB.

 * Incorporates organization scope columns and audit columns.

 */

function getPredefinedTableSchema(string $tableName): ?string {

    switch (strtolower(trim($tableName))) {

        case 'items':

        case 'item_master':

            return "

                CREATE TABLE IF NOT EXISTS public.items (

                    item_id          BIGSERIAL PRIMARY KEY,

                    customer_code    VARCHAR(100),

                    company_code     VARCHAR(100),

                    division_code    VARCHAR(100),

                    location_code    VARCHAR(100),

                    item_type        VARCHAR(100),

                    item_group_code  VARCHAR(100),

                    item_group_name  VARCHAR(255),

                    item_code        VARCHAR(100) NOT NULL,

                    item_name        VARCHAR(255),

                    category         VARCHAR(100),

                    unit_of_measure  VARCHAR(50),

                    std_rate         NUMERIC(15,4) DEFAULT 0,

                    material_rate    NUMERIC(15,4) DEFAULT 0,

                    labour_rate      NUMERIC(15,4) DEFAULT 0,

                    overheads        NUMERIC(15,4) DEFAULT 0,

                    actual_rate      NUMERIC(15,4) DEFAULT 0,

                    total            NUMERIC(15,4) DEFAULT 0,

                    grade            VARCHAR(100),

                    net_weight_kg    NUMERIC(15,4) DEFAULT 0,

                    gross_weight_kg  NUMERIC(15,4) DEFAULT 0,

                    upload           VARCHAR(50),

                    raw_material     VARCHAR(100),

                    product          VARCHAR(100),

                    std_yield_pct    NUMERIC(10,4) DEFAULT 0,

                    status           VARCHAR(50) DEFAULT 'Active',

                    created_at       TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by       BIGINT,

                    modified_at      TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by      BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_items_code ON public.items(item_code);

                CREATE INDEX IF NOT EXISTS idx_items_type ON public.items(item_type);

                CREATE INDEX IF NOT EXISTS idx_items_status ON public.items(status);

            ";



        case 'work_centers':

        case 'work_center_master':

            return "

                CREATE TABLE IF NOT EXISTS public.work_centers (

                    work_center_id   BIGSERIAL PRIMARY KEY,

                    customer_code    VARCHAR(100),

                    company_code     VARCHAR(100),

                    division_code    VARCHAR(100),

                    location_code    VARCHAR(100),

                    wc_code          VARCHAR(100) NOT NULL,

                    wc_name          VARCHAR(255),

                    wc_group_code    VARCHAR(100),

                    wc_group_name    VARCHAR(255),

                    cc_code          VARCHAR(100),

                    cc_name          VARCHAR(255),

                    std_mhr          NUMERIC(15,4) DEFAULT 0,

                    rated_hrs_day    NUMERIC(15,4) DEFAULT 0,

                    hourly_rate      NUMERIC(15,4) DEFAULT 0,

                    work_center_code VARCHAR(100),

                    work_center_name VARCHAR(255),

                    status           VARCHAR(50) DEFAULT 'Active',

                    created_at       TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by       BIGINT,

                    modified_at      TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by      BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_wc_code ON public.work_centers(wc_code);

            ";



        case 'party_master':

        case 'parties':

            return "

                CREATE TABLE IF NOT EXISTS public.party_master (

                    id                 BIGSERIAL PRIMARY KEY,

                    customer_code      VARCHAR(100),

                    company_code       VARCHAR(100),

                    division_code      VARCHAR(100),

                    location_code      VARCHAR(100),

                    type               VARCHAR(50),

                    party_code         VARCHAR(100) NOT NULL,

                    party_name         VARCHAR(255),

                    party_pan          VARCHAR(50),

                    party_account      VARCHAR(100),

                    state              VARCHAR(100),

                    payment_terms_days NUMERIC(10,2) DEFAULT 0,

                    status             VARCHAR(50) DEFAULT 'Active',

                    created_at         TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by         BIGINT,

                    modified_at        TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by        BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_party_code ON public.party_master(party_code);

            ";



        case 'cost_center_master':

        case 'cost_centers':

            // Centralized in Primary Global Database (cost360-neon-local) - never create in Customer DB

            return null;



        case 'standard_cost':

            return "

                CREATE TABLE IF NOT EXISTS public.standard_cost (

                    cost_id                 BIGSERIAL PRIMARY KEY,

                    id                      BIGSERIAL,

                    customer_code           VARCHAR(100),

                    company_code            VARCHAR(100),

                    division_code           VARCHAR(100),

                    location_code           VARCHAR(100),

                    product_code            VARCHAR(100) NOT NULL,

                    item_code               VARCHAR(100),

                    std_material            NUMERIC(15,4) DEFAULT 0,

                    std_conversion          NUMERIC(15,4) DEFAULT 0,

                    std_total_cost          NUMERIC(15,4) DEFAULT 0,

                    std_revision_date       DATE DEFAULT CURRENT_DATE,

                    processed_material      NUMERIC(15,4) DEFAULT 0,

                    processed_conversion    NUMERIC(15,4) DEFAULT 0,

                    processed_total_cost    NUMERIC(15,4) DEFAULT 0,

                    cost_component          VARCHAR(100) DEFAULT 'Total',

                    cost_value              NUMERIC(15,4) DEFAULT 0,

                    status                  VARCHAR(50) DEFAULT 'Active',

                    created_at              TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by              BIGINT,

                    modified_at             TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by             BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_std_cost_prod ON public.standard_cost(product_code);

            ";



        case 'bom':

            return "

                CREATE TABLE IF NOT EXISTS public.bom (

                    id                     BIGSERIAL PRIMARY KEY,

                    customer_code          VARCHAR(100),

                    company_code           VARCHAR(100),

                    division_code          VARCHAR(100),

                    location_code          VARCHAR(100),

                    parent_item_code       VARCHAR(100) NOT NULL,

                    item_code              VARCHAR(100) NOT NULL,

                    parent_item_qty        NUMERIC(15,4) DEFAULT 1,

                    child_item_qty         NUMERIC(15,4) DEFAULT 1,

                    quantity               NUMERIC(15,4) DEFAULT 1,

                    uom                    VARCHAR(50),

                    material_rate          NUMERIC(15,4) DEFAULT 0,

                    labour_rate            NUMERIC(15,4) DEFAULT 0,

                    std_rate               NUMERIC(15,4) DEFAULT 0,

                    processed_material_rate NUMERIC(15,4) DEFAULT 0,

                    processed_labour_rate  NUMERIC(15,4) DEFAULT 0,

                    processed_std_rate     NUMERIC(15,4) DEFAULT 0,

                    scrap_item_code        VARCHAR(100),

                    scrap_qty              NUMERIC(15,4) DEFAULT 0,

                    scrap_unit             VARCHAR(50),

                    byproduct_item_code    VARCHAR(100),

                    byproduct_qty          NUMERIC(15,4) DEFAULT 0,

                    byproduct_unit         VARCHAR(50),

                    wc_code                VARCHAR(100),

                    status                 VARCHAR(50) DEFAULT 'Active',

                    created_at             TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by             BIGINT,

                    modified_at            TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by            BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_bom_parent ON public.bom(parent_item_code);

                CREATE INDEX IF NOT EXISTS idx_bom_child ON public.bom(item_code);

            ";



        case 'routing':

            return "

                CREATE TABLE IF NOT EXISTS public.routing (

                    id            BIGSERIAL PRIMARY KEY,

                    company_code  VARCHAR(100),

                    division_code VARCHAR(100),

                    location_code VARCHAR(100),

                    product_code  VARCHAR(100),

                    item_no       VARCHAR(100),

                    item_code     VARCHAR(100),

                    item_desc     TEXT,

                    op_no         INT,

                    op_name       VARCHAR(255),

                    op_time       NUMERIC(12,4),

                    plant_name    VARCHAR(255),

                    created_at    TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by    BIGINT,

                    modified_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by   BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_routing_prod ON public.routing(product_code);

            ";



        case 'material_transaction':

        case 'material_transactions':

            return "

                CREATE TABLE IF NOT EXISTS public.material_transaction (

                    id                   BIGSERIAL PRIMARY KEY,

                    customer_code        VARCHAR(100),

                    company_code         VARCHAR(100),

                    division_code        VARCHAR(100),

                    location_code        VARCHAR(100),

                    doc_type             VARCHAR(100),

                    transaction_type     VARCHAR(100),

                    doc_no               VARCHAR(100),

                    doc_date             DATE,

                    party_code           VARCHAR(100),

                    party_name           VARCHAR(255),

                    item_code            VARCHAR(100),

                    item_name            VARCHAR(255),

                    uom                  VARCHAR(50),

                    qty                  NUMERIC(15,4) DEFAULT 0,

                    rejected_qty         NUMERIC(15,4) DEFAULT 0,

                    gross_weight         NUMERIC(15,4) DEFAULT 0,

                    net_weight           NUMERIC(15,4) DEFAULT 0,

                    weight_unit          VARCHAR(50),

                    actual_yield         NUMERIC(10,4) DEFAULT 0,

                    std_yield            NUMERIC(10,4) DEFAULT 0,

                    rate                 NUMERIC(15,4) DEFAULT 0,

                    amount               NUMERIC(15,4) DEFAULT 0,

                    std_rate             NUMERIC(15,4) DEFAULT 0,

                    actual_rate          NUMERIC(15,4) DEFAULT 0,

                    std_realisation_rate NUMERIC(15,4) DEFAULT 0,

                    approval_ref         VARCHAR(100),

                    remarks              TEXT,

                    cc_code              VARCHAR(100),

                    product_code         VARCHAR(100),

                    status               VARCHAR(50) DEFAULT 'Active',

                    created_at           TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by           BIGINT,

                    modified_at          TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by          BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_mat_txn_doc ON public.material_transaction(doc_no);

                CREATE INDEX IF NOT EXISTS idx_mat_txn_item ON public.material_transaction(item_code);

                CREATE INDEX IF NOT EXISTS idx_mat_txn_type ON public.material_transaction(transaction_type);

                CREATE INDEX IF NOT EXISTS idx_mat_txn_doctype ON public.material_transaction(doc_type);

            ";



        case 'downtime':

        case 'machine_downtime':

            return "

                CREATE TABLE IF NOT EXISTS public.downtime (

                    id              BIGSERIAL PRIMARY KEY,

                    customer_code   VARCHAR(100),

                    company_code    VARCHAR(100),

                    division_code   VARCHAR(100),

                    location_code   VARCHAR(100),

                    log_date        DATE,

                    machine_code    VARCHAR(100),

                    machine_name    VARCHAR(255),

                    cc_code         VARCHAR(100),

                    rated_hrs       NUMERIC(12,4) DEFAULT 0,

                    run_hrs         NUMERIC(12,4) DEFAULT 0,

                    breakdown_hrs   NUMERIC(12,4) DEFAULT 0,

                    idle_hrs        NUMERIC(12,4) DEFAULT 0,

                    power_units_kwh NUMERIC(15,4) DEFAULT 0,

                    status          VARCHAR(50) DEFAULT 'Active',

                    created_at      TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by      BIGINT,

                    modified_at     TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by     BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_downtime_machine ON public.downtime(machine_code);

                CREATE INDEX IF NOT EXISTS idx_downtime_date ON public.downtime(log_date);

            ";



        case 'finance_transaction':

        case 'finance_transactions':

            return "

                CREATE TABLE IF NOT EXISTS public.finance_transaction (

                    id            BIGSERIAL PRIMARY KEY,

                    customer_code VARCHAR(100),

                    company_code  VARCHAR(100),

                    division_code VARCHAR(100),

                    location_code VARCHAR(100),

                    no            VARCHAR(100),

                    date          DATE,

                    oh_code       VARCHAR(100),

                    oh_name       VARCHAR(255),

                    oh_behaviour  VARCHAR(100),

                    cc_code       VARCHAR(100),

                    cc_name       VARCHAR(255),

                    amount        NUMERIC(15,4) DEFAULT 0,

                    remarks       TEXT,

                    status        VARCHAR(50) DEFAULT 'Active',

                    created_at    TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by    BIGINT,

                    modified_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by   BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_fin_txn_no ON public.finance_transaction(no);

                CREATE INDEX IF NOT EXISTS idx_fin_txn_oh ON public.finance_transaction(oh_code);

            ";



        case 'trial_balance':

            return "

                CREATE TABLE IF NOT EXISTS public.trial_balance (

                    id                          BIGSERIAL PRIMARY KEY,

                    customer_code               VARCHAR(100),

                    company_code                VARCHAR(100),

                    division_code               VARCHAR(100),

                    location_code               VARCHAR(100),

                    acc_code                    VARCHAR(100) NOT NULL,

                    description                 TEXT,

                    opening_balance             NUMERIC(15,4) DEFAULT 0,

                    opening_balance_sign_d_c    VARCHAR(10),

                    opening_debit_opening_credit NUMERIC(15,4) DEFAULT 0,

                    transacted_debit            NUMERIC(15,4) DEFAULT 0,

                    transacted_credit           NUMERIC(15,4) DEFAULT 0,

                    closing_balance             NUMERIC(15,4) DEFAULT 0,

                    closing_balance_sign_d_c    VARCHAR(10),

                    closing_debit_closing_credit NUMERIC(15,4) DEFAULT 0,

                    status                      VARCHAR(50) DEFAULT 'Active',

                    created_at                  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    created_by                  BIGINT,

                    modified_at                 TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                    modified_by                 BIGINT

                );

                CREATE INDEX IF NOT EXISTS idx_tb_acc ON public.trial_balance(acc_code);

            ";



        case 'pl_group_master':

        case 'pl_groups':

        case 'nature_of_expense_master':

        case 'nature_of_expenses':

            // Centralized in Primary Global Database (cost360-neon-local) - never create in Customer DB

            return null;



        case 'trial_balance_mappings':

            return "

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

                    pl_group_id           BIGINT,

                    cost_center_id        BIGINT,

                    expense_id            BIGINT,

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

                CREATE INDEX IF NOT EXISTS idx_tbm_comp_acc ON public.trial_balance_mappings(company_code, acc_code);

                CREATE INDEX IF NOT EXISTS idx_tbm_tb_id ON public.trial_balance_mappings(tb_id);

                CREATE INDEX IF NOT EXISTS idx_tbm_status ON public.trial_balance_mappings(mapping_status);

            ";



        default:

            return null;

    }

}



/**

 * Dynamically ensures that the required target entity table exists in the dedicated

 * Customer Database, and adds all necessary columns.

 */

function ensureTargetTableExistsInCustomerDb(PDO $custPdo, string $tableName): bool {

    $clean = strtolower(trim($tableName));

    if (empty($clean)) {

        return false;

    }

    // `public.sales` is provisioned by Phase 1 migration (013_customer_sales_table.sql).
    // Never alter or recreate its schema during Upload Centre operations.
    if ($clean === 'sales') {
        try {
            $chkSales = $custPdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'sales' LIMIT 1");
            return (bool)$chkSales->fetchColumn();
        } catch (Throwable $se) {
            return false;
        }
    }

    // Three shared master tables live centrally in Primary Global DB (cost360-neon-local), never in Customer DBs

    if (in_array($clean, ['pl_group_master', 'pl_groups', 'cost_center_master', 'cost_centers', 'nature_of_expense_master', 'nature_of_expenses'], true)) {

        return true;

    }



    try {

        $chk = $custPdo->prepare("

            SELECT 1 FROM information_schema.tables 

            WHERE table_schema = 'public' AND table_name = :tname 

            LIMIT 1

        ");

        $chk->execute([':tname' => $clean]);

        $tableExists = (bool)$chk->fetch();



        if (!$tableExists) {

            $ddl = getPredefinedTableSchema($clean);

            if ($ddl) {

                $custPdo->exec($ddl);

            } else {

                $custPdo->exec("

                    CREATE TABLE IF NOT EXISTS public.{$clean} (

                        id            BIGSERIAL PRIMARY KEY,

                        customer_code VARCHAR(100),

                        company_code  VARCHAR(100),

                        division_code VARCHAR(100),

                        location_code VARCHAR(100),

                        code          VARCHAR(100),

                        name          VARCHAR(255),

                        status        VARCHAR(50) DEFAULT 'Active',

                        created_at    TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                        created_by    BIGINT,

                        modified_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,

                        modified_by   BIGINT

                    );

                ");

            }

        }



        // Schema evolution: Ensure organization & audit columns exist in every table

        $commonCols = [

            'customer_code VARCHAR(100)',

            'company_code VARCHAR(100)',

            'division_code VARCHAR(100)',

            'location_code VARCHAR(100)',

            'period_id BIGINT',

            'period_code VARCHAR(100)',

            'created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP',

            'created_by BIGINT',

            'modified_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP',

            'modified_by BIGINT',

            'status VARCHAR(50) DEFAULT \'Active\''

        ];



        foreach ($commonCols as $cDef) {

            try { $custPdo->exec("ALTER TABLE public.{$clean} ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

        }



        // Specific columns evolution for key entities

        if ($clean === 'items' || $clean === 'item_master') {

            $colsToAdd = [

                'item_type VARCHAR(100)', 'item_group_code VARCHAR(100)', 'item_group_name VARCHAR(255)',

                'item_code VARCHAR(100)', 'item_name VARCHAR(255)', 'category VARCHAR(100)', 'unit_of_measure VARCHAR(50)',

                'std_rate NUMERIC(15,4) DEFAULT 0', 'material_rate NUMERIC(15,4) DEFAULT 0',

                'labour_rate NUMERIC(15,4) DEFAULT 0', 'overheads NUMERIC(15,4) DEFAULT 0',

                'actual_rate NUMERIC(15,4) DEFAULT 0', 'total NUMERIC(15,4) DEFAULT 0',

                'grade VARCHAR(100)', 'net_weight_kg NUMERIC(15,4) DEFAULT 0',

                'gross_weight_kg NUMERIC(15,4) DEFAULT 0', 'upload VARCHAR(50)',

                'raw_material VARCHAR(100)', 'product VARCHAR(100)', 'std_yield_pct NUMERIC(10,4) DEFAULT 0'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.items ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

        } elseif ($clean === 'work_centers') {

            $colsToAdd = [

                'wc_code VARCHAR(100)', 'wc_name VARCHAR(255)', 'wc_group_code VARCHAR(100)',

                'wc_group_name VARCHAR(255)', 'cc_code VARCHAR(100)', 'cc_name VARCHAR(255)',

                'std_mhr NUMERIC(15,4) DEFAULT 0', 'rated_hrs_day NUMERIC(15,4) DEFAULT 0',

                'hourly_rate NUMERIC(15,4) DEFAULT 0', 'work_center_code VARCHAR(100)', 'work_center_name VARCHAR(255)'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.work_centers ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

            try { $custPdo->exec("ALTER TABLE public.work_centers ALTER COLUMN work_center_code DROP NOT NULL"); } catch (Throwable $e) {}
        } elseif ($clean === 'trial_balance') {
            $tbGroupCols = [
                'is_group_data BOOLEAN DEFAULT FALSE',
                'group_header TEXT',
                'group_header_code VARCHAR(100)',
                'group_header_description TEXT',
                'source_file_name VARCHAR(255)',
                'source_sheet_name VARCHAR(150)',
                'source_row_number INT',
                'upload_id BIGINT',
                'upload_file_id BIGINT'
            ];
            foreach ($tbGroupCols as $cDef) {
                try { $custPdo->exec("ALTER TABLE public.trial_balance ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}
            }

        } elseif ($clean === 'cost_center_master' || $clean === 'cost_centers') {

            // Shared cost_center_master resides in Global DB and is never modified in Customer DBs

        } elseif ($clean === 'standard_cost') {

            $colsToAdd = [

                'product_code VARCHAR(100)', 'item_code VARCHAR(100)', 'std_material NUMERIC(15,4) DEFAULT 0',

                'std_conversion NUMERIC(15,4) DEFAULT 0', 'std_total_cost NUMERIC(15,4) DEFAULT 0',

                'std_revision_date DATE DEFAULT CURRENT_DATE', 'processed_material NUMERIC(15,4) DEFAULT 0',

                'processed_conversion NUMERIC(15,4) DEFAULT 0', 'processed_total_cost NUMERIC(15,4) DEFAULT 0',

                'cost_component VARCHAR(100) DEFAULT \'Total\'', 'cost_value NUMERIC(15,4) DEFAULT 0',

                'period_id BIGINT', 'period_code VARCHAR(100)'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.standard_cost ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

            try { $custPdo->exec("ALTER TABLE public.standard_cost ALTER COLUMN item_id DROP NOT NULL"); } catch (Throwable $e) {}

            try { $custPdo->exec("ALTER TABLE public.standard_cost ALTER COLUMN cost_component DROP NOT NULL"); } catch (Throwable $e) {}

            try { $custPdo->exec("ALTER TABLE public.standard_cost ALTER COLUMN cost_value DROP NOT NULL"); } catch (Throwable $e) {}

        } elseif ($clean === 'bom') {

            $colsToAdd = [

                'parent_item_code VARCHAR(100)', 'item_code VARCHAR(100)', 'parent_item_qty NUMERIC(15,4) DEFAULT 1',

                'child_item_qty NUMERIC(15,4) DEFAULT 1', 'quantity NUMERIC(15,4) DEFAULT 1', 'uom VARCHAR(50)',

                'material_rate NUMERIC(15,4) DEFAULT 0', 'labour_rate NUMERIC(15,4) DEFAULT 0',

                'std_rate NUMERIC(15,4) DEFAULT 0', 'processed_material_rate NUMERIC(15,4) DEFAULT 0',

                'processed_labour_rate NUMERIC(15,4) DEFAULT 0', 'processed_std_rate NUMERIC(15,4) DEFAULT 0',

                'scrap_item_code VARCHAR(100)', 'scrap_qty NUMERIC(15,4) DEFAULT 0', 'scrap_unit VARCHAR(50)',

                'byproduct_item_code VARCHAR(100)', 'byproduct_qty NUMERIC(15,4) DEFAULT 0', 'byproduct_unit VARCHAR(50)',

                'wc_code VARCHAR(100)', 'period_id BIGINT', 'period_code VARCHAR(100)'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.bom ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

        } elseif ($clean === 'routing') {

            $colsToAdd = [

                'company_code VARCHAR(100)', 'division_code VARCHAR(100)', 'location_code VARCHAR(100)',

                'product_code VARCHAR(100)', 'item_no VARCHAR(100)', 'item_code VARCHAR(100)',

                'item_desc TEXT', 'op_no INT', 'op_name VARCHAR(255)',

                'op_time NUMERIC(12,4)', 'plant_name VARCHAR(255)',

                'created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP', 'created_by BIGINT',

                'modified_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP', 'modified_by BIGINT'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.routing ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

        } elseif ($clean === 'material_transaction' || $clean === 'material_transactions') {

            $colsToAdd = [

                'doc_type VARCHAR(100)', 'transaction_type VARCHAR(100)', 'doc_no VARCHAR(100)',

                'doc_date DATE', 'party_code VARCHAR(100)', 'party_name VARCHAR(255)',

                'item_code VARCHAR(100)', 'item_name VARCHAR(255)', 'uom VARCHAR(50)',

                'qty NUMERIC(15,4) DEFAULT 0', 'rejected_qty NUMERIC(15,4) DEFAULT 0',

                'gross_weight NUMERIC(15,4) DEFAULT 0', 'net_weight NUMERIC(15,4) DEFAULT 0',

                'weight_unit VARCHAR(50)', 'actual_yield NUMERIC(10,4) DEFAULT 0',

                'std_yield NUMERIC(10,4) DEFAULT 0', 'rate NUMERIC(15,4) DEFAULT 0',

                'amount NUMERIC(15,4) DEFAULT 0', 'std_rate NUMERIC(15,4) DEFAULT 0',

                'actual_rate NUMERIC(15,4) DEFAULT 0', 'std_realisation_rate NUMERIC(15,4) DEFAULT 0',

                'approval_ref VARCHAR(100)', 'remarks TEXT', 'cc_code VARCHAR(100)',

                'product_code VARCHAR(100)'

            ];

            foreach ($colsToAdd as $cDef) {

                try { $custPdo->exec("ALTER TABLE public.material_transaction ADD COLUMN IF NOT EXISTS {$cDef}"); } catch (Throwable $e) {}

            }

            try { $custPdo->exec("CREATE INDEX IF NOT EXISTS idx_mat_txn_type ON public.material_transaction(transaction_type)"); } catch (Throwable $e) {}

            try { $custPdo->exec("CREATE INDEX IF NOT EXISTS idx_mat_txn_doctype ON public.material_transaction(doc_type)"); } catch (Throwable $e) {}

        }



        if (function_exists('ensureCustomerObjectPrivileges')) {

            ensureCustomerObjectPrivileges($custPdo, $clean);

        }

        return true;

    } catch (Throwable $e) {

        error_log("Dynamic Table Creation Error for table '{$clean}': " . $e->getMessage());

        return false;

    }

}



// Dynamically discover columns and data types of target tables in customer or global schema

function getTargetTableColumns($tableName, $pdoOrCustomerId = null) {

    try {

        if ($pdoOrCustomerId instanceof PDO) {

            $pdo = $pdoOrCustomerId;

        } elseif (!empty($pdoOrCustomerId)) {

            $pdo = getCustomerDbConnection($pdoOrCustomerId);

        } elseif (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['active_customer_id'])) {

            $pdo = getCustomerDbConnection((int)$_SESSION['active_customer_id']);

        } else {

            $pdo = getDbConnection();

        }



        $stmt = $pdo->prepare("

            SELECT column_name, data_type, is_nullable 

            FROM information_schema.columns 

            WHERE table_schema = 'public' AND table_name = :tname

            ORDER BY ordinal_position

        ");

        $stmt->execute([':tname' => $tableName]);

        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);



        if (empty($cols)) {

            $altTable = ($tableName === 'item_master') ? 'items' : (($tableName === 'items') ? 'item_master' : null);

            if ($altTable) {

                $stmt->execute([':tname' => $altTable]);

                $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);

            }

        }



        return $cols;

    } catch (Throwable $e) {

        return [];

    }

}



/**

 * Ingest, profile and analyze uploaded files.

 * Supports multi-sheet Excel workbooks (.xlsx), detecting each worksheet

 * as a separate data category according to EXCEL For Upload center (1).xlsx.

 */

/**
 * Ensures global upload tracking tables have Group Data & Exclusion Approval columns.
 */
function ensureUploadGroupColumnsExist(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        dbQuery("ALTER TABLE public.uploads ADD COLUMN IF NOT EXISTS is_group_data BOOLEAN DEFAULT FALSE");
        dbQuery("ALTER TABLE public.upload_files ADD COLUMN IF NOT EXISTS is_group_data BOOLEAN DEFAULT FALSE");
        dbQuery("ALTER TABLE public.upload_files ADD COLUMN IF NOT EXISTS exclusion_approved BOOLEAN DEFAULT FALSE");
        dbQuery("ALTER TABLE public.upload_files ADD COLUMN IF NOT EXISTS excluded_rows_json JSONB");
    } catch (Throwable $e) {
        error_log("Group column migration warning: " . $e->getMessage());
    }
}

/**
 * Checks whether a financial value cell is empty/null (zero '0' or 0.0 is NOT empty).
 */
function isFinancialCellEmpty($val): bool {
    if ($val === null) return true;
    return trim((string)$val) === '';
}

/**
 * Resolves column indices in a financial/trial-balance worksheet for:
 * acc_code, description, opening, debit, credit, closing.
 * Respects explicit saved/approved column_mappings first, then header/layout heuristics.
 */
function resolveTrialBalanceColumnMap(array $headers, array $fileMapping = [], array $sampleRows = []): array {
    $map = [
        'acc_code'    => null,
        'description' => null,
        'opening'     => null,
        'debit'       => null,
        'credit'      => null,
        'closing'     => null,
    ];

    // 1. Check explicit column_mappings first
    foreach ($headers as $idx => $hName) {
        $cleanH = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $hName))));
        $dest = $fileMapping[$hName] ?? ($fileMapping[$cleanH] ?? null);
        if (!$dest || $dest === '__IGNORE__') continue;
        if ($dest === 'acc_code' && $map['acc_code'] === null) $map['acc_code'] = $idx;
        elseif ($dest === 'description' && $map['description'] === null) $map['description'] = $idx;
        elseif (in_array($dest, ['opening_balance', 'opening_debit_opening_credit'], true) && $map['opening'] === null) $map['opening'] = $idx;
        elseif ($dest === 'transacted_debit' && $map['debit'] === null) $map['debit'] = $idx;
        elseif ($dest === 'transacted_credit' && $map['credit'] === null) $map['credit'] = $idx;
        elseif (in_array($dest, ['closing_balance', 'closing_debit_closing_credit'], true) && $map['closing'] === null) $map['closing'] = $idx;
    }

    // 2. Header name matching for any unresolved roles
    foreach ($headers as $idx => $hName) {
        $clean = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $hName))));
        $plain = strtolower(trim($hName));
        if ($map['acc_code'] === null && in_array($clean, ['acc_code', 'account_code', 'accountcode', 'gl_code', 'account_no'], true)) {
            $map['acc_code'] = $idx;
        } elseif ($map['description'] === null && in_array($clean, ['description', 'account_name', 'account_description', 'particulars', 'narration', 'name'], true)) {
            $map['description'] = $idx;
        } elseif ($map['opening'] === null && (strpos($plain, 'opening') !== false || $clean === 'opening_balance')) {
            $map['opening'] = $idx;
        } elseif ($map['debit'] === null && (strpos($plain, 'debit') !== false || $clean === 'transacted_debit')) {
            $map['debit'] = $idx;
        } elseif ($map['credit'] === null && (strpos($plain, 'credit') !== false || $clean === 'transacted_credit')) {
            $map['credit'] = $idx;
        } elseif ($map['closing'] === null && (strpos($plain, 'closing') !== false || $clean === 'closing_balance')) {
            $map['closing'] = $idx;
        }
    }

    // 3. Layout fallback for Balance Sheet / P&L sheets (e.g., Col_A='', Col_B='BALANCE SHEET', Col_C='Col_C', Col_D='Opening')
    if ($map['acc_code'] === null || $map['description'] === null) {
        $finIndices = array_filter([$map['opening'], $map['debit'], $map['credit'], $map['closing']], fn($v) => $v !== null);
        $firstFinIdx = !empty($finIndices) ? min($finIndices) : count($headers);
        $candidateCols = [];
        for ($i = 0; $i < $firstFinIdx; $i++) {
            $h = $headers[$i] ?? '';
            $isPlaceholder = (strpos($h, 'Col_') === 0);
            $hasData = false;
            if (!$isPlaceholder) {
                $hasData = true;
            } else {
                foreach ($sampleRows as $sr) {
                    if (trim((string)($sr[$i] ?? '')) !== '') {
                        $hasData = true;
                        break;
                    }
                }
            }
            if ($hasData) {
                $candidateCols[] = $i;
            }
        }
        if ($map['acc_code'] === null && isset($candidateCols[0])) {
            if ($map['description'] !== null && $candidateCols[0] === $map['description'] && isset($candidateCols[1])) {
                $map['acc_code'] = $candidateCols[1];
            } elseif ($map['description'] !== $candidateCols[0]) {
                $map['acc_code'] = $candidateCols[0];
            }
        }
        if ($map['description'] === null) {
            foreach ($candidateCols as $ci) {
                if ($ci !== $map['acc_code']) {
                    $map['description'] = $ci;
                    break;
                }
            }
        }
    }

    return $map;
}

/**
 * Classifies a single financial/account row into:
 * - 'GROUP_HEADER' (when $isGroupData=true, acc_code & description populated, all 4 financial fields empty)
 * - 'EXCLUDED' (missing acc_code, missing description, subtotal row, or grand total row)
 * - 'VALID' (valid account record, with group association if $isGroupData=true)
 */
function classifyFinancialRow(array $row, array $colMap, int $excelRowNum, bool $isGroupData, ?array $currentGroup): array {
    $getVal = function($idx) use ($row) {
        if ($idx === null) return '';
        return isset($row[$idx]) ? trim((string)$row[$idx]) : '';
    };

    $accCode = $getVal($colMap['acc_code']);
    $desc    = $getVal($colMap['description']);
    $openRaw = $getVal($colMap['opening']);
    $debRaw  = $getVal($colMap['debit']);
    $credRaw = $getVal($colMap['credit']);
    $closeRaw = $getVal($colMap['closing']);

    $allFinEmpty = isFinancialCellEmpty($openRaw)
        && isFinancialCellEmpty($debRaw)
        && isFinancialCellEmpty($credRaw)
        && isFinancialCellEmpty($closeRaw);

    $isGrandTotalLabel = function(string $s): bool {
        if ($s === '') return false;
        return (bool)preg_match('/^(grand\s*total|total)\s*:?\s*$/i', $s);
    };
    $isSubtotalLabel = function(string $s): bool {
        if ($s === '') return false;
        return (bool)preg_match('/^(sub\s*-?\s*total|total\b.*)/i', $s);
    };

    // 1. Both Account Code and Description missing
    if ($accCode === '' && $desc === '') {
        return [
            'classification' => 'EXCLUDED',
            'reason'         => 'Missing Account Code and Description',
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'opening'        => $openRaw,
            'debit'          => $debRaw,
            'credit'         => $credRaw,
            'closing'        => $closeRaw,
        ];
    }

    // 2. Missing Account Code (check if it is a Grand Total or Subtotal row)
    if ($accCode === '') {
        $reason = 'Missing Account Code';
        if ($isGrandTotalLabel($desc)) {
            $reason = 'Grand Total Row';
        } elseif ($isSubtotalLabel($desc)) {
            $reason = 'Subtotal Row';
        }
        return [
            'classification' => 'EXCLUDED',
            'reason'         => $reason,
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'opening'        => $openRaw,
            'debit'          => $debRaw,
            'credit'         => $credRaw,
            'closing'        => $closeRaw,
        ];
    }

    // 3. Missing Description (check if it is a Grand Total or Subtotal row)
    if ($desc === '') {
        $reason = 'Missing Description';
        if ($isGrandTotalLabel($accCode)) {
            $reason = 'Grand Total Row';
        } elseif ($isSubtotalLabel($accCode)) {
            $reason = 'Subtotal Row';
        }
        return [
            'classification' => 'EXCLUDED',
            'reason'         => $reason,
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'opening'        => $openRaw,
            'debit'          => $debRaw,
            'credit'         => $credRaw,
            'closing'        => $closeRaw,
        ];
    }

    // 4. Both populated, but explicitly a Total / Grand Total / Subtotal summary row
    // (Do NOT flag real accounts like "1024028 | GST TOTAL PAYABLE")
    if ($isGrandTotalLabel($accCode) || $isGrandTotalLabel($desc)) {
        return [
            'classification' => 'EXCLUDED',
            'reason'         => 'Grand Total Row',
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'opening'        => $openRaw,
            'debit'          => $debRaw,
            'credit'         => $credRaw,
            'closing'        => $closeRaw,
        ];
    }
    if ($isSubtotalLabel($accCode) || ($isSubtotalLabel($desc) && !preg_match('/^\d+$/', $accCode))) {
        return [
            'classification' => 'EXCLUDED',
            'reason'         => 'Subtotal Row',
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'opening'        => $openRaw,
            'debit'          => $debRaw,
            'credit'         => $credRaw,
            'closing'        => $closeRaw,
        ];
    }

    // 5. Group Header Detection (only when Group Data = Yes)
    if ($isGroupData && $allFinEmpty) {
        return [
            'classification' => 'GROUP_HEADER',
            'excel_row'      => $excelRowNum,
            'account_code'   => $accCode,
            'description'    => $desc,
            'group_header'   => $accCode . ' - ' . $desc,
        ];
    }

    // 6. Valid Account Record
    return [
        'classification'           => 'VALID',
        'excel_row'                => $excelRowNum,
        'account_code'             => $accCode,
        'description'              => $desc,
        'group_header'             => ($isGroupData && $currentGroup) ? $currentGroup['group_header'] : null,
        'group_header_code'        => ($isGroupData && $currentGroup) ? $currentGroup['account_code'] : null,
        'group_header_description' => ($isGroupData && $currentGroup) ? $currentGroup['description'] : null,
    ];
}

/**
 * Profiles all rows in a worksheet for Group Headers, Valid Records, and Rows Requiring Exclusion.
 */
function profileGroupAndExclusionRows(array $headers, array $rawRows, array $fileMapping, bool $isGroupData): array {
    $colMap = resolveTrialBalanceColumnMap($headers, $fileMapping, array_slice($rawRows, 0, 25));

    $groups = [];
    $currentGroup = null;
    $validCount = 0;
    $excludedRows = [];
    $rowClassifications = [];

    foreach ($rawRows as $rowIdx => $row) {
        $excelRowNum = $rowIdx + 2;

        // Skip completely blank rows
        if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {
            continue;
        }
        // Skip instruction rows e.g. "(supplier/customer)"
        $nonEmpty = array_values(array_filter($row, fn($v) => trim((string)$v) !== ''));
        if (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')')) {
            continue;
        }

        $res = classifyFinancialRow($row, $colMap, $excelRowNum, $isGroupData, $currentGroup);
        $rowClassifications[$excelRowNum] = $res;

        if ($res['classification'] === 'GROUP_HEADER') {
            $currentGroup = [
                'excel_row'    => $excelRowNum,
                'account_code' => $res['account_code'],
                'description'  => $res['description'],
                'group_header' => $res['group_header'],
                'child_count'  => 0,
            ];
            $groups[] = $currentGroup;
        } elseif ($res['classification'] === 'EXCLUDED') {
            $excludedRows[] = $res;
        } elseif ($res['classification'] === 'VALID') {
            $validCount++;
            if ($currentGroup !== null && !empty($groups)) {
                $groups[count($groups) - 1]['child_count']++;
            }
        }
    }

    return [
        'col_map'             => $colMap,
        'groups_count'        => count($groups),
        'groups'              => $groups,
        'valid_count'         => $validCount,
        'excluded_count'      => count($excludedRows),
        'excluded_rows'       => $excludedRows,
        'row_classifications' => $rowClassifications,
    ];
}

/**
 * Parses a numeric cell value while strictly preserving its mathematical sign (-).
 * Handles native numbers, signed numeric strings, thousands separators, currency symbols,
 * Unicode minus signs, and accounting parentheses (e.g. "(1,250.50)" -> -1250.50).
 * Never applies abs() or strips the minus sign. Returns null for blank/non-numeric text.
 */
function parseSignedNumericCell($val): ?float {
    if ($val === null) return null;
    if (is_int($val) || is_float($val)) {
        return (float)$val;
    }
    $s = trim((string)$val);
    if ($s === '') return null;

    // Normalize non-breaking spaces and Unicode minus/en-dash to ASCII minus
    $s = str_replace(["\xC2\xA0", "\u{00A0}", "\u{2212}", "\u{2013}"], [' ', ' ', '-', '-'], $s);
    $s = trim($s);

    // Handle accounting parentheses e.g. "(1,250.50)" -> "-1250.50"
    $isParenNegative = false;
    if (preg_match('/^\((.+)\)$/', $s, $m)) {
        $isParenNegative = true;
        $s = trim($m[1]);
    }

    // Handle trailing minus e.g. "1250.50-" -> "-1250.50"
    $isTrailingNegative = false;
    if (substr($s, -1) === '-' && strlen($s) > 1) {
        $isTrailingNegative = true;
        $s = trim(substr($s, 0, -1));
    }

    // Strip thousands separators, spaces, and currency symbols (NEVER '-')
    $clean = str_replace([',', ' ', '$', '€', '£', '₹'], '', $s);
    if (!is_numeric($clean)) {
        return null;
    }

    $num = (float)$clean;
    if ($isParenNegative || $isTrailingNegative) {
        $num = -$num;
    }
    return $num;
}

/**
 * Checks whether a cell value represents a formatted date string (not a pure number).
 */
function isDynamicDateValue(string $val): bool {
    $v = trim($val);
    if ($v === '' || parseSignedNumericCell($v) !== null) {
        return false;
    }
    if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}(\s+\d{1,2}:\d{2}(:\d{2})?)?$/', $v)) return true;
    if (preg_match('/^\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4}$/', $v)) return true;
    if (preg_match('/^\d{1,2}[-\/\s][A-Za-z]{3,9}[-\/\s]\d{2,4}$/', $v)) return true;
    return false;
}

/**
 * Dynamically detects all columns, infers data types (numeric, date, text),
 * and computes signed Totals / Counts strictly for importable (VALID) records only.
 */
function computeDynamicColumnSummaries(array $headers, array $rawRows, array $rowClassifications, array $colMap = []): array {
    $displayColumns = [];
    $colSummaries = [];

    // Collect non-blank data rows matching profileGroupAndExclusionRows row numbering
    $activeRows = [];
    foreach ($rawRows as $rowIdx => $row) {
        $excelRowNum = $rowIdx + 2;
        if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {
            continue;
        }
        $nonEmpty = array_values(array_filter($row, fn($v) => trim((string)$v) !== ''));
        if (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')')) {
            continue;
        }
        $activeRows[$excelRowNum] = $row;
    }

    foreach ($headers as $colIdx => $colName) {
        $isPlaceholder = (strpos($colName, 'Col_') === 0);
        $nonEmptyVals = [];
        foreach ($activeRows as $excelRowNum => $row) {
            $v = isset($row[$colIdx]) ? trim((string)$row[$colIdx]) : '';
            if ($v !== '') {
                $nonEmptyVals[$excelRowNum] = $v;
            }
        }

        // Skip completely empty spacer columns (e.g., Col_A, Col_E) that have no header and no data
        if ($isPlaceholder && empty($nonEmptyVals)) {
            continue;
        }

        $displayColumns[] = [
            'index' => $colIdx,
            'name'  => $colName,
        ];

        // Determine column data type dynamically
        $nonEmptyCount = count($nonEmptyVals);
        $numericCount = 0;
        $dateCount = 0;
        foreach ($nonEmptyVals as $v) {
            if (parseSignedNumericCell($v) !== null) {
                $numericCount++;
            } elseif (isDynamicDateValue($v)) {
                $dateCount++;
            }
        }

        $isCodeCol = (isset($colMap['acc_code']) && $colMap['acc_code'] === $colIdx);
        $dataType = 'text';
        if (!$isCodeCol && $nonEmptyCount > 0) {
            if ($numericCount > 0 && $dateCount === 0 && ($numericCount / $nonEmptyCount) >= 0.8) {
                $dataType = 'numeric';
            } elseif ($dateCount > 0 && ($dateCount / $nonEmptyCount) >= 0.8) {
                $dataType = 'date';
            }
        }

        // Aggregate strictly over importable (VALID) rows, preserving mathematical sign
        $impTotal = 0.0;
        $impCount = 0;

        foreach ($activeRows as $excelRowNum => $row) {
            $cls = $rowClassifications[$excelRowNum]['classification'] ?? 'VALID';
            if ($cls !== 'VALID') {
                continue;
            }

            $rawVal = isset($row[$colIdx]) ? trim((string)$row[$colIdx]) : '';
            if ($rawVal === '') {
                continue;
            }

            if ($dataType === 'numeric') {
                $numVal = parseSignedNumericCell($rawVal);
                if ($numVal !== null) {
                    $impTotal += $numVal;
                    $impCount++;
                }
            } elseif ($dataType === 'date') {
                if (isDynamicDateValue($rawVal)) {
                    $impCount++;
                }
            } else {
                $impCount++;
            }
        }

        if ($dataType === 'numeric') {
            $impTotal = round($impTotal, 4);
            // Normalize -0.0 to 0.0
            if ($impTotal == 0.0) {
                $impTotal = 0.0;
            }
            $colSummaries[] = [
                'col_index'   => $colIdx,
                'column_name' => $colName,
                'data_type'   => 'numeric',
                'total'       => $impTotal,
                'count'       => $impCount,
            ];
        } else {
            $colSummaries[] = [
                'col_index'   => $colIdx,
                'column_name' => $colName,
                'data_type'   => $dataType,
                'total'       => null,
                'count'       => $impCount,
            ];
        }
    }

    return [
        'display_columns'  => $displayColumns,
        'column_summaries' => $colSummaries,
    ];
}

/**
 * Updates the Group Data flag for an individual worksheet and re-profiles it.
 */
function updateWorksheetGroupData(int $fileId, bool $isGroupData, ?array $user = null): array {
    ensureUploadGroupColumnsExist();
    if ($fileId <= 0) {
        return ['ok' => false, 'message' => 'Invalid file ID.'];
    }
    $file = dbQuery("SELECT * FROM public.upload_files WHERE id = ?", [$fileId])->fetch(PDO::FETCH_ASSOC);
    if (!$file) {
        return ['ok' => false, 'message' => 'Worksheet record not found.'];
    }

    dbQuery("UPDATE public.upload_files SET is_group_data = ?, exclusion_approved = false WHERE id = ?", [
        $isGroupData ? 'true' : 'false',
        $fileId
    ]);

    $profileRes = getUploadExclusionProfile((int)$file['upload_id'], [$fileId], $user);
    $summary = $profileRes['files'][$fileId] ?? [
        'file_id'        => $fileId,
        'sheet_name'     => $file['sheet_name'] ?: $file['original_name'],
        'is_group_data'  => $isGroupData,
        'groups_count'   => 0,
        'valid_count'    => (int)$file['rows_count'],
        'excluded_count' => 0,
    ];

    return [
        'ok'            => true,
        'file_id'       => $fileId,
        'is_group_data' => $isGroupData,
        'group_summary' => $summary,
    ];
}

/**
 * Computes exclusion and group summary across selected worksheets for an upload run,
 * including dynamic column-wise totals (Original, Importable, Excluded).
 */
function getUploadExclusionProfile(int $uploadId, array $selectedFileIds = [], ?array $user = null): array {
    ensureUploadGroupColumnsExist();
    $upload = dbQuery("SELECT * FROM public.uploads WHERE id = ?", [$uploadId])->fetch(PDO::FETCH_ASSOC);
    if (!$upload) {
        return ['ok' => false, 'message' => 'Upload run record not found.'];
    }

    $query = "SELECT * FROM public.upload_files WHERE upload_id = ?";
    $params = [$uploadId];
    if (!empty($selectedFileIds)) {
        $ph = implode(',', array_fill(0, count($selectedFileIds), '?'));
        $query .= " AND id IN ({$ph})";
        $params = array_merge($params, array_map('intval', $selectedFileIds));
    }
    $query .= " ORDER BY sheet_index ASC, id ASC";
    $files = dbQuery($query, $params)->fetchAll(PDO::FETCH_ASSOC);

    $custId = null;
    if ($user) {
        $ctx = getUserCustomerDbContext($user);
        $custId = $ctx['customer_id'] ?? null;
    }
    $orgContext = getActiveOrganizationContext();
    $companyCode = $orgContext['company_code'] ?? null;

    $totalGroups = 0;
    $totalValid = 0;
    $totalExcluded = 0;
    $allExcludedRows = [];
    $perFile = [];
    $worksheetSummaries = [];

    foreach ($files as $f) {
        $fileId = (int)$f['id'];
        $sheetName = $f['sheet_name'] ?: pathinfo($f['original_name'], PATHINFO_FILENAME);
        $subCatId = $f['sub_category_id'] ? (int)$f['sub_category_id'] : null;

        $targetTable = 'items';
        if ($subCatId) {
            $tName = dbQuery("SELECT te.table_name FROM public.sub_categories sc JOIN public.target_entities te ON te.id = sc.target_entity_id WHERE sc.id = ?", [$subCatId])->fetchColumn();
            if ($tName) $targetTable = normalizeCanonicalTableName(trim($tName));
        }

        $isGroupData = !empty($f['is_group_data']);
        if (!$isGroupData && $targetTable !== 'trial_balance') {
            continue;
        }

        if (!file_exists($f['storage_path'])) continue;

        $headers = json_decode($f['headers'] ?? '[]', true) ?: [];
        $rawRows = [];
        $ext = strtolower($f['file_type']);
        if ($ext === 'xlsx' || $ext === 'xls') {
            $parsed = parseXlsxSheetRows($f['storage_path'], $f['sheet_name'] ?: '');
            if (!empty($parsed['headers'])) $headers = $parsed['headers'];
            $rawRows = $parsed['rows'] ?? [];
        } elseif ($ext === 'csv') {
            $h = fopen($f['storage_path'], 'rb');
            if ($h !== false) {
                $rh = fgetcsv($h);
                if ($rh !== false) $headers = normalizeBlankHeaders(array_map('trim', $rh));
                while (($line = fgetcsv($h)) !== false) $rawRows[] = $line;
                fclose($h);
            }
        }

        if (empty($rawRows)) continue;

        $fileMapping = json_decode($f['column_mappings'] ?? '[]', true) ?: [];
        if (empty($fileMapping) && $custId) {
            $fileMapping = getSavedMapping($custId, $targetTable, $sheetName, $subCatId, $companyCode, $user) ?: [];
        }

        $profile = profileGroupAndExclusionRows($headers, $rawRows, $fileMapping, $isGroupData);
        $dynCols = computeDynamicColumnSummaries($headers, $rawRows, $profile['row_classifications'], $profile['col_map']);

        $totalGroups += $profile['groups_count'];
        $totalValid += $profile['valid_count'];
        $totalExcluded += $profile['excluded_count'];

        // Build row lookup by excel row number for dynamic raw cell values
        $rawRowLookup = [];
        foreach ($rawRows as $rIdx => $rArr) {
            $rawRowLookup[$rIdx + 2] = $rArr;
        }

        $missingAccOrDescCount = 0;
        $subtotalCount = 0;
        $grandTotalCount = 0;
        $sheetExcludedRows = [];

        foreach ($profile['excluded_rows'] as $er) {
            $rNum = (int)$er['excel_row'];
            $origArr = $rawRowLookup[$rNum] ?? [];
            $dynValues = [];
            foreach ($dynCols['display_columns'] as $dc) {
                $dynValues[] = isset($origArr[$dc['index']]) ? (string)$origArr[$dc['index']] : '';
            }
            $er['file_id'] = $fileId;
            $er['sheet_name'] = $sheetName;
            $er['raw_values'] = $dynValues;

            $reason = $er['reason'] ?? '';
            if ($reason === 'Grand Total Row') $grandTotalCount++;
            elseif ($reason === 'Subtotal Row') $subtotalCount++;
            else $missingAccOrDescCount++;

            $sheetExcludedRows[] = $er;
            $allExcludedRows[] = $er;
        }

        $breakdown = [
            'valid_rows'          => $profile['valid_count'],
            'group_header_rows'   => $profile['groups_count'],
            'missing_acc_or_desc' => $missingAccOrDescCount,
            'subtotal_rows'       => $subtotalCount,
            'grand_total_rows'    => $grandTotalCount,
            'total_excluded_rows' => $profile['excluded_count'],
        ];

        $perFile[$fileId] = [
            'file_id'             => $fileId,
            'sheet_name'          => $sheetName,
            'is_group_data'       => $isGroupData,
            'groups_count'        => $profile['groups_count'],
            'valid_count'         => $profile['valid_count'],
            'excluded_count'      => $profile['excluded_count'],
            'exclusion_breakdown' => $breakdown,
        ];

        $worksheetSummaries[] = [
            'file_id'             => $fileId,
            'sheet_name'          => $sheetName,
            'target_table'        => $targetTable,
            'is_group_data'       => $isGroupData,
            'total_rows'          => count($rawRows),
            'groups_count'        => $profile['groups_count'],
            'valid_count'         => $profile['valid_count'],
            'excluded_count'      => $profile['excluded_count'],
            'exclusion_breakdown' => $breakdown,
            'display_columns'     => $dynCols['display_columns'],
            'column_summaries'    => $dynCols['column_summaries'],
            'excluded_rows'       => $sheetExcludedRows,
        ];
    }

    return [
        'ok'                  => true,
        'upload_id'           => $uploadId,
        'groups_count'        => $totalGroups,
        'valid_count'         => $totalValid,
        'excluded_count'      => $totalExcluded,
        'excluded_rows'       => $allExcludedRows,
        'files'               => $perFile,
        'worksheet_summaries' => $worksheetSummaries,
    ];
}

function resolveSalesColumnMapping(array $headers, array $targetColNames, ?array $savedMapping = null): array {
    // Explicit exact normalized map covering all 24 SAles worksheet columns (case & whitespace insensitive).
    // Deliberately avoids fuzzy substring matching so unrelated columns are never silently mapped.
    $aliasMap = [
        'invno'         => 'inv_no',
        'invdt'         => 'inv_dt',
        'customer'      => 'customer',
        'gstno'         => 'gst_no',
        'staten'        => 'staten',
        'iname'         => 'iname',
        'hscode'        => 'hscode',
        'iqtyout'       => 'iqtyout',
        'unit'          => 'unit',
        'irate'         => 'irate',
        'disc'          => 'disc',
        'invoiceamt'    => 'invoice_amt',
        'iamount'       => 'iamount',
        'toolcost'      => 'tool_cost',
        'cgstrt'        => 'cgst_rt',
        'cgstamt'       => 'cgst_amt',
        'sgstrate'      => 'sgst_rate',
        'sgstamt'       => 'sgst_amt',
        'igstrt'        => 'igst_rt',
        'igstamt'       => 'igst_amt',
        'transportcost' => 'transport_cost',
        'salestype'     => 'sales_type',
        'cpartno'       => 'cpartno',
        'fgcode'        => 'fg_code',
    ];

    $mapping = [];
    $usedTargets = [];
    $hasSaved = is_array($savedMapping) && !empty($savedMapping);

    foreach ($headers as $h) {
        $normKey = strtolower(preg_replace('/[^a-z0-9]/i', '', trim((string)$h)));
        $cleanSnake = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', (string)$h))));

        if ($hasSaved && (array_key_exists($h, $savedMapping) || array_key_exists($cleanSnake, $savedMapping))) {
            $mappedTarget = $savedMapping[$h] ?? $savedMapping[$cleanSnake];
            if ($mappedTarget === '__IGNORE__' || in_array($mappedTarget, $targetColNames, true)) {
                $mapping[$h] = $mappedTarget;
                if ($mappedTarget !== '__IGNORE__') {
                    $usedTargets[$mappedTarget] = true;
                }
                continue;
            }
        }

        $target = $aliasMap[$normKey] ?? null;
        if ($target !== null && in_array($target, $targetColNames, true) && !isset($usedTargets[$target])) {
            $mapping[$h] = $target;
            $usedTargets[$target] = true;
        } else {
            // Leave unmapped / ambiguous columns explicitly ignored for user review
            $mapping[$h] = '__IGNORE__';
        }
    }

    return $mapping;
}

function analyzeUploadedFiles($files, $user, bool $isGroupData = false, ?string $selectedDataset = null) {

    ensureUploadGroupColumnsExist();
    $userId = $user['user_id'] ?? null;

    $username = $user['email'] ?? ($user['username'] ?? 'User');



    if (empty($files) || !isset($files['name'])) {

        return ['ok' => false, 'message' => 'No files selected for upload.'];

    }



    // Backend Organizational Scope Validation

    $orgContext = getActiveOrganizationContext();

    $customerId = $orgContext['customer_id'] ?? ($_SESSION['active_customer_id'] ?? null);

    if (empty($customerId) || $customerId === 'ALL' || !is_numeric($customerId) || (int)$customerId <= 0) {
        return [
            'ok'      => false,
            'code'    => 'NO_ACTIVE_CUSTOMER',
            'message' => 'No active customer selected. Please select a customer using the Organization Scope selector before uploading files.',
        ];
    }
    $customerId = (int)$customerId;
    if ($userId && function_exists('userCanAccessCustomerDb') && !userCanAccessCustomerDb((int)$userId, $customerId)) {
        return [
            'ok'      => false,
            'code'    => 'FORBIDDEN',
            'message' => 'Access Denied: You are not authorized to upload files for the selected customer.',
        ];
    }

    $companyId = $orgContext['company_id'] ?? ($_SESSION['active_company_id'] ?? null);

    $divisionId = $orgContext['division_id'] ?? ($_SESSION['active_division_id'] ?? null);

    $activeLoc = getActiveOperationalLocation();

    $locationType = $activeLoc['type_code'] ?? ($_SESSION['active_location_type'] ?? 'plant');

    $locationId = $activeLoc['id'] ?? ($_SESSION['active_plant_id'] ?? $_SESSION['active_warehouse_id'] ?? null);

    $periodId = $orgContext['period_id'] ?? ($_SESSION['active_period_id'] ?? null);



    if (!$customerId && $userId && function_exists('getUserCustomerTenantId')) {

        $customerId = getUserCustomerTenantId($userId);

    }



    if (!$companyId || !$locationId || !$periodId) {

        return ['ok' => false, 'message' => 'Validation Error: Active scope (Company, Location, and Period) must be selected before uploading files.'];

    }



    if ($userId && !isPlatformAdmin($userId) && !isCmaAdmin($userId)) {

        if ($customerId && function_exists('userCanAccessCustomer') && !userCanAccessCustomer($userId, $customerId)) {

            return ['ok' => false, 'message' => 'Authorization Error: You are not authorized for the selected customer tenant.'];

        }

        if ($companyId && function_exists('userCanAccessCompany') && !userCanAccessCompany($userId, $companyId)) {

            return ['ok' => false, 'message' => 'Authorization Error: You are not authorized to upload data for the selected company scope.'];

        }

        if ($locationId && function_exists('userCanAccessLocation') && !userCanAccessLocation($userId, $companyId, $divisionId, $locationType, $locationId)) {

            return ['ok' => false, 'message' => 'Authorization Error: You are not authorized to upload data for the selected location scope.'];

        }

        if ($periodId && function_exists('userCanAccessPeriod') && !userCanAccessPeriod($periodId, $userId)) {

            return ['ok' => false, 'message' => 'Authorization Error: You are not authorized to upload data for the selected period scope.'];

        }

    }



    $allowedExts = ['csv', 'xls', 'xlsx'];

    $importCode = 'IMP-' . date('ymdHis') . '-' . random_int(100, 999);



    $uploadDir = __DIR__ . '/../uploads/temp/' . date('Ymd') . '/';

    if (!is_dir($uploadDir)) {

        mkdir($uploadDir, 0755, true);

    }



    $primaryFileHash = null;

    $processedFiles = [];

    $totalRunRows = 0;

    $duplicateWarning = null;



    // First pass: save file, calculate SHA-256 hash, and check for duplicate submission

    foreach ($files['name'] as $i => $name) {

        if ($files['error'][$i] !== UPLOAD_ERR_OK) {

            continue;

        }



        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExts, true)) {

            continue;

        }



        $tmpPath = $files['tmp_name'][$i];

        $fileHash = hash_file('sha256', $tmpPath);

        if (!$primaryFileHash) {

            $primaryFileHash = $fileHash;

        }



        // Check recent uploads for exact same hash

        $recentUpload = dbQuery("

            SELECT import_code, created_at, status 

            FROM public.uploads 

            WHERE file_hash = ? AND created_at > now() - interval '24 hours'

            LIMIT 1

        ", [$fileHash])->fetch(PDO::FETCH_ASSOC);



        if ($recentUpload) {

            $duplicateWarning = "Notice: This exact file was previously uploaded under {$recentUpload['import_code']} at " . date('d M Y H:i', strtotime($recentUpload['created_at'])) . " (Status: {$recentUpload['status']}).";

        }

    }



    // Create main upload run record with file hash

    $uploadId = dbQuery(

        "INSERT INTO public.uploads(import_code, uploaded_by, username, status, file_hash, is_group_data) VALUES(?, ?, ?, 'Analyzing', ?, ?) RETURNING id",

        [$importCode, $userId, $username, $primaryFileHash, $isGroupData ? 'true' : 'false']

    )->fetchColumn();



    // Link upload run to active scope

    try {

        dbQuery("

            INSERT INTO public.upload_scopes (upload_id, customer_id, company_id, division_id, location_type, location_id, period_id, created_at)

            VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)

        ", [

            $uploadId,

            $customerId,

            $companyId,

            $divisionId,

            strtoupper($locationType ?: 'PLANT'),

            $locationId,

            $periodId

        ]);

    } catch (Throwable $se) {

        error_log("Upload Scope Insertion Warning: " . $se->getMessage());

    }



    $defs = getFinalizedCategoryDefinitions();



    foreach ($files['name'] as $i => $name) {

        if ($files['error'][$i] !== UPLOAD_ERR_OK) {

            continue;

        }



        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $size = (int)$files['size'][$i];

        if (!in_array($ext, $allowedExts, true)) {

            continue;

        }



        $safeName = bin2hex(random_bytes(12)) . '.' . $ext;

        $storagePath = $uploadDir . $safeName;



        if (is_uploaded_file($files['tmp_name'][$i])) {

            move_uploaded_file($files['tmp_name'][$i], $storagePath);

        } else if (!empty($files['tmp_name'][$i]) && file_exists($files['tmp_name'][$i])) {

            copy($files['tmp_name'][$i], $storagePath);

        }



        $fileType = strtoupper($ext);



        if ($ext === 'xlsx' || $ext === 'xls') {

            // Multi-sheet Excel workbook parsing

            try {

                $sheets = parseXlsxWorkbook($storagePath);

            } catch (Throwable $pe) {

                error_log("Excel parser error: " . $pe->getMessage());

                $sheets = [];

            }



            if (empty($sheets)) {

                $sheets = [[

                    'sheet_name'    => pathinfo($name, PATHINFO_FILENAME),

                    'sheet_index'   => 0,

                    'headers'       => ['customer_code', 'company_code', 'division_code', 'location_code'],

                    'rows_count'    => 0,

                    'columns_count' => 4,

                    'sample_rows'   => []

                ]];

            }



            foreach ($sheets as $sh) {

                $sheetName = $sh['sheet_name'];

                $headers = $sh['headers'];

                $rows = $sh['rows_count'];

                $cols = count($headers);

                $totalRunRows += $rows;



                $classification = classifyWorksheet($sheetName, $headers);

                $matchedCat = $classification['category'];

                $confidence = $classification['confidence'];

                $isSalesManualMode = ($selectedDataset === 'sales');

                if ($isSalesManualMode) {
                    $matchedCat = $defs['10_SALES'];
                    $confidence = 0; // Never auto-select or auto-claim confidence for Sales worksheet
                }



                // Look up master group & sub category in Global DB

                $mgId = dbQuery("SELECT id FROM public.master_groups WHERE code = ? OR name = ?", [$matchedCat['group_code'], $matchedCat['group_name']])->fetchColumn() ?: null;

                $scId = dbQuery("SELECT id FROM public.sub_categories WHERE code = ? OR name = ?", [$matchedCat['key'], $matchedCat['name']])->fetchColumn() ?: null;

                if (!$scId && $mgId) {

                    $scId = dbQuery("SELECT id FROM public.sub_categories WHERE master_group_id = ? LIMIT 1", [$mgId])->fetchColumn() ?: null;

                }

                $mvId = $scId ? dbQuery("SELECT mv.id FROM public.mapping_configurations mc JOIN public.mapping_versions mv ON mv.id = mc.active_version_id WHERE mc.sub_category_id = ?", [$scId])->fetchColumn() ?: null : null;



                // Header validation against finalized contract

                if ($isSalesManualMode) {
                    $normHeaderSet = array_map(fn($h) => strtolower(preg_replace('/[^a-z0-9]/i', '', trim((string)$h))), $headers);
                    $expectedHeaders = $matchedCat['headers'];
                    $missingHeaders = [];
                    foreach ($expectedHeaders as $eh) {
                        $normEh = strtolower(preg_replace('/[^a-z0-9]/i', '', $eh));
                        if (!in_array($normEh, $normHeaderSet, true)) {
                            $missingHeaders[] = $eh;
                        }
                    }
                    $expectedNorm = array_map(fn($eh) => strtolower(preg_replace('/[^a-z0-9]/i', '', $eh)), $expectedHeaders);
                    $unexpectedHeaders = [];
                    foreach ($headers as $uh) {
                        $normUh = strtolower(preg_replace('/[^a-z0-9]/i', '', trim((string)$uh)));
                        if ($normUh !== '' && !in_array($normUh, $expectedNorm, true)) {
                            $unexpectedHeaders[] = $uh;
                        }
                    }
                    $isExactMatch = empty($missingHeaders) && empty($unexpectedHeaders);
                    $status = 'Pending Selection';
                    $valStatus = 'Awaiting Manual Worksheet Selection';
                    $targetTable = 'sales';
                    $savedMap = null;
                    $hasSavedMap = false;
                    $colMappingsJson = null;
                } else {
                    $expectedHeaders = $matchedCat['headers'];

                    $missingHeaders = array_values(array_diff($expectedHeaders, $headers));

                    $unexpectedHeaders = array_values(array_diff($headers, $expectedHeaders));

                    $isExactMatch = empty($missingHeaders) && empty($unexpectedHeaders);

                    $targetTable = $matchedCat['target_table'];

                    $savedMap = getSavedMapping($customerId, $targetTable, $sheetName, $scId, $orgContext['company_code'] ?? null, $user);

                    $hasSavedMap = !empty($savedMap);

                    $colMappingsJson = $hasSavedMap ? json_encode($savedMap) : null;

                    $status = ($confidence >= 90 || $hasSavedMap) ? 'Ready' : 'Review';

                    $valStatus = $hasSavedMap 

                        ? 'Validated (Saved Mapping Applied)' 

                        : ($isExactMatch ? 'Validated (Exact Contract)' : 'Ready for Mapping');
                }



                $fileLabel = count($sheets) > 1 ? "{$name} [{$sheetName}]" : $name;



                $fileId = dbQuery("

                    INSERT INTO public.upload_files(

                        upload_id, original_name, safe_name, file_type, size_bytes, 

                        rows_count, columns_count, headers, master_group_id, sub_category_id, 

                        mapping_version_id, validation_status, status, storage_path, sheet_name, sheet_index,

                        column_mappings

                    ) VALUES(?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb) RETURNING id

                ", [

                    $uploadId, $fileLabel, $safeName, $fileType, $size,

                    $rows, $cols, json_encode($headers), $mgId, $scId,

                    $mvId, $valStatus, $status, $storagePath, $sheetName, $sh['sheet_index'],

                    $colMappingsJson

                ])->fetchColumn();



                $processedFiles[] = [

                    'id'                 => $fileId,

                    'name'               => $fileLabel,

                    'original_file'      => $name,

                    'sheet_name'         => $sheetName,

                    'sheet_index'        => $sh['sheet_index'],

                    'type'               => $fileType,

                    'size'               => $size,

                    'rows'               => $rows,

                    'columns'            => $cols,

                    'headers'            => $headers,

                    'target_table'       => $targetTable,

                    'dataset_type'       => $matchedCat['dataset_type'] ?? 'MASTER',

                    'master_group_id'    => $mgId,

                    'sub_category_id'    => $scId,

                    'master'             => $matchedCat['group_name'],

                    'sub'                => $matchedCat['name'],

                    'confidence'         => $confidence,

                    'mapping'            => $hasSavedMap ? 'Saved Mapping Applied' : ($isExactMatch ? 'Exact Template Match' : 'Auto Mapped'),

                    'has_saved_mapping'  => $hasSavedMap,

                    'missing_headers'    => $missingHeaders,

                    'unexpected_headers'        => $unexpectedHeaders,

                    'status'                    => $status,

                    'manual_selection_required' => $isSalesManualMode,

                    'selected'                  => !$isSalesManualMode

                ];



                logUploadAudit($userId, $username, 'WORKSHEET_ANALYZED', 'Upload Centre', $fileLabel, 'Success', [

                    'sheet' => $sheetName, 'category' => $matchedCat['name'], 'rows' => $rows

                ]);

            }

        } else {

            // CSV Ingestion

            $headers = [];

            $rows = 0;

            $cols = 0;

            $handle = fopen($storagePath, 'rb');

            if ($handle !== false) {

                $rawHeaders = fgetcsv($handle);

                if ($rawHeaders !== false) {

                    $headers = array_map('trim', $rawHeaders);

                    $cols = count($headers);

                }

                while (($row = fgetcsv($handle)) !== false) {

                    if (!empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {

                        $rows++;

                    }

                }

                fclose($handle);

            }



            $totalRunRows += $rows;

            $classification = classifyWorksheet($name, $headers);

            $matchedCat = $classification['category'];

            $confidence = $classification['confidence'];



            $mgId = dbQuery("SELECT id FROM public.master_groups WHERE code = ? OR name = ?", [$matchedCat['group_code'], $matchedCat['group_name']])->fetchColumn() ?: null;

            $scId = dbQuery("SELECT id FROM public.sub_categories WHERE code = ? OR name = ?", [$matchedCat['key'], $matchedCat['name']])->fetchColumn() ?: null;

            $mvId = $scId ? dbQuery("SELECT mv.id FROM public.mapping_configurations mc JOIN public.mapping_versions mv ON mv.id = mc.active_version_id WHERE mc.sub_category_id = ?", [$scId])->fetchColumn() ?: null : null;



            $expectedHeaders = $matchedCat['headers'];

            $missingHeaders = array_values(array_diff($expectedHeaders, $headers));

            $unexpectedHeaders = array_values(array_diff($headers, $expectedHeaders));

            $isExactMatch = empty($missingHeaders) && empty($unexpectedHeaders);



            $targetTable = $matchedCat['target_table'];

            $sheetName = pathinfo($name, PATHINFO_FILENAME);

            $savedMap = getSavedMapping($customerId, $targetTable, $sheetName, $scId, $orgContext['company_code'] ?? null, $user);

            $hasSavedMap = !empty($savedMap);

            $colMappingsJson = $hasSavedMap ? json_encode($savedMap) : null;



            $status = ($confidence >= 90 || $hasSavedMap) ? 'Ready' : 'Review';

            $valStatus = $hasSavedMap 

                ? 'Validated (Saved Mapping Applied)' 

                : ($isExactMatch ? 'Validated (Exact Contract)' : 'Ready for Mapping');



            $fileId = dbQuery("

                INSERT INTO public.upload_files(

                    upload_id, original_name, safe_name, file_type, size_bytes, 

                    rows_count, columns_count, headers, master_group_id, sub_category_id, 

                    mapping_version_id, validation_status, status, storage_path, sheet_name, sheet_index,

                    column_mappings

                ) VALUES(?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb) RETURNING id

            ", [

                $uploadId, $name, $safeName, $fileType, $size,

                $rows, $cols, json_encode($headers), $mgId, $scId,

                $mvId, $valStatus, $status, $storagePath, null, 0,

                $colMappingsJson

            ])->fetchColumn();



            $processedFiles[] = [

                'id'                 => $fileId,

                'name'               => $name,

                'original_file'      => $name,

                'sheet_name'         => $sheetName,

                'sheet_index'        => 0,

                'type'               => $fileType,

                'size'               => $size,

                'rows'               => $rows,

                'columns'            => $cols,

                'headers'            => $headers,

                'target_table'       => $targetTable,

                'dataset_type'       => $matchedCat['dataset_type'] ?? 'MASTER',

                'master_group_id'    => $mgId,

                'sub_category_id'    => $scId,

                'master'             => $matchedCat['group_name'],

                'sub'                => $matchedCat['name'],

                'confidence'         => $confidence,

                'mapping'            => $hasSavedMap ? 'Saved Mapping Applied' : ($isExactMatch ? 'Exact Template Match' : 'Auto Mapped'),

                'has_saved_mapping'  => $hasSavedMap,

                'missing_headers'    => $missingHeaders,

                'unexpected_headers' => $unexpectedHeaders,

                'status'             => $status

            ];

        }

    }



    dbQuery("UPDATE public.uploads SET status = 'Ready', total_rows = ? WHERE id = ?", [$totalRunRows, $uploadId]);
    if ($isGroupData && !empty($processedFiles)) {
        $fIds = array_column($processedFiles, 'id');
        $ph = implode(',', array_fill(0, count($fIds), '?'));
        dbQuery("UPDATE public.upload_files SET is_group_data = true WHERE id IN ({$ph})", $fIds);
    }
    $exclusionProfile = getUploadExclusionProfile((int)$uploadId, array_column($processedFiles, 'id'), $user);
    $profilePerFile = $exclusionProfile['files'] ?? [];
    foreach ($processedFiles as &$pfItem) {
        $pfItem['is_group_data'] = $isGroupData;
        $pfItem['group_summary'] = $profilePerFile[$pfItem['id']] ?? null;
    }
    unset($pfItem);

    clearUploadCentreCache();



    $masterGroupOptions = getMasterGroupsAndSubCategories();

    $targetDatasets = getCanonicalTargetDatasets();



    return [

        'ok'                => true,

        'upload_id'         => $uploadId,

        'import_code'       => $importCode,

        'duplicate_warning' => $duplicateWarning,

        'files'             => $processedFiles,

        'master_groups'     => $masterGroupOptions,

        'target_datasets'   => $targetDatasets,

        'total_rows'        => $totalRunRows,
        'is_group_data'     => $isGroupData,
        'selected_dataset'  => $selectedDataset,
        'sales_manual_mode' => ($selectedDataset === 'sales')

    ];

}



// Fetch Master Groups & Sub Categories for Dropdowns (Preserved for compatibility)

function getMasterGroupsAndSubCategories() {

    try {

        $groups = dbQuery("SELECT id, name, code, description FROM public.master_groups ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

        $subCats = dbQuery("

            SELECT sc.id, sc.master_group_id, sc.name, sc.code, sc.target_entity_id, te.table_name, te.entity_name

            FROM public.sub_categories sc

            LEFT JOIN public.target_entities te ON te.id = sc.target_entity_id

            ORDER BY sc.id

        ")->fetchAll(PDO::FETCH_ASSOC);



        $result = [];

        foreach ($groups as $g) {

            $gSubs = array_values(array_filter($subCats, fn($s) => $s['master_group_id'] == $g['id']));

            $result[] = [

                'id'             => $g['id'],

                'name'           => $g['name'],

                'code'           => $g['code'],

                'sub_categories' => $gSubs

            ];

        }

        return $result;

    } catch (Throwable $e) {

        return [];

    }

}



// Update File Target Dataset / Classification with Strict Server-Side Allowlist

function updateFileClassification($fileId, $targetParam) {

    try {

        $fileId = (int)$fileId;

        if ($fileId <= 0) {

            return ['ok' => false, 'message' => 'Invalid file ID'];

        }



        $allowedTables = [

            'items', 'work_centers', 'party_master', 'cost_center_master',

            'standard_cost', 'bom', 'routing', 'material_transaction',

            'downtime', 'finance_transaction', 'trial_balance', 'sales'

        ];



        $sub = null;

        if (is_numeric($targetParam) && (int)$targetParam > 0) {

            $sub = dbQuery("

                SELECT sc.*, te.table_name 

                FROM public.sub_categories sc 

                LEFT JOIN public.target_entities te ON te.id = sc.target_entity_id 

                WHERE sc.id = ?

            ", [(int)$targetParam])->fetch(PDO::FETCH_ASSOC);

        } else {

            $cleanParam = strtolower(trim((string)$targetParam));

            if (!in_array($cleanParam, $allowedTables, true)) {

                // Check if key like 06_MATERIAL_TRANSACTION

                foreach (getCanonicalTargetDatasets() as $ds) {

                    if (strtolower($ds['key']) === $cleanParam || strtolower($ds['name']) === $cleanParam) {

                        $cleanParam = $ds['table_name'];

                        break;

                    }

                }

            }



            if (!in_array($cleanParam, $allowedTables, true)) {

                return ['ok' => false, 'message' => "Invalid target dataset '{$targetParam}'. Selection must be an authorized COST360 entity."];

            }



            $sub = dbQuery("

                SELECT sc.*, te.table_name 

                FROM public.sub_categories sc 

                JOIN public.target_entities te ON te.id = sc.target_entity_id 

                WHERE LOWER(te.table_name) = ?

                ORDER BY sc.id DESC

                LIMIT 1

            ", [$cleanParam])->fetch(PDO::FETCH_ASSOC);

        }



        if (!$sub) {

            return ['ok' => false, 'message' => 'Target entity mapping not found in system'];

        }



        $targetTable = strtolower($sub['table_name'] ?? 'items');

        $datasetType = isMasterDataset($targetTable) ? 'MASTER' : 'TRANSACTION';



        $prevSubCatId = (int)dbQuery("SELECT sub_category_id FROM public.upload_files WHERE id = ?", [$fileId])->fetchColumn();
        if ($prevSubCatId !== (int)$sub['id']) {
            dbQuery("

                UPDATE public.upload_files 

                SET master_group_id = ?, sub_category_id = ?, column_mappings = NULL, validation_status = 'Ready for Mapping', status = 'Ready' 

                WHERE id = ?

            ", [$sub['master_group_id'], $sub['id'], $fileId]);
        } else {
            dbQuery("

                UPDATE public.upload_files 

                SET master_group_id = ?, sub_category_id = ?, status = 'Ready' 

                WHERE id = ?

            ", [$sub['master_group_id'], $sub['id'], $fileId]);
        }



        return [

            'ok'           => true, 

            'sub_category' => $sub,

            'target_table' => $targetTable,

            'dataset_type' => $datasetType

        ];

    } catch (Throwable $e) {

        return ['ok' => false, 'message' => $e->getMessage()];

    }

}



// Fetch File Rows Preview & Auto Column Mapping

function getFilePreviewData($fileId, ?array $user = null, ?int $periodId = null, ?string $startDate = null, ?string $endDate = null, ?string $targetDatasetParam = null) {

    $file = dbQuery("SELECT * FROM public.upload_files WHERE id = ?", [$fileId])->fetch(PDO::FETCH_ASSOC);

    if (!$file) {

        return ['ok' => false, 'message' => 'Upload file record not found.'];

    }



    $ext = strtolower($file['file_type']);

    $data = [];

    $headers = json_decode($file['headers'] ?? '[]', true) ?: [];



    // Read preview rows

    $previewRowNumbers = [];
    if (file_exists($file['storage_path'])) {

        if ($ext === 'xlsx' || $ext === 'xls') {

            $res = parseXlsxSheetRows($file['storage_path'], $file['sheet_name'] ?: '', 25);

            $parsedHeaders = $res['headers'];

            if (!empty($parsedHeaders)) {

                $headers = $parsedHeaders;

            }

            $previewRowNumbers = $res['row_numbers'] ?? [];

            foreach ($res['rows'] as $r) {

                if (count($r) === count($headers)) {

                    $data[] = array_combine($headers, $r);

                } else {

                    $rPad = array_pad($r, count($headers), '');

                    $data[] = array_combine($headers, array_slice($rPad, 0, count($headers)));

                }

            }

        } elseif ($ext === 'csv') {

            $handle = fopen($file['storage_path'], 'rb');

            if ($handle !== false) {

                $rawHeaders = fgetcsv($handle);

                $count = 0;

                while (($row = fgetcsv($handle)) !== false && $count < 25) {

                    if (count($row) === count($headers)) {

                        $data[] = array_combine($headers, $row);

                    } else {

                        $rPad = array_pad($row, count($headers), '');

                        $data[] = array_combine($headers, array_slice($rPad, 0, count($headers)));

                    }

                    $count++;

                }

                fclose($handle);

            }

        }

    }



    // Organization Scope Context resolved early

    $orgContext = getActiveOrganizationContext();



    // Resolve Customer DB context securely

    $custDbContext = getUserCustomerDbContext($user);

    $custPdo = $custDbContext['pdo'];



    // Determine target table (check explicit targetDatasetParam first, then sub_category_id, then defaults)

    $targetTable = 'items';

    if (!empty($targetDatasetParam)) {

        $cleanParam = strtolower(trim((string)$targetDatasetParam));

        $canonical = getCanonicalTargetDatasets();

        foreach ($canonical as $ds) {

            if (strtolower($ds['table_name']) === $cleanParam || strtolower($ds['key']) === $cleanParam || strtolower($ds['name']) === $cleanParam) {

                $targetTable = $ds['table_name'];

                break;

            }

        }

    } elseif (!empty($file['sub_category_id'])) {

        $tName = dbQuery("

            SELECT te.table_name 

            FROM public.sub_categories sc 

            JOIN public.target_entities te ON te.id = sc.target_entity_id 

            WHERE sc.id = ?

        ", [$file['sub_category_id']])->fetchColumn();

        if ($tName) {

            $targetTable = normalizeCanonicalTableName($tName);

        }

    }

    $targetTable = normalizeCanonicalTableName($targetTable);



    ensureTargetTableExistsInCustomerDb($custPdo, $targetTable);

    $targetCols = getTargetTableColumns($targetTable, $custPdo);

    $targetColNames = array_column($targetCols, 'column_name');



    // Check for saved mapping from upload_files or public.saved_mappings

    $savedMapping = null;

    if (!empty($file['column_mappings'])) {

        $savedMapping = is_array($file['column_mappings']) ? $file['column_mappings'] : json_decode($file['column_mappings'], true);

    }

    if (empty($savedMapping)) {

        $savedMapping = getSavedMapping($custDbContext['customer_id'] ?? null, $targetTable, $file['sheet_name'] ?? $file['original_name'], $file['sub_category_id'] ?? null, $orgContext['company_code'] ?? null, $user);

    }



    // Pre-calculate auto mapping or use saved mapping

    $mapping = [];

    $isSavedMapping = !empty($savedMapping);

    if ($targetTable === 'sales') {
        $mapping = resolveSalesColumnMapping($headers, $targetColNames, $savedMapping);
    } else {
        foreach ($headers as $h) {

            $cleanH = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $h))));

            if ($isSavedMapping && (isset($savedMapping[$h]) || isset($savedMapping[$cleanH]))) {

                $mappedTarget = $savedMapping[$h] ?? $savedMapping[$cleanH];

                if ($mappedTarget === '__IGNORE__' || in_array($mappedTarget, $targetColNames, true)) {

                    $mapping[$h] = $mappedTarget;

                    continue;

                }

            }



            if (in_array($cleanH, $targetColNames, true)) {

                $mapping[$h] = $cleanH;

            } else {

                // Find fuzzy match

                $matched = null;

                foreach ($targetColNames as $tc) {

                    if ($cleanH === $tc || strpos($cleanH, $tc) !== false || strpos($tc, $cleanH) !== false) {

                        $matched = $tc;

                        break;

                    }

                }

                $mapping[$h] = $matched ?: '__IGNORE__';

            }

        }
    }



    // Organization Scope Context

    $orgContext = getActiveOrganizationContext();

    $companyCode = !empty($orgContext['company_code']) ? $orgContext['company_code'] : ($_SESSION['active_company_code'] ?? '');
    $locationCode = !empty($orgContext['location_code']) ? $orgContext['location_code'] : ($_SESSION['active_location_code'] ?? '');



    // Category and Dataset Type Resolution

    $defs = getFinalizedCategoryDefinitions();

    $catDef = null;

    foreach ($defs as $d) {

        if ($d['target_table'] === $targetTable || $d['sheet_name'] === ($file['sheet_name'] ?? '')) {

            $catDef = $d;

            break;

        }

    }

    if (!$catDef) {

        $catDef = $defs['01_ITEM_PRODUCT_MASTER'];

    }



    $datasetType = $catDef['dataset_type'] ?? (isMasterDataset($targetTable) ? 'MASTER' : 'TRANSACTION');



    // Period Resolution: Authoritatively retrieve from global scope

    $periodContext = null;

    $dateViolations = [];
    $groupProfile = null;

    $periodError = null;



    if (!isMasterDataset($targetTable) && $targetTable !== 'sales') {

        $periodRes = getAuthoritativeUploadPeriod($periodId, $user);

        if (!$periodRes['ok']) {

            $periodError = $periodRes['message'];

        } else {

            $periodContext = $periodRes['period'];

        }

    } else {

        $periodRes = getAccountingPeriodContext();

        if ($periodRes) $periodContext = $periodRes;

    }



    $availablePeriods = function_exists('getUserAccessiblePeriods') ? getUserAccessiblePeriods() : [];



    // Pre-calculate preview match simulation

    $previewSummary = [

        'total_sample_rows' => count($data),

        'dataset_type'      => $datasetType,

        'new_records'       => 0,

        'update_records'    => 0,

        'unchanged_records' => 0,

        'period_error'      => $periodError,

        'date_violations'   => []

    ];



    // Check sample rows for date violations against the authoritative period (exempt master data, standard cost revision dates, and sales inv_dt)

    if (!isMasterDataset($targetTable) && $targetTable !== 'standard_cost' && $targetTable !== 'sales' && $periodContext && !empty($periodContext['start_date']) && !empty($periodContext['end_date'])) {

        $pStart = $periodContext['start_date'];

        $pEnd = $periodContext['end_date'];

        foreach ($data as $sampleIdx => $sampleRow) {
            $rowNum = $previewRowNumbers[$sampleIdx] ?? ($sampleIdx + 2);
            $rCls = ($groupProfile !== null) ? ($groupProfile['row_classifications'][$rowNum]['classification'] ?? 'VALID') : 'VALID';
            if ($rCls === 'GROUP_HEADER' || $rCls === 'EXCLUDED') {
                continue;
            }

            foreach ($sampleRow as $colName => $colVal) {

                $cleanCol = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $colName))));

                if (in_array($cleanCol, ['doc_date', 'log_date', 'date', 'txn_date', 'std_revision_date', 'effective_date'], true)) {

                    $normD = normalizeExcelDate($colVal);

                    if ($normD && ($normD < $pStart || $normD > $pEnd)) {

                        $dateViolations[] = [

                            'row_number'      => $rowNum,

                            'field'           => $cleanCol,

                            'date_value'      => $colVal,

                            'normalized_date' => $normD,

                            'message'         => "Transaction date '{$colVal}' in row {$rowNum} falls outside active period range ({$pStart} to {$pEnd})"

                        ];

                    }

                }

            }

        }

    }

    $previewSummary['date_violations'] = $dateViolations;

    // Group Data & Exclusion Profiling for Trial Balance / Group Data
    $isGroupData = !empty($file['is_group_data']);
    $groupProfile = null;
    if ($isGroupData || $targetTable === 'trial_balance') {
        $allSheetRows = [];
        if (file_exists($file['storage_path'])) {
            if ($ext === 'xlsx' || $ext === 'xls') {
                $fullParsed = parseXlsxSheetRows($file['storage_path'], $file['sheet_name'] ?: '');
                $allSheetRows = $fullParsed['rows'] ?? [];
            } elseif ($ext === 'csv') {
                if (($fh = fopen($file['storage_path'], 'rb')) !== false) {
                    fgetcsv($fh);
                    while (($r = fgetcsv($fh)) !== false) $allSheetRows[] = $r;
                    fclose($fh);
                }
            }
        }
        if (!$isSavedMapping && !empty($allSheetRows)) {
            $tbMap = resolveTrialBalanceColumnMap($headers, $mapping, array_slice($allSheetRows, 0, 25));
            $roleToDbCol = [
                'acc_code'    => 'acc_code',
                'description' => 'description',
                'opening'     => 'opening_balance',
                'debit'       => 'transacted_debit',
                'credit'      => 'transacted_credit',
                'closing'     => 'closing_balance',
            ];
            foreach ($roleToDbCol as $role => $dbCol) {
                if ($tbMap[$role] !== null && isset($headers[$tbMap[$role]])) {
                    $srcH = $headers[$tbMap[$role]];
                    if (!in_array($dbCol, $mapping, true)) {
                        $mapping[$srcH] = $dbCol;
                    }
                }
            }
        }
        $groupProfile = profileGroupAndExclusionRows($headers, $allSheetRows, $mapping, $isGroupData);
        foreach ($data as $sIdx => &$sRow) {
            $rNum = $sIdx + 2;
            $cls = $groupProfile['row_classifications'][$rNum] ?? null;
            if ($cls) {
                $sRow['_row_type'] = $cls['classification'];
                $sRow['_group_header'] = $cls['group_header'] ?? null;
                $sRow['_exclusion_reason'] = $cls['reason'] ?? null;
            }
        }
        unset($sRow);
    }



    // Phase 2B: Validate sample rows for data integrity (numeric formatting, domain constraints, date formats, enumerations, BOM cycles)

    $sampleValidationErrors = [];

    $sampleValidationWarnings = [];

    $sampleBomEdges = [];



    $numericFields = $catDef['numeric_fields'] ?? [];

    $dateFields = $catDef['date_fields'] ?? [];

    $isTransactionDataset = !isMasterDataset($targetTable);



    foreach ($data as $sampleIdx => $sampleRow) {
        $rCls = ($groupProfile !== null) ? ($groupProfile['row_classifications'][$sampleIdx + 2]['classification'] ?? 'VALID') : 'VALID';
        if ($rCls === 'GROUP_HEADER' || $rCls === 'EXCLUDED') {
            continue;
        }

        $rowNum = $sampleIdx + 2;

        $mappedSample = [];

        foreach ($sampleRow as $colName => $colVal) {

            $cleanCol = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $colName))));

            $destCol = $mapping[$colName] ?? ($mapping[$cleanCol] ?? $cleanCol);

            if ($destCol !== '__IGNORE__') {

                $mappedSample[$destCol] = $colVal;

            }

        }



        // Numeric checks

        foreach ($numericFields as $numField) {

            if (isset($mappedSample[$numField])) {

                $numRes = cleanAndValidateNumericValue($mappedSample[$numField], $numField, $catDef['key'] ?? '', $rowNum, $file['sheet_name'] ?: $file['original_name'], (int)$file['id']);

                if (!$numRes['valid']) {

                    $sampleValidationErrors[] = $numRes['error'];

                }

            }

        }



        // Date checks

        foreach ($dateFields as $dtField) {

            if (isset($mappedSample[$dtField])) {

                $dtRes = cleanAndValidateDateValue($mappedSample[$dtField], $dtField, $periodContext, $isTransactionDataset, $rowNum, $file['sheet_name'] ?: $file['original_name'], (int)$file['id']);

                if (!$dtRes['valid']) {

                    $sampleValidationErrors[] = $dtRes['error'];

                }

            }

        }



        // Enumeration checks

        $enumRes1 = cleanAndValidateEnumeration($mappedSample['oh_behaviour'] ?? null, 'oh_behaviour', $catDef['key'] ?? '', $rowNum, $file['sheet_name'] ?: $file['original_name'], (int)$file['id']);

        if (!$enumRes1['valid']) {

            $sampleValidationErrors[] = $enumRes1['error'];

        }

        $enumRes2 = cleanAndValidateEnumeration($mappedSample['opening_balance_sign_d_c'] ?? null, 'opening_balance_sign_d_c', $catDef['key'] ?? '', $rowNum, $file['sheet_name'] ?: $file['original_name'], (int)$file['id']);

        if (!$enumRes2['valid']) {

            $sampleValidationErrors[] = $enumRes2['error'];

        }



        // BOM checks

        if ($targetTable === 'bom') {

            $pCode = trim((string)($mappedSample['parent_item_code'] ?? ''));

            $cCode = trim((string)($mappedSample['item_code'] ?? ''));

            if ($pCode !== '' && $cCode !== '') {

                $sampleBomEdges[] = [

                    'parent'  => $pCode,

                    'child'   => $cCode,

                    'row'     => $rowNum,

                    'sheet'   => $file['sheet_name'] ?: $file['original_name'],

                    'file_id' => (int)$file['id']

                ];

            }

        }

    }



    if (!empty($sampleBomEdges)) {

        $sampleCycleRes = detectCircularBomReferences($sampleBomEdges, $custPdo, $companyCode);

        if ($sampleCycleRes['has_cycle']) {

            $sampleValidationErrors[] = $sampleCycleRes['detail'];

        }

    }



    $previewSummary['validation_errors'] = $sampleValidationErrors;

    $previewSummary['validation_warnings'] = $sampleValidationWarnings;



    if (!empty($data) && !empty($catDef['business_key'])) {

        $businessKeys = $catDef['business_key'];

        foreach ($data as $sampleRow) {

            $whereParts = [];

            $whereVals = [];

            foreach ($businessKeys as $bk) {

                if ($bk === 'period_id') {

                    if ($periodContext) {

                        $whereParts[] = "period_id = ?";

                        $whereVals[] = (int)$periodContext['period_id'];

                    }

                } else {

                    $val = $sampleRow[$bk] ?? ($sampleRow[str_replace('_', ' ', $bk)] ?? null);

                    if ($val !== null && $val !== '') {

                        $whereParts[] = "{$bk} = ?";

                        $whereVals[] = $val;

                    }

                }

            }

            if (in_array('company_code', $targetColNames, true) && !empty($companyCode)) {

                $whereParts[] = "company_code = ?";

                $whereVals[] = $companyCode;

            }

            if ($isTransactionDataset && in_array('location_code', $targetColNames, true) && !empty($locationCode)) {
                $whereParts[] = "location_code = ?";
                $whereVals[] = $locationCode;
            }
            if ($isTransactionDataset && $periodContext && in_array('period_id', $targetColNames, true) && !in_array('period_id', $businessKeys, true)) {
                $whereParts[] = "period_id = ?";
                $whereVals[] = (int)$periodContext['period_id'];
            }
            if (!empty($whereParts)) {

                $wSql = implode(' AND ', $whereParts);

                try {

                    $chk = $custPdo->prepare("SELECT * FROM public.{$targetTable} WHERE {$wSql} LIMIT 1");

                    $chk->execute($whereVals);

                    $existing = $chk->fetch(PDO::FETCH_ASSOC);

                    if ($existing) {

                        $diff = false;

                        foreach ($sampleRow as $sk => $sv) {

                            $cleanSk = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $sk))));

                            if (in_array($cleanSk, $targetColNames, true) && !in_array($cleanSk, ['id', 'item_id', 'created_at', 'created_by', 'modified_at', 'modified_by'], true)) {

                                $ov = $existing[$cleanSk] ?? null;

                                if ((string)$sv !== (string)$ov) {

                                    $diff = true;

                                    break;

                                }

                            }

                        }

                        if ($diff) {

                            $previewSummary['update_records']++;

                        } else {

                            $previewSummary['unchanged_records']++;

                        }

                    } else {

                        $previewSummary['new_records']++;

                    }

                } catch (Throwable $e) {

                    $previewSummary['new_records']++;

                }

            } else {

                $previewSummary['new_records']++;

            }

        }

    }



    return [

        'ok'                  => true,

        'file'                => $file,

        'headers'             => $headers,

        'data'                => $data,

        'target_table'        => $targetTable,

        'database_name'       => $custDbContext['database_name'],

        'customer_id'         => $custDbContext['customer_id'],

        'target_columns'      => $targetColNames,

        'auto_mapping'        => $mapping,

        'is_saved_mapping'    => $isSavedMapping,

        'has_saved_mapping'   => $isSavedMapping,

        'dataset_type'        => $datasetType,

        'active_period'       => $periodContext,

        'period_context'      => $periodContext,

        'period_error'        => $periodError,

        'available_periods'   => $availablePeriods,

        'preview_summary'     => $previewSummary,

        'date_violations'     => $dateViolations,

        'validation_errors'   => $sampleValidationErrors,

        'validation_warnings' => $sampleValidationWarnings,
        'is_group_data'       => $isGroupData,
        'group_summary'       => $groupProfile ? [
            'groups_count'   => $groupProfile['groups_count'],
            'valid_count'    => $groupProfile['valid_count'],
            'excluded_count' => $groupProfile['excluded_count'],
        ] : null,
        'group_headers'       => $groupProfile['groups'] ?? [],
        'excluded_rows'       => $groupProfile['excluded_rows'] ?? [],

        'org_context'         => [

            'customer_code' => $orgContext['customer_code'] ?? '',

            'company_code'  => !empty($companyCode) ? $companyCode : ($orgContext['company_code'] ?? ''),

            'division_code' => $orgContext['division_code'] ?? '',

            'location_code' => $orgContext['location_code'] ?? ''

        ]

    ];

}



/**

 * Validates and executes real atomic data import into the authenticated user's

 * dedicated Customer Database (cust<ID>).

 * Strictly populates organization & audit columns server-side.

 * Enforces controlled insert/update policy by primary business keys with SAVEPOINT isolation.

 */

function executeDataImport($uploadId, $user, ?array $selectedFileIds = null, ?int $periodId = null, ?string $startDate = null, ?string $endDate = null, ?string $periodName = null, ?array $excludedRowsByFile = null, bool $exclusionApproved = false) {
    ensureUploadGroupColumnsExist();

    $userId = (int)($user['user_id'] ?? 0);

    $username = $user['email'] ?? ($user['username'] ?? 'User');



    $upload = dbQuery("SELECT * FROM public.uploads WHERE id = ?", [$uploadId])->fetch(PDO::FETCH_ASSOC);

    if (!$upload) {

        return ['ok' => false, 'message' => 'Upload run record not found.'];

    }



    $fileQuery = "SELECT * FROM public.upload_files WHERE upload_id = ?";

    $params = [$uploadId];

    if (!empty($selectedFileIds)) {

        $inPlaceholders = implode(',', array_fill(0, count($selectedFileIds), '?'));

        $fileQuery .= " AND id IN ({$inPlaceholders})";

        $params = array_merge($params, array_map('intval', $selectedFileIds));

    }

    $fileQuery .= " ORDER BY sheet_index ASC, id ASC";



    $files = dbQuery($fileQuery, $params)->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($files)) {
        // Group Data & Exclusion Pre-Flight Profiling & Approval Enforcement
        $groupClassificationsByFile = [];
        $totalExclusionsDetected = 0;
        $totalGroupsIdentified = 0;
        $allExcludedDetails = [];
        foreach ($files as &$gfRef) {
            $gfId = (int)$gfRef['id'];
            $gfSubId = $gfRef['sub_category_id'] ? (int)$gfRef['sub_category_id'] : null;
            $gfTarget = 'items';
            if ($gfSubId) {
                $tN = dbQuery("SELECT te.table_name FROM public.sub_categories sc JOIN public.target_entities te ON te.id = sc.target_entity_id WHERE sc.id = ?", [$gfSubId])->fetchColumn();
                if ($tN) $gfTarget = normalizeCanonicalTableName(trim($tN));
            }
            $gfIsGroup = !empty($gfRef['is_group_data']);
            if ((!$gfIsGroup && $gfTarget !== 'trial_balance') || !file_exists($gfRef['storage_path'])) {
                continue;
            }
            $gfHeaders = json_decode($gfRef['headers'] ?? '[]', true) ?: [];
            $gfRows = [];
            $gfExt = strtolower($gfRef['file_type']);
            if ($gfExt === 'xlsx' || $gfExt === 'xls') {
                $p = parseXlsxSheetRows($gfRef['storage_path'], $gfRef['sheet_name'] ?: '');
                if (!empty($p['headers'])) $gfHeaders = $p['headers'];
                $gfRows = $p['rows'] ?? [];
            } elseif ($gfExt === 'csv') {
                if (($ch = fopen($gfRef['storage_path'], 'rb')) !== false) {
                    $rh = fgetcsv($ch);
                    if ($rh !== false) $gfHeaders = normalizeBlankHeaders(array_map('trim', $rh));
                    while (($r = fgetcsv($ch)) !== false) $gfRows[] = $r;
                    fclose($ch);
                }
            }
            $gfMap = json_decode($gfRef['column_mappings'] ?? '[]', true) ?: [];
        $gfMapMatchesHeaders = !empty($gfMap) && !empty(array_intersect(array_keys($gfMap), $gfHeaders));
        if ((!$gfMapMatchesHeaders || !in_array('acc_code', $gfMap, true)) && !empty($gfRows)) {

    
                $tbMap = resolveTrialBalanceColumnMap($gfHeaders, [], array_slice($gfRows, 0, 25));
                $roleToDbCol = [
                    'acc_code' => 'acc_code', 'description' => 'description',
                    'opening' => 'opening_balance', 'debit' => 'transacted_debit',
                    'credit' => 'transacted_credit', 'closing' => 'closing_balance',
                ];
                $autoMap = [];
                foreach ($roleToDbCol as $role => $dbCol) {
                    if ($tbMap[$role] !== null && isset($gfHeaders[$tbMap[$role]])) {
                        $autoMap[$gfHeaders[$tbMap[$role]]] = $dbCol;
                    }
                }
                if (in_array('acc_code', $autoMap, true)) {
                    $gfMap = $autoMap;
                    $gfRef['column_mappings'] = json_encode($gfMap);
                    dbQuery("UPDATE public.upload_files SET column_mappings = ?::jsonb WHERE id = ?", [$gfRef['column_mappings'], $gfId]);
                }
            }
            $prof = profileGroupAndExclusionRows($gfHeaders, $gfRows, $gfMap, $gfIsGroup);
            $groupClassificationsByFile[$gfId] = $prof['row_classifications'];
            $totalExclusionsDetected += $prof['excluded_count'];
            $totalGroupsIdentified += $prof['groups_count'];
            if ($prof['excluded_count'] > 0) {
                $allExcludedDetails[$gfId] = $prof['excluded_rows'];
            }
        }
        unset($gfRef);

        if ($totalExclusionsDetected > 0 && !$exclusionApproved) {
            return [
                'ok'             => false,
                'code'           => 'EXCLUSION_APPROVAL_REQUIRED',
                'upload_id'      => $uploadId,
                'excluded_count' => $totalExclusionsDetected,
                'groups_count'   => $totalGroupsIdentified,
                'message'        => "Detected {$totalExclusionsDetected} row(s) requiring exclusion (missing Account Code/Description, Subtotal, or Grand Total rows). User confirmation is required before importing."
            ];
        }

        if ($exclusionApproved && $totalExclusionsDetected > 0) {
            foreach ($allExcludedDetails as $exFileId => $exRows) {
                dbQuery("UPDATE public.upload_files SET exclusion_approved = true, excluded_rows_json = ?::jsonb WHERE id = ?", [
                    json_encode($exRows), $exFileId
                ]);
            }
            logUploadAudit($userId, $username, 'EXCLUSION_APPROVED', 'Upload Centre', null, 'Approved', [
                'upload_id'      => $uploadId,
                'excluded_count' => $totalExclusionsDetected,
                'groups_count'   => $totalGroupsIdentified,
                'file_ids'       => array_keys($allExcludedDetails)
            ]);
        }
    }

    if (empty($files)) {

        return ['ok' => false, 'message' => 'No files or worksheets found to import.'];

    }



    // Resolve Customer DB Context securely

    $custDbContext = getUserCustomerDbContext($user);

    $custPdo = $custDbContext['pdo'];

    $custDbName = $custDbContext['database_name'];

    $customerId = $custDbContext['customer_id'];



    // Resolve Authenticated Organization Scope strictly from server context

    $orgContext = getActiveOrganizationContext();

    $activeCustomerCode = trim($orgContext['customer_code'] ?? '');

    $activeCompanyCode  = trim($orgContext['company_code'] ?? '');

    $activeDivisionCode = trim($orgContext['division_code'] ?? '');

    $activeLocationCode = trim($orgContext['location_code'] ?? '');



    // Auto-resolve missing codes from database if needed

    $globalPdo = getDbConnection();

    if (empty($activeCustomerCode) && $customerId > 0) {

        $cStmt = $globalPdo->prepare("SELECT customer_code FROM customers WHERE customer_id = ?");

        $cStmt->execute([$customerId]);

        $activeCustomerCode = $cStmt->fetchColumn() ?: 'CUST' . $customerId;

    }

    if (empty($activeCompanyCode) && !empty($orgContext['company_id']) && is_numeric($orgContext['company_id'])) {

        $coStmt = $globalPdo->prepare("SELECT company_code FROM companies WHERE company_id = ?");

        $coStmt->execute([(int)$orgContext['company_id']]);

        $activeCompanyCode = $coStmt->fetchColumn() ?: '';

    }

    if (empty($activeCompanyCode) && !empty($_SESSION['active_company_code'])) {

        $activeCompanyCode = trim($_SESSION['active_company_code']);

    }

    if (empty($activeLocationCode)) {

        $loc = getActiveOperationalLocation();

        $activeLocationCode = !empty($loc['code']) ? $loc['code'] : ($_SESSION['active_location_code'] ?? ($_SESSION['active_plant_code'] ?? ($_SESSION['active_warehouse_code'] ?? 'LOC001')));

    }



    if (empty($activeCompanyCode) || empty($activeLocationCode)) {

        return [

            'ok'      => false,

            'message' => 'Active organizational scope (Company and Location) must be selected before importing data.'

        ];

    }



    // Determine whether any selected file is period-dependent

    $hasPeriodDependentFiles = false;

    foreach ($files as $f) {

        $subCatId = $f['sub_category_id'];

        $targetTable = 'items';

        if ($subCatId) {

            $tName = dbQuery("SELECT te.table_name FROM public.sub_categories sc JOIN public.target_entities te ON te.id = sc.target_entity_id WHERE sc.id = ?", [$subCatId])->fetchColumn();

            if ($tName) $targetTable = strtolower(trim($tName));

        }

        if (!isMasterDataset($targetTable) && $targetTable !== 'sales') {

            $hasPeriodDependentFiles = true;

            break;

        }

    }



    $accountingPeriod = null;

    if ($hasPeriodDependentFiles) {

        // Must have valid, authorized, unlocked active period in global scope

        $periodRes = getAuthoritativeUploadPeriod($periodId, $user);

        if (!$periodRes['ok']) {

            return [

                'ok'       => false,

                'code'     => !empty($periodRes['is_drift']) ? 'SCOPE_DRIFT_DETECTED' : 'PERIOD_ERROR',

                'is_drift' => !empty($periodRes['is_drift']),

                'message'  => $periodRes['message']

            ];

        }


        $accountingPeriod = $periodRes['period'];



        // Validate transaction dates within uploaded files against period date range

        if (!empty($accountingPeriod['start_date']) && !empty($accountingPeriod['end_date'])) {

            $dateCheck = validateUploadPeriodDates($uploadId, $selectedFileIds ?: [], $accountingPeriod['start_date'], $accountingPeriod['end_date']);

            if (!empty($dateCheck['has_violations'])) {

                $firstErr = $dateCheck['violations'][0];

                foreach ($dateCheck['violations'] as $v) {

                    dbQuery("

                        INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

                        VALUES(?, ?, ?, ?, ?, 'Transaction Date Outside Period', ?, 'Critical')

                    ", [$uploadId, $v['file_id'], $v['sheet_name'], $v['row_number'], $v['field'], $v['message']]);

                }

                dbQuery("UPDATE public.uploads SET status = 'Failed', error_rows = ? WHERE id = ?", [count($dateCheck['violations']), $uploadId]);

                return [

                    'ok'          => false,

                    'upload_id'   => $uploadId,

                    'error_count' => count($dateCheck['violations']),

                    'message'     => "Validation Error: " . $firstErr['message'],

                    'violations'  => $dateCheck['violations']

                ];

            }

        }

    } else {

        // Master data only: period is optional and does not constrain or duplicate master records

        $periodCtx = getAccountingPeriodContext();

        if ($periodCtx) {

    
        $accountingPeriod = $periodCtx;

        }

    }



    logUploadAudit($userId, $username, 'IMPORT_STARTED', 'Upload Centre', null, 'In Progress', [

        'upload_id'     => $uploadId,

        'customer_id'   => $customerId,

        'database_name' => $custDbName,

        'company_code'  => $activeCompanyCode,

        'location_code' => $activeLocationCode,

        'period'        => $accountingPeriod ? $accountingPeriod['period_name'] : null

    ]);



    $defs = getFinalizedCategoryDefinitions();



    // =========================================================================

    // SERVER-SIDE IMPORT APPROVAL GATE (PHASE 2A - CHANGE 2)

    // Prevent imports from starting unless every selected file or worksheet

    // satisfies the applicable existing mapping and validation requirements.

    // Preserves exact-contract workflow; requires persisted, valid mapping

    // for custom-mapped files. Revalidates mapping duplicate-target integrity.

    // Entire batch is rejected before any business data writes if any file fails.

    // PRESERVES MANDATORY-COLUMN SKIPPING: No compulsory fields are enforced.

    // =========================================================================

    $gateErrors = [];

    foreach ($files as $gateFile) {

        $gHeaders = json_decode($gateFile['headers'] ?? '[]', true) ?: [];

        $gSubCatId = $gateFile['sub_category_id'] ? (int)$gateFile['sub_category_id'] : null;

        $gSheetName = $gateFile['sheet_name'] ?: pathinfo($gateFile['original_name'], PATHINFO_FILENAME);



        // Determine target table

        $gTargetTable = 'items';

        if ($gSubCatId) {

            $tName = dbQuery("

                SELECT te.table_name 

                FROM public.sub_categories sc 

                JOIN public.target_entities te ON te.id = sc.target_entity_id 

                WHERE sc.id = ?

            ", [$gSubCatId])->fetchColumn();

            if ($tName) {

                $gTargetTable = normalizeCanonicalTableName(trim($tName));

            }

        }

        $gTargetTable = normalizeCanonicalTableName($gTargetTable);



        // Match category definition

        $gCatDef = null;

        foreach ($defs as $d) {

            if ($d['target_table'] === $gTargetTable || $d['sheet_name'] === $gSheetName) {

                $gCatDef = $d;

                break;

            }

        }

        if (!$gCatDef) {

            $gCatDef = $defs['01_ITEM_PRODUCT_MASTER'];

        }



        // Check if underlying storage file exists

        if (!file_exists($gateFile['storage_path'])) {

            $gateErrors[] = [

                'file_id'    => $gateFile['id'],

                'sheet_name' => $gSheetName,

                'reason'     => "Underlying source file not found on server storage: " . basename($gateFile['storage_path'])

            ];

            break;

        }



        // Check Exact Contract match

        $expectedHeaders = $gCatDef['headers'] ?? [];

        $missing = array_values(array_diff($expectedHeaders, $gHeaders));

        $unexpected = array_values(array_diff($gHeaders, $expectedHeaders));

        $isExactMatch = empty($missing) && empty($unexpected);

        $hasExactContractValStatus = ($gateFile['validation_status'] === 'Validated (Exact Contract)');



        if ($isExactMatch || $hasExactContractValStatus) {

            // Exact contract match satisfied

            continue;

        }



        // Custom-mapped file: must have a valid, persisted mapping in upload_files or customer DB saved_mappings

        $persistedMapping = json_decode($gateFile['column_mappings'] ?? '[]', true) ?: [];

        if (empty($persistedMapping)) {

            $saved = getSavedMapping($customerId, $gTargetTable, $gSheetName, $gSubCatId, $activeCompanyCode, $user) ?: [];

            if (!empty($saved) && !empty($gHeaders)) {

                $cleanGateHeaders = array_map(fn($h) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $h)))), $gHeaders);

                $savedKeys = array_map(fn($k) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $k)))), array_keys($saved));

                if (!empty(array_intersect($cleanGateHeaders, $savedKeys))) {

                    $persistedMapping = $saved;

                }

            }

        }



        if (empty($persistedMapping)) {

            $gateErrors[] = [

                'file_id'    => $gateFile['id'],

                'sheet_name' => $gSheetName,

                'reason'     => "File '{$gateFile['original_name']}' has custom columns that do not match the canonical contract and has no approved, persisted column mapping. Please preview and approve column mappings before importing."

            ];

            break;

        }



        // Revalidate mapping integrity on server: reject duplicate canonical target assignments

        $dupValidation = validateMappingDuplicateTargets($persistedMapping);

        if (!$dupValidation['valid']) {

            $gateErrors[] = [

                'file_id'    => $gateFile['id'],

                'sheet_name' => $gSheetName,

                'reason'     => "File '{$gateFile['original_name']}' mapping failed server-side integrity validation: " . $dupValidation['message']

            ];

            break;

        }

    }



    if (!empty($gateErrors)) {

        $firstGateErr = $gateErrors[0];

        dbQuery("UPDATE public.uploads SET status = 'Failed', error_rows = 1 WHERE id = ?", [$uploadId]);

        dbQuery("

            INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

            VALUES(?, ?, ?, 0, 'mapping', 'Import Gate Rejected', ?, 'Critical')

        ", [$uploadId, $firstGateErr['file_id'], $firstGateErr['sheet_name'], $firstGateErr['reason']]);



        logUploadAudit($userId, $username, 'IMPORT_GATE_REJECTED', 'Upload Centre', null, 'Failed', [

            'upload_id'   => $uploadId,

            'file_id'     => $firstGateErr['file_id'],

            'sheet_name'  => $firstGateErr['sheet_name'],

            'reason'      => $firstGateErr['reason']

        ]);



        return [

            'ok'             => false,

            'code'           => 'IMPORT_GATE_FAILED',

            'message'        => "Import gate rejected batch: " . $firstGateErr['reason'],

            'failed_file_id' => $firstGateErr['file_id'],

            'failed_sheet'   => $firstGateErr['sheet_name'],

            'gate_errors'    => $gateErrors

        ];

    }



    // =========================================================================

    // PHASE 2B — DATA INTEGRITY AND VALIDATION PRE-IMPORT VERIFICATION

    // Validates numeric formats, domain constraints, date parsing & period bounds,

    // circular BOM detection, and master-data relationship integrity.

    // If ANY blocking validation error exists, aborts the entire batch BEFORE

    // any writes to customer business tables.

    // =========================================================================

    $integrityRes = validateImportBatchIntegrity(

        $custPdo,

        $uploadId,

        $files,

        $user,

        [

            'customer_code' => $activeCustomerCode,

            'company_code'  => $activeCompanyCode,

            'division_code' => $activeDivisionCode,

            'location_code' => $activeLocationCode

        ],


        $accountingPeriod, $groupClassificationsByFile ?? []

    );



    if (!$integrityRes['valid']) {

        $blockingErrors = $integrityRes['blocking_errors'];

        $firstErr = $blockingErrors[0];



        // Mark upload as Failed

        dbQuery("UPDATE public.uploads SET status = 'Failed', error_rows = ? WHERE id = ?", [count($blockingErrors), $uploadId]);



        // Insert all blocking errors into public.import_errors

        foreach ($blockingErrors as $err) {

            dbQuery("

                INSERT INTO public.import_errors(

                    upload_id, upload_file_id, sheet_name, row_number, field, source_value, target_field, error_type, error_message, severity

                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Critical')

            ", [

                $uploadId,

                $err['upload_file_id'] ?? null,

                $err['sheet_name'] ?? '',

                $err['row_number'] ?? 0,

                $err['field'] ?? '',

                $err['source_value'] ?? null,

                $err['target_field'] ?? ($err['field'] ?? ''),

                $err['error_type'] ?? 'Data Validation Error',

                $err['error_message'] ?? ''

            ]);

        }



        logUploadAudit($userId, $username, 'DATA_VALIDATION_FAILED', 'Upload Centre', null, 'Failed', [

            'upload_id'       => $uploadId,

            'blocking_errors' => count($blockingErrors),

            'first_error'     => $firstErr['error_message']

        ]);



        return [

            'ok'             => false,

            'code'           => 'DATA_VALIDATION_FAILED',

            'message'        => "Data integrity validation failed with " . count($blockingErrors) . " blocking error(s): " . $firstErr['error_message'],

            'failed_file_id' => $firstErr['upload_file_id'] ?? null,

            'failed_sheet'   => $firstErr['sheet_name'] ?? null,

            'violations'     => $blockingErrors,

            'warnings'       => $integrityRes['warnings'] ?? []

        ];

    }



    // If warnings exist, log them to public.import_errors with severity 'Warning'

    if (!empty($integrityRes['warnings'])) {

        foreach ($integrityRes['warnings'] as $w) {

            dbQuery("

                INSERT INTO public.import_errors(

                    upload_id, upload_file_id, sheet_name, row_number, field, source_value, target_field, error_type, error_message, severity

                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Warning')

            ", [

                $uploadId,

                $w['upload_file_id'] ?? null,

                $w['sheet_name'] ?? '',

                $w['row_number'] ?? 0,

                $w['field'] ?? '',

                $w['source_value'] ?? null,

                $w['target_field'] ?? ($w['field'] ?? ''),

                $w['error_type'] ?? 'Validation Warning',

                $w['error_message'] ?? ''

            ]);

        }

    }



    $totalImported = 0;

    $totalUpdated = 0;

    $totalUnchanged = 0;

    $totalSkipped = 0;
    $totalExcluded = 0;

    $totalFailed = 0;



    foreach ($files as $f) {

        $headers = json_decode($f['headers'] ?? '[]', true) ?: [];

        $subCatId = $f['sub_category_id'];

        $sheetName = $f['sheet_name'];



        // Determine target entity table

        $targetTable = 'items';

        if ($subCatId) {

            $tName = dbQuery("

                SELECT te.table_name 

                FROM public.sub_categories sc 

                JOIN public.target_entities te ON te.id = sc.target_entity_id 

                WHERE sc.id = ?

            ", [$subCatId])->fetchColumn();

            if ($tName) {

                $targetTable = normalizeCanonicalTableName(trim($tName));

            }

        }

        $targetTable = normalizeCanonicalTableName($targetTable);



    // Find category contract definition (prefer exact sub_category_code match so RAW_MATERIAL_MASTER stays distinct from 01_ITEM_PRODUCT_MASTER)

        $catDef = null;

        $fileSubCatCode = strtoupper(trim((string)($f['sub_category_code'] ?? '')));

        if ($fileSubCatCode !== '' && isset($defs[$fileSubCatCode])) {

            $catDef = $defs[$fileSubCatCode];

        }

        if (!$catDef) {

            foreach ($defs as $d) {

                if ($d['target_table'] === $targetTable || ($d['sheet_name'] !== '' && $d['sheet_name'] === $sheetName)) {

                    $catDef = $d;

                    break;

                }

            }

        }

        $isRawMaterialMasterImport = ($fileSubCatCode === 'RAW_MATERIAL_MASTER');

        if (!$catDef) {

            $catDef = $defs['01_ITEM_PRODUCT_MASTER'];

        }



        $isMaster = isMasterDataset($catDef['key'] ?? ($catDef['target_table'] ?? $targetTable));



        // Validate Period for Transaction Sheets (Sales is not period-locked)

        if (!$isMaster && $targetTable !== 'sales') {

            $periodValidation = validateAccountingPeriodForImport($accountingPeriod);

            if (!$periodValidation['valid']) {

                dbQuery("UPDATE public.uploads SET status = 'Failed', error_rows = 1 WHERE id = ?", [$uploadId]);

                dbQuery("

                    INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

                    VALUES(?, ?, ?, 1, 'period_id', 'Period Validation Failed', ?, 'Critical')

                ", [$uploadId, $f['id'], $sheetName, $periodValidation['error']]);

                return [

                    'ok'        => false,

                    'upload_id' => $uploadId,

                    'message'   => $periodValidation['error']

                ];

            }

        }



        // Ensure table and all columns exist in target DB (global DB for shared masters, customer DB otherwise)

        $isGlobalSharedMaster = in_array(strtolower($targetTable), ['cost_center_master', 'pl_group_master', 'nature_of_expense_master'], true);

        $targetPdo = $isGlobalSharedMaster ? getDbConnection() : $custPdo;

        if (!$isGlobalSharedMaster) {

            ensureTargetTableExistsInCustomerDb($custPdo, $targetTable);

        }

        $dbCols = getTargetTableColumns($targetTable, $targetPdo);

        $dbColNames = array_column($dbCols, 'column_name');



        if (!file_exists($f['storage_path'])) {

            continue;

        }



        // Read all rows for this sheet / file

        $ext = strtolower($f['file_type']);

        $rawRows = [];
        $rowNumbers = [];



        if ($ext === 'xlsx' || $ext === 'xls') {

            $parsed = parseXlsxSheetRows($f['storage_path'], $sheetName ?: '');

            if (!empty($parsed['headers'])) {

                $headers = $parsed['headers'];

            }

            $rawRows = $parsed['rows'];
            $rowNumbers = $parsed['row_numbers'] ?? [];

        } elseif ($ext === 'csv') {

            $handle = fopen($f['storage_path'], 'rb');

            if ($handle !== false) {

                $rawHeaders = fgetcsv($handle);

                if ($rawHeaders !== false) {

                    $headers = array_map('trim', $rawHeaders);

                }

                while (($row = fgetcsv($handle)) !== false) {

                    $rawRows[] = $row;

                }

                fclose($handle);

            }

        }



        if (empty($rawRows)) {

            continue;

        }



        // Load custom column mappings if defined for this file or customer

        $fileMapping = json_decode($f['column_mappings'] ?? '[]', true) ?: [];

        if (empty($fileMapping)) {

            $saved = getSavedMapping($customerId, $targetTable, $sheetName, $subCatId, $activeCompanyCode, $user) ?: [];

            if (!empty($saved) && !empty($headers)) {

                $cleanHeaders = array_map(fn($h) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $h)))), $headers);

                $savedKeys = array_map(fn($k) => strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $k)))), array_keys($saved));

                if (!empty(array_intersect($cleanHeaders, $savedKeys))) {

                    $fileMapping = $saved;

                }

            }

        }



        // Atomic transaction on target database for this sheet

        $targetPdo->beginTransaction();



        try {

            foreach ($rawRows as $rowIdx => $row) {

                $rowNum = $rowNumbers[$rowIdx] ?? ($rowIdx + 2);
                $rowClsInfo = $groupClassificationsByFile[$f['id']][$rowNum] ?? null;
                if ($rowClsInfo !== null) {
                    if ($rowClsInfo['classification'] === 'GROUP_HEADER') {
                        $totalSkipped++;
                        continue;
                    }
                    if ($rowClsInfo['classification'] === 'EXCLUDED') {
                        $totalSkipped++;
                        $totalExcluded++;
                        continue;
                    }
                }
            if (!empty($fileGroupCls) && isset($fileGroupCls[$rowNum])) {
                $clsType = $fileGroupCls[$rowNum]['classification'] ?? 'VALID';
                if ($clsType === 'GROUP_HEADER' || $clsType === 'EXCLUDED') {
                    continue;
                }
            } // 1-indexed Excel data row (row 1 is header)



                if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {

                    $totalSkipped++;

                    continue;

                }



                // Check for instruction rows e.g. "(supplier/customer)"

                $nonEmpty = array_values(array_filter($row, fn($v) => trim((string)$v) !== ''));

                if (count($nonEmpty) === 1 && strpos($nonEmpty[0], '(') === 0 && str_ends_with($nonEmpty[0], ')')) {

                    $totalSkipped++;

                    continue;

                }



                $mappedData = [];

                $sourceRowMap = [];

                $salesRowValidationError = null;

                foreach ($headers as $colIdx => $hName) {

                    $cleanH = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '', str_replace(' ', '_', $hName))));

                    $val = isset($row[$colIdx]) ? trim((string)$row[$colIdx]) : null;

                    if ($val === '') {

                        $val = null;

                    }

                    $sourceRowMap[$cleanH] = $val;

                    $sourceRowMap[$hName] = $val;



                    // Resolve destination column according to saved/approved mapping

                    $destCol = $fileMapping[$hName] ?? ($fileMapping[$cleanH] ?? $cleanH);

                    if ($destCol === '__IGNORE__') {

                        continue;

                    }

                    // Strict row-level validation for Sales dataset (date format + numeric precision/overflow)
                    if ($targetTable === 'sales' && $val !== null) {
                        if ($destCol === 'inv_dt') {
                            $dCheck = cleanAndValidateDateValue($val, 'inv_dt', null, false, $rowNum, $sheetName, (int)$f['id']);
                            if (!$dCheck['valid']) {
                                $salesRowValidationError = $dCheck['error'];
                                break;
                            }
                            $val = $dCheck['value'];
                        } elseif (in_array($destCol, $catDef['numeric_fields'], true)) {
                            $nCheck = cleanAndValidateNumericValue($val, $destCol, '10_SALES', $rowNum, $sheetName, (int)$f['id']);
                            if (!$nCheck['valid']) {
                                $salesRowValidationError = $nCheck['error'];
                                break;
                            }
                            $val = $nCheck['value'];
                        }
                    } else {
                        // Normalize date values if date column
                        if ($val !== null && (in_array($destCol, $catDef['date_fields'], true) || in_array($cleanH, $catDef['date_fields'], true) || in_array($destCol, ['std_rev_date', 'std_revision_date', 'effective_date', 'txn_date', 'doc_date', 'log_date'], true))) {
                            $val = normalizeExcelDate($val);
                        }

                        // Normalize numeric fields
                        if ($val !== null && (in_array($destCol, $catDef['numeric_fields'], true) || in_array($cleanH, $catDef['numeric_fields'], true))) {
                            $parsedNum = parseSignedNumericCell($val);
                            $cleanNum = ($parsedNum !== null) ? (string)$parsedNum : $val;
                            if (is_numeric($cleanNum)) {
                                $val = $cleanNum;
                            }
                        }
                    }



                    if (in_array($destCol, $dbColNames, true)) {

                        $mappedData[$destCol] = $val;

                    }

                }

                if ($salesRowValidationError !== null) {
                    $totalFailed++;
                    dbQuery("
                        INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)
                        VALUES(?, ?, ?, ?, ?, ?, ?, ?)
                    ", [
                        $uploadId,
                        $f['id'],
                        $sheetName,
                        $rowNum,
                        $salesRowValidationError['field'] ?? 'sales',
                        $salesRowValidationError['error_type'] ?? 'Validation Error',
                        $salesRowValidationError['error_message'] ?? 'Invalid sales value',
                        $salesRowValidationError['severity'] ?? 'Critical'
                    ]);
                    continue;
                }



                // Strictly populate Organization Context fields from server-verified context
                if ($rowClsInfo !== null && ($rowClsInfo['classification'] ?? '') === 'VALID') {
                    if (in_array('is_group_data', $dbColNames, true)) {
                        $isGrpRow = !empty($f['is_group_data']);
                        $mappedData['is_group_data'] = $isGrpRow ? 'true' : 'false';
                    }
                    if (in_array('group_header', $dbColNames, true)) {
                        $mappedData['group_header'] = $rowClsInfo['group_header'] ?? null;
                    }
                    if (in_array('group_header_code', $dbColNames, true)) {
                        $mappedData['group_header_code'] = $rowClsInfo['group_header_code'] ?? null;
                    }
                    if (in_array('group_header_description', $dbColNames, true)) {
                        $mappedData['group_header_description'] = $rowClsInfo['group_header_description'] ?? null;
                    }
                    if (in_array('source_file_name', $dbColNames, true)) {
                        $mappedData['source_file_name'] = $f['original_name'] ?? null;
                    }
                    if (in_array('source_sheet_name', $dbColNames, true)) {
                        $mappedData['source_sheet_name'] = $sheetName ?: null;
                    }
                    if (in_array('source_row_number', $dbColNames, true)) {
                        $mappedData['source_row_number'] = $rowNum;
                    }
                    if (in_array('upload_id', $dbColNames, true)) {
                        $mappedData['upload_id'] = (int)$uploadId;
                    }
                    if (in_array('upload_file_id', $dbColNames, true)) {
                        $mappedData['upload_file_id'] = (int)$f['id'];
                    }
                }

                if (in_array('customer_code', $dbColNames, true)) {

                    $mappedData['customer_code'] = $activeCustomerCode;

                }

                if (in_array('company_code', $dbColNames, true)) {

                    $mappedData['company_code'] = $activeCompanyCode;

                }

                if (in_array('division_code', $dbColNames, true)) {

                    $mappedData['division_code'] = $activeDivisionCode ?: 'DIV001';

                }

                if (in_array('location_code', $dbColNames, true)) {

                    $mappedData['location_code'] = $activeLocationCode;

                }



                // Tag Transaction Data with Accounting Period

                if (!$isMaster && $accountingPeriod) {

                    if (in_array('period_id', $dbColNames, true)) {

                        $mappedData['period_id'] = (int)$accountingPeriod['period_id'];

                    }

                    if (in_array('period_code', $dbColNames, true)) {

                        $mappedData['period_code'] = $accountingPeriod['period_code'] ?? $accountingPeriod['period_name'];

                    }

                }



                // Strictly enforce canonical Raw Material classification & mandatory fields for RAW_MATERIAL_MASTER imports
                if ($isRawMaterialMasterImport) {
                    $mappedData['item_type'] = 'Raw Material';
                    $rmCodeCheck = trim((string)($mappedData['item_code'] ?? ''));
                    $rmNameCheck = trim((string)($mappedData['item_name'] ?? ''));
                    if ($rmCodeCheck === '' || $rmNameCheck === '') {
                        $totalFailed++;
                        $missingField = ($rmCodeCheck === '') ? 'item_code' : 'item_name';
                        $missingMsg = ($rmCodeCheck === '')
                            ? 'Raw Material import requires a non-empty Material Code (item_code).'
                            : 'Raw Material import requires a non-empty Material Description (item_name).';
                        dbQuery("
                            INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)
                            VALUES(?, ?, ?, ?, ?, ?, ?, ?)
                        ", [
                            $uploadId,
                            $f['id'],
                            $sheetName,
                            $rowNum,
                            $missingField,
                            'Validation Error',
                            $missingMsg,
                            'Critical'
                        ]);
                        continue;
                    }
                    $mappedData['item_code'] = $rmCodeCheck;
                    $mappedData['item_name'] = $rmNameCheck;
                    if (in_array('status', $dbColNames, true)) {
                        $rmStatus = trim((string)($mappedData['status'] ?? ''));
                        $mappedData['status'] = (strcasecmp($rmStatus, 'Inactive') === 0) ? 'Inactive' : 'Active';
                    }
                }

                // Compatibility aliases for pre-existing customer schema columns

                if ($targetTable === 'standard_cost') {

                    if (empty($mappedData['product_code']) && !empty($sourceRowMap['item_code'])) {

                        $mappedData['product_code'] = $sourceRowMap['item_code'];

                    }

                    if (empty($mappedData['std_revision_date']) && !empty($mappedData['std_rev_date'])) {

                        $mappedData['std_revision_date'] = $mappedData['std_rev_date'];

                    }

                    if (empty($mappedData['std_rev_date']) && !empty($mappedData['std_revision_date'])) {

                        $mappedData['std_rev_date'] = $mappedData['std_revision_date'];

                    }

                } elseif ($targetTable === 'work_centers') {

                    if (in_array('work_center_code', $dbColNames, true) && !empty($mappedData['wc_code'])) {

                        $mappedData['work_center_code'] = $mappedData['wc_code'];

                    }

                    if (in_array('work_center_name', $dbColNames, true) && !empty($mappedData['wc_name'])) {

                        $mappedData['work_center_name'] = $mappedData['wc_name'];

                    }

                } elseif ($targetTable === 'cost_center_master') {

                    if (in_array('cost_center_code', $dbColNames, true) && !empty($mappedData['cc_code'])) {

                        $mappedData['cost_center_code'] = $mappedData['cc_code'];

                    }

                    if (in_array('cost_center_name', $dbColNames, true) && !empty($mappedData['cc_name'])) {

                        $mappedData['cost_center_name'] = $mappedData['cc_name'];

                    }

                } elseif ($targetTable === 'material_transaction') {

                    // Normalize transaction type across all 5 canonical types:

                    // Purchase, Consumption, Production, Issue, Scrap Sales

                    $rawTxn = $mappedData['doc_type'] ?? $mappedData['transaction_type'] ?? $sourceRowMap['doc_type'] ?? $sourceRowMap['transaction_type'] ?? $sourceRowMap['type'] ?? $sourceRowMap['txn_type'] ?? $sourceRowMap['movement_type'] ?? '';

                    $normalizedTxn = normalizeMaterialTransactionType((string)$rawTxn, $sheetName ?: ($f['original_name'] ?? ''), $f['original_name'] ?? '', $f['sub_category_code'] ?? '');



                    if (in_array('doc_type', $dbColNames, true)) {

                        $mappedData['doc_type'] = $normalizedTxn;

                    }

                    if (in_array('transaction_type', $dbColNames, true)) {

                        $mappedData['transaction_type'] = $normalizedTxn;

                    }



                    // Flexible aliases from common transaction headers

                    if (empty($mappedData['doc_no'])) {

                        $mappedData['doc_no'] = $sourceRowMap['po_number'] ?? $sourceRowMap['wo_number'] ?? $sourceRowMap['issue_no'] ?? ('TXN-' . strtoupper(substr($normalizedTxn, 0, 3)) . '-' . $rowNum);

                    }

                    if (empty($mappedData['doc_date']) && !empty($sourceRowMap['txn_date'])) {

                        $mappedData['doc_date'] = normalizeExcelDate($sourceRowMap['txn_date']);

                    }

                    if (empty($mappedData['party_code']) && !empty($sourceRowMap['vendor_code'])) {

                        $mappedData['party_code'] = $sourceRowMap['vendor_code'];

                    }

                    if (empty($mappedData['party_name']) && !empty($sourceRowMap['vendor_name'])) {

                        $mappedData['party_name'] = $sourceRowMap['vendor_name'];

                    }

                    if (empty($mappedData['qty']) && !empty($sourceRowMap['produced_qty'])) {

                        $mappedData['qty'] = is_numeric($sourceRowMap['produced_qty']) ? $sourceRowMap['produced_qty'] : 0;

                    }

                    if (empty($mappedData['rate']) && !empty($sourceRowMap['unit_price'])) {

                        $mappedData['rate'] = is_numeric($sourceRowMap['unit_price']) ? $sourceRowMap['unit_price'] : 0;

                    }

                }



                // Check mandatory field validation

                $missingField = null;

                foreach ($catDef['required_fields'] as $reqField) {

                    if (empty($mappedData[$reqField])) {

                        $missingField = $reqField;

                        break;

                    }

                }



                if ($missingField) {

                    $totalFailed++;

                    dbQuery("

                        INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

                        VALUES(?, ?, ?, ?, ?, 'Missing Required Field', ?, 'Critical')

                    ", [$uploadId, $f['id'], $sheetName, $rowNum, $missingField, "Mandatory column '{$missingField}' is empty or invalid"]);

                    continue;

                }



                // Controlled Insert / Update / Unchanged handling

                $businessKeys = $catDef['business_key'];

                $whereClauses = [];

                $whereParams = [];



                foreach ($businessKeys as $bk) {

                    if (isset($mappedData[$bk]) && $mappedData[$bk] !== null) {

                        $whereClauses[] = "{$bk} = ?";

                        $whereParams[] = $mappedData[$bk];

                    }

                }



                // Add scope filter: company_code and plant location_code
                if (!$isMaster && in_array('location_code', $dbColNames, true) && $activeLocationCode !== '') {
                    $whereClauses[] = "location_code = ?";
                    $whereParams[] = $activeLocationCode;
                }

                if (in_array('company_code', $dbColNames, true)) {

                    $whereClauses[] = "company_code = ?";

                    $whereParams[] = $activeCompanyCode;

                }



                // For transaction data, enforce strict period scoping

                if (!$isMaster && $accountingPeriod && in_array('period_id', $dbColNames, true) && !in_array('period_id', $businessKeys, true)) {

                    $whereClauses[] = "period_id = ?";

                    $whereParams[] = (int)$accountingPeriod['period_id'];

                }



                // Isolate row operation with SAVEPOINT to guarantee consistency

                $spName = "sp_r_" . $rowNum;

                $targetPdo->exec("SAVEPOINT {$spName}");



                try {

                    if ($isGlobalSharedMaster && $targetTable === 'cost_center_master') {

                        // Align logical Cost Center fields with shared Global DB schema

                        if (isset($mappedData['cc_code']) && !in_array('cc_code', $dbColNames, true) && in_array('cost_center_code', $dbColNames, true)) {

                            $mappedData['cost_center_code'] = $mappedData['cc_code'];

                        }

                        if (isset($mappedData['cc_name']) && !in_array('cc_name', $dbColNames, true) && in_array('cost_center_name', $dbColNames, true)) {

                            $mappedData['cost_center_name'] = $mappedData['cc_name'];

                        }

                        if (isset($mappedData['status']) && !in_array('status', $dbColNames, true) && in_array('is_active', $dbColNames, true)) {

                            $mappedData['is_active'] = strcasecmp((string)$mappedData['status'], 'Inactive') === 0 ? 'false' : 'true';

                        }

                        if (in_array('plant_id', $dbColNames, true) && !array_key_exists('plant_id', $mappedData)) {

                            $mappedData['plant_id'] = null;

                        }

                        if (in_array('cost_basis_code', $dbColNames, true) && !isset($mappedData['cost_basis_code'])) {

                            $mappedData['cost_basis_code'] = $mappedData['cost_center_code'] ?? $mappedData['cc_code'] ?? null;

                        }

                        foreach ($whereClauses as $idxW => $wc) {

                            if ($wc === 'cc_code = ?' && !in_array('cc_code', $dbColNames, true) && in_array('cost_center_code', $dbColNames, true)) {

                                $whereClauses[$idxW] = 'cost_center_code = ?';

                            }

                        }

                        if (in_array('plant_id', $dbColNames, true)) {

                            $whereClauses[] = "plant_id IS NULL";

                        }

                        $mappedData = array_intersect_key($mappedData, array_flip($dbColNames));

                    }

                    $existingRow = null;

                    if (!empty($whereClauses)) {

                        $whereSql = implode(' AND ', $whereClauses);

                        $checkSql = "SELECT * FROM public.{$targetTable} WHERE {$whereSql} LIMIT 1";

                        $chkStmt = $targetPdo->prepare($checkSql);

                        $chkStmt->execute($whereParams);

                        $existingRow = $chkStmt->fetch(PDO::FETCH_ASSOC);

                    }



                    $nowTimestamp = date('Y-m-d H:i:s');

                    if ($existingRow) {

                        // Guard: Raw Material Master imports MUST NOT overwrite or reclassify Finished Goods or unrelated item types
                        if ($isRawMaterialMasterImport) {
                            $existingType = trim((string)($existingRow['item_type'] ?? ''));
                            if (strcasecmp($existingType, 'Raw Material') !== 0) {
                                $targetPdo->exec("ROLLBACK TO SAVEPOINT {$spName}");
                                $totalFailed++;
                                $shownType = ($existingType === '') ? '(unspecified/NULL)' : $existingType;
                                dbQuery("
                                    INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)
                                    VALUES(?, ?, ?, ?, ?, ?, ?, ?)
                                ", [
                                    $uploadId,
                                    $f['id'],
                                    $sheetName,
                                    $rowNum,
                                    'item_code',
                                    'Classification Conflict',
                                    "Cannot overwrite existing item '{$mappedData['item_code']}' because its item_type is '{$shownType}' (expected 'Raw Material').",
                                    'Critical'
                                ]);
                                continue;
                            }
                        }

                        // Compare incoming business fields vs existing row to determine if anything changed

                        $hasChanges = false;

                        $ignoredCols = ['id', 'item_id', 'work_center_id', 'cost_id', 'created_at', 'created_by', 'modified_at', 'modified_by'];



                        foreach ($mappedData as $c => $v) {

                            if (in_array($c, $ignoredCols, true)) continue;

                            $oldVal = $existingRow[$c] ?? null;



                            $vTrim = ($v === null) ? '' : trim((string)$v);

                            $oTrim = ($oldVal === null) ? '' : trim((string)$oldVal);



                            if (is_numeric($vTrim) && is_numeric($oTrim)) {

                                if (abs((float)$vTrim - (float)$oTrim) > 0.00001) {

                                    $hasChanges = true;

                                    break;

                                }

                            } else {

                                if ($vTrim !== $oTrim) {

                                    $hasChanges = true;

                                    break;

                                }

                            }

                        }



                        if (!$hasChanges) {

                            // UNCHANGED: Identical record, leave untouched (preserves modified_at & created_at)

                            $totalUnchanged++;

                        } else {

                            // CHANGED: Update existing record, preserve created_at & created_by, update modified_at & modified_by

                            if (in_array('modified_at', $dbColNames, true)) $mappedData['modified_at'] = $nowTimestamp;

                            if (in_array('modified_by', $dbColNames, true)) $mappedData['modified_by'] = $userId;

                            unset($mappedData['created_at'], $mappedData['created_by']);



                            $setClauses = [];

                            $setValues = [];

                            foreach ($mappedData as $col => $val) {

                                $setClauses[] = "{$col} = ?";

                                $setValues[] = $val;

                            }

                            $pkCol = ($targetTable === 'items') ? 'item_id' : (($targetTable === 'work_centers') ? 'work_center_id' : (($targetTable === 'standard_cost') ? 'cost_id' : 'id'));

                            $existingPk = $existingRow[$pkCol] ?? ($existingRow['id'] ?? null);

                            $setValues[] = $existingPk;



                            $updateSql = "UPDATE public.{$targetTable} SET " . implode(', ', $setClauses) . " WHERE {$pkCol} = ?";

                            $updStmt = $targetPdo->prepare($updateSql);

                            $updStmt->execute($setValues);

                            $totalUpdated++;

                        }

                    } else {

                        // INSERT: Brand new record, populate creation & modification audit fields

                        if (in_array('created_at', $dbColNames, true)) $mappedData['created_at'] = $nowTimestamp;

                        if (in_array('created_by', $dbColNames, true)) $mappedData['created_by'] = $userId;

                        if (in_array('modified_at', $dbColNames, true)) $mappedData['modified_at'] = $nowTimestamp;

                        if (in_array('modified_by', $dbColNames, true)) $mappedData['modified_by'] = $userId;

                        if (in_array('updated_at', $dbColNames, true)) $mappedData['updated_at'] = $nowTimestamp;

                        if (in_array('updated_by', $dbColNames, true)) $mappedData['updated_by'] = $userId;



                        $colsToInsert = array_keys($mappedData);

                        $colList = implode(', ', $colsToInsert);

                        $placeholders = implode(', ', array_fill(0, count($colsToInsert), '?'));

                        $insertValues = array_values($mappedData);



                        $insertSql = "INSERT INTO public.{$targetTable} ({$colList}) VALUES ({$placeholders})";

                        $insStmt = $targetPdo->prepare($insertSql);

                        $insStmt->execute($insertValues);

                        $totalImported++;

                    }



                    $targetPdo->exec("RELEASE SAVEPOINT {$spName}");

                } catch (Throwable $rowErr) {

                    try {

                        $targetPdo->exec("ROLLBACK TO SAVEPOINT {$spName}");

                    } catch (Throwable $rbErr) {}



                    $totalFailed++;

                    dbQuery("

                        INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

                        VALUES(?, ?, ?, ?, ?, 'Database Constraint Violation', ?, 'High')

                    ", [$uploadId, $f['id'], $sheetName, $rowNum, $catDef['business_key'][0] ?? 'row', $rowErr->getMessage()]);

                }

            }



            $targetPdo->commit();

        } catch (Throwable $txErr) {

            $targetPdo->rollBack();

            error_log("Transaction error during import: " . $txErr->getMessage());

            dbQuery("UPDATE public.uploads SET status = 'Failed', error_rows = 1 WHERE id = ?", [$uploadId]);

            dbQuery("

                INSERT INTO public.import_errors(upload_id, upload_file_id, sheet_name, row_number, field, error_type, error_message, severity)

                VALUES(?, ?, ?, 1, 'database', 'Database Execution Error', ?, 'Critical')

            ", [$uploadId, $f['id'] ?? null, $sheetName ?? 'Main Sheet', $txErr->getMessage()]);

            return [

                'ok'        => false,

                'upload_id' => $uploadId,

                'message'   => "Import Execution Error: " . $txErr->getMessage()

            ];

        }

    }



    $finalStatus = ($totalFailed === 0) ? 'Completed' : 'Completed with Errors';



    dbQuery("

        UPDATE public.uploads 

        SET status = ?, 

            success_rows = ?, 

            warning_rows = ?, 

            error_rows = ?, 

            duplicate_rows = ?, 

            inserted_rows = ?, 

            updated_rows = ?, 

            unchanged_rows = ?, 

            period_id = ?, 

            period_code = ?, 

            completed_at = now() 

        WHERE id = ?

    ", [

        $finalStatus, 

        $totalImported + $totalUpdated + $totalUnchanged, 

        $totalSkipped, 

        $totalFailed, 

        $totalUnchanged, 

        $totalImported, 

        $totalUpdated, 

        $totalUnchanged, 


        $accountingPeriod ? (int)$accountingPeriod['period_id'] : null, 


        $accountingPeriod ? ($accountingPeriod['period_code'] ?? $accountingPeriod['period_name']) : null, 

        $uploadId

    ]);



    logUploadAudit($userId, $username, 'IMPORT_COMPLETED', 'Upload Centre', null, 'Success', [

        'imported'      => $totalImported,

        'updated'       => $totalUpdated,

        'unchanged'     => $totalUnchanged,

        'skipped'       => $totalSkipped,
        'excluded'      => $totalExcluded,
        'groups_count'  => $totalGroupsIdentified ?? 0,

        'failed'        => $totalFailed,

        'customer_id'   => $customerId,

        'database_name' => $custDbName,

        'period'        => $accountingPeriod ? $accountingPeriod['period_name'] : null

    ]);



    clearUploadCentreCache();



    return [

        'ok'             => true,

        'upload_id'      => $uploadId,

        'imported'       => $totalImported,

        'updated'        => $totalUpdated,

        'unchanged'      => $totalUnchanged,

        'skipped'        => $totalSkipped,
        'excluded'       => $totalExcluded,
        'groups_count'   => $totalGroupsIdentified ?? 0,

        'failed'         => $totalFailed,

        'warnings'       => $integrityRes['warnings'] ?? [],

        'warnings_count' => count($integrityRes['warnings'] ?? []),

        'period'         => $accountingPeriod ? $accountingPeriod['period_name'] : null,

        'period_id'      => $accountingPeriod ? (int)$accountingPeriod['period_id'] : null,

        'database_name'  => $custDbName,

        'message'        => "Import Complete: {$totalImported} inserted, {$totalUpdated} updated, {$totalUnchanged} unchanged, {$totalFailed} errors." . (!empty($integrityRes['warnings']) ? " (" . count($integrityRes['warnings']) . " warnings logged)" : "")

    ];

}



// Fetch Detailed Row-Level Errors for an Upload Run from Neon DB

function getImportErrorsByUploadId($uploadId) {

    try {

        return dbQuery("

            SELECT id, upload_id, upload_file_id, sheet_name, row_number, field, source_value, target_field, error_type, error_message, severity, created_at

            FROM public.import_errors

            WHERE upload_id = ?

            ORDER BY sheet_name ASC, row_number ASC, id ASC

            LIMIT 500

        ", [$uploadId])->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {

        return [];

    }

}



// Fetch Audit Logs

function getUploadAuditLogs($limit = 100) {

    try {

        return dbQuery("

            SELECT audit_id, user_id, username, action, module, file_name, status, details, timestamp 

            FROM public.audit_logs 

            ORDER BY timestamp DESC 

            LIMIT " . (int)$limit

        )->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {

        return [];

    }

}



/**

 * Automatically ensures default mappings exist for all 11 target worksheet tables in the customer database.

 */

function ensureAllCustomerDefaultMappings(PDO $custPdo, string $companyCode, ?int $userId = 1): void {

    static $ensured = [];

    $key = spl_object_hash($custPdo) . '_' . strtolower($companyCode);

    if (isset($ensured[$key])) return;



    $defaults = [

        'items' => [

            'name'         => 'Item Master Product Master',

            'sheet'        => '01.ITEM-PRODUCT MASTER',

            'dataset_type' => 'MASTER',

            'mapping'      => [

                'item_type' => 'item_type', 'item_group_code' => 'item_group_code', 'item_group_name' => 'item_group_name',

                'item_code' => 'item_code', 'item_name' => 'item_name', 'unit_of_measure' => 'unit_of_measure',

                'std_rate' => 'std_rate', 'material_rate' => 'material_rate', 'labour_rate' => 'labour_rate',

                'overheads' => 'overheads', 'actual_rate' => 'actual_rate', 'total' => 'total',

                'grade' => 'grade', 'net_weight_kg' => 'net_weight_kg', 'gross_weight_kg' => 'gross_weight_kg',

                'upload' => 'upload', 'raw_material' => 'raw_material', 'product' => 'product', 'std_yield_pct' => 'std_yield_pct'

            ]

        ],

        'work_centers' => [

            'name'         => 'Work Center Master',

            'sheet'        => '02.WORK CENTER MASTER',

            'dataset_type' => 'MASTER',

            'mapping'      => [

                'wc_code' => 'wc_code', 'wc_name' => 'wc_name', 'wc_group_code' => 'wc_group_code',

                'wc_group_name' => 'wc_group_name', 'cc_code' => 'cc_code', 'cc_name' => 'cc_name',

                'std_mhr' => 'std_mhr', 'rated_hrs_day' => 'rated_hrs_day'

            ]

        ],

        'party_master' => [

            'name'         => 'Party Master',

            'sheet'        => '03.PARTY MASTER',

            'dataset_type' => 'MASTER',

            'mapping'      => [

                'type' => 'type', 'party_code' => 'party_code', 'party_name' => 'party_name',

                'party_pan' => 'party_pan', 'party_account' => 'party_account', 'state' => 'state',

                'payment_terms_days' => 'payment_terms_days'

            ]

        ],

        'cost_center_master' => [

            'name'         => 'Cost Center Master',

            'sheet'        => '04.COST_CENTER_MASTER',

            'dataset_type' => 'MASTER',

            'mapping'      => [

                'cc_code' => 'cc_code', 'cc_name' => 'cc_name', 'cc_type' => 'cc_type',

                'is_production' => 'is_production', 'shift_capacity_hrs_per_month' => 'shift_capacity_hrs_per_month'

            ]

        ],

        'standard_cost' => [

            'name'         => 'Standard Cost',

            'sheet'        => '05. STANDARD_COST',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'product_code' => 'product_code', 'std_material' => 'std_material', 'std_conversion' => 'std_conversion',

                'std_total_cost' => 'std_total_cost', 'std_rev_date' => 'std_revision_date', 'std_revision_date' => 'std_revision_date',

                'processed_material' => 'processed_material', 'processed_conversion' => 'processed_conversion', 'processed_total_cost' => 'processed_total_cost'

            ]

        ],

        'bom' => [

            'name'         => 'Bill of Materials',

            'sheet'        => '05.A_BOM',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'parent_item_code' => 'parent_item_code', 'item_code' => 'item_code', 'parent_item_qty' => 'parent_item_qty',

                'child_item_qty' => 'child_item_qty', 'uom' => 'uom', 'material_rate' => 'material_rate',

                'labour_rate' => 'labour_rate', 'std_rate' => 'std_rate', 'processed_material_rate' => 'processed_material_rate',

                'processed_labour_rate' => 'processed_labour_rate', 'processed_std_rate' => 'processed_std_rate',

                'scrap_item_code' => 'scrap_item_code', 'scrap_qty' => 'scrap_qty', 'scrap_unit' => 'scrap_unit',

                'byproduct_item_code' => 'byproduct_item_code', 'byproduct_qty' => 'byproduct_qty', 'byproduct_unit' => 'byproduct_unit',

                'wc_code' => 'wc_code'

            ]

        ],

        'routing' => [

            'name'         => 'Routing Master',

            'sheet'        => '05.B_ROUTING',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'product_code' => 'product_code', 'cc_code' => 'cc_code', 'machine_code' => 'machine_code',

                'std_machine_hrs' => 'std_machine_hrs', 'std_labour_hrs' => 'std_labour_hrs',

                'std_machine_hr_rate' => 'std_machine_hr_rate', 'std_labour_rate' => 'std_labour_rate',

                'std_conversion_cost' => 'std_conversion_cost'

            ]

        ],

        'material_transaction' => [

            'name'         => 'Material Transactions',

            'sheet'        => '06.MATERIAL TRANSACTION',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'doc_type' => 'doc_type', 'doc_no' => 'doc_no', 'doc_date' => 'doc_date',

                'party_code' => 'party_code', 'party_name' => 'party_name', 'item_code' => 'item_code',

                'item_name' => 'item_name', 'uom' => 'uom', 'qty' => 'qty', 'rejected_qty' => 'rejected_qty',

                'gross_weight' => 'gross_weight', 'net_weight' => 'net_weight', 'weight_unit' => 'weight_unit',

                'actual_yield' => 'actual_yield', 'std_yield' => 'std_yield', 'rate' => 'rate', 'amount' => 'amount',

                'std_rate' => 'std_rate', 'actual_rate' => 'actual_rate', 'std_realisation_rate' => 'std_realisation_rate',

                'approval_ref' => 'approval_ref', 'remarks' => 'remarks', 'cc_code' => 'cc_code', 'product_code' => 'product_code'

            ]

        ],

        'downtime' => [

            'name'         => 'Machine Downtime',

            'sheet'        => '07.DOWNTIME',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'log_date' => 'log_date', 'machine_code' => 'machine_code', 'machine_name' => 'machine_name',

                'cc_code' => 'cc_code', 'rated_hrs' => 'rated_hrs', 'run_hrs' => 'run_hrs',

                'breakdown_hrs' => 'breakdown_hrs', 'idle_hrs' => 'idle_hrs', 'power_units_kwh' => 'power_units_kwh'

            ]

        ],

        'finance_transaction' => [

            'name'         => 'Finance Transactions',

            'sheet'        => '08.FINANCE TRANSACTION',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'no' => 'no', 'date' => 'date', 'oh_code' => 'oh_code', 'oh_name' => 'oh_name',

                'oh_behaviour' => 'oh_behaviour', 'cc_code' => 'cc_code', 'cc_name' => 'cc_name',

                'amount' => 'amount', 'remarks' => 'remarks'

            ]

        ],

        'trial_balance' => [

            'name'         => 'Trial Balance',

            'sheet'        => '09.TRIAL BALANCE',

            'dataset_type' => 'TRANSACTION',

            'mapping'      => [

                'acc_code' => 'acc_code', 'description' => 'description', 'opening_balance' => 'opening_balance',

                'opening_balance_sign_d_c' => 'opening_balance_sign_d_c', 'opening_debit_opening_credit' => 'opening_debit_opening_credit',

                'transacted_debit' => 'transacted_debit', 'transacted_credit' => 'transacted_credit',

                'closing_balance' => 'closing_balance', 'closing_balance_sign_d_c' => 'closing_balance_sign_d_c',

                'closing_debit_closing_credit' => 'closing_debit_closing_credit'

            ]

        ]

    ];



    try {

        $chkStmt = $custPdo->prepare("

            SELECT COUNT(*) 

            FROM public.saved_mappings 

            WHERE LOWER(company_code) = LOWER(?) AND LOWER(target_table) = LOWER(?)

        ");



        $insStmt = $custPdo->prepare("

            INSERT INTO public.saved_mappings (company_code, target_table, sheet_name, mapping, created_by, created_at, updated_at)

            VALUES (?, ?, ?, ?::jsonb, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)

            ON CONFLICT (LOWER(company_code), LOWER(target_table), LOWER(sheet_name))

            DO NOTHING

        ");



        foreach ($defaults as $tbl => $def) {

            $chkStmt->execute([$companyCode, $tbl]);

            $exists = (int)$chkStmt->fetchColumn();

            if ($exists === 0) {

                $insStmt->execute([$companyCode, $tbl, $def['sheet'], json_encode($def['mapping']), $userId ?: 1]);

            }

        }

        $ensured[$key] = true;

    } catch (Throwable $e) {

        error_log("ensureAllCustomerDefaultMappings error: " . $e->getMessage());

    }

}



/**

 * Updates or creates a persistent column mapping in the customer's dedicated database,

 * directly from the Mapping Centre. Strictly validates user company membership.

 */

function updateCustomerSavedMapping(string $targetTable, array $mapping, ?string $sheetName = null, ?string $companyCode = null, ?array $user = null): array {

    // Validate Duplicate Target Column Assignments (Phase 2A - Change 1)

    $dupCheck = validateMappingDuplicateTargets($mapping);

    if (!$dupCheck['valid']) {

        return [

            'ok'         => false,

            'code'       => 'DUPLICATE_TARGET_ASSIGNMENT',

            'message'    => $dupCheck['message'],

            'duplicates' => $dupCheck['duplicates']

        ];

    }



    if (!$user) {

        $user = getAuthUser();

    }

    $userId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));

    $targetTable = strtolower(trim($targetTable));

    $sheetName = $sheetName ? trim($sheetName) : '';



    $orgContext = getActiveOrganizationContext();

    if (empty($companyCode)) {

        $companyCode = trim($orgContext['company_code'] ?? ($_SESSION['active_company_code'] ?? ''));

    }

    $companyId = $orgContext['company_id'] ?? ($_SESSION['active_company_id'] ?? null);



    if (empty($companyCode) && !empty($companyId)) {

        $cStmt = dbQuery("SELECT company_code FROM companies WHERE company_id = ?", [$companyId]);

        $companyCode = trim($cStmt->fetchColumn() ?: '');

    }



    if (!empty($companyCode) && empty($companyId)) {

        $cStmt = dbQuery("SELECT company_id FROM companies WHERE LOWER(company_code) = LOWER(?)", [$companyCode]);

        $cid = $cStmt->fetchColumn();

        if ($cid) $companyId = (int)$cid;

    }



    if (empty($companyCode) && $userId && function_exists('getUserAccessibleCompanies')) {

        $userComps = getUserAccessibleCompanies($userId);

        if (!empty($userComps)) {

            $companyCode = trim($userComps[0]['company_code'] ?? '');

            $companyId = (int)($userComps[0]['company_id'] ?? 0);

        }

    }



    // Phase 2A (Change 3): Safe fail if company context cannot be resolved; no hardcoded fallbacks

    if (empty($companyCode)) {

        return [

            'ok'      => false,

            'code'    => 'MISSING_COMPANY_CONTEXT',

            'message' => 'Unable to resolve active company context. Please select an active company before updating column mappings.'

        ];

    }



    // Security Check: Verify that the user belongs to that company

    if ($userId && !isPlatformAdmin($userId) && !isCmaAdmin($userId)) {

        $hasAccess = false;

        if ($companyId && function_exists('userCanAccessCompany')) {

            $hasAccess = userCanAccessCompany($userId, $companyId);

        }

        if (!$hasAccess && !empty($companyCode) && function_exists('getUserAccessibleCompanies')) {

            $userComps = getUserAccessibleCompanies($userId);

            foreach ($userComps as $uc) {

                if (strcasecmp(trim($uc['company_code'] ?? ''), $companyCode) === 0) {

                    $hasAccess = true;

                    break;

                }

            }

        }

        if (!$hasAccess) {

            return [

                'ok'      => false,

                'message' => "Authorization Error: You are only allowed to modify mappings for companies you belong to ({$companyCode})."

            ];

        }

    }



    // Connect to Customer DB

    $custDbContext = getUserCustomerDbContext($user);

    $custPdo = $custDbContext['pdo'];

    $custDbName = $custDbContext['database_name'];

    ensureCustomerSavedMappingsTable($custPdo);



    $jsonMapping = json_encode($mapping);



    // If updating standard_cost or a target table with multiple sheet entries, update all sheet variants for this table

    $updAll = $custPdo->prepare("

        UPDATE public.saved_mappings 

        SET mapping = ?::jsonb, updated_at = CURRENT_TIMESTAMP, created_by = ?

        WHERE LOWER(company_code) = LOWER(?) AND LOWER(target_table) = LOWER(?)

    ");

    $updAll->execute([$jsonMapping, $userId, $companyCode, $targetTable]);

    $affected = $updAll->rowCount();



    if ($affected === 0) {

        $ins = $custPdo->prepare("

            INSERT INTO public.saved_mappings (company_code, target_table, sheet_name, mapping, created_by, created_at, updated_at)

            VALUES (?, ?, ?, ?::jsonb, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)

            ON CONFLICT (LOWER(company_code), LOWER(target_table), LOWER(sheet_name))

            DO UPDATE SET 

                mapping = EXCLUDED.mapping,

                updated_at = CURRENT_TIMESTAMP,

                created_by = EXCLUDED.created_by

        ");

        $ins->execute([$companyCode, $targetTable, $sheetName, $jsonMapping, $userId]);

    }



    $updatedRow = $custPdo->prepare("

        SELECT id, updated_at 

        FROM public.saved_mappings 

        WHERE LOWER(company_code) = LOWER(?) AND LOWER(target_table) = LOWER(?) 

        ORDER BY updated_at DESC LIMIT 1

    ");

    $updatedRow->execute([$companyCode, $targetTable]);

    $latest = $updatedRow->fetch(PDO::FETCH_ASSOC);



    logUploadAudit($userId, $user['username'] ?? 'User', 'MAPPING_CENTRE_UPDATED', 'Mapping Centre', $targetTable, 'Success', [

        'database_name' => $custDbName,

        'company_code'  => $companyCode,

        'target_table'  => $targetTable,

        'sheet_name'    => $sheetName,

        'columns'       => count($mapping)

    ]);



    return [

        'ok'            => true,

        'message'       => "Mapping for '{$targetTable}' successfully updated in customer database ({$custDbName}) for company '{$companyCode}'.",

        'id'            => $latest['id'] ?? null,

        'updated_at'    => $latest['updated_at'] ?? date('Y-m-d H:i:s'),

        'database_name' => $custDbName,

        'company_code'  => $companyCode,

        'target_table'  => $targetTable,

        'sheet_name'    => $sheetName,

        'mapping'       => $mapping

    ];

}



/**

 * Fetch dynamic mapping configurations strictly from the active customer's dedicated database.

 */

function getMappingConfigurationsData(?array $user = null): array {

    if (!$user) {

        $user = getAuthUser();

    }

    $userId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));



    try {

        $custDbContext = getUserCustomerDbContext($user);

        $custPdo = $custDbContext['pdo'];

        $custDbName = $custDbContext['database_name'];

        ensureCustomerSavedMappingsTable($custPdo);



        // Resolve active company code

        $orgContext = getActiveOrganizationContext();

        $companyCode = trim($orgContext['company_code'] ?? ($_SESSION['active_company_code'] ?? ''));

        $companyId = $orgContext['company_id'] ?? ($_SESSION['active_company_id'] ?? null);



        if (empty($companyCode) && !empty($companyId)) {

            $cStmt = dbQuery("SELECT company_code FROM companies WHERE company_id = ?", [$companyId]);

            $companyCode = trim($cStmt->fetchColumn() ?: '');

        }

        if (empty($companyCode) && $userId && function_exists('getUserAccessibleCompanies')) {

            $userComps = getUserAccessibleCompanies($userId);

            if (!empty($userComps)) {

                $companyCode = trim($userComps[0]['company_code'] ?? '');

            }

        }

        if (empty($companyCode)) {

            return [

                'database_name' => $custDbName,

                'company_code'  => '',

                'can_edit'      => false,

                'mappings'      => []

            ];

        }



        // Ensure default mappings are seeded for this customer and company

        ensureAllCustomerDefaultMappings($custPdo, $companyCode, $userId);



        // Determine user edit permission for this company

        $canEdit = true;

        if ($userId && !isPlatformAdmin($userId) && !isCmaAdmin($userId)) {

            $hasAccess = false;

            if ($companyId && function_exists('userCanAccessCompany')) {

                $hasAccess = userCanAccessCompany($userId, $companyId);

            }

            if (!$hasAccess && !empty($companyCode) && function_exists('getUserAccessibleCompanies')) {

                $userComps = getUserAccessibleCompanies($userId);

                foreach ($userComps as $uc) {

                    if (strcasecmp(trim($uc['company_code'] ?? ''), $companyCode) === 0) {

                        $hasAccess = true;

                        break;

                    }

                }

            }

            $canEdit = $hasAccess;

        }



        // Fetch all saved mappings for this company from customer DB (group by target_table to show 1 clean rule per entity)

        $stmt = $custPdo->prepare("

            SELECT DISTINCT ON (LOWER(target_table)) 

                   id, company_code, target_table, sheet_name, mapping, updated_at, created_by

            FROM public.saved_mappings

            WHERE LOWER(company_code) = LOWER(?)

            ORDER BY LOWER(target_table) ASC, updated_at DESC

        ");

        $stmt->execute([$companyCode]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);



        $defs = getFinalizedCategoryDefinitions();

        $result = [];



        foreach ($rows as $r) {

            $tTable = strtolower(trim($r['target_table']));

            $mappingArr = is_array($r['mapping']) ? $r['mapping'] : json_decode($r['mapping'], true);

            if (!is_array($mappingArr)) $mappingArr = [];



            // Match category definition for metadata

            $defMatch = null;

            foreach ($defs as $d) {

                if (strtolower($d['target_table']) === $tTable) {

                    $defMatch = $d;

                    break;

                }

            }



            // Get available columns in customer DB target table

            $dbCols = getTargetTableColumns($tTable, $custPdo);

            $dbColNames = array_column($dbCols, 'column_name');



            $result[] = [

                'id'             => (int)$r['id'],

                'company_code'   => $r['company_code'],

                'target_table'   => $tTable,

                'sheet_name'     => $r['sheet_name'] ?: ($defMatch['sheet_name'] ?? $tTable),

                'dataset_name'   => $defMatch['name'] ?? ucwords(str_replace('_', ' ', $tTable)),

                'dataset_type'   => $defMatch['dataset_type'] ?? (isMasterDataset($tTable) ? 'MASTER' : 'TRANSACTION'),

                'mapping'        => $mappingArr,

                'mapping_count'  => count($mappingArr),

                'target_columns' => $dbColNames,

                'updated_at'     => $r['updated_at'],

                'database_name'  => $custDbName,

                'can_edit'       => $canEdit

            ];

        }



        return [

            'database_name' => $custDbName,

            'company_code'  => $companyCode,

            'can_edit'      => $canEdit,

            'mappings'      => $result

        ];

    } catch (Throwable $e) {

        error_log("getMappingConfigurationsData error: " . $e->getMessage());

        return [

            'database_name' => 'Unknown',

            'company_code'  => '',

            'can_edit'      => false,

            'mappings'      => []

        ];

    }

}



// Fetch Dynamic Master Groups Data from Neon DB

function getMasterGroupsData() {

    try {

        return dbQuery("

            SELECT mg.id, mg.code, mg.name, mg.description, mg.status, mg.created_at,

                   count(sc.id) as sub_count

            FROM public.master_groups mg

            LEFT JOIN public.sub_categories sc ON sc.master_group_id = mg.id

            GROUP BY mg.id

            ORDER BY mg.id

        ")->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {

        return [];

    }

}

