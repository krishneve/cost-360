<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query("SELECT pid, usename, client_addr, state, query, age(clock_timestamp(), query_start) as age FROM pg_stat_activity WHERE state != 'idle' AND pid != pg_backend_pid()");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Active queries in global DB: " . count($rows) . "\n";
foreach ($rows as $r) {
    echo json_encode($r) . "\n";
}

$custPdo = getCustomerDbConnection(1);
$stmt2 = $custPdo->query("SELECT pid, usename, client_addr, state, query, age(clock_timestamp(), query_start) as age FROM pg_stat_activity WHERE state != 'idle' AND pid != pg_backend_pid()");
$rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
echo "Active queries in cust DB: " . count($rows2) . "\n";
foreach ($rows2 as $r) {
    echo json_encode($r) . "\n";
}

