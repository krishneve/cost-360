<?php
require_once __DIR__ . '/../config/database.php';

$globalPdo = getDbConnection();
$custPdo = getCustomerDbConnection('cost360_customer_cust001');

echo "=== GLOBAL DB TABLES & COLUMNS SEARCH ===\n";
$stmt = $globalPdo->query("
    SELECT table_name, column_name 
    FROM information_schema.columns 
    WHERE table_schema = 'public' 
      AND (table_name ~* 'pl|pnl|expense|nature' OR column_name ~* 'pl|pnl|expense|nature')
    ORDER BY table_name, column_name
");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

echo "\n=== CUSTOMER DB TABLES & COLUMNS SEARCH ===\n";
$stmt2 = $custPdo->query("
    SELECT table_name, column_name 
    FROM information_schema.columns 
    WHERE table_schema = 'public' 
      AND (table_name ~* 'pl|pnl|expense|nature' OR column_name ~* 'pl|pnl|expense|nature')
    ORDER BY table_name, column_name
");
print_r($stmt2->fetchAll(PDO::FETCH_ASSOC));

