<?php
/**
 * Executes Migration 008 across Global Database and all active Customer Databases.
 */

require_once __DIR__ . '/../config/database.php';

echo "=== EXECUTING MIGRATION 008: MASTER MANAGEMENT MODULE ===\n";

$globalPdo = getDbConnection();

// 1. Global DB migration
echo "1. Applying to Global Database (Menus & RBAC Permissions)...\n";
$globalSql = file_get_contents(__DIR__ . '/../database/migrations/008_master_management_module.sql');
$globalPdo->exec($globalSql);
echo "   -> Global Database migration completed successfully.\n\n";

// 2. Customer DB migration
echo "2. Applying to all active Customer Databases...\n";
$custSql = file_get_contents(__DIR__ . '/../database/migrations/008_customer_db_masters_schema.sql');

$stmt = $globalPdo->query("SELECT customer_id, database_name, status FROM public.customer_databases WHERE status = 'Active'");
$dbs = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($dbs as $db) {
    $cid = $db['customer_id'];
    $dbname = $db['database_name'];
    echo "   - Processing Customer ID {$cid} (DB: {$dbname})...\n";

    try {
        $custPdo = getCustomerDbConnection($dbname);
        $custPdo->exec($custSql);
        echo "     [SUCCESS] Applied tables: pl_group_master, cost_center_master, nature_of_expense_master, trial_balance_mappings\n";
    } catch (Throwable $e) {
        echo "     [ERROR] Failed for DB {$dbname}: " . $e->getMessage() . "\n";
    }
}

echo "\n=== MIGRATION 008 COMPLETED ===\n";

