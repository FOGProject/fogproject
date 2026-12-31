<?php
/**
 * The DHCP scope list names what its "Enabled" column switches (#2966).
 *
 * THE RISK. The column is the DHCP switch of the scope (the Enable/Disable
 * button, and the .fogscopes render). A scope used only for site boot files
 * has it off, and a bare "Enabled: No" read as if the whole scope were off
 * while it matched clients and served boot files. The header now says "DHCP
 * enabled", beside the Boot files column. A source check, in the style of
 * tests/netscope-bootfiles-save.test.php.
 *
 * Usage: php tests/netscope-enabled-header.test.php [path/to/NetworkManagement.php]
 * Exit status 0 = pass, 1 = fail.
 */

$file = $argv[1] ?? dirname(__DIR__) . '/packages/web/src/Pages/NetworkManagement.php';
$src = (string)file_get_contents($file);

// The body of _scopesTable(): from its signature to the next method.
$at = strpos($src, 'private function _scopesTable(');
$end = false === $at ? false : strpos($src, "\n    }\n", $at);
$body = false === $at || false === $end ? '' : substr($src, $at, $end - $at);

$fails = [];
if ('' === $body) {
    $fails[] = '_scopesTable() was not found';
}
$heads = [];
if (preg_match('/\$this->headerData = \[(.*?)\];/s', $body, $m)) {
    preg_match_all("/_\\('([^']*)'\\)/", $m[1], $m);
    $heads = $m[1];
}
$boot = array_search('Boot files', $heads, true);
$dhcp = array_search('DHCP enabled', $heads, true);
if (false === $boot) {
    $fails[] = 'the Boot files column is gone';
}
if (false === $dhcp) {
    $fails[] = 'the list has no "DHCP enabled" column header';
}
if (in_array('Enabled', $heads, true)) {
    $fails[] = 'a bare "Enabled" header is back on the scope list';
}
if (false !== $boot && false !== $dhcp && $dhcp < $boot) {
    $fails[] = 'DHCP enabled comes before Boot files';
}

if ($fails) {
    echo "FAIL (" . count($fails) . "):\n  - " . implode("\n  - ", $fails) . "\n";
    exit(1);
}
echo "ok  scope list names the DHCP switch\n";
exit(0);
