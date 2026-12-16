<?php
/**
 * Adding a storage node address never overwrites an address another request
 * just added (#2928, scorecard row 76).
 *
 * THE BUG THIS GUARDS. StorageNodeManagement::storagenodeAddressesPost()
 * saved the new NodeAddress with the upsert (INSERT ... ON DUPLICATE KEY
 * UPDATE) on the unique key (node, address). NodeAddress::save() refuses an
 * address the node already holds, but only before the INSERT: an address added
 * in between was not refused. The upsert overwrote the rival's interface and
 * the page answered success.
 *
 * Now the save is a plain INSERT, and a clash answers the text save() already
 * gives, "This storage node already has that address". The rival row keeps its
 * interface.
 *
 * This drives the real storagenodeAddressesPost() against a real scratch
 * database (tests/lib/api-write-safety-db.php), in process. The control runs
 * first: the race seam in tests/lib/api-route-cgi.php fires once per process.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/node-address-add-race-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node address add race: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('node-address-add-race-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$nodeID = 5;
$page = new \FOG\Pages\StorageNodeManagement();
$obj = new \ReflectionProperty($page, 'obj');
$obj->setAccessible(true);
$obj->setValue($page, (new \FOG\Items\StorageNode())->set('id', $nodeID));
$interfaceOf = static function ($address) use ($pdo, $nodeID) {
    $s = $pdo->prepare('SELECT `naInterface` FROM `nodeAddresses` WHERE `naStorageNodeID` = ? AND `naAddress` = ?');
    $s->execute([$nodeID, $address]);

    return $s->fetchColumn();
};
/**
 * Posts one address add and returns the exception text, '' on success.
 *
 * @param string $address   the address
 * @param string $interface the interface
 *
 * @return string
 */
$add = static function ($address, $interface) use ($page) {
    $GLOBALS['filter_input_fixture'][INPUT_POST] = [
        'addressaction' => 'add',
        'address' => $address,
        'interface' => $interface,
    ];
    try {
        $page->storagenodeAddressesPost();
    } catch (\Exception $e) {
        return $e->getMessage();
    }

    return '';
};

// Control: a free address is stored with its interface.
$answer = $add('10.20.30.40', 'eth-control');
$t->check('control: a free address is added (got: ' . $answer . ')', '' === $answer);
$t->check('control: it is stored with its interface', 'eth-control' === $interfaceOf('10.20.30.40'));

// The race, last: the address is free when save() checks it, held by a rival
// row when the INSERT runs.
putenv('SNAP_RACE_MATCH=/^\s*INSERT INTO `nodeAddresses`/');
putenv(
    'SNAP_RACE_SQL=INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`, `naInterface`) '
    . "VALUES (5, '10.20.30.41', 4, 'eth-rival')"
);
putenv('SNAP_RACE_OWN_CONN=1');
$answer = $add('10.20.30.41', 'eth-new');
putenv('SNAP_RACE_MATCH');
putenv('SNAP_RACE_SQL');
putenv('SNAP_RACE_OWN_CONN');
$t->check(
    'race: answers "already has that address" (got: ' . $answer . ')',
    'This storage node already has that address' === $answer
);
$t->check('race: the rival row keeps its interface', 'eth-rival' === $interfaceOf('10.20.30.41'));

$t->finish();
