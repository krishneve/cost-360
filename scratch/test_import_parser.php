<?php
/**
 * Comprehensive Master Import File Parser
 */

function parseMasterImportFile(string $filePath, string $originalFilename, string $module): array {
    if (!file_exists($filePath)) {
        throw new Exception("Uploaded file does not exist: {$filePath}");
    }

    $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
    $rawRows = [];

    if ($ext === 'xlsx') {
        $rawRows = parseXlsxFile($filePath);
    } elseif ($ext === 'csv' || $ext === 'txt') {
        $rawRows = parseCsvFile($filePath);
    } elseif ($ext === 'xls') {
        // Check if legacy binary BIFF8 or HTML/CSV disguised as .xls
        $handle = fopen($filePath, 'rb');
        $headerBytes = fread($handle, 8);
        fclose($handle);

        if (substr($headerBytes, 0, 4) === "\xD0\xCF\x11\xE0") {
            throw new Exception("Legacy .xls binary format detected. Please save or export your spreadsheet as modern .xlsx or .csv.");
        }
        $rawRows = parseCsvFile($filePath);
    } else {
        throw new Exception("Unsupported file format (.{$ext}). Supported formats are .xlsx and .csv.");
    }

    if (empty($rawRows)) {
        return [
            'success' => true,
            'module' => $module,
            'total_rows' => 0,
            'rows' => []
        ];
    }

    return mapRawRowsToMasterModule($rawRows, $module);
}

function parseXlsxFile(string $filePath): array {
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new Exception("Unable to open XLSX archive. The file may be corrupted, empty, or password-protected.");
    }

    // 1. Shared Strings
    $sharedStrings = [];
    $ssContent = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssContent !== false) {
        $cleaned = preg_replace('/<(\/?)[a-zA-Z0-9_\-]+:([a-zA-Z0-9_\-]+)/', '<$1$2', $ssContent);
        $xml = @simplexml_load_string($cleaned);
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
        $relsXml = @simplexml_load_string($relsContent);
        if ($relsXml) {
            foreach ($relsXml->Relationship as $rel) {
                $rels[(string)$rel['Id']] = (string)$rel['Target'];
            }
        }
    }

    // 3. Sheets in workbook.xml
    $wbContent = $zip->getFromName('xl/workbook.xml');
    if ($wbContent === false) {
        $zip->close();
        throw new Exception("Invalid XLSX file: missing xl/workbook.xml.");
    }

    $wbXml = @simplexml_load_string($wbContent);
    if (!$wbXml || !isset($wbXml->sheets->sheet)) {
        $zip->close();
        throw new Exception("No worksheets found in XLSX file.");
    }

    // Select the first valid worksheet
    $targetPath = null;
    foreach ($wbXml->sheets->sheet as $sheet) {
        $rId = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $rels[$rId] ?? '';
        $candidate = (strpos($target, 'xl/') !== 0 && strpos($target, '/') !== 0) ? 'xl/' . $target : ltrim($target, '/');
        if ($zip->locateName($candidate) !== false) {
            $targetPath = $candidate;
            break;
        }
    }

    if (!$targetPath) {
        $zip->close();
        throw new Exception("Could not locate active worksheet data in XLSX archive.");
    }

    $sheetContent = $zip->getFromName($targetPath);
    $zip->close();

    if ($sheetContent === false) {
        throw new Exception("Unable to read worksheet content from XLSX archive.");
    }

    $sheetXml = @simplexml_load_string($sheetContent);
    if (!$sheetXml || !isset($sheetXml->sheetData->row)) {
        return [];
    }

    $colCoordToIdx = function($cellRef) {
        $letters = preg_replace('/[0-9]/', '', $cellRef);
        $col = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $col = $col * 26 + (ord(strtoupper($letters[$i])) - 64);
        }
        return $col - 1;
    };

    $rows = [];
    foreach ($sheetXml->sheetData->row as $r) {
        $rowCells = [];
        $maxCol = 0;
        foreach ($r->c as $c) {
            $ref = (string)$c['r'];
            $colIdx = $colCoordToIdx($ref);
            if ($colIdx > $maxCol) $maxCol = $colIdx;

            $t = (string)$c['t'];
            $val = isset($c->v) ? (string)$c->v : '';
            if ($t === 's' && is_numeric($val) && isset($sharedStrings[(int)$val])) {
                $val = $sharedStrings[(int)$val];
            } elseif ($t === 'inlineStr' && isset($c->is->t)) {
                $val = (string)$c->is->t;
            } elseif ($t === 'str') {
                $val = (string)$c->v;
            }
            $rowCells[$colIdx] = trim((string)$val);
        }

        $fullRow = [];
        for ($i = 0; $i <= $maxCol; $i++) {
            $fullRow[$i] = $rowCells[$i] ?? '';
        }

        // Only include if row has at least one non-empty value
        if (array_filter($fullRow, fn($v) => $v !== '') !== []) {
            $rows[] = $fullRow;
        }
    }

    return $rows;
}

function parseCsvFile(string $filePath): array {
    $rows = [];
    $content = file_get_contents($filePath);
    if ($content === false) {
        throw new Exception("Unable to read CSV file.");
    }

    // Strip UTF-8 BOM if present
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

    // Convert Windows-1252 / ISO-8859-1 to UTF-8 if necessary
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
    }

    $lines = preg_split('/\r\n|\n|\r/', $content);
    if (empty($lines)) {
        return [];
    }

    // Auto-detect delimiter from non-empty first lines
    $delimiter = ',';
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $commaCount = substr_count($line, ',');
        $tabCount = substr_count($line, "\t");
        $semiCount = substr_count($line, ';');
        if ($tabCount > $commaCount && $tabCount > $semiCount) {
            $delimiter = "\t";
        } elseif ($semiCount > $commaCount) {
            $delimiter = ';';
        }
        break;
    }

    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $fields = str_getcsv($line, $delimiter);
        $cleaned = array_map('trim', $fields);
        if (array_filter($cleaned, fn($v) => $v !== '') !== []) {
            $rows[] = $cleaned;
        }
    }

    return $rows;
}

function mapRawRowsToMasterModule(array $rawRows, string $module): array {
    $normalizedModule = strtolower(str_replace('_', '-', $module));

    $schemaMap = [
        'pl-groups' => [
            'code_key' => 'pl_group_code',
            'name_key' => 'pl_group_name',
            'desc_key' => 'description',
            'aliases' => [
                'pl_group_code' => ['pl_group_code', 'pl group code', 'p&l group code', 'group code', 'code', 'group_code', 'p&l code', 'acode', 'acc_code', 'account_code'],
                'pl_group_name' => ['pl_group_name', 'pl group name', 'p&l group name', 'group name', 'name', 'group_name', 'p&l group', 'p&l', 'aname', 'acc_name', 'account_name'],
                'description'   => ['description', 'desc', 'remarks', 'details', 'group description'],
                'display_order' => ['display_order', 'display order', 'order', 'sort order', 'sort'],
                'status'        => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ],
        'cost-centers' => [
            'code_key' => 'cost_center_code',
            'name_key' => 'cost_center_name',
            'desc_key' => 'description',
            'aliases' => [
                'cost_center_code' => ['cost_center_code', 'cost center code', 'cost center', 'cc code', 'code', 'cc_code', 'cc'],
                'cost_center_name' => ['cost_center_name', 'cost center name', 'cost center description', 'cc name', 'name', 'cc_name'],
                'description'      => ['description', 'desc', 'remarks', 'details'],
                'department'       => ['department', 'dept', 'cost center department'],
                'status'           => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ],
        'nature-of-expenses' => [
            'code_key' => 'expense_code',
            'name_key' => 'nature_of_expense',
            'desc_key' => 'description',
            'aliases' => [
                'expense_code'      => ['expense_code', 'expense code', 'code', 'exp code', 'exp_code'],
                'nature_of_expense' => ['nature_of_expense', 'nature of expense', 'expense nature', 'expense name', 'name', 'nature'],
                'description'       => ['description', 'desc', 'remarks', 'details'],
                'expense_category'  => ['expense_category', 'expense category', 'category', 'exp category'],
                'status'            => ['status', 'state', 'active/inactive', 'is_active']
            ]
        ]
    ];

    $cfg = $schemaMap[$normalizedModule] ?? $schemaMap['pl-groups'];

    // Scan first 5 rows to locate header row
    $headerRowIdx = -1;
    $headerIndices = [];

    for ($rIdx = 0; $rIdx < min(5, count($rawRows)); $rIdx++) {
        $row = $rawRows[$rIdx];
        $matches = [];
        foreach ($row as $colIdx => $val) {
            $cleanVal = strtolower(trim(preg_replace('/[^a-zA-Z0-9&]/', ' ', (string)$val)));
            $cleanVal = preg_replace('/\s+/', ' ', $cleanVal);

            foreach ($cfg['aliases'] as $targetField => $aliasList) {
                if (in_array($cleanVal, $aliasList, true)) {
                    $matches[$targetField] = $colIdx;
                    break;
                }
            }
        }
        // If row matches both code and name, it's definitely the header row
        if (isset($matches[$cfg['code_key']]) || isset($matches[$cfg['name_key']])) {
            $headerRowIdx = $rIdx;
            $headerIndices = $matches;
            break;
        }
    }

    $hasHeader = ($headerRowIdx !== -1);
    $dataRows = $hasHeader ? array_slice($rawRows, $headerRowIdx + 1) : $rawRows;
    $parsedRecords = [];

    foreach ($dataRows as $row) {
        $record = [
            'status' => 'Active'
        ];

        if ($hasHeader) {
            foreach ($cfg['aliases'] as $targetField => $aliasList) {
                if (isset($headerIndices[$targetField])) {
                    $colIdx = $headerIndices[$targetField];
                    $record[$targetField] = trim((string)($row[$colIdx] ?? ''));
                }
            }
        } else {
            // Positional mapping
            $record[$cfg['code_key']] = trim((string)($row[0] ?? ''));
            $record[$cfg['name_key']] = trim((string)($row[1] ?? ''));
            $record[$cfg['desc_key']] = trim((string)($row[2] ?? ''));

            if ($normalizedModule === 'nature-of-expenses') {
                $record['expense_category'] = trim((string)($row[3] ?? 'Direct'));
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            } elseif ($normalizedModule === 'cost-centers') {
                $record['department'] = trim((string)($row[3] ?? ''));
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            } elseif ($normalizedModule === 'pl-groups') {
                $record['display_order'] = is_numeric($row[3] ?? '') ? (int)$row[3] : 10;
                $record['status'] = trim((string)($row[4] ?? 'Active'));
            }
        }

        // Sanitization and normalization
        $code = strtoupper(trim((string)($record[$cfg['code_key']] ?? '')));
        $code = preg_replace('/\s+/', '_', $code);
        $record[$cfg['code_key']] = $code;

        $record[$cfg['name_key']] = trim((string)($record[$cfg['name_key']] ?? ''));
        $record[$cfg['desc_key']] = trim((string)($record[$cfg['desc_key']] ?? ''));

        $st = strtolower(trim((string)($record['status'] ?? 'Active')));
        $record['status'] = ($st === 'inactive' || $st === '0' || $st === 'false') ? 'Inactive' : 'Active';

        if ($normalizedModule === 'pl-groups') {
            $record['display_order'] = !empty($record['display_order']) && is_numeric($record['display_order']) ? (int)$record['display_order'] : 10;
        } elseif ($normalizedModule === 'nature-of-expenses') {
            $validCats = ['Direct', 'Indirect', 'Fixed', 'Variable', 'Semi-Variable', 'Administrative'];
            $cat = trim((string)($record['expense_category'] ?? 'Direct'));
            $matched = false;
            foreach ($validCats as $vc) {
                if (strcasecmp($vc, $cat) === 0) {
                    $record['expense_category'] = $vc;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $record['expense_category'] = 'Direct';
            }
        } elseif ($normalizedModule === 'cost-centers') {
            $record['department'] = trim((string)($record['department'] ?? ''));
        }

        // Guard against non-printable binary junk or empty rows
        $hasContent = !empty($record[$cfg['code_key']]) || !empty($record[$cfg['name_key']]);
        if ($hasContent) {
            $isBinaryJunk = preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $record[$cfg['code_key']]) ||
                            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $record[$cfg['name_key']]);
            if (!$isBinaryJunk) {
                $parsedRecords[] = $record;
            }
        }
    }

    return [
        'success'    => true,
        'module'     => $normalizedModule,
        'total_rows' => count($parsedRecords),
        'rows'       => $parsedRecords
    ];
}

// Tests
echo "--- TEST 1: plant.xlsx ---\n";
if (file_exists(__DIR__ . '/../plant.xlsx')) {
    $raw = parseXlsxFile(__DIR__ . '/../plant.xlsx');
    echo "Raw rows count: " . count($raw) . "\n";
    if (!empty($raw)) {
        echo "Row 0: " . json_encode($raw[0]) . "\n";
    }
    $res = parseMasterImportFile(__DIR__ . '/../plant.xlsx', 'plant.xlsx', 'pl-groups');
    echo "plant.xlsx rows parsed: " . $res['total_rows'] . "\n";
    if (!empty($res['rows'])) {
        print_r($res['rows'][0]);
    }
}

echo "\n--- TEST 2: Tab-delimited CSV with Nature of Expenses ---\n";
$tsv = "Expense Code\tNature of Expense\tDescription\tCategory\tStatus\n" .
       "EXP_DIR_MAT\tDirect Material\tRaw iron & alloys\tDirect\tActive\n" .
       "EXP_PWR_MFG\tPower & Fuel\tHigh voltage line\tVariable\tActive\n";
file_put_contents(__DIR__ . '/test_noe.tsv', $tsv);
$res2 = parseMasterImportFile(__DIR__ . '/test_noe.tsv', 'test_noe.csv', 'nature-of-expenses');
echo "TSV rows parsed: " . $res2['total_rows'] . "\n";
print_r($res2['rows']);
unlink(__DIR__ . '/test_noe.tsv');

echo "\n--- TEST 3: Positional CSV for Cost Centers without headers ---\n";
$posCsv = "CC_TOOL_01,Tool Room & Die Maintenance,Precision tool sharpening,Tooling,Active\n" .
          "CC_QA_02,Quality Assurance Lab,Spectrometry and CMM,Quality,Active\n";
file_put_contents(__DIR__ . '/test_cc_pos.csv', $posCsv);
$res3 = parseMasterImportFile(__DIR__ . '/test_cc_pos.csv', 'test_cc_pos.csv', 'cost-centers');
echo "Positional CSV rows parsed: " . $res3['total_rows'] . "\n";
print_r($res3['rows']);
unlink(__DIR__ . '/test_cc_pos.csv');
