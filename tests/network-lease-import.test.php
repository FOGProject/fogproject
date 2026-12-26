<?php
/**
 * The import of leases from an external DHCP server (forum 18347).
 *
 * A script on the external server POSTs its leases to /network/leases/import.
 * The rules pinned:
 *
 *  1. The body is read with a size limit BEFORE json_decode(): at most
 *     MAX_BODY + 1 bytes are read, and a longer body is refused.
 *  2. The source name is 1 to 64 characters of [A-Za-z0-9._-], and it may not
 *     be the name of FOG's own DHCP server (gethostname() or any nlServer of
 *     a row that is not an import), whatever its case.
 *  3. Each lease is checked: a bad address or MAC is skipped and counted.
 *  4. replaceImported() replaces one source's rows and no others; the
 *     master's replaceAll() keeps the imported rows.
 *  5. Every reader that describes FOG's own DHCP server ignores imported rows;
 *     only getnetleases() asks for them.
 *  6. The route is registered, maps to network.leaseimport, and that
 *     permission opens nothing else.
 *
 * The DB part needs a server and, with no FOG_TEST_DSN, prints SKIP for that
 * part only (the rest runs). Run it with a server to run it all:
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS=... \
 *   php tests/network-lease-import.test.php
 *
 * Usage: php tests/network-lease-import.test.php
 * Exit status 0 = pass or skip of the DB part, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Managers\NetworkLeaseManager;
use FOG\Net\LeaseImport;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('network-lease-import');
$fake = new class extends FogFakeDb {
    /** @var \PDO|null */
    public $real = null;

    /**
     * @return \PDO the real connection, when there is one
     */
    public function link()
    {
        return $this->real ?? parent::link();
    }
};
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};

// 1. The body is read with a limit. A stream that counts what is read from it.
class CountingStream
{
    /** @var int */
    public static $size = 0;
    /** @var int */
    public static $read = 0;
    /** @var int */
    private $_pos = 0;

    /**
     * @return int how many bytes the stream gave out so far
     */
    public static function bytesRead()
    {
        return self::$read;
    }

    public function stream_open($path, $mode, $options, &$opened)
    {
        $this->_pos = 0;
        return true;
    }

    public function stream_read($count)
    {
        $n = min($count, self::$size - $this->_pos);
        $this->_pos += $n;
        self::$read += $n;
        return $n > 0 ? str_repeat('a', $n) : '';
    }

    public function stream_eof()
    {
        return $this->_pos >= self::$size;
    }

    public function stream_stat()
    {
        return [];
    }
}
stream_wrapper_register('leasecount', 'CountingStream');
CountingStream::$size = LeaseImport::MAX_BODY + 5000000;
CountingStream::$read = 0;
$over = LeaseImport::readBody('leasecount://x');
$t->check(
    'a body over 8 MiB is refused (null)',
    null === $over
);
$t->check(
    'and no more than 8 MiB + 1 bytes (plus one 8 KiB stream chunk) were read from it, not the 13 MiB it holds',
    CountingStream::bytesRead() <= LeaseImport::MAX_BODY + 1 + 8192
);
CountingStream::$size = LeaseImport::MAX_BODY;
$exact = LeaseImport::readBody('leasecount://x');
$t->check(
    'a body of exactly 8 MiB is accepted',
    is_string($exact) && LeaseImport::MAX_BODY === strlen($exact)
);
CountingStream::$size = 10;
$t->check('a small body is returned whole', 'aaaaaaaaaa' === LeaseImport::readBody('leasecount://x'));
$t->check('php://input is empty under the CLI and reads as an empty string', '' === LeaseImport::readBody());

$route = fogRouteSource();
$start = strpos($route, 'public static function networkLeaseImport()');
$handler = false === $start ? '' : substr($route, $start, 3500);
$t->check(
    'the route reads the body (readBody) before it decodes it (json_decode), and answers 413 for an over-size one',
    '' !== $handler
    && false !== strpos($handler, 'LeaseImport::readBody()')
    && strpos($handler, 'LeaseImport::readBody()') < strpos($handler, 'json_decode')
    && false !== strpos($handler, 'HTTP_PAYLOAD_TOO_LARGE')
    && false === strpos($handler, '_requestBody()')
    && false === strpos($handler, 'php://input')
);
$t->check(
    'the route refuses more than MAX_LEASES with 413 before it checks a lease',
    false !== strpos($handler, 'LeaseImport::MAX_LEASES')
    && strpos($handler, 'LeaseImport::MAX_LEASES') < strpos($handler, 'LeaseImport::rows(')
);
$t->check(
    'the limits are 8 MiB and 20,000 leases',
    [8 * 1048576, 20000] === array_values(
        array_intersect_key(
            (new \ReflectionClass(LeaseImport::class))->getConstants(),
            ['MAX_BODY' => 1, 'MAX_LEASES' => 1]
        )
    )
);

// 2. The source name.
$reserved = ['fogmaster', 'fog1'];
$good = ['dhcp01.example.local', 'DHCP_01-a', str_repeat('a', 64), 'x'];
foreach ($good as $name) {
    $t->check('source "' . substr($name, 0, 20) . '" is allowed', '' === LeaseImport::sourceProblem($name, $reserved));
}
$bad = ['', str_repeat('a', 65), 'has space', "new\nline", 'semi;colon', 'ünï', '../x', "ok\n", 5, null, ['a']];
foreach ($bad as $name) {
    $t->check(
        'source ' . json_encode($name) . ' is refused',
        '' !== LeaseImport::sourceProblem($name, $reserved)
    );
}
$t->check(
    'a source equal to one of the FOG servers is refused, in any case',
    '' !== LeaseImport::sourceProblem('fog1', $reserved)
    && '' !== LeaseImport::sourceProblem('FOG1', $reserved)
    && '' !== LeaseImport::sourceProblem('FogMaster', $reserved)
    && '' === LeaseImport::sourceProblem('fog10', $reserved)
    && '' !== LeaseImport::sourceProblem('fog1.lab', $reserved)
    && '' !== LeaseImport::sourceProblem('FOG1.Other.Lab', $reserved)
    && '' !== LeaseImport::sourceProblem('fogmaster', ['FogMaster.example.lab'])
    && '' === LeaseImport::sourceProblem('fog1x.lab', $reserved)
);
// A storage node's hostname is usually an IP. Its first octet is not a
// label, so another address on the same LAN is not refused; the same
// address is.
$t->check(
    'an IP source is compared whole, never by its first octet',
    '' === LeaseImport::sourceProblem('10.0.0.5', ['10.0.0.9'])
    && '' === LeaseImport::sourceProblem('192.168.1.20', ['192.168.7.3', 'node2'])
    && '' !== LeaseImport::sourceProblem('10.0.0.9', ['10.0.0.9'])
);
$t->check(
    'the route reserves gethostname() and every nlServer that is not an import',
    false !== strpos($handler, 'gethostname()')
    && false !== strpos($handler, 'ownServerNames()')
    && false !== strpos($handler, 'sourceProblem(')
);
$t->check(
    'the route also reserves the name and hostname of every storage node',
    false !== strpos($handler, 'storageNodeNames()')
);

// 3. One lease.
$ok = LeaseImport::lease([
    'family' => 'v4',
    'address' => '10.20.0.15',
    'mac' => '00-11-22-33-44-AA',
    'hostname' => "  PC-101\x07\x1b[31m  ",
    'expires' => '2026-12-06T08:00:00Z',
]);
$t->check(
    'a v4 lease: MAC in lower-case colon form, hostname trimmed and cleaned, expiry a unix time',
    is_array($ok)
    && '00:11:22:33:44:aa' === $ok['mac']
    && 'PC-101[31m' === $ok['hostname']
    && 1796544000 === $ok['expires']
    && 'v4' === $ok['family'] && '10.20.0.15' === $ok['address']
);
$long = LeaseImport::lease(['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'aabbccddeeff', 'hostname' => str_repeat('h', 400)]);
$t->check('a hostname is cut to 255, and no expiry is null', 255 === strlen($long['hostname']) && null === $long['expires']);
$offset = LeaseImport::lease(['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'aabbccddeeff', 'expires' => '2026-12-06T10:00:00+02:00']);
$t->check('an expiry with an offset is the same instant', 1796544000 === $offset['expires']);
$v6 = LeaseImport::lease(['family' => 'v6', 'address' => '2001:DB8::1', 'duid' => '00:01:00:01:AA:bb', 'hostname' => 'x']);
$t->check(
    'a v6 lease needs no MAC and keeps a DUID, in lower case',
    is_array($v6) && '' === $v6['mac'] && '00:01:00:01:aa:bb' === $v6['duid'] && '2001:db8::1' === $v6['address']
);
$v6h = LeaseImport::lease(['family' => 'v6', 'address' => '2001:db8::2', 'duid' => '00-01-00-01-AA-bb']);
$t->check('a DUID with hyphens (Windows) is stored with colons', is_array($v6h) && '00:01:00:01:aa:bb' === $v6h['duid']);
$skips = [
    'a bad v4 address' => ['family' => 'v4', 'address' => '10.0.0.999', 'mac' => 'aabbccddeeff'],
    'a v6 address in a v4 lease' => ['family' => 'v4', 'address' => '2001:db8::1', 'mac' => 'aabbccddeeff'],
    'a v4 address in a v6 lease' => ['family' => 'v6', 'address' => '10.0.0.1'],
    'a v4 lease with no MAC' => ['family' => 'v4', 'address' => '10.0.0.1'],
    'a MAC that is too short' => ['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'aa:bb:cc'],
    'a MAC that is not hex' => ['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'zz:bb:cc:dd:ee:ff'],
    'an unknown family' => ['family' => 'v5', 'address' => '10.0.0.1', 'mac' => 'aabbccddeeff'],
    'a lease that is not an object' => 'string',
];
foreach ($skips as $label => $lease) {
    $t->check($label . ' is skipped', null === LeaseImport::lease($lease));
}
// An expiry that cannot be read keeps the lease and stores no expiry.
foreach ([
    'an expiry that is not ISO 8601' => 'tomorrow',
    'an expiry with no offset' => '2026-12-06T08:00:00',
    'an expiry that is not a string' => 12345,
    'an expiry that is not a date' => '2026-99-99T99:99:99Z',
    'an expiry PHP would roll over (Feb 31)' => '2026-02-31T00:00:00Z',
    'an expiry with hour 24' => '2026-12-06T24:00:00Z',
] as $label => $value) {
    $kept = LeaseImport::lease(['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'aabbccddeeff', 'expires' => $value]);
    $t->check(
        $label . ' keeps the lease with no expiry',
        is_array($kept) && '10.0.0.1' === $kept['address'] && null === $kept['expires']
    );
}
list($rows, $skipped) = LeaseImport::rows([
    ['family' => 'v4', 'address' => '10.0.0.1', 'mac' => 'aabbccddeeff'],
    ['family' => 'v4', 'address' => 'nope', 'mac' => 'aabbccddeeff'],
    ['family' => 'v4', 'address' => '10.0.0.2', 'mac' => 'xx'],
]);
$t->check('rows() keeps the good lease and counts the 2 skipped', 1 === count($rows) && 2 === $skipped);

// 6. The route, its permission, and what the permission opens.
$t->check(
    'the route name resolves to network.leaseimport',
    'network.leaseimport' === Authorization::resolveApiPermission('networkleaseimport')
);
$t->check(
    "the 'network' node holds the action 'leaseimport'",
    in_array('leaseimport', Authorization::coreRegistry()['network'] ?? [], true)
);
class LeaseImportRouteCollector extends \FastRoute\RouteCollector
{
    public $routes = [];

    public function addRoute($httpMethod, $route, $handler)
    {
        $this->routes[] = [(array)$httpMethod, (string)$route, is_array($handler) ? ($handler['name'] ?? null) : null];
    }
}
$collector = new LeaseImportRouteCollector(
    new \FastRoute\RouteParser\Std(),
    new \FastRoute\DataGenerator\GroupCountBased()
);
$defineRoutes = new \ReflectionMethod(FOG\Router\Route::class, 'defineRoutes');
$defineRoutes->setAccessible(true);
$defineRoutes->invoke(null, $collector);
$found = array_values(array_filter($collector->routes, function ($r) {
    return 'networkleaseimport' === $r[2];
}));
$t->check(
    'POST /network/leases/import is registered once, as networkleaseimport',
    1 === count($found) && ['POST'] === $found[0][0] && '/network/leases/import' === $found[0][1]
);
$doc = FOG\Router\OpenAPI::document();
$t->check(
    'the OpenAPI document lists the route, with a request body, and 200, 400 and 413',
    isset($doc['paths']['/network/leases/import']['post']['requestBody'])
    && isset($doc['paths']['/network/leases/import']['post']['responses']['200'])
    && isset($doc['paths']['/network/leases/import']['post']['responses']['400'])
    && isset($doc['paths']['/network/leases/import']['post']['responses']['413'])
);
// An account with only network.leaseimport.
$actor = (new User())->set('id', 7)->set('name', 'importer');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $actor);
}
FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['network.leaseimport']]);
$need = Authorization::resolveApiPermission('networkleaseimport');
$t->check('an account with only network.leaseimport holds the permission the route needs', Authorization::can($need));
$denied = [
    'GET /host' => Authorization::resolveApiPermission('list', 'host'),
    'POST /host' => Authorization::resolveApiPermission('create', 'host'),
    'POST /image/{id}/verify' => Authorization::resolveApiPermission('imageverify'),
    'GET /system/export' => Authorization::resolveApiPermission('export'),
];
foreach ($denied as $label => $perm) {
    $t->check(
        'and is refused by ' . $label . ' (needs ' . var_export($perm, true) . ')',
        null !== $perm && !Authorization::can($perm)
    );
}
FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['host.view', 'host.create', 'settings.edit', 'settings.view']]);
$t->check('an account without network.leaseimport (even with host and settings rights) is refused by the route', !Authorization::can($need));

// 5. Every other reader ignores the imported rows: the page code.
$page = $src('src/Pages/NetworkManagement.php');
$t->check(
    'only getnetleases() asks for the imported rows: one listing(true), and the relay diagnostics call listing() with no argument',
    1 === substr_count($page, 'listing(true)')
    && 1 === substr_count($page, '$manager->listing(true)')
    && 1 === substr_count($page, 'NetworkLeaseManager())->listing()')
);
$t->check(
    'getnetleases() sends engine and hostHidden with each row',
    false !== strpos($page, "'engine' => \$lease['engine']")
    && false !== strpos($page, "'hostHidden' => \$lease['hostHidden']")
);

// The DB part.
$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the lease import SQL is not run\n";
    $t->finish();
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}
$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_leaseimport_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
// A transaction a defect leaves open would hold a metadata lock and hang the
// DROP below. Fail fast instead.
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
$fake->real = $pdo;
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkLeases')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$adminUser = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $adminUser);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$schema = $src('commons/schema.php');
if (!preg_match('/\n\/\/ 488\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 488 not found in schema.php\n");
    exit(1);
}
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int NOT NULL AUTO_INCREMENT, '
    . '`settingKey` varchar(255) NOT NULL, `settingDesc` longtext, '
    . '`settingValue` longtext, `settingCategory` varchar(255), '
    . 'PRIMARY KEY (`settingID`), UNIQUE KEY `settingKey` (`settingKey`))'
);
foreach (eval('return ' . $m[1] . ';') as $sql) {
    $pdo->exec($sql);
}
$manifest = require $web . '/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hosts']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostMAC']['create']));
$pdo->exec("INSERT INTO `hosts` (`hostName`,`hostIP`) VALUES ('labpc01','10.0.0.5')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`) VALUES (1,'02:00:00:aa:bb:01')");

$own = function ($addr, $mac, $family = 'v4', $expires = null) {
    return [
        'family' => $family, 'address' => $addr, 'mac' => $mac, 'duid' => '',
        'hostname' => 'own', 'expires' => $expires, 'engine' => 'dnsmasq',
    ];
};
$imp = function ($addr, $mac, $family = 'v4', $expires = null) {
    return [
        'family' => $family, 'address' => $addr, 'mac' => $mac, 'duid' => '',
        'hostname' => 'imp', 'expires' => $expires,
    ];
};
$mgr = new NetworkLeaseManager();
$count = function ($where = '1') use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `networkLeases` WHERE $where")->fetchColumn();
};

$mgr->replaceAll('fog1', [$own('192.0.2.10', '02:00:00:aa:bb:01'), $own('192.0.2.11', '02:00:00:aa:bb:02')], '2026-12-05 10:00:00');
$n = $mgr->replaceImported('dhcp01', [$imp('10.20.0.15', '00:11:22:33:44:55', 'v4', 1796544000), $imp('10.20.0.16', '00:11:22:33:44:56')], '2026-12-05 10:01:00');
$t->check('replaceImported() returns the 2 rows it inserted', 2 === $n);
$t->check(
    'the rows are stored with nlEngine import and the source name in nlServer',
    2 === $count("`nlEngine` = 'import' AND `nlServer` = 'dhcp01'") && 4 === $count()
);
$exp = $pdo->query("SELECT `nlExpires` FROM `networkLeases` WHERE `nlAddress` = '10.20.0.15'")->fetchColumn();
$expect = (new \DateTime('@1796544000'))->setTimezone(NetworkLeaseManager::storageTimeZone())->format('Y-m-d H:i:s');
$t->check('the expiry is stored in the storage zone, and no expiry is NULL', $expect === $exp
    && null === $pdo->query("SELECT `nlExpires` FROM `networkLeases` WHERE `nlAddress` = '10.20.0.16'")->fetchColumn());

$mgr->replaceImported('dhcp02', [$imp('10.30.0.1', '00:11:22:33:44:77')], '2026-12-05 10:02:00');
$n = $mgr->replaceImported('dhcp01', [$imp('10.20.0.20', '00:11:22:33:44:88')], '2026-12-05 10:03:00');
$t->check(
    'a second push for dhcp01 replaces only dhcp01: its 2 old rows are gone, the new one is in',
    1 === $n && 1 === $count("`nlServer` = 'dhcp01'")
    && 0 === $count("`nlAddress` = '10.20.0.15'")
    && 1 === $count("`nlAddress` = '10.20.0.20'")
);
$t->check(
    'and dhcp02 and the 2 rows of FOG itself are untouched',
    1 === $count("`nlServer` = 'dhcp02'") && 2 === $count("`nlEngine` = 'dnsmasq'")
);
$removed = $mgr->replaceAll('fog1', [$own('192.0.2.12', '02:00:00:aa:bb:03')], '2026-12-05 10:04:00');
$t->check(
    'the pass of the master keeps every imported row: 2 of its own removed, 1 added, 2 imported left',
    2 === $removed && 1 === $count("`nlEngine` = 'dnsmasq'") && 2 === $count("`nlEngine` = 'import'")
);
$t->check('an empty master pass keeps the imported rows too', 1 === $mgr->replaceAll('fog1', []) && 2 === $count());
$t->check(
    'an empty list empties that source only, and inserts nothing',
    0 === $mgr->replaceImported('dhcp02', []) && 0 === $count("`nlServer` = 'dhcp02'") && 1 === $count("`nlServer` = 'dhcp01'")
);

// A failed insert rolls the delete back.
$pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
$bad = $imp('10.20.0.30', '00:11:22:33:44:99');
$bad['hostname'] = str_repeat('x', 300);
$threw = false;
try {
    $mgr->replaceImported('dhcp01', [$bad]);
} catch (\Throwable $e) {
    $threw = true;
}
$t->check(
    'a failing insert throws and leaves the old rows of the source',
    $threw && 1 === $count("`nlAddress` = '10.20.0.20'")
);

// A real request through the validator, then the store.
list($rows, $skipped) = LeaseImport::rows([
    ['family' => 'v4', 'address' => '10.40.0.1', 'mac' => '02-00-00-AA-BB-01', 'hostname' => "PC\x01-1", 'expires' => '2026-12-06T08:00:00Z'],
    ['family' => 'v4', 'address' => 'bad', 'mac' => '02:00:00:aa:bb:02'],
    ['family' => 'v6', 'address' => '2001:db8::5', 'duid' => '00:01:AA'],
]);
$stored = $mgr->replaceImported('dhcp03', $rows);
$t->check(
    'a request of 3 leases with 1 bad one stores 2 and skips 1',
    2 === $stored && 1 === $skipped && 2 === $count("`nlServer` = 'dhcp03'")
    && 'PC-1' === $pdo->query("SELECT `nlHostname` FROM `networkLeases` WHERE `nlAddress` = '10.40.0.1'")->fetchColumn()
    && '02:00:00:aa:bb:01' === $pdo->query("SELECT `nlMAC` FROM `networkLeases` WHERE `nlAddress` = '10.40.0.1'")->fetchColumn()
);

// 2 again, on the real rows: FOG's own server names.
$mgr->replaceAll('fog1', [$own('192.0.2.13', '02:00:00:aa:bb:04')], '2026-12-05 10:05:00');
$names = $mgr->ownServerNames();
$t->check(
    'ownServerNames() lists the servers of FOG rows and no import source',
    ['fog1'] === $names
);
$t->check(
    'so a source named like FOG (any case) is refused with the names the route reads, and dhcp01 is not',
    '' !== LeaseImport::sourceProblem('FOG1', array_merge([(string)gethostname()], $names))
    && '' === LeaseImport::sourceProblem('dhcp01', array_merge([(string)gethostname()], $names))
    && '' !== LeaseImport::sourceProblem(strtoupper((string)gethostname()), array_merge([(string)gethostname()], $names))
);

// 5. The readers, against a table with imported rows in it.
$pdo->exec('DELETE FROM `networkLeases`');
$mgr->replaceAll('fog1', [$own('192.0.2.50', '02:00:00:aa:bb:01', 'v4', null), $own('2001:db8::50', '', 'v6', null)], '2026-12-05 11:00:00');
$mgr->replaceImported(
    'dhcp01',
    [
        $imp('10.20.0.50', '02:00:00:aa:bb:01', 'v4', null),
        $imp('10.20.0.51', '02:00:00:aa:bb:09', 'v4', null),
        $imp('2001:db8:20::50', '', 'v6', null),
    ],
    '2026-12-05 11:00:00'
);
$t->check(
    'activeAddresses(v4) ignores the imported rows (pool usage, the overview card and the scope counts)',
    ['192.0.2.50'] === $mgr->activeAddresses('v4')
);
$t->check('activeAddresses(v6) ignores them too (the scope counts)', ['2001:db8::50'] === $mgr->activeAddresses('v6'));
$cur = $mgr->currentByMAC(['02:00:00:aa:bb:01', '02:00:00:aa:bb:09']);
$t->check(
    'currentByMAC() (the group reservation plan) ignores the imported rows',
    ['192.0.2.50'] === array_column($cur, 'address')
);
$t->check(
    'listing() with no argument (the relay diagnostics) ignores the imported rows',
    ['192.0.2.50', '2001:db8::50'] === array_column($mgr->listing(), 'address')
    && 0 === count(array_filter($mgr->listing(), function ($r) {
        return 'import' === $r['engine'];
    }))
);
$all = $mgr->listing(true);
$imported = array_values(array_filter($all, function ($r) {
    return 'import' === $r['engine'];
}));
$t->check(
    'listing(true) (the Leases grid) shows all 5, the imported ones with their source name and engine',
    5 === count($all) && 3 === count($imported) && 'dhcp01' === $imported[0]['server']
);
$byAddr = [];
foreach ($all as $r) {
    $byAddr[$r['address']] = $r;
}
$t->check(
    'an imported lease is matched to a FOG host by MAC, and one with no host has hostID 0 and is not hidden',
    1 === $byAddr['10.20.0.50']['hostID'] && 'labpc01' === $byAddr['10.20.0.50']['hostName']
    && 0 === $byAddr['10.20.0.51']['hostID'] && false === $byAddr['10.20.0.51']['hostHidden']
);
$t->check(
    'total() ignores the imported rows (the Overview card), total(true) counts them (the Leases grid)',
    2 === $mgr->total() && 5 === $mgr->total(true)
);

// The storage node names an import may not take.
$pdo->exec(portableCreate($pdo, $manifest['tables']['nfsGroupMembers']['create']));
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmMemberName`,`ngmHostname`,`ngmGroupID`,`ngmRootPath`,`ngmFTPPath`,`ngmUser`,`ngmPass`)"
    . " VALUES ('DefaultMember','10.0.0.9',1,'/images','/images','u','p'),"
    . "('node2','node2.example.lab',1,'/images','/images','u','p')"
);
$nodeNames = $mgr->storageNodeNames();
$t->check(
    'storageNodeNames() lists the name and the hostname of every storage node',
    ['10.0.0.9', 'DefaultMember', 'node2', 'node2.example.lab'] === (function ($n) {
        sort($n);
        return $n;
    })($nodeNames)
);
$t->check(
    'so a source equal to a storage node name or hostname (any case) is refused, and dhcp01 is not',
    '' !== LeaseImport::sourceProblem('defaultmember', $nodeNames)
    && '' !== LeaseImport::sourceProblem('NODE2.example.lab', $nodeNames)
    && '' === LeaseImport::sourceProblem('dhcp01', $nodeNames)
);

// The scope filter of the topology page ignores the imported rows. A scope
// is one of FOG's own DHCP scopes, so a lease an external server pushed in
// its range does not put the neighbor in the filter.
$pdo->exec(portableCreate($pdo, $manifest['tables']['networkScopes']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostNetworkNeighbor']['create']));
$pdo->exec(
    "INSERT INTO `networkScopes` (`nsName`,`nsKind`,`nsNetwork`,`nsPrefix`,`nsRangeStart`,`nsRangeEnd`)"
    . " VALUES ('lab','dhcp','10.50.0.0',24,'10.50.0.10','10.50.0.200')"
);
$pdo->exec(
    "INSERT INTO `hostNetworkNeighbor` (`hnnHostID`,`hnnMAC`) VALUES (1,'02:00:00:aa:bb:01'),(2,'02:00:00:aa:bb:02')"
);
$pdo->exec('DELETE FROM `networkLeases`');
$mgr->replaceAll('fog1', [$own('10.50.0.20', '02:00:00:aa:bb:01')], '2026-12-05 12:00:00');
$mgr->replaceImported('dhcp01', [$imp('10.50.0.21', '02:00:00:aa:bb:02')], '2026-12-05 12:00:00');
$fake->responder = function ($sql, $params) use ($pdo) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
};
$topo = FOG\Managers\HostNetworkNeighborManager::topology(['scope' => 1], null, '', [], 0, 25);
$t->check(
    'the scope filter keeps the neighbor with a lease of FOG in the range and drops the one with an imported lease',
    ['02:00:00:aa:bb:01'] === array_column($topo['rows'], 'hnnMAC') && 1 === $topo['filtered']
);

$t->finish();
