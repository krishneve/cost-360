<?php
$lines = file('dashboard.php');
foreach ($lines as $i => $l) {
    if (stripos($l, 'currentPage') !== false) {
        echo ($i + 1) . ': ' . trim(substr($l, 0, 120)) . PHP_EOL;
    }
}

