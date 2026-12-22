<?php
/**
 * The responses of one API prefix match its OpenAPI document (plan D5, D6,
 * A16), through the REAL router on a REAL database.
 *
 * Shared by tests/openapi-contract-v1.test.php and
 * tests/openapi-contract-unversioned.test.php. The caller sets `$cfg` and then
 * requires this file; the walk runs at once, in the caller's scope. `$cfg`:
 *
 *  - name        the label in messages
 *  - versioned   true: /api/v1, objects closed, v1 date-time rules.
 *                false: /api (frozen), objects open as published
 *  - prefix      the request path before the route
 *  - script      the test file, which the php-cgi child runs again
 *  - extraChecks optional callable($t, $doc, $manifest): the prefix's own
 *                document checks, run after the ratchet
 *
 * The skip list, its count and the never-2xx list are shared: both prefixes
 * walk the same 820 operations.
 *
 * WHAT IS PINNED
 *
 *  - Every operation of OpenAPI::document($cfg['versioned']) is either walked
 *    or on the commented skip list below, one reason each (R11). An operation
 *    that is neither fails, a skip entry for an operation the document no
 *    longer has fails, and the skip count is pinned: it may only go down.
 *  - Each 2xx body is valid against its documented response schema by
 *    opis/json-schema (tests/lib/openapi-contract.php), with the objects
 *    CLOSED on v1 (no key the document does not name) and as published
 *    (open) on the unversioned prefix. Each error body is valid against
 *    Problem, which stays open on both (ADR 0049). A 2xx status the document
 *    does not list fails.
 *  - A v1 date-time carries a zone, or is null (the StorageEpoch window).
 *  - No secret leaks (R6). The fixture plants a canary in every secret-bearing
 *    column; no body of any status carries one. The secret a create, a rotate
 *    or a token mint returns once is allowed in that one response and in no
 *    later one, and the follow-up GET omits it.
 *
 * ISOLATION (R5, side-effects.md). Every request runs in a php-cgi child
 * under `unshare -rn` (no network) with a temp FOG_BASE_DIR, FOG_PKI_DIR and
 * webroot, on a database that nothing but this test reaches. Without
 * `unshare -rn` the operations that can open a socket (storage node probes,
 * an image delete that cancels a task) are SKIPPED, never run unisolated. A
 * TCP database is reached from the child through a unix socket that socat
 * bridges, because a network namespace cannot see the host's loopback.
 *
 * Needs FOG_TEST_DSN, php-cgi and opis/json-schema in the root vendor/
 * (composer install at the repo root). CI fails, not skips, when the library
 * is missing.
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

require_once __DIR__ . '/openapi-contract-fixture.php';
require_once __DIR__ . '/openapi-contract.php';
require_once __DIR__ . '/prometheus-parser.php';

// The caller's $cfg, read by name so the dependency is explicit.
$cfg = $GLOBALS['cfg'];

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
    // GET /bandwidth/{dev} reads one fixed path, /sys/class/net: the child
    // points it at the fake interface the parent made.
    if ('' !== (string)getenv('CFW_SYSNET')) {
        FogTestHarness::setStatic('RouteSystem', '_sysClassNet', (string)getenv('CFW_SYSNET'));
    }
    // GET /system/export dumps the database with the installer's generated
    // config (DATABASE_*). The scratch database, by its unix socket: the
    // dsn's `host=` form takes the socket as a second DSN part.
    // DATABASE_NAME is the scratch database, from SNAP_REAL_DB: the child
    // needs the constant defined. Each constant is set only when not defined
    // already (the real-database bind may have defined it).
    if (1 === preg_match('/unix_socket=([^;]+)/', (string)getenv('FOG_TEST_DSN'), $sock)) {
        foreach (
            [
                'DATABASE_TYPE' => 'mysql',
                'DATABASE_HOST' => 'localhost;unix_socket=' . $sock[1],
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

if ('1' === (string)getenv('SNAP_CHILD')) {
    // Before boot, so init.php's own defaults do not take the names.
    if ('' !== (string)getenv('CFW_PKI')) {
        define('FOG_PKI_DIR', (string)getenv('CFW_PKI'));
    }
    if ('' !== (string)getenv('CFW_BASE')) {
        define('FOG_BASE_DIR', (string)getenv('CFW_BASE'));
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    // Skip like every other DB test. CI's `suite` job has no database on
    // purpose; the walk runs in the `schema on mariadb:11.8` leg, which sets
    // the DSN, and there every missing piece below fails closed.
    echo 'SKIP ' . $cfg['name'] . ": FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the contract walk did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}
$validator = openapi_contract_loader();
if (null === $validator) {
    if (getenv('CI')) {
        echo 'FAIL ' . $cfg['name'] . ": opis/json-schema is missing (composer install at the repo root)\n";
        exit(1);
    }
    echo 'SKIP ' . $cfg['name'] . ": opis/json-schema is not installed (composer install at the repo root)\n";
    exit(0);
}

/**
 * Operations that are not walked, with the reason. "VERB /path" is the
 * document's own template; {class} stands for every class that has it. A
 * stale entry fails. CFW_SKIP_COUNT pins the expanded count.
 */
const CFW_SKIP = [
    'POST /{class}/{id}/task' => 'Creates a task: WoL broadcast, SSH to the TFTP host and storage node probes (side-effects.md).',
    'DELETE /{class}/{id}/cancel' => 'Cancels a task: UbootTftpSync opens an SSH connection (side-effects.md).',
    'POST /{class}/createwithfile' => 'SFTP upload to the master storage node (side-effects.md).',
    'POST /{class}/{id}/uploadsnapinfiles' => 'SFTP upload to the master storage node (side-effects.md).',
    'POST /{class}/{id}/install' => 'Plugin install: plugin file operations and a schema change (side-effects.md).',
    'POST /{class}/{id}/pin' => 'Boot pin: needs a live boot session and a node (side-effects.md).',
    'POST /{class}/{id}/verify' => 'Image verification: a job for a storage node daemon (side-effects.md).',
    'GET /{class}/{id}/integrity' => 'Reads the image files on a storage node (side-effects.md).',
    'POST /webhook/{id}/test' => 'Outbound HTTP through Webhook/Transport.php (side-effects.md).',
    'POST /webhook/delivery/{id}/redeliver' => 'Needs a dead delivery and sends outbound HTTP (side-effects.md).',
    'POST /network/leases/import' => 'Imports DHCP leases from a file the server reads.',
    'GET /availablekernels' => 'Reads the releases from api.github.com: outbound network (side-effects.md).',
    'GET /availableinitrds' => 'Reads the releases from api.github.com: outbound network (side-effects.md).',
    'DELETE /bootpin/{id}' => 'Boot pin: needs a live boot session (side-effects.md).',
    'GET /agent/v1/enroll' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/enroll' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/identity/check' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/directory/rejoin/start' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/poll' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/renew' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'POST /agent/v1/result' => 'Out of scope (ADR 0050 / brief): the agent channel.',
    'GET /agent/v1/payload/{capability}/{id}' => 'Out of scope (ADR 0050 / brief): the agent channel.',
];
/**
 * Skipped on the unversioned prefix only. The v1 document does not list the
 * /agent/ management routes: the router answers 404 for every /api/v1/agent/*
 * path (Route::__construct(), the agent channel has its own version). All of
 * them are walked now (enrollments, tokens, token mint, token revoke, deny and
 * an unknown action), so the list is empty.
 */
const CFW_SKIP_UNVERSIONED = [];
/**
 * A walked operation with one action left out, and why. The operation counts
 * as walked; the walk checks it was.
 */
const CFW_PARTLY_WALKED = [
    'POST /agent/enrollment/{id}/{action}' => 'The approve action is not walked: it issues a certificate (agent scope). Deny and an unknown action are.',
];
/**
 * Walked operations that never answer 2xx in this rig, with the reason. Their
 * error bodies are checked against Problem; no success body can be. Reported,
 * not changed (the behavior is not v1-only, or the right answer is unclear).
 * The document says so on each create (OpenAPI::_createRefusedNote()).
 */
const CFW_NO_2XX = [
    'DELETE /hostdirectory/{id}' => 'No REST create seeds a row: the only rows are the fixture\'s, and the host has a directory operation (409).',
];
/**
 * CFW_NO_2XX for operations only the unversioned document lists. The v1
 * document has no POST /task and no POST /hostdirectory since 1.7.2: both
 * answer 405 there.
 */
const CFW_NO_2XX_UNVERSIONED = [
    'POST /hostdirectory' => 'Route::$serverOwnedFields lists hostID for hostdirectory, so a create that sends it is refused, and a create that omits it is refused too (HostDirectory::$databaseFieldsRequired): 400. The document marks hostID readOnly, which matches the router. Reported, not changed.',
    'POST /task' => 'Task lists `id` in databaseFieldsRequired, and RouteEntityWrite::_assertCreateRequired() reads it from a row that has no id yet, so a generic create always answers validation.required (400). Tasks are created through POST /{host,group}/{id}/task. Reported, not changed.',
];
/**
 * CFW_NO_2XX for operations only the v1 document lists. The same rule.
 */
const CFW_NO_2XX_V1 = [
    'POST /imagetransfer/{id}' => 'A grant needs a node that serves the image over HTTPS and answers the live TLS pin probe (ContentToken::nodeOffer()). The walk runs with no network, so every grant is refused (404 or 409). tests/api-imagetransfer-db.test.php checks the 201 body.',
];
/**
 * PHP warnings, notices and deprecations a walked operation may log, with the
 * pattern of the line and the reason. Any other one is a finding. May only
 * shrink: an entry whose line never appears fails until it is removed.
 * "VERB /{class}/leaf" is the document's template with the class generic.
 */
const CFW_LOG_ALLOWED = [];
/**
 * Fields the create loop may drop because the server refuses the fixture's value,
 * with the reason. "POST /path: field". Any other drop is a finding. May only
 * shrink: an entry that was not dropped this run fails until it is removed.
 */
const CFW_DROP_ALLOWED = [];
/**
 * Operations whose body may carry a stored secret, by design, with the reason.
 * Their child log is still scanned.
 */
const CFW_SECRETS_BY_DESIGN = [
    'GET /system/export' => 'The response is a dump of the whole database, credentials included: a backup, admin only.',
];
/**
 * Operations whose 400 and 401 are NOT a Problem, with the reason. The error
 * body check validates every 4xx against the Problem schema; these are
 * validated against the document's OAuthError schema instead. A ratchet row:
 * the count is pinned and may only go down, and each entry must have been
 * walked to a 4xx this run (ADR 0054 D1).
 */
const CFW_RFC_ERROR_BODY = [
    'POST /oauth/token' => 'The OAuth 2.0 token endpoint answers the RFC 6749 section 5.2 error object so that an OAuth client library can parse it.',
];
const CFW_RFC_ERROR_COUNT = 1;
/** The expanded skip counts. They may only go down: lower one with its entry. */
const CFW_SKIP_COUNT = 37;
const CFW_SKIP_COUNT_UNVERSIONED = 37;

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
        $proc = proc_open(
            ['socat', 'UNIX-LISTEN:' . $sock . ',fork,mode=0700', 'TCP:' . $h[1] . ':' . ($p[1] ?? '3306') . ',nodelay'],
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

// ---- the document, converted once and registered once.
FogTestHarness::boot($cfg['name']);
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-contract-test');
}
$doc = \FOG\Router\OpenAPI::document($cfg['versioned']);
// The RESPONSE view of the document. OAS 3.0: a `writeOnly` property is sent
// in a request and never returned, and a `required` that names one binds the
// request only. The converter drops annotations, so the view removes those
// properties here: a response that carries one then fails as an extra key.
$defsId = openapi_contract_register($validator, openapi_contract_defs(cfwResponseView($doc), $cfg['versioned']));
$t = new FogChecks();
$classes = cfxClassTables();

// ---- isolation: no network, a temp FOG_BASE_DIR and FOG_PKI_DIR.
$iso = cfwIsolate();
if ($cfg['versioned']) {
    $firmwareDir = $iso['base'] . '/firmware';
    mkdir($firmwareDir, 0700);
    $metadata = "\x28\xb5\x2f\xfd" . 'sample metadata';
    $catalog = gzencode((string)json_encode(['Items' => [[
        'Id' => 'firmware.xml.zst',
        'Blobs' => [
            ['Kind' => 1, 'Data' => hash('sha256', $metadata)],
            ['Kind' => 3, 'Data' => "-----BEGIN PKCS7-----\nsample signature"],
        ],
    ]]]));
    file_put_contents($firmwareDir . '/firmware.xml.zst', $metadata);
    file_put_contents($firmwareDir . '/firmware.xml.zst.jcat', (string)$catalog);
    file_put_contents($firmwareDir . '/sample.cab', "sample\x00cab\n");
}
echo $iso['isolated'] ? "isolation: unshare -rn (no network)\n" : 'isolation: NONE (' . $iso['why'] . ") - network-capable operations are skipped\n";
if (!$iso['isolated'] && getenv('CI')) {
    // CI must never walk less than a developer's box does, without a word.
    echo 'FAIL ' . $cfg['name'] . ': CI cannot isolate the walk (' . $iso['why'] . '). ' . ($iso['fix'] ?? '') . "\n";
    exit(1);
}

if ($iso['isolated']) {
    // The wrapper is only worth its name if a child under it cannot connect.
    $probe = cfwProbeNetwork($iso['cgi'], $iso['work']);
    $t->check('the isolation probe ran (' . json_encode($probe) . ')', 2 === count($probe));
    foreach ($probe as $target => $result) {
        $t->check("a child under the wrapper cannot connect to $target (it $result)", 'refused' === $result);
    }
}

$db = cfxBuild();
$pdo = wsafePdo($db);
$fkCount = cfxForeignKeyCount($pdo, $db);
$t->check("the fixture applied the production foreign keys (count $fkCount > 0)", $fkCount > 0);
if (0 === $fkCount) {
    // Nothing below means anything on a database without its constraints.
    $t->finish();
}
$canaries = cfxCanaries($pdo);
$t->check('the fixture planted canaries (' . count($canaries) . ')', count($canaries) > 10);

/** Primary key column of each table, from the create statement. */
$manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
$rowIds = static function ($table) use ($pdo, $manifest) {
    preg_match('/PRIMARY KEY \(`([^`]+)`\)/', $manifest['tables'][$table]['create'], $m);

    return array_map('intval', $pdo->query('SELECT `' . $m[1] . '` FROM `' . $table . '` ORDER BY `' . $m[1] . '`')->fetchAll(\PDO::FETCH_COLUMN));
};

// ---- one request through the real router, in an isolated child.
$timing = ['n' => 0, 'ms' => 0.0];
/** What a request is: the scheduler (cfwRun) runs it and sends the answer back. */
$request = static function ($method, $path, $body = null, array $more = []) use ($db, $iso, $cfg) {
    return [
        'method' => $method,
        'script' => $cfg['script'],
        'work' => $iso['work'],
        'uri' => $cfg['prefix'] . $path,
        'body' => '' === $body || null === $body ? '' : (is_string($body) ? $body : json_encode($body)),
        'env' => wsafeEnv($db, $more + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'CFW_SYSNET' => $iso['sysnet'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
            // v1 refuses a Bearer token and oauth/token over plain HTTP
            // (row 44); the walk is TLS unless a caller set HTTPS itself.
            'HTTPS' => 'on',
        ]),
    ];
};

// ---- what a response must satisfy.
/** Holds the once-only secrets, so a by-reference array is not inferred empty. */
final class CfwAllow
{
    /** @var array<string, string> */
    public $by = [];
}
$allow = new CfwAllow();     // a secret a response may carry once: value => the op that made it
$findings = [];  // "VERB template" => [problems]
$seen = [];      // "VERB template" => [status => count]
$problemRef = ['$ref' => '#/$defs/Problem'];
$find = static function ($key, $msg) use (&$findings) {
    // One line for a problem on every row of a list.
    $findings[$key][preg_replace('#/data/\d+#', '/data/N', $msg)] = true;
};
// A generator: `$r = yield from $walk(...)` sends the request and checks it.
$logAllowedSeen = [];  // CFW_LOG_ALLOWED entries whose line appeared
$dropSeen = [];  // "POST /path: field": a create that dropped a field the server refused
$rfcSeen = [];  // "VERB template" => [status => true]: a 400 or 401 checked as an RFC error body
$walk = static function ($method, $template, $path, $body = null, array $more = []) use ($request, $doc, $validator, $defsId, $problemRef, &$canaries, $allow, &$seen, &$logAllowedSeen, $classes, $find, $cfg, &$rfcSeen) {
    $key = strtoupper($method) . ' ' . $template;
    $r = yield $request($method, $path, $body, $more);
    $r['json'] = json_decode($r['body'], false);
    $status = $r['status'];
    // A 5xx is always a finding: no operation is pinned as a server error.
    if ($status >= 500) {
        $find($key, "$key [$status]: a server error (log: " . substr(preg_replace('/\s+/', ' ', $r['log']), 0, 260) . ')');
    }
    // The child's own error log: a PHP warning, notice or deprecation is a
    // defect the response never shows, and no log may carry a secret.
    if (preg_match_all('/PHP (?:Warning|Notice|Deprecated):[^\n]*/', $r['log'], $logged) > 0) {
        $generic = explode(' ', $key, 2);
        $generic = isset($classes[explode('/', trim($generic[1], '/'))[0]])
            ? $generic[0] . ' ' . preg_replace('#^/[^/]+#', '/{class}', $generic[1])
            : $key;
        foreach ($logged[0] as $line) {
            if (array_key_exists($generic, CFW_LOG_ALLOWED) && 1 === preg_match(CFW_LOG_ALLOWED[$generic][0], $line)) {
                $logAllowedSeen[$generic] = true;
                continue;
            }
            $find($key, "$key [$status]: the child log has " . substr(preg_replace('#/home/[^ ]*/#', '', $line), 0, 200));
        }
    }
    foreach ($canaries + $allow->by as $value => $source) {
        if ('' !== (string)$value && false !== strpos($r['log'], (string)$value)) {
            $find($key, "$key [$status]: the child log carries the secret of $source");
        }
    }
    if (getenv('CFW_ERRORS') && $status >= 400) {
        echo "ERR $method $path [$status] ", substr($r['body'], 0, 300), "\n";
    }
    // CFW_BODY="POST /imagetype" prints the request body and the whole answer.
    if (getenv('CFW_BODY') && false !== strpos("$method $path", getenv('CFW_BODY'))) {
        echo "BODY $method $path [$status] sent ", is_string($body) ? $body : json_encode($body), ' got ', substr($r['body'], 0, 1500), "\n";
    }
    $seen[$key][$status] = ($seen[$key][$status] ?? 0) + 1;
    $label = "$key [$status]";
    $op = $doc['paths'][$template][strtolower($method)] ?? null;
    if (null === $op) {
        $find($key, 'the document has no such operation');
        return $r;
    }
    // A secret of the response itself is allowed in that response only.
    $own = [];
    foreach ($allow->by as $value => $by) {
        if ($by === $key) {
            $own[$value] = true;
        }
    }
    foreach ($canaries + $allow->by as $value => $source) {
        if (isset(CFW_SECRETS_BY_DESIGN[$key])) {
            break;
        }
        if ('' !== (string)$value && false !== strpos($r['body'], (string)$value) && !isset($own[$value])) {
            $find($key, "$label leaks the secret of $source");
        }
    }
    if ($status >= 200 && $status < 300) {
        $resp = $op['responses'][(string)$status] ?? null;
        if (null === $resp) {
            $find($key, "$label: the document lists no such 2xx status");
            return $r;
        }
        $schema = $resp['content']['application/json']['schema'] ?? null;
        if (null === $schema) {
            return $r;
        }
        if (null === $r['json'] && 'null' !== trim($r['body'])) {
            $find($key, "$label: the body is not JSON");
            return $r;
        }
        $conv = openapi_contract_convert($schema, $cfg['versioned']);
        foreach (openapi_contract_validate($validator, $r['json'], $conv, $defsId) as $problem) {
            $find($key, "$label $problem");
        }
    } elseif ($status >= 400) {
        if (null === $r['json']) {
            $find($key, "$label: the error body is not JSON");
            return $r;
        }
        if (isset(CFW_RFC_ERROR_BODY[$key]) && in_array($status, [400, 401], true)) {
            // The RFC 6749 error object, named by the document itself.
            $rfcSeen[$key][$status] = true;
            $conv = openapi_contract_convert($doc['components']['schemas']['OAuthError'], $cfg['versioned']);
            foreach (openapi_contract_validate($validator, $r['json'], $conv, $defsId) as $problem) {
                $find($key, "$label (RFC error) $problem");
            }
            if (!is_object($r['json']) || !isset($r['json']->error)) {
                $find($key, "$label: the RFC error body has no error member");
            }
            if (!isset($op['responses'][(string)$status]['content']['application/json']['schema']['$ref'])
                || '#/components/schemas/OAuthError' !== $op['responses'][(string)$status]['content']['application/json']['schema']['$ref']
            ) {
                $find($key, "$label: the document does not name OAuthError for this status");
            }
        } else {
            foreach (openapi_contract_validate($validator, $r['json'], $problemRef, $defsId) as $problem) {
                $find($key, "$label (Problem) $problem");
            }
        }
    }

    return $r;
};

/** Classes whose requests can open a socket: walked only when isolated. */
const CFW_NEEDS_NETWORK_ISOLATION = ['storagenode' => '*', 'image' => 'DELETE'];
$needsIso = static function ($class, $method) {
    $m = CFW_NEEDS_NETWORK_ISOLATION[$class] ?? null;

    return null !== $m && ('*' === $m || $m === strtoupper($method));
};

/** Skip entries the isolation gap adds. */
$gapSkips = [];

$dump = getenv('CFW_DUMP');
// The webhook signing key: a key file this run owns (the route needs one).
mkdir($iso['pki'] . '/secrets', 0700, true);
file_put_contents($iso['pki'] . '/secrets/webhook.key', str_repeat('ab', 32));

// ---- first, the operations that return a secret once (R6). Every later
// body is scanned for these values, so the follow-up reads must omit them.
$secretOf = static function ($r, $field) {
    return is_object($r['json']) ? (string)($r['json']->$field ?? '') : '';
};
$hook = 0;
$mint = (static function () use ($walk, $secretOf, $t, $allow, &$hook) {
    $r = yield from $walk('POST', '/webhook', '/webhook', ['url' => 'https://192.0.2.50/hook', 'name' => 'cfw', 'events' => ['task.failed']]);
    $hook = is_object($r['json']) ? (int)($r['json']->id ?? 0) : 0;
    $t->check('the webhook create answered 2xx with a secret (got ' . $r['status'] . ')', in_array($r['status'], [200, 201], true) && 64 === strlen($secretOf($r, 'secret')));
    $allow->by[$secretOf($r, 'secret')] = 'POST /webhook';
    $r = yield from $walk('POST', '/webhook/{id}/rotate', "/webhook/$hook/rotate");
    $t->check('the webhook rotate answered 200 with a secret (got ' . $r['status'] . ')', 200 === $r['status'] && 64 === strlen($secretOf($r, 'secret')));
    $allow->by[$secretOf($r, 'secret')] = 'POST /webhook/{id}/rotate';
    unset($allow->by['']);
})();

/** One class: reads, then create, update and delete of its own row. */
$spares = [];
foreach ($classes as $info) {
    $spares[$info['table']] = max($rowIds($info['table']) ?: [0]);
}
$probes = [];
$expanded = [];  // class => true: its ?expand=all list was read
$classJob = static function ($class, $info) use ($walk, $rowIds, $doc, $needsIso, $iso, $classes, $spares, $pdo, $find, &$dropSeen, &$canaries, &$gapSkips, &$probes, &$expanded) {
    $table = $info['table'];
    $tpl = '/' . $class;
    $has = static function ($method, $template) use ($doc) {
        return isset($doc['paths'][$template][strtolower($method)]);
    };
    $ids = $rowIds($table);
    yield from $walk('GET', $tpl, $tpl);
    foreach (['count', 'ids', 'names'] as $leaf) {
        yield from $walk('GET', "$tpl/$leaf", "$tpl/$leaf");
    }
    // A class whose list documents ?expand is read once with every token.
    if (false !== strpos((string)($doc['paths'][$tpl]['get']['description'] ?? ''), '?expand accepts:')) {
        $expanded[$class] = true;
        yield from $walk('GET', $tpl, "$tpl?expand=all");
    }
    $template = null;
    // Row 0 has a NULL in every nullable column and row 1 a value in each. The
    // list already carries all four rows (a pre-boundary, an in-window date).
    foreach (array_slice($ids, 0, 2) as $i => $id) {
        if ($needsIso($class, 'GET') && !$iso['isolated']) {
            $gapSkips["GET $tpl/{id}"] = 'a storage node probe opens a socket; no isolation here';
            break;
        }
        $r = yield from $walk('GET', "$tpl/{id}", "$tpl/$id");
        if (1 === $i && 200 === $r['status']) {
            $template = json_decode($r['body'], true);
        }
    }
    // The fixture's last multicast session names an image that does not exist.
    if ('multicastsession' === $class) {
        $r = yield from $walk('GET', "$tpl/{id}", "$tpl/" . end($ids));
        $probes['multicastsession dangling image'] = is_object($r['json']) ? json_encode($r['json']->image ?? 'missing') : 'no body';
    }
    if ($has('GET', "$tpl/search/{item}")) {
        yield from $walk('GET', "$tpl/search/{item}", "$tpl/search/cf");
    }
    if ($has('GET', "$tpl/current")) {
        yield from $walk('GET', "$tpl/current", "$tpl/current");
    }
    if ($has('GET', "$tpl/export")) {
        yield from $walk('GET', "$tpl/export", "$tpl/export");
    }
    // Every write verb that can open a socket is listed, not only the first.
    // The class's own create seeds its update and delete: none of them runs.
    $unisolated = false;
    foreach (['POST' => $tpl, 'PUT' => "$tpl/{id}", 'PATCH' => "$tpl/{id}", 'DELETE' => "$tpl/{id}"] as $verb => $unused) {
        if ($needsIso($class, $verb) && !$iso['isolated']) {
            $unisolated = true;
        }
    }
    if ($unisolated) {
        foreach (['POST' => $tpl, 'PUT' => "$tpl/{id}", 'PATCH' => "$tpl/{id}", 'DELETE' => "$tpl/{id}"] as $verb => $path) {
            if ($has($verb, $path)) {
                $gapSkips["$verb $path"] = 'no network isolation';
            }
        }
        return;
    }
    // POST /group/join: get or create by name. The first call creates, the
    // second finds the same group; the rows it made are deleted again.
    if ($has('POST', "$tpl/join")) {
        $joinName = 'cfwjoin' . substr(md5($class), 0, 4);
        yield from $walk('POST', "$tpl/join", "$tpl/join", ['names' => [$joinName]]);
        yield from $walk('POST', "$tpl/join", "$tpl/join", ['names' => [$joinName]]);
        // A falsy `hosts` ("", false, 0) means no hosts: still 201. A PHP 8
        // TypeError here would answer 500 on a frozen status.
        $r = yield from $walk('POST', "$tpl/join", "$tpl/join", ['names' => [$joinName], 'hosts' => '']);
        $probes['group join with falsy hosts'] = $r['status'];
        $r = yield from $walk('GET', "$tpl/search/{item}", "$tpl/search/$joinName");
        foreach ((array)($r['json']->data ?? []) as $made) {
            yield from $walk('DELETE', "$tpl/{id}", "$tpl/" . (int)$made->id);
        }
    }
    // POST /{class}/import: the export document, read back as the input. The
    // input is built in the work dir. The first import sends every row back
    // (all are on the server: reported and skipped); the second sends one row
    // under a new name, and what it made is deleted again.
    if ($has('POST', "$tpl/import") && $has('GET', "$tpl/export")) {
        $r = yield from $walk('GET', "$tpl/export", "$tpl/export");
        $export = json_decode($r['body'], true);
        if (is_array($export) && isset($export['rows'][0]) && is_array($export['rows'][0])) {
            $file = $iso['work'] . '/import-' . $class . '.json';
            file_put_contents($file, json_encode($export));
            yield from $walk('POST', "$tpl/import", "$tpl/import", (string)file_get_contents($file));
            $impName = 'cfwimp' . substr(md5($class), 0, 6);
            $one = $export;
            $one['rows'] = [$export['rows'][0]];
            unset($one['rows'][0]['id']);
            foreach (['name', 'username'] as $nameField) {
                if (array_key_exists($nameField, $one['rows'][0])) {
                    $one['rows'][0][$nameField] = $impName;
                }
            }
            file_put_contents($file, json_encode($one));
            yield from $walk('POST', "$tpl/import", "$tpl/import", (string)file_get_contents($file));
            if ($has('GET', "$tpl/search/{item}")) {
                $r = yield from $walk('GET', "$tpl/search/{item}", "$tpl/search/$impName");
                foreach ((array)($r['json']->data ?? []) as $made) {
                    yield from $walk('DELETE', "$tpl/{id}", "$tpl/" . (int)$made->id);
                }
            }
        }
    }
    // A class with no create in the document (v1 task, since 1.7.2) still
    // has its update and delete walked, on the last fixture row.
    $canCreate = $has('POST', $tpl);
    if (!is_array($template) || (!$canCreate && !$has('PUT', "$tpl/{id}"))) {
        return;
    }
    // Create from the fixture row: its own fields, a new name, no id.
    // A property the document marks readOnly is not sent: it is the server's.
    $props = $doc['components']['schemas'][ucfirst($class)]['properties'] ?? [];
    $body = $template;
    unset($body['id']);
    foreach ($props as $field => $schema) {
        if (!empty($schema['readOnly'])) {
            unset($body[$field]);
        }
    }
    // An embedded object or list is computed, not a field to send.
    $body = array_filter($body, static function ($value) {
        return !is_array($value);
    });
    $name = 'cn' . substr(md5($class), 0, 6);
    // The name of a role permission is a permission the registry knows: the
    // three names below are three names no fixture role holds.
    $names = 'rolepermission' === $class ? ['printer.view', 'printer.edit', 'printer.delete'] : [$name, $name . 'u', $name . 'p'];
    if (array_key_exists('name', $body)) {
        $body['name'] = $names[0];
    }
    // firmwareFirst is for a Deploy task only; the fixture task is not one.
    unset($body['firmwareFirst']);
    // `type` is a UNIQUE key of imageTypes, and a create that repeats one
    // overwrites that row (reported, see the findings in the PR notes).
    if ('imagetype' === $class) {
        $body['type'] = 'cfw' . substr(md5($class), 0, 6);
    }
    if (array_key_exists('slug', $body)) {
        $body['slug'] = $name;
    }
    // A writeOnly secret never comes back, so the template has no value. Send
    // a recognizable one and watch every later body for it.
    foreach ($props as $field => $schema) {
        if (!empty($schema['writeOnly'])) {
            $body[$field] = 'CNRYW' . substr(md5($class . $field), 0, 12) . 'aA1!';
            $canaries[$body[$field]] = "the $field written to $class";
        }
    }
    // hostID is server-owned on hostdirectory, so a create that sends it is
    // refused. The document says so on POST /hostdirectory; this pins it.
    // The v1 document has no such POST (405 there), so only the unversioned
    // walk sends it.
    if ('hostdirectory' === $class && $canCreate) {
        $r = yield from $walk('POST', $tpl, $tpl, ['hostID' => $ids[0]]);
        $probes['hostdirectory create with hostID'] = $r['status'];
    }
    $new = null;
    $shifted = false;
    for ($try = 0; $canCreate && $try < 8; $try++) {
        $r = yield from $walk('POST', $tpl, $tpl, $body);
        // v1 answers 201, the unversioned prefix 200.
        if (in_array($r['status'], [200, 201], true) && is_object($r['json'])) {
            $new = (int)($r['json']->id ?? 0);
            break;
        }
        $duplicate = 409 === $r['status'] && is_object($r['json']) && 'resource.duplicate' === ($r['json']->code ?? null);
        // A duplicate key: point the first reference at the spare parent row
        // the fixture keeps (the last id of the class it names).
        if (!$shifted && $duplicate) {
            $shifted = true;
            foreach ($props as $field => $schema) {
                $ref = $schema['x-fog-references']['class'] ?? null;
                // The model does not always declare the relation: hostID is
                // the host class, bundleID the bundle class.
                if (null === $ref && 'id' !== $field && 'id' === strtolower(substr($field, -2))) {
                    $ref = strtolower(substr($field, 0, -2));
                }
                if (null !== $ref && isset($body[$field]) && isset($classes[$ref])) {
                    // The spare as the fixture left it. Another job creates
                    // and deletes rows of that class while this one runs, so
                    // the live last id is not stable.
                    $body[$field] = $spares[$classes[$ref]['table']];
                    continue 2;
                }
            }
        }
        // A duplicate on a plain string field (a mac, a short name) once the
        // reference is spared: the fixture value is taken by a seeded row. The
        // 409 names the field; send a new value (never a date or a reference).
        if ($duplicate) {
            $fresh = false;
            // The 409 must be true. A composite unique key names every clashing
            // field, so ONE row has to hold all the values sent, together, in
            // the named fields' columns. If none does, it is a finding. A named
            // field with no column or no sent value (a server-owned field) is
            // left out: a real clash still needs a row holding the rest.
            $match = [];
            foreach ((array)($r['json']->errors ?? []) as $e) {
                $f = (string)($e->field ?? '');
                $column = $props[$f]['x-fog-column'] ?? null;
                if (null === $column || !array_key_exists($f, $body)) {
                    continue;
                }
                $match[$column] = $body[$f];
            }
            if (count($match)) {
                $where = implode(' AND ', array_map(static function ($column) {
                    return '`' . $column . '` = ?';
                }, array_keys($match)));
                $held = $pdo->prepare('SELECT COUNT(*) FROM `' . $classes[$class]['table'] . '` WHERE ' . $where);
                $held->execute(array_values($match));
                if (0 === (int)$held->fetchColumn()) {
                    $find("POST $tpl", "POST $tpl [409]: resource.duplicate on " . implode('+', array_keys($match)) . ', and no one row holds the value(s) sent (409 on a value no row holds)');
                }
            }
            foreach ((array)($r['json']->errors ?? []) as $e) {
                $f = (string)($e->field ?? '');
                // A field with an enum keeps its value: a changed one is not
                // in the list, so the retry would be refused for that instead
                // (a hardware model rule's source and mode, #2651).
                if (isset($body[$f]) && is_string($body[$f]) && !isset($props[$f]['x-fog-references']) && !isset($props[$f]['enum']) && 'id' !== strtolower(substr($f, -2)) && 1 !== preg_match('/^\d{4}-\d\d-\d\d/', $body[$f])) {
                    $body[$f] = 1 === preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/i', $body[$f])
                        ? sprintf('aa:bb:cc:ee:ff:%02x', 16 + $try)
                        : substr($body[$f], 0, -1) . chr(97 + $try);
                    $fresh = true;
                }
            }
            if ($fresh) {
                continue;
            }
        }
        // Drop the field the server names and try again.
        $named = [];
        foreach ((array)($r['json']->errors ?? []) as $e) {
            $named[] = (string)($e->field ?? '');
        }
        $named[] = (string)strtok((string)($r['json']->detail ?? ''), ' ');
        $named = array_filter($named, static function ($f) use ($body) {
            return '' !== $f && array_key_exists($f, $body);
        });
        if (!count($named)) {
            break;
        }
        // Dropping a field the server refused hides a bad fixture or a bad
        // document: each drop is a finding unless it is pinned with a reason.
        // (A readOnly field was never sent, so a field here is a writable one.)
        foreach ($named as $f) {
            $dropKey = "POST $tpl: $f";
            $dropSeen[$dropKey] = true;
            if (!array_key_exists($dropKey, CFW_DROP_ALLOWED)) {
                $find("POST $tpl", "POST $tpl [{$r['status']}]: the server refused the writable field $f, and the walk dropped it to go on (not pinned in CFW_DROP_ALLOWED)");
            }
        }
        $body = array_diff_key($body, array_flip($named));
    }
    $target = $new ?: end($ids);
    $edit = $body;
    if (array_key_exists('name', $edit)) {
        $edit['name'] = $names[1];
    }
    yield from $walk('PUT', "$tpl/{id}", "$tpl/$target", $edit);
    $patch = array_key_exists('name', $edit) ? ['name' => $names[2]] : [];
    yield from $walk('PATCH', "$tpl/{id}", "$tpl/$target", $patch ?: new \stdClass());
    // PUT /{class}/join: the same fields for every id named. The row this job
    // made, and no ids at all (matches nothing, still 202).
    if ($has('PUT', "$tpl/join")) {
        yield from $walk('PUT', "$tpl/join", "$tpl/join", $patch + ['ids' => [$target]]);
        yield from $walk('PUT', "$tpl/join", "$tpl/join", $patch + ['ids' => []]);
    }
    yield from $walk('DELETE', "$tpl/{id}", "$tpl/$target");
    yield from $walk('GET', "$tpl/{id}", "$tpl/$target");
};

/** The fixed routes. The follow-up reads of the create-once secrets come first. */
$oauthDirect = [];  // label => the answer of a request the document has no operation for
$fixedJob = static function () use ($walk, $request, $rowIds, $pdo, $find, &$hook, $doc, $iso, $allow, &$canaries, &$gapSkips, &$probes, &$oauthDirect) {
    // The server's own network statistics, from the fake interface the parent
    // made (the child points RouteSystem::$_sysClassNet at it).
    $r = yield from $walk('GET', '/bandwidth/{dev}', '/bandwidth/cfwnet0');
    $probes['bandwidth'] = $r['status'] . ' ' . $r['body'];
    // A node's log files come from the node over the network: offline here, so
    // the answer is the empty list. Walked only when no socket can open.
    $nodes = $rowIds('nfsGroupMembers');
    if ($iso['isolated']) {
        yield from $walk('GET', '/logfiles/{id}', '/logfiles/' . $nodes[1]);
        yield from $walk('GET', '/logfiles/{id}', '/logfiles/' . $nodes[0]);
    } else {
        $gapSkips['GET /logfiles/{id}'] = 'a storage node probe opens a socket; no isolation here';
    }
    // The dump of the scratch database, through Mysqldump and the config the
    // child defines (apiRouteRigHook()).
    $r = yield from $walk('GET', '/system/export', '/system/export');
    $probes['system export'] = $r['status'] . ' ' . ($r['headers']['content-type'] ?? '') . ' ' . (false !== strpos($r['body'], 'CREATE TABLE') ? 'CREATE TABLE' : 'no dump');
    // The metrics (ADR 0067): v1 only, with a token whose own scope list names
    // the permission. The body is not JSON, so it is parsed here.
    if (isset($doc['paths']['/system/metrics'])) {
        $metricsToken = 'fog_cfw_metrics_token';
        $pdo->prepare(
            'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)'
        )->execute(['cfwmetrics', hash('sha256', $metricsToken), '["system.metrics.view"]']);
        $canaries[hash('sha256', $metricsToken)] = 'the stored hash of the metrics token';
        foreach (['text/plain' => false, 'application/openmetrics-text' => true] as $accept => $open) {
            $r = yield from $walk(
                'GET',
                '/system/metrics',
                '/system/metrics',
                null,
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $metricsToken, 'HTTP_ACCEPT' => $accept]
            );
            try {
                $parsed = count(prometheusParse($r['body'], $open)) > 0 ? 'parsed' : 'empty';
            } catch (\RuntimeException $e) {
                $parsed = $e->getMessage();
            }
            $probes['metrics as ' . $accept] = $r['status'] . ' ' . strtok((string)($r['headers']['content-type'] ?? ''), ';') . ' ' . $parsed;
        }
    }
    // The image transfer routes (ADR 0055): v1 only and Bearer only. The list
    // with the walk's Bearer token, the same list on the walk's legacy token
    // pair (401), and a grant for a seeded image. No seeded image has a
    // verified copy on a serving node, so the grant answers a refusal. A
    // token it did mint is a create-once secret.
    if (isset($doc['paths']['/imagetransfer'])) {
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
        yield from $walk('GET', '/imagetransfer', '/imagetransfer', null, $bearer);
        yield from $walk('GET', '/imagetransfer/versions', '/imagetransfer/versions', null, $bearer);
        $probes['peer versions without Bearer'] = (yield from $walk(
            'GET', '/imagetransfer/versions', '/imagetransfer/versions'
        ))['status'];
        $firmware = '/imagetransfer/firmware';
        $export = yield from $walk('GET', $firmware, $firmware, null, $bearer);
        $probes['firmware export manifest'] = $export['status'];
        $probes['firmware export without Bearer'] = (yield from $walk('GET', $firmware, $firmware))['status'];
        $file = yield $request('GET', $firmware . '?file=sample.cab', null, $bearer);
        $probes['firmware export CAB'] = 200 === $file['status']
            && 'application/octet-stream' === ($file['headers']['content-type'] ?? '')
            && "sample\x00cab\n" === $file['body'];
        $probes['imagetransfer without Bearer'] = (yield from $walk('GET', '/imagetransfer', '/imagetransfer'))['status'];
        $r = yield from $walk('POST', '/imagetransfer/{id}', '/imagetransfer/' . $rowIds('images')[0], null, $bearer);
        if (201 === $r['status'] && is_object($r['json'])) {
            $allow->by[(string)($r['json']->token ?? '')] = 'POST /imagetransfer/{id}';
            unset($allow->by['']);
        }
    }
    // The agent management routes: unversioned only (the v1 router answers 404
    // for /agent/*, and the v1 document does not list them).
    if (isset($doc['paths']['/agent/tokens'])) {
        yield from $walk('GET', '/agent/enrollments', '/agent/enrollments');
        yield from $walk('GET', '/agent/tokens', '/agent/tokens');
        $r = yield from $walk('POST', '/agent/token', '/agent/token', ['name' => 'cfwtoken', 'uses' => 1, 'expires' => date('Y-m-d H:i:s', time() + 3600)]);
        $secret = is_object($r['json']) ? (string)($r['json']->token ?? '') : '';
        $minted = is_object($r['json']) ? (int)($r['json']->id ?? 0) : 0;
        if ('' !== $secret) {
            // Returned once, here. Neither it nor its stored hash comes back.
            $allow->by[$secret] = 'POST /agent/token';
            $canaries[hash('sha256', $secret)] = 'the stored hash of the minted agent token';
        }
        yield from $walk('GET', '/agent/tokens', '/agent/tokens');
        yield from $walk('DELETE', '/agent/token/{id}', "/agent/token/$minted");
        // Deny a pending enrollment, deny it again (not pending: 409) and an
        // unknown action (404). Approve is not walked: it issues a certificate.
        $enrollments = $rowIds('agentEnrollment');
        yield from $walk('POST', '/agent/enrollment/{id}/{action}', "/agent/enrollment/{$enrollments[0]}/deny");
        yield from $walk('POST', '/agent/enrollment/{id}/{action}', "/agent/enrollment/{$enrollments[0]}/deny");
        yield from $walk('POST', '/agent/enrollment/{id}/{action}', "/agent/enrollment/{$enrollments[1]}/cfwunknown");
        yield from $walk('GET', '/agent/enrollments', '/agent/enrollments');
    }
    // Remove an agent seat of a host (the host channel, not /agent/v1/*): a
    // seat row made here, then a seat that is not there (404), and no os (400).
    $seatHost = $rowIds('hosts')[0];
    $pdo->prepare('INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (?, ?, ?)')->execute([$seatHost, 'cfwos', str_repeat('c', 64)]);
    yield from $walk('POST', '/host/{id}/seat/remove', "/host/$seatHost/seat/remove", ['os' => 'cfwos']);
    yield from $walk('POST', '/host/{id}/seat/remove', "/host/$seatHost/seat/remove", ['os' => 'cfwos']);
    yield from $walk('POST', '/host/{id}/seat/remove', "/host/$seatHost/seat/remove", new \stdClass());
    // The archived generations of an image (#2331): rows only, no file. An
    // image of its own (a copy of the first fixture image, so every column
    // the fixture fills is filled), primary in the group of a master node,
    // with two archived generations. Restore makes a disabled image and a
    // request row; delete marks the generation; the service never runs here.
    $master = $pdo->query("SELECT `ngmID`, `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmIsMasterNode` = '1' ORDER BY `ngmID` LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    $copy = $pdo->query('SELECT * FROM `images` ORDER BY `imageID` LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
    if (!is_array($master) || !is_array($copy)) {
        $find('GET /image/{id}/generations', 'the fixture has no master storage node or no image to copy');
    } else {
        unset($copy['imageID']);
        $copy['imageName'] = 'cfwgen';
        $copy['imagePath'] = 'cfwgen';
        // Image requires an OS; the fixture row leaves it NULL.
        $copy['imageOSID'] = $rowIds('os')[0];
        $pdo->prepare('INSERT INTO `images` (`' . implode('`, `', array_keys($copy)) . '`) VALUES (' . implode(', ', array_fill(0, count($copy), '?')) . ')')
            ->execute(array_values($copy));
        $genImage = (int)$pdo->lastInsertId();
        // A restore needs the archive on an ENABLED master node of one of
        // the image's groups (#2961): a disabled node runs no service, so
        // the request would never be filled. The fixture leaves ngmIsEnabled
        // empty, so enable this one node.
        $pdo->prepare("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = ?")
            ->execute([(int)$master['ngmID']]);
        $pdo->prepare('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (?, ?, 1)')
            ->execute([$genImage, (int)$master['ngmGroupID']]);
        $archive = $pdo->prepare("INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`) VALUES (?, ?, ?, 'archived', 1048576, '2026-12-14 08:00:00')");
        $archive->execute([$genImage, 1, (int)$master['ngmID']]);
        $archive->execute([$genImage, 2, (int)$master['ngmID']]);
        yield from $walk('GET', '/image/{id}/generations', "/image/$genImage/generations");
        // A restore (2xx), the same again (409: its name and path exist) and
        // a generation with no row (404).
        yield from $walk('POST', '/image/{id}/generations/{gen}/restore', "/image/$genImage/generations/1/restore");
        yield from $walk('POST', '/image/{id}/generations/{gen}/restore', "/image/$genImage/generations/1/restore");
        yield from $walk('POST', '/image/{id}/generations/{gen}/restore', "/image/$genImage/generations/99/restore");
        // Delete one with no open restore (2xx), then one that has none (404).
        yield from $walk('DELETE', '/image/{id}/generations/{gen}', "/image/$genImage/generations/2");
        yield from $walk('DELETE', '/image/{id}/generations/{gen}', "/image/$genImage/generations/99");
        // Protect and label a generation (S5): 2xx, no key (400), no row
        // (404), a pending row (409); then a delete of the protected one (409).
        $pdo->prepare("INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`) VALUES (?, 3, ?, 'pending', 0, '2026-12-14 08:00:00')")
            ->execute([$genImage, (int)$master['ngmID']]);
        yield from $walk('PATCH', '/image/{id}/generations/{gen}', "/image/$genImage/generations/1", ['protected' => true, 'label' => 'cfw label']);
        yield from $walk('PATCH', '/image/{id}/generations/{gen}', "/image/$genImage/generations/1", new \stdClass());
        yield from $walk('PATCH', '/image/{id}/generations/{gen}', "/image/$genImage/generations/99", ['protected' => true]);
        yield from $walk('PATCH', '/image/{id}/generations/{gen}', "/image/$genImage/generations/3", ['protected' => true]);
        yield from $walk('DELETE', '/image/{id}/generations/{gen}', "/image/$genImage/generations/1");
        yield from $walk('GET', '/image/{id}/generations', "/image/$genImage/generations");
    }
    yield from $walk('GET', '/webhook/{id}', "/webhook/$hook");
    yield from $walk('GET', '/webhook', '/webhook');
    yield from $walk('GET', '/webhook/{id}/deliveries', "/webhook/$hook/deliveries");
    foreach ($rowIds('webhookEndpoints') as $seeded) {
        yield from $walk('GET', '/webhook/{id}', "/webhook/$seeded");
        yield from $walk('GET', '/webhook/{id}/deliveries', "/webhook/$seeded/deliveries");
    }
    yield from $walk('PUT', '/webhook/{id}', "/webhook/$hook", ['name' => 'cfw2', 'url' => 'https://192.0.2.51/hook', 'events' => ['task.completed'], 'enabled' => true]);
    yield from $walk('PATCH', '/webhook/{id}', "/webhook/$hook", ['name' => 'cfw3']);
    yield from $walk('GET', '/webhook/{id}', "/webhook/$hook");
    yield from $walk('DELETE', '/webhook/{id}', "/webhook/$hook");
    yield from $walk('GET', '/webhook/{id}', "/webhook/$hook");
    foreach (['/whoami', '/system/info', '/system/openapi', '/system/savedfilters', '/system/savedfiltertargets', '/system/userprefs', '/settings/cache', '/pendingmacs'] as $fixed) {
        yield from $walk('GET', $fixed, $fixed);
    }
    yield from $walk('POST', '/settings/cache/flush', '/settings/cache/flush');
    yield from $walk('POST', '/settings/cache/refresh', '/settings/cache/refresh');
    yield from $walk('GET', '/unisearch', '/unisearch?q=cf');
    yield from $walk('POST', '/unisearch', '/unisearch', ['q' => 'cf']);
    yield from $walk('GET', '/unisearch/{item}', '/unisearch/cf');
    yield from $walk('POST', '/unisearch/{item}', '/unisearch/cf', ['q' => 'cf']);
    $r = yield from $walk('POST', '/system/savedfilters', '/system/savedfilters', ['table' => 'host', 'name' => 'cfwfilter', 'value' => '{}', 'global' => false]);
    $filterId = 0;
    foreach ((array)($r['json']->filters ?? []) as $f) {
        if ('cfwfilter' === ($f->name ?? '')) {
            $filterId = (int)$f->id;
        }
    }
    yield from $walk('GET', '/system/savedfilter/{id}', "/system/savedfilter/$filterId");
    yield from $walk('PUT', '/system/savedfilter/{id}', "/system/savedfilter/$filterId", ['name' => 'cfwfilter2']);
    yield from $walk('DELETE', '/system/savedfilter/{id}', "/system/savedfilter/$filterId");
    yield from $walk('POST', '/system/userpref/{key}', '/system/userpref/cfw.key', ['value' => 'one']);
    yield from $walk('GET', '/system/userpref/{key}', '/system/userpref/cfw.key');
    yield from $walk('PUT', '/system/userpref/{key}', '/system/userpref/cfw.key', ['value' => 'two']);
    yield from $walk('DELETE', '/system/userpref/{key}', '/system/userpref/cfw.key');

    // The OAuth token endpoint (ADR 0054): /api/v1 only. A client bound to an
    // API-only user that holds host.view, then the grant, then the errors.
    $cfwSecret = 'cfw-oauth-client-secret';
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES (9101, 'cfwoauth', 'x', 1, 1)");
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rAllowedNetworks`) VALUES (9101, 'cfwoauthrole', '')");
    $pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (9101, 'host.view')");
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (9101, 9101)');
    $pdo->prepare(
        'INSERT INTO `oauthClients` (`ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`, `ocEnabled`) VALUES (?, ?, 9101, ?, ?, 1)'
    )->execute(['fogc_cfw0000000000000000000000000000', hash('sha256', $cfwSecret), 'cfw', '["host.view"]']);
    $canaries[hash('sha256', $cfwSecret)] = 'the stored hash of the OAuth client secret';
    $canaries[$cfwSecret] = 'the OAuth client secret';
    $form = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    $basic = static function ($secret) {
        return ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('fogc_cfw0000000000000000000000000000:' . $secret)];
    };
    if (isset($doc['paths']['/oauth/token'])) {
        $r = yield from $walk('POST', '/oauth/token', '/oauth/token', 'grant_type=client_credentials', $form + $basic($cfwSecret));
        $issued = is_object($r['json']) ? (string)($r['json']->access_token ?? '') : '';
        if ('' !== $issued) {
            // Returned once, here. Only its hash is stored.
            $allow->by[$issued] = 'POST /oauth/token';
            $canaries[hash('sha256', $issued)] = 'the stored hash of the issued OAuth access token';
        }
        // 401 (Basic, wrong secret), 400 (a grant that is not supported, an
        // unknown scope, a body client with a wrong secret).
        yield from $walk('POST', '/oauth/token', '/oauth/token', 'grant_type=client_credentials', $form + $basic('wrong'));
        yield from $walk('POST', '/oauth/token', '/oauth/token', 'grant_type=password', $form + $basic($cfwSecret));
        yield from $walk('POST', '/oauth/token', '/oauth/token', 'grant_type=client_credentials&scope=snapin.view', $form + $basic($cfwSecret));
        yield from $walk('POST', '/oauth/token', '/oauth/token', 'grant_type=client_credentials&client_id=fogc_cfw0000000000000000000000000000&client_secret=wrong', $form);
    }
    // FOS's progress route. It takes no API credential: a MAC no host has
    // is refused before anything is read or written, as a Problem.
    if (isset($doc['paths']['/fos/v1/task/progress'])) {
        yield from $walk(
            'POST',
            '/fos/v1/task/progress',
            '/fos/v1/task/progress',
            json_encode(['mac' => '00:00:5e:00:53:01', 'fogreporttoken' => str_repeat('0', 64)]),
            ['CONTENT_TYPE' => 'application/json']
        );
        // And a 200: a host of its own with one MAC, a queued deploy of an
        // image with an OS, and the hash of the report token FOS was given.
        // Copies of fixture rows, so every column the fixture fills is filled.
        // The task is closed after the walk, so no later operation sees it.
        $copyRow = static function ($table, $key, array $set) use ($pdo) {
            $row = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY `' . $key . '` LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return 0;
            }
            unset($row[$key]);
            $row = array_merge($row, $set);
            $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
                ->execute(array_values($row));

            return (int)$pdo->lastInsertId();
        };
        $progToken = hash('sha256', 'cfwprogress');
        $progHost = $copyRow('hosts', 'hostID', ['hostName' => 'cfwprogress']);
        $progImage = $copyRow('images', 'imageID', ['imageName' => 'cfwprogress', 'imagePath' => 'cfwprogress', 'imageOSID' => $rowIds('os')[0]]);
        $progMac = $progHost ? $copyRow('hostMAC', 'hmID', ['hmHostID' => $progHost, 'hmMAC' => '00:00:5e:00:53:02', 'hmPrimary' => '1']) : 0;
        $progTask = ($progHost && $progImage && $progMac) ? $copyRow('tasks', 'taskID', [
            'taskHostID' => $progHost,
            'taskImageID' => $progImage,
            'taskTypeID' => 1,
            'taskStateID' => 3,
            'taskReportTokenHash' => hash('sha256', $progToken),
        ]) : 0;
        if (!$progTask) {
            $find('POST /fos/v1/task/progress', 'the fixture has no host, image, MAC or task row to copy');
        } else {
            yield from $walk(
                'POST',
                '/fos/v1/task/progress',
                '/fos/v1/task/progress',
                json_encode([
                    'mac' => '00:00:5e:00:53:02',
                    'fogreporttoken' => $progToken,
                    'bytes_done' => 1048576,
                    'bytes_total' => 4194304,
                    'rate_bps' => 1048576,
                    'elapsed_s' => 1,
                    'remaining_s' => 3,
                ]),
                ['CONTENT_TYPE' => 'application/json']
            );
            $pdo->prepare('UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = ?')->execute([$progTask]);
        }
    }
    // Every other method on the path, and the path on the unversioned prefix:
    // the document has no operation for these, so they are not walked; the
    // answer is checked after the walk (405 on /api/v1, 404 unversioned).
    foreach (['GET', 'PUT', 'PATCH', 'DELETE', 'POST'] as $method) {
        if ('POST' === $method && isset($doc['paths']['/oauth/token'])) {
            continue;
        }
        $oauthDirect[$method] = yield $request($method, '/oauth/token', 'POST' === $method ? 'grant_type=client_credentials' : '', $form + $basic($cfwSecret));
    }
};

$slots = max(2, (int)getenv('CFW_SLOTS') ?: 10);
$started = microtime(true);
cfwRun([$mint], 1, $timing);
$jobs = [];
// CFW_ONLY=host,image limits the walk to those classes. Use
// CFW_ONLY=agent-peer-approval for just the paired approval lookup.
// A limited walk skips the coverage ratchet.
$only = array_filter(explode(',', (string)getenv('CFW_ONLY')));
if ((!count($only) || in_array('agent-peer-approval', $only, true)) && isset($doc['paths']['/agent-peer-approval'])) {
    // The walk's other jobs use the same Bearer. Set up and tear down the
    // explicit pairing serially before any of those jobs can use the database.
    $peerJob = static function () use ($pdo, $walk, $t) {
        $token = (int)$pdo->query("SELECT atID FROM apiTokens WHERE atName = 'contract' AND atUserID = 1")->fetchColumn();
        $pdo->exec("INSERT INTO hosts (hostName, hostPending) VALUES ('cfw-peer', 0)");
        $host = (int)$pdo->lastInsertId();
        $request = ['key' => str_repeat('1', 64), 'nonce' => str_repeat('2', 32), 'os' => 'linux'];
        $scope = $pdo->prepare('UPDATE apiTokens SET atScopes = ? WHERE atID = ?');
        $peer = 0;
        $site = 0;
        try {
            $scope->execute(['["agentpeer.read"]', $token]);
            $pdo->exec("INSERT INTO sites (siteName) VALUES ('cfw-peer-site')");
            $site = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (?,1)')->execute([$site]);
            $pdo->prepare('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (?,?)')->execute([$site, $host]);
            $pdo->prepare(
                'INSERT INTO remoteServers (rsName,rsURL,rsPin,rsPeerApprovalTokenID) VALUES (?, ?, ?, ?)'
            )->execute(['contract-peer', 'https://peer.example.test/fog', str_repeat('A', 43) . '=', $token]);
            $peer = (int)$pdo->lastInsertId();
            $pdo->prepare(
                "INSERT INTO agentEnrollment (aeHostID,aeFingerprint,aeCSR,aeOS,aeState,aeDecidedVia)"
                . " VALUES (?,?,'fixture','linux','issued','admin')"
            )->execute([$host, $request['key']]);
            $pdo->prepare(
                "INSERT INTO hostAgents (haHostID,haOS,haFingerprint,haNotAfter)"
                . " VALUES (?,'linux',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))"
            )->execute([$host, $request['key']]);
            $path = '/agent-peer-approval';
            $bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
            $answer = yield from $walk('POST', $path, $path, $request, $bearer);
            $t->check(
                'the paired Bearer gets a positive approval for the exact key, nonce and OS (HTTP ' . $answer['status'] . ')',
                200 === $answer['status'] && (array)$answer['json'] == ['approved' => true] + $request
            );
            $answer = yield from $walk('POST', $path, $path, ['key' => str_repeat('3', 64)] + $request, $bearer);
            $t->check('the paired Bearer is refused for an unknown key', 404 === $answer['status']);
            $pdo->prepare('DELETE FROM siteHostMembers WHERE shmSiteID = ? AND shmHostID = ?')->execute([$site, $host]);
            $answer = yield from $walk('POST', $path, $path, $request, $bearer);
            $t->check('the same approval is refused outside the Bearer owner site', 404 === $answer['status']);
        } finally {
            $scope->execute([null, $token]);
            $pdo->prepare('DELETE FROM siteHostMembers WHERE shmSiteID = ?')->execute([$site]);
            $pdo->prepare('DELETE FROM siteUserMembers WHERE sumSiteID = ?')->execute([$site]);
            $pdo->prepare('DELETE FROM sites WHERE siteID = ?')->execute([$site]);
            $pdo->prepare('DELETE FROM remoteServers WHERE rsID = ?')->execute([$peer]);
            $pdo->prepare('DELETE FROM agentEnrollment WHERE aeHostID = ?')->execute([$host]);
            $pdo->prepare('DELETE FROM hostAgents WHERE haHostID = ?')->execute([$host]);
            $pdo->prepare('DELETE FROM hosts WHERE hostID = ?')->execute([$host]);
        }
    };
    cfwRun([$peerJob()], 1, $timing);
}
foreach ($classes as $class => $info) {
    if (!count($only) || in_array($class, $only, true)) {
        $jobs[] = $classJob($class, $info);
    }
}
if (!count($only)) {
    $jobs[] = $fixedJob();
}
cfwRun($jobs, $slots, $timing);
$wall = microtime(true) - $started;
if (getenv('CFW_TRACE') && is_file($iso['work'] . '/cfw-trace.log')) {
    $rows = array_filter(array_map(static function ($line) {
        return json_decode($line, true);
    }, file($iso['work'] . '/cfw-trace.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)));
    $avg = static function ($key) use ($rows) {
        return round(array_sum(array_column($rows, $key)) / max(1, count($rows)), 1);
    };
    echo 'trace: ', count($rows), ' requests, php ', $rows ? reset($rows)['php'] : '?', ', avg startup ', $avg('startup_ms'), ' ms, request ', $avg('request_ms'), ' ms, cpu ', $avg('cpu_ms'), ' ms, ', $avg('files'), ' files, load ', $avg('load'), "\n";
}

// ---- every finding of the walk.
foreach ($findings as $key => $msgs) {
    foreach (array_keys($msgs) as $msg) {
        $t->check($msg, false);
    }
}

if (count($only)) {
    $t->finish();
}

// ---- the coverage ratchet (R11). Every documented operation is walked or on
// the skip list; a stale or a double entry fails; the skip count is pinned.
$classNames = array_keys($classes);
$normalize = static function ($template) use ($classNames) {
    $first = explode('/', trim($template, '/'))[0];

    return in_array($first, $classNames, true) ? preg_replace('#^/[^/]+#', '/{class}', $template) : $template;
};
$operations = [];
foreach ($doc['paths'] as $template => $item) {
    foreach (array_keys($item) as $verb) {
        if (in_array($verb, ['get', 'post', 'put', 'patch', 'delete'], true)) {
            $operations[strtoupper($verb) . ' ' . $template] = strtoupper($verb) . ' ' . $normalize($template);
        }
    }
}
$skipped = [];
$staleSkips = [];
$skipList = $cfg['versioned'] ? CFW_SKIP : CFW_SKIP + CFW_SKIP_UNVERSIONED;
$skipPin = $cfg['versioned'] ? CFW_SKIP_COUNT : CFW_SKIP_COUNT_UNVERSIONED;
foreach (array_keys($skipList) as $entry) {
    $matched = array_keys(array_filter($operations, static function ($norm) use ($entry) {
        return $norm === $entry;
    }));
    if (!count($matched)) {
        $staleSkips[] = $entry;
    }
    foreach ($matched as $op) {
        $skipped[$op] = true;
    }
}
$t->check('every skip entry names an operation the document has (stale: ' . implode('; ', $staleSkips) . ')', !count($staleSkips));
$partly = array_diff(array_keys(CFW_PARTLY_WALKED), array_keys($seen));
$t->check('every partly walked operation was walked' . ($cfg['versioned'] ? ' (the unversioned prefix only)' : '') . ' (not walked: ' . implode('; ', $cfg['versioned'] ? [] : $partly) . ')', $cfg['versioned'] || !count($partly));
$gap = array_intersect_key($operations, array_flip(array_keys($gapSkips)));
$neither = array_diff_key($operations, $seen, $skipped, $gapSkips);
$t->check(count($neither) . ' operations are neither walked nor skipped: ' . implode('; ', array_slice(array_keys($neither), 0, 12)), !count($neither));
$both = array_intersect_key($seen, $skipped);
$t->check('no skipped operation is also walked: ' . implode('; ', array_keys($both)), !count($both));
$unknown = array_diff_key($seen, $operations);
$t->check('every walked operation is in the document: ' . implode('; ', array_keys($unknown)), !count($unknown));
$t->check('the skip count is ' . $skipPin . ' (it is ' . count($skipped) . '; lower the pin with the list, never raise it)', $skipPin === count($skipped));
// The v1 router answers 404 for every logical path that starts with agent/
// (Route::__construct()), so the v1 document must not list one. These paths
// are still listed and still refused: the agent channel's own documentation
// (the /agent/v1/* paths only: the management routes under /agent/ are not
// listed on v1 any more). Reported, not changed (agent scope); the set may
// only shrink.
if ($cfg['versioned']) {
    $refusedPaths = array_values(array_filter(array_keys($doc['paths']), static function ($p) {
        return 0 === strpos($p, '/agent/');
    }));
    sort($refusedPaths);
    $knownRefused = [
        '/agent/v1/directory/rejoin/start', '/agent/v1/enroll',
        '/agent/v1/identity/check', '/agent/v1/payload/{capability}/{id}', '/agent/v1/poll',
        '/agent/v1/renew', '/agent/v1/result',
    ];
    $t->check(
        'the v1 document lists only the known paths the v1 router refuses (unexpected: '
        . implode('; ', array_diff($refusedPaths, $knownRefused)) . '; gone: ' . implode('; ', array_diff($knownRefused, $refusedPaths)) . ')',
        $refusedPaths === $knownRefused
    );
}
// ---- the token endpoint on this prefix, and its RFC error-body ratchet row.
if ($cfg['versioned']) {
    foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $t->check(
            "$method /oauth/token answers 405 as a Problem with Allow: POST (got " . ($oauthDirect[$method]['status'] ?? 'none') . ')',
            405 === ($oauthDirect[$method]['status'] ?? 0) && 'POST' === ($oauthDirect[$method]['headers']['allow'] ?? '')
        );
    }
    // The exemption actually used this run is the pinned count, and it is the
    // listed one: a second operation that answers an RFC body, or one that
    // stops, changes the number.
    $t->check('the RFC error-body exemption is pinned at ' . CFW_RFC_ERROR_COUNT . ' (it used ' . count($rfcSeen) . '; it may only shrink)', CFW_RFC_ERROR_COUNT === count($rfcSeen) && array_keys($rfcSeen) === array_keys(CFW_RFC_ERROR_BODY));
    foreach (array_keys(CFW_RFC_ERROR_BODY) as $key) {
        $t->check("the RFC error-body exemption $key was walked to a 400 and a 401", isset($rfcSeen[$key][400], $rfcSeen[$key][401]));
    }
} else {
    foreach (['GET', 'PUT', 'PATCH', 'DELETE', 'POST'] as $method) {
        $t->check(
            "$method /fog/oauth/token (the unversioned path) answers 404 (got " . ($oauthDirect[$method]['status'] ?? 'none') . ')',
            404 === ($oauthDirect[$method]['status'] ?? 0)
        );
    }
}
// An operation that answered no 2xx was only exercised as an error.
$never2xx = [];
foreach ($seen as $key => $statuses) {
    if (!count(array_filter(array_keys($statuses), static function ($s) {
        return $s >= 200 && $s < 300;
    }))) {
        $never2xx[] = $key . ' [' . implode(',', array_keys($statuses)) . ']';
    }
}
sort($never2xx);
// An operation walked but never answered 2xx has no success body checked. The
// set is pinned: a new one fails, and one that starts answering 2xx fails
// until it leaves the list (it may only shrink).
$noSuccess = array_map(static function ($line) {
    return preg_replace('/ \[.*$/', '', $line);
}, $never2xx);
$no2xx = CFW_NO_2XX + ($cfg['versioned'] ? CFW_NO_2XX_V1 : CFW_NO_2XX_UNVERSIONED);
$t->check(
    'the operations that never answered 2xx are the pinned ones (unexpected: '
    . implode('; ', array_diff($noSuccess, array_keys($no2xx))) . '; now fine: '
    . implode('; ', array_diff(array_keys($no2xx), $noSuccess)) . ')',
    !count(array_diff($noSuccess, array_keys($no2xx))) && !count(array_diff(array_keys($no2xx), $noSuccess))
);

// ---- the log-warning allow-list may only shrink: an entry whose line never
// appeared this run is stale.
$staleDrop = array_diff(array_keys(CFW_DROP_ALLOWED), array_keys($dropSeen));
$t->check('every pinned dropped field was still dropped (now fine, remove: ' . implode('; ', $staleDrop) . ')', !count($staleDrop));
$staleLog = array_diff(array_keys(CFW_LOG_ALLOWED), array_keys($logAllowedSeen));
$t->check('every pinned log-warning entry still logs its line (now fine, remove: ' . implode('; ', $staleLog) . ')', !count($staleLog));

// ---- the secrets: the independent column list, its ratchets, and the stores a
// secret could land in without ever being in a response (R6).
$pattern = cfxPatternColumns();
$t->check('every CFX_SECRET_EXEMPT entry names a manifest column (' . implode('; ', $pattern['unknownExempt']) . ')', !count($pattern['unknownExempt']));
$t->check('the secret-column exempt list is ' . CFX_SECRET_EXEMPT_COUNT . ' (it is ' . count($pattern['exempt']) . '; it may only shrink)', CFX_SECRET_EXEMPT_COUNT === count($pattern['exempt']));
$t->check('the secret-looking columns of unseeded tables are ' . CFX_SECRET_UNSEEDED_COUNT . ' (it is ' . count($pattern['unseeded']) . '; it may only shrink): ' . implode(', ', array_keys($pattern['unseeded'])), CFX_SECRET_UNSEEDED_COUNT === count($pattern['unseeded']));
$t->check('the secret-looking columns that cannot hold a canary are ' . CFX_SECRET_CANNOT_COUNT . ' (it is ' . count($pattern['cannot']) . '; it may only shrink)', CFX_SECRET_CANNOT_COUNT === count($pattern['cannot']));
$noCanary = [];
foreach ($pattern['planted'] as $table => $cols) {
    foreach (array_keys($cols) as $col) {
        $n = (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $col . '` LIKE \'CNRY%\'')->fetchColumn();
        // A column the fixture overrides (cfxOverrides) is a name, not a canary.
        if (0 === $n) {
            $noCanary[] = $table . '.' . $col;
        }
    }
}
$t->check('every secret-looking column of a seeded table holds a canary in the fixture (none: ' . implode(', ', $noCanary) . ')', !count($noCanary));
// Tables that hold a record of requests. A canary in one is a secret that was
// written down. Only the canaries of OTHER tables count: the fixture seeds its
// own columns.
$stores = ['auditLog', 'auditChange', 'history', 'webhookEvents', 'webhookDeliveries', 'webhookAttempts', 'apiIdempotencyKeys'];
$stored = [];
$storesKnown = array_filter($stores, static function ($store) use ($manifest) {
    return isset($manifest['tables'][$store]);
});
$t->check('every record store is a table of the manifest (' . count($stores) . ')', count($stores) === count($storesKnown));
foreach ($storesKnown as $store) {
    $textCols = [];
    foreach ($manifest['tables'][$store]['columns'] as $col => $def) {
        if (in_array(cfxParseColumn($def)['type'], ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'tinytext', 'blob', 'longblob', 'json'], true)) {
            $textCols[] = $col;
        }
    }
    foreach ($pdo->query('SELECT * FROM `' . $store . '`')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        foreach ($textCols as $col) {
            if (is_string($row[$col] ?? null) && false !== strpos($row[$col], 'CNRY')) {
                // The fixture's own seed of this very column is not a leak.
                $own = $canaries[$row[$col]] ?? null;
                if (null !== $own && 0 === strpos($own, $store . '.')) {
                    continue;
                }
                $stored["$store.$col"] = $own ?? 'a canary of the walk';
            }
        }
    }
}
$t->check(count($stored) . ' record stores carry a canary: ' . implode('; ', array_map(static function ($k, $v) {
    return "$k ($v)";
}, array_keys($stored), $stored)), !count($stored));
// A class that documents ?expand is read with it once.
$documentsExpand = [];
foreach ($classes as $class => $info) {
    if (false !== strpos((string)($doc['paths']['/' . $class]['get']['description'] ?? ''), '?expand accepts:')) {
        $documentsExpand[] = $class;
    }
}
$t->check('every class that documents ?expand was read with it (' . count($documentsExpand) . '; missing: ' . implode(', ', array_diff($documentsExpand, array_keys($expanded))) . ')', count($documentsExpand) > 0 && !count(array_diff($documentsExpand, array_keys($expanded))));
// The fixed-file routes, and the session whose image does not exist.
$t->check('GET /bandwidth/{dev} read the fake interface (' . ($probes['bandwidth'] ?? 'not walked') . ')', 1 === preg_match('/^200 \{"dev":"cfwnet0","rx":[0-9.]+,"tx":[0-9.]+\}$/', (string)($probes['bandwidth'] ?? '')));
if ($cfg['versioned'] && !count($only)) {
    foreach (['text/plain', 'application/openmetrics-text'] as $accept) {
        $t->check(
            'GET /system/metrics answers 200 with a body that parses as ' . $accept . ' (got ' . ($probes['metrics as ' . $accept] ?? 'not walked') . ')',
            '200 ' . $accept . ' parsed' === ($probes['metrics as ' . $accept] ?? '')
        );
    }
    $t->check(
        'GET /imagetransfer on the legacy token pair answers 401 (got ' . json_encode($probes['imagetransfer without Bearer'] ?? null) . ')',
        401 === ($probes['imagetransfer without Bearer'] ?? null)
    );
    $t->check(
        'GET /imagetransfer/versions on the legacy token pair answers 401',
        401 === ($probes['peer versions without Bearer'] ?? null)
    );
    $t->check(
        'the firmware export needs a Bearer and serves the manifest and original CAB bytes',
        401 === ($probes['firmware export without Bearer'] ?? null)
        && 200 === ($probes['firmware export manifest'] ?? null)
        && true === ($probes['firmware export CAB'] ?? null)
    );
}
$t->check('GET /system/export answered a SQL dump (' . ($probes['system export'] ?? 'not walked') . ')', 1 === preg_match('#^200 text/plain.* CREATE TABLE$#', (string)($probes['system export'] ?? '')));
// v1 sends '' for an image that is missing, as the list does; the unversioned
// route keeps the embedded object it always sent.
$t->check(
    'a multicast session whose image is missing answers ' . ($cfg['versioned'] ? '"" on v1' : 'the embedded image object unversioned') . ' (got ' . ($probes['multicastsession dangling image'] ?? 'not walked') . ')',
    $cfg['versioned'] ? '""' === ($probes['multicastsession dangling image'] ?? null) : 0 === strpos((string)($probes['multicastsession dangling image'] ?? ''), '{')
);

// ---- the refused creates the document describes (hostdirectory, task): a
// required field that is missing is 422 on v1 and 400 unversioned (the two
// validation.* codes), and hostID sent to hostdirectory is refused the same way.
$refused = $cfg['versioned'] ? 422 : 400;
$t->check(
    'POST /group/join with a falsy hosts ("") answers 201 (got ' . json_encode($probes['group join with falsy hosts'] ?? null) . ')',
    count($only) > 0 || 201 === ($probes['group join with falsy hosts'] ?? null)
);
// The v1 document has no POST /task (405 there, pinned in
// api-error-paths-c1-db), so the walk never sends it on v1.
// The same holds for POST /hostdirectory.
$taskCreate = $cfg['versioned'] ? [] : [$refused];
$t->check(
    'POST /hostdirectory and POST /task answer ' . json_encode($taskCreate) . ' (saw '
    . json_encode(array_keys($seen['POST /hostdirectory'] ?? [])) . ' and ' . json_encode(array_keys($seen['POST /task'] ?? [])) . ')',
    array_keys($seen['POST /hostdirectory'] ?? []) === $taskCreate && array_keys($seen['POST /task'] ?? []) === $taskCreate
);
$t->check(
    'a hostdirectory create that sends hostID answers ' . ($cfg['versioned'] ? 'nothing on v1' : $refused) . ' (got ' . json_encode($probes['hostdirectory create with hostID'] ?? null) . ')',
    ($probes['hostdirectory create with hostID'] ?? null) === ($cfg['versioned'] ? null : $refused)
);

// ---- Tom's rule: every v1 date-time field is declared nullable (the
// StorageEpoch window answers null for a value near the boundary).
// The v1 document is OpenAPI 3.1, which spells nullable as a type array that
// holds 'null'; 3.0's `nullable: true` is accepted too.
$notNullable = [];
$scan = static function ($node, $path) use (&$scan, &$notNullable) {
    if (!is_array($node)) {
        return;
    }
    $type = $node['type'] ?? null;
    // _to31() rule (c) spells a nullable date-time as a sibling anyOf with a
    // null arm: {format: date-time, anyOf: [{type: string}, {type: 'null'}]}.
    // Only a node with no `type` of its own counts: a sibling scalar type
    // beside an anyOf null arm is not what rule (c) emits, so it is flagged.
    $nullArm = false;
    foreach (null === $type ? (array)($node['anyOf'] ?? []) : [] as $arm) {
        $armType = is_array($arm) ? ($arm['type'] ?? null) : null;
        if ('null' === $armType
            || (is_array($armType) && in_array('null', $armType, true))
        ) {
            $nullArm = true;
        }
    }
    if ('date-time' === ($node['format'] ?? null)
        && empty($node['nullable'])
        && !(is_array($type) && in_array('null', $type, true))
        && !$nullArm
    ) {
        $notNullable[] = $path;
    }
    foreach ($node as $key => $value) {
        // A webhook event body is not served through the StorageEpoch
        // window: Outbox::envelope() writes occurredAt as a UTC stamp that is
        // never null. So the webhooks and their WebhookEvent* bodies are out
        // of this rule's scope.
        if ('#' === $path && 'webhooks' === $key) {
            continue;
        }
        if ('#/components/schemas' === $path && 0 === strpos((string)$key, 'WebhookEvent')) {
            continue;
        }
        $scan($value, $path . '/' . $key);
    }
};
if ($cfg['versioned']) {
    // The WHOLE document: paths (inline response and request schemas),
    // components/requestBodies, components/responses and components/schemas.
    $scan($doc, '#');
    $t->check(count($notNullable) . ' v1 date-time schemas are not nullable: ' . implode('; ', array_slice($notNullable, 0, 8)), !count($notNullable));
}
if (isset($cfg['extraChecks'])) {
    $cfg['extraChecks']($t, $doc, $manifest);
}

if ($dump) {
    echo count($seen), " operations walked, {$timing['n']} requests, ", round($timing['ms'] / max(1, $timing['n'])), ' ms each, ', round($wall, 1), " s wall\n";
    echo 'skipped ', count($skipped), ', gap ', count($gap), ', no 2xx: ', count($never2xx), "\n", implode("\n", $never2xx), "\n";
}
// CFW_STATUS=<regex>: print the statuses seen for each operation that matches,
// for example CFW_STATUS='/join|/import|seat'. It is separate from CFW_DUMP,
// which is a flag.
$statusRegex = (string)getenv('CFW_STATUS');
if ('' !== $statusRegex) {
    foreach ($seen as $op => $statuses) {
        if (1 === preg_match('#' . str_replace('#', '\#', $statusRegex) . '#', $op)) {
            echo "$op: ", json_encode($statuses), "\n";
        }
    }
}
$t->finish();
