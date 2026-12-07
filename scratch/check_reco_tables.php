<?php
require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection();

foreach (['cost_basis_mapping', 'quantity_reco_source_transactions', 'cost_allocation_rules', 'cost_center_master'] as $tbl) {
    echo "=== TABLE: $tbl ===\n";
    $cols = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_name = '$tbl' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cols as $c) {
        echo "  " . $c['column_name'] . " (" . $c['data_type'] . ")\n";
    }
}

