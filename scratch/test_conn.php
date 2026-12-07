<?php
try {
    $t0 = microtime(true);
    $pdo = new PDO('pgsql:host=100.102.117.42;port=5432;dbname=cost360-neon-local;sslmode=disable;connect_timeout=5', 'postgres', 'krish');
    echo "Connected successfully with sslmode=disable in " . round(microtime(true) - $t0, 3) . "s!\n";
    $stmt = $pdo->query("SELECT current_database(), current_user");
    print_r($stmt->fetch(PDO::FETCH_ASSOC));
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
