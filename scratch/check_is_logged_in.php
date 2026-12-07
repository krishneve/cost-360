<?php
$lines = file('config/auth.php');
for ($j = 0; $j < 35; $j++) {
    if (isset($lines[$j])) echo ($j+1) . ": " . $lines[$j];
}

