<?php
/**
 * Schema step hashes: what is hashed, what is compared, what is warned.
 *
 * schemaVersion.vValue is a count, so a database that ran an unmerged
 * branch's step N skips dev-branch's different step N without a sign. The
 * updater stores a sha256 for each applied step label and warns when the
 * code differs. The hash is of the SOURCE TEXT of each `// N` section of
 * commons/schema.php, never of a value built at run time: step 21 holds
 * uniqid(), and other steps hold hosts, FTP passwords and settings. These
 * checks run the shipped Schema functions, with no database.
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

FogTestHarness::boot('schema-step-hash');

use FOG\Items\Schema;

$t = new FogChecks();

// sectionHashes() on a fixture.
$base = "<?php\n"
    . "\$ignored = 'before the first label';\n"
    . "// 1\n"
    . "\$this->schema[] = ['SELECT 1'];\n"
    . "// 2\n"
    . "\$this->schema[] = ['SELECT 2'];\n"
    . "// 1\n"
    . "\$more = 1;\n";
$h = Schema::sectionHashes($base);
$t->check('keys are the labels, sorted', array_keys($h) === [1, 2]);
$t->check(
    'each hash is 64 lowercase hex',
    (bool)preg_match('/^[0-9a-f]{64}$/', $h[1])
        && (bool)preg_match('/^[0-9a-f]{64}$/', $h[2])
);
$t->check('two sections differ', $h[1] !== $h[2]);

$spaced = "<?php\n"
    . "\$ignored = 'before the first label';\n"
    . "// 1\n"
    . "    /* a block comment */\n"
    . "\$this->schema[]   =\n    [ 'SELECT 1' ]; // a trailing comment\n"
    . "/** doc */\n"
    . "// 2\n\n\n"
    . "\$this->schema[] = ['SELECT 2'];\n"
    . "// 1\n"
    . "\$more   =   1;\n";
$t->check(
    'a comment and whitespace change leaves every hash alone',
    Schema::sectionHashes($spaced) === $h
);

$t->check(
    'text before the first label is ignored',
    Schema::sectionHashes(str_replace('before the first label', 'x', $base)) === $h
);

$changed = Schema::sectionHashes(str_replace("'SELECT 2'", "'SELECT 3'", $base));
$t->check(
    'a token change changes that section and no other',
    $changed[2] !== $h[2] && $changed[1] === $h[1]
);

$noDup = Schema::sectionHashes(str_replace("// 1\n\$more = 1;\n", '', $base));
$t->check(
    'the same label twice adds to one section',
    $noDup[1] !== $h[1] && count($h) === 2
);

$t->check(
    'an indented label is a label',
    array_keys(Schema::sectionHashes("<?php\n    // 7\n\$a = 1;\n")) === [7]
);
$t->check(
    'a comment that is not a bare label is not one',
    Schema::sectionHashes("<?php\n// 1\n// 2 is #1 in 1.5\n// 3 more\n\$a = 1;\n")
        === [1 => hash('sha256', '$a=1;')]
);
$t->check('no label gives no hash', Schema::sectionHashes("<?php\n\$a = 1;\n") === []);

// The real file: read as text, never included.
$schemaFile = dirname(__DIR__) . '/packages/web/commons/schema.php';
$systemFile = dirname(__DIR__) . '/packages/web/src/Base/System.php';
$src = (string)file_get_contents($schemaFile);
$one = Schema::sectionHashes($src);
$two = Schema::sectionHashes($src);
$t->check('the real file has labeled sections', count($one) > 400);
$t->check('two runs over the real file are identical', $one === $two);
$t->check(
    'the real file holds run time values, and the hash is of the text',
    false !== strpos($src, 'uniqid(')
);
$const = [];
preg_match(
    "/define\(\s*'FOG_SCHEMA'\s*,\s*(\d+)\s*\)/",
    (string)file_get_contents($systemFile),
    $const
);
$t->check(
    'the highest label is FOG_SCHEMA',
    isset($const[1]) && max(array_keys($one)) === (int)$const[1]
);
$t->check(
    'a label that the file writes twice is one key',
    isset($one[8], $one[29])
);

// stepMismatches() and stepCheckLine().
$cur = [1 => 'a', 2 => 'b', 3 => 'c'];
$m = Schema::stepMismatches($cur, $cur, 3);
$t->check('equal hashes give no mismatch', $m === ['changed' => [], 'ahead' => []]);

$m = Schema::stepMismatches([1 => 'a', 2 => 'x'], $cur, 3);
$t->check('a differing hash is changed', $m === ['changed' => [2], 'ahead' => []]);

$m = Schema::stepMismatches([1 => 'a', 5 => 'z', 4 => 'z'], $cur, 3);
$t->check(
    'a stored label past the count is ahead, sorted',
    $m === ['changed' => [], 'ahead' => [4, 5]]
);

$m = Schema::stepMismatches([3 => 'x', 1 => 'y'], $cur, 3);
$t->check('changed is sorted', $m['changed'] === [1, 3]);

$m = Schema::stepMismatches([9 => 'x', 2 => 'x'], [1 => 'a'], 3);
$t->check(
    'a stored label with no current section is neither',
    $m === ['changed' => [], 'ahead' => [9]]
);

$m = Schema::stepMismatches([], $cur, 3);
$t->check('no stored steps give no mismatch', $m === ['changed' => [], 'ahead' => []]);

$t->check(
    'a clean check gives an empty line',
    '' === Schema::stepCheckLine(['changed' => [], 'ahead' => []], 495)
);
$t->check(
    'changed only',
    'FOG_SCHEMA_STEPS changed=494 ahead= count=495'
        === Schema::stepCheckLine(['changed' => [494], 'ahead' => []], 495)
);
$t->check(
    'ahead only',
    'FOG_SCHEMA_STEPS changed= ahead=496 count=495'
        === Schema::stepCheckLine(['changed' => [], 'ahead' => [496]], 495)
);
$t->check(
    'both, with a list',
    'FOG_SCHEMA_STEPS changed=490,494 ahead=496,497 count=495'
        === Schema::stepCheckLine(
            ['changed' => [490, 494], 'ahead' => [496, 497]],
            495
        )
);

// stepWarnings() is for the GUI and the logs.
$w = Schema::stepWarnings(['changed' => [2], 'ahead' => [7]], 3);
$t->check('one line for each step', count($w) === 2);
$t->check(
    'the changed line names the step twice',
    strpos($w[0], 'Schema step 2 in this database') === 0
        && strpos($w[0], 'than step 2 here') !== false
);
$t->check(
    'the ahead line names the step and the count',
    strpos($w[1], 'Schema step 7 is recorded') === 0
        && strpos($w[1], 'only 3 steps') !== false
);
$t->check(
    'no mismatch gives no line',
    Schema::stepWarnings(['changed' => [], 'ahead' => []], 3) === []
);

// recordSteps() and storedSteps() against a fake database.
$db = FogTestHarness::fakeDb();
$t->check('recordSteps with no steps is true', Schema::recordSteps([]) === true);
$t->check('recordSteps with no steps sends no query', $db->log === []);
$ok = str_repeat('a', 64);
$t->check(
    'recordSteps skips a hash that is not 64 lowercase hex',
    Schema::recordSteps([1 => 'nope', 2 => strtoupper($ok), 3 => "{$ok}'"]) === true
        && $db->log === []
);
$t->check('recordSteps stores a good hash', Schema::recordSteps(['7' => $ok]) === true);
$sql = end($db->log);
$t->check(
    'recordSteps writes one upsert with an integer step',
    1 === count($db->log)
        && false !== strpos($sql, "VALUES (7,'{$ok}')")
        && false !== strpos($sql, 'ON DUPLICATE KEY UPDATE `ssHash`=VALUES(`ssHash`)')
);
$db->error = 'boom';
$t->check('recordSteps is false on a database error', Schema::recordSteps([1 => $ok]) === false);
$t->check('storedSteps is empty on a database error', Schema::storedSteps() === []);
$db->error = false;
$db->responder = function ($sql) use ($ok) {
    if (false !== strpos($sql, 'schemaSteps')) {
        return [['ssStep' => '3', 'ssHash' => $ok]];
    }
    return null;
};
$t->check('storedSteps maps step to hash', Schema::storedSteps() === [3 => $ok]);

$t->finish();
