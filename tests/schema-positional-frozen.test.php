<?php
/**
 * The positional schema steps are frozen at 570 (#2894).
 *
 * THE RISK. A positional step has only its place in the array for an
 * identity. Two branches that both append one give the same place to
 * different steps, and a database that ran one skips the other after the
 * merge. Every step after the cutoff is a named step in
 * commons/schema-named.php, and FOG_SCHEMA never moves again.
 *
 * WHAT THIS PINS, by reading the files as text. No database, never skipped:
 *  - FOG_SCHEMA is 570;
 *  - the highest `// N` label in commons/schema.php is 570;
 *  - the installer's step count (the grep in schemaStepCount()) is 529.
 *
 * A contributor who appends a positional step fails the last two. One who
 * raises FOG_SCHEMA fails the first. tests/schema-gate.test.php still pins
 * the three to each other; this test pins them to the cutoff.
 *
 * Usage: php tests/schema-positional-frozen.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$cutoff = 570;
$root = dirname(__DIR__);
$schemaSrc = (string)file_get_contents($root . '/packages/web/commons/schema.php');
$systemSrc = (string)file_get_contents($root . '/packages/web/src/Base/System.php');

$failures = [];
$checks = 0;
$check = static function ($label, $cond) use (&$failures, &$checks) {
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
};

$const = [];
preg_match("/define\(\s*'FOG_SCHEMA'\s*,\s*(\d+)\s*\)/", $systemSrc, $const);
$check(
    "FOG_SCHEMA is $cutoff (got " . ($const[1] ?? 'none') . ')',
    (int)($const[1] ?? 0) === $cutoff
);

$labels = [];
preg_match_all('/^\/\/ (\d+)(?:\D.*)?$/m', $schemaSrc, $labels);
$highest = $labels[1] ? max(array_map('intval', $labels[1])) : 0;
$check(
    "the highest // N label in commons/schema.php is $cutoff (got $highest)",
    $highest === $cutoff
);

// The grep schemaStepCount() runs in lib/common/functions.sh, run the same way.
// It counts the column-zero appends, not the elements: the foreach over
// $keySequences writes 35 elements from one indented line, and a few steps
// are built by a conditional. So it is 529 at the cutoff, not 570. The
// installer compares the deployed vValue against this number, so it must not
// move either.
$installerCount = 529;
$appends = preg_match_all('/^\$this->schema\[\] = /m', $schemaSrc);
$check(
    "the installer's step count is $installerCount (got $appends)",
    $appends === $installerCount
);

if ($failures) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    fwrite(
        STDERR,
        "  Add a schema step as a NAMED step: commons/schema-named/<id>.php.\n"
        . "  Do not append to commons/schema.php or raise FOG_SCHEMA (#2894).\n"
    );
    exit(1);
}
echo "ok  $checks checks passed\n";
exit(0);
