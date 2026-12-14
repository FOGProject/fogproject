<?php
/**
 * A snapin download that cannot open its file marks nothing (#2793).
 *
 * Snapins::stream() was split into openStream() (node, connect, fopen),
 * the marking of the task, job and host task, and emit() (headers and bytes).
 * The order is the behavior: the marking comes AFTER the file opens, so a
 * failed open leaves the task, the job and the host task as they were and the
 * agent can ask again. Marking first would show a task "in progress" that
 * never started.
 *
 * Drives the real GET /agent/v1/payload/snapin/{taskID} entry,
 * Snapins::payload(), on a real server, with a queued snapin task, job and
 * host task, twice: with no storage group for the snapin, and with a node
 * whose FTP port refuses the connection. Each answers 503 and every row is
 * byte for byte what it was.
 *
 * This is a regression pin: the order was already right when the test was
 * written. It is a gate only because moving the marking before openStream()
 * turns it red.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_streamorder_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-stream-order-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin stream order DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/software-snapin-fixture.php';

use FOG\Agent\Snapins;
use FOG\Items\Host;

FogTestHarness::boot('snapin-stream-order-db');
FogTestHarness::fakeDb();
// FOGFTP::connect() raises a notice when the node refuses: the case under test.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE);

list($admin, $pdo, $db) = swSnapinFixture('streamorder');
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGFTP', new \FOG\Net\FOGFTP());
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());

$t = new FogChecks();

foreach ([1 => 'Queued', 2 => 'Check-In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'h1')");
$pdo->exec("INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES (5, 'payload', 'p.zip', 1)");
// A queued deploy-less snapin tasking: task type 12 is "all snapins".
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID, taskMAC)'
    . " VALUES (100, 'snapins', 1, 12, 1, 'aa:bb:cc:dd:ee:ff')"
);
$pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (7, 1, 1)');
$pdo->exec(
    'INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID, stSequence)'
    . ' VALUES (9, 7, 1, 5, 1)'
);

/**
 * Everything the marking would change, as one comparable value.
 *
 * @return array
 */
$rows = function () use ($pdo) {
    return [
        $pdo->query('SELECT * FROM tasks')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM snapinJobs')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM snapinTasks')->fetchAll(\PDO::FETCH_ASSOC),
    ];
};
$fetch = function () {
    try {
        Snapins::payload(new Host(1), 9);
    } catch (\Throwable $e) {
        return [get_class($e), $e->getCode(), $e->getMessage()];
    }
    return null;
};

$before = $rows();
$t->check(
    'premise: the task, job and host task are queued',
    1 === (int)$before[0][0]['taskStateID']
    && 1 === (int)$before[1][0]['sjStateID']
    && 1 === (int)$before[2][0]['stState']
);

// 1. No storage group for the snapin: openStream() fails at the node.
$err = $fetch();
$t->check(
    'stream: no storage group answers 503',
    null !== $err && \RuntimeException::class === $err[0] && 503 === $err[1]
);
$t->check('stream: and marks no task, job or host task', $before === $rows());

// 2. A node that refuses the FTP connection: openStream() fails at connect.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec(
    'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmIsMasterNode, ngmGroupID,'
    . ' ngmRootPath, ngmFTPPath, ngmSnapinPath, ngmIsEnabled, ngmHostname, ngmUser,'
    . " ngmPass, ngmFtpPort) VALUES (1, 'node', '1', 1, '/images', '/images', '/snapins',"
    . " '1', '127.0.0.1', 'u', 'p', 1)"
);
$pdo->exec(
    'INSERT INTO snapinGroupAssoc (sgaSnapinID, sgaStorageGroupID, sgaPrimary) VALUES (5, 1, 1)'
);
$err = $fetch();
$t->check(
    'stream: a node that refuses the connection answers 503',
    null !== $err && \RuntimeException::class === $err[0] && 503 === $err[1]
    && 'cannot connect to the storage node' === $err[2]
);
$t->check('stream: and marks no task, job or host task', $before === $rows());

// 3. Someone else's task is still a 404, with nothing marked.
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (2, 'h2')");
try {
    Snapins::payload(new Host(2), 9);
    $err = null;
} catch (\RuntimeException $e) {
    $err = $e->getCode();
}
$t->check('stream: a task of another host is a 404', 404 === $err);
$t->check('stream: and marks nothing', $before === $rows());

$t->finish();
