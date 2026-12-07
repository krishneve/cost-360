<?php
$lines = file('config/auth.php');
for ($j = 2715; $j < 2748; $j++) {
    if (isset($lines[$j])) echo ($j+1) . ": " . $lines[$j];
}

