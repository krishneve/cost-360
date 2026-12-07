<?php
require_once __DIR__ . '/../config/database.php';

$globalPdo = getDbConnection();
$stmt = $globalPdo->query("SELECT COUNT(*) FROM cost_center_master");
echo "Global DB cost_center_master count: " . $stmt->fetchColumn() . "\n";

try {
    $custPdo = getCustomerDbConnection('cost360_customer_cust001');
    $stmt2 = $custPdo->query("SELECT COUNT(*) FROM cost_center_master");
    echo "Cust001 DB cost_center_master count: " . $stmt2->fetchColumn() . "\n";
} catch (Exception $e) {
    echo "Cust001 error: " . $e->getMessage() . "\n";
}

