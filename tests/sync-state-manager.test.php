<?php
/**
 * SyncStateManager::record() upserts one syncStates row for each sync item or
 * snapin and target node, and moves ssLastChange only on a state change
 * (schema step 533, the Storage Sync overview).
 *
 * THE RISK. The overview shows "Copy started <ssLastChange>", and an old time
 * is how a stuck copy shows. If record() moved ssLastChange at every call, a
 * copy that never finishes would look new for ever. MySQL and MariaDB run the
 * assignments of ON DUPLICATE KEY UPDATE from left to right, so the
 * ssLastChange assignment must come BEFORE the ssState assignment: after it,
 * ssState already holds the new value, the two never differ, and ssLastChange
 * never moves at all.
 *
 * Part one needs no database: a recording PDO shows the statement, the order
 * of its assignments and the bound values. Part two runs the SQL, like
 * tests/image-integrity-db.test.php, and needs a server. With no
 * FOG_TEST_DSN it prints SKIP for part two and exits 0, which run-all.sh
 * counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/sync-state-manager.test.php
 *
 * Part two makes its own scratch database and drops it. It runs the step's
 * own statements twice, with a stand-in for nfsGroupMembers, adds the foreign
 * key from commons/schema-constraints.php, and checks:
 *  - a first record() makes one row, with ssLastChange and ssLastCheck set;
 *  - the same state again moves ssLastCheck and the message, and leaves
 *    ssLastChange where it was;
 *  - a new state moves ssLastChange, and there is still one row;
 *  - the same item on another node, and another kind with the same item id,
 *    are rows of their own;
 *  - deleting a node removes its rows;
 *  - a message above 1024 characters is cut, not refused.
 *
 * Usage: php tests/sync-state-manager.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\SyncStateManager;

require __DIR__ . '/lib/fog-test-harness.php';

/**
 * The harness's fake database, with a PDO behind link().
 */
class SyncStateLinkDb extends FogFakeDb
{
    /** @var \PDO|object The connection record() prepares on */
    public $real;

    /**
     * @return \PDO|object the connection
     */
    public function link()
    {
        return $this->real;
    }
}

/**
 * Keeps the prepared statements and the bound values.
 */
class RecordingPdo
{
    /** @var array [sql, values] for each execute() */
    public $executed = [];
    /** @var string|null The statement just prepared */
    private $_sql = null;

    /**
     * @param string $sql The statement.
     *
     * @return $this
     */
    public function prepare($sql)
    {
        $this->_sql = $sql;
        return $this;
    }

    /**
     * @param array $values The bound values.
     *
     * @return bool
     */
    public function execute($values)
    {
        $this->executed[] = [$this->_sql, $values];
        return true;
    }

    /**
     * @return int The rows the write changed.
     */
    public function rowCount()
    {
        return 1;
    }
}

FogTestHarness::boot('sync-state-manager');
$t = new FogChecks();

// ---------------------------------------------------------------------------
// Part one: the statement.
// ---------------------------------------------------------------------------
$rec = new RecordingPdo();
$fake = new SyncStateLinkDb();
$fake->real = $rec;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$manager = new SyncStateManager();
$manager->record('syncpath', 7, 2, 'copying', 'a reason');
$manager->record('snapin', 3, 5, 'insync');
$manager->record('syncpath', 7, 2, 'failed', str_repeat('é', 1100));
list($sql, $values) = $rec->executed[0];
$t->check(
    'record() sends one INSERT ... ON DUPLICATE KEY UPDATE on the syncStates table',
    1 === substr_count($sql, 'INSERT INTO `syncStates`')
        && 1 === substr_count($sql, 'ON DUPLICATE KEY UPDATE')
);
$t->check(
    'the values are bound, in the order of the columns: kind, item, node, state, message',
    ['syncpath', 7, 2, 'copying', 'a reason'] === $values
        && ['snapin', 3, 5, 'insync', ''] === $rec->executed[1][1]
);
$last = strpos($sql, '`ssLastChange` = IF(`ssState` <> VALUES(`ssState`)');
$state = strpos($sql, '`ssState` = VALUES(`ssState`)');
$t->check(
    'the ssLastChange assignment comes BEFORE the ssState assignment (MySQL runs them left to right)',
    false !== $last && false !== $state && $last < $state
);
$t->check(
    'ssLastCheck is set to NOW() at every call, and ssLastChange only inside the IF',
    false !== strpos($sql, '`ssLastCheck` = NOW()')
        && 1 === preg_match(
            '/`ssLastChange` = IF\(`ssState` <> VALUES\(`ssState`\), NOW\(\), `ssLastChange`\)/',
            $sql
        )
);
$t->check(
    'a message above 1024 characters is cut to 1024 before it is bound',
    1024 === mb_strlen($rec->executed[2][1][4])
);

$before = count($rec->executed);
$refused = [];
foreach ([['bogus', 'insync'], ['syncpath', 'bogus']] as $pair) {
    try {
        $manager->record($pair[0], 1, 1, $pair[1]);
        $refused[] = false;
    } catch (\InvalidArgumentException $e) {
        $refused[] = true;
    }
}
$t->check(
    'an unknown kind and an unknown state are refused, and no statement runs',
    [true, true] === $refused && count($rec->executed) === $before
);

// ---------------------------------------------------------------------------
// Part two: the SQL, against a server.
// ---------------------------------------------------------------------------
$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the syncStates SQL is not run\n";
    $t->finish();
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_syncstates_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]
);
// Strict mode, as a FOG server runs it: a message above the column refuses.
$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

// The parent, with the id type of the manifest and the column the step goes after.
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` (`ngmID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngmImagingBudget` int(11) NOT NULL DEFAULT 0, PRIMARY KEY (`ngmID`)) ENGINE=InnoDB'
);
$pdo->exec('INSERT INTO `nfsGroupMembers` () VALUES (), ()');

/**
 * The PDODB chain query()->fetch()->get($key), over a real connection, for
 * the closure of the step.
 */
class SyncStateStepDb
{
    /** @var \PDO */
    public $real;
    /** @var \PDOStatement|false */
    private $_st = false;

    /**
     * @param string $sql The statement.
     *
     * @return $this
     */
    public function query($sql)
    {
        $this->_st = $this->real->query($sql);
        return $this;
    }

    /**
     * @return $this
     */
    public function fetch()
    {
        return $this;
    }

    /**
     * @param string $key The column.
     *
     * @return mixed
     */
    public function get($key)
    {
        $row = $this->_st ? $this->_st->fetch(\PDO::FETCH_ASSOC) : false;
        return is_array($row) ? $row[$key] : null;
    }
}

$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 533\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 533 not found in schema.php\n");
    exit(1);
}
$step = eval('return ' . $m[1] . ';');
$stepDb = new SyncStateStepDb();
$stepDb->real = $pdo;
$ran = true;
try {
    // Twice: the step is safe to run again.
    for ($round = 0; $round < 2; $round++) {
        foreach ($step as $item) {
            if (is_string($item)) {
                $pdo->exec($item);
                continue;
            }
            FogTestHarness::setStatic('FOGBase', 'DB', $stepDb);
            \Closure::bind($item, null, \FOG\Base\FOGBase::class)();
            FogTestHarness::setStatic('FOGBase', 'DB', $fake);
        }
    }
} catch (\Throwable $e) {
    $ran = false;
    fwrite(STDERR, 'step 533: ' . $e->getMessage() . "\n");
}
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
$t->check('step 533 runs twice without error', $ran);

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$cols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'syncStates' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$t->check(
    'the table has the manifest columns, in order',
    array_keys($manifest['tables']['syncStates']['columns']) === array_column($cols, 'COLUMN_NAME')
);
$t->check(
    'the table has the unique key on (ssKind, ssItemID, ssNodeID)',
    ['ssKind', 'ssItemID', 'ssNodeID'] === array_column(
        $pdo->query(
            "SELECT `COLUMN_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = '$dbName' "
            . "AND `TABLE_NAME` = 'syncStates' AND `INDEX_NAME` = 'ssKindItemNode' ORDER BY `SEQ_IN_INDEX`"
        )->fetchAll(),
        'COLUMN_NAME'
    )
);
$nodeCols = $pdo->query(
    "SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE` FROM `information_schema`.`COLUMNS` WHERE "
    . "`TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'nfsGroupMembers' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$t->check(
    'nfsGroupMembers gains ngmSyncCycleStart and ngmSyncCycleEnd, nullable datetimes, after ngmImagingBudget, once each',
    ['ngmID', 'ngmImagingBudget', 'ngmSyncCycleStart', 'ngmSyncCycleEnd'] === array_column($nodeCols, 'COLUMN_NAME')
        && 'datetime' === $nodeCols[2]['COLUMN_TYPE'] && 'YES' === $nodeCols[2]['IS_NULLABLE']
        && 'datetime' === $nodeCols[3]['COLUMN_TYPE'] && 'YES' === $nodeCols[3]['IS_NULLABLE']
);

// The foreign key, as the reconciler adds it from the map.
$pdo->exec(
    'ALTER TABLE `syncStates` ADD CONSTRAINT `fk_syncStates_ssNodeID` FOREIGN KEY (`ssNodeID`) '
    . 'REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE'
);

$fake->real = $pdo;
$manager = new SyncStateManager();
$one = function ($kind, $item, $node) use ($pdo) {
    $st = $pdo->prepare(
        'SELECT * FROM `syncStates` WHERE `ssKind` = ? AND `ssItemID` = ? AND `ssNodeID` = ?'
    );
    $st->execute([$kind, $item, $node]);
    return $st->fetchAll();
};

$manager->record('syncpath', 7, 1, 'copying');
$rows = $one('syncpath', 7, 1);
$t->check(
    'a first record() makes one row, with ssLastChange and ssLastCheck set',
    1 === count($rows)
        && 'copying' === $rows[0]['ssState']
        && '' === $rows[0]['ssMessage']
        && null !== $rows[0]['ssLastChange']
        && null !== $rows[0]['ssLastCheck']
);

// Age both times, so a later NOW() is told from the first.
$pdo->exec("UPDATE `syncStates` SET `ssLastChange` = '2020-01-01 00:00:00', `ssLastCheck` = '2020-01-01 00:00:00'");
$manager->record('syncpath', 7, 1, 'copying', 'still going');
$rows = $one('syncpath', 7, 1);
$t->check(
    'the same state again moves ssLastCheck and the message, and leaves ssLastChange where it was',
    1 === count($rows)
        && '2020-01-01 00:00:00' === $rows[0]['ssLastChange']
        && '2020-01-01 00:00:00' !== $rows[0]['ssLastCheck']
        && 'still going' === $rows[0]['ssMessage']
);

$manager->record('syncpath', 7, 1, 'insync');
$rows = $one('syncpath', 7, 1);
$t->check(
    'a new state moves ssLastChange, and there is still one row',
    1 === count($rows)
        && 'insync' === $rows[0]['ssState']
        && '2020-01-01 00:00:00' !== $rows[0]['ssLastChange']
        && '' === $rows[0]['ssMessage']
);

$manager->record('syncpath', 7, 2, 'offline');
$manager->record('snapin', 7, 1, 'refused', 'a reason');
$t->check(
    'another node, and another kind with the same item id, are rows of their own',
    3 === (int)$pdo->query('SELECT COUNT(*) FROM `syncStates`')->fetchColumn()
        && 'insync' === $one('syncpath', 7, 1)[0]['ssState']
        && 'offline' === $one('syncpath', 7, 2)[0]['ssState']
        && 'refused' === $one('snapin', 7, 1)[0]['ssState']
);

$manager->record('syncpath', 7, 2, 'failed', str_repeat('x', 1500));
$t->check(
    'a message above 1024 characters is cut, not refused, in strict mode',
    1024 === strlen($one('syncpath', 7, 2)[0]['ssMessage'])
        && 'failed' === $one('syncpath', 7, 2)[0]['ssState']
);

$t->check(
    'stored() reads the state of one item on one node, null without a row',
    'insync' === $manager->stored('syncpath', 7, 1)
        && 'refused' === $manager->stored('snapin', 7, 1)
        && null === $manager->stored('snapin', 7, 2)
);

$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$t->check(
    'deleting a node removes its rows, and only its rows',
    [] === $one('syncpath', 7, 1)
        && [] === $one('snapin', 7, 1)
        && 1 === count($one('syncpath', 7, 2))
);

$t->finish();
