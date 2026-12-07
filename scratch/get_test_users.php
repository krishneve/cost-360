<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query("
    SELECT u.user_id, u.email, u.category_id, c.category_code, r.role_id, r.role_code
    FROM users u
    LEFT JOIN categories c ON u.category_id = c.category_id
    LEFT JOIN user_roles ur ON u.user_id = ur.user_id
    LEFT JOIN roles r ON ur.role_id = r.role_id
    ORDER BY u.user_id
");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));
