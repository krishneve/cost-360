<?php
require_once __DIR__ . '/../config/database.php';

$custDb = 'cost360_customer_cust001';
try {
    $pdo = getCustomerDbConnection($custDb);
    echo "Connected to customer DB: $custDb\n";
    $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema='public' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    echo "=== TABLES IN $custDb ===\n";
    print_r($tables);

    foreach ($tables as $t) {
        $cols = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='$t' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
        echo "\nTable: $t (" . count($cols) . " columns)\n";
        foreach ($cols as $c) {
            echo "  " . $c['column_name'] . " (" . $c['data_type'] . ")\n";
        }
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

