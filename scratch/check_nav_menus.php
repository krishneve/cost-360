<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query("SELECT menu_id, menu_code, menu_name, parent_menu_id, route, icon, display_order FROM menus WHERE menu_code IN ('MASTER_MANAGEMENT', 'PL_GROUP_MASTER', 'COST_CENTER_MASTER', 'NATURE_OF_EXPENSE_MASTER', 'TB_MAPPING_MASTER', 'DATA_MANAGEMENT')");
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_PRETTY_PRINT) . PHP_EOL;

