<?php
/**
 * The metrics ask every storage node at once, and only the node (ADR 0067 D8).
 *
 * FOG_TEST_SERIAL: it asserts the wall-clock time of one deadline.
 *
 * FOG\Net\NodeProbe runs against a real local server, which answers by the
 * name it was asked for. Checked here:
 *
 * - up: any HTTP answer, or an open SSH port when HTTP does not answer;
 * - free space: only from a 200 with no error and a whole number;
 * - one deadline for the set, however many nodes hang;
 * - the signature: it is valid for the request, it goes to the node, and it
 *   never follows a redirect, a proxy, or an address that names another host.
 *
 * tests/node-probe-slow-dns.test.php has the slow name lookup, and uses the
 * server of this file.
 *
 * DB-free.
 *
 * Usage: php tests/node-probe.test.php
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

/**
 * The server: one process, many connections. It writes each request to a file.
 *
 * @param string $log The file.
 *
 * @return void
 */
function probeServer($log)
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if (false === $server) {
        exit(1);
    }
    echo substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1), "\n";
    $good = '{"free":1234,"used":1}';
    $answers = [
        'good.test' => ['200 OK', $good, ''],
        'node_1.lan' => ['200 OK', $good, ''],
        '127.0.0.3' => ['200 OK', $good, ''],
        '[::1]' => ['200 OK', $good, ''],
        'second.test' => ['200 OK', '{"free":0,"used":1}', ''],
        'failed.test' => ['200 OK', '{"free":0,"used":0,"error":"No","title":"No"}', ''],
        'refused.test' => ['401 Unauthorized', '{"free":0,"used":0,"error":"No"}', ''],
        'broken.test' => ['500 Internal Server Error', 'x', ''],
        'forbidden.test' => ['403 Forbidden', $good, ''],
        'redirect.test' => ['302 Found', $good, "Location: http://other.test/\r\n"],
        'big.test' => ['200 OK', '{"free":1,"x":"' . str_repeat('x', 200000) . '"}', ''],
        'html.test' => ['200 OK', '<html>', ''],
    ];
    $open = [];
    while (true) {
        $read = array_merge([$server], $open);
        $write = $except = null;
        if (!stream_select($read, $write, $except, 30)) {
            exit(0);
        }
        foreach ($read as $socket) {
            if ($socket === $server) {
                $open[] = stream_socket_accept($server);
                continue;
            }
            $request = (string)fread($socket, 8192);
            $host = preg_match('/^Host: (\S+)/mi', $request, $m) ? $m[1] : '';
            if ('' !== $request) {
                file_put_contents($log, json_encode($request) . "\n", FILE_APPEND);
            }
            if (isset($answers[$host])) {
                list($status, $body, $more) = $answers[$host];
                @fwrite($socket, "HTTP/1.1 $status\r\n{$more}Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n$body");
            } elseif ('' !== $request) {
                // Any other name hangs: the connection stays open.
                continue;
            }
            fclose($socket);
            unset($open[array_search($socket, $open, true)]);
        }
    }
}
if ('server' === ($argv[1] ?? '')) {
    probeServer($argv[2]);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-probe');
$t = new FogChecks();

$key = 'the-node-key';
$db = FogTestHarness::fakeDb();
$db->responder = static function ($sql) use ($key) {
    if (false !== strpos($sql, 'ngmKey')) {
        return [];
    }

    return false !== strpos($sql, 'globalSettings')
        ? [['settingKey' => \FOG\Base\FOGBase::NODE_API_KEY_SETTING, 'settingValue' => $key]]
        : [];
};
FogTestHarness::setStatic('FOGBase', 'httpproto', 'http');

$log = (string)tempnam(sys_get_temp_dir(), 'probe');
$pipes = [];
$process = proc_open([PHP_BINARY, __FILE__, 'server', $log], [1 => ['pipe', 'w']], $pipes);
register_shutdown_function(static function () use ($process, $log) {
    proc_terminate($process);
    @unlink($log);
});
$port = (int)fgets($pipes[1]);
$t->check('the local server runs', $port > 0);
// A port that refuses: bound and not listening. It stays bound, so that no
// other test can take it.
$refuses = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
$closed = (int)substr(strrchr((string)stream_socket_get_name($refuses, false), ':'), 1);

$node = static function ($address, $external = false, $ssh = 22, $path = '/images') {
    return ['address' => $address, 'path' => $path, 'sshPort' => $ssh, 'external' => $external];
};
/** Sets the curl options of the test. */
$options = static function (array $options) {
    FogTestHarness::setStatic('FOG\\Net\\NodeProbe', '_testOptions', $options);
};

/**
 * Every name and port the probe may use, mapped to the local machine. No
 * request leaves it.
 */
$http = [
    'good.test', 'second.test', 'failed.test', 'refused.test', 'broken.test',
    'forbidden.test', 'redirect.test', 'big.test', 'html.test', 'node_1.lan', '127.0.0.3', '[::1]', 'other.test'
];
$map = [];
foreach ($http as $name) {
    $map[] = "$name:80:127.0.0.1:$port";
}
$map[] = "sshonly.test:80:127.0.0.1:$closed";
$map[] = "sshonly.test:2222:127.0.0.1:$port";
$map[] = "external.test:22:127.0.0.1:$port";
$map[] = "::127.0.0.1:$closed";
// Only the first must be read: the others would send the signature elsewhere.
$options([
    CURLOPT_CONNECT_TO => $map, CURLOPT_FOLLOWLOCATION => true, CURLOPT_PROXY => "http://127.0.0.1:$port",
    CURLOPT_PRE_PROXY => "socks5h://127.0.0.1:$port"
]);
$requests =static function () use ($log) {
    $lines = array_filter(explode("\n", (string)file_get_contents($log)));
    file_put_contents($log, '');

    return array_map('json_decode', array_values($lines));
};

// A proxy in the environment would see the signature.
putenv("http_proxy=http://127.0.0.1:$port");
$start = hrtime(true);
$got = NodeProbe::ask(
    [
        1 => $node('good.test', false, 22, '/images/a+b>?'),
        2 => $node('second.test'),
        3 => $node('failed.test'),
        4 => $node('refused.test'),
        5 => $node('broken.test'),
        6 => $node('forbidden.test'),
        7 => $node('redirect.test'),
        8 => $node('big.test'),
        9 => $node('html.test'),
        10 => $node('sshonly.test', false, 2222),
        11 => $node('external.test', true),
        12 => $node('dead.test'),
        13 => $node('deadexternal.test', true),
        14 => $node('node_1.lan'),
        15 => $node('127.0.0.3'),
        16 => $node('::1'),
    ],
    9
);
$took = (hrtime(true) - $start) / 1e9;
$t->check(sprintf('SSH is tried as soon as HTTP is refused, and not after its share of 6 s (took %.2f s)', $took), $took < 5);
$want = [
    1 => [true, 1234, 'a node that answers'],
    2 => [true, 0, 'a node with a full disk: 0 is a real value'],
    3 => [true, null, 'a 200 with an error and free: 0'],
    4 => [true, null, 'a 401'],
    5 => [true, null, 'a 500'],
    6 => [true, null, 'a 403 with a number'],
    7 => [true, null, 'a redirect'],
    8 => [true, null, 'an answer that is too big'],
    9 => [true, null, 'an answer that is not JSON'],
    10 => [true, null, 'no HTTP, but its own SSH port is open'],
    11 => [true, null, 'an external node with SSH'],
    12 => [false, null, 'no HTTP and no SSH'],
    13 => [false, null, 'an external node without SSH'],
    14 => [true, 1234, 'a name with an underscore'],
    15 => [true, 1234, 'an IPv4 address'],
    16 => [true, 1234, 'an IPv6 address'],
];
foreach ($want as $id => list($up, $bytes, $what)) {
    $t->check(
        "$what: " . ($up ? 'up' : 'down') . ', free ' . json_encode($bytes) . ' (got ' . json_encode($got[$id]) . ')',
        ['up' => $up, 'free' => $bytes] === $got[$id]
    );
}
$sent = $requests();
$hosts = [];
$signed = 0;
foreach ($sent as $request) {
    preg_match('/^Host: (\S+)/mi', $request, $m);
    $hosts[] = $m[1] ?? '';
    preg_match('/^GET (\S+) /', $request, $uri);
    preg_match('/^X-Fog-Node-Timestamp: (\d+)/mi', $request, $time);
    preg_match('/^X-Fog-Node-Signature: (\w+)/mi', $request, $signature);
    // The bytes that FOGBase::validNodeSignature() checks on the node.
    $signed += ($signature[1] ?? '') === hash_hmac('sha256', ($time[1] ?? '') . "\nGET\n" . ($uri[1] ?? ''), $key) ? 1 : 0;
    if ('good.test' === ($m[1] ?? '')) {
        parse_str((string)parse_url($uri[1] ?? '', PHP_URL_QUERY), $query);
        $t->check('the node reads the path as it is stored', '/images/a+b>?' === base64_decode((string)($query['path'] ?? ''), true));
    }
}
sort($hosts);
$asked = array_diff($http, ['other.test']);
sort($asked);
$t->check('each node got one request, and the target of the redirect none: ' . implode(' ', $hosts), $asked === $hosts);
$t->check("every request has a valid signature ($signed of " . count($sent) . ')', count($asked) === $signed);
$t->check('no request went through the proxy', [] === preg_grep('#^GET http#', $sent));
putenv('http_proxy');

// An address that a URL reads as another host, or with a port, is not asked.
// Each would reach the server if it were: other.test answers there.
$bad = ['x@other.test', 'other.test/x', 'other.test?x', 'other.test#x', 'other.test:80', 'other.test x', "other.test\n", ' other.test', '[other.test]', ''];
$got = NodeProbe::ask(array_map($node, $bad), 2);
$t->check(
    'an address that is not a plain host is down',
    count($bad) === count($got) && [] === array_filter(array_column($got, 'up'))
);
$t->check('...and nothing was sent for it', [] === $requests());

// Twenty nodes take the connection and never answer.
$map = [];
$many = [];
for ($i = 0; $i < 20; $i++) {
    $map[] = "hang$i.test:80:127.0.0.1:$port";
    $many[$i] = $node("hang$i.test");
}
$map[] = "::127.0.0.1:$closed";
$options([CURLOPT_CONNECT_TO => $map]);
$many[20] = $node('hang0.test');
$start = hrtime(true);
$got = NodeProbe::ask($many, 3);
$took = (hrtime(true) - $start) / 1e9;
$t->check('nodes that never answer are down', 21 === count($got) && [] === array_filter(array_column($got, 'up')));
$t->check(sprintf('...and share one deadline of 3 s (took %.2f s)', $took), $took < 7);
// The server writes a request to the log after it came.
for ($i = 0; $i < 100 && substr_count((string)file_get_contents($log), "\n") < 21; $i++) {
    usleep(50000);
}
$t->check('all of them were asked, so they were asked together', 21 === count($requests()));
// HTTP hangs, SSH is open: HTTP must leave time to ask SSH.
$options([CURLOPT_CONNECT_TO => ["half.test:80:127.0.0.1:$port", "half.test:2222:127.0.0.1:$port"]]);
$got = NodeProbe::ask([1 => $node('half.test', false, 2222)], 3);
$t->check('a node whose web server hangs is up when its SSH port is open', ['up' => true, 'free' => null] === $got[1]);
$t->check('no node, no answer', [] === NodeProbe::ask([], 1));

// The free space of one answer.
foreach (
    [
        ['{"free":5}', 5], ['{"free":0}', 0], ['{"free":"5"}', null], ['{"free":1.5}', null],
        ['{"free":-1}', null], ['{"free":5,"error":"x"}', null], ['{"free":5,"error":""}', 5],
        ['{}', null], ['[]', null], ['5', null], ['', null], ['{"free":99999999999999999999}', null]
    ] as list($body, $bytes)
) {
    $t->check("free bytes of $body", $bytes === NodeProbe::freeBytes($body));
}

$t->finish();
