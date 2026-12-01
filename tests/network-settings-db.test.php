<?php
/**
 * NetworkSettingsRequestManager against a real database: the schema step runs
 * (twice), a new request supersedes the pending one in one transaction, and
 * the page's reads return what was stored.
 *
 * #2267 phase 3. A fake database answers the SQL the manager sends and so
 * cannot say whether that SQL is valid or atomic. This one runs it. Like
 * tests/network-leases-db.test.php it needs a server, and with no
 * FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-settings-db.test.php
 *
 * It makes its own scratch database and drops it. Only the tables the
 * manager reads are made: networkSettingsRequests from the schema step
 * itself, and a minimal users.
 *
 * Usage: php tests/network-settings-db.test.php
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

use FOG\Managers\NetworkSettingsRequestManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network settings request SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netsettings_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
// A transaction a defect leaves open would hold a metadata lock and hang the
// DROP below, so the test would never report it. Fail fast instead.
$admin->exec('SET SESSION lock_wait_timeout = 5');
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

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkDb extends FogFakeDb
{
    /** @var \PDO */
    public $real;

    /**
     * @return \PDO the real connection
     */
    public function link()
    {
        return $this->real;
    }
}

FogTestHarness::boot('network-settings-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
// The manager's own SELECTs go through query()/fetch()/get(); answer them
// from the real connection. Anything else (the hook event lookup) falls
// through to the fake.
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkSettingsRequests')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 489\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 489 not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[1] . ';');
$pdo->exec(
    'CREATE TABLE `users` (`uId` int(11) NOT NULL AUTO_INCREMENT, '
    . '`uName` varchar(255) DEFAULT NULL, PRIMARY KEY (`uId`))'
);
$pdo->exec("INSERT INTO `users` (`uId`,`uName`) VALUES (7,'alice'),(8,'bob')");
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$ran = true;
// Run twice: the step must be safe to run again.
try {
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
} catch (\Throwable $e) {
    $ran = false;
}
$t->check('the step runs a second time without error', $ran);

$cols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkSettingsRequests' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the table has the seven columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkSettingsRequests']['columns']) === array_keys($byName)
    && 7 === count($cols)
);
$t->check(
    'no column is an ENUM, state is varchar(16), the requester and the done time are nullable',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'varchar(16)' === $byName['nsrState']['COLUMN_TYPE']
    && 'YES' === $byName['nsrRequestedBy']['IS_NULLABLE']
    && 'YES' === $byName['nsrDoneAt']['IS_NULLABLE']
    && 'NO' === $byName['nsrPayload']['IS_NULLABLE']
    && 'varchar(1024)' === $byName['nsrMessage']['COLUMN_TYPE']
);
$idx = $pdo->query(
    'SELECT `INDEX_NAME`,`COLUMN_NAME` FROM `information_schema`.`STATISTICS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkSettingsRequests' ORDER BY 1"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'the table is indexed on nsrState and nsrRequestedBy',
    'nsrState' === ($idx['nsrState'] ?? '') && 'nsrRequestedBy' === ($idx['nsrRequestedBy'] ?? '')
);

$mgr = new NetworkSettingsRequestManager();
$state = function ($id) use ($pdo) {
    return $pdo->query('SELECT `nsrState` FROM `networkSettingsRequests` WHERE `nsrID` = ' . (int)$id)->fetchColumn();
};
$pending = function () use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `networkSettingsRequests` WHERE `nsrState` = 'pending'")->fetchColumn();
};
$t->check('before any request: no active one, no history', null === $mgr->active() && [] === $mgr->history());

// ---- A request is stored ----------------------------------------------
$v1 = ['DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.200'];
$id1 = $mgr->submit($v1, 7, '2026-11-30 12:00:00');
$row = $pdo->query('SELECT * FROM `networkSettingsRequests` WHERE `nsrID` = ' . $id1)->fetch();
$t->check(
    'the first request is stored pending, with the JSON payload, the requester and no message or done time',
    1 === $id1 && 'pending' === $row['nsrState'] && json_encode($v1) === $row['nsrPayload']
    && 7 === (int)$row['nsrRequestedBy'] && '2026-11-30 12:00:00' === $row['nsrRequestedAt']
    && '' === $row['nsrMessage'] && null === $row['nsrDoneAt']
);
$act = $mgr->active();
$t->check(
    'active() returns it, decoded, with the name of the account',
    null !== $act && $id1 === $act['id'] && $v1 === $act['payload'] && 'alice' === $act['by']
    && 'pending' === $act['state'] && null === $act['doneAt'] && 7 === $act['requestedBy']
);

// ---- A newer request supersedes the pending one ------------------------
$v2 = ['DHCP_range_start' => '192.0.2.50', 'DHCP_range_end' => '192.0.2.99'];
$id2 = $mgr->submit($v2, 8, '2026-11-30 12:05:00');
$old = $pdo->query('SELECT `nsrState`,`nsrDoneAt` FROM `networkSettingsRequests` WHERE `nsrID` = ' . $id1)->fetch();
$t->check(
    'a second request supersedes the first, with a done time, and is pending itself',
    'superseded' === $old['nsrState'] && '2026-11-30 12:05:00' === $old['nsrDoneAt']
    && 'pending' === $state($id2) && 1 === $pending()
);
$t->check('active() is now the newer request, by the other account', $id2 === $mgr->active()['id'] && 'bob' === $mgr->active()['by']);

// ---- It is one transaction: a failed insert leaves the old pending row ----
// The supersede UPDATE must succeed and the INSERT must fail, so that only a
// transaction can put the old row back. A user id past int(11) fails the
// INSERT alone, under a strict mode.
$pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
$threw = false;
try {
    $mgr->submit(['DHCP_router' => '192.0.2.1'], 99999999999, '2026-11-30 12:06:00');
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('an insert that fails throws', $threw);
$t->check(
    'and rolls the supersede back: the earlier request is still the one pending request, with no done time',
    'pending' === $state($id2) && 1 === $pending()
    && null === $pdo->query('SELECT `nsrDoneAt` FROM `networkSettingsRequests` WHERE `nsrID` = ' . $id2)->fetchColumn()
    && !$pdo->inTransaction()
);
$pdo->exec("SET SESSION sql_mode=''");

// ---- An applying request is left alone ----------------------------------
$pdo->exec("UPDATE `networkSettingsRequests` SET `nsrState` = 'applying' WHERE `nsrID` = " . $id2);
$v3 = ['DHCP_router' => '192.0.2.1'];
$id3 = $mgr->submit($v3, 0, '2026-11-30 12:10:00');
$t->check(
    'a request that is applying is not superseded; the new one is pending',
    'applying' === $state($id2) && 'pending' === $state($id3)
);
$row = $pdo->query('SELECT `nsrRequestedBy` FROM `networkSettingsRequests` WHERE `nsrID` = ' . $id3)->fetch();
$t->check('no acting user is stored as NULL, not 0', null === $row['nsrRequestedBy']);
$act = $mgr->active();
$t->check('active() is the newest of the pending and applying ones, and no account shows as empty', $id3 === $act['id'] && '' === $act['by'] && 0 === $act['requestedBy']);

// ---- Payload is JSON, and a damaged one reads as empty -----------------
$pdo->exec("UPDATE `networkSettingsRequests` SET `nsrPayload` = 'not json' WHERE `nsrID` = " . $id1);
$hist = $mgr->history();
$t->check('a payload that is not JSON reads as an empty array, it does not break the page', [] === array_column($hist, 'payload', 'id')[$id1]);

// ---- applied, history, the cap ---------------------------------------------
$pdo->exec("UPDATE `networkSettingsRequests` SET `nsrState` = 'applied', `nsrMessage` = 'ok', `nsrDoneAt` = '2026-11-30 12:11:00' WHERE `nsrID` = " . $id2);
for ($i = 0; $i < 25; $i++) {
    $mgr->submit(['DHCP_router' => '192.0.2.' . (10 + $i)], 7, '2026-11-30 13:00:' . sprintf('%02d', $i));
}
$hist = $mgr->history();
$ids = array_column($hist, 'id');
$t->check(
    'history() returns the 20 newest, newest first',
    20 === count($hist) && $ids === array_reverse(range($ids[19], $ids[0]))
    && (int)$pdo->query('SELECT MAX(`nsrID`) FROM `networkSettingsRequests`')->fetchColumn() === $ids[0]
);
$t->check(
    'and 1 request of the 28 is pending, as 25 supersede one another',
    1 === $pending() && 28 === (int)$pdo->query('SELECT COUNT(*) FROM `networkSettingsRequests`')->fetchColumn()
);
$t->check('history(3) returns three', 3 === count($mgr->history(3)));

// ---- The daemon's half: pending(), claim(), finish() (phase 3c) -----------
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkSettingsRequests` WHERE `nsrID` = ' . (int)$id)->fetch();
};
$newest = (int)$pdo->query('SELECT MAX(`nsrID`) FROM `networkSettingsRequests`')->fetchColumn();
$p = $mgr->pending();
$t->check(
    'pending() is the one pending request, decoded',
    null !== $p && $newest === $p['id'] && 'pending' === $p['state'] && ['DHCP_router' => '192.0.2.34'] === $p['payload']
);
// Two pending rows can only come from a writer that skips submit(); the daemon
// takes the newest.
$pdo->exec(
    "INSERT INTO `networkSettingsRequests` (`nsrPayload`,`nsrRequestedAt`,`nsrState`)"
    . " VALUES ('{\"a\":\"1\"}','2026-11-30 14:00:00','pending'),('{\"a\":\"2\"}','2026-11-30 14:00:01','pending')"
);
$both = $mgr->pending();
$t->check('pending() takes the newest of two pending rows', ['a' => '2'] === $both['payload'] && $both['id'] > $newest + 1);
$pdo->exec("UPDATE `networkSettingsRequests` SET `nsrState` = 'superseded' WHERE `nsrID` > " . $newest);
$t->check('claim(): a pending request is taken, and is applying', true === $mgr->claim($newest) && 'applying' === $state($newest));
$t->check('claim(): a second claim of the same request takes nothing', false === $mgr->claim($newest) && 'applying' === $state($newest));
$t->check('claim(): a request that is not pending, or not there, takes nothing', false === $mgr->claim($id2) && false === $mgr->claim(999999));
$t->check('pending() is null when none is pending', null === $mgr->pending());

// A request replaced between the read and the claim is not taken.
$idA = $mgr->submit(['DHCP_router' => '192.0.2.71'], 7, '2026-11-30 14:10:00');
$seen = $mgr->pending();
$idB = $mgr->submit(['DHCP_router' => '192.0.2.72'], 7, '2026-11-30 14:10:05');
$t->check(
    'claim(): a request that was superseded after it was read is skipped, and stays superseded',
    $idA === $seen['id'] && false === $mgr->claim($idA) && 'superseded' === $state($idA)
);
$t->check('and the newer one is taken', true === $mgr->claim($idB) && 'applying' === $state($idB));

$t->check(
    'finish(): applying -> applied, with the message and a done time',
    true === $mgr->finish($idB, 'applied', 'The settings were applied.', '2026-11-30 14:11:00')
    && 'applied' === $state($idB) && 'The settings were applied.' === $row($idB)['nsrMessage']
    && '2026-11-30 14:11:00' === $row($idB)['nsrDoneAt']
);
$t->check(
    'finish(): a request that is finished is not rewritten',
    false === $mgr->finish($idB, 'failed', 'later', '2026-11-30 14:12:00')
    && 'applied' === $state($idB) && 'The settings were applied.' === $row($idB)['nsrMessage']
    && '2026-11-30 14:11:00' === $row($idB)['nsrDoneAt']
);
$idC = $mgr->submit(['DHCP_router' => '192.0.2.73'], 7, '2026-11-30 14:13:00');
$t->check(
    'finish(): a request that was never claimed is not finished',
    false === $mgr->finish($idC, 'applied', 'no', '2026-11-30 14:14:00') && 'pending' === $state($idC)
    && null === $row($idC)['nsrDoneAt']
);
$mgr->claim($idC);
$thrown = false;
try {
    $mgr->finish($idC, 'superseded', 'no');
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
$t->check('finish(): only applied or failed is a way to end, and a bad state changes nothing', $thrown && 'applying' === $state($idC));
// Strict, so the database refuses a message that is too long instead of
// cutting it. The cut has to be the manager's.
$pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
try {
    $mgr->finish($idC, 'failed', str_repeat('a', 2000), '2026-11-30 14:15:00');
} catch (\Throwable $e) {
    // The check below reports it: the request is still applying.
}
$pdo->exec("SET SESSION sql_mode=''");
$t->check(
    'finish(): a message is cut to the 1024 characters of the column, and the state is failed',
    'failed' === $state($idC) && 1024 === strlen($row($idC)['nsrMessage'])
);
// A run killed mid-apply leaves its request applying. On its first pass the
// service closes every such request as failed; nothing else is touched.
$idD = $mgr->submit(['DHCP_range_start' => '192.0.2.70'], 1, '2026-11-30 14:20:00');
$mgr->claim($idD);
$idE = $mgr->submit(['DHCP_range_start' => '192.0.2.80'], 1, '2026-11-30 14:21:00');
$applying = (int)$pdo->query(
    "SELECT COUNT(*) FROM `networkSettingsRequests` WHERE `nsrState` = 'applying'"
)->fetchColumn();
$marked = $mgr->failInterrupted('2026-11-30 14:22:00');
$t->check(
    'failInterrupted(): every applying request is marked failed with a reason; a pending one is left alone',
    $applying >= 1 && $applying === $marked
    && 'failed' === $state($idD) && 'pending' === $state($idE)
    && false !== strpos((string)$row($idD)['nsrMessage'], 'stopped while it applied')
    && '2026-11-30 14:22:00' === $row($idD)['nsrDoneAt']
);
$t->check('failInterrupted(): a second call finds nothing', 0 === $mgr->failInterrupted());

$t->finish();
