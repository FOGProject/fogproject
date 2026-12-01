<?php
/**
 * FOGNetworkServices is installed and enabled as a ROOT daemon on every init
 * system, and picks the right lease files.
 *
 * #2267 phase 2. The daemon reads the DHCP lease files into networkLeases.
 * It runs as root because the web user cannot read them: Kea keeps
 * /var/lib/kea at 0750 for its own user, and SELinux in enforcing mode
 * blocks httpd_t from the dhcpd and dnsmasq state files. A unit that
 * quietly gains a User= line, or an init script that does not carry the
 * daemon, gives a page that reads an empty table and says nothing.
 *
 * What is pinned, modeled on tests/retention-runner-daemon.test.php:
 *
 *   A  a unit/init script exists in all four trees, and is executable in
 *      the three where the installer copies a script
 *   B  none of the four drops privileges: no User=, Group=, FOGWEBUSER,
 *      --chuid or command_user. That is the point of the daemon
 *   C  $serviceList carries it, so enableInitScript() enrolls it
 *   D  every tree names the right daemon file, and Alpine uses FOGPHPBIN
 *      and supervise-daemon (#863)
 *   E  the wrapper and the class agree, and the class extends FOGService
 *   F  the three settings are inserted by schema.php and read by the class
 *   G  sources() picks the files for what FOG manages, and readSource()
 *      reads with a size cap and tells "no file yet" from "cannot read"
 *
 * Usage: php tests/network-services-daemon.test.php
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

use FOG\Service\NetworkServiceRunner;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$t = new FogChecks();

/**
 * A file's text, or '' when it cannot be read.
 *
 * @param string $path the file
 *
 * @return string
 */
function readOrEmpty($path)
{
    return is_readable($path) ? (string)file_get_contents($path) : '';
}

$name = 'FOGNetworkServices';
$daemonPath = '/opt/fog/service/' . $name . '/' . $name;

// ---- A, B, D: the four trees ------------------------------------------
$trees = [
    'systemd' => [$root . '/packages/systemd/' . $name . '.service', false],
    'alpine' => [$root . '/packages/init.d/alpine/' . $name, true],
    'redhat' => [$root . '/packages/init.d/redhat/' . $name, true],
    'ubuntu' => [$root . '/packages/init.d/ubuntu/' . $name, true],
];
$rootBreakers = [
    '/^\s*User=/m',
    '/^\s*Group=/m',
    '/^\s*command_user=/m',
    '/^\s*RUNASUSER=/m',
    '/--chuid/',
    '/--user=/',
];
$sources = [];
foreach ($trees as $tree => $spec) {
    list($path, $mustExec) = $spec;
    $there = is_file($path);
    $t->check("the $tree tree ships $name", $there);
    if (!$there) {
        continue;
    }
    $sources[$tree] = readOrEmpty($path);
    if ($mustExec) {
        $t->check("the $tree copy is executable", is_executable($path));
    }
    $t->check(
        "the $tree copy points at $daemonPath",
        false !== strpos($sources[$tree], $daemonPath)
    );
    // The daemon is root. The placeholder installInitScript() rewrites to
    // the web user must not be here, and no directive may name a user.
    $t->check(
        "the $tree copy has no FOGWEBUSER placeholder",
        false === strpos($sources[$tree], 'FOGWEBUSER')
    );
    foreach ($rootBreakers as $re) {
        $t->check(
            "the $tree copy does not drop privileges ($re)",
            1 !== preg_match($re, $sources[$tree])
        );
    }
}
if (isset($sources['alpine'])) {
    $t->check(
        'the Alpine copy names FOGPHPBIN rather than a bare php',
        false !== strpos($sources['alpine'], 'FOGPHPBIN')
    );
    $t->check(
        'the Alpine copy uses supervise-daemon',
        false !== strpos($sources['alpine'], 'supervisor=supervise-daemon')
    );
}

// ---- C: enrolled, not merely copied ----------------------------------
$config = readOrEmpty($root . '/lib/common/config.sh');
$t->check(
    'config.sh names the unit in the systemd branch',
    false !== strpos($config, 'initdNSfullname="' . $name . '.service"')
);
$t->check(
    'config.sh names the script in the sysv/OpenRC branch',
    false !== strpos($config, 'initdNSfullname="' . $name . '"')
);
if (preg_match('#^serviceList=.*$#m', $config, $m)) {
    $t->check(
        '$serviceList carries the network services daemon',
        false !== strpos($m[0], '$initdNSfullname')
    );
} else {
    $t->check('$serviceList is assigned in config.sh', false);
}

// ---- E: the wrapper and the class ------------------------------------
$wrapperPath = $root . '/packages/service/' . $name . '/' . $name;
$wrapper = readOrEmpty($wrapperPath);
$t->check("packages/service/$name/$name exists", '' !== $wrapper);
$t->check('the wrapper is executable', is_executable($wrapperPath));
$t->check(
    'the wrapper instantiates NetworkServiceRunner',
    false !== strpos($wrapper, "getClass('NetworkServiceRunner')")
);
$t->check(
    'and registers itself with service_persist under its own name',
    false !== strpos($wrapper, "service_persist('" . $name . "')")
);
$class = readOrEmpty($root . '/packages/web/src/Service/NetworkServiceRunner.php');
$t->check(
    'the service class extends FOGService',
    false !== strpos($class, 'class NetworkServiceRunner extends FOGService')
);
$t->check(
    'and declares itself in the FOG\\Service namespace',
    false !== strpos($class, 'namespace FOG\\Service;')
);
// No shell, no exec: a lease file is read as text. The one exception is the
// installer script of phase 3c, started by runScript() with proc_open and an
// argv array; tests/network-settings-apply.test.php pins that one call.
foreach (['exec(', 'shell_exec', 'passthru', 'popen(', 'system(', '`'] as $bad) {
    $t->check(
        "the class does not use $bad",
        false === strpos(preg_replace('#/\*.*?\*/#s', '', $class), $bad)
    );
}
$t->check(
    'the class takes the managed answer from NetworkServices, not its own copy',
    false !== strpos($class, 'new NetworkServices()')
    && false !== strpos($class, '->services()')
);

// ---- the master node only, the last read, the standards ---------------
/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)[^{]*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}
$run = methodBody($class, 'serviceRun');
$masterAt = strpos($run, 'checkIfNodeMaster()');
$t->check(
    'serviceRun checks the node is the master before it reads or writes anything',
    false !== $masterAt
    && $masterAt < strpos($run, 'gethostname()')
    && $masterAt < strpos($run, 'replaceAll(')
);
$t->check(
    'and on a node that is not the master it logs why and returns',
    1 === preg_match(
        '/catch \(\\\\Exception \$e\) \{\s*\$this->_logChange\(\s*_\(\'Leases are read on the master node only.*?\);\s*return;/s',
        $run
    )
);
$t->check(
    'the last read is written on both successful ends of a pass (setSetting)',
    2 === substr_count($run, "self::setSetting('FOGNETSERVICESLASTREAD', self::storageNow())")
);
$t->check(
    'the whole table is replaced, not one server',
    false === strpos($class, 'replaceForServer')
);
$t->check(
    'the constructor falls back to self::$sleepdefault, not a literal',
    false !== strpos(methodBody($class, '__construct'), 'self::$sleepdefault')
    && 1 !== preg_match('/\$zzz\s*:\s*\d/', methodBody($class, '__construct'))
);
$t->check(
    'the over-size message is built from MAX_BYTES, not the text "32 MB"',
    false === strpos(preg_replace('#/\*.*?\*/#s', '', $class), '32 MB')
    && false !== strpos($run, 'self::MAX_BYTES')
);

// ---- F: the settings -------------------------------------------------
$schema = readOrEmpty($root . '/packages/web/commons/schema.php');
foreach (['FOGNETSERVICESSLEEPTIME', 'FOGNETSERVICESLOGFILENAME', 'FOGNETSERVICESDEVICEOUTPUT'] as $key) {
    $t->check("schema.php inserts $key", false !== strpos($schema, "('" . $key . "'"));
    $t->check("and the runner reads $key", false !== strpos($class, "'" . $key . "'")
        || false !== strpos($class, '$sleeptime = \'' . $key . '\''));
}
$t->check(
    'schema.php inserts FOGNETSERVICESLASTREAD with an empty default',
    false !== strpos($schema, "('FOGNETSERVICESLASTREAD'")
    && 1 === preg_match("/do not change it\.','','FOG Linux Service Logs'\)/", $schema)
);
$t->check(
    'the sleep time is the read interval, from FOGNETSERVICESSLEEPTIME',
    false !== strpos($class, "public static \$sleeptime = 'FOGNETSERVICESSLEEPTIME';")
);

// ---- G: which files, for what FOG manages -----------------------------
$fog = function ($engine) {
    return ['code' => 'fog', 'engine' => $engine, 'detail' => ''];
};
$none = ['code' => 'none', 'engine' => '', 'detail' => ''];
$unknown = ['code' => 'unknown', 'engine' => '', 'detail' => ''];
$paths = function (array $sources) {
    return array_map(
        function ($s) {
            return $s['engine'] . ':' . implode('|', $s['paths']);
        },
        $sources
    );
};
$t->check(
    'dnsmasq v4 and v6 are one source: the v6 leases are in the same file',
    $paths(NetworkServiceRunner::sources($fog('dnsmasq'), $fog('dnsmasq')))
    === ['dnsmasq:/var/lib/fog-dnsmasq/dnsmasq.leases']
);
// Kea's order: <file>.2, then <file>.1, then <file>.
$k4 = 'kea:/var/lib/kea/kea-leases4.csv.2|/var/lib/kea/kea-leases4.csv.1|/var/lib/kea/kea-leases4.csv';
$k6 = 'kea:/var/lib/kea/kea-leases6.csv.2|/var/lib/kea/kea-leases6.csv.1|/var/lib/kea/kea-leases6.csv';
$t->check(
    'kea v4 and kea v6 are two sources, each .2 then .1 then the main file',
    $paths(NetworkServiceRunner::sources($fog('kea'), $fog('kea'))) === [$k4, $k6]
);
$t->check(
    'kea v4 with no v6 reads the v4 files only',
    $paths(NetworkServiceRunner::sources($fog('kea'), $none)) === [$k4]
);
$t->check(
    'no v4 but kea v6 reads the v6 files only',
    $paths(NetworkServiceRunner::sources($none, $fog('kea'))) === [$k6]
);
$t->check(
    'each source carries its format, which readRows() branches on',
    ['kea'] === array_column(NetworkServiceRunner::sources($fog('kea'), $none), 'format')
    && ['isc'] === array_column(NetworkServiceRunner::sources($fog('isc'), $none), 'format')
    && ['dnsmasq'] === array_column(NetworkServiceRunner::sources($fog('dnsmasq'), $none), 'format')
);
$t->check(
    'isc v4 tries both distro paths, in order',
    $paths(NetworkServiceRunner::sources($fog('isc'), $none))
    === ['isc:/var/lib/dhcp/dhcpd.leases|/var/lib/dhcpd/dhcpd.leases']
);
$t->check(
    'isc v4 with kea v6 is two sources',
    count(NetworkServiceRunner::sources($fog('isc'), $fog('kea'))) === 2
);
$t->check(
    'dnsmasq v4 with kea v6 is two sources',
    $paths(NetworkServiceRunner::sources($fog('dnsmasq'), $fog('kea')))
    === ['dnsmasq:/var/lib/fog-dnsmasq/dnsmasq.leases', $k6]
);
$t->check(
    'DHCP not managed by FOG has no source, so the rows are deleted',
    NetworkServiceRunner::sources($none, $none) === []
);
$t->check(
    'settings unknown (no .fognetwork yet) has no source either',
    NetworkServiceRunner::sources($unknown, $unknown) === []
);
// A missing .fognetwork (never written, or removed by a failed installer
// write) is unknown, not "not managed": the pass keeps the rows.
$t->check(
    'settings unknown: the pass keeps the rows',
    NetworkServiceRunner::settingsUnknown($unknown, $unknown)
);
$t->check(
    'not managed is known: the pass empties the table',
    !NetworkServiceRunner::settingsUnknown($none, $none)
    && !NetworkServiceRunner::settingsUnknown($fog('kea'), $none)
);
$runSrc = (string)file_get_contents(
    $root . '/packages/web/src/Service/NetworkServiceRunner.php'
);
$t->check(
    'the pass returns on unknown settings before it can empty the table',
    false !== ($u = strpos($runSrc, 'if (self::settingsUnknown('))
    && false !== ($r = strpos($runSrc, '->replaceAll($server, [])'))
    && $u < $r
);
$t->check(
    'an engine named on an answer that is not "fog" has no source',
    NetworkServiceRunner::sources(
        ['code' => 'none', 'engine' => 'kea', 'detail' => ''],
        ['code' => 'unknown', 'engine' => 'dnsmasq', 'detail' => '']
    ) === []
);
$t->check(
    'an engine the daemon does not know has no source',
    NetworkServiceRunner::sources($fog('mystery'), $none) === []
);

// ---- G: reading a file ------------------------------------------------
$dir = sys_get_temp_dir() . '/fog-netsvc-test-' . getmypid();
mkdir($dir, 0700, true);
file_put_contents($dir . '/a.leases', "hello\n");
$t->check(
    'readSource reads a file',
    "hello\n" === NetworkServiceRunner::readSource([$dir . '/a.leases'])
);
$t->check(
    'a file that does not exist is "no leases yet", not an error',
    '' === NetworkServiceRunner::readSource([$dir . '/missing'])
);
$t->check(
    'the first path that exists wins, as for ISC',
    "hello\n" === NetworkServiceRunner::readSource([$dir . '/missing', $dir . '/a.leases'])
);
// A sparse file one byte over the cap: it costs no memory or disk, and is
// what the size check has to refuse before it reads a byte.
$big = fopen($dir . '/big.leases', 'w');
ftruncate($big, NetworkServiceRunner::MAX_BYTES + 1);
fclose($big);
$t->check(
    'a file over the size cap is refused (null), not read',
    null === NetworkServiceRunner::readSource([$dir . '/big.leases'])
);
$big = fopen($dir . '/exact.leases', 'w');
ftruncate($big, NetworkServiceRunner::MAX_BYTES);
fclose($big);
$t->check(
    'a file of exactly the cap is read',
    is_string(NetworkServiceRunner::readSource([$dir . '/exact.leases']))
);
// readAll() and readRows(): Kea's three files, with the size cap on each.
$kdir = $dir . '/kea';
mkdir($kdir);
$fxd = __DIR__ . '/fixtures/netleases';
copy($fxd . '/kea-leases4.csv.2', $kdir . '/kea-leases4.csv.2');
copy($fxd . '/kea-leases4.csv', $kdir . '/kea-leases4.csv');
$source = [
    'engine' => 'kea',
    'format' => 'kea',
    'paths' => [$kdir . '/kea-leases4.csv.2', $kdir . '/kea-leases4.csv.1', $kdir . '/kea-leases4.csv'],
];
$t->check(
    'readAll skips a file that does not exist (.1) and keeps the order',
    2 === count(NetworkServiceRunner::readAll($source['paths']))
);
$rows = NetworkServiceRunner::readRows($source);
$by = [];
foreach ((array)$rows as $r) {
    $by[$r['address']] = $r;
}
$t->check(
    'readRows: a lease that is only in .2 is read, with its engine',
    isset($by['192.0.2.66']) && 'kea' === $by['192.0.2.66']['engine']
);
$t->check(
    'readRows: the main file wins over .2, and a release in it removes a .2 lease',
    'labpc60' === $by['192.0.2.60']['hostname'] && !isset($by['192.0.2.67'])
);
$t->check(
    'readRows: without .2 the lease is not there (so the test above reads .2)',
    !isset(array_column(
        (array)NetworkServiceRunner::readRows(
            ['paths' => [$kdir . '/kea-leases4.csv']] + $source
        ),
        null,
        'address'
    )['192.0.2.66'])
);
$big = fopen($kdir . '/kea-leases4.csv.1', 'w');
ftruncate($big, NetworkServiceRunner::MAX_BYTES + 1);
fclose($big);
$t->check(
    'an over-size .1 file refuses the whole read (null), whatever the other files hold',
    null === NetworkServiceRunner::readAll($source['paths'])
    && null === NetworkServiceRunner::readRows($source)
);
foreach (glob($kdir . '/*') ?: [] as $f) {
    unlink($f);
}
rmdir($kdir);
foreach (glob($dir . '/*') ?: [] as $f) {
    unlink($f);
}
rmdir($dir);

// ---- parse() dispatch -------------------------------------------------
$fx = __DIR__ . '/fixtures/netleases';
$t->check(
    'parse() sends each format to its parser',
    count(NetworkServiceRunner::parse('dnsmasq', (string)file_get_contents($fx . '/dnsmasq.leases'))) === 7
    && count(NetworkServiceRunner::parse('isc', (string)file_get_contents($fx . '/dhcpd.leases'))) === 4
    && NetworkServiceRunner::parse('nope', 'x') === []
);

// ---- the mode bit, as git records it ---------------------------------
$mustBeExec = [
    'packages/service/' . $name . '/' . $name,
    'packages/init.d/alpine/' . $name,
    'packages/init.d/redhat/' . $name,
    'packages/init.d/ubuntu/' . $name,
];
$out = [];
exec(
    'git -C ' . escapeshellarg($root) . ' ls-files -s '
    . implode(' ', array_map('escapeshellarg', $mustBeExec)) . ' 2>/dev/null',
    $out
);
$index = [];
foreach ($out as $line) {
    if (preg_match('#^(\d{6})\s+\S+\s+\d+\s+(.+)$#', $line, $m)) {
        $index[$m[2]] = $m[1];
    }
}
foreach ($mustBeExec as $rel) {
    if (!isset($index[$rel])) {
        // Not tracked yet. Nothing to assert.
        continue;
    }
    $t->check("$rel is committed executable (100755)", '100755' === $index[$rel]);
}

$t->finish();
