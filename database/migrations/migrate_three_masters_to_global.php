<?php
/**
 * COST360 Controlled Migration: Move MIS Master, Schedule III Group Master, and Costing Basis Master
 * from individual Customer Databases into Primary Global Database (cost360-neon-local).
 *
 * Usage:
 *   c:\xampp\php\php.exe database\migrations\migrate_three_masters_to_global.php --dry-run
 *   c:\xampp\php\php.exe database\migrations\migrate_three_masters_to_global.php --apply
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = __DIR__ . '/../..';
require_once $root . '/config/database.php';

$apply = in_array('--apply', $argv, true);
$globalPdo = getDbConnection();
$tables = [
    'mis_master' => [
        'fk_col' => 'mis_master_id',
        'cols' => ['company_code','code','name','description','parent_id','level','display_order','mis_type','group_category','is_header','is_posting_allowed','normal_balance','is_active','is_system_defined','is_editable','effective_from','effective_to','version','remarks','created_at','created_by','updated_at','updated_by','deleted_at','deleted_by'],
        'compare_ignore' => ['id','parent_id','company_code','created_at','updated_at','effective_from']
    ],
    'schedule_iii_group_master' => [
        'fk_col' => 'schedule_iii_group_id',
        'cols' => ['company_code','code','name','description','parent_id','level','display_order','schedule_type','schedule_division','group_category','is_header','is_posting_allowed','normal_balance','is_active','is_system_defined','is_editable','effective_from','effective_to','version','remarks','created_at','created_by','updated_at','updated_by','deleted_at','deleted_by'],
        'compare_ignore' => ['id','parent_id','company_code','created_at','updated_at','effective_from']
    ],
    'costing_basis_master' => [
        'fk_col' => 'costing_basis_id',
        'cols' => ['company_code','code','name','description','parent_id','level','display_order','cost_nature','cost_element','cost_behavior','functional_area','allocation_required','allocation_method','include_in_product_cost','include_in_cost_sheet','is_active','is_system_defined','is_editable','effective_from','effective_to','version','remarks','created_at','created_by','updated_at','updated_by','deleted_at','deleted_by'],
        'compare_ignore' => ['id','parent_id','company_code','created_at','updated_at','effective_from']
    ],
];

echo "Mode: " . ($apply ? "APPLY" : "DRY-RUN") . "\n\n";

// 1. Ensure target tables exist in Global DB
$mig010Sql = file_get_contents(__DIR__ . '/010_mis_schedule3_costing_basis_masters.sql');
if ($apply) {
    $globalPdo->exec($mig010Sql);
    echo "[OK] Ensured 3 master tables exist in Global DB.\n";
}

// 2. Discover all registered customer databases dynamically
$custRows = $globalPdo->query("
    SELECT c.customer_id, c.customer_code, c.customer_name,
           COALESCE(cd.database_name, 'cust' || c.customer_id) AS database_name
    FROM public.customers c
    LEFT JOIN public.customer_databases cd ON cd.customer_id = c.customer_id
    ORDER BY c.customer_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$reachable = [];
$unreachable = [];
$backupPayload = ['generated_at' => gmdate('c'), 'customers' => []];
$consolidated = []; // table => [ upper_code => canonical_row_info ]
$conflicts = [];
$duplicatesSkipped = [];

foreach ($custRows as $c) {
    $cid = (int)$c['customer_id'];
    $dbName = $c['database_name'];
    try {
        $cpdo = getCustomerDbConnection($cid);
        $entry = ['customer_id' => $cid, 'customer_code' => $c['customer_code'], 'db' => $dbName, 'pdo' => $cpdo, 'tables' => []];
        foreach ($tables as $t => $meta) {
            $exists = (bool)$cpdo->query("SELECT 1 FROM pg_class cl JOIN pg_namespace n ON n.oid=cl.relnamespace WHERE n.nspname='public' AND cl.relname='{$t}'")->fetchColumn();
            $entry['tables'][$t] = $exists;
            if (!$exists) continue;
            $rows = $cpdo->query("SELECT * FROM public.{$t} ORDER BY level ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $backupPayload['customers'][$dbName][$t] = $rows;
            $byId = [];
            foreach ($rows as $r) $byId[(int)$r['id']] = $r;

            foreach ($rows as $r) {
                $uCode = strtoupper(trim((string)$r['code']));
                $parentCode = (!empty($r['parent_id']) && isset($byId[(int)$r['parent_id']]))
                    ? strtoupper(trim((string)$byId[(int)$r['parent_id']]['code']))
                    : null;

                $normCopy = $r;
                foreach ($meta['compare_ignore'] as $ig) unset($normCopy[$ig]);
                $normCopy['_parent_code'] = $parentCode;

                if (!isset($consolidated[$t][$uCode])) {
                    $consolidated[$t][$uCode] = [
                        'row' => $r,
                        'parent_code' => $parentCode,
                        'norm' => $normCopy,
                        'sources' => [$dbName . '#' . $r['id']],
                        'company_codes' => [$r['company_code']],
                    ];
                } else {
                    $consolidated[$t][$uCode]['sources'][] = $dbName . '#' . $r['id'];
                    $consolidated[$t][$uCode]['company_codes'][] = $r['company_code'];
                    if ($consolidated[$t][$uCode]['norm'] === $normCopy) {
                        $duplicatesSkipped[$t][] = "{$uCode} from {$dbName} (identical to {$consolidated[$t][$uCode]['sources'][0]})";
                    } else {
                        $conflicts[$t][] = "{$uCode} in {$dbName} differs from {$consolidated[$t][$uCode]['sources'][0]}";
                    }
                }
            }
        }
        $reachable[] = $entry;
    } catch (Throwable $e) {
        $unreachable[] = ['customer_id' => $cid, 'db' => $dbName, 'error' => $e->getMessage()];
    }
}

echo "Reachable Customer DBs: " . count($reachable) . ", Unreachable: " . count($unreachable) . "\n";
foreach ($unreachable as $u) {
    echo "  [UNREACHABLE] cust#{$u['customer_id']} ({$u['db']}): {$u['error']}\n";
}
foreach ($tables as $t => $_) {
    echo "Table {$t}: unique consolidated codes=" . count($consolidated[$t] ?? [])
        . ", duplicates_deduped=" . count($duplicatesSkipped[$t] ?? [])
        . ", conflicts=" . count($conflicts[$t] ?? []) . "\n";
    if (!empty($conflicts[$t])) {
        print_r($conflicts[$t]);
    }
}

if (!empty($conflicts)) {
    fwrite(STDERR, "ABORTED: Resolve conflicting duplicate records before migrating.\n");
    exit(2);
}

if (!$apply) {
    echo "\nDry-run complete. Re-run with --apply to backup, consolidate into Global DB, remap mappings, and drop customer copies.\n";
    exit(0);
}

// 3. Save JSON backup snapshot before modifying any database
$backupDir = sys_get_temp_dir();
foreach ($argv as $a) {
    if (str_starts_with($a, '--backup-dir=')) $backupDir = substr($a, 13);
}
if (!is_dir($backupDir)) @mkdir($backupDir, 0777, true);
$backupFile = rtrim($backupDir, '/\\') . '/backup_3masters_pre_global_' . date('Ymd_His') . '.json';
file_put_contents($backupFile, json_encode($backupPayload, JSON_PRETTY_PRINT));
echo "[OK] Backup written: {$backupFile}\n";

// 4. Consolidate records into Global DB in transactional parent-first pass (preserving hierarchy & IDs where clean)
$globalCodeToId = [];
$globalPdo->beginTransaction();
try {
    foreach ($tables as $t => $meta) {
        $globalCodeToId[$t] = [];
        // Load already existing global rows first
        foreach ($globalPdo->query("SELECT id, code FROM public.{$t} WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $gr) {
            $globalCodeToId[$t][strtoupper(trim($gr['code']))] = (int)$gr['id'];
        }

        // Sort items by level ASC, original id ASC so parents always insert before children
        $items = array_values($consolidated[$t] ?? []);
        usort($items, fn($a, $b) => ((int)$a['row']['level'] <=> (int)$b['row']['level']) ?: ((int)$a['row']['id'] <=> (int)$b['row']['id']));

        foreach ($items as $item) {
            $r = $item['row'];
            $uCode = strtoupper(trim((string)$r['code']));
            if (isset($globalCodeToId[$t][$uCode])) {
                continue;
            }
            $parentId = null;
            if ($item['parent_code'] !== null) {
                if (!isset($globalCodeToId[$t][$item['parent_code']])) {
                    throw new RuntimeException("Missing parent '{$item['parent_code']}' for {$t} '{$uCode}'.");
                }
                $parentId = $globalCodeToId[$t][$item['parent_code']];
            }

            // Use shared company_code='GLOBAL' when record comes identically from multiple tenants or seed
            $sharedComp = 'GLOBAL';
            $cols = $meta['cols'];
            // Preserve original ID if global table has no collision so existing numeric IDs stay 1:1 where empty
            $idCheck = $globalPdo->prepare("SELECT 1 FROM public.{$t} WHERE id = ?");
            $idCheck->execute([(int)$r['id']]);
            $canKeepId = !$idCheck->fetchColumn();

            $insertCols = $canKeepId ? array_merge(['id'], $cols) : $cols;
            $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
            $colSql = implode(', ', $insertCols);
            $ins = $globalPdo->prepare("INSERT INTO public.{$t} ({$colSql}) VALUES ({$placeholders}) RETURNING id");

            $vals = [];
            if ($canKeepId) $vals[] = (int)$r['id'];
            foreach ($cols as $c) {
                if ($c === 'company_code') $vals[] = $sharedComp;
                elseif ($c === 'parent_id') $vals[] = $parentId;
                elseif (is_bool($r[$c] ?? null)) $vals[] = $r[$c] ? 'true' : 'false';
                else $vals[] = $r[$c] ?? null;
            }
            $ins->execute($vals);
            $newId = (int)$ins->fetchColumn();
            $globalCodeToId[$t][$uCode] = $newId;
        }

        // Advance sequence safely past MAX(id)
        $maxId = (int)$globalPdo->query("SELECT COALESCE(MAX(id), 0) FROM public.{$t}")->fetchColumn();
        if ($maxId > 0) {
            $globalPdo->query("SELECT setval(pg_get_serial_sequence('public.{$t}', 'id'), {$maxId}, true)");
        }
        $gCnt = (int)$globalPdo->query("SELECT COUNT(*) FROM public.{$t}")->fetchColumn();
        echo "[OK] Global public.{$t} consolidated: {$gCnt} rows.\n";
    }
    $globalPdo->commit();
} catch (Throwable $e) {
    if ($globalPdo->inTransaction()) $globalPdo->rollBack();
    fwrite(STDERR, "Global consolidation failed: " . $e->getMessage() . "\n");
    exit(1);
}

// 5. Remap customer mappings (if any) & drop obsolete customer-DB FKs + 3 local master tables cleanly
$mig012Sql = file_get_contents(__DIR__ . '/012_trial_balance_six_masters.sql');
$droppedDbs = [];

foreach ($reachable as $entry) {
    $cid = $entry['customer_id'];
    $db = $entry['db'];
    /** @var PDO $cpdo */
    $cpdo = $entry['pdo'];

    $cpdo->beginTransaction();
    try {
        // Build old_id -> global_id maps per table for this customer DB before dropping
        $hasTbm = (bool)$cpdo->query("SELECT 1 FROM pg_class cl JOIN pg_namespace n ON n.oid=cl.relnamespace WHERE n.nspname='public' AND cl.relname='trial_balance_mappings'")->fetchColumn();

        if ($hasTbm) {
            foreach ($tables as $t => $meta) {
                if (!$entry['tables'][$t]) continue;
                $fkCol = $meta['fk_col'];
                $colExists = (bool)$cpdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='trial_balance_mappings' AND column_name='{$fkCol}'")->fetchColumn();
                if (!$colExists) continue;

                $oldRows = $cpdo->query("SELECT id, code FROM public.{$t}")->fetchAll(PDO::FETCH_ASSOC);
                $updStmt = $cpdo->prepare("UPDATE public.trial_balance_mappings SET {$fkCol} = ? WHERE {$fkCol} = ?");
                foreach ($oldRows as $or) {
                    $uCode = strtoupper(trim((string)$or['code']));
                    if (isset($globalCodeToId[$t][$uCode]) && (int)$or['id'] !== $globalCodeToId[$t][$uCode]) {
                        $updStmt->execute([$globalCodeToId[$t][$uCode], (int)$or['id']]);
                    }
                }
            }
            // Drop obsolete local FK constraints cleanly & keep indexes/columns
            $cpdo->exec($mig012Sql);
        }

        // Drop the 3 local tables in dependency order WITHOUT blind CASCADE
        $hadAny = false;
        foreach (['costing_basis_master', 'schedule_iii_group_master', 'mis_master'] as $dropT) {
            if ($entry['tables'][$dropT]) {
                $cpdo->exec("DROP TABLE IF EXISTS public.{$dropT}");
                $hadAny = true;
            }
        }
        $cpdo->commit();
        if ($hadAny) $droppedDbs[] = $db;
        echo "[OK] Customer DB {$db} (cust#{$cid}): " . ($hadAny ? "dropped 3 master tables & updated FKs" : "already clean") . "\n";
    } catch (Throwable $e) {
        if ($cpdo->inTransaction()) $cpdo->rollBack();
        fwrite(STDERR, "[FAIL] Customer DB {$db} (cust#{$cid}): " . $e->getMessage() . "\n");
        exit(1);
    }
}

echo "\nMigration Complete. Customer DBs cleaned: " . (empty($droppedDbs) ? 'None needed' : implode(', ', $droppedDbs)) . "\n";
