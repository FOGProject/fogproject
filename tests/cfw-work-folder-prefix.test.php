<?php
/**
 * cfwRemove() removes only a path that starts with the temporary folder plus
 * `/fog-cfw-`, and says nothing about any other path. A test that names its
 * work folder another way leaves that folder behind on every run (#4076).
 *
 * Source test: no database, no network.
 *
 * Usage: php tests/cfw-work-folder-prefix.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$checked = 0;
$bad = [];
foreach (glob(__DIR__ . '/*.php') as $file) {
    $source = (string)file_get_contents($file);
    if (__FILE__ === $file || false === strpos($source, 'cfwRemove($work)')) {
        continue;
    }
    preg_match_all('/\$work\s*=\s*sys_get_temp_dir\(\)([^;]*);/', $source, $m);
    foreach ($m[1] as $rest) {
        ++$checked;
        if (!preg_match('#^\s*\.\s*([\'"])/fog-cfw-#', $rest)) {
            $bad[] = basename($file) . ': sys_get_temp_dir()' . $rest;
        }
    }
}

// Nothing checked means the pattern no longer matches, not that all is well.
if (0 === $checked) {
    fwrite(STDERR, "FAIL: found no work folder to check\n");
    exit(1);
}
if ($bad) {
    fwrite(STDERR, "FAIL: cfwRemove() refuses these folders:\n  " . implode("\n  ", $bad) . "\n");
    exit(1);
}

echo "PASS: $checked work folder(s) start with /fog-cfw-\n";
exit(0);
