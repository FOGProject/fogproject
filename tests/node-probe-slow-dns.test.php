<?php
/**
 * A name server that never answers makes no other node look down (ADR 0067 D8).
 *
 * FOG_TEST_SERIAL: it asserts the wall-clock time of one deadline.
 *
 * FOG\Net\NodeProbe asks two nodes with a name and two with an IP address. The
 * test runs itself in its own network and mount namespace, so the silent name
 * server and its settings stay away from this machine.
 *
 * It uses no database. It needs FOG_TEST_DSN because the CI job that sets it is
 * the one that allows `unshare`. In CI a missing namespace is a failure, and
 * elsewhere it is a skip with a line.
 *
 * Usage: FOG_TEST_DSN=... php tests/node-probe-slow-dns.test.php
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

use FOG\Net\NodeProbe;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node probe slow dns: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-probe-slow-dns');
$t = new FogChecks();

if ('inside' !== ($argv[1] ?? '')) {
    $resolv = (string)tempnam(sys_get_temp_dir(), 'probe');
    $switch = (string)tempnam(sys_get_temp_dir(), 'probe');
    file_put_contents($resolv, "nameserver 127.0.0.1\noptions timeout:8 attempts:1\n");
    file_put_contents($switch, "hosts: files dns\n");
    $setup = 'ip link set lo up && mount --bind ' . escapeshellarg($resolv) . ' /etc/resolv.conf'
        . ' && { [ ! -e /etc/nsswitch.conf ] || mount --bind ' . escapeshellarg($switch) . ' /etc/nsswitch.conf; } && ';
    $lines = [];
    exec('unshare -rmn sh -c ' . escapeshellarg($setup . 'true') . ' 2>&1', $lines, $code);
    if (0 === $code) {
        $lines = [];
        exec('unshare -rmn sh -c ' . escapeshellarg($setup . 'exec "$0" "$1" inside') . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $lines, $code);
        $t->check('in the namespace: ' . implode(' / ', $lines), 0 === $code);
        echo 'in the namespace: ', end($lines), "\n";
    } else {
        echo 'SKIP node probe slow dns: no namespace here (', implode(' ', $lines), ")\n";
        $t->check('CI allows unshare', 'true' !== getenv('CI'));
    }
    unlink($resolv);
    unlink($switch);
    $t->finish();
    exit(0);
}

$db = FogTestHarness::fakeDb();
$db->responder = static function ($sql) {
    return false !== strpos($sql, 'globalSettings')
        ? [['settingKey' => \FOG\Base\FOGBase::NODE_API_KEY_SETTING, 'settingValue' => 'the-node-key']]
        : [];
};
FogTestHarness::setStatic('FOGBase', 'httpproto', 'http');
// The server of node-probe.test.php: it answers for 127.0.0.3, and any other
// name hangs.
$log = (string)tempnam(sys_get_temp_dir(), 'probe');
$pipes = [];
$process = proc_open([PHP_BINARY, __DIR__ . '/node-probe.test.php', 'server', $log], [1 => ['pipe', 'w']], $pipes);
register_shutdown_function(static function () use ($process, $log) {
    proc_terminate($process);
    @unlink($log);
});
$port = (int)fgets($pipes[1]);
$t->check('the local server runs', $port > 0);
$silent = stream_socket_server('udp://127.0.0.1:53', $errno, $error, STREAM_SERVER_BIND);
$t->check('the silent name server runs ' . $error, false !== $silent);

$node = static function ($address, $external = false, $ssh = 22) {
    return ['address' => $address, 'path' => '/images', 'sshPort' => $ssh, 'external' => $external];
};
$local = [CURLOPT_CONNECT_TO => [
    "127.0.0.3:80:127.0.0.1:$port", "127.0.0.2:80:127.0.0.1:$port", "127.0.0.2:2222:127.0.0.1:$port"
]];
foreach ([true, false] as $quick) {
    if ($quick && !defined('CURLOPT_QUICK_EXIT')) {
        continue;
    }
    // Without it curl acts as before PHP 8.3.
    FogTestHarness::setStatic(
        'FOG\\Net\\NodeProbe',
        '_testOptions',
        $local + (!$quick && defined('CURLOPT_QUICK_EXIT') ? [constant('CURLOPT_QUICK_EXIT') => 0] : [])
    );
    $start = hrtime(true);
    // The web server of 127.0.0.2 hangs, so its answer is SSH, which comes
    // after the slow name had its share of the time.
    $got = NodeProbe::ask(
        [1 => $node('slow.test'), 2 => $node('127.0.0.2', false, 2222), 3 => $node('127.0.0.3'), 4 => $node('slow.test', true)],
        3
    );
    $took = (hrtime(true) - $start) / 1e9;
    $how = $quick ? 'curl can leave a lookup' : 'curl waits for a lookup';
    $t->check(
        "$how: a slow name is down and makes no other node look down (got " . json_encode($got) . ')',
        [
            1 => ['up' => false, 'free' => null], 2 => ['up' => true, 'free' => null],
            3 => ['up' => true, 'free' => 1234], 4 => ['up' => false, 'free' => null]
        ] === $got
    );
    if ($quick) {
        // The lookup itself takes 8 seconds.
        $t->check(sprintf('%s: the deadline of 3 s holds (took %.2f s)', $how, $took), $took < 7);
    }
}
$t->finish();
