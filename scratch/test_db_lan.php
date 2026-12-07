<?php
require_once 'config/database.php';
try {
    $pdo = getDbConnection();
    echo "Global DB connected! Host: " . getenv('DB_HOST') . "\n";
    $custPdo = getCustomerDbConnection(1);
    echo "Customer 1 DB connected! Tables: " . $custPdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")->fetchColumn() . "\n";
} catch (Exception $e) {
    echo "Connection error: " . $e->getMessage() . "\n";
}
