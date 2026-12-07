<?php
require_once dirname(__DIR__) . '/test_master_apis_http.php';
$adminSession = [
    'user_id'            => 1,
    'username'           => 'admin@cost360.com',
    'active_customer_id' => 1,
    'active_company_id'  => 1
];
$plCreate = runApiRequest('api/masters_api.php', 'POST', ['module' => 'pl-groups', 'action' => 'create'], [
    'pl_group_code' => 'API_PL_HTTP_02',
    'pl_group_name' => 'API Test P&L Group',
    'company_code'  => 'COMP01'
], $adminSession);
print_r($plCreate);
