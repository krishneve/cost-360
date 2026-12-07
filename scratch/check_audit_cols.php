<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

echo "=== audit_logs ===\n";
$stmt = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'audit_logs' ORDER BY ordinal_position");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

echo "=== audit_log ===\n";
$stmt2 = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'audit_log' ORDER BY ordinal_position");
print_r($stmt2->fetchAll(PDO::FETCH_ASSOC));

