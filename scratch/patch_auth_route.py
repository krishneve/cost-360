with open('config/auth.php', 'r', encoding='utf-8') as f:
    text = f.read()

func_code = """
if (!function_exists('formatMenuRouteUrl')) {
    function formatMenuRouteUrl($route, $prefix = '') {
        if (empty($route) || $route === '#') {
            return '#';
        }
        $r = ltrim(trim($route), '/');
        $lower = strtolower($r);

        if ($lower === 'dashboard' || $lower === 'dashboard.php') {
            return $prefix . 'dashboard.php';
        }

        $parentOnlyRoutes = [
            'administration', 'admin', 'data', 'costing', 'audit', 'settings',
            'organization', 'customers', 'customer_mgmt', 'administration/subscriptions',
            'subscriptions', 'administration/cma', 'cma', 'cma/user-management', 'cma_user_mgmt',
            'master-management', 'masters'
        ];
        if (in_array(rtrim($lower, '/'), $parentOnlyRoutes)) {
            return 'javascript:void(0);';
        }

        $routeMap = [
            'customers'                              => 'customers.php',
            'customers/master'                       => 'customers.php',
            'organization/overview'                  => 'organization/overview/',
            'organization/companies'                 => 'organization/companies/',
            'organization/divisions'                 => 'organization/divisions/',
            'organization/plants'                    => 'organization/plants/',
            'organization/warehouses'                => 'organization/warehouses/',
            'organization/periods'                   => 'organization/periods/',
            'administration/users'                   => 'admin/users/',
            'admin/users'                            => 'admin/users/',
            'administration/roles'                   => 'admin/roles/',
            'admin/roles'                            => 'admin/roles/',
            'administration/menus'                   => 'admin/menus/',
            'admin/menus'                            => 'admin/menus/',
            'cma/users'                              => 'cma/users/',
            'cma/users/'                             => 'cma/users/',
            'cma-users'                              => 'cma/users/',
            'cma/access'                             => 'cma/access/',
            'cma/access/'                            => 'cma/access/',
            'user-access'                            => 'cma/access/',
            'administration/subscriptions/plans'     => 'administration/subscriptions/plans/',
            'admin/subscription-plans'               => 'admin/subscription-plans/',
            'subscription-plans'                     => 'subscription-plans.php',
            'administration/subscriptions/customers' => 'administration/subscriptions/customers/',
            'admin/customer-subscriptions'           => 'admin/customer-subscriptions/',
            'customer-subscriptions'                 => 'customer-subscriptions.php',
            'data/upload'                            => 'upload-centre.php',
            'data/mapping'                           => 'mapping-centre.php',
            'data/history'                           => 'import-history.php',
            'data/audit'                             => 'audit-logs.php',
            'data/masters'                           => 'master-groups.php',
            'reports'                                => 'uploaded-reports.php',
            'reports/'                               => 'uploaded-reports.php',
            'reports/uploaded'                       => 'uploaded-reports.php',
            'reports/uploaded-data'                  => 'uploaded-reports.php',
            'data/reports'                           => 'uploaded-reports.php',
            'uploaded-reports'                       => 'uploaded-reports.php',
            'uploaded-reports.php'                   => 'uploaded-reports.php',
            'quantity-reco'                          => 'quantity-reco.php',
            'quantity-reco.php'                      => 'quantity-reco.php',
            'quantity_reco'                          => 'quantity-reco.php',
            'cost-reco'                              => 'quantity-reco.php',
            'cost-reco.php'                          => 'quantity-reco.php',
            'cost_reco'                              => 'quantity-reco.php',
            'cost-reconciliation'                    => 'quantity-reco.php',
            'master-management/pl-groups'            => 'pl-groups.php',
            'master-management/cost-centers'         => 'cost-centers.php',
            'master-management/nature-of-expenses'   => 'nature-of-expenses.php',
            'master-management/tb-mapping'           => 'tb-mapping.php',
            'pl-groups'                              => 'pl-groups.php',
            'cost-centers'                           => 'cost-centers.php',
            'nature-of-expenses'                     => 'nature-of-expenses.php',
            'tb-mapping'                             => 'tb-mapping.php',
        ];

        if (isset($routeMap[$lower])) {
            return $prefix . $routeMap[$lower];
        }

        return $prefix . $r;
    }
}
"""

if 'formatMenuRouteUrl' not in text:
    text = text.rstrip() + '\n' + func_code + '\n'
    with open('config/auth.php', 'w', encoding='utf-8', newline='\r\n') as f:
        f.write(text)
    print("Added formatMenuRouteUrl to config/auth.php")
else:
    print("formatMenuRouteUrl already in config/auth.php")

