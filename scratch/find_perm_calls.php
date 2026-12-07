<?php
$files = glob('*/*.php');
$files = array_merge($files, glob('*.php'), glob('*/*/*.php'));
foreach ($files as $f) {
    if (strpos($f, 'scratch') !== false) continue;
    $c = file_get_contents($f);
    if (strpos($c, 'userHasPermission') !== false) {
        preg_match_all('/userHasPermission\([^\)]+\)/', $c, $m);
        if (!empty($m[0])) {
            echo "$f:\n";
            foreach ($m[0] as $match) {
                echo "  $match\n";
            }
        }
    }
}

