<?php
$lines = file('config/auth.php');
foreach ($lines as $i => $l) {
    if (strpos($l, 'function getUserAuthorizedPermissions') !== false) {
        for ($j = $i; $j < $i + 40; $j++) {
            if (isset($lines[$j])) echo ($j+1) . ": " . $lines[$j];
        }
    }
}

