<?php
/**
 * FOGBase::stripQueryDebug() drops PDODB's debug tail and keeps the message.
 *
 * The messages are built from PDODB.php's OWN format strings, read out of the
 * source, not from a copy typed here. A copy would share this test's belief
 * about the format; the source is what query() actually emits. Every format
 * that carries the "\nSQL: " section, and fetch()'s "\nDebug: " one, is
 * filled with a marked value per placeholder: the ones before the tail must
 * survive, the ones in it must not.
 *
 * Usage: php tests/strip-query-debug.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('strip-query-debug');

$t = new FogChecks();

$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Db/PDODB.php'
);
preg_match_all('/"(Failed to %s:[^"]*\\\\nSQL: [^"]*)"/', $source, $m);
$formats = array_map('stripcslashes', $m[1]);
$t->check(
    'premise: both of query()\'s error formats were found in PDODB.php',
    2 === count($formats)
);
preg_match_all('/"(%s %s: %s: %s\\\\nDebug: %s)"/', $source, $m);
$t->check(
    'premise: fetch()\'s error format was found once in PDODB.php',
    1 === count($m[1])
);
$formats = array_merge($formats, array_map('stripcslashes', $m[1]));

foreach ($formats as $i => $format) {
    $cut = strpos($format, "\n");
    $headCount = substr_count(substr($format, 0, $cut), '%s');
    $tailCount = substr_count(substr($format, $cut), '%s');
    $args = [];
    for ($n = 0; $n < $headCount; $n++) {
        $args[] = "kept-$i-$n";
    }
    for ($n = 0; $n < $tailCount; $n++) {
        $args[] = "TEST-ONLY-bound-$i-$n";
    }
    $out = FOGBase::stripQueryDebug(vsprintf($format, $args));
    $kept = true;
    for ($n = 0; $n < $headCount; $n++) {
        $kept = $kept && false !== strpos($out, "kept-$i-$n");
    }
    $t->check("format $i: every part before the tail is kept", $kept);
    $t->check(
        "format $i: nothing from the tail is kept",
        false === strpos($out, 'TEST-ONLY-bound-')
    );
    $t->check("format $i: no section header is left", false === strpos($out, "\n"));
}

$t->check(
    'a message with no tail comes back unchanged',
    "Duplicate entry 'a' for key 'b'" === FOGBase::stripQueryDebug("Duplicate entry 'a' for key 'b'")
);
$t->check('an empty message stays empty', '' === FOGBase::stripQueryDebug(''));
$t->check(
    'the earliest marker wins, whatever its order in the list',
    'cause' === FOGBase::stripQueryDebug("cause\nDebug: TEST-ONLY-a\nSQL: TEST-ONLY-b")
);
$t->check(
    'a marker word without its newline is not a tail',
    'Error: SQL: syntax' === FOGBase::stripQueryDebug('Error: SQL: syntax')
);

$t->finish();
