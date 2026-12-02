<?php
/**
 * The name, root, line-end and hash helpers of StorageScripts (#2322).
 *
 * These four decide which files the script editor may touch and what hash a
 * save is compared with, so they run from the shipped class with no server.
 * The SFTP methods need a storage node and are not covered here.
 *
 * Usage: php tests/storage-scripts-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
require_once $root . '/packages/web/src/Exception/StorageScriptConflict.php';
require_once $root . '/packages/web/src/Util/StorageScripts.php';

use FOG\Util\StorageScripts;

$t = new FogChecks();

foreach (['fog.postdownload', 'inject-files.sh', 'my_script', 'a', '1.sh'] as $ok) {
    $t->check("validName accepts $ok", StorageScripts::validName($ok));
}
$bad = [
    'empty' => '',
    'hidden' => '.hidden',
    'parent' => '../x',
    'slash' => 'a/b',
    'space' => 'a b',
    'dot-dot inside' => 'x..y',
    'leading dash' => '-rf',
    'newline' => "a\nb",
    'trailing newline' => "abc\n",
    'too long' => str_repeat('a', 129),
];
foreach ($bad as $label => $name) {
    $t->check("validName refuses $label", !StorageScripts::validName($name));
}
$t->check(
    'validName accepts 128 characters',
    StorageScripts::validName(str_repeat('a', 128))
);

$t->check('validRoot accepts postdownload', StorageScripts::validRoot('postdownload'));
$t->check('validRoot accepts postinit', StorageScripts::validRoot('postinit'));
$t->check('validRoot refuses empty', !StorageScripts::validRoot(''));
$t->check('validRoot refuses a path', !StorageScripts::validRoot('../etc'));
$t->check('validRoot refuses a directory name', !StorageScripts::validRoot('postdownloadscripts'));

$t->check(
    'normalize turns CRLF into LF',
    "a\nb\n" === StorageScripts::normalize("a\r\nb\r\n")
);
$t->check(
    'normalize turns a lone CR into LF',
    "a\nb\n" === StorageScripts::normalize("a\rb\r")
);
$t->check(
    'normalize does not double a CRLF',
    "a\n\nb" === StorageScripts::normalize("a\r\n\r\nb")
);
$t->check(
    'normalize leaves LF text alone',
    "a\nb" === StorageScripts::normalize("a\nb")
);

$t->check(
    'hash is SHA-256 hex',
    hash('sha256', 'abc') === StorageScripts::hash('abc')
);
$t->check(
    'hash is stable',
    StorageScripts::hash("x\n") === StorageScripts::hash("x\n")
);
$t->check(
    'hash differs for different content',
    StorageScripts::hash("x\n") !== StorageScripts::hash("x\r\n")
);

$t->finish();
