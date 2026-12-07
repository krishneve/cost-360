<?php
/**
 * Cost360 - HTTP REST API Endpoint Verification Suite
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/masters.php';

$GREEN = "\033[32m";
$RED   = "\033[31m";
$CYAN  = "\033[36m";
$RESET = "\033[0m";

echo "\n{$CYAN}========================================================================{$RESET}\n";
echo "{$CYAN}COST360 RESTFUL API VERIFICATION SUITE{$RESET}\n";
echo "{$CYAN}========================================================================{$RESET}\n\n";

function runApiRequest(string $scriptRelative, string $method, array $queryParams = [], array $body = [], ?array $session = null): array {
    $scriptAbs = str_replace('\\', '/', realpath(__DIR__ . '/' . $scriptRelative));
    $queryString = http_build_query($queryParams);
    $codeFile = str_replace('\\', '/', __DIR__ . '/scratch/last_code.txt');

    $sessionInitCode = "";
    if ($session !== null) {
        foreach ($session as $k => $v) {
            $sessionInitCode .= '$_SESSION[' . var_export($k, true) . '] = ' . var_export($v, true) . '; ';
        }
    }

    $code = '<?php
        chdir("' . str_replace('\\', '/', __DIR__) . '");
        $_SERVER["REQUEST_METHOD"] = "' . $method . '";
        $_GET = ' . var_export($queryParams, true) . ';
        $_POST = ' . var_export($body, true) . ';
        $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        $_SERVER["QUERY_STRING"] = "' . $queryString . '";
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        ' . $sessionInitCode . '

        register_shutdown_function(function() {
            $code = http_response_code();
            file_put_contents("' . $codeFile . '", (string)($code ?: 200));
        });

        require "' . $scriptAbs . '";
    ';

    $tmp = __DIR__ . '/scratch/api_runner.php';
    file_put_contents($tmp, $code);
    $phpExe = 'C:\\xampp\\php\\php.exe';
    $out = shell_exec("\"{$phpExe}\" -f \"{$tmp}\"");
    $httpCode = file_exists($codeFile) ? (int)file_get_contents($codeFile) : 200;
    @unlink($tmp);
    @unlink($codeFile);

    $bodyData = json_decode($out, true);
    return ['http_code' => $httpCode, 'body' => $bodyData, 'raw' => $out];
}

$apiTests = 0;
$apiPassed = 0;

// Cleanup any leftover API test records before running suite
$custPdo = getCustomerDbConnection(1, 1);
$custPdo->exec("DELETE FROM public.trial_balance_mappings WHERE company_code = 'COMP1' AND acc_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.pl_group_master WHERE pl_group_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.cost_center_master WHERE cc_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.nature_of_expense_master WHERE expense_code LIKE 'API_%'");

function assertApi(string $name, bool $condition, string $info = '') {
    global $apiTests, $apiPassed, $GREEN, $RED, $RESET;
    $apiTests++;
    if ($condition) {
        $apiPassed++;
        echo "  {$GREEN}[PASS]{$RESET} {$name}" . ($info ? " - {$info}" : "") . "\n";
    } else {
        echo "  {$RED}[FAIL]{$RESET} {$name}" . ($info ? " - {$info}" : "") . "\n";
    }
}

// 1. Unauthenticated request -> 401
$unauth = runApiRequest('api/masters_api.php', 'GET', ['module' => 'pl-groups', 'action' => 'list']);
assertApi('API-1: Reject Unauthenticated Request (401)', $unauth['http_code'] === 401 && ($unauth['body']['error_code'] ?? '') === 'UNAUTHENTICATED');

// Authenticated session context (Platform Admin)
$adminSession = [
    'user_id'            => 1,
    'username'           => 'admin@cost360.com',
    'active_customer_id' => 1,
    'active_company_id'  => 1
];

// 2. Invalid Module -> 400
$badMod = runApiRequest('api/masters_api.php', 'GET', ['module' => 'non-existent-module'], [], $adminSession);
assertApi('API-2: Reject Invalid Master Module (400)', $badMod['http_code'] === 400 && ($badMod['body']['error_code'] ?? '') === 'INVALID_MODULE');

// 3. P&L Groups: List API -> 200
$plList = runApiRequest('api/masters_api.php', 'GET', ['module' => 'pl-groups', 'action' => 'list', 'limit' => 5], [], $adminSession);
assertApi('API-3: P&L Groups List API (200)', $plList['http_code'] === 200 && isset($plList['body']['records']));

// 4. P&L Groups: Create API -> 201
$plCreate = runApiRequest('api/masters_api.php', 'POST', ['module' => 'pl-groups', 'action' => 'create'], [
    'pl_group_code' => 'API_PL_HTTP_02',
    'pl_group_name' => 'API Test P&L Group',
    'company_code'  => 'COMP1'
], $adminSession);
assertApi('API-4: P&L Groups Create API (201)', $plCreate['http_code'] === 201 && $plCreate['body']['success'] === true);
$newPlId = $plCreate['body']['id'] ?? 0;

// 5. P&L Groups: Get by ID -> 200
$plGet = runApiRequest('api/masters_api.php', 'GET', ['module' => 'pl-groups', 'action' => 'get', 'id' => $newPlId, 'company_code' => 'COMP1'], [], $adminSession);
assertApi('API-5: P&L Groups Get by ID API (200)', $plGet['http_code'] === 200 && ($plGet['body']['data']['pl_group_code'] ?? '') === 'API_PL_HTTP_02');

// 6. Cost Centers: Create & List API -> 201 & 200
$ccCreate = runApiRequest('api/masters_api.php', 'POST', ['module' => 'cost-centers', 'action' => 'create'], [
    'cc_code'      => 'API_CC_HTTP_02',
    'cc_name'      => 'API Test Cost Center',
    'department'   => 'Fabrication',
    'company_code' => 'COMP1'
], $adminSession);
assertApi('API-6: Cost Center Create API (201)', $ccCreate['http_code'] === 201 && $ccCreate['body']['success'] === true);
$newCcId = $ccCreate['body']['id'] ?? 0;

$ccList = runApiRequest('api/masters_api.php', 'GET', ['module' => 'cost-centers', 'action' => 'list'], [], $adminSession);
assertApi('API-7: Cost Center List API (200)', $ccList['http_code'] === 200 && isset($ccList['body']['records']));

// 7. Nature of Expenses: Create & List API -> 201 & 200
$noeCreate = runApiRequest('api/masters_api.php', 'POST', ['module' => 'nature-of-expenses', 'action' => 'create'], [
    'expense_code'      => 'API_EXP_HTTP_02',
    'nature_of_expense' => 'Variable',
    'expense_category'  => 'Direct Material',
    'company_code'      => 'COMP1'
], $adminSession);
assertApi('API-8: Nature of Expense Create API (201)', $noeCreate['http_code'] === 201 && $noeCreate['body']['success'] === true);
$newNoeId = $noeCreate['body']['id'] ?? 0;

// 8. Trial Balance Mapping: Master Options -> 200
$tbOptions = runApiRequest('api/tb_mapping_api.php', 'GET', ['action' => 'master_options', 'company_code' => 'COMP1'], [], $adminSession);
assertApi('API-9: TB Mapping Master Options API (200)', $tbOptions['http_code'] === 200 && isset($tbOptions['body']['pl_groups']));

// 9. Trial Balance Mapping: Map Account -> 200
$tbMap = runApiRequest('api/tb_mapping_api.php', 'POST', ['action' => 'map'], [
    'company_code'   => 'COMP1',
    'acc_code'       => 'API_TEST_ACC_HTTP_02',
    'pl_group_id'    => $newPlId,
    'cost_center_id' => $newCcId,
    'expense_id'     => $newNoeId,
    'notes'          => 'API mapping test'
], $adminSession);
assertApi('API-10: TB Map Account API (200)', $tbMap['http_code'] === 200 && $tbMap['body']['success'] === true);

// 10. Trial Balance Mapping: History -> 200
$tbHist = runApiRequest('api/tb_mapping_api.php', 'GET', ['action' => 'history', 'acc_code' => 'API_TEST_ACC_HTTP_02', 'company_code' => 'COMP1'], [], $adminSession);
assertApi('API-11: TB Mapping History API (200)', $tbHist['http_code'] === 200 && count($tbHist['body']['history'] ?? []) >= 1);

// 11. Trial Balance Mapping: Unmap Account -> 200
$tbUnmap = runApiRequest('api/tb_mapping_api.php', 'POST', ['action' => 'unmap'], [
    'company_code' => 'COMP1',
    'acc_code'     => 'API_TEST_ACC_HTTP_02'
], $adminSession);
assertApi('API-12: TB Unmap Account API (200)', $tbUnmap['http_code'] === 200 && $tbUnmap['body']['success'] === true);

// 12. Cleanup created API records
$custPdo = getCustomerDbConnection(1, 1);
$custPdo->exec("DELETE FROM public.trial_balance_mappings WHERE company_code = 'COMP1' AND acc_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.pl_group_master WHERE pl_group_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.cost_center_master WHERE cc_code LIKE 'API_%'");
$custPdo->exec("DELETE FROM public.nature_of_expense_master WHERE expense_code LIKE 'API_%'");

echo "\n{$CYAN}========================================================================{$RESET}\n";
echo "Total REST API Tests: {$apiTests} | Passed: {$GREEN}{$apiPassed}{$RESET}\n";
echo "{$CYAN}========================================================================{$RESET}\n\n";

if ($apiPassed !== $apiTests) {
    exit(1);
} else {
    exit(0);
}
