<?php
function runApiRequest(string $scriptRelative, string $method, array $queryParams = [], array $body = [], ?array $session = null): array {
    $scriptAbs = str_replace('\\', '/', realpath(__DIR__ . '/../' . $scriptRelative));
    $queryString = http_build_query($queryParams);
    $codeFile = str_replace('\\', '/', __DIR__ . '/last_code.txt');

    $sessionInitCode = "";
    if ($session !== null) {
        foreach ($session as $k => $v) {
            $sessionInitCode .= '$_SESSION[' . var_export($k, true) . '] = ' . var_export($v, true) . '; ';
        }
    }

    $code = '<?php
        chdir("' . str_replace('\\', '/', realpath(__DIR__ . '/..')) . '");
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

    $tmp = __DIR__ . '/api_runner.php';
    file_put_contents($tmp, $code);
    $out = shell_exec("C:\\xampp\\php\\php.exe -f {$tmp}");
    $httpCode = file_exists($codeFile) ? (int)file_get_contents($codeFile) : 200;
    @unlink($tmp);
    @unlink($codeFile);

    $bodyData = json_decode($out, true);
    return ['http_code' => $httpCode, 'body' => $bodyData, 'raw' => $out];
}

$adminSession = [
    'user_id'            => 1,
    'username'           => 'admin@cost360.com',
    'active_customer_id' => 1,
    'active_company_id'  => 1
];

$plCreate = runApiRequest('api/masters_api.php', 'POST', ['module' => 'pl-groups', 'action' => 'create'], [
    'pl_group_code' => 'API_PL_HTTP_02',
    'pl_group_name' => 'API Test P&L Group',
    'company_code'  => 'COMP1'
], $adminSession);

echo "HTTP CODE: " . $plCreate['http_code'] . "\n";
echo "RAW OUTPUT: " . $plCreate['raw'] . "\n";
print_r($plCreate['body']);
