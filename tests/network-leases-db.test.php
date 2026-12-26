<?php
/**
 * NetworkLeaseManager against a real database: the schema step runs, a
 * server's rows are replaced in one transaction, and a lease is matched to a
 * FOG host by MAC.
 *
 * #2267 phase 2. A fake database answers the SQL the manager sends and so
 * cannot say whether that SQL is valid. This one runs it. Like
 * tests/schema-executes.test.php it needs a server, and with no FOG_TEST_DSN
 * it prints SKIP and exits 0, which run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-leases-db.test.php
 *
 * It makes its own scratch database and drops it. Only the tables the
 * manager reads are made: networkLeases from the schema step itself, and
 * hosts, hostMAC and tasks from the schema manifest.
 *
 * Usage: php tests/network-leases-db.test.php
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

use FOG\Items\User;
use FOG\Managers\NetworkLeaseManager;
use FOG\Managers\TaskManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the lease SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netleases_' . getmypid();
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

FogTestHarness::boot('network-leases-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
// The manager's own SELECTs go through query()/fetch()/get(); answer them
// from the real connection.
$fake->responder = function ($sql) use ($pdo) {
    // Anything else (the hook event lookup) falls through to the fake.
    return false === strpos($sql, 'networkLeases')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// An administrator ('*'), so no site scope narrows the host match.
$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 488\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 488 not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[1] . ';');
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int NOT NULL AUTO_INCREMENT, '
    . '`settingKey` varchar(255) NOT NULL, `settingDesc` longtext, '
    . '`settingValue` longtext, `settingCategory` varchar(255), '
    . 'PRIMARY KEY (`settingID`), UNIQUE KEY `settingKey` (`settingKey`))'
);
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
// Run twice: the step must be safe to run again.
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$settings = $pdo->query(
    "SELECT `settingKey`,`settingValue` FROM `globalSettings` WHERE `settingKey` LIKE 'FOGNETSERVICES%' ORDER BY 1"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'the step inserts the four settings once, with their defaults (last read empty), and again changes nothing',
    $settings === [
        'FOGNETSERVICESDEVICEOUTPUT' => '/dev/tty3',
        'FOGNETSERVICESLASTREAD' => '',
        'FOGNETSERVICESLOGFILENAME' => 'fognetworkservices.log',
        'FOGNETSERVICESSLEEPTIME' => '60',
    ]
);
// hosts and tasks come from the schema manifest, not hand-written: a
// hand-written tasks table once named its state column `taskState`, the query
// did the same, and the test passed while the page failed on every real
// server, where the column is `taskStateID` (#2313 phase 6).
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hosts']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['tasks']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostMAC']['create']));
$pdo->exec(
    "INSERT INTO `hosts` (`hostName`,`hostIP`) VALUES ('labpc01','10.0.0.5'),('labpc02','10.0.0.6'),('noip','')"
);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`) VALUES "
    . "(1,'02:00:00:aa:bb:01'),(2,'02:00:00:AA:BB:02')"
);

$lease = function ($addr, $mac, $host, $expires, $family = 'v4') {
    return [
        'family' => $family,
        'address' => $addr,
        'mac' => $mac,
        'duid' => '',
        'hostname' => $host,
        'expires' => $expires,
        'engine' => 'dnsmasq',
    ];
};
$mgr = new NetworkLeaseManager();

$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkLeases`')->fetchColumn();
};
$removed = $mgr->replaceAll(
    'fog1',
    [
        $lease('192.0.2.50', '02:00:00:aa:bb:01', 'labpc01', 1796000000),
        $lease('192.0.2.51', '02:00:00:aa:bb:02', '', null),
        $lease('192.0.2.52', '02:00:00:aa:bb:99', 'stranger', 1796000100),
    ],
    '2026-11-30 12:00:00'
);
$t->check('the first replace removes nothing and leaves 3 rows', 0 === $removed && 3 === $count());

// A stale row from a server that was renamed, written by an earlier pass.
$pdo->exec(
    "INSERT INTO `networkLeases` (`nlServer`,`nlFamily`,`nlAddress`,`nlEngine`) "
    . "VALUES ('old-name','v4','198.51.100.5','dnsmasq')"
);
$t->check('a row of another server name is in the table', 4 === $count());

// A second pass replaces the WHOLE table, the old-name row too.
$removed = $mgr->replaceAll(
    'fog1',
    [$lease('192.0.2.50', '02:00:00:aa:bb:01', 'labpc01-new', 1796000500)],
    '2026-11-30 12:01:00'
);
$t->check('the second replace reports the 4 rows it removed', 4 === $removed);
$t->check(
    'and leaves exactly the new row, so a retired or renamed server leaves none behind',
    1 === $count()
    && 'fog1' === $pdo->query('SELECT `nlServer` FROM `networkLeases`')->fetchColumn()
);

// A failed insert leaves the old rows: one bad row (an engine longer than
// its column, under a strict mode) rolls the delete back too.
$pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
$bad = $lease('192.0.2.60', '02:00:00:aa:bb:03', 'x', null);
$bad['engine'] = str_repeat('e', 100);
$threw = false;
try {
    $mgr->replaceAll('fog1', [$bad], '2026-11-30 12:02:00');
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('a failing insert throws', $threw);
$t->check('and rolls the delete back, so the old row is still there', 1 === $count());

// Expires are stored as storage-zone datetimes, and NULL stays NULL.
$mgr->replaceAll(
    'fog1',
    [
        $lease('192.0.2.70', '', '', 1796000000),
        $lease('192.0.2.71', '', '', null),
    ],
    '2026-11-30 12:03:00'
);
$exp = $pdo->query(
    "SELECT `nlAddress`,`nlExpires` FROM `networkLeases` ORDER BY 1"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'a unix expiry becomes a datetime and no expiry stays NULL',
    '192.0.2.71' === array_keys($exp)[1] && null === $exp['192.0.2.71']
    && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)$exp['192.0.2.70'])
);
$t->check('an empty list empties the table', 2 === $mgr->replaceAll('fog1', []) && 0 === $count());

// Host matching, in one query, case-insensitive.
$mgr->replaceAll(
    'fog1',
    [
        $lease('192.0.2.50', '02:00:00:aa:bb:01', 'labpc01', null),
        $lease('192.0.2.51', '02:00:00:aa:bb:02', '', null),
        $lease('192.0.2.52', '02:00:00:aa:bb:99', 'stranger', null),
    ],
    '2026-11-30 12:04:00'
);
$hosts = $mgr->hostsByMAC(['02:00:00:aa:bb:01', '02:00:00:aa:bb:02', '02:00:00:aa:bb:99', '', '02:00:00:aa:bb:01']);
$t->check(
    'hostsByMAC finds the two known MACs (one stored upper-case) and not the stranger',
    isset($hosts['02:00:00:aa:bb:01'], $hosts['02:00:00:aa:bb:02'])
    && !isset($hosts['02:00:00:aa:bb:99'])
    && 'labpc01' === $hosts['02:00:00:aa:bb:01']['name']
    && 2 === $hosts['02:00:00:aa:bb:02']['id']
);
$byAddress = function () use ($mgr) {
    $by = [];
    foreach ($mgr->listing() as $r) {
        $by[$r['address']] = $r;
    }
    return $by;
};
$by = $byAddress();
$t->check('listing() has the 3 leases, with the host name where one matches', 3 === count($by)
    && 'labpc01' === $by['192.0.2.50']['hostName']
    && 1 === $by['192.0.2.50']['hostID']
    && 2 === $by['192.0.2.51']['hostID']
    && 0 === $by['192.0.2.52']['hostID']
    && '' === $by['192.0.2.52']['hostName']
    && !$by['192.0.2.50']['hostHidden']
    && !$by['192.0.2.52']['hostHidden']);
// A temporary firmware host is hidden from an administrator too (#3146).
$pdo->exec('UPDATE `hosts` SET `hostMaintenanceOnly` = 1 WHERE `hostID` = 1');
$hosts = $mgr->hostsByMAC(['02:00:00:aa:bb:01', '02:00:00:aa:bb:02']);
$t->check(
    'a temporary firmware host is matched but has no id and no name, and the other host is as before',
    ['id' => 0, 'name' => '', 'visible' => false] === $hosts['02:00:00:aa:bb:01']
    && ['id' => 2, 'name' => 'labpc02', 'visible' => true] === $hosts['02:00:00:aa:bb:02']
);
$pdo->exec('UPDATE `hosts` SET `hostMaintenanceOnly` = 0 WHERE `hostID` = 1');

// A user who is not unrestricted sees only hosts Route::getIds() allows. The
// fake database answers it with no host id, so every host is out of scope.
// The MAC is still matched: a hidden host is not an unregistered one.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['settings.view']]);
$hosts = $mgr->hostsByMAC(['02:00:00:aa:bb:01', '02:00:00:aa:bb:02', '02:00:00:aa:bb:99']);
$t->check(
    'a scoped user: a host out of scope is matched but has no id and no name',
    isset($hosts['02:00:00:aa:bb:01'])
    && false === $hosts['02:00:00:aa:bb:01']['visible']
    && 0 === $hosts['02:00:00:aa:bb:01']['id']
    && '' === $hosts['02:00:00:aa:bb:01']['name']
    && !isset($hosts['02:00:00:aa:bb:99'])
);
$by = $byAddress();
$t->check(
    'a scoped user: listing() marks it hidden ("Not in your sites"), and the stranger is still just unregistered',
    $by['192.0.2.50']['hostHidden'] && 0 === $by['192.0.2.50']['hostID'] && '' === $by['192.0.2.50']['hostName']
    && !$by['192.0.2.52']['hostHidden']
);
// The DHCP Scopes counts read the same decision (#2313). The scoped user gets
// no host address: Route::getIds() allows none here.
$t->check('a scoped user: hostAddresses() returns no host', [] === $mgr->hostAddresses());
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec('UPDATE `hosts` SET `hostSiteScopeID` = 4 WHERE `hostID` IN (2, 3)');
$t->check('a scoped user: hostPins() returns no host', [] === $mgr->hostPins());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check(
    'an unrestricted user: hostAddresses() returns each host with an address, not the one without',
    [1 => '10.0.0.5', 2 => '10.0.0.6'] === $mgr->hostAddresses()
);
$t->check(
    'an unrestricted user: hostPins() returns each pinned host, also one with no address',
    [2 => 4, 3 => 4] === $mgr->hostPins()
);

// activeTaskHostIDs(): states 0 to 3 count (queued, checked in, in progress);
// complete, failed and canceled do not.
$pdo->exec(
    'INSERT INTO `tasks` (`taskTypeID`,`taskHostID`,`taskStateID`) VALUES '
    . '(1,1,0),(1,1,2),(1,2,3),(1,2,4),(1,2,5),(1,2,6),(1,1,1)'
);
$active = (new TaskManager())->activeTaskHostIDs();
sort($active);
$t->check(
    'activeTaskHostIDs(): one host ID per task in a state 0 to 3, none for a finished one',
    [1, 1, 1, 2] === $active
);

// activeAddresses(): the pool usage count. A lease with no expiry and a lease
// that expires after $now count; one that has expired and one of the other
// family do not. No LIMIT applies.
$mgr->replaceAll(
    'fog1',
    [
        $lease('192.0.2.80', '', '', null),
        $lease('192.0.2.81', '', '', 1796000000),
        $lease('192.0.2.82', '', '', 1700000000),
        $lease('2001:db8::80', '', '', null, 'v6'),
    ],
    '2026-11-30 12:06:00'
);
// Between the two unix expiries, in the storage zone replaceAll() wrote them in.
$mid = (new \DateTime('@1750000000'))
    ->setTimezone(NetworkLeaseManager::storageTimeZone())
    ->format('Y-m-d H:i:s');
$active = $mgr->activeAddresses('v4', $mid);
sort($active);
$t->check(
    'activeAddresses(v4): the NULL-expiry and the future lease, not the past one, not v6',
    ['192.0.2.80', '192.0.2.81'] === $active
);
$t->check(
    'activeAddresses(v6): only the v6 lease',
    ['2001:db8::80'] === $mgr->activeAddresses('v6', $mid)
);
$t->check(
    'activeAddresses(v4) with the default now: the past lease is out, NULL stays in',
    in_array('192.0.2.80', $mgr->activeAddresses('v4'), true)
    && !in_array('192.0.2.82', $mgr->activeAddresses('v4'), true)
);

// currentByMAC(): Reserve a group (#2267 slice 4). The leases that have not
// expired, of the MACs asked for: NULL first, then the latest expiry; an
// expired lease and a MAC not asked for are left out.
$mgr->replaceAll(
    'fog1',
    [
        $lease('192.0.2.90', '02:00:00:aa:cc:01', '', 1796000000),
        $lease('192.0.2.91', '02:00:00:aa:cc:01', '', null),
        $lease('192.0.2.92', '02:00:00:aa:cc:02', '', 1700000000),
        $lease('192.0.2.93', '02:00:00:aa:cc:03', '', null),
        $lease('2001:db8::90', '02:00:00:aa:cc:01', '', null, 'v6'),
    ],
    '2026-11-30 12:07:00'
);
$cur = $mgr->currentByMAC(['02:00:00:aa:cc:01', '02:00:00:aa:cc:02'], $mid);
$v4 = array_values(array_filter($cur, function ($r) {
    return 'v4' === $r['family'];
}));
$t->check(
    'currentByMAC(): the NULL-expiry lease of a MAC comes before its dated one, an expired lease and an unasked MAC are out',
    ['192.0.2.91', '192.0.2.90'] === array_column($v4, 'address')
    && !in_array('192.0.2.92', array_column($cur, 'address'), true)
    && !in_array('192.0.2.93', array_column($cur, 'address'), true)
);
$t->check(
    'currentByMAC(): a v6 lease of the MAC is returned with its family, for the caller to skip',
    in_array('v6', array_column($cur, 'family'), true)
);
$t->check('currentByMAC(): no MAC asks for no query and returns nothing', [] === $mgr->currentByMAC([]));

// The cap: total() is the real count, listing() stops at MAX_LISTED, and what
// is dropped is what expires first. NULL (never) comes first.
$many = [];
$n = NetworkLeaseManager::MAX_LISTED + 5;
for ($i = 0; $i < $n; $i++) {
    // Expiry rises with $i, so the 5 oldest ($i 0..4) are the ones cut.
    $many[] = $lease('10.0.' . intdiv($i, 250) . '.' . ($i % 250), '', '', 1796000000 + $i);
}
$many[] = $lease('192.0.2.200', '', '', null);
$mgr->replaceAll('fog1', $many, '2026-11-30 12:05:00');
$listed = $mgr->listing();
$t->check(
    'total() counts every lease (' . ($n + 1) . '), listing() returns MAX_LISTED of them',
    $n + 1 === $mgr->total() && NetworkLeaseManager::MAX_LISTED === count($listed)
);
$addrs = array_column($listed, 'address');
$t->check(
    'the lease that never expires is listed first, then the one expiring last',
    '192.0.2.200' === $addrs[0]
    && '10.0.' . intdiv($n - 1, 250) . '.' . (($n - 1) % 250) === $addrs[1]
);
// 20006 leases, 20000 listed: the 6 with the earliest expiry ($i 0 to 5) are
// the ones cut.
$t->check(
    'and the cut ones are the 6 that expire first',
    !in_array('10.0.0.0', $addrs, true) && !in_array('10.0.0.5', $addrs, true)
    && in_array('10.0.0.6', $addrs, true)
);

$t->finish();
