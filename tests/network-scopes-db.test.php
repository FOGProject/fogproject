<?php
/**
 * NetworkScopeManager against a real database: the schema step runs (twice),
 * the unique keys refuse a duplicate, and a duplicate never overwrites another
 * row.
 *
 * #2313. A fake database cannot say whether a unique key refuses a write, so
 * this one runs the SQL. Like tests/network-reservations-db.test.php it needs
 * a server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-scopes-db.test.php
 *
 * It makes its own scratch database and drops it. Only the table the manager
 * reads is made, from the schema step itself.
 *
 * Usage: php tests/network-scopes-db.test.php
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

use FOG\Managers\NetworkScopeManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network scope SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netscope_' . getmypid();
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

FogTestHarness::boot('network-scopes-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql, $params) use ($pdo) {
    // The menu scopes (#2313) bind named values.
    if (false !== strpos($sql, 'pxeMenuScopes')) {
        $fake = FogTestHarness::getStatic('FOGBase', 'DB');
        $fake->error = false;
        try {
            $st = $pdo->prepare($sql);
            $st->execute((array)$params);
        } catch (\PDOException $e) {
            // As PDODB reports a refused statement: on ->error, with the code.
            $fake->error = $e->getMessage();
            $fake->errorCode = (int)$e->errorInfo[1];
            return [];
        }
        if (0 === stripos(ltrim($sql), 'SELECT')) {
            return $st->fetchAll();
        }
        $fake->affected = $st->rowCount();
        return [];
    }
    return false === strpos($sql, 'networkScopes')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 494\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 494 not found in schema.php\n");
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
// Step 497 adds nsRegProfileID, which NetworkScopeManager writes. Apply it
// once, as an upgrade does. Its ADD KEY is not repeatable; the updater
// tolerates the 1061 a second run gives, so this test does not rerun it.
if (!preg_match('/\n\/\/ 497\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m497)) {
    fwrite(STDERR, "FAIL: step 497 not found in schema.php\n");
    exit(1);
}
foreach (eval('return ' . $m497[1] . ';') as $sql) {
    $pdo->exec($sql);
}
// Step 505 adds nsFamily and widens the address columns (IPv6 scopes). Its
// statements run in order, as an upgrade runs them.
if (!preg_match('/\n\/\/ 505\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m505)) {
    fwrite(STDERR, "FAIL: step 505 not found in schema.php\n");
    exit(1);
}
$step505 = eval('return ' . $m505[1] . ';');
foreach ($step505 as $sql) {
    $pdo->exec($sql);
}
// The first statement of the step is repeatable, as the updater may run it twice.
$pdo->exec($step505[0]);
// Step 513 adds nsStorageNodeID, the preferred storage node. Its constraint
// is declared in schema-constraints.php (group 15) and applied by the
// reconciler, not by the step. The foreign key test below applies it.
if (!preg_match('/\n\/\/ 513\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m513)) {
    fwrite(STDERR, "FAIL: step 513 not found in schema.php\n");
    exit(1);
}
foreach (eval('return ' . $m513[1] . ';') as $sql) {
    $pdo->exec($sql);
}

$cols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkScopes' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the table has the columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkScopes']['columns']) === array_keys($byName) && 22 === count($cols)
);
$t->check(
    'step 513: nsStorageNodeID is int(11) signed and nullable, as nfsGroupMembers.ngmID is int(11)',
    'int(11)' === $byName['nsStorageNodeID']['COLUMN_TYPE'] && 'YES' === $byName['nsStorageNodeID']['IS_NULLABLE']
);
$t->check(
    'step 505: nsFamily is char(2) NOT NULL default v4, and the address columns hold an IPv6 address',
    'char(2)' === $byName['nsFamily']['COLUMN_TYPE'] && 'NO' === $byName['nsFamily']['IS_NULLABLE']
    && 'varchar(45)' === $byName['nsNetwork']['COLUMN_TYPE'] && 'varchar(45)' === $byName['nsRangeStart']['COLUMN_TYPE']
    && 'varchar(45)' === $byName['nsRangeEnd']['COLUMN_TYPE'] && 'varchar(45)' === $byName['nsRouter']['COLUMN_TYPE']
    && 'varchar(255)' === $byName['nsDNS']['COLUMN_TYPE']
);
$t->check(
    'no ENUM; the prefix is tinyint unsigned; the VLAN, the lease and the author are nullable',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'tinyint(3) unsigned' === $byName['nsPrefix']['COLUMN_TYPE']
    && 'YES' === $byName['nsVLAN']['IS_NULLABLE'] && 'YES' === $byName['nsLeaseTime']['IS_NULLABLE']
    && 'YES' === $byName['nsCreatedBy']['IS_NULLABLE']
    && 'YES' === $byName['nsRegProfileID']['IS_NULLABLE']
);
$keys = $pdo->query(
    'SELECT `INDEX_NAME`,`NON_UNIQUE`,GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `c`'
    . ' FROM `information_schema`.`STATISTICS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkScopes' GROUP BY `INDEX_NAME`,`NON_UNIQUE`"
)->fetchAll();
$keyMap = [];
foreach ($keys as $k) {
    $keyMap[$k['INDEX_NAME']] = [(int)$k['NON_UNIQUE'], $k['c']];
}
$t->check(
    'unique on the name and on (network, prefix), and a plain key on the author',
    [0, 'nsName'] === ($keyMap['nsName'] ?? null)
    && [0, 'nsNetwork,nsPrefix'] === ($keyMap['nsNetwork'] ?? null)
    && [1, 'nsCreatedBy'] === ($keyMap['nsCreatedBy'] ?? null)
    && [1, 'nsRegProfileID'] === ($keyMap['nsRegProfileID'] ?? null)
    && [1, 'nsStorageNodeID'] === ($keyMap['nsStorageNodeID'] ?? null)
);

$mgr = new NetworkScopeManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkScopes` WHERE `nsID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkScopes`')->fetchColumn();
};
$v1 = [
    'name' => 'Branch', 'description' => 'Branch office', 'vlan' => 20, 'kind' => 'relay',
    'interface' => '', 'network' => '10.20.0.0', 'prefix' => 24, 'rangeStart' => '10.20.0.100',
    'rangeEnd' => '10.20.0.200', 'router' => '10.20.0.1', 'dns' => '10.20.0.2,10.20.0.3', 'leaseTime' => 3600,
];
$v2 = [
    'name' => 'Lab', 'description' => '', 'vlan' => null, 'kind' => 'direct',
    'interface' => 'eth0.20', 'network' => '198.51.100.0', 'prefix' => 24, 'rangeStart' => '198.51.100.100',
    'rangeEnd' => '198.51.100.200', 'router' => '', 'dns' => '', 'leaseTime' => null,
];

// ---- add -------------------------------------------------------------------
$id1 = $mgr->add($v1, 7, '2026-12-01 10:00:00');
$r = $row($id1);
$t->check(
    'add(): stored enabled and pending, with every field, the author and the time',
    'Branch' === $r['nsName'] && 'Branch office' === $r['nsDescription'] && 20 === (int)$r['nsVLAN']
    && 'relay' === $r['nsKind'] && '' === $r['nsInterface'] && '10.20.0.0' === $r['nsNetwork']
    && 24 === (int)$r['nsPrefix'] && '10.20.0.100' === $r['nsRangeStart'] && '10.20.0.200' === $r['nsRangeEnd']
    && '10.20.0.1' === $r['nsRouter'] && '10.20.0.2,10.20.0.3' === $r['nsDNS'] && 3600 === (int)$r['nsLeaseTime']
    && 7 === (int)$r['nsCreatedBy'] && 1 === (int)$r['nsEnabled'] && 'pending' === $r['nsState']
    && '' === $r['nsMessage'] && '2026-12-01 10:00:00' === $r['nsCreatedAt'] && null === $r['nsUpdatedAt']
);
$id2 = $mgr->add($v2, 0, '2026-12-01 10:01:00');
$r = $row($id2);
$t->check(
    'add(): no VLAN, no lease and no author are stored as NULL',
    null === $r['nsVLAN'] && null === $r['nsLeaseTime'] && null === $r['nsCreatedBy'] && 'eth0.20' === $r['nsInterface']
);

// ---- IPv6 scopes (step 505) -------------------------------------------------------------
$t->check('add(): a row with no family is stored as v4, and find() says v4', 'v4' === $row($id1)['nsFamily'] && 'v4' === $mgr->find($id1)['family']);
$v6row = [
    'name' => 'Branch 6', 'description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '',
    'network' => '2001:db8:50::', 'prefix' => 64, 'rangeStart' => '2001:db8:50::100',
    'rangeEnd' => '2001:db8:50::200', 'router' => '', 'family' => 'v6', 'leaseTime' => null,
    'dns' => '2001:db8:ffff:0:0:0:0:53,2001:db8:ffff:0:0:0:0:54,2001:db8:ffff:0:0:0:0:55,2001:db8:ffff:0:0:0:0:56',
];
$id6 = $mgr->add($v6row, 7, '2026-12-01 10:02:00');
$r = $row($id6);
$t->check(
    'add(): a v6 row is stored with its family, its IPv6 addresses and a DNS list of four',
    'v6' === $r['nsFamily'] && '2001:db8:50::' === $r['nsNetwork'] && 64 === (int)$r['nsPrefix']
    && '2001:db8:50::100' === $r['nsRangeStart'] && $v6row['dns'] === $r['nsDNS']
);
$t->check('find() and enabled() read the family back', 'v6' === $mgr->find($id6)['family'] && in_array('v6', array_column($mgr->enabled(), 'family'), true));
$wide = ['name' => 'Wide 6', 'network' => 'ffff:ffff:ffff:ffff::', 'rangeStart' => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:fffe', 'rangeEnd' => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:fffe'] + $v6row;
$id6b = $mgr->add($wide, 7, '2026-12-01 10:03:00');
$t->check('add(): a 39 character IPv6 address fits the columns', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:fffe' === $row($id6b)['nsRangeEnd']);
$threw = '';
try {
    $mgr->add(['name' => 'Again 6'] + $v6row, 1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('add(): the same IPv6 network and prefix is refused as network', 'network' === $threw);
$mgr->edit($id6, ['name' => 'Branch 6b', 'family' => 'v6'] + $v6row, '2026-12-01 12:00:00');
$t->check('edit(): keeps the family', 'v6' === $row($id6)['nsFamily'] && 'Branch 6b' === $row($id6)['nsName']);
$mgr->remove($id6);
$mgr->remove($id6b);
$t->check('remove(): the v6 rows are gone', 2 === $count());

// ---- a duplicate is an error, and overwrites nothing --------------------------------
$before = $row($id1);
$threw = '';
try {
    $mgr->add(['network' => '10.30.0.0'] + $v1, 1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('add(): the same name is refused, and duplicateField() says "name"', 'name' === $threw);
$t->check('add(): the refused name changed no row: the first row is as it was, and nothing was added', $before === $row($id1) && 2 === $count());
$threw = '';
try {
    $mgr->add(['name' => 'Other'] + $v1, 1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('add(): the same network and prefix is refused, and duplicateField() says "network"', 'network' === $threw);
$t->check('add(): the refused network changed no row', $before === $row($id1) && 2 === $count());
$threw = '';
try {
    $mgr->add(['name' => 'BRANCH', 'network' => '10.31.0.0'] + $v1, 1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('add(): a name that differs only in case is refused too', 'name' === $threw);
$id3 = $mgr->add(['name' => 'Wide', 'network' => '10.20.0.0', 'prefix' => 16] + $v1, 1);
$t->check('add(): the same network with another prefix is not a duplicate key', $id3 > $id2 && 3 === $count());
$t->check('duplicateField() is empty for an error that is not a duplicate', '' === NetworkScopeManager::duplicateField(new \RuntimeException('x')));

// ---- edit ---------------------------------------------------------------------------------
$mgr->setStates([$id1 => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($id1)['nsUpdatedAt']]]);
$mgr->edit($id1, ['name' => 'Branch two', 'vlan' => null, 'leaseTime' => null, 'dns' => ''] + $v1, '2026-12-01 11:00:00');
$r = $row($id1);
$t->check(
    'edit(): the new values, pending again with no message, the update time set, a cleared VLAN and lease as NULL',
    'Branch two' === $r['nsName'] && 'pending' === $r['nsState'] && '' === $r['nsMessage']
    && '2026-12-01 11:00:00' === $r['nsUpdatedAt'] && null === $r['nsVLAN'] && null === $r['nsLeaseTime']
    && '' === $r['nsDNS']
);
$snap2 = $row($id2);
$threw = '';
try {
    $mgr->edit($id1, ['name' => 'Lab'] + $v1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('edit(): taking the name of another row is refused', 'name' === $threw);
$threw = '';
try {
    $mgr->edit($id1, ['network' => '198.51.100.0'] + $v1);
} catch (\Throwable $e) {
    $threw = NetworkScopeManager::duplicateField($e);
}
$t->check('edit(): taking the network of another row is refused', 'network' === $threw);
$t->check('edit(): the other row is untouched, and so is the first', $snap2 === $row($id2) && 'Branch two' === $row($id1)['nsName']);

// ---- enabled, states, find, all, listing ----------------------------------------------
$mgr->setStates([
    $id1 => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($id1)['nsUpdatedAt']],
    $id2 => ['state' => 'failed', 'message' => str_repeat('x', 2000), 'updatedAt' => $row($id2)['nsUpdatedAt']],
]);
$t->check(
    'setStates(): the state is stored, and a long message is cut to the column',
    'applied' === $row($id1)['nsState'] && 'failed' === $row($id2)['nsState'] && 1024 === strlen($row($id2)['nsMessage'])
);
$thrown = false;
try {
    $mgr->setStates([$id1 => ['state' => 'bogus', 'message' => '', 'updatedAt' => $row($id1)['nsUpdatedAt']]]);
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
$t->check('setStates(): a state that is not pending, applied or failed is refused', $thrown && 'applied' === $row($id1)['nsState']);
$mgr->setEnabled($id2, false, '2026-12-01 12:00:00');
$r = $row($id2);
$t->check('setEnabled(false): disabled, pending again, message cleared', 0 === (int)$r['nsEnabled'] && 'pending' === $r['nsState'] && '' === $r['nsMessage']);
$en = $mgr->enabled();
$t->check(
    'enabled(): only the enabled rows, oldest first, in the shape the daemon reads',
    [$id1, $id3] === array_column($en, 'id') && 'Branch two' === $en[0]['name'] && true === $en[0]['enabled']
    && null === $en[0]['vlan'] && 24 === $en[0]['prefix'] && '10.20.0.100' === $en[0]['rangeStart']
    && 'relay' === $en[0]['kind'] && '' === $en[0]['interface'] && 'applied' === $en[0]['state']
    && '10.20.0.1' === $en[0]['router'] && null === $en[0]['leaseTime'] && '2026-12-01 11:00:00' === $en[0]['updatedAt']
);
$t->check('all(): every row, enabled or not', 3 === count($mgr->all()));
$t->check('listing(): every row, oldest first, with the interface and the state', [$id1, $id2, $id3] === array_column($mgr->listing(), 'id') && 'eth0.20' === $mgr->listing()[1]['interface'] && 'pending' === $mgr->listing()[1]['state']);
$mgr->setEnabled($id2, true);
$t->check('setEnabled(true): enabled again', 1 === (int)$row($id2)['nsEnabled'] && 3 === count($mgr->enabled()));
$f = $mgr->find($id1);
$t->check('find(): the row, and null for a row that is not there', $id1 === $f['id'] && null === $mgr->find(9999));

// ---- the lost edit: the daemon read a row, an edit came, the daemon writes ----------------
$readNull = $mgr->add(['name' => 'Read', 'network' => '10.70.0.0', 'rangeStart' => '10.70.0.100', 'rangeEnd' => '10.70.0.200'] + $v1, 0);
$readAt = $mgr->find($readNull)['updatedAt'];
$t->check('a new row has no update time, as the daemon reads it', null === $readAt);
$mgr->edit($readNull, ['name' => 'Read', 'network' => '10.71.0.0', 'rangeStart' => '10.71.0.100', 'rangeEnd' => '10.71.0.200'] + $v1, '2026-12-01 13:00:00');
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $readAt]]);
$t->check(
    'setStates(): an edit between the read and the write survives: no row is written, and the row is pending with the new network',
    0 === $n && 'pending' === $row($readNull)['nsState'] && '10.71.0.0' === $row($readNull)['nsNetwork']
);
// The same second twice: the second edit still moves the update time.
$first = $row($readNull)['nsUpdatedAt'];
$mgr->setEnabled($readNull, false, '2026-12-01 13:00:00');
$second = $row($readNull)['nsUpdatedAt'];
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $first]]);
$t->check(
    'a toggle in the same second as the last edit still sets a later update time, so a pass that read the first one cannot overwrite it',
    $second > $first && 0 === $n && 'pending' === $row($readNull)['nsState']
);
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $second]]);
$t->check('setStates(): the value the daemon read still matches when nothing changed, and the row is written', 1 === $n && 'applied' === $row($readNull)['nsState']);
$mgr->remove($readNull);

// ---- remove ---------------------------------------------------------------------------------
$gone = [$mgr->remove($id3), $mgr->remove($id3)];
$t->check('remove(): the row is deleted, once', [true, false] === $gone && 2 === $count());

// ---- the networks a menu entry is limited to (step 498, #2313) -----------------------------------
if (!preg_match('/\n\/\/ 498\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m498)) {
    fwrite(STDERR, "FAIL: step 498 not found in schema.php\n");
    exit(1);
}
foreach (eval('return ' . $m498[1] . ';') as $sql) {
    $pdo->exec($sql);
}
$msCols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`COLUMN_KEY` FROM `information_schema`.`COLUMNS`'
    . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'pxeMenuScopes\' ORDER BY `ORDINAL_POSITION`'
)->fetchAll();
$t->check(
    'pxeMenuScopes has the columns the manifest lists, with the types of pxeMenu.pxeID and networkScopes.nsID',
    array_keys($manifest['tables']['pxeMenuScopes']['columns']) === array_column($msCols, 'COLUMN_NAME')
    && 'mediumint(9)' === $msCols[0]['COLUMN_TYPE'] && 'int(10) unsigned' === $msCols[1]['COLUMN_TYPE']
);
$msKeys = $pdo->query(
    'SELECT `INDEX_NAME`,`NON_UNIQUE`,GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `c`'
    . ' FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'pxeMenuScopes\''
    . ' GROUP BY `INDEX_NAME`'
)->fetchAll();
$msKeyMap = [];
foreach ($msKeys as $k) {
    $msKeyMap[$k['INDEX_NAME']] = [(int)$k['NON_UNIQUE'], $k['c']];
}
$t->check(
    'pxeMenuScopes: the primary key is the pair, and pmsScopeID has its own key',
    [0, 'pmsMenuID,pmsScopeID'] === ($msKeyMap['PRIMARY'] ?? null) && [1, 'pmsScopeID'] === ($msKeyMap['pmsScopeID'] ?? null)
);
$sA = $mgr->add(['name' => 'Staff', 'network' => '10.9.8.0', 'prefix' => 24] + $v1, 1);
$sB = $mgr->add(['name' => 'Student', 'network' => '10.9.9.0', 'prefix' => 24] + $v1, 1);
$mgr->setMenuScopes(11, [$sA, $sB]);
$mgr->setMenuScopes(12, [$sB]);
$t->check('setMenuScopes(): the rows are stored', [$sA, $sB] === $mgr->menuScopeIDs(11) && [$sB] === $mgr->menuScopeIDs(12));
$mgr->setMenuScopes(11, [$sA]);
$t->check('setMenuScopes(): a second save replaces the rows', [$sA] === $mgr->menuScopeIDs(11) && [$sB] === $mgr->menuScopeIDs(12));
$lim = $mgr->menuLimits();
usort($lim, function ($a, $b) {
    return (int)$a['menuID'] <=> (int)$b['menuID'];
});
$t->check(
    'menuLimits(): one row for each pair, with the network and prefix of the scope',
    2 === count($lim) && 11 === (int)$lim[0]['menuID'] && '10.9.8.0' === $lim[0]['network'] && 24 === (int)$lim[0]['prefix']
    && 12 === (int)$lim[1]['menuID'] && '10.9.9.0' === $lim[1]['network']
);
$t->check('copyMenuScopes(): the copy is limited to the same scopes, and the count is answered', 1 === $mgr->copyMenuScopes(11, 13) && [$sA] === $mgr->menuScopeIDs(13));
$t->check('copyMenuScopes(): an entry with no rows copies none, and answers 0', 0 === $mgr->copyMenuScopes(99, 14) && [] === $mgr->menuScopeIDs(14));
$t->check('menuCounts(): the entries limited to each scope, in one read', [$sA => 2, $sB => 1] === $mgr->menuCounts());
// The Networks column of the iPXE menu grid: one statement for a page.
$route = new \ReflectionClass('FOG\Router\Route');
$prime = $route->getMethod('_primeMenuNetworks');
$prime->setAccessible(true);
$cell = $route->getMethod('_menuNetworks');
$cell->setAccessible(true);
$mgr->setMenuScopes(12, [$sA, $sB]);
$prime->invoke(null, [11, 12, 13, 14]);
$t->check(
    'the menu grid column names the scopes of each entry, by name',
    ['Staff', 'Student'] === $cell->invoke(null, ['pxeID' => 12]) && ['Staff'] === $cell->invoke(null, ['pxeID' => 13])
    && [] === $cell->invoke(null, ['pxeID' => 14]) && ['Staff'] === $cell->invoke(null, ['pxeID' => 11])
);
// A read that fails is null, not [] (a missing table is the one exception).
$pdo->exec('RENAME TABLE `pxeMenuScopes` TO `pxeMenuScopesHold`');
$t->check('menuLimits() on a missing table is [], before step 498', [] === $mgr->menuLimits());
$pdo->exec('RENAME TABLE `pxeMenuScopesHold` TO `pxeMenuScopes`');
$mgr->setMenuScopes(11, []);
$t->check('setMenuScopes(): an empty list clears the entry', [] === $mgr->menuScopeIDs(11));

// ---- the preferred storage node (step 513) ----------------------------------------------------------
$sN = $mgr->add(['name' => 'Node A', 'network' => '10.50.0.0', 'prefix' => 24, 'storageNodeID' => 5] + $v1, 1);
$sO = $mgr->add(['name' => 'Node none', 'network' => '10.51.0.0', 'prefix' => 24] + $v1, 1);
$sP = $mgr->add(['name' => 'Node empty', 'network' => '10.52.0.0', 'prefix' => 24, 'storageNodeID' => ''] + $v1, 1);
$t->check(
    'add(): the node id is stored, and a row with none or an empty one is stored as NULL',
    5 === (int)$row($sN)['nsStorageNodeID'] && null === $row($sO)['nsStorageNodeID'] && null === $row($sP)['nsStorageNodeID']
);
$t->check(
    'find() shapes storageNodeID as an int, or null for none',
    5 === $mgr->find($sN)['storageNodeID'] && null === $mgr->find($sO)['storageNodeID']
);
$mgr->edit($sO, ['name' => 'Node none', 'network' => '10.51.0.0', 'prefix' => 24, 'storageNodeID' => 6] + $v1, '2026-12-01 14:00:00');
$t->check('edit(): sets the node id', 6 === (int)$row($sO)['nsStorageNodeID']);
$mgr->edit($sO, ['name' => 'Node none', 'network' => '10.51.0.0', 'prefix' => 24] + $v1, '2026-12-01 14:01:00');
$t->check('edit(): a row with no storageNodeID clears it, as regProfileID does', null === $row($sO)['nsStorageNodeID']);
$mgr->setEnabled($sN, false);
$pref = $mgr->preferring();
$t->check(
    'preferring(): only the rows that name a node, enabled or not, in the shape of a row',
    [$sN] === array_column($pref, 'id') && 5 === $pref[0]['storageNodeID'] && false === $pref[0]['enabled']
);
$t->check('preferring(): the same rows are in all(), which also holds the rows with none', count($mgr->all()) > count($pref));

// The foreign key, as schema-constraints.php declares it: a node may be
// deleted, and the scope stays with the column NULL.
$fkRow = null;
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if ('networkScopes' === $rel['child'] && 'nsStorageNodeID' === $rel['column']) {
        $fkRow = $rel;
    }
}
$t->check(
    'schema-constraints.php declares the node foreign key: nfsGroupMembers.ngmID, SET NULL, group 15, enabled',
    null !== $fkRow && 'nfsGroupMembers' === $fkRow['parent'] && 'ngmID' === $fkRow['pcolumn']
    && 'SET NULL' === $fkRow['action'] && 15 === $fkRow['group'] && true === $fkRow['enabled']
);
$pdo->exec('CREATE TABLE `nfsGroupMembers` (`ngmID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`ngmID`)) ENGINE=InnoDB');
$pdo->exec('INSERT INTO `nfsGroupMembers` (`ngmID`) VALUES (5)');
$pdo->exec(
    'ALTER TABLE `networkScopes` ADD CONSTRAINT `fk_networkScopes_nsStorageNodeID` FOREIGN KEY (`nsStorageNodeID`)'
    . ' REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE SET NULL'
);
$refused = false;
try {
    $mgr->add(['name' => 'Node bad', 'network' => '10.53.0.0', 'prefix' => 24, 'storageNodeID' => 77] + $v1, 1);
} catch (\Throwable $e) {
    $refused = true;
}
$t->check('with the key, a scope that names a node that does not exist is refused', $refused);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 5');
$t->check(
    'deleting the node sets nsStorageNodeID NULL and keeps the scope',
    null === $row($sN)['nsStorageNodeID'] && 'Node A' === $row($sN)['nsName']
);
$t->check('preferring(): the scope no longer names a node, so it is gone', [] === $mgr->preferring());

// ---- no upsert, ever -----------------------------------------------------------------------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkScopeManager.php');
$code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $src);
$t->check(
    'the manager has no ON DUPLICATE KEY, no REPLACE and no INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE|\bREPLACE\s*\(/i', (string)$code)
);

$t->finish();
