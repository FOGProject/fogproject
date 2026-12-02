<?php
/**
 * An empty memory fingerprint never clears a stored one (#2329).
 *
 * FOS posts memserials= on every inventory, empty when the machine has no
 * usable memory serial or no dmi-sysfs to read. service/inventory.php used to
 * write that empty value over the stored fingerprint, while the iPXE boot path
 * refuses to. The stored value then flipped between the two on every boot and
 * inventory.
 *
 * service/inventory.php is a top-level script that needs a database, so this
 * reads its source with the comments stripped: inside the save loop's
 * memserials branch, an empty $memSerials must `continue` before
 * $Inventory->set() runs.
 *
 * Usage: php tests/inventory-memserials-empty.test.php [path/to/repo]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$file = $root . '/packages/web/service/inventory.php';
$src = @file_get_contents($file);
if (false === $src) {
    fwrite(STDERR, "FAIL cannot read $file\n");
    exit(1);
}
$code = '';
foreach (token_get_all($src) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $code .= is_array($tok) ? $tok[1] : $tok;
}
$code = preg_replace('/\s+/', ' ', $code);

$branch = "if (\$field === 'memserials') {";
$at = strpos($code, $branch);
if (false === $at) {
    echo "FAIL the save loop has no memserials branch\n";
    exit(1);
}
$set = strpos($code, '$Inventory->set($field, $value);', $at);
$body = substr($code, $at, $set === false ? 0 : $set - $at);
if (!preg_match("/if \\(\\\$memSerials === ''\\) \\{ continue; \\}/", $body)) {
    echo "FAIL an empty memory fingerprint reaches \$Inventory->set()\n";
    exit(1);
}
echo "ok an empty memory fingerprint never clears a stored one\n";
exit(0);
