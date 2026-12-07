<?php
require_once __DIR__ . '/../test_master_apis_http.php';
$adminSession = [
    'user_id'            => 1,
    'username'           => 'admin@cost360.com',
    'active_customer_id' => 1,
    'active_company_id'  => 1
];
$res = runApiRequest('api/masters_api.php', 'GET', ['module' => 'non-existent-module'], [], $adminSession);
echo "CODE: " . $res['http_code'] . "\n";
echo "RAW: " . $res['raw'] . "\n";
print_r($res['body']);
