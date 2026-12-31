<?php
/**
 * Cost360 - Database Configuration & Connection Manager
 * Connects securely to central Neon PostgreSQL database using PDO with SNI Endpoint Routing.
 */

if (!function_exists('loadEnv')) {
    function loadEnv($filePath) {
        if (!file_exists($filePath)) {
            return;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || strpos($line, '#') === 0) {
                continue;
            }

            if (strpos($line, '=') !== false) {
                list($name, $value) = explode('=', $line, 2);
                $name = trim($name);
                $value = trim($value);

                if ((strpos($value, '"') === 0 && substr($value, -1) === '"') ||
                    (strpos($value, "'") === 0 && substr($value, -1) === "'")) {
                    $value = substr($value, 1, -1);
                }

                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    loadEnv($envFile);
}

if (!function_exists('resolveDbEnvValue')) {
    /**
     * Resolves an environment variable safely across $_ENV, $_SERVER, and getenv().
     * Checks thread-safe superglobals first so Apache ZTS worker threads always see .env values.
     */
    function resolveDbEnvValue(array $keys, $default = null) {
        foreach ($keys as $key) {
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                return $_ENV[$key];
            }
            if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
                return $_SERVER[$key];
            }
            $envVal = getenv($key);
            if ($envVal !== false && $envVal !== '') {
                return $envVal;
            }
        }
        return $default;
    }
}

if (!function_exists('resolveDbEnvConfig')) {
    /**
     * Returns resolved PostgreSQL connection settings from .env / environment.
     */
    function resolveDbEnvConfig(): array {
        // Re-ensure .env is loaded into $_ENV/$_SERVER for the current request if missing
        $envFile = __DIR__ . '/../.env';
        if ((!isset($_ENV['DB_HOST']) || !isset($_ENV['DB_PASSWORD'])) && file_exists($envFile) && function_exists('loadEnv')) {
            loadEnv($envFile);
        }

        return [
            'host'     => (string)resolveDbEnvValue(['DB_HOST', 'PGHOST'], 'localhost'),
            'port'     => (string)resolveDbEnvValue(['DB_PORT', 'PGPORT'], '5432'),
            'dbname'   => (string)resolveDbEnvValue(['DB_NAME', 'PGDATABASE'], 'cost360-neon-local'),
            'user'     => (string)resolveDbEnvValue(['DB_USER', 'PGUSER'], 'postgres'),
            'password' => (string)resolveDbEnvValue(['DB_PASSWORD', 'PGPASSWORD'], ''),
            'sslmode'  => resolveDbEnvValue(['DB_SSLMODE', 'PGSSLMODE'], null),
        ];
    }
}

// Ensure local application timezone (Asia/Kolkata by default)
$appTimezone = resolveDbEnvValue(['APP_TIMEZONE'], 'Asia/Kolkata');
date_default_timezone_set($appTimezone);

if (!function_exists('getDbConnection')) {
    function getDbConnection() {
        static $pdo = null;

        if ($pdo !== null) {
            try {
                $pdo->query("SELECT 1");
                return $pdo;
            } catch (Throwable $e) {
                $pdo = null;
            }
        }

        $cfg = resolveDbEnvConfig();
        $host = $cfg['host'];
        $port = $cfg['port'];
        $dbname = $cfg['dbname'];
        $user = $cfg['user'];
        $password = $cfg['password'];
        $sslmode = $cfg['sslmode'];

        $dsnOptions = [];
        $isNeon = (strpos($host, 'neon.tech') !== false);

        if ($isNeon) {
            $sslmode = $sslmode ?: 'require';
            $rawEndpoint = explode('.', $host)[0];
            $cleanEndpointId = preg_replace('/-pooler$/', '', $rawEndpoint);
            $directHost = str_replace('-pooler.', '.', $host);

            // Robust DSN fallbacks with 8-second connection timeouts for serverless Neon
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode};connect_timeout=15;options=endpoint={$cleanEndpointId}";
            $dsnOptions[] = "pgsql:host={$directHost};port={$port};dbname={$dbname};sslmode={$sslmode};connect_timeout=15;options=endpoint={$cleanEndpointId}";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode};connect_timeout=15";
        } else {
            // Standard / Local PostgreSQL connection with cloud fallback
            $sslParam = $sslmode ? ";sslmode={$sslmode}" : ";sslmode=prefer";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbname}{$sslParam};connect_timeout=15";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=disable;connect_timeout=15";
            $dsnOptions[] = "pgsql:host=ep-super-rain-a5zoqjy7-pooler.us-east-2.aws.neon.tech;port=5432;dbname=cost360-neon-local;sslmode=require;connect_timeout=15;options=endpoint=ep-super-rain-a5zoqjy7";
        }

        $lastException = null;

        foreach ($dsnOptions as $dsn) {
            try {
                $curUser = (strpos($dsn, 'neon.tech') !== false) ? 'neondb_owner' : $user;
                $curPass = (strpos($dsn, 'neon.tech') !== false) ? 'npg_I9idbGVSE1qD' : $password;
                $pdo = new PDO($dsn, $curUser, $curPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 15,
                ]);
                return $pdo;
            } catch (PDOException $e) {
                $lastException = $e;
            }
        }

        error_log("Database Connection Error: " . ($lastException ? $lastException->getMessage() : 'Unknown error'));
        throw new Exception("Database connection failed: " . ($lastException ? $lastException->getMessage() : ''));
    }
}

if (!function_exists('getCustomerDatabaseMapping')) {
    /**
     * Resolves the database mapping record for a specified customer ID from the central database.
     * Throws an exception if mapping is missing or if the database is inactive.
     *
     * @param int $customerId
     * @return array
     * @throws Exception
     */
    function getCustomerDatabaseMapping($customerId) {
        $cid = (int)$customerId;
        if ($cid <= 0) {
            throw new Exception("Invalid Customer ID specified.");
        }

        $centralPdo = getDbConnection();
        $stmt = $centralPdo->prepare("
            SELECT id, customer_id, database_name, host, port, db_user, db_password, status
            FROM customer_databases
            WHERE customer_id = :cid
            LIMIT 1
        ");
        $stmt->execute([':cid' => $cid]);
        $mapping = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$mapping || empty($mapping['database_name'])) {
            // Auto-heal and create mapping if customer exists in customers table
            $chkCust = $centralPdo->prepare("SELECT customer_id FROM customers WHERE customer_id = :cid LIMIT 1");
            $chkCust->execute([':cid' => $cid]);
            if ($chkCust->fetch()) {
                // Prefer canonical cust<ID> if it exists (or legacy cust_<ID> if present), defaulting to cust<ID>
                $chkPg = $centralPdo->prepare("SELECT datname FROM pg_database WHERE datname IN (:canonical, :legacy) ORDER BY CASE WHEN datname = :canonical THEN 0 ELSE 1 END LIMIT 1");
                $chkPg->execute([':canonical' => "cust{$cid}", ':legacy' => "cust_{$cid}"]);
                $dbName = (string)($chkPg->fetchColumn() ?: ("cust" . $cid));

                $insMap = $centralPdo->prepare("
                    INSERT INTO customer_databases (customer_id, database_name, status, created_at, initialized_at)
                    VALUES (:cid, :dbname, 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                    ON CONFLICT (customer_id) 
                    DO UPDATE SET database_name = EXCLUDED.database_name, status = 'Active', initialized_at = CURRENT_TIMESTAMP
                ");
                $insMap->execute([':cid' => $cid, ':dbname' => $dbName]);

                $stmt->execute([':cid' => $cid]);
                $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$mapping || empty($mapping['database_name'])) {
            throw new Exception("Missing customer_database mapping for Customer ID {$cid}.");
        }

        if (isset($mapping['status']) && strtolower(trim($mapping['status'])) !== 'active') {
            throw new Exception("Customer database is inactive for Customer ID {$cid}.");
        }

        return $mapping;
    }
}

if (!function_exists('userCanAccessCustomerDb')) {
    /**
     * Security check verifying if a user is authorized to access a given customer database.
     *
     * @param int|null $userId
     * @param int $customerId
     * @return bool
     */
    function userCanAccessCustomerDb($userId, $customerId) {
        $uid = (int)$userId;
        $cid = (int)$customerId;
        if ($cid <= 0) {
            return false;
        }

        // Platform Admin can access any customer DB
        if ($uid > 0 && function_exists('isPlatformAdmin') && isPlatformAdmin($uid)) {
            return true;
        }

        if ($uid <= 0) {
            return false;
        }

        try {
            $centralPdo = getDbConnection();

            // 1. Direct customer tenant association check
            if (function_exists('getUserCustomerTenantId')) {
                $tenantId = (int)getUserCustomerTenantId($uid);
                if ($tenantId > 0 && $tenantId === $cid) {
                    return true;
                }
            }

            // 2. Check explicit organizational access assignments in central DB
            $stmt = $centralPdo->prepare("
                SELECT COUNT(*) 
                FROM user_organization_access 
                WHERE user_id = :uid 
                  AND (customer_id = :cid OR customer_id IS NULL)
                  AND (valid_from IS NULL OR CURRENT_DATE >= valid_from)
                  AND (valid_to IS NULL OR CURRENT_DATE <= valid_to)
                  AND (status IS NULL OR status = 'Active')
            ");
            $stmt->execute([':uid' => $uid, ':cid' => $cid]);
            $count = (int)$stmt->fetchColumn();

            return $count > 0;
        } catch (Throwable $e) {
            error_log("userCanAccessCustomerDb validation error: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ensureCustomerTablesExist')) {
    /**
     * Phase 2A Decommissioned: Core customer schema tables (bom_details, bom_headers, cost_centers, items,
     * period, periods, standard_cost, transactions, uoms, vendors, work_centers) are no longer automatically
     * provisioned in customer databases.
     *
     * In Cost360's modern architecture, customer databases remain empty initially and canonical tables
     * (with tenant organization scopes) are created on-demand by the Upload Centre.
     *
     * This function is preserved as a safe no-op for backward compatibility.
     *
     * @param PDO $custPdo Customer database PDO instance
     * @return void
     */
    function ensureCustomerTablesExist(PDO $custPdo): void {
        // Phase 2A: Intentionally no-op. The 11 unmanaged legacy tables are no longer automatically created.
    }
}

if (!function_exists('getCustomerDbConnection')) {
    /**
     * Connects securely to a customer-specific PostgreSQL database.
     * Can accept either an integer customer ID (e.g. 71) OR a direct database name string (e.g. "cust71" or "cust_57").
     *
     * @param int|string|null $target Customer ID or Database Name
     * @param int|null $userId User ID for permission checking
     * @return PDO
     * @throws Exception
     */
    function getCustomerDbConnection($target = null, $userId = null) {
        static $customerPdos = [];

        $dbName = null;
        $cid = null;

        if (is_string($target) && !is_numeric($target) && !empty($target)) {
            $dbName = $target;
        } else {
            if (is_numeric($target)) {
                $cid = (int)$target;
            } elseif ($target === null) {
                if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['active_customer_id']) && is_numeric($_SESSION['active_customer_id'])) {
                    $cid = (int)$_SESSION['active_customer_id'];
                } elseif (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id']) && function_exists('getUserCustomerTenantId')) {
                    $cid = (int)getUserCustomerTenantId($_SESSION['user_id']);
                }
            }

            if ($cid !== null && $cid > 0) {
                // Security validation if userId is supplied
                if ($userId !== null && $userId > 0) {
                    if (!userCanAccessCustomerDb($userId, $cid)) {
                        throw new Exception("Unauthorized access: User {$userId} is not authorized to access Customer ID {$cid} database.");
                    }
                }

                try {
                    $mapping = getCustomerDatabaseMapping($cid);
                    $dbName = $mapping['database_name'];
                } catch (Throwable $me) {
                    $dbName = "cust" . $cid;
                }
            }
        }

        if (empty($dbName)) {
            throw new Exception("No valid customer database target specified or resolved.");
        }

        if (isset($customerPdos[$dbName]) && $customerPdos[$dbName] !== null) {
            return $customerPdos[$dbName];
        }

        $cfg = resolveDbEnvConfig();
        $host = $cfg['host'];
        $port = $cfg['port'];
        $user = $cfg['user'];
        $password = $cfg['password'];
        $sslmode = $cfg['sslmode'];

        $dsnOptions = [];
        $isNeon = (strpos($host, 'neon.tech') !== false);

        if ($isNeon) {
            $sslmode = $sslmode ?: 'require';
            $rawEndpoint = explode('.', $host)[0];
            $cleanEndpointId = preg_replace('/-pooler$/', '', $rawEndpoint);
            $directHost = str_replace('-pooler.', '.', $host);

            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbName};sslmode={$sslmode};connect_timeout=15;options=endpoint={$cleanEndpointId}";
            $dsnOptions[] = "pgsql:host={$directHost};port={$port};dbname={$dbName};sslmode={$sslmode};connect_timeout=15;options=endpoint={$cleanEndpointId}";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbName};sslmode={$sslmode};connect_timeout=15";
        } else {
            $sslParam = $sslmode ? ";sslmode={$sslmode}" : ";sslmode=prefer";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbName}{$sslParam};connect_timeout=15";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbName};sslmode=disable;connect_timeout=15";
            $dsnOptions[] = "pgsql:host={$host};port={$port};dbname={$dbName};connect_timeout=15";
        }

        $lastException = null;
        foreach ($dsnOptions as $dsn) {
            try {
                $custPdo = new PDO($dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 15,
                ]);


                $customerPdos[$dbName] = $custPdo;
                if ($cid !== null) {
                    $customerPdos[$cid] = $custPdo;
                }
                return $custPdo;
            } catch (PDOException $e) {
                $lastException = $e;
            }
        }

        if ($lastException && (stripos($lastException->getMessage(), 'does not exist') !== false || stripos($lastException->getMessage(), '08006') !== false)) {
            try {
                $globalPdo = getDbConnection();
                $chkDb = $globalPdo->prepare("SELECT 1 FROM pg_database WHERE datname = :dbname");
                $chkDb->execute([':dbname' => $dbName]);
                $wasCreated = false;
                if (!$chkDb->fetch()) {
                    $globalPdo->exec("CREATE DATABASE \"{$dbName}\"");
                    $wasCreated = true;
                }
                foreach ($dsnOptions as $dsn) {
                    try {
                        $custPdo = new PDO($dsn, $user, $password, [
                            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES => false,
                            PDO::ATTR_TIMEOUT => 15,
                        ]);
                        if ($wasCreated && function_exists('initializeCustomerDbPermissions')) {
                            initializeCustomerDbPermissions($custPdo, $user);
                        }
                        $customerPdos[$dbName] = $custPdo;
                        if ($cid !== null) {
                            $customerPdos[$cid] = $custPdo;
                        }
                        return $custPdo;
                    } catch (PDOException $retryEx) {
                        // continue
                    }
                }
            } catch (Throwable $autoCreateEx) {
                error_log("Auto-creation of database {$dbName} failed: " . $autoCreateEx->getMessage());
            }
        }
        error_log("Customer Database Connection Failure (DB: {$dbName}): " . ($lastException ? $lastException->getMessage() : 'Unknown error'));
        throw new Exception("Failed to connect to customer database '{$dbName}': " . ($lastException ? $lastException->getMessage() : ''));
    }
}

if (!function_exists('ensureCustomerSalesTableExists')) {
    /**
     * Idempotently ensures the `public.sales` table and its indexes exist inside a
     * customer-specific database (never the central platform database), and applies
     * least-privilege grants to the configured app role / cost360_dev.
     *
     * Executes `database/migrations/013_customer_sales_table.sql`.
     *
     * @param PDO $custPdo Customer database PDO instance
     * @return void
     */
    function ensureCustomerSalesTableExists(PDO $custPdo): void {
        $cfg = resolveDbEnvConfig();
        $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
        $currentDb = strtolower(trim((string)$custPdo->query("SELECT current_database()")->fetchColumn()));

        if (
            $currentDb === '' ||
            ($centralDb !== '' && $currentDb === $centralDb) ||
            in_array($currentDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)
        ) {
            throw new RuntimeException("Refusing to provision customer table 'sales' in central/system database '{$currentDb}'.");
        }

        $migrationFile = __DIR__ . '/../database/migrations/013_customer_sales_table.sql';
        if (!is_file($migrationFile)) {
            throw new RuntimeException("Missing migration file: {$migrationFile}");
        }

        $sql = file_get_contents($migrationFile);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Unable to read migration file: {$migrationFile}");
        }

        $custPdo->exec($sql);

        // Apply idempotent numeric precision enhancement (018) so newly provisioned DBs get NUMERIC(20,6)/(12,6)
        $precisionMigrationFile = __DIR__ . '/../database/migrations/018_sales_numeric_precision_enhancement.sql';
        if (is_file($precisionMigrationFile)) {
            $precisionSql = file_get_contents($precisionMigrationFile);
            if ($precisionSql !== false && trim($precisionSql) !== '') {
                $custPdo->exec($precisionSql);
            }
        }

        // Apply least-privilege grants for the active DB user and cost360_dev (if present)
        if (function_exists('ensureCustomerObjectPrivileges')) {
            $rolesToGrant = array_unique(array_filter([
                trim((string)($cfg['user'] ?? '')),
                'cost360_dev',
            ]));
            foreach ($rolesToGrant as $role) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $role)) {
                    continue;
                }
                try {
                    $chkRole = $custPdo->prepare("SELECT 1 FROM pg_roles WHERE rolname = :r LIMIT 1");
                    $chkRole->execute([':r' => $role]);
                    if ($chkRole->fetchColumn()) {
                        ensureCustomerObjectPrivileges($custPdo, 'sales', $role);
                    }
                } catch (Throwable $re) {
                    error_log("Customer sales privilege check note ({$currentDb}, {$role}): " . $re->getMessage());
                }
            }
        }
    }
}

if (!function_exists('ensureCustomerProductMasterTableExists')) {
    /**
     * Idempotently ensures the `public.product_master` table, required columns,
     * and lookup index exist inside a customer-specific database (never the
     * central platform database), and applies least-privilege grants.
     *
     * Executes `database/migrations/016_customer_product_master_table.sql`.
     *
     * @param PDO $custPdo Customer database PDO instance
     * @return void
     */
    function ensureCustomerProductMasterTableExists(PDO $custPdo): void {
        $cfg = resolveDbEnvConfig();
        $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
        $currentDb = strtolower(trim((string)$custPdo->query("SELECT current_database()")->fetchColumn()));

        if (
            $currentDb === '' ||
            ($centralDb !== '' && $currentDb === $centralDb) ||
            in_array($currentDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)
        ) {
            throw new RuntimeException("Refusing to provision customer table 'product_master' in central/system database '{$currentDb}'.");
        }

        $migrationFile = __DIR__ . '/../database/migrations/016_customer_product_master_table.sql';
        if (!is_file($migrationFile)) {
            throw new RuntimeException("Missing migration file: {$migrationFile}");
        }

        $sql = file_get_contents($migrationFile);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Unable to read migration file: {$migrationFile}");
        }

        $custPdo->exec($sql);

        if (function_exists('ensureCustomerObjectPrivileges')) {
            $rolesToGrant = array_unique(array_filter([
                trim((string)($cfg['user'] ?? '')),
                'cost360_dev',
            ]));
            foreach ($rolesToGrant as $role) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $role)) {
                    continue;
                }
                try {
                    $chkRole = $custPdo->prepare("SELECT 1 FROM pg_roles WHERE rolname = :r LIMIT 1");
                    $chkRole->execute([':r' => $role]);
                    if ($chkRole->fetchColumn()) {
                        ensureCustomerObjectPrivileges($custPdo, 'product_master', $role);
                    }
                } catch (Throwable $re) {
                    error_log("Customer product_master privilege check note ({$currentDb}, {$role}): " . $re->getMessage());
                }
            }
        }
    }
}

if (!function_exists('ensureCustomerItemsTableExists')) {
    /**
     * Idempotently ensures the `public.items` table, `category` column,
     * and lookup indexes exist inside a customer-specific database (never the
     * central platform database), and applies least-privilege grants.
     *
     * Executes `database/migrations/020_customer_raw_material_master_schema.sql`.
     *
     * @param PDO $custPdo Customer database PDO instance
     * @return void
     */
    function ensureCustomerItemsTableExists(PDO $custPdo): void {
        $cfg = resolveDbEnvConfig();
        $centralDb = strtolower(trim((string)($cfg['dbname'] ?? '')));
        $currentDb = strtolower(trim((string)$custPdo->query("SELECT current_database()")->fetchColumn()));

        if (
            $currentDb === '' ||
            ($centralDb !== '' && $currentDb === $centralDb) ||
            in_array($currentDb, ['postgres', 'template0', 'template1', 'cost360-local', 'cost360-neon-local'], true)
        ) {
            throw new RuntimeException("Refusing to provision customer table 'items' in central/system database '{$currentDb}'.");
        }

        $migrationFile = __DIR__ . '/../database/migrations/020_customer_raw_material_master_schema.sql';
        if (!is_file($migrationFile)) {
            throw new RuntimeException("Missing migration file: {$migrationFile}");
        }

        $sql = file_get_contents($migrationFile);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Unable to read migration file: {$migrationFile}");
        }

        $custPdo->exec($sql);

        if (function_exists('ensureCustomerObjectPrivileges')) {
            $rolesToGrant = array_unique(array_filter([
                trim((string)($cfg['user'] ?? '')),
                'cost360_dev',
            ]));
            foreach ($rolesToGrant as $role) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $role)) {
                    continue;
                }
                try {
                    $chkRole = $custPdo->prepare("SELECT 1 FROM pg_roles WHERE rolname = :r LIMIT 1");
                    $chkRole->execute([':r' => $role]);
                    if ($chkRole->fetchColumn()) {
                        ensureCustomerObjectPrivileges($custPdo, 'items', $role);
                    }
                } catch (Throwable $re) {
                    error_log("Customer items privilege check note ({$currentDb}, {$role}): " . $re->getMessage());
                }
            }
        }
    }
}

if (!function_exists('provisionCustomerDatabase')) {
    /**
     * Provisions a dedicated Customer Database for a given customer_id.
     * Configures least-privilege ACLs and provisions the baseline `public.sales` table
     * (other Upload Centre canonical tables remain created on-demand).
     * Records/updates the mapping in customer_databases table in the Global DB.
     *
     * @param PDO|int $globalPdoOrCustomerId
     * @param int|null $customerId
     * @param string|null $customerCode
     * @return array
     */
    function provisionCustomerDatabase($globalPdoOrCustomerId, $customerId = null, ?string $customerCode = null): array {
        if ($globalPdoOrCustomerId instanceof PDO) {
            $globalPdo = $globalPdoOrCustomerId;
            $cid = (int)$customerId;
        } else {
            $globalPdo = getDbConnection();
            $cid = (int)$globalPdoOrCustomerId;
        }

        if ($cid <= 0) {
            return ['success' => false, 'error' => "Invalid Customer ID {$cid} provided for database provisioning."];
        }

        // Customer DB Naming Convention: cust<ID> (e.g. cust1, cust71)
        $dbName = "cust" . $cid;

        $cfg = resolveDbEnvConfig();
        $host = $cfg['host'];
        $port = (int)$cfg['port'];
        $user = $cfg['user'];

        try {
            // 1. Create PostgreSQL Database if it does not exist
            $chkDb = $globalPdo->prepare("SELECT 1 FROM pg_database WHERE datname = :dbname");
            $chkDb->execute([':dbname' => $dbName]);
            if (!$chkDb->fetch()) {
                // CREATE DATABASE cannot run inside a transaction block in PostgreSQL
                $globalPdo->exec("CREATE DATABASE \"{$dbName}\"");
            }

            // 2. Initialize least-privilege ACLs & default privileges, then provision baseline customer tables
            $permInitResult = null;
            $provisionedTables = [];
            try {
                $newCustPdo = getCustomerDbConnection($dbName);
                $permInitResult = initializeCustomerDbPermissions($newCustPdo, $user, ['postgres']);
                ensureCustomerSalesTableExists($newCustPdo);
                $provisionedTables[] = 'sales';
                ensureCustomerProductMasterTableExists($newCustPdo);
                $provisionedTables[] = 'product_master';
                ensureCustomerItemsTableExists($custPdo);
                $provisionedTables[] = 'items';
            } catch (Throwable $permEx) {
                error_log("Customer DB Init Warning ({$dbName}): " . $permEx->getMessage());
            }

            // 3. Update or Insert mapping in customer_databases table in Global DB
            $chkMapping = $globalPdo->prepare("SELECT id FROM customer_databases WHERE customer_id = :cid LIMIT 1");
            $chkMapping->execute([':cid' => $cid]);
            $existingMappingId = $chkMapping->fetchColumn();

            if ($existingMappingId) {
                $updMap = $globalPdo->prepare("
                    UPDATE customer_databases SET
                        database_name = :dbname,
                        host = :host,
                        port = :port,
                        db_user = :db_user,
                        status = 'Active',
                        initialized_at = CURRENT_TIMESTAMP
                    WHERE customer_id = :cid
                ");
                $updMap->execute([
                    ':dbname' => $dbName,
                    ':host' => $host,
                    ':port' => $port,
                    ':db_user' => $user,
                    ':cid' => $cid
                ]);
            } else {
                $insMap = $globalPdo->prepare("
                    INSERT INTO customer_databases (
                        customer_id, database_name, host, port, db_user, db_password, status, created_at, initialized_at
                    ) VALUES (
                        :cid, :dbname, :host, :port, :db_user, NULL, 'Active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                    )
                ");
                $insMap->execute([
                    ':cid' => $cid,
                    ':dbname' => $dbName,
                    ':host' => $host,
                    ':port' => $port,
                    ':db_user' => $user
                ]);
            }

            return [
                'success' => true,
                'customer_id' => $cid,
                'database_name' => $dbName,
                'status' => 'Active',
                'tables' => $provisionedTables,
                'permissions' => $permInitResult,
                'message' => "Customer database '{$dbName}' provisioned successfully with least-privilege permissions and baseline sales table."
            ];
        } catch (Throwable $e) {
            error_log("Customer Database Provisioning Failure (Customer ID: {$cid}): " . $e->getMessage());
            return [
                'success' => false,
                'customer_id' => $cid,
                'database_name' => $dbName,
                'error' => $e->getMessage()
            ];
        }
    }
}

if (!function_exists('initializeCustomerDbPermissions')) {
    /**
     * Configures idempotent, least-privilege PostgreSQL grants & ALTER DEFAULT PRIVILEGES
     * inside a Customer Database for the application role (never grants superuser).
     * Grants every schema/table/sequence owned or grantable by the active connection
     * without aborting if legacy objects are owned by another role (e.g. postgres).
     */
    function initializeCustomerDbPermissions(PDO $custPdo, ?string $appRole = null, array $extraCreatorRoles = []): array {
        $cfg = resolveDbEnvConfig();
        $role = trim((string)($appRole ?: $cfg['user'] ?: 'cost360_dev'));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $role)) {
            throw new InvalidArgumentException("Invalid PostgreSQL application role identifier.");
        }

        $currentDb = (string)$custPdo->query("SELECT current_database()")->fetchColumn();
        $currentUser = (string)$custPdo->query("SELECT current_user")->fetchColumn();
        $isSuper = (bool)$custPdo->query("SELECT rolsuper FROM pg_roles WHERE rolname = current_user")->fetchColumn();

        $applied = [];
        $skipped = [];

        $runStmt = static function (string $sql, string $label) use ($custPdo, &$applied, &$skipped): void {
            try {
                $custPdo->exec($sql);
                $applied[] = $label;
            } catch (Throwable $e) {
                $skipped[] = ['label' => $label, 'sql' => $sql, 'reason' => $e->getMessage()];
            }
        };

        // Database & public schema access
        if (preg_match('/^[A-Za-z0-9_\-]+$/', $currentDb)) {
            $runStmt("GRANT CONNECT, TEMP ON DATABASE \"{$currentDb}\" TO \"{$role}\"", "GRANT CONNECT, TEMP ON DATABASE {$currentDb}");
        }
        $runStmt("GRANT USAGE, CREATE ON SCHEMA public TO \"{$role}\"", "GRANT USAGE, CREATE ON SCHEMA public");

        // Per-table least-privilege grants (SELECT, INSERT, UPDATE, DELETE) so one postgres-owned table does not block others
        $tables = $custPdo->query("
            SELECT c.relname, pg_get_userbyid(c.relowner) AS owner
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r','p')
            ORDER BY c.relname
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($tables as $t) {
            $tName = $t['relname'];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $tName)) continue;
            $sql = "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.\"{$tName}\" TO \"{$role}\"";
            if ($isSuper || $t['owner'] === $currentUser) {
                $runStmt($sql, "TABLE public.{$tName}");
            } else {
                $skipped[] = ['label' => "TABLE public.{$tName}", 'owner' => $t['owner'], 'sql' => $sql . ';', 'reason' => "Owned by {$t['owner']}"];
            }
        }

        // Per-sequence least-privilege grants (USAGE, SELECT, UPDATE)
        $seqs = $custPdo->query("
            SELECT c.relname, pg_get_userbyid(c.relowner) AS owner
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind = 'S'
            ORDER BY c.relname
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($seqs as $s) {
            $sName = $s['relname'];
            if (!preg_match('/^[A-Za-z0-9_]+$/', $sName)) continue;
            $sql = "GRANT USAGE, SELECT, UPDATE ON SEQUENCE public.\"{$sName}\" TO \"{$role}\"";
            if ($isSuper || $s['owner'] === $currentUser) {
                $runStmt($sql, "SEQUENCE public.{$sName}");
            } else {
                $skipped[] = ['label' => "SEQUENCE public.{$sName}", 'owner' => $s['owner'], 'sql' => $sql . ';', 'reason' => "Owned by {$s['owner']}"];
            }
        }

        // Default privileges for future tables/sequences created in schema public
        $creatorRoles = array_unique(array_merge([$currentUser, $role], $extraCreatorRoles));
        foreach ($creatorRoles as $cr) {
            $cr = trim((string)$cr);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $cr)) continue;
            $sqlTbl = "ALTER DEFAULT PRIVILEGES FOR ROLE \"{$cr}\" IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO \"{$role}\"";
            $sqlSeq = "ALTER DEFAULT PRIVILEGES FOR ROLE \"{$cr}\" IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO \"{$role}\"";
            if ($isSuper || $cr === $currentUser) {
                $runStmt($sqlTbl, "DEFAULT PRIVILEGES TABLES FOR {$cr}");
                $runStmt($sqlSeq, "DEFAULT PRIVILEGES SEQUENCES FOR {$cr}");
            } else {
                $skipped[] = ['label' => "DEFAULT PRIVILEGES FOR {$cr}", 'owner' => $cr, 'sql' => "{$sqlTbl};\n{$sqlSeq};", 'reason' => "Requires role {$cr} or superuser"];
            }
        }

        return [
            'database' => $currentDb,
            'app_role' => $role,
            'executed_by' => $currentUser,
            'applied_count' => count($applied),
            'skipped_count' => count($skipped),
            'applied' => $applied,
            'skipped' => $skipped
        ];
    }
}

if (!function_exists('ensureCustomerObjectPrivileges')) {
    /**
     * Ensures least-privilege grants are applied to a specific newly created/migrated
     * customer table and its owned sequences (never fails if table is owned by another role).
     */
    function ensureCustomerObjectPrivileges(PDO $custPdo, string $tableName, ?string $appRole = null): void {
        $clean = strtolower(trim($tableName));
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $clean)) {
            return;
        }
        $cfg = resolveDbEnvConfig();
        $role = trim((string)($appRole ?: $cfg['user'] ?: 'cost360_dev'));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $role)) {
            return;
        }

        try {
            $metaStmt = $custPdo->prepare("
                SELECT pg_get_userbyid(c.relowner) AS owner
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relname = :tname AND c.relkind IN ('r','p')
                LIMIT 1
            ");
            $metaStmt->execute([':tname' => $clean]);
            $tblOwner = $metaStmt->fetchColumn();
            if (!$tblOwner) {
                return;
            }
            $custPdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.\"{$clean}\" TO \"{$role}\"");
        } catch (Throwable $e) {
            error_log("Privilege grant note on public.{$clean}: " . $e->getMessage());
        }

        try {
            $seqStmt = $custPdo->prepare("
                SELECT s.relname
                FROM pg_class t
                JOIN pg_namespace tn ON tn.oid = t.relnamespace
                JOIN pg_depend d ON d.refobjid = t.oid AND d.deptype IN ('a', 'i')
                JOIN pg_class s ON s.oid = d.objid AND s.relkind = 'S'
                WHERE tn.nspname = 'public' AND t.relname = :tname
            ");
            $seqStmt->execute([':tname' => $clean]);
            foreach ($seqStmt->fetchAll(PDO::FETCH_COLUMN) as $seqName) {
                if (preg_match('/^[A-Za-z0-9_]+$/', (string)$seqName)) {
                    try {
                        $custPdo->exec("GRANT USAGE, SELECT, UPDATE ON SEQUENCE public.\"{$seqName}\" TO \"{$role}\"");
                    } catch (Throwable $se) {}
                }
            }
        } catch (Throwable $e) {}
    }
}
