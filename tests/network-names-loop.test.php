<?php
/**
 * One server name request through the daemon's real pass: serviceRun() of
 * NetworkServiceRunner, a real database, the real manager, and a fake
 * apply-names.sh that only logs and exits with the code the test sets.
 *
 * #2313, DNS change 2. tests/network-names-daemon.test.php drives namesApply(),
 * the guarded write. This test drives the pass that CALLS it, so a pass that no
 * longer looks for a name request fails here:
 *
 *   A  an add: the row goes pending -> applied, .fognetwork and the script see it
 *   B  a pass with nothing pending runs nothing
 *   C  a name the Web CA forbids is failed by the pass, and the script is not run
 *   D  the script refuses a leaf FOG does not issue (exit 4): failed, the file is
 *      back, the script ran ONCE (no rerun) and the message says why
 *   D5 the script refuses a name the Web CA does not permit (exit 5): the same,
 *      and the stored message is the script's own line
 *   E  a failing script (exit 1): failed, the old file back, the script reran
 *   F  a row left applying by a killed run is failed on the first pass
 *
 * Only the outside world is stubbed: the script, the web server's certificate
 * chain (servedChain()), the node-master check and the DB wait. Like
 * tests/network-names-db.test.php it needs a server; with no FOG_TEST_DSN it
 * prints SKIP and exits 0. The tree is in a unique directory under the system
 * temporary directory (or FOG_TEST_WORK), removed at the end.
 *
 * Usage: php tests/network-names-loop.test.php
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
use FOG\Service\NetworkServiceRunner as R;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the names pass is not run against a database\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}
if ('' === trim((string)shell_exec('command -v openssl 2>/dev/null'))) {
    echo "SKIP  no openssl command; the CA is not made\n";
    exit(0);
}

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_namesloop_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('SET SESSION lock_wait_timeout = 5');
$admin->exec("CREATE DATABASE `$dbName`");
$work = (getenv('FOG_TEST_WORK') ?: sys_get_temp_dir()) . '/fog-namesloop-' . getmypid();
mkdir($work, 0700, true);
umask(0077);
register_shutdown_function(function () use ($admin, $dbName, $work) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    exec('rm -rf ' . escapeshellarg($work));
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        // UNBUFFERED, as PDODB's own link is (PDODB.php:141), so a statement
        // left open fails here as it does on a real server.
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkLoopDb extends FogFakeDb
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

FogTestHarness::boot('network-names-loop');
$fake = new RealLinkLoopDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkNameRequests')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

$pdo->exec('CREATE TABLE `users` (`uId` int(11) NOT NULL AUTO_INCREMENT, `uName` varchar(40) NOT NULL, PRIMARY KEY (`uId`))');
$pdo->exec("INSERT INTO `users` (`uId`,`uName`) VALUES (7,'alice')");
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 503\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 503 not found in schema.php\n");
    exit(1);
}
foreach (eval('return ' . $m[1] . ';') as $sql) {
    $pdo->exec($sql);
}

// A CA that permits example.com only.
shell_exec(
    'openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1'
    . ' -subj ' . escapeshellarg('/CN=test ca')
    . ' -keyout ' . escapeshellarg($work . '/k.pem') . ' -out ' . escapeshellarg($work . '/ca.pem')
    . ' -addext basicConstraints=critical,CA:TRUE'
    . ' -addext ' . escapeshellarg('nameConstraints=critical,permitted;DNS:example.com')
    . ' >/dev/null 2>&1'
);
$ca = (string)@file_get_contents($work . '/ca.pem');
$t->check('the test CA was made', '' !== $ca);

/**
 * The real pass, with the node-master check, the DB wait and the web server's
 * certificate answered by the test.
 */
class NamesLoopProbe extends R
{
    /** @var array|null the chain the web server "sends" */
    public static $chain = null;

    public function waitDbReady()
    {
    }
    protected function checkIfNodeMaster()
    {
        return [];
    }
    protected function servedChain(string $hostname, string $address): ?array
    {
        return self::$chain;
    }
}
NamesLoopProbe::$chain = ['LEAF', $ca];
// The service log the daemon writes its lines to.
NamesLoopProbe::$log = $work . '/service.log';

$tree = $work . '/fog';
$base = [
    'NET_interface' => 'eth0', 'NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.255.255.0',
    'NET_hostname' => 'fog.example.com', 'PKI_san_dns_names' => 'fog.example.com',
    'PKI_san_ip_addresses' => '192.0.2.10', 'PKI_web_leaf_external' => '',
    'NET_extra_server_names' => '',
    'DHCP_enabled' => 'no', 'DHCP_engine' => 'dnsmasq', 'DHCP_service_name' => 'fog-dnsmasq.service',
];
/**
 * A fresh install tree with a fake apply-names.sh.
 *
 * @param string $dir the tree
 * @param array  $cfg the lines of .fognetwork
 *
 * @return void
 */
function makeLoopTree($dir, array $cfg)
{
    exec('rm -rf ' . escapeshellarg($dir));
    clearstatcache();
    mkdir($dir . '/lib/common', 0755, true);
    foreach ([$dir, $dir . '/lib', $dir . '/lib/common'] as $d) {
        chmod($d, 0755);
    }
    $text = "## test\n";
    foreach ($cfg as $k => $v) {
        $text .= "$k='$v'\n";
    }
    file_put_contents($dir . '/.fognetwork', $text);
    chmod($dir . '/.fognetwork', 0644);
    foreach (['/lib/common/functions.sh', '/lib/common/config.sh', '/lib/common/apply-network.sh'] as $f) {
        file_put_contents($dir . $f, "# installer\n");
        chmod($dir . $f, 0644);
    }
    file_put_contents($dir . '/.fogsettings', "# settings\n");
    chmod($dir . '/.fogsettings', 0600);
    $conf = dirname($dir) . '/etc-fog';
    exec('rm -rf ' . escapeshellarg($conf));
    mkdir($conf, 0755, true);
    chmod($conf, 0755);
    file_put_contents($conf . '/fog.conf', "fogprogramdir='$dir'\n");
    chmod($conf . '/fog.conf', 0644);
    $fakeScript = "#!/bin/bash\n"
        . "d='$dir'\n"
        . "n=\$(wc -l < \"\$d/runs\" 2>/dev/null || echo 0)\n"
        . "echo run >> \"\$d/runs\"\n"
        . "grep '^NET_extra_server_names=' \"\$d/.fognetwork\" > \"\$d/seen.\$n\" || echo none > \"\$d/seen.\$n\"\n"
        . "mapfile -t codes < \"\$d/codes\"\n"
        . "code=\${codes[\$n]:-0}\n"
        . "[[ \$code != 0 ]] && echo \"script said no (run \$n)\"\n"
        . "exit \$code\n";
    file_put_contents($dir . '/lib/common/apply-names.sh', $fakeScript);
    chmod($dir . '/lib/common/apply-names.sh', 0755);
    file_put_contents($dir . '/codes', "0\n0\n");
}
$runs = function ($dir) {
    return is_file($dir . '/runs') ? count(file($dir . '/runs')) : 0;
};
$read = function ($path) {
    return is_file($path) ? (string)file_get_contents($path) : null;
};
R::$fogProgramDir = $tree;
R::$fogConfDir = $work . '/etc-fog';
R::$trustStopAt = $work;
R::$expectedOwner = fileowner($work);
R::$scriptTimeout = 20;

$mgr = new NetworkNameRequestManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkNameRequests` WHERE `nnrID` = ' . (int)$id)->fetch();
};
$probe = (new \ReflectionClass(NamesLoopProbe::class))->newInstanceWithoutConstructor();
$pass = function () use ($probe) {
    ob_start();
    try {
        $probe->serviceRun();
    } finally {
        ob_end_clean();
    }
};

// ---- A: an add -------------------------------------------------------------------------
makeLoopTree($tree, $base);
$id = $mgr->submit('add', 'new.example.com', 7);
$t->check('A: the page stored the request pending', $id > 0 && 'pending' === $row($id)['nnrState']);
$pass();
$r = $row($id);
$t->check('A: one pass applied it, with the done time', 'applied' === $r['nnrState'] && null !== $r['nnrDoneAt']);
$t->check('A: .fognetwork holds the name', false !== strpos((string)$read($tree . '/.fognetwork'), "NET_extra_server_names='new.example.com'"));
$t->check('A: the script ran once, on the NEW file', 1 === $runs($tree) && "NET_extra_server_names='new.example.com'\n" === $read($tree . '/seen.0'));
$t->check('A: the row says what happened', false !== strpos($r['nnrMessage'], 'added'));

// ---- B: nothing pending -------------------------------------------------------------------
$pass();
$t->check('B: a pass with nothing pending runs nothing', 1 === $runs($tree));

// ---- C: a name the Web CA forbids ------------------------------------------------------------
$before = $read($tree . '/.fognetwork');
$id = $mgr->submit('add', 'host.example.org', 7);
$pass();
$r = $row($id);
$t->check('C: the pass fails it, naming the name, and the script is not run', 'failed' === $r['nnrState'] && false !== strpos($r['nnrMessage'], 'does not permit host.example.org') && 1 === $runs($tree));
$t->check('C: the file is as it was', $before === $read($tree . '/.fognetwork'));

// ---- D: the leaf is not FOG's (exit 4) --------------------------------------------------------------
makeLoopTree($tree, $base);
file_put_contents($tree . '/codes', "4\n4\n");
$orig = $read($tree . '/.fognetwork');
$id = $mgr->submit('add', 'other.example.com', 7);
$pass();
$r = $row($id);
$t->check('D: exit 4 fails the request with the reason', 'failed' === $r['nnrState'] && "FOG does not issue this server's web certificate. Add the name to that certificate instead." === $r['nnrMessage']);
$t->check('D: the old file is back and the script ran ONCE (no rerun, no "rollback failed")', $orig === $read($tree . '/.fognetwork') && 1 === $runs($tree) && false === strpos($r['nnrMessage'], 'rollback'));

// ---- D5: the script refuses a name the Web CA does not permit (exit 5) ------------------------------
// The daemon's own check passes it on when it has no constraints to read; the
// script's refusal is final, like exit 4: no rerun, and its own line is stored.
makeLoopTree($tree, $base);
file_put_contents($tree . '/codes', "5\n5\n");
$orig = $read($tree . '/.fognetwork');
$id = $mgr->submit('add', 'fifth.example.com', 7);
$pass();
$r = $row($id);
$t->check('D5: exit 5 fails the request with the script\'s own line', 'failed' === $r['nnrState'] && false !== strpos($r['nnrMessage'], 'script said no (run 0)'));
$t->check('D5: the old file is back and the script ran ONCE (no rerun, no "rollback")', $orig === $read($tree . '/.fognetwork') && 1 === $runs($tree) && false === strpos($r['nnrMessage'], 'rollback'));

// ---- E: a failing script ------------------------------------------------------------------------------
makeLoopTree($tree, $base);
file_put_contents($tree . '/codes', "1\n0\n");
$orig = $read($tree . '/.fognetwork');
$id = $mgr->submit('add', 'third.example.com', 7);
$pass();
$r = $row($id);
$t->check('E: exit 1 fails the request, with the script output', 'failed' === $r['nnrState'] && false !== strpos($r['nnrMessage'], 'script said no'));
$t->check('E: the old file is back and the script ran once more on it', $orig === $read($tree . '/.fognetwork') && 2 === $runs($tree) && false !== strpos($r['nnrMessage'], 'rollback succeeded'));

// ---- F: a row a killed run left applying ---------------------------------------------------------------
$pdo->exec('UPDATE `networkNameRequests` SET `nnrState` = \'failed\'');
$id = $mgr->submit('add', 'late.example.com', 7);
$mgr->claim($id);
$t->check('F: a request left applying blocks a second one', 0 === $mgr->submit('add', 'x.example.com', 7));
// The check runs once per process, on the first pass; the earlier passes used
// it up, so it is armed again, as a restarted service would have it.
$flag = (new \ReflectionClass(R::class))->getProperty('_namesChecked');
$flag->setAccessible(true);
$flag->setValue(null, false);
$pass();
$t->check('F: the first pass of a restarted service fails it as interrupted', 'failed' === $row($id)['nnrState'] && false !== strpos($row($id)['nnrMessage'], 'service stopped'));
$t->check('F: and a new request can be stored again', $mgr->submit('add', 'x.example.com', 7) > 0);

$t->finish();
