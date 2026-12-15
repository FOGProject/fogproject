<?php
/**
 * HostNetworkNeighborManager::sessionLinks() against a real database
 * (#2477, phase 3).
 *
 * The multicast session page shows each host's switch and port from the
 * row on its primary MAC. A fake database answers the SQL the manager sends
 * and so cannot say whether the join, the LOWER() compare and the row choice
 * work. This one runs them. Like tests/network-leases-db.test.php it needs a
 * server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/multicast-session-topology-db.test.php
 *
 * It makes its own scratch database and drops it. hostNetworkNeighbor and
 * hostMAC come from the schema manifest.
 *
 * Usage: php tests/multicast-session-topology-db.test.php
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

use FOG\Items\HostNetworkNeighbor;
use FOG\Managers\HostNetworkNeighborManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the session link SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_mcsesstopo_' . getmypid();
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

FogTestHarness::boot('multicast-session-topology-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
// The manager's statement runs on the real connection, with its bound values.
$fake->responder = function ($sql, $params) use ($pdo) {
    // Anything else (the hook event lookup) falls through to the fake.
    if (false === strpos($sql, 'hostNetworkNeighbor')) {
        return null;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
};
$t = new FogChecks();

/**
 * How many hostNetworkNeighbor statements the fake has sent since $from.
 *
 * @param RealLinkDb $fake the database
 * @param int        $from the log position to count from
 *
 * @return int
 */
function linkStatements(RealLinkDb $fake, int $from)
{
    $n = 0;
    foreach (array_slice($fake->log, $from) as $sql) {
        if (false !== strpos($sql, 'hostNetworkNeighbor')) {
            $n++;
        }
    }
    return $n;
}

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostNetworkNeighbor']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostMAC']['create']));

// Host 21: the primary MAC is upper case in hostMAC, lower case in the
// report. A "No LLDP heard" row comes first (lower hnnID), then the heard one.
// Host 22: a second NIC (:99) has a heard row with a lower hnnID than the
// primary row. Host 23: no rows. Host 24: a neighbor that sent only Autoneg.
$pdo->exec(
    'INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`,`hmPrimary`) VALUES '
    . "(21,'AA:BB:CC:00:00:01',1),"
    . "(22,'aa:bb:cc:00:00:02',1),"
    . "(22,'aa:bb:cc:00:00:99',0),"
    . "(23,'aa:bb:cc:00:00:03',1),"
    . "(24,'aa:bb:cc:00:00:04',1)"
);
$pdo->exec(
    'INSERT INTO `hostNetworkNeighbor` (`hnnID`,`hnnHostID`,`hnnInterface`,'
    . '`hnnMAC`,`hnnSpeed`,`hnnProtocol`,`hnnChassisID`,`hnnSysName`,'
    . '`hnnPortID`,`hnnPVID`,`hnnAutoneg`,`hnnDate`) VALUES '
    . "(1,21,'eth0','aa:bb:cc:00:00:01',1000,'','','','',NULL,NULL,'2026-12-07 09:14:02'),"
    . "(2,21,'eth0','aa:bb:cc:00:00:01',1000,'LLDP','00:11:22:33:44:55','SW-C0936','Gi1/0/1',30,NULL,'2026-12-07 09:14:02'),"
    . "(3,22,'eth1','aa:bb:cc:00:00:99',1000,'LLDP','00:11:22:33:44:66','SW-OTHER','Gi9/0/9',NULL,NULL,'2026-12-07 09:14:02'),"
    . "(4,22,'eth0','aa:bb:cc:00:00:02',100,'LLDP','00:11:22:33:44:55','SW-C0936','Gi1/0/2',30,NULL,'2026-12-07 09:14:02'),"
    . "(5,24,'eth0','aa:bb:cc:00:00:04',NULL,'','','','',NULL,0,'2026-12-07 09:14:02')"
);

$from = count($fake->log);
$links = HostNetworkNeighborManager::sessionLinks([21, 22, 23, 24, 0, -1]);

$t->check('one statement serves every host', 1 === linkStatements($fake, $from));
$t->check(
    'host 21: the case-mixed MACs join, and the heard row wins over No LLDP heard',
    'Gi1/0/1' === ($links[21]['portID'] ?? null)
    && 'SW-C0936' === HostNetworkNeighbor::switchLabel($links[21] ?? [])
);
$t->check(
    'host 22: the primary-MAC row Gi1/0/2, not the second NIC row',
    'Gi1/0/2' === ($links[22]['portID'] ?? null)
);
$t->check('host 23: no row, so it is absent', !array_key_exists(23, $links));
$t->check(
    'host 24: a neighbor that sent only Autoneg shows Unknown switch',
    'Unknown switch' === HostNetworkNeighbor::switchLabel($links[24] ?? [])
);
$t->check(
    // Compared as text: PDO returns an int on PHP 8.1 and later, and a
    // string on PHP 7.4 (CI's schema job). Either is the raw number.
    'speed is the raw number, not a label',
    '100' === (string)($links[22]['speed'] ?? '')
);
$t->check(
    'the row carries its common names: pvid, date and hostID',
    '30' === (string)($links[22]['pvid'] ?? '')
    && '2026-12-07 09:14:02' === ($links[22]['date'] ?? null)
    && 22 === (int)($links[22]['hostID'] ?? 0)
);
$t->check('only hosts 21, 22 and 24 are in the result', [21, 22, 24] === array_keys($links));

$from = count($fake->log);
$t->check(
    'no host id runs no statement',
    [] === HostNetworkNeighborManager::sessionLinks([0, -3])
    && 0 === linkStatements($fake, $from)
);

$t->finish();
