<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$s = $pdo->query("SELECT rm.*, r.role_name, m.menu_code FROM role_menu rm JOIN roles r ON rm.role_id = r.role_id JOIN menus m ON rm.menu_id = m.menu_id WHERE rm.menu_id IN (48, 49, 50, 51) ORDER BY rm.menu_id, rm.role_id");
foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo sprintf("[%d] Role: %-20s | Menu: %-25s | View: %d | Create: %d | Edit: %d | Del: %d\n",
        $r['role_menu_id'] ?? 0,
        $r['role_name'],
        $r['menu_code'],
        $r['can_view'],
        $r['can_create'],
        $r['can_edit'],
        $r['can_delete']
    );
}
