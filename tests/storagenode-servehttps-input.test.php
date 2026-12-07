<?php
/**
 * The storage node page reads the serveHttps checkbox from POST only, never
 * from a raw superglobal (CLAUDE.md, Sanitization and Output) and never from
 * the query string.
 *
 * A GET read would let a crafted link pre-check the box, and the admin's
 * next save of any field would then turn HTTPS on. The other checkboxes on
 * the page read POST only. This is a lint over the source text: it pins the
 * two reads and that the edit handler writes the field. The save itself is
 * checked in a browser against a live install.
 *
 * Usage: php tests/storagenode-servehttps-input.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/StorageNodeManagement.php'
);

$fails = [];
if (1 === preg_match('/\$_(POST|GET|REQUEST)\[\'serveHttps\'\]/', $src)) {
    $fails[] = 'serveHttps is read from a raw superglobal';
}
if (1 === preg_match("/RequestParam\('serveHttps'/", $src)) {
    $fails[] = 'serveHttps is read with an accessor that also reads GET';
}
if (2 !== preg_match_all("/filter_input\(INPUT_POST, 'serveHttps'\)/", $src)) {
    $fails[] = 'serveHttps is not read twice from POST with filter_input()';
}
if (1 !== preg_match("/->set\('serveHttps', \\\$serveHttps\)/", $src)) {
    $fails[] = 'the edit handler does not write serveHttps';
}

if ($fails) {
    fwrite(STDERR, "FAIL:\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "ok  serveHttps is read from POST only\n";
