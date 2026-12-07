<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

$perms = getUserAuthorizedPermissions(5);
echo "=== PERMISSIONS FOR USER 5 (Auditor) ===\n";
foreach ($perms as $p) {
    if (strpos($p['menu_code'] ?? '', 'PL_') !== false || strpos($p['menu_code'] ?? '', 'MASTER') !== false) {
        echo "Menu: {$p['menu_code']} | Perm: {$p['permission_code']}\n";
    }
}
$canView = userHasPermission('can_view', 'PL_GROUP_MASTER', 5);
$canCreate = userHasPermission('can_create', 'PL_GROUP_MASTER', 5);
echo "userHasPermission('can_view'): " . var_export($canView, true) . "\n";
echo "userHasPermission('can_create'): " . var_export($canCreate, true) . "\n";
