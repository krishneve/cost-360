<?php
$lines = file('config/auth.php');
for ($j = 30; $j < 85; $j++) {
    if (isset($lines[$j])) echo ($j+1) . ": " . $lines[$j];
}

