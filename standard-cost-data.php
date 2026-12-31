<?php
/**
 * Cost360 - Standard Cost Data Route Handler
 * Endpoint: /standard-cost-data.php or /costing/standard-cost-data/
 */

require_once __DIR__ . '/config/auth.php';
requireAuth();

$userId = (int)($_SESSION['user_id'] ?? 0);
$role = getCurrentUserRole($userId);
$roleCode = strtoupper(trim((string)($role['role_code'] ?? '')));
$canView = isCmaAdmin($userId) || in_array($roleCode, ['CUSTOMER_ADMIN', 'AUDITOR'], true);
if (!$canView && $role && !empty($role['role_id'])) {
    try {
        $gp = getDbConnection();
        $stmt = $gp->prepare("
            SELECT 1 FROM public.role_menu rm
            JOIN public.menus m ON m.menu_id = rm.menu_id
            WHERE rm.role_id = :rid
              AND UPPER(TRIM(m.menu_code)) = 'STANDARD_COST_DATA'
              AND rm.is_active = TRUE
              AND rm.can_view = TRUE
            LIMIT 1
        ");
        $stmt->execute([':rid' => (int)$role['role_id']]);
        $canView = (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $canView = false;
    }
}

if (!$canView) {
    header('HTTP/1.1 403 Forbidden');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Denied - Cost360</title><style>body{font-family:\'Inter\',sans-serif;background:#033665;color:#fff;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;}.card{background:#063D70;padding:2rem;border-radius:12px;text-align:center;max-width:420px;box-shadow:0 10px 30px rgba(0,0,0,0.3);}h1{color:#F87171;font-size:1.5rem;margin-bottom:0.75rem;}p{font-size:0.9rem;color:rgba(255,255,255,0.85);margin-bottom:1.5rem;}a{color:#00CFEF;text-decoration:none;font-weight:700;padding:0.5rem 1rem;background:rgba(0,207,239,0.15);border-radius:6px;}</style></head><body><div class="card"><h1>Access Denied</h1><p>Your role is not authorized to access Standard Cost Data.</p><p><a href="dashboard.php">Return to Dashboard</a></p></div></body></html>';
    exit;
}

$_GET['page'] = 'standard-cost-data';
require_once __DIR__ . '/dashboard.php';
