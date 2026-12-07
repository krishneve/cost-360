<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

$sql = file_get_contents(__DIR__ . '/../database/migrations/009_master_management_frontend_navigation.sql');
try {
    $pdo->exec($sql);
    echo "[SUCCESS] Migration 009 applied successfully to Global Database!\n";
} catch (Exception $e) {
    echo "[ERROR] Migration 009 failed: " . $e->getMessage() . "\n";
    exit(1);
}

