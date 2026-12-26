<?php
/**
 * service/nodecert.php falls back to the node's Name when the Web CA refuses
 * the reverse DNS name.
 *
 * fog-sign-node-cert refuses a DNS name outside the Web CA with exit 5 and two
 * lines. A PTR name comes from the network's DNS, so when it is the refused
 * name the node's own Name is tried, in one more helper run. The decision is
 * NodeCertIssuer::issue(). Two layers:
 *
 *   - the decision, run over a stub helper, for every branch;
 *   - the real service/nodecert.php, copied unchanged into a temp tree and run
 *     in php-fpm, behind a stub base.inc.php (no database) and a fake `sudo`
 *     that acts as fog-sign-node-cert. php-fpm and not php-cgi or the CLI,
 *     because the script reads REMOTE_ADDR with filter_input(INPUT_SERVER), and
 *     only an FPM request fills that array. The cases SKIP without php-fpm.
 *
 * Usage: php tests/nodecert-ptr-fallback.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
require_once $root . '/packages/web/src/Net/NodeCertIssuer.php';

use FOG\Net\NodeCertIssuer;

$failures = 0;
$check = function ($name, $ok, $detail = '') use (&$failures) {
    if ($ok) {
        echo "PASS: $name\n";
        return;
    }
    $failures++;
    echo "FAIL: $name" . ('' === $detail ? '' : " ($detail)") . "\n";
};

// A stub helper: refuses any DNS entry outside lab.test, as the real one does
// for a CA that permits lab.test, and records every name list it was given.
$permitted = 'lab.test';
$makeStub = function (&$runs) use ($permitted) {
    return function ($names) use (&$runs, $permitted) {
        $runs[] = $names;
        $bad = [];
        foreach ($names as $entry) {
            if (0 !== strpos($entry, 'DNS:')) {
                continue;
            }
            $n = strtolower(substr($entry, 4));
            if ($n !== $permitted && substr($n, -strlen(".$permitted")) !== ".$permitted") {
                $bad[] = substr($entry, 4);
            }
        }
        if ($bad) {
            return [
                'leaf' => '',
                'chain' => '',
                'output' => "refused: the CA does not permit DNS name(s): "
                    . implode(' ', $bad) . "\npermitted: $permitted\n",
            ];
        }
        return ['leaf' => 'LEAF', 'chain' => 'CHAIN', 'output' => 'OK'];
    };
};
// An object, not an array captured by reference: phpstan does not follow a
// by-reference closure write, so it would read every assertion on an array
// here as comparing against [] and flag it as always true or always false.
$logged = new \ArrayObject();
$log = function ($line) use ($logged) {
    $logged[] = $line;
};

// 1. PTR refused, a good Name: a second run with the Name, and a 200.
$runs = [];
$logged->exchangeArray([]);
$r = NodeCertIssuer::issue(
    $makeStub($runs),
    ['IP:10.88.0.1', 'DNS:host.containers.internal'],
    'DNS:host.containers.internal',
    function () {
        return 'DNS:node1.lab.test';
    },
    $log,
    '10.88.0.1'
);
$check('PTR refused + good Name: 200', 200 === $r['code']);
$check('PTR refused + good Name: two runs', 2 === count($runs));
$check(
    'PTR refused + good Name: the second run carries the Name, not the PTR',
    ['IP:10.88.0.1', 'DNS:node1.lab.test'] === ($runs[1] ?? null)
);
$check(
    'PTR refused + good Name: names reflect what was issued',
    ['IP:10.88.0.1', 'DNS:node1.lab.test'] === $r['names']
);
$check(
    'PTR refused + good Name: one log line naming the PTR and the IP',
    1 === count($logged)
    && false !== strpos((string)($logged[0] ?? ''), 'host.containers.internal')
    && false !== strpos((string)($logged[0] ?? ''), '10.88.0.1')
);

// 2. PTR refused, Name is an IP literal (null): a 409 with the permitted list,
// and only one run.
$runs = [];
$r = NodeCertIssuer::issue(
    $makeStub($runs),
    ['IP:10.88.0.1', 'DNS:host.containers.internal'],
    'DNS:host.containers.internal',
    function () {
        return null;
    },
    $log,
    '10.88.0.1'
);
$check('PTR refused + unusable Name: 409', 409 === $r['code']);
$check(
    'PTR refused + unusable Name: the 409 names the name and the permitted base',
    false !== strpos($r['error'] ?? '', 'host.containers.internal')
    && false !== strpos($r['error'] ?? '', 'names under: lab.test.')
);
$check('PTR refused + unusable Name: one run', 1 === count($runs));

// 3. No PTR, the Name is refused: a 409, one run, no fallback.
$runs = [];
$r = NodeCertIssuer::issue(
    $makeStub($runs),
    ['IP:10.88.0.1', 'DNS:other.example'],
    null,
    function () {
        return 'DNS:never.lab.test';
    },
    $log,
    '10.88.0.1'
);
$check('Name refused, no PTR: 409', 409 === $r['code']);
$check('Name refused, no PTR: one run', 1 === count($runs));

// 4. Success the first time: one run, nothing logged.
$runs = [];
$logged->exchangeArray([]);
$r = NodeCertIssuer::issue(
    $makeStub($runs),
    ['IP:10.88.0.1', 'DNS:node1.lab.test'],
    'DNS:node1.lab.test',
    function () {
        return 'DNS:unused.lab.test';
    },
    $log,
    '10.88.0.1'
);
$check('Success first time: 200', 200 === $r['code']);
$check('Success first time: one run', 1 === count($runs));
$check('Success first time: nothing logged', 0 === count($logged));

// 5. PTR refused, the Name is refused too: 409 from the second run, never a
// third.
$runs = [];
$r = NodeCertIssuer::issue(
    $makeStub($runs),
    ['IP:10.88.0.1', 'DNS:host.containers.internal'],
    'DNS:host.containers.internal',
    function () {
        return 'DNS:nodename.example';
    },
    $log,
    '10.88.0.1'
);
$check('PTR and Name both refused: 409', 409 === $r['code']);
$check('PTR and Name both refused: two runs, never three', 2 === count($runs));
$check(
    'PTR and Name both refused: the 409 names the Name',
    false !== strpos($r['error'] ?? '', 'nodename.example')
);

// 6. A failure that is not a refusal is a 500 with the output, no retry.
$runs = [];
$r = NodeCertIssuer::issue(
    function ($names) use (&$runs) {
        $runs[] = $names;
        return ['leaf' => '', 'chain' => '', 'output' => 'the web CA is not present on this server'];
    },
    ['IP:10.88.0.1', 'DNS:host.containers.internal'],
    'DNS:host.containers.internal',
    function () {
        return 'DNS:node1.lab.test';
    },
    $log,
    '10.88.0.1'
);
$check('Other failure: 500 with the output', 500 === $r['code'] && false !== strpos($r['output'], 'not present'));
$check('Other failure: one run', 1 === count($runs));

// 7. The refusal is read from the helper's lines, case-insensitively matched
// to the PTR.
$runs = [];
$r = NodeCertIssuer::issue(
    function ($names) use (&$runs) {
        $runs[] = $names;
        if (count($runs) > 1) {
            return ['leaf' => 'L', 'chain' => 'C', 'output' => 'OK'];
        }
        return [
            'leaf' => '',
            'chain' => '',
            'output' => "refused: the CA does not permit DNS name(s): Host.Example.COM\npermitted: lab.test\n",
        ];
    },
    ['IP:10.88.0.1', 'DNS:host.example.com'],
    'DNS:host.example.com',
    function () {
        return 'DNS:node1.lab.test';
    },
    $log,
    '10.88.0.1'
);
$check('A refused name in another case still matches the PTR', 200 === $r['code'] && 2 === count($runs));

// 8. The reason a node prints leaves out sudo's host name warning, unless the
// warning is all there is (#3905).
$warning = 'sudo: unable to resolve host fog: Name or service not known';
$error = 'sudo: unable to execute /opt/fog/bin/fog-sign-node-cert: No such file or directory';
$check('Reason, one line: kept', $error === NodeCertIssuer::reason("$error\n"));
$check('Reason, warning then error: only the error', $error === NodeCertIssuer::reason("$warning\n$error\n"));
$check('Reason, only the warning: kept', $warning === NodeCertIssuer::reason("$warning\n"));
$check('Reason, no output: empty', '' === NodeCertIssuer::reason(null));

// ---------------------------------------------------------------------------
// The real service/nodecert.php, run in php-fpm.
//
// The script is copied unchanged into <tmp>/service/. Beside it, <tmp>/commons
// holds a stub base.inc.php (the runtime and the database it would load), and
// <tmp>/bin/sudo is a fake that acts as fog-sign-node-cert: it reads the staged
// name list, refuses the names in <tmp>/case.refuse with the helper's two lines
// and exit 5, or else writes a leaf and a chain. Every run is appended to
// <tmp>/runs.log. The PTR is real: the node is at 127.0.0.1, so gethostbyaddr()
// answers "localhost" from the resolver, and the fake helper refuses that name.
// ---------------------------------------------------------------------------
// Debian and Ubuntu install the binary as php-fpmX.Y in /usr/sbin, which may
// not be on a non-root PATH; the versioned glob finds it there.
$fpmBin = trim((string)shell_exec('command -v php-fpm 2>/dev/null'));
if ('' === $fpmBin) {
    $found = array_merge(glob('/usr/sbin/php-fpm') ?: [], glob('/usr/sbin/php-fpm[0-9]*') ?: []);
    $fpmBin = $found ? $found[0] : '';
}
$inCi = false !== getenv('GITHUB_ACTIONS');
if ('' === $fpmBin) {
    if ($inCi) {
        fwrite(STDERR, "FAIL: no php-fpm binary in CI; the endpoint cases did not run\n");
        exit(1);
    }
    echo "SKIP: no php-fpm binary, so the endpoint cases were not run\n";
    exit($failures > 0 ? 1 : 0);
}
$ptr = gethostbyaddr('127.0.0.1');
if (!$ptr || '127.0.0.1' === $ptr) {
    // Same rule as php-fpm: a skip in CI would be a silent green.
    if ($inCi) {
        fwrite(STDERR, "FAIL: 127.0.0.1 has no reverse DNS name in CI; the PTR cases did not run\n");
        exit(1);
    }
    echo "SKIP: 127.0.0.1 has no reverse DNS name here, so the PTR cases were not run\n";
    exit($failures > 0 ? 1 : 0);
}
$ptr = strtolower($ptr);

$tree = sys_get_temp_dir() . '/nodecert-fpm-' . getmypid();
foreach (['service', 'commons', 'bin', 'nodecert-staging'] as $sub) {
    mkdir("$tree/$sub", 0700, true);
}
// The tree is removed by the same shutdown function that stops php-fpm, after
// it, so the worker never runs with its socket and script deleted under it.
// An object, so the handle set later is visible here without a by-reference
// capture, which phpstan does not follow (it would call this test always false).
$fpm = new class {
    /** @var resource|false|null */
    public $proc = null;
};
register_shutdown_function(
    function () use ($tree, $fpm) {
        if (is_resource($fpm->proc)) {
            proc_terminate($fpm->proc);
            proc_close($fpm->proc);
        }
        exec('rm -rf ' . escapeshellarg($tree));
    }
);
copy($root . '/packages/web/service/nodecert.php', "$tree/service/nodecert.php");
file_put_contents(
    "$tree/commons/base.inc.php",
    <<<'STUB'
<?php
namespace FOG\Base {
    class FOGCore
    {
        public static function getSetting($key)
        {
            return getenv('NC_SECRET');
        }
    }
}
namespace FOG\Boot {
    class FosTlsPin
    {
        public static function saveForNodes($nodes, $csr)
        {
        }
    }
}
namespace FOG\Items {
    class StorageNode
    {
        public function __construct($id)
        {
        }
        public function isValid()
        {
            return true;
        }
        public function get($key)
        {
            $row = [
                'name' => (string) file_get_contents(getenv('NC_TREE') . '/case.name'),
                'ip' => '127.0.0.1',
            ];
            return $row[$key] ?? '';
        }
    }
}
namespace FOG\Router {
    class Route
    {
        public static function getIds($class, $where, $field)
        {
            return [1];
        }
    }
}
namespace {
    define('FOG_BASE_DIR', getenv('NC_TREE'));
    define('DS', '/');
    define('BASEPATH', getenv('NC_TREE') . '/');
    require getenv('NC_ISSUER');
}
STUB
);
file_put_contents(
    "$tree/bin/sudo",
    <<<'SUDO'
#!/bin/bash
# sudo -n <helper> <type> <reqid>: acts as fog-sign-node-cert.
if [[ -s $NC_TREE/case.fail ]]; then
    cat "$NC_TREE/case.fail" >&2
    exit 1
fi
reqid="$4"
san="$NC_TREE/nodecert-staging/$reqid.san"
echo "$(tr '\n' ' ' < "$san")" >> "$NC_TREE/runs.log"
NC_REFUSE="$(cat "$NC_TREE/case.refuse")"
NC_PERMIT="$(cat "$NC_TREE/case.permit")"
bad=""
while IFS= read -r line; do
    case "$line" in
        DNS:*)
            n="${line#DNS:}"
            for r in $NC_REFUSE; do
                [[ "${n,,}" == "$r" ]] && bad="$bad $n"
            done
            ;;
    esac
done < "$san"
if [[ -n $bad ]]; then
    echo "refused: the CA does not permit DNS name(s):$bad"
    echo "permitted: $NC_PERMIT"
    exit 5
fi
echo LEAF > "$NC_TREE/nodecert-staging/$reqid.pem"
echo CHAIN > "$NC_TREE/nodecert-staging/$reqid.chain"
echo OK
SUDO
);
chmod("$tree/bin/sudo", 0700);

// A real CSR, because the script parses it before anything else.
$keyFile = "$tree/node.key";
exec('openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:prime256v1 -out ' . escapeshellarg($keyFile) . ' 2>/dev/null');
$csrPem = (string)shell_exec(
    'openssl req -new -key ' . escapeshellarg($keyFile) . ' -subj /CN=node.test 2>/dev/null'
);
if (false === strpos($csrPem, 'BEGIN CERTIFICATE REQUEST')) {
    fwrite(STDERR, "FAIL: openssl could not make a CSR\n");
    exit(1);
}

/**
 * One FastCGI request, answered with the raw response (headers and body).
 *
 * @param string $sock   The php-fpm unix socket.
 * @param array  $params The FastCGI params (the CGI environment).
 * @param string $body   The request body.
 *
 * @return string
 */
function nodecertFcgi($sock, array $params, $body)
{
    $record = function ($type, $content) {
        return pack('CCnnCC', 1, $type, 1, strlen($content), 0, 0) . $content;
    };
    $s = stream_socket_client("unix://$sock", $errno, $errstr, 5);
    if (!$s) {
        return '';
    }
    // The connect timeout above does not cover reads. Without this, a wedged
    // worker would hang all of run-all.sh with no output; with it, the read
    // loop ends on the timeout and the case fails on an empty response.
    stream_set_timeout($s, 30);
    $pairs = '';
    foreach ($params as $k => $v) {
        $pairs .= pack('NN', strlen($k) | 0x80000000, strlen($v) | 0x80000000) . $k . $v;
    }
    $request = $record(1, pack('nCCCCCC', 1, 0, 0, 0, 0, 0, 0))
        . $record(4, $pairs) . $record(4, '')
        . ('' === $body ? '' : $record(5, $body)) . $record(5, '');
    fwrite($s, $request);
    $response = '';
    while (!feof($s)) {
        $header = fread($s, 8);
        if (false === $header || strlen($header) < 8) {
            break;
        }
        $h = unpack('Cversion/Ctype/nid/nlen/Cpad/Creserved', $header);
        $content = $h['len'] > 0 ? stream_get_contents($s, $h['len']) : '';
        if ($h['pad'] > 0) {
            fread($s, $h['pad']);
        }
        if (6 === $h['type']) {
            $response .= $content;
        }
        if (3 === $h['type']) {
            break;
        }
    }
    fclose($s);
    return $response;
}

// The storage-node password the stub hands nodecert.php, and the key the
// requests below sign with. One value, so the two cannot drift.
$testSecret = 'test-secret';

// php-fpm as this user, one worker, the environment kept (clear_env = no) so
// the worker's PATH finds the fake sudo first.
$fpmConf = "$tree/fpm.conf";
file_put_contents(
    $fpmConf,
    "[global]\npid = $tree/fpm.pid\nerror_log = $tree/fpm.log\ndaemonize = no\n"
    . "[www]\nlisten = $tree/fpm.sock\npm = static\npm.max_children = 1\n"
    . "clear_env = no\ncatch_workers_output = yes\n"
    . "php_admin_value[error_log] = $tree/error.log\nphp_admin_flag[log_errors] = on\n"
);
$fpm->proc = proc_open(
    [$fpmBin, '-y', $fpmConf, '-F'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $fpmPipes,
    $tree,
    [
        'PATH' => "$tree/bin:/usr/bin:/bin",
        'NC_TREE' => $tree,
        'NC_ISSUER' => $root . '/packages/web/src/Net/NodeCertIssuer.php',
        'NC_SECRET' => $testSecret,
    ]
);
for ($i = 0; $i < 50 && !file_exists("$tree/fpm.sock"); $i++) {
    usleep(100000);
}
if (!file_exists("$tree/fpm.sock")) {
    fwrite(STDERR, "FAIL: php-fpm did not start: " . (string)@file_get_contents("$tree/fpm.log") . "\n");
    exit(1);
}

/**
 * One POST to the real nodecert.php.
 *
 * @param string $name    The node's Name on record.
 * @param string $refuse  Space-separated lowercase names the fake helper refuses.
 *
 * @return array status, json, raw, runs (name lists, one per helper run), log
 */
$runScript = function ($name, $refuse) use ($tree, $csrPem, $testSecret) {
    $csrB64 = base64_encode($csrPem);
    $body = http_build_query(
        [
            'type' => 'web',
            'csr' => $csrB64,
            'hmac' => hash_hmac('sha256', "web\n" . $csrB64, $testSecret),
        ]
    );
    $runlog = "$tree/runs.log";
    $errlog = "$tree/error.log";
    @unlink($runlog);
    @unlink($errlog);
    file_put_contents("$tree/case.name", $name);
    file_put_contents("$tree/case.refuse", $refuse);
    file_put_contents("$tree/case.permit", 'lab.test');
    $out = nodecertFcgi(
        "$tree/fpm.sock",
        [
            'SCRIPT_FILENAME' => "$tree/service/nodecert.php",
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string)strlen($body),
            'REMOTE_ADDR' => '127.0.0.1',
        ],
        $body
    );
    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $status = preg_match('/^Status: (\d+)/mi', $parts[0], $m) ? (int)$m[1] : 200;
    return [
        'status' => $status,
        'json' => json_decode($parts[1] ?? '', true),
        'raw' => $out,
        'runs' => is_file($runlog) ? file($runlog, FILE_IGNORE_NEW_LINES) : [],
        'log' => is_file($errlog) ? (string)file_get_contents($errlog) : '',
    ];
};

// PTR refused, the Name is good: a second run with the Name, a 200.
$r = $runScript('node1.lab.test', $ptr);
$check('real script, PTR refused + good Name: 200', 200 === $r['status'], $r['raw']);
$check('real script, PTR refused + good Name: two helper runs', 2 === count($r['runs']), json_encode($r['runs']));
$check(
    'real script, PTR refused + good Name: the second run carries the Name, not the PTR',
    isset($r['runs'][1])
    && false !== strpos($r['runs'][1], 'DNS:node1.lab.test')
    && false === strpos($r['runs'][1], 'DNS:' . $ptr)
);
$check(
    'real script, PTR refused + good Name: the response names the Name issued',
    in_array('DNS:node1.lab.test', $r['json']['names'] ?? [], true)
    && !in_array('DNS:' . $ptr, $r['json']['names'] ?? [], true)
);
$check(
    'real script, PTR refused + good Name: the fallback is logged',
    false !== strpos($r['log'], "reverse DNS name $ptr for 127.0.0.1 is outside the Web CA's names")
);

// PTR refused, the Name is an IP literal: a 409 that lists what the CA permits.
$r = $runScript('10.0.0.5', $ptr);
$check('real script, PTR refused + IP-literal Name: 409', 409 === $r['status'], $r['raw']);
$check(
    'real script, PTR refused + IP-literal Name: the 409 names the name and the permitted base',
    false !== strpos($r['json']['error'] ?? '', $ptr)
    && false !== strpos($r['json']['error'] ?? '', 'names under: lab.test.')
);
$check('real script, PTR refused + IP-literal Name: one helper run', 1 === count($r['runs']));

// Nothing refused: one run, the PTR is issued.
$r = $runScript('node1.lab.test', '');
$check('real script, first run succeeds: 200', 200 === $r['status'], $r['raw']);
$check('real script, first run succeeds: one helper run', 1 === count($r['runs']), json_encode($r['runs']));
$check(
    'real script, first run succeeds: the PTR is what was issued',
    in_array('DNS:' . $ptr, $r['json']['names'] ?? [], true)
);

// sudo warns about the host name, then cannot start the helper (#3905).
file_put_contents("$tree/case.fail", "$warning\n$error\n");
$r = $runScript('node1.lab.test', '');
$check('real script, sudo warning then error: 500', 500 === $r['status'], $r['raw']);
$check(
    'real script, sudo warning then error: the node gets the error only',
    $error === ($r['json']['error'] ?? ''),
    $r['raw']
);
$check('real script, sudo warning then error: the log keeps both', false !== strpos($r['log'], $warning));

exit($failures > 0 ? 1 : 0);
