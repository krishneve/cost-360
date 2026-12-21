<?php
/**
 * Cost360 - Multi-Customer PostgreSQL Permission Audit & Remediation Tool
 * (database/audit_and_fix_customer_permissions.php)
 *
 * Dynamically discovers every customer database from Global DB tables
 * (`customers`, `customer_databases`) and PostgreSQL `pg_database` without
 * hardcoding any customer ID or database name.
 *
 * Usage:
 *   php database/audit_and_fix_customer_permissions.php --audit
 *   php database/audit_and_fix_customer_permissions.php --apply
 *   php database/audit_and_fix_customer_permissions.php --emit-sql
 *
 * Optional env overrides for DBA execution as postgres:
 *   DB_USER=postgres DB_PASSWORD=... php database/audit_and_fix_customer_permissions.php --apply
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This administrative tool must be executed via CLI.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/config/database.php';

$args = array_slice($argv, 1);
$mode = 'audit';
if (in_array('--apply', $args, true)) {
    $mode = 'apply';
} elseif (in_array('--emit-sql', $args, true)) {
    $mode = 'emit-sql';
}

$cfg = resolveDbEnvConfig();
$appRole = trim((string)resolveDbEnvValue(['APP_DB_ROLE', 'DB_USER'], 'cost360_dev'));
if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $appRole)) {
    fwrite(STDERR, "Invalid application role '{$appRole}'.\n");
    exit(1);
}

$globalPdo = getDbConnection();
$execUser = (string)$globalPdo->query("SELECT current_user")->fetchColumn();
$isSuper = (bool)$globalPdo->query("SELECT rolsuper FROM pg_roles WHERE rolname = current_user")->fetchColumn();

// Discover customer databases dynamically (customers + customer_databases + existing cust* DBs)
$targetDbs = [];
$pgDbRows = $globalPdo->query("
    SELECT d.datname, pg_get_userbyid(d.datdba) AS db_owner
    FROM pg_database d
    WHERE NOT d.datistemplate
      AND d.datname NOT IN ('postgres', 'template0', 'template1')
    ORDER BY d.datname ASC
")->fetchAll(PDO::FETCH_ASSOC);

$pgDbMap = [];
foreach ($pgDbRows as $row) {
    $pgDbMap[$row['datname']] = $row['db_owner'];
}

$custMapRows = $globalPdo->query("
    SELECT c.customer_id, c.customer_code, c.customer_name, c.status AS customer_status,
           cd.database_name, cd.db_user AS mapped_db_user
    FROM public.customers c
    LEFT JOIN public.customer_databases cd ON cd.customer_id = c.customer_id
    ORDER BY c.customer_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($custMapRows as $cm) {
    $cid = (int)$cm['customer_id'];
    $candidates = array_filter([
        $cm['database_name'] ?? null,
        "cust{$cid}",
        "cust_{$cid}"
    ]);
    foreach ($candidates as $dbName) {
        if (isset($pgDbMap[$dbName]) && !isset($targetDbs[$dbName])) {
            $targetDbs[$dbName] = [
                'database' => $dbName,
                'customer_id' => $cid,
                'customer_code' => $cm['customer_code'],
                'customer_name' => $cm['customer_name'],
                'db_owner' => $pgDbMap[$dbName]
            ];
        }
    }
}

// Include any additional cust* / cost360_customer_* databases present in PostgreSQL
foreach ($pgDbMap as $dbName => $owner) {
    if (!isset($targetDbs[$dbName]) && preg_match('/^(cust_?\d+|cost360_customer_.+)$/', $dbName)) {
        $targetDbs[$dbName] = [
            'database' => $dbName,
            'customer_id' => null,
            'customer_code' => null,
            'customer_name' => '(Unregistered / Legacy DB)',
            'db_owner' => $owner
        ];
    }
}

/**
 * Audits one customer database for least-privilege role compliance.
 */
function inspectCustomerDatabasePermissions(PDO $custPdo, string $dbName, string $appRole): array {
    $pub = $custPdo->prepare("
        SELECT pg_get_userbyid(n.nspowner) AS owner,
               has_schema_privilege(:r1, n.oid, 'USAGE') AS can_usage,
               has_schema_privilege(:r2, n.oid, 'CREATE') AS can_create
        FROM pg_namespace n WHERE n.nspname = 'public'
    ");
    $pub->execute([':r1' => $appRole, ':r2' => $appRole]);
    $schemaInfo = $pub->fetch(PDO::FETCH_ASSOC) ?: [];

    $defStmt = $custPdo->prepare("
        SELECT pg_get_userbyid(d.defaclrole) AS def_role, d.defaclobjtype AS obj_type, d.defaclacl::text AS acl
        FROM pg_default_acl d
        LEFT JOIN pg_namespace n ON n.oid = d.defaclnamespace
        WHERE (n.nspname IS NULL OR n.nspname = 'public')
    ");
    $defStmt->execute();
    $defAcls = $defStmt->fetchAll(PDO::FETCH_ASSOC);
    $hasPostgresDefaultTbl = false;
    $hasPostgresDefaultSeq = false;
    $hasAppDefaultTbl = false;
    $hasAppDefaultSeq = false;
    foreach ($defAcls as $da) {
        $acl = (string)$da['acl'];
        if (!str_contains($acl, $appRole . '=')) continue;
        if ($da['def_role'] === 'postgres' && $da['obj_type'] === 'r') $hasPostgresDefaultTbl = true;
        if ($da['def_role'] === 'postgres' && $da['obj_type'] === 'S') $hasPostgresDefaultSeq = true;
        if ($da['def_role'] === $appRole && $da['obj_type'] === 'r') $hasAppDefaultTbl = true;
        if ($da['def_role'] === $appRole && $da['obj_type'] === 'S') $hasAppDefaultSeq = true;
    }

    $tblStmt = $custPdo->prepare("
        SELECT c.relname AS name, pg_get_userbyid(c.relowner) AS owner,
               has_table_privilege(:r1, c.oid, 'SELECT') AS sel,
               has_table_privilege(:r2, c.oid, 'INSERT') AS ins,
               has_table_privilege(:r3, c.oid, 'UPDATE') AS upd,
               has_table_privilege(:r4, c.oid, 'DELETE') AS del
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relkind IN ('r','p')
        ORDER BY c.relname
    ");
    $tblStmt->execute([':r1' => $appRole, ':r2' => $appRole, ':r3' => $appRole, ':r4' => $appRole]);
    $tables = $tblStmt->fetchAll(PDO::FETCH_ASSOC);

    $seqStmt = $custPdo->prepare("
        SELECT c.relname AS name, pg_get_userbyid(c.relowner) AS owner,
               has_sequence_privilege(:r1, c.oid, 'USAGE') AS usg,
               has_sequence_privilege(:r2, c.oid, 'SELECT') AS sel,
               has_sequence_privilege(:r3, c.oid, 'UPDATE') AS upd
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relkind = 'S'
        ORDER BY c.relname
    ");
    $seqStmt->execute([':r1' => $appRole, ':r2' => $appRole, ':r3' => $appRole]);
    $seqs = $seqStmt->fetchAll(PDO::FETCH_ASSOC);

    $missingTables = array_values(array_filter($tables, fn($t) => !($t['sel'] && $t['ins'] && $t['upd'] && $t['del'])));
    $missingSeqs   = array_values(array_filter($seqs,   fn($s) => !($s['usg'] && $s['sel'] && $s['upd'])));

    return [
        'database' => $dbName,
        'schema_usage' => (bool)($schemaInfo['can_usage'] ?? false),
        'schema_create' => (bool)($schemaInfo['can_create'] ?? false),
        'has_postgres_default_tbl' => $hasPostgresDefaultTbl,
        'has_postgres_default_seq' => $hasPostgresDefaultSeq,
        'has_app_default_tbl' => $hasAppDefaultTbl,
        'has_app_default_seq' => $hasAppDefaultSeq,
        'table_count' => count($tables),
        'sequence_count' => count($seqs),
        'missing_tables' => $missingTables,
        'missing_sequences' => $missingSeqs,
        'app_ready' => !empty($schemaInfo['can_usage']) && !empty($schemaInfo['can_create'])
            && $hasAppDefaultTbl && $hasAppDefaultSeq
            && empty($missingTables) && empty($missingSeqs),
        'compliant' => !empty($schemaInfo['can_usage']) && !empty($schemaInfo['can_create'])
            && $hasPostgresDefaultTbl && $hasPostgresDefaultSeq
            && $hasAppDefaultTbl && $hasAppDefaultSeq
            && empty($missingTables) && empty($missingSeqs)
    ];
}

if ($mode === 'emit-sql') {
    echo "-- Cost360 Customer DB Least-Privilege Remediation Script (run in psql as postgres)\n";
    echo "-- Target application role: {$appRole}\n\n";
} else {
    echo "Cost360 PostgreSQL Customer Permission " . strtoupper($mode) . " (connected as: {$execUser}, target app role: {$appRole}, superuser: " . ($isSuper ? 'YES' : 'NO') . ")\n";
    echo "Discovered customer databases: " . count($targetDbs) . "\n\n";
}

$compliantCount = 0;
$needsDbaCount = 0;
$fixedCount = 0;

foreach ($targetDbs as $dbName => $meta) {
    try {
        $dsn = "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$dbName};sslmode=" . ($cfg['sslmode'] ?: 'prefer');
        $custPdo = new PDO($dsn, $cfg['user'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) {
        echo "[ERROR] {$dbName}: Could not connect — {$e->getMessage()}\n";
        continue;
    }

    if ($mode === 'apply') {
        $res = initializeCustomerDbPermissions($custPdo, $appRole, ['postgres']);
        $post = inspectCustomerDatabasePermissions($custPdo, $dbName, $appRole);
        if ($post['compliant']) {
            $compliantCount++;
            echo "[FULL COMPLIANT] {$dbName} (owner={$meta['db_owner']}) — applied={$res['applied_count']}\n";
        } elseif ($post['app_ready']) {
            $compliantCount++;
            if ($res['applied_count'] > 0) $fixedCount++;
            echo "[APP READY | PG_DEF_ACL PENDING DBA] {$dbName} (owner={$meta['db_owner']}) — applied={$res['applied_count']}, missing_tbl=0, missing_seq=0, pub_create=Y\n";
        } else {
            if ($res['applied_count'] > 0) $fixedCount++;
            $needsDbaCount++;
            echo "[NEEDS DBA GRANT] {$dbName} (owner={$meta['db_owner']}) — applied={$res['applied_count']}, missing_tbl=" . count($post['missing_tables']) . ", missing_seq=" . count($post['missing_sequences']) . ", pub_create=" . ($post['schema_create'] ? 'Y' : 'N') . ", pg_def_acl=" . ($post['has_postgres_default_tbl'] ? 'Y' : 'N') . "\n";
        }
        continue;
    }

    $post = inspectCustomerDatabasePermissions($custPdo, $dbName, $appRole);
    if ($mode === 'emit-sql') {
        if ($post['compliant']) continue;
        echo "\\connect \"{$dbName}\"\n";
        echo "GRANT CONNECT, TEMP ON DATABASE \"{$dbName}\" TO \"{$appRole}\";\n";
        echo "GRANT USAGE, CREATE ON SCHEMA public TO \"{$appRole}\";\n";
        echo "GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO \"{$appRole}\";\n";
        echo "GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO \"{$appRole}\";\n";
        echo "ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO \"{$appRole}\";\n";
        echo "ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO \"{$appRole}\";\n";
        echo "ALTER DEFAULT PRIVILEGES FOR ROLE \"{$appRole}\" IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO \"{$appRole}\";\n";
        echo "ALTER DEFAULT PRIVILEGES FOR ROLE \"{$appRole}\" IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO \"{$appRole}\";\n\n";
        $needsDbaCount++;
    } else {
        if ($post['compliant']) {
            $compliantCount++;
            echo "[OK] {$dbName} (cid=" . ($meta['customer_id'] ?? '-') . ", owner={$meta['db_owner']}) — full least-privilege compliance\n";
        } else {
            $needsDbaCount++;
            echo "[ACTION NEEDED] {$dbName} (cid=" . ($meta['customer_id'] ?? '-') . ", owner={$meta['db_owner']}): pub_create=" . ($post['schema_create'] ? 'Y' : 'N')
               . ", pg_def_acl=" . ($post['has_postgres_default_tbl'] ? 'Y' : 'N')
               . ", app_def_acl=" . ($post['has_app_default_tbl'] ? 'Y' : 'N')
               . ", missing_tables=" . count($post['missing_tables'])
               . ", missing_seqs=" . count($post['missing_sequences']) . "\n";
        }
    }
}

echo "\nSummary: compliant={$compliantCount}, partial_or_needs_dba={$needsDbaCount}" . ($mode === 'apply' ? ", partially_updated={$fixedCount}" : "") . "\n";
exit(0);
