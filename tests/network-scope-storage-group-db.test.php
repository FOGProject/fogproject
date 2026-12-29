<?php
/**
 * A site scope takes its nodes from a storage group, on a real database (#2960).
 *
 * THE RISK. The group's nodes are read live, with the scope row, at each boot.
 * A copy stored with the scope would go stale when a node joins the group, and
 * a group with no enabled node must give none, not the nodes inside the
 * network. A fake database cannot say whether the foreign key refuses a
 * deleted group or clears the column, so this one runs the SQL.
 *
 * Checks:
 *  - the group and its enabled nodes round trip through add(), find() and all();
 *  - only enabled nodes count, ascending;
 *  - LIVE: a node added to the group after the save is in the next all() and
 *    in NetworkScopes::siteNodeIDsForAddress() with no scope edit; a node
 *    moved out of the group drops out;
 *  - an empty group gives none, not the nodes inside the network;
 *  - an edit with no storageGroupID clears the group;
 *  - a node list and a group together are refused, and no row is written;
 *  - a deleted group sets the column to NULL and the network set applies;
 *  - add() with a group that was deleted throws, missingGroup() says so, and
 *    no row is left.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_scopegroup_<pid>, made from the manifest create strings.
 *
 * Usage: php tests/network-scope-storage-group-db.test.php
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
use FOG\Net\NetworkScopes;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the scope storage group SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_scopegroup_' . getmypid();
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

    /**
     * PDODB::transaction() on the real connection, so a rollback undoes the
     * rows that the manager wrote through link().
     *
     * @param callable $work the writes
     *
     * @return mixed what $work returns
     */
    public function transaction(callable $work)
    {
        $this->real->beginTransaction();
        try {
            $result = $work();
            $this->real->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->real->rollBack();
            throw $e;
        }
    }
}

FogTestHarness::boot('network-scope-storage-group-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql, $params) use ($pdo) {
    return false === strpos($sql, 'networkScopes') && false === strpos($sql, 'networkScopeNodes')
        && false === strpos($sql, 'nfsGroupMembers') && false === strpos($sql, 'nfsGroups')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The tables, from the manifest create strings. The foreign keys are the ones
// the named step gh2960-scope-storage-group and the reconciler declare, as
// the schema test proves; the tables here carry the two this test needs.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
// The two storage tables are cut to the columns the manager reads: their
// manifest strings give longtext columns a default, which MySQL refuses.
$pdo->exec(
    'CREATE TABLE `nfsGroups` (`ngID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngName` varchar(250) NOT NULL, PRIMARY KEY (`ngID`), UNIQUE KEY `ngName` (`ngName`)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` (`ngmID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngmMemberName` varchar(250) NOT NULL, `ngmGroupID` int(11) NOT NULL, '
    . "`ngmIsEnabled` char(1) NOT NULL DEFAULT '', `ngmHostname` varchar(250) NOT NULL DEFAULT '', "
    . "`ngmServeHttps` tinyint(1) NOT NULL DEFAULT 1, `ngmTlsPin` varchar(64) NOT NULL DEFAULT '', "
    . 'PRIMARY KEY (`ngmID`), KEY `ngmGroupID` (`ngmGroupID`)) ENGINE=InnoDB'
);
foreach (['networkScopes', 'networkScopeNodes'] as $table) {
    $pdo->exec((string)$manifest['tables'][$table]['create']);
}
$pdo->exec(
    'ALTER TABLE `networkScopes` ADD CONSTRAINT `fk_networkScopes_nsStorageGroupID` '
    . 'FOREIGN KEY (`nsStorageGroupID`) REFERENCES `nfsGroups` (`ngID`) ON DELETE SET NULL'
);
$pdo->exec(
    'ALTER TABLE `nfsGroupMembers` ADD CONSTRAINT `fk_nfsGroupMembers_ngmGroupID` '
    . 'FOREIGN KEY (`ngmGroupID`) REFERENCES `nfsGroups` (`ngID`) ON DELETE RESTRICT'
);

$mgr = new NetworkScopeManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkScopes` WHERE `nsID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkScopes`')->fetchColumn();
};
$member = function ($id, $group, $enabled, $host = '172.16.9.9') use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`,`ngmMemberName`,`ngmGroupID`,`ngmIsEnabled`,`ngmHostname`) '
        . 'VALUES (?,?,?,?,?)'
    )->execute([$id, 'node' . $id, $group, $enabled ? '1' : '0', $host]);
};
$byId = function (array $scopes, $id) {
    foreach ($scopes as $scope) {
        if ((int)$scope['id'] === (int)$id) {
            return $scope;
        }
    }
    return null;
};

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`,`ngName`) VALUES (3,'Site A'),(4,'Empty'),(5,'Other')");
// Group 3: nodes 9 and 7 enabled, 8 disabled. Node 6 sits in another group and
// has an address inside the scope network 10.30.0.0/24.
$member(9, 3, true);
$member(7, 3, true);
$member(8, 3, false);
$member(6, 5, true, '10.30.0.6');

$base = [
    'name' => 'Branch', 'description' => '', 'vlan' => null, 'kind' => 'relay',
    'interface' => '', 'network' => '10.30.0.0', 'prefix' => 24, 'rangeStart' => '10.30.0.100',
    'rangeEnd' => '10.30.0.200', 'router' => '10.30.0.1', 'dns' => '', 'leaseTime' => null,
];

// ---- round trip --------------------------------------------------------------
$id = $mgr->add(['storageGroupID' => 3, 'storageNodeIDs' => []] + $base, 1, '2026-12-01 10:00:00');
$r = $row($id);
$t->check('add(): the group is stored', 3 === (int)$r['nsStorageGroupID']);
$found = $mgr->find($id);
$t->check(
    'find(): storageGroupID is 3 and the group nodes are the enabled ones, ascending (7, 9)',
    3 === $found['storageGroupID'] && [7, 9] === $found['storageGroupNodeIDs'] && [] === $found['storageNodeIDs']
);
$t->check(
    'all(): the same row carries the group and its nodes',
    [7, 9] === ($byId($mgr->all(), $id)['storageGroupNodeIDs'] ?? null)
);
$t->check(
    'a scope with no group reads storageGroupID null and no group nodes',
    (function () use ($mgr, $base, $pdo) {
        $plain = $mgr->add(['name' => 'Plain', 'network' => '10.31.0.0', 'rangeStart' => '10.31.0.100', 'rangeEnd' => '10.31.0.200', 'router' => '10.31.0.1'] + $base, 1);
        $f = $mgr->find($plain);
        $pdo->exec('DELETE FROM `networkScopes` WHERE `nsID` = ' . (int)$plain);
        return null === $f['storageGroupID'] && [] === $f['storageGroupNodeIDs'];
    })()
);

// ---- LIVE: the group is read at each boot -----------------------------------
$t->check(
    'the boot rule reads the group nodes for an address in the scope (7, 9)',
    [7, 9] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);
$member(10, 3, true);
$t->check(
    'LIVE: a node added to the group later is in the next all() with no scope edit (*)',
    [7, 9, 10] === ($byId($mgr->all(), $id)['storageGroupNodeIDs'] ?? null)
);
$t->check(
    'LIVE: and in siteNodeIDsForAddress() with no scope edit (*)',
    [7, 9, 10] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmGroupID` = 5 WHERE `ngmID` = 7');
$t->check(
    'a node moved out of the group drops out of the next read',
    [9, 10] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 10");
$t->check(
    'a node disabled in the group drops out of the next read',
    [9] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);

// ---- an empty group gives none ------------------------------------------------
$mgr->edit($id, ['storageGroupID' => 4, 'storageNodeIDs' => []] + $base, '2026-12-01 11:00:00');
$t->check(
    'an empty group gives none, never the network node 6',
    [] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
    && 4 === $mgr->find($id)['storageGroupID'] && [] === $mgr->find($id)['storageGroupNodeIDs']
);

// ---- an edit with no key clears the group ------------------------------------
$mgr->edit($id, ['storageNodeIDs' => []] + $base, '2026-12-01 12:00:00');
$t->check(
    'edit() with no storageGroupID clears the group, and the network set applies (6)',
    null === $row($id)['nsStorageGroupID'] && null === $mgr->find($id)['storageGroupID']
    && [6] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);

// ---- one source only --------------------------------------------------------
$before = $count();
$threw = false;
try {
    $mgr->add(['name' => 'Both', 'network' => '10.32.0.0', 'storageGroupID' => 3, 'storageNodeIDs' => [9]] + $base, 1);
} catch (\InvalidArgumentException $e) {
    $threw = 'one site node source' === $e->getMessage();
}
$t->check('add(): a list and a group is refused, and no row is written', $threw && $before === $count());
$mgr->edit($id, ['storageGroupID' => 3, 'storageNodeIDs' => []] + $base);
$threw = false;
try {
    $mgr->edit($id, ['storageGroupID' => 5, 'storageNodeIDs' => [9]] + $base);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
$t->check(
    'edit(): a list and a group is refused, and the row keeps its group',
    $threw && 3 === (int)$row($id)['nsStorageGroupID']
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `networkScopeNodes`')->fetchColumn()
);

// ---- the group is deleted -----------------------------------------------------
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmGroupID` = 3');
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 3');
$t->check(
    'a deleted group sets the column to NULL, the scope stays, and the network set applies (6)',
    null === $row($id)['nsStorageGroupID'] && null === $mgr->find($id)['storageGroupID']
    && [6] === NetworkScopes::siteNodeIDsForAddress('10.30.0.50')
);

// ---- a group deleted between the check and the write ---------------------------
$before = $count();
$caught = null;
try {
    $mgr->add(['name' => 'Ghost', 'network' => '10.33.0.0', 'storageGroupID' => 3, 'storageNodeIDs' => []] + $base, 1);
} catch (\Throwable $e) {
    $caught = $e;
}
$t->check(
    'add() with a deleted group id throws, missingGroup() says so, and no row is left',
    null !== $caught && NetworkScopeManager::missingGroup($caught) && $before === $count()
);
$t->check(
    'missingGroup() is false for a duplicate name',
    (function () use ($mgr, $base) {
        try {
            $mgr->add(['storageNodeIDs' => []] + $base, 1);
        } catch (\Throwable $e) {
            return !NetworkScopeManager::missingGroup($e) && 'name' === NetworkScopeManager::duplicateField($e);
        }
        return false;
    })()
);
$t->check(
    'storageGroups() lists the groups that exist by name',
    [4 => 'Empty', 5 => 'Other'] === $mgr->storageGroups()
);

$t->finish();
