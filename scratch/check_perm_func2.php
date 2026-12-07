<?php
$lines = file('config/auth.php');
for ($j = 2700; $j < 2760; $j++) {
    if (isset($lines[$j])) {
        echo ($j+1) . ": " . $lines[$j];
    }
}

