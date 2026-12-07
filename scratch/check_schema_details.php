<?php
require_once __DIR__ . '/../config/database.php';

$pdo = getDbConnection();

echo "=== TABLES IN GLOBAL DB MATCHING '%cost%' OR '%pl%' OR '%expense%' OR '%master%' ===\n";
$stmt = $pdo->query("
    SELECT table_name 
    FROM information_schema.tables 
    WHERE table_schema = 'public' 
      AND (table_name LIKE '%cost%' OR table_name LIKE '%pl%' OR table_name LIKE '%expense%' OR table_name LIKE '%group%')
    ORDER BY table_name
");
print_r($stmt->fetchAll(PDO::FETCH_COLUMN));

echo "\n=== COLUMNS IN cost_center_master (Global DB) ===\n";
$stmt = $pdo->query("
    SELECT column_name, data_type, character_maximum_length, is_nullable, column_default
    FROM information_schema.columns 
    WHERE table_name = 'cost_center_master' 
    ORDER BY ordinal_position
");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

echo "\n=== SAMPLE DATA IN cost_center_master (Global DB) ===\n";
$stmt = $pdo->query("SELECT * FROM cost_center_master LIMIT 5");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

