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
    'PUT /{class}/join' => 'Bulk update by a list of ids: the same model code as PUT /{class}/{id}, which is walked.',
    'POST /{class}/join' => 'Bulk update (group only): the same model code as PUT /{class}/{id}, which is walked.',
    'POST /{class}/import' => 'Multipart CSV upload: the same create code as POST /{class}, which is walked.',
    'POST /{class}/{id}/task' => 'Creates a task: WoL broadcast, SSH to the TFTP host and storage node probes (side-effects.md).',
    'DELETE /{class}/{id}/cancel' => 'Cancels a task: UbootTftpSync opens an SSH connection (side-effects.md).',
    'POST /{class}/createwithfile' => 'SFTP upload to the master storage node (side-effects.md).',
    'POST /{class}/{id}/uploadsnapinfiles' => 'SFTP upload to the master storage node (side-effects.md).',
    'POST /{class}/{id}/install' => 'Plugin install: plugin file operations and a schema change (side-effects.md).',
    'POST /{class}/{id}/pin' => 'Boot pin: needs a live boot session and a node (side-effects.md).',
    'POST /{class}/{id}/verify' => 'Image verification: a job for a storage node daemon (side-effects.md).',
    'GET /{class}/{id}/integrity' => 'Reads the image files on a storage node (side-effects.md).',
    'POST /{class}/{id}/seat/remove' => 'Removes a host seat through the agent channel (agent scope).',
    'POST /webhook/{id}/test' => 'Outbound HTTP through Webhook/Transport.php (side-effects.md).',
    'POST /webhook/delivery/{id}/redeliver' => 'Needs a dead delivery and sends outbound HTTP (side-effects.md).',
    'POST /network/leases/import' => 'Imports DHCP leases from a file the server reads.',
    'GET /system/export' => 'Dumps the whole database with Mysqldump, which needs the installer\'s generated config (DATABASE_TYPE and the credentials) that this rig does not have.',
    'GET /bandwidth/{dev}' =>'Reads /proc of the machine the test runs on.',
    'GET /availablekernels' => 'Reads the releases from api.github.com: outbound network (side-effects.md).',
    'GET /availableinitrds' => 'Reads the releases from api.github.com: outbound network (side-effects.md).',
    'GET /logfiles/{id}' => 'Reads log files of the machine the test runs on.',
    'DELETE /bootpin/{id}' => 'Boot pin: needs a live boot session (side-effects.md).',
    'POST /agent/enrollment/{id}/{action}' => 'Needs an enrollment with a CSR and issues a certificate (agent scope).',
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
 * Skipped on the unversioned prefix only. The v1 document does not list them:
 * the router answers 404 for every /api/v1/agent/* path (Route::__construct(),
 * the agent channel has its own version). Agent scope: reported, not changed.
 */
const CFW_SKIP_UNVERSIONED = [
    'GET /agent/enrollments' => 'Agent scope, reported not changed.',
    'POST /agent/token' => 'Agent scope, reported not changed.',
    'GET /agent/tokens' => 'Agent scope, reported not changed.',
    'DELETE /agent/token/{id}' => 'Agent scope, reported not changed.',
];
/**
 * Walked operations that never answer 2xx in this rig, with the reason. Their
 * error bodies are checked against Problem; no success body can be. Reported,
 * not changed (the behavior is not v1-only, or the right answer is unclear).
 * The document says so on each create (OpenAPI::_createRefusedNote()).
 */
const CFW_NO_2XX = [
    'POST /hostdirectory' => 'Route::$serverOwnedFields lists hostID for hostdirectory, so a create that sends it is refused, and a create that omits it is refused too (HostDirectory::$databaseFieldsRequired): 400 unversioned, 422 on v1. The document marks hostID readOnly, which matches the router. Reported, not changed.',
    'DELETE /hostdirectory/{id}' => 'Follows from POST /hostdirectory: the only rows are the fixture\'s, and the host has a directory operation (409).',
    'POST /task' => 'Task lists `id` in databaseFieldsRequired, and Route::_assertCreateRequired() reads it from a row that has no id yet, so a generic create always answers validation.required (400 unversioned, 422 on v1). Tasks are created through POST /{host,group}/{id}/task. Reported, not changed.',
];
/** The expanded skip counts. They may only go down: lower one with its entry. */
const CFW_SKIP_COUNT = 119;
const CFW_SKIP_COUNT_UNVERSIONED = 123;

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
    $work = sys_get_temp_dir() . '/fog-cfw-' . getmypid();
    $base = $work . '/base';
    $pki = $work . '/pki';
    mkdir($base, 0700, true);
    mkdir($pki, 0700, true);
    register_shutdown_function('cfwRemove', $work);
    $out = ['isolated' => false, 'why' => '', 'base' => $base, 'pki' => $pki, 'dsn' => (string)getenv('FOG_TEST_DSN')];
    exec('unshare -rn true >/dev/null 2>&1', $unused, $rc);
    if (0 !== $rc) {
        $out['why'] = 'unshare -rn is unavailable';
        return $out;
    }
    $dsn = (string)getenv('FOG_TEST_DSN');
    if (false === strpos($dsn, 'unix_socket=')) {
        exec('command -v socat >/dev/null 2>&1', $unused, $rc);
        if (0 !== $rc || 1 !== preg_match('/host=([^;]+)/', $dsn, $h)) {
            $out['why'] = 'socat is missing, so a child cannot reach a TCP database';
            return $out;
        }
        preg_match('/port=(\d+)/', $dsn, $p);
        $sock = $work . '/db.sock';
        $proc = proc_open(
            ['socat', 'UNIX-LISTEN:' . $sock . ',fork,mode=0700', 'TCP:' . $h[1] . ':' . ($p[1] ?? '3306')],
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

    return $out;
}

/**
 * Starts one request as a php-cgi child, without waiting for it.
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
    $dir = sys_get_temp_dir();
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
    $h['proc'] = proc_open(
        [problemCgiBinary(), '-q', '-d', 'error_log=' . $h['log'], '-d', 'log_errors=1', '-d', 'display_errors=0'],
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
echo $iso['isolated'] ? "isolation: unshare -rn (no network)\n" : 'isolation: NONE (' . $iso['why'] . ") - network-capable operations are skipped\n";
if (!$iso['isolated'] && getenv('CI')) {
    // CI must never walk less than a developer's box does, without a word.
    echo 'FAIL ' . $cfg['name'] . ': CI has no network isolation (' . $iso['why'] . "). "
        . "Run `sudo sysctl -w kernel.apparmor_restrict_unprivileged_userns=0` before the tests (Ubuntu 24.04 runners).\n";
    exit(1);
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
        'uri' => $cfg['prefix'] . $path,
        'body' => '' === $body || null === $body ? '' : (is_string($body) ? $body : json_encode($body)),
        'env' => wsafeEnv($db, $more + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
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
$walk = static function ($method, $template, $path, $body = null, array $more = []) use ($request, $doc, $validator, $defsId, $problemRef, &$canaries, $allow, &$seen, $find, $cfg) {
    $key = strtoupper($method) . ' ' . $template;
    $r = yield $request($method, $path, $body, $more);
    $r['json'] = json_decode($r['body'], false);
    $status = $r['status'];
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
        foreach (openapi_contract_validate($validator, $r['json'], $problemRef, $defsId) as $problem) {
            $find($key, "$label (Problem) $problem");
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
$classJob = static function ($class, $info) use ($walk, $rowIds, $doc, $needsIso, $iso, $classes, $spares, &$canaries, &$gapSkips, &$probes) {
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
    if (!$has('POST', $tpl) || !is_array($template)) {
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
    if ('hostdirectory' === $class) {
        $r = yield from $walk('POST', $tpl, $tpl, ['hostID' => $ids[0]]);
        $probes['hostdirectory create with hostID'] = $r['status'];
    }
    $new = null;
    $shifted = false;
    for ($try = 0; $try < 8; $try++) {
        $r = yield from $walk('POST', $tpl, $tpl, $body);
        // v1 answers 201, the unversioned prefix 200.
        if (in_array($r['status'], [200, 201], true) && is_object($r['json'])) {
            $new = (int)($r['json']->id ?? 0);
            break;
        }
        // A duplicate key: point the first reference at the spare parent row
        // the fixture keeps (the last id of the class it names).
        if (!$shifted && in_array($r['status'], [409, 500], true)) {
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
    yield from $walk('DELETE', "$tpl/{id}", "$tpl/$target");
    yield from $walk('GET', "$tpl/{id}", "$tpl/$target");
};

/** The fixed routes. The follow-up reads of the create-once secrets come first. */
$fixedJob = static function () use ($walk, $rowIds, &$hook) {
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
};

$slots = max(2, (int)getenv('CFW_SLOTS') ?: 10);
$started = microtime(true);
cfwRun([$mint], 1, $timing);
$jobs = [];
// CFW_ONLY=host,image limits the walk to those classes, for a quick look at
// one finding. A limited walk skips the coverage ratchet.
$only = array_filter(explode(',', (string)getenv('CFW_ONLY')));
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
// are still listed and still refused: the agent channel's own documentation.
// Reported, not changed (agent scope); the set may only shrink.
if ($cfg['versioned']) {
    $refusedPaths = array_values(array_filter(array_keys($doc['paths']), static function ($p) {
        return 0 === strpos($p, '/agent/');
    }));
    sort($refusedPaths);
    $knownRefused = [
        '/agent/enrollment/{id}/{action}', '/agent/v1/directory/rejoin/start', '/agent/v1/enroll',
        '/agent/v1/identity/check', '/agent/v1/payload/{capability}/{id}', '/agent/v1/poll',
        '/agent/v1/renew', '/agent/v1/result',
    ];
    $t->check(
        'the v1 document lists only the known paths the v1 router refuses (unexpected: '
        . implode('; ', array_diff($refusedPaths, $knownRefused)) . '; gone: ' . implode('; ', array_diff($knownRefused, $refusedPaths)) . ')',
        $refusedPaths === $knownRefused
    );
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
$t->check(
    'the operations that never answered 2xx are the pinned ones (unexpected: '
    . implode('; ', array_diff($noSuccess, array_keys(CFW_NO_2XX))) . '; now fine: '
    . implode('; ', array_diff(array_keys(CFW_NO_2XX), $noSuccess)) . ')',
    !count(array_diff($noSuccess, array_keys(CFW_NO_2XX))) && !count(array_diff(array_keys(CFW_NO_2XX), $noSuccess))
);

// ---- the refused creates the document describes (hostdirectory, task): a
// required field that is missing is 422 on v1 and 400 unversioned (the two
// validation.* codes), and hostID sent to hostdirectory is refused the same way.
$refused = $cfg['versioned'] ? 422 : 400;
$t->check(
    'POST /hostdirectory and POST /task answer only ' . $refused . ' (saw '
    . json_encode(array_keys($seen['POST /hostdirectory'] ?? [])) . ' and ' . json_encode(array_keys($seen['POST /task'] ?? [])) . ')',
    array_keys($seen['POST /hostdirectory'] ?? []) === [$refused] && array_keys($seen['POST /task'] ?? []) === [$refused]
);
$t->check(
    'a hostdirectory create that sends hostID answers ' . $refused . ' (got ' . json_encode($probes['hostdirectory create with hostID'] ?? null) . ')',
    ($probes['hostdirectory create with hostID'] ?? null) === $refused
);

// ---- Tom's rule: every v1 date-time field is declared nullable (the
// StorageEpoch window answers null for a value near the boundary).
$notNullable = [];
$scan = static function ($node, $path) use (&$scan, &$notNullable) {
    if (!is_array($node)) {
        return;
    }
    if ('date-time' === ($node['format'] ?? null) && empty($node['nullable'])) {
        $notNullable[] = $path;
    }
    foreach ($node as $key => $value) {
        $scan($value, $path . '/' . $key);
    }
};
if ($cfg['versioned']) {
    $scan($doc['components']['schemas'] ?? [], '#');
    $t->check(count($notNullable) . ' v1 date-time schemas are not nullable: ' . implode('; ', array_slice($notNullable, 0, 8)), !count($notNullable));
}
if (isset($cfg['extraChecks'])) {
    $cfg['extraChecks']($t, $doc, $manifest);
}

if ($dump) {
    echo count($seen), " operations walked, {$timing['n']} requests, ", round($timing['ms'] / max(1, $timing['n'])), ' ms each, ', round($wall, 1), " s wall\n";
    echo 'skipped ', count($skipped), ', gap ', count($gap), ', no 2xx: ', count($never2xx), "\n", implode("\n", $never2xx), "\n";
}
$t->finish();
