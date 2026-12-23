<?php
/**
 * Every API request is counted, and no request changes for it (ADR 0067 D10).
 *
 * Real requests go through the real router against a scratch database. The
 * counters go to a file, so the test runs without APCu. It checks:
 *
 * - a request ends in one count, with the name of its route, whether it ends
 *   in an answer, a 401, a 404 or a 405, on both prefixes;
 * - a path with a MAC or an ID adds no label value;
 * - a store that throws changes no status, no header and no body.
 *
 * Then ApcuCounterStore runs on the real APCu, with processes that add at the
 * same time. The same router runs in a web server with several processes, and
 * a scrape reads what they counted. That part is skipped with a line when the
 * extension is missing.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...) and php-cgi; FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without FOG_TEST_DSN.
 *
 * Usage: FOG_TEST_DSN=... php tests/http-metrics-requests-db.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/prometheus-parser.php';

/**
 * Sets the store of a request: HTTP_METRICS_STORE is a file to append to, or
 * 'throw', or not set. Called by apiRouteChild().
 *
 * @return void
 */
function apiRouteRigHook()
{
    $file = (string)getenv('HTTP_METRICS_STORE');
    if ('' === $file) {
        return;
    }
    \FOG\Router\HttpMetrics::$store = new class($file) extends \FOG\Router\ApcuCounterStore {
        /** @var string */
        private $_file;

        public function __construct($file)
        {
            $this->_file = $file;
        }

        public function add($key, $by)
        {
            if ('throw' === $this->_file) {
                throw new \Error('the store is broken');
            }
            file_put_contents($this->_file, json_encode([$key, $by]) . "\n", FILE_APPEND | LOCK_EX);
        }

        public function all($prefix)
        {
            return [];
        }
    };
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    if ('cli-server' === PHP_SAPI) {
        // A Bearer token needs HTTPS, which the server of PHP cannot speak.
        $_SERVER['HTTPS'] = 'on';
    }
    apiRouteChild();
    exit(0);
}
// ---- ApcuCounterStore on the real extension. The test runs itself for this,
// because APCu is off in the CLI unless it starts with apc.enable_cli=1.
if ('apcu' === ($argv[1] ?? '')) {
    FogTestHarness::boot('http-metrics-apcu');
    $t = new FogChecks();
    $store = new \FOG\Router\ApcuCounterStore();
    $t->check('APCu is on', apcu_enabled());
    apcu_store('other', 'kept');
    $children = [];
    for ($i = 0; $i < 4; $i++) {
        $pid = function_exists('pcntl_fork') ? pcntl_fork() : -1;
        if (0 === $pid) {
            for ($n = 0; $n < 5000; $n++) {
                $store->add('fog.a|1', 2);
            }
            // No shutdown work: it belongs to the parent.
            posix_kill(getmypid(), SIGKILL);
        }
        $children[] = $pid;
    }
    foreach ($children as $pid) {
        if ($pid > 0) {
            pcntl_waitpid($pid, $status);
        }
    }
    if ($children[0] > 0) {
        $t->check('four processes that add at once lose nothing', ['fog.a|1' => 40000] === $store->all('fog.a|'));
    } else {
        echo "SKIP adds at the same time: no pcntl\n";
    }
    $store->add('fog.b|1', 7);
    $store->add('fog.b|2', 1);
    $store->add('fogxb|1', 9);
    $got = $store->all('fog.b|');
    ksort($got);
    $t->check('a prefix is plain text, and reads only its own keys', ['fog.b|1' => 7, 'fog.b|2' => 1] === $got);
    \FOG\Router\HttpMetrics::record('list', 'GET', 200, 0.02);
    \FOG\Router\HttpMetrics::record('list', 'GET', 200, 0.02);
    $samples = \FOG\Router\HttpMetrics::samples();
    $t->check('a request is counted in APCu', 2 === ($samples['fog_http_requests_total'][0][1] ?? null));
    $t->check('another key of the cache is untouched', 'kept' === apcu_fetch('other'));
    $t->finish();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP http metrics requests db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)'
)->execute(['metrics', hash('sha256', 'fog_h_metrics'), '["system.metrics.view"]']);

$file = (string)tempnam(sys_get_temp_dir(), 'http-metrics');
register_shutdown_function(static function () use ($file) {
    @unlink($file);
});
/** One request, with a store. */
$request = static function ($method, $uri, $store, $body = '', $authed = true) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, '' === $store ? [] : ['HTTP_METRICS_STORE' => $store], $authed);
};
/** What was added since the last call: [key without the prefix, amount]. */
$added = static function () use ($file) {
    $rows = [];
    foreach (array_filter(explode("\n", (string)file_get_contents($file))) as $line) {
        list($key, $by) = json_decode($line, true);
        $rows[] = [preg_replace('/^fog\.http\.[0-9a-f]{32}\|/', '', $key), $by];
    }
    file_put_contents($file, '');

    return $rows;
};

$mac = '00:00:5e:00:53:7f';
$cases = [
    'a read on v1' => ['GET', '/fog/api/v1/os/1', '', true, 200, 'GET|2xx|indiv'],
    'the same read without a version' => ['GET', '/fog/os/1', '', true, 200, 'GET|2xx|indiv'],
    'a list' => ['GET', '/fog/api/v1/os', '', true, 200, 'GET|2xx|list'],
    'a write' => ['PATCH', '/fog/api/v1/os/1', '{"description":"x"}', true, 200, 'PATCH|2xx|update'],
    'an object that is not there' => ['GET', '/fog/api/v1/os/424242', '', true, 404, 'GET|4xx|indiv'],
    'no credential' => ['GET', '/fog/api/v1/os/1', '', false, 401, 'GET|4xx|none'],
    'an unknown path with a MAC' => ['GET', '/fog/api/v1/nothing/' . $mac, '', true, 404, 'GET|4xx|none'],
    'an unknown path with an ID, no version' => ['GET', '/fog/nothing/424242', '', true, 404, 'GET|4xx|none'],
    'a method the path does not have' => ['DELETE', '/fog/api/v1/whoami', '', true, 405, 'DELETE|4xx|none'],
    'a method that does not exist' => ['BREW-424242', '/fog/api/v1/os/1', '', true, 405, 'other|4xx|none'],
    'a route with no sign-in' => ['GET', '/fog/system/info', '', false, 200, 'GET|2xx|status'],
    'an agent with no certificate' => ['POST', '/fog/agent/v1/poll', '{}', false, 401, 'POST|4xx|none'],
];
/** An answer without the values that are new in each request. */
$same = static function (array $r) {
    $headers = $r['headers'];
    foreach (['ratelimit', 'fog-request-id'] as $name) {
        if (isset($headers[$name])) {
            $headers[$name] = 'any';
        }
    }
    ksort($headers);

    return [$r['status'], $headers, $r['body']];
};
$seen = [];
foreach ($cases as $what => list($method, $uri, $body, $authed, $status, $want)) {
    $plain = $request($method, $uri, '', $body, $authed);
    $added();
    $counted = $request($method, $uri, $file, $body, $authed);
    $rows = $added();
    $broken = $request($method, $uri, 'throw', $body, $authed);
    $t->check("$what: $status (got {$plain['status']})", $status === $plain['status']);
    $keys = array_column($rows, 0);
    $t->check(
        "$what: one count and one time for $want (got " . implode(' ', $keys) . ')',
        2 === count($rows) && 'sum|' . $want === $keys[0] && 1 === preg_match('/^b\d+\|' . preg_quote($want, '/') . '$/D', $keys[1])
        && 1 === $rows[1][1]
    );
    $t->check("$what: the time is real (got " . ($rows[0][1] ?? 'none') . ' microseconds)', ($rows[0][1] ?? 0) > 1000 && $rows[0][1] < 60e6);
    $t->check(
        "$what: a store that throws changes nothing" . ($same($plain) === $same($broken) ? '' : ' ' . json_encode([$same($plain), $same($broken)])),
        $same($plain) === $same($broken)
    );
    $t->check("$what: ...and a store that works changes nothing", $same($plain) === $same($counted));
    $t->check("$what: ...and it logs nothing", false === strpos($broken['log'], 'the store is broken'));
    $seen = array_merge($seen, $keys);
}
$t->check('no key has a part of a path or a method that a client made up', count($seen) > 20 && [] === preg_grep('/424242|00:00|5e|nothing|BREW/i', $seen));

// ---- the real extension: the store alone, then a web server with more than
// one process.
if (!extension_loaded('apcu')) {
    // The CI job that runs this file installs APCu.
    $t->check('CI has APCu', 'true' !== getenv('CI'));
    echo "SKIP real APCu: the extension is not loaded\n";
    $t->finish();
    exit(0);
}
$lines = [];
exec(escapeshellarg(PHP_BINARY) . ' -d apc.enabled=1 -d apc.enable_cli=1 ' . escapeshellarg(__FILE__) . ' apcu 2>&1', $lines, $code);
echo 'real APCu ', phpversion('apcu'), ': ', end($lines), "\n";
$t->check('the store works on real APCu: ' . implode(' / ', $lines), 0 === $code);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$env = wsafeEnv($db) + ['SNAP_CHILD' => '1', 'PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => (string)getenv('PATH')];
$pipes = [];
$server = proc_open(
    [PHP_BINARY, '-d', 'apc.enabled=1', '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, __FILE__],
    [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
    $pipes,
    null,
    $env
);
register_shutdown_function(static function () use ($server) {
    proc_terminate($server);
});
for ($i = 0; $i < 100 && false === @fsockopen('127.0.0.1', $port); $i++) {
    usleep(50000);
}
/** Several requests at the same time. Returns [status, body] of each. */
$together = static function (array $paths, $token) use ($port) {
    $multi = curl_multi_init();
    $open = [];
    foreach ($paths as $i => $path) {
        $open[$i] = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($open[$i], [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]
        ]);
        curl_multi_add_handle($multi, $open[$i]);
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);

    return array_map(static function ($curl) {
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string)curl_multi_getcontent($curl)];
    }, $open);
};
$totals = static function ($body) {
    $out = [];
    foreach (prometheusParse($body, false)['fog_http_requests_total']['samples'] ?? [] as $s) {
        $out[implode(' ', $s['labels'])] = $s['value'];
    }

    return $out;
};
$scrape = static function () use ($together) {
    return $together(['/fog/api/v1/system/metrics'], 'fog_h_metrics')[0];
};
list($status, $first) = $scrape();
$t->check("real APCu: a scrape is 200 (got $status)", 200 === $status);
$t->check('real APCu: fog_http_metrics_available is 1', false !== strpos($first, "\nfog_http_metrics_available 1\n"));
$got = $together(array_merge(array_fill(0, 20, '/fog/api/v1/os/1'), array_fill(0, 5, '/fog/api/v1/nothing/' . $mac)), WSAFE_BEARER);
$statuses = array_count_values(array_column($got, 0));
$t->check('real APCu: 20 reads and 5 unknown paths, at once ' . json_encode($statuses), [200 => 20, 404 => 5] == $statuses);
list(, $second) = $scrape();
$counts = $totals($second);
$t->check(
    'real APCu: the scrape counts them all, whichever process answered (got ' . json_encode($counts) . ')',
    20.0 === ($counts['indiv GET 2xx'] ?? null) && 5.0 === ($counts['none GET 4xx'] ?? null) && 1.0 === ($counts['metrics GET 2xx'] ?? null)
);
list(, $third) = $scrape();
$t->check('real APCu: the next scrape has the one before it', 2.0 === ($totals($third)['metrics GET 2xx'] ?? null));
$t->check('real APCu: no MAC in the text', false === strpos($third, $mac));
echo 'real APCu ', phpversion('apcu'), " in a web server with 4 processes, for example:\n";
echo implode("\n", preg_grep('/^fog_http_request.*(route="indiv"|TYPE)/', explode("\n", $third))), "\n";

$t->finish();
