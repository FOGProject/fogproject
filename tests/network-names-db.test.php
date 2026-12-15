<?php
/**
 * NetworkNameRequestManager against a real database: schema step 503 runs
 * (twice), one request is open at a time, and the states move only the ways the
 * page and the daemon may move them.
 *
 * #2313, DNS change 2. A fake database cannot say whether a conditional UPDATE
 * changes a row or whether the open check refuses a second request, so this one
 * runs the SQL. Like tests/network-vlans-db.test.php it needs a server, and with
 * no FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-names-db.test.php
 *
 * It makes its own scratch database and drops it. Only the tables the step
 * touches are made, from the schema step itself.
 *
 * Usage: php tests/network-names-db.test.php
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

use FOG\Managers\NetworkNameRequestManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the server name request SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netnames_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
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
        // UNBUFFERED, as PDODB's own link is (PDODB.php:141). A statement left
        // open then breaks the next query, as it does on a real server. The
        // PHP default (buffered) hid exactly that in submit().
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkNamesDb extends FogFakeDb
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

FogTestHarness::boot('network-names-db');
$fake = new RealLinkNamesDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkNameRequests')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The reads join users for the name of the administrator.
$pdo->exec('CREATE TABLE `users` (`uId` int(11) NOT NULL AUTO_INCREMENT, `uName` varchar(40) NOT NULL, PRIMARY KEY (`uId`))');
$pdo->exec("INSERT INTO `users` (`uId`,`uName`) VALUES (7,'alice')");

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 503\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 503 not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[1] . ';');
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$ran = true;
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
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkNameRequests' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the table has the columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkNameRequests']['columns']) === array_keys($byName) && 8 === count($cols)
);
$t->check(
    'no ENUM; the author and the done time are nullable; the state starts pending and the action add',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'YES' === $byName['nnrRequestedBy']['IS_NULLABLE'] && 'YES' === $byName['nnrDoneAt']['IS_NULLABLE']
    // MariaDB reports a string default quoted ('pending'); MySQL reports it bare (pending).
    && 'pending' === trim($byName['nnrState']['COLUMN_DEFAULT'], "'") && 'add' === trim($byName['nnrAction']['COLUMN_DEFAULT'], "'")
    && 'varchar(253)' === $byName['nnrName']['COLUMN_TYPE']
);

$mgr = new NetworkNameRequestManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkNameRequests` WHERE `nnrID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkNameRequests`')->fetchColumn();
};

// ---- submit ---------------------------------------------------------------------------------
$t->check('nothing is open on an empty table', null === $mgr->active() && null === $mgr->pending());
$id1 = $mgr->submit('add', 'a.example.com', 7, '2026-12-02 10:00:00');
$r = $row($id1);
$t->check(
    'submit(): stored pending, with the action, the name, the author and the time',
    $id1 > 0 && 'add' === $r['nnrAction'] && 'a.example.com' === $r['nnrName'] && 'pending' === $r['nnrState']
    && 7 === (int)$r['nnrRequestedBy'] && '2026-12-02 10:00:00' === $r['nnrRequestedAt']
    && '' === $r['nnrMessage'] && null === $r['nnrDoneAt']
);
$t->check('submit(): a second request is refused while one is pending, and no row is added', 0 === $mgr->submit('add', 'b.example.com', 7) && 1 === $count());
$a = $mgr->active();
$t->check(
    'active() and pending() give the open request, with the name of the administrator',
    $id1 === $a['id'] && 'alice' === $a['by'] && 'pending' === $a['state'] && $a === $mgr->pending() && null === $a['doneAt']
);

// ---- claim ----------------------------------------------------------------------------------------
$t->check('claim(): takes the pending request once', true === $mgr->claim($id1) && 'applying' === $row($id1)['nnrState']);
$t->check('claim(): a second claim changes no row', false === $mgr->claim($id1));
$t->check('claim(): an id that is not there changes no row', false === $mgr->claim(99999));
$t->check('submit(): a second request is refused while one is applying', 0 === $mgr->submit('add', 'b.example.com', 7) && 1 === $count());
$t->check('active() still gives it, and pending() no longer does', 'applying' === $mgr->active()['state'] && null === $mgr->pending());

// ---- finish ---------------------------------------------------------------------------------------
$t->check('finish(): a bad state is an error', (function () use ($mgr, $id1) {
    try {
        $mgr->finish($id1, 'pending', 'x');
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
})());
$t->check('finish(): ends the applying request with a message and a done time', true === $mgr->finish($id1, 'applied', 'ok', '2026-12-02 10:01:00') && 'applied' === $row($id1)['nnrState'] && 'ok' === $row($id1)['nnrMessage'] && '2026-12-02 10:01:00' === $row($id1)['nnrDoneAt']);
$t->check('finish(): a finished request is never rewritten', false === $mgr->finish($id1, 'failed', 'later') && 'applied' === $row($id1)['nnrState'] && 'ok' === $row($id1)['nnrMessage']);
$t->check('a finished request is no longer open, so a new one is stored', null === $mgr->active());
$id2 = $mgr->submit('remove', 'a.example.com', 0, '2026-12-02 10:02:00');
$t->check('submit(): after the first finished, a second is stored, and no author is NULL', $id2 > $id1 && null === $row($id2)['nnrRequestedBy'] && 'remove' === $row($id2)['nnrAction']);
$t->check('a request whose account is gone reads with an empty name', '' === $mgr->active()['by']);
$mgr->claim($id2);
$long = str_repeat('x', 5000);
$mgr->finish($id2, 'failed', $long);
$t->check('finish(): a message is cut to the column, 1024 characters', 1024 === strlen($row($id2)['nnrMessage']));

// ---- failInterrupted ----------------------------------------------------------------------------------
$id3 = $mgr->submit('add', 'c.example.com', 7, '2026-12-02 10:03:00');
$mgr->claim($id3);
$t->check('failInterrupted(): marks an applying request failed, once', 1 === $mgr->failInterrupted('2026-12-02 10:04:00') && 'failed' === $row($id3)['nnrState'] && 0 === $mgr->failInterrupted());
$t->check('failInterrupted(): the message says the service stopped', false !== strpos($row($id3)['nnrMessage'], 'service stopped'));
$id4 = $mgr->submit('add', 'd.example.com', 7, '2026-12-02 10:05:00');
$t->check('failInterrupted(): does not touch a pending request', 0 === $mgr->failInterrupted() && 'pending' === $row($id4)['nnrState']);
$t->check('finish(): only an applying request ends; a pending one does not', false === $mgr->finish($id4, 'applied', 'x') && 'pending' === $row($id4)['nnrState']);

// ---- the actions ----------------------------------------------------------------------------------------
$t->check('submit(): an action that is not add or remove is an error and stores nothing', (function () use ($mgr, $count) {
    $n = $count();
    try {
        $mgr->submit('toggle', 'e.example.com', 7);
    } catch (\InvalidArgumentException $e) {
        return $n === $count();
    }
    return false;
})());

// ---- history ----------------------------------------------------------------------------------------------
$h = $mgr->history();
$t->check('history(): newest first', [$id4, $id3, $id2, $id1] === array_column($h, 'id'));
$t->check('history(): the limit is honored', 2 === count($mgr->history(2)));

$t->finish();
