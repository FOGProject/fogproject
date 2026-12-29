<?php
/**
 * NetworkReservationManager against a real database: the schema step runs
 * (twice), the unique keys refuse a duplicate, and a duplicate never
 * overwrites another row.
 *
 * #2267 phase 4b. A fake database cannot say whether a unique key refuses a
 * write, so this one runs the SQL. Like tests/network-settings-db.test.php it
 * needs a server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-reservations-db.test.php
 *
 * It makes its own scratch database and drops it. Only the tables the
 * manager reads are made: networkReservations from the schema step itself,
 * and hosts and hostMAC from the schema manifest.
 *
 * Usage: php tests/network-reservations-db.test.php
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

use FOG\Managers\NetworkReservationManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network reservation SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netres_' . getmypid();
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

FogTestHarness::boot('network-reservations-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkReservations')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// An administrator ('*'), so no site scope narrows the host match.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 490\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 490 not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[1] . ';');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hosts']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostMAC']['create']));
$pdo->exec("INSERT INTO `hosts` (`hostID`,`hostName`) VALUES (4,'labpc04')");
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
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkReservations' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$t->check(
    'the table has the columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkReservations']['columns']) === array_keys($byName) && 12 === count($cols)
);
$t->check(
    'no ENUM; the client is varchar(390); the host and the author are nullable',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'varchar(390)' === $byName['nrClient']['COLUMN_TYPE']
    && 'YES' === $byName['nrHostID']['IS_NULLABLE'] && 'YES' === $byName['nrCreatedBy']['IS_NULLABLE']
);
$keys = $pdo->query(
    'SELECT `INDEX_NAME`,`NON_UNIQUE`,GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `c`'
    . ' FROM `information_schema`.`STATISTICS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkReservations' GROUP BY `INDEX_NAME`,`NON_UNIQUE`"
)->fetchAll();
$keyMap = [];
foreach ($keys as $k) {
    $keyMap[$k['INDEX_NAME']] = [(int)$k['NON_UNIQUE'], $k['c']];
}
$t->check(
    'unique on (family, client) and on (family, address), and plain keys on the host and the author',
    [0, 'nrFamily,nrClient'] === ($keyMap['nrClient'] ?? null)
    && [0, 'nrFamily,nrAddress'] === ($keyMap['nrAddress'] ?? null)
    && [1, 'nrHostID'] === ($keyMap['nrHostID'] ?? null) && [1, 'nrCreatedBy'] === ($keyMap['nrCreatedBy'] ?? null)
);

$mgr = new NetworkReservationManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkReservations` WHERE `nrID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkReservations`')->fetchColumn();
};
$v1 = ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => 'pc-1'];
$v2 = ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.51', 'hostname' => ''];

// ---- add -------------------------------------------------------------------
$id1 = $mgr->add($v1, 4, 7, '2026-12-01 10:00:00');
$r = $row($id1);
$t->check(
    'add(): stored enabled and pending, with the host, the author and the time',
    'v4' === $r['nrFamily'] && 'aa:bb:cc:dd:ee:01' === $r['nrClient'] && '192.0.2.50' === $r['nrAddress']
    && 'pc-1' === $r['nrHostname'] && 4 === (int)$r['nrHostID'] && 7 === (int)$r['nrCreatedBy']
    && 1 === (int)$r['nrEnabled'] && 'pending' === $r['nrState'] && '' === $r['nrMessage']
    && '2026-12-01 10:00:00' === $r['nrCreatedAt'] && null === $r['nrUpdatedAt']
);
$id2 = $mgr->add($v2, 0, 0, '2026-12-01 10:01:00');
$r = $row($id2);
$t->check('add(): no host and no author are stored as NULL', null === $r['nrHostID'] && null === $r['nrCreatedBy']);

// ---- a duplicate is an error, and overwrites nothing --------------------------------
$before = $row($id1);
$threw = '';
try {
    $mgr->add(['address' => '192.0.2.99', 'hostname' => 'other'] + $v1, 0, 1);
} catch (\Throwable $e) {
    $threw = NetworkReservationManager::duplicateField($e);
}
$t->check('add(): the same client is refused, and duplicateField() says "client"', 'client' === $threw);
$t->check('add(): the refused client changed no row: the first row is as it was, and nothing was added', $before === $row($id1) && 2 === $count());
$threw = '';
try {
    $mgr->add(['client' => 'aa:bb:cc:dd:ee:09', 'hostname' => 'other'] + $v1, 0, 1);
} catch (\Throwable $e) {
    $threw = NetworkReservationManager::duplicateField($e);
}
$t->check('add(): the same address is refused, and duplicateField() says "address"', 'address' === $threw);
$t->check('add(): the refused address changed no row', $before === $row($id1) && 2 === $count());
$id3 = $mgr->add(['family' => 'v6', 'address' => 'fd00::50'] + $v1, 0, 1);
$t->check('add(): the same client in the other family is not a duplicate', $id3 > $id2 && 3 === $count());
$t->check('duplicateField() is empty for an error that is not a duplicate', '' === NetworkReservationManager::duplicateField(new \RuntimeException('x')));

// ---- edit ---------------------------------------------------------------------------------
$mgr->setStates([$id1 => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($id1)['nrUpdatedAt']]]);
$mgr->edit($id1, ['hostname' => 'pc-one'] + $v1, 0, '2026-12-01 11:00:00');
$r = $row($id1);
$t->check(
    'edit(): the new values, pending again with no message, the update time set, the host cleared',
    'pc-one' === $r['nrHostname'] && 'pending' === $r['nrState'] && '' === $r['nrMessage']
    && '2026-12-01 11:00:00' === $r['nrUpdatedAt'] && null === $r['nrHostID']
);
$snap2 = $row($id2);
$threw = '';
try {
    $mgr->edit($id1, ['address' => '192.0.2.51'] + $v1, 0);
} catch (\Throwable $e) {
    $threw = NetworkReservationManager::duplicateField($e);
}
$t->check('edit(): taking the address of another row is refused', 'address' === $threw);
$threw = '';
try {
    $mgr->edit($id1, ['client' => 'aa:bb:cc:dd:ee:02'] + $v1, 0);
} catch (\Throwable $e) {
    $threw = NetworkReservationManager::duplicateField($e);
}
$t->check('edit(): taking the client of another row is refused', 'client' === $threw);
$t->check('edit(): the other row is untouched, and so is the first', $snap2 === $row($id2) && '192.0.2.50' === $row($id1)['nrAddress']);

// ---- enabled, states, find, all ------------------------------------------------------
$mgr->setStates([
    $id1 => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($id1)['nrUpdatedAt']],
    $id2 => ['state' => 'failed', 'message' => str_repeat('x', 2000), 'updatedAt' => $row($id2)['nrUpdatedAt']],
]);
$t->check(
    'setStates(): the state is stored, and a long message is cut to the column',
    'applied' === $row($id1)['nrState'] && 'failed' === $row($id2)['nrState'] && 1024 === strlen($row($id2)['nrMessage'])
);
$thrown = false;
try {
    $mgr->setStates([$id1 => ['state' => 'bogus', 'message' => '', 'updatedAt' => $row($id1)['nrUpdatedAt']]]);
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
$t->check('setStates(): a state that is not pending, applied or failed is refused', $thrown && 'applied' === $row($id1)['nrState']);
$mgr->setEnabled($id2, false, '2026-12-01 12:00:00');
$r = $row($id2);
$t->check('setEnabled(false): disabled, pending again, message cleared', 0 === (int)$r['nrEnabled'] && 'pending' === $r['nrState'] && '' === $r['nrMessage']);
$en = $mgr->enabled();
$t->check('enabled(): only the enabled rows, oldest first, in the shape the daemon reads', [$id1, $id3] === array_column($en, 'id') && 'pc-one' === $en[0]['hostname'] && true === $en[0]['enabled']);
$t->check('all(): every row, enabled or not', 3 === count($mgr->all()));
$mgr->setEnabled($id2, true);
$t->check('setEnabled(true): enabled again', 1 === (int)$row($id2)['nrEnabled'] && 3 === count($mgr->enabled()));
$f = $mgr->find($id1);
$t->check('find(): the row, and null for a row that is not there', $id1 === $f['id'] && null === $mgr->find(9999));

// ---- the lost edit: the daemon read a row, an edit came, the daemon writes ----------------
$readNull = $mgr->add(['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:70', 'address' => '192.0.2.70', 'hostname' => ''], 0, 0);
$readAt = $mgr->find($readNull)['updatedAt'];
$t->check('a new row has no update time, as the daemon reads it', null === $readAt);
$mgr->edit($readNull, ['address' => '192.0.2.71', 'client' => 'aa:bb:cc:dd:ee:70', 'family' => 'v4', 'hostname' => ''], 0, '2026-12-01 13:00:00');
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $readAt]]);
$t->check(
    'setStates(): an edit between the read and the write survives: no row is written, and the row is pending with the new address',
    0 === $n && 'pending' === $row($readNull)['nrState'] && '192.0.2.71' === $row($readNull)['nrAddress']
);
// The same second twice: the second edit still moves the update time.
$first = $row($readNull)['nrUpdatedAt'];
$mgr->setEnabled($readNull, false, '2026-12-01 13:00:00');
$second = $row($readNull)['nrUpdatedAt'];
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $first]]);
$t->check(
    'a toggle in the same second as the last edit still sets a later update time, so a pass that read the first one cannot overwrite it',
    $second > $first && 0 === $n && 'pending' === $row($readNull)['nrState']
);
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $second]]);
$t->check('setStates(): the value the daemon read still matches when nothing changed, and the row is written', 1 === $n && 'applied' === $row($readNull)['nrState']);
$mgr->remove($readNull);

// ---- listing, with the host name -----------------------------------------------------------
$mgr->edit($id1, $v1, 4);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$byId = function () use ($mgr) {
    $by = [];
    foreach ($mgr->listing() as $l) {
        $by[$l['id']] = $l;
    }
    return $by;
};
$by = $byId();
$t->check(
    'listing(): the linked host has its id and name, and a row with none has neither',
    4 === $by[$id1]['hostID'] && 'labpc04' === $by[$id1]['hostName'] && !$by[$id1]['hostHidden']
    && 0 === $by[$id2]['hostID'] && '' === $by[$id2]['hostName'] && !$by[$id2]['hostHidden']
);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['settings.view']]);
$by = $byId();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check(
    'listing(): a user who may not see the host gets no id and no name, and hostHidden',
    0 === $by[$id1]['hostID'] && '' === $by[$id1]['hostName'] && $by[$id1]['hostHidden']
);

// ---- remove ---------------------------------------------------------------------------------
$gone = [$mgr->remove($id3), $mgr->remove($id3)];
$t->check('remove(): the row is deleted, once', [true, false] === $gone && 2 === $count());

// ---- no upsert, ever -----------------------------------------------------------------------------
// The write SQL of setEnabled(), remove() and setStates() lives in the base.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkReservationManager.php')
    . (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkRowManager.php');
$code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $src);
$t->check(
    'the manager has no ON DUPLICATE KEY, no REPLACE and no INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE|\bREPLACE\s*\(/i', (string)$code)
);

$t->finish();
