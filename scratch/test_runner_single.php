<?php
    chdir("C:/xampp/htdocs/cost-360-main");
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
