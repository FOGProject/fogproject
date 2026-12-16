<?php
/**
 * NetworkRowManager holds the methods that the three network managers share.
 *
 * The reservation, scope and DNS record managers differ only by the column
 * prefix and the table in setEnabled(), remove(), find() and setStates(), so
 * those live in NetworkRowManager. This test fails when a manager stops
 * extending it, or when a manager declares one of those methods again (a copy
 * that can drift). NetworkScopeManager::find() is the one declared exception:
 * a scope also reads its site storage nodes.
 *
 * Usage: php tests/network-row-manager.test.php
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

use FOG\Managers\NetworkDnsRecordManager;
use FOG\Managers\NetworkReservationManager;
use FOG\Managers\NetworkRowManager;
use FOG\Managers\NetworkScopeManager;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-row-manager');
$t = new FogChecks();

/** A statement that records its SQL and its parameters, and finds no row. */
class RowCapStatement
{
    public $sql;
    public function execute($p = [])
    {
        $GLOBALS['rowCapLog'][] = [$this->sql, $p];
        return true;
    }
    public function rowCount()
    {
        return 1;
    }
    public function fetch()
    {
        return false;
    }
    public function closeCursor()
    {
    }
}
/** A link whose prepare() hands out a recording statement. */
class RowCapLink
{
    public function prepare($sql)
    {
        $st = new RowCapStatement();
        $st->sql = $sql;
        return $st;
    }
}
/** The DB the managers read through FOGBase::$DB. */
class RowCapDb
{
    public function link()
    {
        return new RowCapLink();
    }
}
FogTestHarness::setStatic('FOGBase', 'DB', new RowCapDb());

$base = new \ReflectionClass(NetworkRowManager::class);
$t->check('NetworkRowManager is abstract', $base->isAbstract());

$lifted = ['setEnabled', 'remove', 'find', 'setStates'];
foreach ($lifted as $name) {
    $t->check(
        'NetworkRowManager declares ' . $name . '()',
        $base->hasMethod($name)
        && NetworkRowManager::class === $base->getMethod($name)->class
    );
}

$managers = [
    NetworkReservationManager::class => 'nr',
    NetworkScopeManager::class => 'ns',
    NetworkDnsRecordManager::class => 'ndr',
];
foreach ($managers as $class => $prefix) {
    $rc = new \ReflectionClass($class);
    $short = $rc->getShortName();
    $t->check(
        $short . ' extends NetworkRowManager',
        $rc->isSubclassOf(NetworkRowManager::class)
    );
    $t->check(
        $short . ' sets its column prefix',
        $prefix === $rc->getConstant('PREFIX')
    );
    foreach ($lifted as $name) {
        // The one declared exception: a scope's find() reads its nodes too.
        if (NetworkScopeManager::class === $class && 'find' === $name) {
            continue;
        }
        $t->check(
            $short . ' does not redeclare ' . $name . '()',
            NetworkRowManager::class === $rc->getMethod($name)->class
        );
    }
    $t->check(
        $short . ' does not redeclare MAX_MESSAGE',
        NetworkRowManager::class === $rc->getReflectionConstant('MAX_MESSAGE')
            ->getDeclaringClass()->getName()
    );
    // The base reads these through static::, so an empty one gives broken SQL.
    // PREFIX is pinned to its exact value above.
    $t->check(
        $short . ' sets a non-empty COLUMNS',
        '' !== (string)$rc->getConstant('COLUMNS')
    );
    $t->check(
        $short . ' sets a non-empty $tablename',
        '' !== (string)$rc->getDefaultProperties()['tablename']
    );
    $t->check(
        $short . ' does not redeclare _nextUpdate()',
        NetworkRowManager::class === $rc->getMethod('_nextUpdate')->class
    );
}

// ---- The SQL, pinned to the literal text it had before the lift -----------
// These strings are copied from the three managers as they were on
// origin/dev-branch, not built from the new code. The *-db tests run the SQL
// on a server, and they SKIP without FOG_TEST_DSN.
$now = '2026-01-01 00:00:00';
$long = str_repeat('x', 2000);
$msg = str_repeat('x', 1024);
$next = [
    'nr' => 'IF(`nrUpdatedAt` >= ?, `nrUpdatedAt` + INTERVAL 1 SECOND, ?)',
    'ns' => 'IF(`nsUpdatedAt` >= ?, `nsUpdatedAt` + INTERVAL 1 SECOND, ?)',
    'ndr' => 'IF(`ndrUpdatedAt` >= ?, `ndrUpdatedAt` + INTERVAL 1 SECOND, ?)',
];
$expected = [
    NetworkReservationManager::class => [
        ['UPDATE `networkReservations` SET `nrEnabled` = ?,`nrState` = ?,'
            . '`nrMessage` = ?,`nrUpdatedAt` = ' . $next['nr']
            . ' WHERE `nrID` = ?', [1, 'pending', '', $now, $now, 7]],
        ['DELETE FROM `networkReservations` WHERE `nrID` = ?', [7]],
        ['SELECT `nrID`,`nrFamily`,`nrClient`,`nrAddress`,`nrHostname`,'
            . '`nrHostID`,`nrEnabled`,`nrState`,`nrMessage`,`nrUpdatedAt`'
            . ' FROM `networkReservations` WHERE `nrID` = ?', [7]],
        ['UPDATE `networkReservations` SET `nrState` = ?,`nrMessage` = ?'
            . ' WHERE `nrID` = ? AND `nrUpdatedAt` <=> ?',
            ['failed', $msg, 7, null]],
    ],
    NetworkScopeManager::class => [
        ['UPDATE `networkScopes` SET `nsEnabled` = ?,`nsState` = ?,'
            . '`nsMessage` = ?,`nsUpdatedAt` = ' . $next['ns']
            . ' WHERE `nsID` = ?', [1, 'pending', '', $now, $now, 7]],
        ['DELETE FROM `networkScopes` WHERE `nsID` = ?', [7]],
        ['SELECT `nsID`,`nsName`,`nsDescription`,`nsVLAN`,`nsKind`,'
            . '`nsInterface`,`nsNetwork`,`nsPrefix`,`nsRangeStart`,`nsRangeEnd`,'
            . '`nsRouter`,`nsDNS`,`nsLeaseTime`,`nsEnabled`,`nsState`,'
            . '`nsMessage`,`nsUpdatedAt`,`nsRegProfileID`,`nsFamily`,`nsBootFiles`,'
            . '`nsStorageGroupID`'
            . ' FROM `networkScopes` WHERE `nsID` = ?', [7]],
        ['UPDATE `networkScopes` SET `nsState` = ?,`nsMessage` = ?'
            . ' WHERE `nsID` = ? AND `nsUpdatedAt` <=> ?',
            ['failed', $msg, 7, null]],
    ],
    NetworkDnsRecordManager::class => [
        ['UPDATE `networkDnsRecords` SET `ndrEnabled` = ?,`ndrState` = ?,'
            . '`ndrMessage` = ?,`ndrUpdatedAt` = ' . $next['ndr']
            . ' WHERE `ndrID` = ?', [1, 'pending', '', $now, $now, 7]],
        ['DELETE FROM `networkDnsRecords` WHERE `ndrID` = ?', [7]],
        ['SELECT `ndrID`,`ndrType`,`ndrName`,`ndrValue`,`ndrValue6`,'
            . '`ndrEnabled`,`ndrState`,`ndrMessage`,`ndrUpdatedAt`'
            . ' FROM `networkDnsRecords` WHERE `ndrID` = ?', [7]],
        ['UPDATE `networkDnsRecords` SET `ndrState` = ?,`ndrMessage` = ?'
            . ' WHERE `ndrID` = ? AND `ndrUpdatedAt` <=> ?',
            ['failed', $msg, 7, null]],
    ],
];
foreach ($managers as $class => $prefix) {
    $rc = new \ReflectionClass($class);
    $m = $rc->newInstanceWithoutConstructor();
    $GLOBALS['rowCapLog'] = [];
    $m->setEnabled(7, true, $now);
    $m->remove(7);
    $m->find(7);
    $m->setStates(
        [7 => ['state' => 'failed', 'message' => $long, 'updatedAt' => null]]
    );
    $t->check(
        $rc->getShortName() . ': setEnabled, remove, find and setStates '
        . 'prepare and execute the pre-lift SQL and parameters',
        $expected[$class] === $GLOBALS['rowCapLog']
    );
    if ($expected[$class] !== $GLOBALS['rowCapLog']) {
        fwrite(STDERR, var_export($GLOBALS['rowCapLog'], true) . "\n");
    }
    $threw = false;
    try {
        $m->setStates([7 => ['state' => 'bogus', 'message' => '', 'updatedAt' => null]]);
    } catch (\InvalidArgumentException $e) {
        $threw = 'state' === $e->getMessage();
    }
    $t->check($rc->getShortName() . ': setStates() refuses an unknown state', $threw);
}

// ---- duplicateField(): the key text each manager maps ---------------------
$dup = function ($code, $text) {
    $e = new \PDOException('x');
    $e->errorInfo = ['23000', $code, $text];
    return $e;
};
$t->check(
    'NetworkReservationManager::duplicateField() maps its keys',
    'client' === NetworkReservationManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'nrClient'"))
    && 'address' === NetworkReservationManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'nrAddress'"))
    && '' === NetworkReservationManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'other'"))
    && '' === NetworkReservationManager::duplicateField($dup(1048, "key 'nrClient'"))
    && '' === NetworkReservationManager::duplicateField(new \RuntimeException('nrClient'))
);
$t->check(
    'NetworkScopeManager::duplicateField() maps its keys',
    'name' === NetworkScopeManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'nsName'"))
    && 'network' === NetworkScopeManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'nsNetwork'"))
    && '' === NetworkScopeManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'other'"))
    && '' === NetworkScopeManager::duplicateField($dup(1048, "key 'nsName'"))
    && '' === NetworkScopeManager::duplicateField(new \RuntimeException('nsName'))
);
$t->check(
    'NetworkDnsRecordManager::duplicateField() maps its key',
    'name' === NetworkDnsRecordManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'ndrTypeName'"))
    && '' === NetworkDnsRecordManager::duplicateField($dup(1062, "Duplicate entry 'a' for key 'other'"))
    && '' === NetworkDnsRecordManager::duplicateField($dup(1048, "key 'ndrTypeName'"))
    && '' === NetworkDnsRecordManager::duplicateField(new \RuntimeException('ndrTypeName'))
);

$t->finish();
