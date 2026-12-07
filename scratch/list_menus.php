<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query('SELECT menu_id, menu_code, menu_name, parent_menu_id, route, sort_order, is_active FROM menus ORDER BY sort_order, menu_id');
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo sprintf('%-5d | %-25s | %-30s | %-5s | %s', $r['menu_id'], $r['menu_code'], $r['menu_name'], $r['parent_menu_id'] ?? 'NULL', $r['route'] ?? '') . PHP_EOL;
}


