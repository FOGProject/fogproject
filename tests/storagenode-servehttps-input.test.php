<?php
/**
 * The storage node page reads the serveHttps checkbox with the repo's request
 * accessor, never a raw superglobal (CLAUDE.md, Sanitization and Output).
 *
 * Both the form (it keeps a checked box across a failed save) and the update
 * handler read it. A raw $_POST read skips the accessor that every other
 * request value goes through. This pins the two reads, as text, and that the
 * edit handler writes the value to the node's serveHttps field.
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
if (2 !== preg_match_all("/self::hasRequestParam\('serveHttps'\)/", $src)) {
    $fails[] = 'serveHttps is not read twice with hasRequestParam()';
}
if (1 !== preg_match("/->set\('serveHttps', \\\$serveHttps\)/", $src)) {
    $fails[] = 'the edit handler does not write serveHttps';
}

if ($fails) {
    fwrite(STDERR, "FAIL:\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "ok  serveHttps is read with the request accessor\n";
