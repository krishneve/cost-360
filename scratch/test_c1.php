<?php
require_once 'config/database.php';
require_once 'config/masters.php';

$pdo = getCustomerDbConnection(1);
$userContext = ['user_id' => 1, 'company_code' => 'COMP01', 'customer_id' => 1];

$start = microtime(true);
$res = bulkSaveCostCenters($pdo, [
    ['cost_center_code' => 'CC_PASTE_01', 'cost_center_name' => 'CNC Precision Turning Shop', 'department' => 'Machining', 'status' => 'Active']
], $userContext);
$elapsed = microtime(true) - $start;

echo "Elapsed: " . round($elapsed, 3) . "s\n";
echo json_encode($res, JSON_PRETTY_PRINT) . "\n";

