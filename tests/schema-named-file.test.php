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

require_once __DIR__ . '/lib/named-schema-db.php';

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
// The steps directory (#3193) is read as text the same way. The text read
// is in name order and namedIds() in run order, so the two are compared as
// sets for the directory part.
$text = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema-named.php');
foreach (glob(dirname(__DIR__) . '/packages/web/commons/schema-named/*.php') ?: [] as $stepFile) {
    $text .= "\n" . (string)file_get_contents($stepFile);
}
preg_match_all(
    "/^[ \\t]*'id' => '([a-z][a-z0-9]*(?:-[a-z0-9]+)*)',?[ \\t]*\$/m",
    $text,
    $found
);
$textIds = $found[1];
$runIds = Schema::namedIds();
sort($textIds);
sort($runIds);
$t->check(
    'the installer text read of the shipped steps equals namedIds()',
    $textIds === $runIds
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
    $file = namedFixture($php);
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

// The frozen file (#3193): every ID in commons/schema-named.php is one of
// these, the IDs it held on dev-branch and working-1.9 when it was frozen. A
// new step goes in commons/schema-named/<id>.php. Never add to this list.
$frozenIds = [
    'gh2651-hardware-models',
    'gh2651-model-firmware-policy',
    'gh283-capture-auto-repair-setting',
    'gh2892-multicast-site-node',
    'gh2892-site-boot-files',
    'gh2914-pxemenu-winpe',
    'gh2914-winpe-media',
    'gh2959-host-site-scope',
    'gh2960-scope-storage-group',
    'gh2961-image-newest-copy',
    'gh2961-image-newest-since',
    'gh2974-node-identities',
    'gh3028-capture-upload',
    'gh3029-image-engine',
    'gh3034-recyclebin-desc-recently-deleted',
    'gh3040-recyclebin-desc-deleted-menu-items',
    'gh3043-remote-replication-role',
    'gh3043-serve-https-default',
    'gh3044-server-identity',
    'gh3049-host-replaced-time',
    'gh3049-replace-host-menu',
    'gh3052-keyreg-into-tools',
    'gh3052-menu-submenus',
    'gh3053-registration-pending-type',
    'gh3053-registration-secure-boot',
    'gh3089-peer-enrollment-approval',
    'gh3104-winpe-submenu',
    'gh3154-time-format',
    'gh3168-drop-node-secret',
    'gh3169-hash-api-tokens',
    'gh3178-model-bundle-grants',
];
$frozenText = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema-named.php');
preg_match_all("/^[ \\t]*'id' => '([^']+)'/m", $frozenText, $frozenFound);
$added = array_values(array_diff($frozenFound[1], $frozenIds));
$t->check(
    'schema-named.php is frozen: a new step is commons/schema-named/<id>.php'
    . ($added ? ' (added to the file: ' . implode(', ', $added) . ')' : ''),
    [] === $added
);

// The steps directory (#3193): commons/schema-named/<id>.php beside the
// frozen file. Each case gets its own directory (mktemp), so parallel tests
// never share one.
$dirCase = static function (string $frozen, array $files): string {
    $root = sys_get_temp_dir() . '/named-dir-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($root . '/schema-named', 0700, true);
    file_put_contents($root . '/schema-named.php', "<?php\nreturn ['steps' => $frozen];\n");
    foreach ($files as $name => $php) {
        file_put_contents($root . "/schema-named/$name.php", "<?php\nreturn $php;\n");
    }
    Schema::$namedFile = $root . '/schema-named.php';
    return $root;
};
$dirClean = static function (string $root): void {
    array_map('unlink', glob($root . '/schema-named/*') ?: []);
    rmdir($root . '/schema-named');
    unlink($root . '/schema-named.php');
    rmdir($root);
    Schema::$namedFile = null;
};

// Run order: the frozen file, then the directory by requires, name as tiebreak.
$root = $dirCase(
    "[['id' => 'gh1-a', 'run' => $ok]]",
    [
        'gh2-b' => "['id' => 'gh2-b', 'requires' => ['gh3-c'], 'run' => $ok]",
        'gh3-c' => "['id' => 'gh3-c', 'requires' => ['gh1-a'], 'run' => $ok]",
        'gh4-d' => "['id' => 'gh4-d', 'run' => $ok]",
    ]
);
$t->check(
    'directory steps follow the file, a required step first: ' . implode(',', Schema::namedIds()),
    ['gh1-a', 'gh3-c', 'gh2-b', 'gh4-d'] === Schema::namedIds()
);
$t->check('a good directory has no problem', [] === Schema::namedFileProblems());
$dirClean($root);

// A file whose step ID is not its name is refused.
$root = $dirCase("[]", ['gh2-b' => "['id' => 'gh9-other', 'run' => $ok]"]);
$got = Schema::namedFileProblems();
$t->check('a directory file named for another ID is refused', 1 === count($got) && false !== strpos($got[0], 'gh2-b'));
$dirClean($root);

// One ID in both the frozen file and the directory is a duplicate.
$root = $dirCase("[['id' => 'gh1-a', 'run' => $ok]]", ['gh1-a' => "['id' => 'gh1-a', 'run' => $ok]"]);
$got = Schema::namedFileProblems();
$t->check('an ID in the file and the directory is refused', 1 === count($got) && false !== strpos($got[0], 'duplicate'));
$dirClean($root);

// A cycle in the directory is refused, not looped on.
$root = $dirCase("[]", [
    'gh1-a' => "['id' => 'gh1-a', 'requires' => ['gh2-b'], 'run' => $ok]",
    'gh2-b' => "['id' => 'gh2-b', 'requires' => ['gh1-a'], 'run' => $ok]",
]);
$t->check('a requires cycle in the directory is refused', [] !== Schema::namedFileProblems());
$dirClean($root);

$t->finish();
