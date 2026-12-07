<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

$role = getCurrentUserRole(1);
echo "ROLE FOR USER 1:\n";
print_r($role);

