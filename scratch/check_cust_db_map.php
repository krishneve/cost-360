<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query("SELECT * FROM customer_databases");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

