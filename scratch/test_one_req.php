<?php
$code = '<?php
    chdir("' . str_replace('\\', '/', dirname(__DIR__)) . '");
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION["user_id"] = 1;
    $_SESSION["username"] = "admin@cost360.com";
    $_SESSION["active_customer_id"] = 1;
    $_SESSION["active_company_id"] = 1;

    $_SERVER["REQUEST_METHOD"] = "GET";
    $_GET["module"] = "pl-groups";
    $_GET["action"] = "list";
    $_GET["company_code"] = "COMP1";

    require "api/masters_api.php";
';
file_put_contents('scratch/test_runner_single.php', $code);
$res = shell_exec("C:\\xampp\\php\\php.exe -f scratch/test_runner_single.php");
echo "OUTPUT:\n" . $res;
