<?php
/**
 * Runs the requests of a contract walk: isolation, child processes, answers.
 *
 * Shared by tests/lib/openapi-contract-walk.php (the unversioned routes and
 * v1) and tests/openapi-contract-v2.test.php. See the first one for why each
 * child runs with no network.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * The child calls this before the request (tests/lib/api-route-cgi.php).
 *
 * LoadGlobals builds FOGURLRequests on a live server. A storage node read
 * asks it whether the node is online: no network here, so it answers "no" at
 * once. Without it the read ends in a fatal on null.
 *
 * @param object $db The fake database, unused: this child is on a real one.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // LoadGlobals builds FOGSSH too. A task start syncs the U-Boot files over
    // it: here it cannot connect, as on a server whose TFTP host is down.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
        public $username;
        public $password;
        public $host;
        public function connect()
        {
            return false;
        }
    });
    // The GitHub and storage node answers of the v2 live lists, from a file.
    if ('' !== (string)getenv('V2F_HTTP')) {
        require_once __DIR__ . '/v2-http-stub.php';
        FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \V2fHttp((string)getenv('V2F_HTTP')));
    }
    // Only tests/api-v2.test.php sets it, and it loads the function.
    if ('' !== (string)getenv('SNAP_HIDE')) {
        v2fHide(...explode(':', (string)getenv('SNAP_HIDE')));
    }
    if ('' !== (string)getenv('SNAP_HIDE_OBJECT')) {
        v2fHideObject(...explode(':', (string)getenv('SNAP_HIDE_OBJECT')));
    }
    // GET /bandwidth/{dev} reads one fixed path, /sys/class/net: the child
    // points it at the fake interface the parent made.
    if ('' !== (string)getenv('CFW_SYSNET')) {
        FogTestHarness::setStatic('RouteSystem', '_sysClassNet', (string)getenv('CFW_SYSNET'));
    }
    // GET /system/export dumps the database with the installer's generated
    // config (DATABASE_*). The scratch database, by its unix socket or, with
    // no isolation, by TCP: the dsn's `host=` form takes the socket or the
    // port as a second DSN part.
    // DATABASE_NAME is the scratch database, from SNAP_REAL_DB: the child
    // needs the constant defined. Each constant is set only when not defined
    // already (the real-database bind may have defined it).
    $dsn = (string)getenv('FOG_TEST_DSN');
    $host = '';
    if (1 === preg_match('/unix_socket=([^;]+)/', $dsn, $m)) {
        $host = 'localhost;unix_socket=' . $m[1];
    } elseif (1 === preg_match('/host=([^;]+)/', $dsn, $m)) {
        $host = $m[1] . (1 === preg_match('/port=(\d+)/', $dsn, $m) ? ';port=' . $m[1] : '');
    }
    if ('' !== $host) {
        foreach (
            [
                'DATABASE_TYPE' => 'mysql',
                'DATABASE_HOST' => $host,
                'DATABASE_NAME' => (string)getenv('SNAP_REAL_DB'),
                'DATABASE_USERNAME' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
                'DATABASE_PASSWORD' => false === getenv('FOG_TEST_PASS') ? '' : (string)getenv('FOG_TEST_PASS'),
            ] as $constant => $value
        ) {
            if (!defined($constant)) {
                define($constant, $value);
            }
        }
    }
}

/**
 * The document as a response sees it: no writeOnly property, and none in a
 * `required` list. Recursive over every schema keyword that holds a schema.
 *
 * @param mixed $node A document, or a part of one.
 *
 * @return mixed
 */
function cfwResponseView($node)
{
    if (!is_array($node)) {
        return $node;
    }
    if (isset($node['properties']) && is_array($node['properties'])) {
        foreach ($node['properties'] as $name => $prop) {
            if (is_array($prop) && !empty($prop['writeOnly'])) {
                unset($node['properties'][$name]);
                if (isset($node['required'])) {
                    $node['required'] = array_values(array_diff((array)$node['required'], [$name]));
                    if (!count($node['required'])) {
                        unset($node['required']);
                    }
                }
            }
        }
    }
    foreach ($node as $key => $value) {
        $node[$key] = cfwResponseView($value);
    }

    return $node;
}

/**
 * Removes a directory this run made. Refuses a path outside the temp dir.
 *
 * @param string $dir The directory.
 *
 * @return void
 */
function cfwRemove($dir)
{
    if (0 !== strpos($dir, sys_get_temp_dir() . '/fog-cfw-') || !is_dir($dir)) {
        return;
    }
    foreach (new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    ) as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/**
 * Sets up what every child request runs inside (R5).
 *
 * Makes a temp work directory with an empty FOG_BASE_DIR and FOG_PKI_DIR,
 * and, when `unshare -rn` works, puts a `php-cgi` wrapper first in PATH so
 * every child runs with no network. A TCP database is bridged to a unix
 * socket by socat, because a network namespace cannot see the host's
 * loopback; a DSN that already names a unix socket is used as it is.
 *
 * @return array isolated (bool), why (string when not), base, pki, dsn (the
 *               DSN a child uses)
 */
function cfwIsolate()
{
    // tempnam() makes the name (unique, unguessable); the file is swapped for
    // a directory of the same name, not a path built from the pid.
    $work = (string)tempnam(sys_get_temp_dir(), 'fog-cfw-');
    unlink($work);
    $base = $work . '/base';
    $pki = $work . '/pki';
    $sysnet = $work . '/sysnet';
    // GET /bandwidth/{dev} reads /sys/class/net/<dev>/statistics. The route
    // reads that path from a static the child points here: one fake interface.
    foreach ([$work, $base, $pki, $sysnet . '/cfwnet0/statistics'] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            echo 'FAIL ' . basename(__FILE__) . ": cannot make the work directory $dir\n";
            exit(1);
        }
    }
    file_put_contents($sysnet . '/cfwnet0/statistics/tx_bytes', "1000\n");
    file_put_contents($sysnet . '/cfwnet0/statistics/rx_bytes', "2000\n");
    register_shutdown_function('cfwRemove', $work);
    $out = [
        'isolated' => false, 'why' => '', 'fix' => '', 'work' => $work, 'base' => $base, 'pki' => $pki,
        'sysnet' => $sysnet, 'dsn' => (string)getenv('FOG_TEST_DSN'),
    ];
    exec('unshare -rn true >/dev/null 2>&1', $unused, $rc);
    if (0 !== $rc) {
        $out['why'] = 'unshare -rn is unavailable';
        $out['fix'] = 'Run `sudo sysctl -w kernel.apparmor_restrict_unprivileged_userns=0` before the tests (Ubuntu 24.04 runners).';
        return $out;
    }
    $dsn = (string)getenv('FOG_TEST_DSN');
    if (false === strpos($dsn, 'unix_socket=')) {
        exec('command -v socat >/dev/null 2>&1', $unused, $rc);
        if (0 !== $rc || 1 !== preg_match('/host=([^;]+)/', $dsn, $h)) {
            $out['why'] = 'socat is missing, so a child cannot reach a TCP database';
            $out['fix'] = 'Install socat (for example `sudo apt-get install -y socat`), or give FOG_TEST_DSN a unix_socket.';
            return $out;
        }
        preg_match('/port=(\d+)/', $dsn, $p);
        $sock = $work . '/db.sock';
        // `nodelay` sets TCP_NODELAY on socat's TCP side, as mysqlnd does on
        // its own TCP sockets. Without it, Nagle's algorithm holds a small
        // write until the server's delayed ACK (~40 ms), and the client
        // writes small packets back to back (a statement close, then the
        // next prepare). In CI every statement cost ~40 ms of idle wait, so
        // a walk request took ~4 s instead of ~0.2 s (#2782).
        // `backlog`: socat lets only 5 connections wait. On a busy runner the
        // next one fails at once with "Resource temporarily unavailable".
        $proc = proc_open(
            ['socat', 'UNIX-LISTEN:' . $sock . ',fork,mode=0700,backlog=128', 'TCP:' . $h[1] . ':' . ($p[1] ?? '3306') . ',nodelay'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        register_shutdown_function(static function () use ($proc) {
            proc_terminate($proc);
        });
        for ($i = 0; $i < 100 && !file_exists($sock); $i++) {
            usleep(20000);
        }
        if (!file_exists($sock)) {
            $out['why'] = 'socat did not make the database socket';
            $out['fix'] = 'Check that socat can start and that the database host in FOG_TEST_DSN answers.';
            return $out;
        }
        $out['dsn'] = 'mysql:unix_socket=' . $sock;
    }
    // The wrapper: `command -v php-cgi` finds it first, so problemCgi() runs it.
    $real = problemCgiBinary();
    $bin = $work . '/bin';
    mkdir($bin, 0700);
    file_put_contents($bin . '/php-cgi', "#!/bin/sh\nexec unshare -rn " . escapeshellarg($real) . " \"\$@\"\n");
    chmod($bin . '/php-cgi', 0700);
    putenv('PATH=' . $bin . ':' . getenv('PATH'));
    $out['isolated'] = true;
    $out['cgi'] = $bin . '/php-cgi';

    return $out;
}

/**
 * Proves the wrapper isolates: a child run through it tries two connections.
 *
 * One goes to a listener this process holds on the host's own loopback, so
 * without a network namespace it CONNECTS (a closed port would be refused
 * either way and prove nothing). The other goes to a public address. Both
 * must fail under the wrapper.
 *
 * @param string $cgi  The php-cgi wrapper (or any command that runs php-cgi).
 * @param string $work A directory the probe script may be written to.
 *
 * @return array target => 'connected' or 'refused'; empty when the probe did not run
 */
function cfwProbeNetwork($cgi, $work)
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (false === $server) {
        return [];
    }
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($server, false), ':'), 1);
    $script = $work . '/network-probe.php';
    file_put_contents(
        $script,
        '<?php foreach (["127.0.0.1:' . $port . '", "1.1.1.1:53"] as $target) {'
        . ' list($host, $p) = explode(":", $target);'
        . ' $s = @fsockopen($host, (int)$p, $e, $m, 2);'
        . ' echo $target, " ", $s ? "connected" : "refused", "\n"; if ($s) { fclose($s); } }'
    );
    $lines = [];
    exec('env REDIRECT_STATUS=200 ' . escapeshellarg($cgi) . ' -q ' . escapeshellarg($script) . ' 2>/dev/null', $lines);
    fclose($server);
    @unlink($script);
    $out = [];
    foreach ($lines as $line) {
        if (1 === preg_match('/^(\S+) (connected|refused)$/', trim($line), $m)) {
            $out[$m[1]] = $m[2];
        }
    }

    return $out;
}

/**
 * Starts one request as a php-cgi child, without waiting for it.
 *
 * CFW_TRACE=1 times every request from inside the child (see
 * openapi-contract-trace.php) and the walk prints the averages at the end.
 *
 * stdin, stdout and stderr are files, not pipes: nothing has to read a pipe
 * while several children run.
 *
 * @param array $req method, uri, body, env (see $request)
 *
 * @return array the handle for cfwFinish()
 */
function cfwStart(array $req)
{
    // Under the run's own work directory (cfwIsolate()), which is removed at
    // the end, not loose in the system temp directory.
    $dir = $req['work'];
    $h = [
        'in' => (string)tempnam($dir, 'fog-cfw-in-'),
        'out' => (string)tempnam($dir, 'fog-cfw-out-'),
        'err' => (string)tempnam($dir, 'fog-cfw-err-'),
        'log' => (string)tempnam($dir, 'fog-cfw-log-'),
        'at' => microtime(true),
    ];
    file_put_contents($h['in'], $req['body']);
    $env = $req['env'] + [
        'SNAP_CHILD' => '1',
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => $req['script'],
        'REQUEST_METHOD' => $req['method'],
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'REQUEST_URI' => $req['uri'],
        'QUERY_STRING' => (string)parse_url($req['uri'], PHP_URL_QUERY),
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($req['body']),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $cmd = array_merge([problemCgiBinary(), '-q', '-d', 'error_log=' . $h['log'], '-d', 'log_errors=1', '-d', 'display_errors=0'], problemCgiCacheOptions());
    if (getenv('CFW_TRACE')) {
        $cmd[] = '-d';
        $cmd[] = 'auto_prepend_file=' . __DIR__ . '/openapi-contract-trace.php';
        $env['CFW_TRACE_FILE'] = $dir . '/cfw-trace.log';
    }
    $h['proc'] = proc_open(
        $cmd,
        [0 => ['file', $h['in'], 'r'], 1 => ['file', $h['out'], 'w'], 2 => ['file', $h['err'], 'w']],
        $pipes,
        null,
        $env
    );

    return $h;
}

/**
 * Reads a finished child: status, headers, body, log.
 *
 * @param array $h the handle from cfwStart()
 *
 * @return array
 */
function cfwFinish(array $h)
{
    proc_close($h['proc']);
    $out = (string)file_get_contents($h['out']);
    $log = (string)file_get_contents($h['log']);
    foreach (['in', 'out', 'err', 'log'] as $f) {
        @unlink($h[$f]);
    }
    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $headers = [];
    $status = 200;
    foreach (preg_split("/\r?\n/", (string)$parts[0]) as $line) {
        if (false === strpos($line, ':')) {
            continue;
        }
        list($name, $value) = array_map('trim', explode(':', $line, 2));
        $headers[strtolower($name)] = $value;
        if ('status' === strtolower($name)) {
            $status = (int)$value;
        }
    }

    return ['status' => $status, 'headers' => $headers, 'body' => (string)($parts[1] ?? ''), 'log' => $log, 'ms' => (microtime(true) - $h['at']) * 1000];
}

/**
 * Runs generators that yield requests, up to $slots children at once.
 *
 * A job is a generator: it yields a request and receives the answer, so the
 * steps of one job stay in order (create, update, delete) while the jobs of
 * different classes overlap.
 *
 * @param Generator[] $jobs  The jobs.
 * @param int         $slots Children at once.
 * @param array       $timing By reference: n and ms of every request.
 *
 * @return void
 */
function cfwRun(array $jobs, $slots, array &$timing)
{
    $queue = [];
    $running = [];
    foreach ($jobs as $i => $job) {
        if ($job->valid()) {
            $queue[$i] = $job->current();
        }
    }
    while (count($queue) || count($running)) {
        while (count($queue) && count($running) < $slots) {
            $i = array_key_first($queue);
            $running[$i] = cfwStart($queue[$i]);
            unset($queue[$i]);
        }
        usleep(3000);
        foreach ($running as $i => $h) {
            if (proc_get_status($h['proc'])['running']) {
                continue;
            }
            unset($running[$i]);
            $res = cfwFinish($h);
            $timing['n']++;
            $timing['ms'] += $res['ms'];
            $jobs[$i]->send($res);
            if ($jobs[$i]->valid()) {
                $queue[$i] = $jobs[$i]->current();
            }
        }
    }
}
