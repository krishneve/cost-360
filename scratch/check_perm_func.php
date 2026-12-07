<?php
$lines = file('config/auth.php');
foreach ($lines as $i => $l) {
    if (strpos($l, 'function userHasPermission') !== false) {
        for ($j = $i; $j < $i + 20; $j++) {
            echo ($j+1) . ": " . $lines[$j];
        }
    }
}

