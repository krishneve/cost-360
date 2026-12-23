<?php
/**
 * Cost360 - Customer Database `sales` Numeric Precision Migration Runner
 * (database/apply_sales_precision_migration.php)
 *
 * Applies `database/migrations/018_sales_numeric_precision_enhancement.sql`
 * idempotently to all registered customer-specific databases containing
 * `public.sales`.
 *
 * NEVER runs against the central platform database or PostgreSQL system DBs.
 *
 * Usage (CLI only):
 *   php database/apply_sales_precision_migration.php --audit
 *   php database/apply_sales_precision_migration.php --customer-id=1
 *   php database/apply_sales_precision_migration.php --db=cost360_customer_cust001
 *   php database/apply_sales_precision_migration.php --all
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This migration script must be executed via CLI.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/config/database.php';

$args = array_slice($argv, 1);
$applyAll = in_array('--all', $args, true);
$targetCustomerId = null;
$targetDbName = null;

foreach ($args as $arg) {
    if (strpos($arg, '--customer-id=') === 0) {
        $val = substr($arg, strlen('--customer-id='));
        if (!ctype_digit($val) || (int)$val <= 0) {
            fwrite(STDERR, "Invalid --customer-id value: {$val}\n");
            exit(1);
        }
        $targetCustomerId = (int)$val;
    } elseif (strpos($arg, '--db=') === 0) {
        $val = trim(substr($arg, strlen('--db=')));
        if ($val === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $val)) {
            fwrite(STDERR, "Invalid --db value: {$val}\n");
            exit(1);
        }
        $targetDbName = $val;
    }
}

$mode = ($targetCustomerId !== null || $targetDbName !== null || $applyAll) ? 'apply' : 'audit';
$cfg = resolveDbEnvConfig();
$centralDb = strtolower(trim((string)$cfg['dbname']));
$blockedDbs = array_unique([$centralDb, 'cost360-neon-local', 'cost360-local', 'postgres', 'template0', 'template1']);

$migrationFile = $root . '/database/migrations/018_sales_numeric_precision_enhancement.sql';
if (!is_file($migrationFile)) {
    fwrite(STDERR, "Missing migration file: {$migrationFile}\n");
    exit(1);
}
$migrationSql = file_get_contents($migrationFile);
if ($migrationSql === false || trim($migrationSql) === '') {
    fwrite(STDERR, "Unable to read migration file: {$migrationFile}\n");
    exit(1);
}

$globalPdo = getDbConnection();
$pgDbs = $globalPdo->query("SELECT datname FROM pg_database WHERE NOT datistemplate ORDER BY datname ASC")->fetchAll(PDO::FETCH_COLUMN);
$pgDbSet = array_flip($pgDbs);

$targets = [];
if ($targetCustomerId !== null) {
    $mapping = getCustomerDatabaseMapping($targetCustomerId);
    $dbName = $mapping['database_name'];
    if (in_array(strtolower($dbName), $blockedDbs, true)) {
        fwrite(STDERR, "BLOCKED: Customer {$targetCustomerId} resolves to disallowed database '{$dbName}'.\n");
        exit(1);
    }
    $targets[$dbName] = ['customer_id' => $targetCustomerId, 'customer_name' => "(CID={$targetCustomerId})"];
} elseif ($targetDbName !== null) {
    if (in_array(strtolower($targetDbName), $blockedDbs, true)) {
        fwrite(STDERR, "BLOCKED: Refusing to target central/system database '{$targetDbName}'.\n");
        exit(1);
    }
    if (!isset($pgDbSet[$targetDbName])) {
        fwrite(STDERR, "Database '{$targetDbName}' does not exist in PostgreSQL.\n");
        exit(1);
    }
    $targets[$targetDbName] = ['customer_id' => null, 'customer_name' => '(Direct target)'];
} else {
    $rows = $globalPdo->query("
        SELECT c.customer_id, c.customer_name, cd.database_name
        FROM public.customers c
        LEFT JOIN public.customer_databases cd ON cd.customer_id = c.customer_id
        ORDER BY c.customer_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $cid = (int)$row['customer_id'];
        $dbName = $row['database_name'] ?: (isset($pgDbSet["cust{$cid}"]) ? "cust{$cid}" : (isset($pgDbSet["cust_{$cid}"]) ? "cust_{$cid}" : null));
        if (!$dbName || in_array(strtolower($dbName), $blockedDbs, true)) {
            continue;
        }
        $targets[$dbName] = ['customer_id' => $cid, 'customer_name' => $row['customer_name']];
    }
}

$expectedTypes = [
    'iqtyout'        => [20, 6],
    'irate'          => [20, 6],
    'disc'           => [20, 6],
    'invoice_amt'    => [20, 6],
    'iamount'        => [20, 6],
    'tool_cost'      => [20, 6],
    'cgst_rt'        => [12, 6],
    'cgst_amt'       => [20, 6],
    'sgst_rate'      => [12, 6],
    'sgst_amt'       => [20, 6],
    'igst_rt'        => [12, 6],
    'igst_amt'       => [20, 6],
    'transport_cost' => [20, 6],
];

echo "=== Cost360 `sales` Numeric Precision Migration Runner ===\n";
echo "Mode: {$mode}\nCentral DB (excluded): {$cfg['dbname']}\nTarget DBs: " . count($targets) . "\n\n";

$okCount = 0; $skipCount = 0; $failCount = 0;
foreach ($targets as $dbName => $info) {
    $cidLabel = $info['customer_id'] !== null ? "CID={$info['customer_id']}" : 'CID=N/A';
    if (!isset($pgDbSet[$dbName])) {
        echo sprintf("[FAIL] %-26s | %-8s | Database does not exist on server\n", $dbName, $cidLabel);
        $failCount++;
        continue;
    }
    try {
        $custPdo = getCustomerDbConnection($dbName);
        if (!$custPdo->query("SELECT to_regclass('public.sales')")->fetchColumn()) {
            echo sprintf("[SKIP] %-26s | %-8s | public.sales absent\n", $dbName, $cidLabel);
            $skipCount++;
            continue;
        }
        $rowsBefore = (int)$custPdo->query("SELECT COUNT(*) FROM public.sales")->fetchColumn();
        if ($mode === 'apply') {
            $custPdo->beginTransaction();
            $custPdo->exec($migrationSql);
            $custPdo->commit();
        }
        $rowsAfter = (int)$custPdo->query("SELECT COUNT(*) FROM public.sales")->fetchColumn();
        $cols = $custPdo->query("
            SELECT column_name, numeric_precision, numeric_scale
            FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = 'sales' AND data_type = 'numeric'
        ")->fetchAll(PDO::FETCH_ASSOC);
        $actual = [];
        foreach ($cols as $c) {
            $actual[$c['column_name']] = [(int)$c['numeric_precision'], (int)$c['numeric_scale']];
        }
        $mismatches = [];
        foreach ($expectedTypes as $col => $exp) {
            if (($actual[$col] ?? null) !== $exp) {
                $cur = isset($actual[$col]) ? "{$actual[$col][0]},{$actual[$col][1]}" : 'MISSING';
                $mismatches[] = "{$col}=({$cur})";
            }
        }
        $statusStr = empty($mismatches) ? 'MATCH_TARGET' : ('DIFF:' . implode(',', $mismatches));
        echo sprintf("[OK]   %-26s | %-8s | rows=%d->%d | %s\n", $dbName, $cidLabel, $rowsBefore, $rowsAfter, $statusStr);
        $okCount++;
    } catch (Throwable $e) {
        if (isset($custPdo) && $custPdo->inTransaction()) {
            $custPdo->rollBack();
        }
        echo sprintf("[FAIL] %-26s | %-8s | %s\n", $dbName, $cidLabel, $e->getMessage());
        $failCount++;
    }
}

echo "\nSummary: {$okCount} ok, {$skipCount} skipped, {$failCount} failed.\n";
exit($failCount > 0 ? 1 : 0);
