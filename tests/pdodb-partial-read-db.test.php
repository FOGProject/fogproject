<?php
/**
 * PDODB gives no rows, and an error, when a read fails after its first row
 * (#3909).
 *
 * PDO throws for an error at the first row. For a later one, fetchAll()
 * returns the rows so far and only the statement's errorInfo() holds the
 * error. PDODB did not look, so a caller got a part of the list, with
 * ->error false.
 *
 * Usage: FOG_TEST_DSN=... php tests/pdodb-partial-read-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Db\PDODB;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP PDODB partial read DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('pdodb-partial-read-db');
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);

// Per-run name (#2532).
$database = 'fog_pdodb_partial_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
// The attributes that PDODB::_connect() sets: the rows arrive one by one.
$pdo = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]
);
$pdo->exec("CREATE DATABASE `$database`");
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});
$pdo->exec("USE `$database`");
$pdo->exec('CREATE TABLE `t` (`n` int NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO `t` VALUES (1), (2), (3)');
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingKey` varchar(255) NOT NULL PRIMARY KEY,'
    . ' `settingValue` text)'
);
FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
$db = new PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
// The log reads settings through this same object. Its queries must not
// replace the error of the read.
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

/**
 * The statement that fails when the server comes to row $n: the subquery
 * answers two rows there (1242), and is not run for the others.
 *
 * @param int $n the row
 *
 * @return string
 */
$failsAt = static function ($n) {
    return 'SELECT `t`.`n`, IF(`t`.`n` = ' . (int)$n . ', '
        . '(SELECT `x`.`n` FROM `t` `x` WHERE `x`.`n` <> `t`.`n`), 0) AS `b` '
        . 'FROM `t` ORDER BY `t`.`n`';
};
$all = static function ($sql) use ($db) {
    return $db->query($sql)->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
};

$t = new FogChecks();

// The premise, on this server: PDO itself does not throw.
$raw = $pdo->prepare($failsAt(2));
$raw->execute();
$t->check('PDO answers the first row and does not throw', 1 === count($raw->fetchAll()));
$t->check('and only the statement says so', 1242 === (int)$raw->errorInfo()[1]);
$raw = null;

$t->check('a good read gives every row', 3 === count($all('SELECT `n` FROM `t`')) && false === $db->error);
$t->check('an empty result is an empty list', [] === $all('SELECT `n` FROM `t` WHERE `n` > 9') && false === $db->error);
$all('SELECT `n` FROM `no_such_table`');
$t->check('a missing table is an error, 1146', !empty($db->error) && 1146 === (int)$db->errorCode);
$t->check(
    'and its stripped error holds nothing from sqlerror()',
    false === strpos(FOGBase::stripQueryDebug($db->error), 'Error Code')
);
// A missing table fails in prepare(), which leaves sqlerror() no statement
// to report. A duplicate key fails in execute(), so it has one.
$db->query('INSERT INTO `t` VALUES (1)');
$t->check(
    'a failed execute holds the text of sqlerror()',
    false !== strpos((string)$db->error, 'Error Code')
);
$t->check(
    'which stripping removes too',
    false === strpos(FOGBase::stripQueryDebug((string)$db->error), 'Error Code')
);

foreach ([1 => 'at its first row', 2 => 'after its first row', 3 => 'at its last row'] as $n => $when) {
    $failed = PDODB::$failedQueries;
    $rows = $all($failsAt($n));
    $t->check("a read that fails $when gives no rows", !$rows);
    $t->check('and is counted once', 1 === PDODB::$failedQueries - $failed);
    $t->check('and sets error', is_string($db->error) && '' !== $db->error);
    $t->check('and errorCode', 1242 === (int)$db->errorCode);
    $t->check('and lastErrorInfo', 1242 === (int)($db->lastErrorInfo[1] ?? 0));
    $stripped = FOGBase::stripQueryDebug((string)$db->error);
    $t->check('and error holds the debug part', false !== strpos((string)$db->error, "\nDebug: "));
    $t->check('which stripping removes, keeping the message', false !== strpos($stripped, '1242'));
    $t->check(
        'with nothing from sqlerror() or the statement',
        false === strpos($stripped, 'Error Code') && false === strpos($stripped, 'SELECT')
    );
}
// The time stamp of the log line can read the storage epoch through this same
// object, when that read is due. It must not clear the error (#4586). The read
// is made due after sqlerror(), whose own log line would take it.
$due = new class () extends PDODB {
    public function sqlerror()
    {
        $text = parent::sqlerror();
        $next = FogTestHarness::getStatic('FOGBase', '_nextRead');
        $next['storageEpoch'] = 0;
        FogTestHarness::setStatic('FOGBase', '_nextRead', $next);
        return $text;
    }
};
FogTestHarness::setStatic('FOGBase', 'DB', $due);
FogTestHarness::setStatic('DatabaseManager', 'DB', $due);
$rows = $due->query($failsAt(2))->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
$t->check('a log line that reads the storage epoch leaves no rows', !$rows);
$t->check('and keeps the error', !empty($due->error) && 1242 === (int)$due->errorCode);
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
$t->check('the next good read clears error', 3 === count($all('SELECT `n` FROM `t`')) && false === $db->error);

$db->query($failsAt(1))->fetch();
$t->check('a read of one row that fails sets error', !empty($db->error) && 1242 === (int)$db->errorCode);

$log = '';
foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
    $log .= (string)file_get_contents($file);
}
$t->check('the fault log names the failed read', false !== strpos($log, '[1242]'));

// In a transaction a failed statement throws, so the work is rolled back.
$thrown = null;
try {
    $db->transaction(static function () use ($db, $all, $failsAt) {
        $db->query('INSERT INTO `t` VALUES (4)');
        $all($failsAt(2));
    });
} catch (\PDOException $e) {
    $thrown = $e;
}
$t->check('in transaction() it throws', null !== $thrown && 1242 === (int)($thrown->errorInfo[1] ?? 0));
$t->check('and the work is rolled back', 3 === count($all('SELECT `n` FROM `t`')));

$t->finish();
