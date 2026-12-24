<?php
/**
 * PDODB::transaction() and the fault line for a refused statement, on a
 * real server.
 *
 * query() reports a refused statement on ->error and carries on, and its
 * error log ships off, so a caller that did not read ->error failed with
 * no trace (the WinGet cache deleting its own downloads, closed user
 * sessions never stored). This checks:
 *   - a refused statement writes one fault line naming the caller, the
 *     server's code, and the statement with quoted literals blanked;
 *   - the same failure from the same line is written once, not per call;
 *   - outside transaction() nothing throws, as before, and ->error is set;
 *   - transaction() commits, and rolls back on a refused statement or any
 *     exception, rethrowing THAT exception (not one from the logger);
 *   - a successful single-row read with no match keeps its empty result
 *     even when the logging settings are present;
 *   - a transaction() inside another is part of the outer one;
 *   - throwOnQueryError is back to its old value however a call ends.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_pdodb_tx_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/pdodb-transaction-and-faults-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB transaction DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Db\PDODB;

FogTestHarness::boot('pdodb-transaction-and-faults-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_pdodb_tx_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
// PDODB's own settings: native prepares, which is what refuses a repeated
// placeholder, and unbuffered.
$pdo = new \PDO(
    directoryTestDsn($db),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$pdo->exec('CREATE TABLE tx (id INT PRIMARY KEY) ENGINE=InnoDB');
directoryTestBindPdodb($pdo);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');

$faultDir = rtrim(FOG_LOG_DIR, '/') . '/faults';
@mkdir($faultDir, 0777, true);
$faults = function () use ($faultDir) {
    $text = '';
    foreach ((array)glob($faultDir . '/*.log') as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
};
$rows = function () use ($admin, $db) {
    return (int)$admin->query("SELECT COUNT(*) FROM `$db`.tx")->fetchColumn();
};

$t = new FogChecks();

// An empty locking read during administrative maintenance release (#3146).
$pdo->exec('CREATE TABLE globalSettings (settingKey VARCHAR(64) PRIMARY KEY, settingValue VARCHAR(64))');
$pdo->exec("INSERT INTO globalSettings VALUES ('FOG_LOG_ERROR', '0')");
FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
$noRow = $DB->transaction(static function () use ($DB) {
    return $DB->query('SELECT id FROM tx WHERE id = 42 FOR UPDATE')->fetch()->get();
});
FogTestHarness::setStatic('FOGBase', '_schemaCurrent', null);
$t->check('an empty locking read returns false with logging configured', false === $noRow);

// ------------------------------------------------------- the fault line

/**
 * A caller the fault line must name.
 *
 * @param PDODB $DB the database
 *
 * @return PDODB
 */
function refusesARepeatedPlaceholder($DB)
{
    return $DB->query("SELECT :a, :a, 'hunter2'", [], [':a' => 1]);
}

for ($i = 0; $i < 3; $i++) {
    $res = refusesARepeatedPlaceholder($DB);
}
$t->check('outside transaction(), a refused statement still does not throw', true);
$t->check('and ->error says it failed', false !== $res->error);
$log = $faults();
$lines = array_values(array_filter(
    explode("\n", $log),
    function ($l) {
        return false !== strpos($l, 'refusesARepeatedPlaceholder');
    }
));
$t->check('a refused statement writes a fault line naming its caller', 1 <= count($lines));
$t->check('the same failure from the same line is written once, not per call', 1 === count($lines));
$line = $lines[0] ?? '';
$t->check('the line names the file and line it came from', 1 === preg_match('/Query failed at \S+\.php:\d+ /', $line));
$t->check('the line carries the server\'s message', false !== strpos($line, 'HY093'));
$t->check('the line shows the statement', false !== strpos($line, 'SELECT :a, :a'));
$t->check('a quoted literal in the statement is blanked', false === strpos($log, 'hunter2'));

// ------------------------------------------------------- transaction()

$DB->transaction(function () use ($DB) {
    $DB->query('INSERT INTO tx VALUES (1)');
});
$t->check('transaction() commits', 1 === $rows());

$thrown = null;
try {
    $DB->transaction(function () use ($DB) {
        $DB->query('INSERT INTO tx VALUES (2)');
        $DB->query('INSERT INTO tx VALUES (1)');
    });
} catch (\PDOException $e) {
    $thrown = $e;
}
$t->check('a refused statement inside transaction() throws', null !== $thrown);
$t->check(
    'the exception is the refused statement\'s, not a logger query\'s',
    null !== $thrown && false !== strpos($thrown->getMessage(), 'Duplicate entry')
);
$t->check('and everything before it is rolled back', 1 === $rows());

$thrown = null;
try {
    $DB->transaction(function () use ($DB) {
        $DB->query('INSERT INTO tx VALUES (3)');
        $DB->transaction(function () use ($DB) {
            $DB->query('INSERT INTO tx VALUES (4)');
        });
        throw new \RuntimeException('after the inner call');
    });
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$t->check('any exception rolls back, and is rethrown as it was', null !== $thrown && 'after the inner call' === $thrown->getMessage());
$t->check('an inner transaction() is part of the outer one', 1 === $rows());

$t->check('throwOnQueryError is back to false afterward', false === PDODB::$throwOnQueryError);
$res = $DB->query('INSERT INTO tx VALUES (1)');
$t->check('and a refused statement after a transaction is swallowed again', false !== $res->error);

$t->check(
    'transaction() returns what its work returns',
    'done' === $DB->transaction(function () {
        return 'done';
    })
);

$admin->exec("DROP DATABASE IF EXISTS `$db`");
$t->finish();
