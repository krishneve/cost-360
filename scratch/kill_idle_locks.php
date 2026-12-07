<?php
require_once 'config/database.php';

function killIdle($pdo, $name) {
    echo "Checking $name...\n";
    $stmt = $pdo->query("SELECT pid, state, query, age(clock_timestamp(), query_start) as age FROM pg_stat_activity WHERE pid != pg_backend_pid() AND (state = 'idle in transaction' OR (state != 'idle' AND age(clock_timestamp(), query_start) > interval '30 seconds'))");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        echo "Terminating PID {$r['pid']} (state: {$r['state']}, age: {$r['age']}): {$r['query']}\n";
        $pdo->query("SELECT pg_terminate_backend({$r['pid']})");
    }
}

$pdo = getDbConnection();
killIdle($pdo, 'Global DB');

$custPdo = getCustomerDbConnection(1);
killIdle($custPdo, 'Customer 1 DB');
echo "Done!\n";

