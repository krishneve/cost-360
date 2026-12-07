<?php
require_once 'config/database.php';
$pdo = getDbConnection();
try {
    require_once 'config/auth.php';
    $res = getUserAccessibleCompanies(1, 1);
    print_r($res);
} catch (Throwable $e) {
    echo "Caught: " . $e->getMessage() . "\n";
}

