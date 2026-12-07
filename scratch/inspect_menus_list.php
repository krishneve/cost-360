<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

$stmt = $pdo->query("SELECT menu_id, parent_menu_id, menu_code, menu_name, route, icon, display_order, menu_type, status FROM menus ORDER BY display_order, menu_id");
$menus = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "=== MENUS TABLE (" . count($menus) . " entries) ===\n";
foreach ($menus as $m) {
    echo sprintf("[%2d] Parent: %4s | Code: %-25s | Name: %-25s | Route: %-25s | Status: %s\n",
        $m['menu_id'],
        $m['parent_menu_id'] ?? 'NULL',
        $m['menu_code'],
        $m['menu_name'],
        $m['route'] ?? '',
        $m['status']
    );
}

