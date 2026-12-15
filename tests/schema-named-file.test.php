<?php
/**
 * commons/schema-named.php is well formed (#2894).
 *
 * THE RISK. The updater runs every named step that the ledger does not hold,
 * and it records each by ID. A malformed ID cannot be recorded. A duplicate
 * ID makes the second step never run. A `requires` that names a later or an
 * unknown step is an order the file cannot honor. Each one is a defect the
 * updater would meet on a real server, so the build refuses it here.
 *
 * WHAT THIS RUNS. The shipped Schema::namedFileProblems() and namedIds(), on
 * the real file and on fixtures (tempnam) that each carry one defect. No
 * database, never skipped.
 *
 * Usage: php tests/schema-named-file.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-named-file');

use FOG\Items\Schema;

$t = new FogChecks();

// The real file.
Schema::$namedFile = null;
$t->check(
    'the shipped file has no problem: ' . implode('; ', Schema::namedFileProblems()),
    [] === Schema::namedFileProblems()
);
$t->check('every shipped ID matches the pattern', count(Schema::namedIds()) === count(Schema::namedSteps()));

// The installer and revertupdate.sh read the IDs as text
// (schemaNamedIdsFromText() in lib/common/functions.sh): an `'id' => '...'`
// line of its own. A step written another way is one they do not see, so the
// file must keep that shape and the text read must equal namedIds().
$text = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema-named.php');
preg_match_all(
    "/^[ \\t]*'id' => '([a-z][a-z0-9]*(?:-[a-z0-9]+)*)',?[ \\t]*\$/m",
    $text,
    $found
);
$t->check(
    'the installer text read of the shipped file equals namedIds()',
    $found[1] === Schema::namedIds()
);

// isValidNamedId().
foreach (['gh2894-x', 'a', 'a1', 'gh1-a-b-2', str_repeat('a', 64)] as $good) {
    $t->check("valid ID: $good", Schema::isValidNamedId($good));
}
foreach ([
    '', 'A', 'Gh1', '1abc', '-a', 'a-', 'a--b', 'a_b', 'a b', 'a.b',
    str_repeat('a', 65), null, 5, ['a'],
] as $bad) {
    $t->check('invalid ID: ' . json_encode($bad), !Schema::isValidNamedId($bad));
}

/**
 * Write a fixture file that returns $steps, and report its problems.
 *
 * @param string $php The PHP expression for the steps list.
 *
 * @return array
 */
$problems = static function (string $php): array {
    $file = tempnam(sys_get_temp_dir(), 'named');
    file_put_contents($file, "<?php\nreturn ['steps' => $php];\n");
    Schema::$namedFile = $file;
    $out = Schema::namedFileProblems();
    unlink($file);
    return $out;
};
$ok = "function (): array { return []; }";

$t->check(
    'a good file with requires has no problem',
    [] === $problems(
        "[['id' => 'gh1-a', 'run' => $ok],"
        . " ['id' => 'gh2-b', 'requires' => ['gh1-a'], 'run' => $ok]]"
    )
);
$t->check(
    'an empty list has no problem',
    [] === $problems('[]')
);
$got = $problems("[['id' => 'gh1-a', 'run' => $ok], ['id' => 'gh1-a', 'run' => $ok]]");
$t->check('a duplicate ID is refused', 1 === count($got) && false !== strpos($got[0], 'duplicate'));
$got = $problems("[['id' => 'Bad_ID', 'run' => $ok]]");
$t->check('a malformed ID is refused', 1 === count($got) && false !== strpos($got[0], 'malformed'));
$got = $problems("[['id' => 'gh1-a', 'run' => 'ALTER TABLE x']]");
$t->check('a run that is not a Closure is refused', 1 === count($got) && false !== strpos($got[0], 'Closure'));
$got = $problems("[['id' => 'gh1-a']]");
$t->check('a step with no run is refused', 1 === count($got));
$got = $problems("[['id' => 'gh1-a', 'requires' => ['gh9-none'], 'run' => $ok]]");
$t->check('a requires of an unknown ID is refused', 1 === count($got) && false !== strpos($got[0], 'unknown'));
$got = $problems(
    "[['id' => 'gh1-a', 'requires' => ['gh2-b'], 'run' => $ok],"
    . " ['id' => 'gh2-b', 'run' => $ok]]"
);
$t->check('a requires of a LATER step is refused', 1 === count($got) && false !== strpos($got[0], 'not earlier'));
$got = $problems("[['id' => 'gh1-a', 'requires' => ['gh1-a'], 'run' => $ok]]");
$t->check('a step that requires itself is refused', 1 === count($got));
$got = $problems("['k' => ['id' => 'gh1-a', 'run' => $ok]]");
$t->check('a keyed steps array is refused', 1 === count($got) && false !== strpos($got[0], 'list'));
$got = $problems("'not an array'");
$t->check('a steps value that is not an array is refused', 1 === count($got));

// A file that is not there, and one that does not parse.
Schema::$namedFile = sys_get_temp_dir() . '/schema-named-missing-' . getmypid() . '.php';
$t->check('a missing file is a problem', 1 === count(Schema::namedFileProblems()));
$t->check('a missing file has no steps', [] === Schema::namedSteps());
$file = tempnam(sys_get_temp_dir(), 'named');
file_put_contents($file, "<?php\nreturn [[;\n");
Schema::$namedFile = $file;
$t->check('a file that does not parse is a problem', 1 === count(Schema::namedFileProblems()));
unlink($file);

// namedIds() leaves out a malformed ID and keeps file order.
$file = tempnam(sys_get_temp_dir(), 'named');
file_put_contents(
    $file,
    "<?php\nreturn ['steps' => [['id' => 'gh2-b'], ['id' => 'BAD'], ['id' => 'gh1-a']]];\n"
);
Schema::$namedFile = $file;
$t->check('namedIds() is in file order and skips a bad ID', ['gh2-b', 'gh1-a'] === Schema::namedIds());
unlink($file);
Schema::$namedFile = null;

$t->finish();
