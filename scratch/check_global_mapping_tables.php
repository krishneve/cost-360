<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

foreach (['mapping_configurations', 'mapping_fields', 'mapping_versions'] as $tbl) {
    echo "=== TABLE: $tbl ===\n";
    $cols = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = '$tbl' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cols as $c) {
        echo "  " . $c['column_name'] . " (" . $c['data_type'] . ")\n";
    }
    $cnt = $pdo->query("SELECT COUNT(*) FROM $tbl")->fetchColumn();
    echo "  Total rows: $cnt\n";
}

