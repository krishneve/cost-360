<?php
/**
 * Cost360 - Customer Database `sales` Table Migration Runner
 * (database/apply_sales_table_migration.php)
 *
 * Applies `database/migrations/013_customer_sales_table.sql` idempotently to
 * customer-specific PostgreSQL databases using the existing connection routing
 * helpers in `config/database.php`.
 *
 * NEVER runs against the central platform database or PostgreSQL system DBs.
 *
 * Usage (CLI only):
 *   php database/apply_sales_table_migration.php --audit
 *   php database/apply_sales_table_migration.php --customer-id=1
 *   php database/apply_sales_table_migration.php --db=cost360_customer_cust001
 *   php database/apply_sales_table_migration.php --all
 *   php database/apply_sales_table_migration.php --all --include-unregistered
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
$includeUnregistered = in_array('--include-unregistered', $args, true);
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

$mode = 'audit';
if ($targetCustomerId !== null || $targetDbName !== null || $applyAll) {
    $mode = 'apply';
}

$cfg = resolveDbEnvConfig();
$centralDbName = strtolower(trim($cfg['dbname']));
$blockedDbs = array_unique([
    $centralDbName,
    'cost360-neon-local',
    'cost360-local',
    'postgres',
    'template0',
    'template1',
]);

$globalPdo = getDbConnection();
$pgDbs = $globalPdo->query("
    SELECT datname
    FROM pg_database
    WHERE NOT datistemplate
    ORDER BY datname ASC
")->fetchAll(PDO::FETCH_COLUMN);
$pgDbSet = array_flip($pgDbs);

// Resolve target databases dynamically without hardcoding customer DBs
$targets = [];

if ($targetCustomerId !== null) {
    $mapping = getCustomerDatabaseMapping($targetCustomerId);
    $dbName = $mapping['database_name'];
    if (in_array(strtolower($dbName), $blockedDbs, true)) {
        fwrite(STDERR, "BLOCKED: Customer {$targetCustomerId} resolves to disallowed database '{$dbName}'.\n");
        exit(1);
    }
    $custRow = $globalPdo->prepare("SELECT customer_name, status FROM public.customers WHERE customer_id = :cid LIMIT 1");
    $custRow->execute([':cid' => $targetCustomerId]);
    $c = $custRow->fetch(PDO::FETCH_ASSOC) ?: [];
    $targets[$dbName] = [
        'database' => $dbName,
        'customer_id' => $targetCustomerId,
        'customer_name' => $c['customer_name'] ?? '(Unknown)',
        'customer_status' => $c['status'] ?? 'Unknown',
    ];
} elseif ($targetDbName !== null) {
    if (in_array(strtolower($targetDbName), $blockedDbs, true)) {
        fwrite(STDERR, "BLOCKED: Refusing to target central/system database '{$targetDbName}'.\n");
        exit(1);
    }
    if (!isset($pgDbSet[$targetDbName])) {
        fwrite(STDERR, "Database '{$targetDbName}' does not exist in PostgreSQL.\n");
        exit(1);
    }
    $targets[$targetDbName] = [
        'database' => $targetDbName,
        'customer_id' => null,
        'customer_name' => '(Direct target)',
        'customer_status' => 'Unknown',
    ];
} else {
    // Registered customers from central DB
    $rows = $globalPdo->query("
        SELECT c.customer_id, c.customer_name, c.status AS customer_status, cd.database_name
        FROM public.customers c
        LEFT JOIN public.customer_databases cd ON cd.customer_id = c.customer_id
        ORDER BY c.customer_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $cid = (int)$row['customer_id'];
        $dbName = $row['database_name'] ?: null;
        if (!$dbName) {
            if (isset($pgDbSet["cust{$cid}"])) {
                $dbName = "cust{$cid}";
            } elseif (isset($pgDbSet["cust_{$cid}"])) {
                $dbName = "cust_{$cid}";
            }
        }
        if (!$dbName || !isset($pgDbSet[$dbName])) {
            continue;
        }
        if (in_array(strtolower($dbName), $blockedDbs, true)) {
            continue;
        }
        $targets[$dbName] = [
            'database' => $dbName,
            'customer_id' => $cid,
            'customer_name' => $row['customer_name'],
            'customer_status' => $row['customer_status'],
        ];
    }

    if ($includeUnregistered) {
        foreach ($pgDbs as $dbName) {
            if (isset($targets[$dbName]) || in_array(strtolower($dbName), $blockedDbs, true)) {
                continue;
            }
            if (preg_match('/^(cust_?\d+|cost360_customer_.+)$/', $dbName)) {
                $targets[$dbName] = [
                    'database' => $dbName,
                    'customer_id' => null,
                    'customer_name' => '(Unregistered / Legacy DB)',
                    'customer_status' => 'Unregistered',
                ];
            }
        }
    }
}

echo "Mode: {$mode}\n";
echo "Central DB (protected): {$cfg['dbname']}\n";
echo "Target customer databases: " . count($targets) . "\n\n";

$successCount = 0;
$failCount = 0;

foreach ($targets as $t) {
    $dbName = $t['database'];
    $cidLabel = $t['customer_id'] !== null ? "CID={$t['customer_id']}" : 'CID=-';
    try {
        // Reuse existing customer database connection helper
        $custPdo = ($t['customer_id'] !== null)
            ? getCustomerDbConnection((int)$t['customer_id'])
            : getCustomerDbConnection($dbName);

        $actualDb = (string)$custPdo->query("SELECT current_database()")->fetchColumn();
        if (in_array(strtolower($actualDb), $blockedDbs, true)) {
            throw new RuntimeException("Resolved connection points to protected DB '{$actualDb}'.");
        }

        if ($mode === 'apply') {
            ensureCustomerSalesTableExists($custPdo);
        }

        $tblExists = (bool)$custPdo->query("
            SELECT 1 FROM information_schema.tables
            WHERE table_schema = 'public' AND table_name = 'sales'
        ")->fetchColumn();

        $colCount = 0;
        $idxCount = 0;
        $rowCount = 0;
        if ($tblExists) {
            $colCount = (int)$custPdo->query("
                SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = 'public' AND table_name = 'sales'
            ")->fetchColumn();
            $idxCount = (int)$custPdo->query("
                SELECT COUNT(*) FROM pg_indexes
                WHERE schemaname = 'public' AND tablename = 'sales'
            ")->fetchColumn();
            $rowCount = (int)$custPdo->query("SELECT COUNT(*) FROM public.sales")->fetchColumn();
        }

        echo sprintf(
            "[OK] %-8s db=%-26s sales=%-3s cols=%-2d idx=%-2d rows=%d (%s - %s)\n",
            $cidLabel,
            $actualDb,
            $tblExists ? 'YES' : 'NO',
            $colCount,
            $idxCount,
            $rowCount,
            $t['customer_status'],
            $t['customer_name']
        );
        $successCount++;
    } catch (Throwable $e) {
        echo sprintf("[FAIL] %-8s db=%-26s ERROR: %s\n", $cidLabel, $dbName, $e->getMessage());
        $failCount++;
    }
}

echo "\nSummary: {$successCount} succeeded, {$failCount} failed.\n";
exit($failCount > 0 ? 1 : 0);
