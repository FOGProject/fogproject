<?php
/**
 * FOGBase::schemaIsCurrent() answers "update needed" for positional and
 * named steps (#2894).
 *
 * THE RISK. Every reader of FOG_SCHEMA used to ask only "is vValue at or
 * above the cutoff". A named step never moves vValue, so a server with a
 * pending named step read as up to date: no admin was sent to the updater,
 * and the step ran on nobody. The check now also reads the ledger. It must
 * fail closed on a ledger it cannot read, and it must not read at all when
 * the code has no named step.
 *
 * WHAT THIS RUNS. The shipped FOGBase::schemaIsCurrent() against a real
 * PDODB on a scratch database, with fixture named steps files:
 *  - no named step: current, and no database is asked (the handle is null);
 *  - vValue below the cutoff: not current;
 *  - a named step with no ledger table: not current;
 *  - every named step recorded: current;
 *  - one of two recorded: not current, and the pending list is the other;
 *  - a recorded ID the code does not know: still current, and reported;
 *  - a ledger the query cannot read: not current (fails closed);
 *  - a handle that is not a PDODB, with a named step: not current;
 *  - the answer is kept for the request and $refresh reads it again.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-current-check-db.test.php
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
    echo "SKIP schema current check: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-current-check-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$ok = 'function (): array { return []; }';
$current = static function () {
    return FOG\Base\FOGBase::schemaIsCurrent(true);
};
$setVersion = static function (int $n) {
    FogTestHarness::setStatic('FOGBase', 'mySchema', $n);
};
$pdodb = FogTestHarness::getStatic('FOGBase', 'DB');

// No named step: current, and the database is not asked.
$files = [namedFixture('[]')];
$setVersion(570);
FogTestHarness::setStatic('FOGBase', 'DB', null);
$t->check('no named step: current with no database handle', true === $current());
FogTestHarness::setStatic('FOGBase', 'DB', $pdodb);
$t->check('no named step: namedStatus is empty', ['pending' => [], 'unknown' => [], 'error' => null] === Schema::namedStatus());

// vValue below the cutoff.
$setVersion(569);
$t->check('vValue below the cutoff: not current', false === $current());
$setVersion(570);

// A named step and no ledger table.
$files[] = namedFixture("[['id' => 'gh1-a', 'run' => $ok], ['id' => 'gh2-b', 'run' => $ok]]");
$t->check('no ledger table: not current', false === $current());
$st = Schema::namedStatus();
$t->check('no ledger table: both are pending, no error', ['gh1-a', 'gh2-b'] === $st['pending'] && null === $st['error']);

// The ledger exists and holds one of the two.
$pdo->exec(Schema::NAMED_LEDGER_DDL);
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh1-a')");
$t->check('one of two recorded: not current', false === $current());
$t->check('one of two recorded: the other is pending', ['gh2-b'] === Schema::namedStatus()['pending']);

// Both recorded.
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh2-b')");
$t->check('every step recorded: current', true === $current());

// The answer is kept for the request.
$pdo->exec("DELETE FROM `schemaNamedSteps` WHERE `snsID` = 'gh2-b'");
$t->check('the answer is kept without $refresh', true === FOG\Base\FOGBase::schemaIsCurrent());
$t->check('$refresh reads again', false === FOG\Base\FOGBase::schemaIsCurrent(true));
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh2-b')");

// An ID the code does not know.
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh9-newer')");
$t->check('an unknown recorded ID: still current', true === $current());
$t->check('an unknown recorded ID: reported', ['gh9-newer'] === Schema::namedStatus()['unknown']);
$t->check(
    'the installer line names it',
    'FOG_SCHEMA_NAMED pending= unknown=gh9-newer' === Schema::namedCheckLine(Schema::namedStatus())
);
$t->check('a clean status has no line', '' === Schema::namedCheckLine(['pending' => [], 'unknown' => []]));
$t->check(
    'a malformed ID is left out of the line',
    'FOG_SCHEMA_NAMED pending=gh1-a unknown=' === Schema::namedCheckLine(
        ['pending' => ['gh1-a', '$(touch x)'], 'unknown' => ['A B']]
    )
);

// A ledger the query cannot read: the column is not there (1054, not 1146).
$pdo->exec('DROP TABLE `schemaNamedSteps`');
$pdo->exec('CREATE TABLE `schemaNamedSteps` (`other` int)');
$t->check('an unreadable ledger: not current (fails closed)', false === $current());
$st = Schema::namedStatus();
$t->check('an unreadable ledger: the error is set', null !== $st['error'] && [] === $st['pending']);
$pdo->exec('DROP TABLE `schemaNamedSteps`');

// A handle that is not a PDODB, with a named step.
$pdo->exec(Schema::NAMED_LEDGER_DDL);
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh1-a'), ('gh2-b')");
$t->check('a real handle reads current again', true === $current());
FogTestHarness::setStatic('FOGBase', 'DB', new \stdClass());
$t->check('a handle that is not a PDODB: not current', false === $current());
FogTestHarness::setStatic('FOGBase', 'DB', $pdodb);

// A database that ran newer steps, read by code with an empty steps list: the
// ledger is still read, so the unknown ID is reported. The database stays
// current, and no database is asked by schemaIsCurrent() itself.
$pdo->exec('DELETE FROM `schemaNamedSteps`');
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh9-newer')");
$files[] = namedFixture('[]');
$t->check('an empty list over a newer ledger: unknown is reported', ['gh9-newer'] === Schema::namedStatus()['unknown']);
$t->check(
    'an empty list over a newer ledger: the installer line names it',
    'FOG_SCHEMA_NAMED pending= unknown=gh9-newer' === Schema::namedCheckLine(Schema::namedStatus())
);
$t->check('an empty list over a newer ledger: still current', true === $current());
$pdo->exec('DROP TABLE `schemaNamedSteps`');
$t->check(
    'an empty list and no ledger table: no unknown, no error',
    ['pending' => [], 'unknown' => [], 'error' => null] === Schema::namedStatus()
);

// A file the code cannot load fails closed: not current, and the status
// carries the error, so the updater reports it and runs nothing.
$bad = tempnam(sys_get_temp_dir(), 'named');
file_put_contents($bad, "<?php\nreturn 'not an array';\n");
$files[] = $bad;
$cases = [
    'a file that does not exist' => $bad . '.missing',
    'a file that returns a string' => $bad,
];
foreach ($cases as $label => $path) {
    Schema::$namedFile = $path;
    $t->check("$label: not current (fails closed)", false === $current());
    $st = Schema::namedStatus();
    $t->check("$label: the status carries the error", is_string($st['error']) && '' !== $st['error']);
}
file_put_contents($bad, "<?php\nreturn ['steps' => [['id' => 'Bad ID', 'run' => function (): array { return []; }]]];\n");
Schema::$namedFile = $bad;
$t->check('a malformed step ID: not current (fails closed)', false === $current());
$t->check('a malformed step ID: the status carries the error', null !== Schema::namedStatus()['error']);

foreach ($files as $f) {
    unlink($f);
}
Schema::$namedFile = null;
$t->finish();
