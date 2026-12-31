<?php
/**
 * Cost360 - Enter Consolidated Working Context & Open Main Dashboard
 * Endpoint: /consolidated-reports.php
 *
 * Strictly restricted to CMA Admin (CMA_ADMIN) and Customer Admin (CUSTOMER_ADMIN)
 * users, or users explicitly granted CONSOLIDATED_REPORTS VIEW permission in RBAC.
 *
 * Establishes `context_type = CONSOLIDATED` covering all authorized companies,
 * divisions, plants, financial years, and periods for the currently selected customer
 * WITHOUT requiring individual plant or period selection, then opens the main
 * Cost360 dashboard with all existing sidebar menus loaded.
 */

require_once __DIR__ . '/config/auth.php';
requireAuth();

$userId = (int)($_SESSION['user_id'] ?? 0);
if (!canAccessConsolidatedReports($userId)) {
    header('HTTP/1.1 403 Forbidden');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Denied - Cost360</title><style>body{font-family:\'Inter\',sans-serif;background:#033665;color:#fff;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;}.card{background:#063D70;padding:2rem;border-radius:12px;text-align:center;max-width:440px;box-shadow:0 10px 30px rgba(0,0,0,0.3);}h1{color:#F87171;font-size:1.5rem;margin-bottom:0.75rem;}p{font-size:0.9rem;color:rgba(255,255,255,0.85);margin-bottom:1.5rem;line-height:1.5;}a{color:#00CFEF;text-decoration:none;font-weight:700;padding:0.55rem 1.1rem;background:rgba(0,207,239,0.15);border-radius:6px;}</style></head><body><div class="card"><h1>Access Denied</h1><p>Consolidated Reports is restricted to CMA Admin and Customer Admin users, or roles explicitly authorized for Consolidated Reports.</p><p><a href="organization-selection.php">Back to Available Locations</a></p></div></body></html>';
    exit;
}

if (!setConsolidatedContext()) {
    header('Location: customer-selection.php');
    exit;
}

$_GET['page'] = 'consolidated-reports';
require_once __DIR__ . '/dashboard.php';
