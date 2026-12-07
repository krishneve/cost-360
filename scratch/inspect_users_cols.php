<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

$stmt = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = 'users' ORDER BY ordinal_position");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

$stmt = $pdo->query("SELECT user_id, email, status FROM users LIMIT 10");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

