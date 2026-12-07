import sys

with open('dashboard.php', 'rb') as f:
    content = f.read().decode('utf-8', errors='replace')

# 1. Patch activeMenuName
target1 = """} elseif ($currentPage === 'quantity-reco' || $currentPage === 'quantity_reco' || $currentPage === 'cost-reco' || $currentPage === 'cost_reco') {
    $activeMenuName = 'Cost Reco';
    if (!empty($authorizedMenus)) {
        foreach ($authorizedMenus as $m) {
            $mCode = strtoupper(trim($m['menu_code'] ?? ''));
            if ($mCode === 'QUANTITY_RECO' || $mCode === 'COST_RECO' || strpos(strtolower($m['route'] ?? ''), 'reco') !== false) {
                $activeMenuName = $m['menu_name'];
                break;
            }
        }
    }
}"""

replacement1 = """} elseif ($currentPage === 'quantity-reco' || $currentPage === 'quantity_reco' || $currentPage === 'cost-reco' || $currentPage === 'cost_reco') {
    $activeMenuName = 'Cost Reco';
    if (!empty($authorizedMenus)) {
        foreach ($authorizedMenus as $m) {
            $mCode = strtoupper(trim($m['menu_code'] ?? ''));
            if ($mCode === 'QUANTITY_RECO' || $mCode === 'COST_RECO' || strpos(strtolower($m['route'] ?? ''), 'reco') !== false) {
                $activeMenuName = $m['menu_name'];
                break;
            }
        }
    }
} elseif ($currentPage === 'pl-groups') {
    $activeMenuName = 'P&L Group Master';
} elseif ($currentPage === 'cost-centers') {
    $activeMenuName = 'Cost Center Master';
} elseif ($currentPage === 'nature-of-expenses') {
    $activeMenuName = 'Nature of Expense Master';
} elseif ($currentPage === 'tb-mapping') {
    $activeMenuName = 'Trial Balance Mapping';
}"""

# Normalize \r\n for matching
content_norm = content.replace('\r\n', '\n')
if target1 in content_norm:
    content_norm = content_norm.replace(target1, replacement1, 1)
    print("Patch 1 applied (activeMenuName)")
else:
    print("Patch 1 TARGET NOT FOUND")

# 2. Patch formatMenuRouteUrl $parentOnlyRoutes and $routeMap
target2 = """        $parentOnlyRoutes = [
            'administration', 'admin', 'data', 'costing', 'audit', 'settings',
            'organization', 'customers', 'customer_mgmt', 'administration/subscriptions',
            'subscriptions', 'administration/cma', 'cma', 'cma/user-management', 'cma_user_mgmt'
        ];"""

replacement2 = """        $parentOnlyRoutes = [
            'administration', 'admin', 'data', 'costing', 'audit', 'settings',
            'organization', 'customers', 'customer_mgmt', 'administration/subscriptions',
            'subscriptions', 'administration/cma', 'cma', 'cma/user-management', 'cma_user_mgmt',
            'master-management', 'masters'
        ];"""

if target2 in content_norm:
    content_norm = content_norm.replace(target2, replacement2, 1)
    print("Patch 2a applied (parentOnlyRoutes)")
else:
    print("Patch 2a TARGET NOT FOUND")

target2b = """            'cost-reconciliation'                    => 'quantity-reco.php',
        ];"""

replacement2b = """            'cost-reconciliation'                    => 'quantity-reco.php',
            'master-management/pl-groups'            => 'pl-groups.php',
            'master-management/cost-centers'         => 'cost-centers.php',
            'master-management/nature-of-expenses'   => 'nature-of-expenses.php',
            'master-management/tb-mapping'           => 'tb-mapping.php',
            'pl-groups'                              => 'pl-groups.php',
            'cost-centers'                           => 'cost-centers.php',
            'nature-of-expenses'                     => 'nature-of-expenses.php',
            'tb-mapping'                             => 'tb-mapping.php',
        ];"""

if target2b in content_norm:
    content_norm = content_norm.replace(target2b, replacement2b, 1)
    print("Patch 2b applied (routeMap)")
else:
    print("Patch 2b TARGET NOT FOUND")

# 3. Patch markActiveMenus
target3 = """                      } elseif ($currentPage === 'dashboard' && $menuCode === 'DASHBOARD') {
                          $isActive = true;
                      }"""

replacement3 = """                      } elseif ($currentPage === 'dashboard' && $menuCode === 'DASHBOARD') {
                          $isActive = true;
                      } elseif ($currentPage === 'pl-groups' && ($menuCode === 'PL_GROUP_MASTER' || strpos($nodeRoute, 'pl-groups') !== false)) {
                          $isActive = true;
                      } elseif ($currentPage === 'cost-centers' && ($menuCode === 'COST_CENTER_MASTER' || strpos($nodeRoute, 'cost-centers') !== false)) {
                          $isActive = true;
                      } elseif ($currentPage === 'nature-of-expenses' && ($menuCode === 'NATURE_OF_EXPENSE_MASTER' || strpos($nodeRoute, 'nature-of-expenses') !== false)) {
                          $isActive = true;
                      } elseif ($currentPage === 'tb-mapping' && ($menuCode === 'TB_MAPPING_MASTER' || strpos($nodeRoute, 'tb-mapping') !== false)) {
                          $isActive = true;
                      }"""

if target3 in content_norm:
    content_norm = content_norm.replace(target3, replacement3, 1)
    print("Patch 3 applied (markActiveMenus)")
else:
    print("Patch 3 TARGET NOT FOUND")

# 4. Patch main content rendering
target4 = """      <?php elseif ($currentPage === 'masters'): ?>
        <!-- ============================================================
             MASTER GROUPS PAGE MODULE (DYNAMIC FROM NEON DB)
             ============================================================ -->"""

replacement4 = """      <?php elseif ($currentPage === 'pl-groups' || $currentPage === 'cost-centers' || $currentPage === 'nature-of-expenses'): ?>
        <!-- ============================================================
             MASTER MANAGEMENT SPREADSHEET WORKSPACE (PHASE 2)
             ============================================================ -->
        <?php include __DIR__ . '/views/master_spreadsheet_view.php'; ?>

      <?php elseif ($currentPage === 'tb-mapping'): ?>
        <!-- ============================================================
             TRIAL BALANCE MAPPING INTEGRATION WORKSPACE (PHASE 2)
             ============================================================ -->
        <?php include __DIR__ . '/views/tb_mapping_view.php'; ?>

      <?php elseif ($currentPage === 'masters'): ?>
        <!-- ============================================================
             MASTER GROUPS PAGE MODULE (DYNAMIC FROM NEON DB)
             ============================================================ -->"""

if target4 in content_norm:
    content_norm = content_norm.replace(target4, replacement4, 1)
    print("Patch 4 applied (main view include)")
else:
    print("Patch 4 TARGET NOT FOUND")

# Revert to CRLF
final_content = content_norm.replace('\n', '\r\n')
with open('dashboard.php', 'wb') as f:
    f.write(final_content.encode('utf-8'))

print("dashboard.php successfully written and updated.")

