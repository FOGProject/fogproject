<?php
/**
 * Schema::runNamedSteps() runs the pending named steps, in file order, and
 * records an ID only after every statement of the step passed (#2894).
 *
 * THE RISK. The ledger is the only memory of what ran. A step recorded before
 * its statements pass is never retried. A step that fails but is recorded
 * anyway hides the failure. A step that runs after a failed one may rely on
 * what the failed one did not make. A run against a database that ran newer
 * code must change nothing. Each is silent on a real server.
 *
 * WHAT THIS RUNS. The shipped runNamedSteps() on a scratch database, with
 * SchemaUpdaterPage::_runStatement() as the statement runner, as the updater
 * page wires it:
 *  - the ledger table is created when missing;
 *  - two pending steps run in file order (not sorted), are recorded with the
 *    server version, and a second run runs nothing;
 *  - a failing statement stops the run: the step is not recorded, the steps
 *    after it do not run, the steps before it stay recorded;
 *  - a callable that returns a string, a Closure that throws, and a run that
 *    returns no list each fail the step the same way;
 *  - a tolerated code (table exists, 1050) counts as success;
 *  - recording an ID twice is success (1062);
 *  - a recorded ID the code does not know: nothing runs, and it is named;
 *  - a ledger that cannot be read: nothing runs;
 *  - _runStatement() keeps the positional rules: empty is success, 1060 is
 *    tolerated, a bad statement fails and writes the error text.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-runner-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema named runner: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-named-runner-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$files = [];

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$ledger = static function () use ($pdo) {
    return $pdo->query('SELECT `snsID` FROM `schemaNamedSteps` ORDER BY `snsAppliedAt`, `snsID`')
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$tables = static function () use ($pdo) {
    return $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
};

// No ledger table yet: the run creates it. Nothing is pending, so nothing runs.
$files[] = namedFixture('[]');
$out = Schema::runNamedSteps($exec);
$t->check('an empty list: nothing ran, no error', [] === $out['ran'] && null === $out['error'] && null === $out['failed']);
$t->check('the ledger table is created', in_array('schemaNamedSteps', $tables(), true));

// Two steps, listed so that file order differs from sorted order.
$files[] = namedFixture(
    "[['id' => 'gh2-zeta', 'run' => function (): array {"
    . " return ['CREATE TABLE `t_zeta` (`id` int)', 'INSERT INTO `t_zeta` VALUES (1)', function () { return true; }]; }],"
    . " ['id' => 'gh1-alpha', 'requires' => ['gh2-zeta'], 'run' => function (): array {"
    . " return ['CREATE TABLE `t_alpha` (`id` int)']; }]]"
);
$out = Schema::runNamedSteps($exec);
$t->check('two pending steps ran in file order', ['gh2-zeta', 'gh1-alpha'] === $out['ran']);
$t->check('both are recorded', ['gh2-zeta', 'gh1-alpha'] === $ledger() || ['gh1-alpha', 'gh2-zeta'] === $ledger());
$ver = $pdo->query("SELECT `snsFogVersion` FROM `schemaNamedSteps` WHERE `snsID` = 'gh2-zeta'")->fetchColumn();
$t->check('the server version is stored', (defined('FOG_VERSION') ? FOG_VERSION : '') === $ver);
$out = Schema::runNamedSteps($exec);
$t->check('a second run runs nothing', [] === $out['ran'] && null === $out['error']);
$t->check('the rows were not inserted twice', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `t_zeta`')->fetchColumn());

// A failing statement stops the run.
$files[] = namedFixture(
    "[['id' => 'gh2-zeta', 'run' => function (): array { return []; }],"
    . " ['id' => 'gh1-alpha', 'run' => function (): array { return []; }],"
    . " ['id' => 'gh3-bad', 'run' => function (): array {"
    . " return ['CREATE TABLE `t_before_bad` (`id` int)', 'THIS IS NOT SQL', 'CREATE TABLE `t_after_bad` (`id` int)']; }],"
    . " ['id' => 'gh4-later', 'run' => function (): array { return ['CREATE TABLE `t_later` (`id` int)']; }]]"
);
$sink->reset();
$out = Schema::runNamedSteps($exec);
$t->check('a failing statement: the step is reported failed', 'gh3-bad' === $out['failed'] && [] === $out['ran']);
$t->check('the statement before it ran', in_array('t_before_bad', $tables(), true));
$t->check('the statement after it did not run', !in_array('t_after_bad', $tables(), true));
$t->check('the failed step is not recorded', !in_array('gh3-bad', $ledger(), true));
$t->check('the step after it did not run', !in_array('t_later', $tables(), true) && !in_array('gh4-later', $ledger(), true));
$t->check('the steps before it stay recorded', in_array('gh2-zeta', $ledger(), true) && in_array('gh1-alpha', $ledger(), true));
$t->check('the error text names the step', 1 === $sink->count() && false !== strpos($sink->first(), 'gh3-bad'));

// A retry after the fix: the earlier statement is a tolerated duplicate (1050).
$failingFixture = namedFixture(
    "[['id' => 'gh3-bad', 'run' => function (): array {"
    . " return ['CREATE TABLE `t_before_bad` (`id` int)', 'CREATE TABLE `t_after_bad` (`id` int)']; }],"
    . " ['id' => 'gh4-later', 'run' => function (): array { return ['CREATE TABLE `t_later` (`id` int)']; }]]"
);
$files[] = $failingFixture;
$pdo->exec("DELETE FROM `schemaNamedSteps` WHERE `snsID` IN ('gh2-zeta', 'gh1-alpha')");
// The code no longer lists gh2-zeta and gh1-alpha: they are unknown IDs now.
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh2-zeta'), ('gh1-alpha')");
$sink->reset();
$out = Schema::runNamedSteps($exec);
$t->check('a recorded ID the code does not know: nothing runs', [] === $out['ran'] && null === $out['failed']);
$t->check('the unknown IDs are named', ['gh2-zeta', 'gh1-alpha'] === $out['unknown'] || ['gh1-alpha', 'gh2-zeta'] === $out['unknown']);
$t->check('no step ran against it', !in_array('t_after_bad', $tables(), true) && !in_array('t_later', $tables(), true));
$pdo->exec("DELETE FROM `schemaNamedSteps` WHERE `snsID` IN ('gh2-zeta', 'gh1-alpha')");

// Code with an empty steps list, over a ledger that holds a newer ID: the run
// still reads the ledger, refuses, and runs nothing.
$files[] = namedFixture('[]');
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh9-newer')");
$out = Schema::runNamedSteps($exec);
$t->check('an empty list over a newer ledger: nothing ran', [] === $out['ran'] && null === $out['failed']);
$t->check('an empty list over a newer ledger: the ID is named', ['gh9-newer'] === $out['unknown']);
$t->check('an empty list over a newer ledger: namedStatus names it', ['gh9-newer'] === Schema::namedStatus()['unknown']);
$pdo->exec("DELETE FROM `schemaNamedSteps` WHERE `snsID` = 'gh9-newer'");

// A steps file the code cannot load: the run reports it and runs nothing.
$failFile = $failingFixture;
Schema::$namedFile = sys_get_temp_dir() . '/named-does-not-exist-' . getmypid() . '.php';
$out = Schema::runNamedSteps($exec);
$t->check('an unloadable file: the error is reported, nothing ran', is_string($out['error']) && [] === $out['ran'] && null === $out['failed']);

// The same file with the unknown IDs gone: a tolerated 1050 is success.
Schema::$namedFile = $failFile;
$out = Schema::runNamedSteps($exec);
$t->check('a tolerated code (1050) is success, both steps ran', ['gh3-bad', 'gh4-later'] === $out['ran']);
$t->check('and both are recorded', in_array('gh3-bad', $ledger(), true) && in_array('gh4-later', $ledger(), true));

// A callable that returns a string, a Closure that throws, a run with no list.
$pdo->exec('DELETE FROM `schemaNamedSteps`');
$files[] = namedFixture(
    "[['id' => 'gh5-fn', 'run' => function (): array { return [function () { return 'it broke'; }]; }],"
    . " ['id' => 'gh6-after', 'run' => function (): array { return ['CREATE TABLE `t_after_fn` (`id` int)']; }]]"
);
$sink->reset();
$out = Schema::runNamedSteps($exec);
$t->check('a callable that returns a string fails the step', 'gh5-fn' === $out['failed'] && [] === $out['ran']);
$t->check('its error text carries the string', 1 === $sink->count() && false !== strpos($sink->first(), 'it broke'));
$t->check('nothing recorded, the next step did not run', [] === $ledger() && !in_array('t_after_fn', $tables(), true));

$files[] = namedFixture("[['id' => 'gh7-throws', 'run' => function (): array { throw new RuntimeException('boom'); }]]");
$out = Schema::runNamedSteps($exec);
$t->check('a Closure that throws fails the step', 'gh7-throws' === $out['failed'] && false !== strpos((string)$out['error'], 'boom'));

$files[] = namedFixture("[['id' => 'gh8-nolist', 'run' => function () { return 'x'; }]]");
$out = Schema::runNamedSteps($exec);
$t->check('a run that returns no list fails the step', 'gh8-nolist' === $out['failed'] && null !== $out['error']);
$t->check('none of them is recorded', [] === $ledger());

// recordNamed() twice: 1062 is success.
$t->check('recording a new ID', null === Schema::recordNamed('gh10-x'));
$t->check('recording it again (1062) is success', null === Schema::recordNamed('gh10-x'));
$t->check('a malformed ID is refused', null !== Schema::recordNamed("x'; DROP TABLE y; --"));
$pdo->exec('DELETE FROM `schemaNamedSteps`');

// A ledger the query cannot read: nothing runs.
$files[] = namedFixture("[['id' => 'gh11-y', 'run' => function (): array { return ['CREATE TABLE `t_y` (`id` int)']; }]]");
$pdo->exec('DROP TABLE `schemaNamedSteps`');
$pdo->exec('CREATE TABLE `schemaNamedSteps` (`other` int)');
$sink->reset();
$out = Schema::runNamedSteps($exec);
$t->check('an unreadable ledger: an error and nothing ran', null !== $out['error'] && [] === $out['ran'] && !in_array('t_y', $tables(), true));
$pdo->exec('DROP TABLE `schemaNamedSteps`');

// _runStatement() keeps the positional rules.
$sink->reset();
$t->check('_runStatement: an empty statement is success', true === $exec('', 'x', []));
$pdo->exec('CREATE TABLE `t_col` (`a` int)');
$t->check('_runStatement: 1060 duplicate column is tolerated', true === $exec('ALTER TABLE `t_col` ADD `a` int', 'x', []) && 0 === $sink->count());
$t->check('_runStatement: a bad statement fails', false === $exec('NOT SQL', 'gh99-z', ['NOT SQL']) && 1 === $sink->count());
$t->check('_runStatement: the error text has the step ID and the statement', false !== strpos($sink->first(), 'gh99-z') && false !== strpos($sink->first(), 'NOT SQL'));
$sink->reset();
$t->check('_runStatement: a callable string result fails', false === $exec(function () { return 'nope'; }, 5, []) && 1 === $sink->count());

// A guard reads the columns an earlier step added in the same run. The first
// step reads the column list (so it is kept) and then adds a column; the
// second step's guard must see that column. With the list kept from before,
// the second step skips its INSERT.
$pdo->exec('CREATE TABLE `t_memo` (`a` int)');
$files[] = namedFixture(
    "[['id' => 'gh12-add', 'run' => function (): array {"
    . " \\FOG\\Db\\DatabaseManager::tableColumns('t_memo');"
    . " return ['ALTER TABLE `t_memo` ADD `b` int']; }],"
    . " ['id' => 'gh13-use', 'run' => function (): array {"
    . " return in_array('b', \\FOG\\Db\\DatabaseManager::tableColumns('t_memo'), true)"
    . " ? ['INSERT INTO `t_memo` (`a`, `b`) VALUES (1, 2)'] : []; }]]"
);
$sink->reset();
$out = Schema::runNamedSteps($exec);
$t->check(
    'a guard sees the column an earlier step added in the same run',
    ['gh12-add', 'gh13-use'] === $out['ran']
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `t_memo` WHERE `b` = 2')->fetchColumn()
);

foreach ($files as $f) {
    unlink($f);
}
Schema::$namedFile = null;
$t->finish();
