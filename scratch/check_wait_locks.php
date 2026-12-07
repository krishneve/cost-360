<?php
require_once 'config/database.php';
$pdo = getDbConnection();
$stmt = $pdo->query("SELECT pid, state, query, wait_event_type, wait_event, age(clock_timestamp(), query_start) as age FROM pg_stat_activity WHERE state != 'idle' AND pid != pg_backend_pid()");
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

