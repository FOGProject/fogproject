<?php
/**
 * create_update_node.php's listGroups read runs only from the command line,
 * answers only through the checks the other commands have, and answers with
 * nothing but each storage group's id and name.
 *
 * The installer asks it which storage groups a new storage node can join.
 * GH-2529 made it a command-line script (it was a web endpoint behind a
 * same-machine check and a "fogverified" sentinel). The gate is the script's
 * top-level code, before any command: a non-CLI SAPI is refused with a 404
 * before anything loads, and an unknown command or a malformed argument is a
 * usage error before any read. A list command placed above that code, or one
 * that read more than id and name, would pass a test that lifted the function
 * alone. So this runs the REAL file, top to bottom, in its own php process,
 * with commons/base.inc.php swapped for a stub that defines the four classes
 * the file uses. The stub's Route::getIds() answers from fixed rows that carry
 * a third field, and records what it was asked for. The non-CLI case runs the
 * same file under php's built-in web server (PHP_SAPI is "cli-server").
 *
 * Usage: php tests/node-group-list-gate.test.php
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

$src = dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php';
if (!is_readable($src)) {
    fwrite(STDERR, "cannot read $src\n");
    exit(1);
}

// The file requires ../commons/base.inc.php relative to its own directory, so
// the copy runs from a maintenance/ beside a stub commons/.
$tmp = sys_get_temp_dir() . '/fog-group-gate-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir("$tmp/maintenance", 0700, true);
mkdir("$tmp/commons", 0700, true);
register_shutdown_function(function () use ($tmp) {
    foreach (glob("$tmp/*/*") ?: [] as $f) {
        unlink($f);
    }
    foreach (glob("$tmp/*") ?: [] as $f) {
        is_dir($f) ? rmdir($f) : unlink($f);
    }
    rmdir($tmp);
});
copy($src, "$tmp/maintenance/create_update_node.php");

// The stub records that it was loaded, so a refusal that happens AFTER the
// boot is told apart from one that happens before it.
file_put_contents("$tmp/commons/base.inc.php", <<<'PHP'
<?php
namespace {
    file_put_contents(getenv('GATE_CALLS'), "LOADED\n", FILE_APPEND);
}
namespace FOG\Base {
    class FOGCore
    {
        public static function minId($ids)
        {
            $ids = (array) $ids;
            return empty($ids) ? 0 : min($ids);
        }
    }
}
namespace FOG\Items {
    class StorageNode
    {
    }
}
namespace FOG\Managers {
    class StorageNodeManager
    {
    }
}
namespace FOG\Router {
    class Route
    {
        public static function getIds($class, $where = [], $getField = 'id')
        {
            file_put_contents(getenv('GATE_CALLS'), json_encode([$class, $getField]) . "\n", FILE_APPEND);
            // Out of order, and with a field the answer must not carry.
            $rows = [
                ['id' => '5', 'name' => 'second <site>', 'description' => 'SECRET-DESC'],
                ['id' => '3', 'name' => 'default', 'description' => 'SECRET-DESC'],
            ];
            if (!is_array($getField)) {
                return array_column($rows, $getField);
            }
            $out = [];
            foreach ($rows as $row) {
                $out[] = array_intersect_key($row, array_flip($getField));
            }
            return $out;
        }
    }
}
PHP
);
/**
 * Runs the script once from the command line.
 *
 * @param array $args The arguments after the script name.
 *
 * @return array{out: string, status: int, calls: string}
 */
function runCli(array $args)
{
    global $tmp;
    $calls = "$tmp/calls";
    file_put_contents($calls, '');
    $cmd = sprintf(
        'cd %s && GATE_CALLS=%s %s create_update_node.php %s',
        escapeshellarg("$tmp/maintenance"),
        escapeshellarg($calls),
        escapeshellarg(PHP_BINARY),
        implode(' ', array_map('escapeshellarg', $args))
    );
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ngl-err-');
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($proc);
    @unlink($errFile);
    return ['out' => $out, 'status' => $status, 'calls' => (string) file_get_contents($calls)];
}

$results = [];
/**
 * Prints one result and returns it.
 *
 * @param string $label What the assertion proves.
 * @param bool   $cond  Whether it held.
 *
 * @return bool
 */
function check($label, $cond)
{
    echo ($cond ? '  ok    ' : '  FAIL  '), $label, "\n";
    return $cond;
}

$expected = '3 ' . base64_encode('default') . "\n5 " . base64_encode('second <site>');

// 1. A web SAPI (php's built-in server): 404, nothing loaded, nothing read.
$calls = "$tmp/calls";
file_put_contents($calls, '');
// A free port from the kernel: bind to port 0, read the port, close it.
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (false === $probe) {
    fwrite(STDERR, "FAIL  cannot find a free port: $errstr\n");
    exit(1);
}
$port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
fclose($probe);
$serverCmd = sprintf(
    'cd %s && GATE_CALLS=%s exec %s -S 127.0.0.1:%d -t %s',
    escapeshellarg($tmp),
    escapeshellarg($calls),
    escapeshellarg(PHP_BINARY),
    $port,
    escapeshellarg($tmp)
);
$server = proc_open($serverCmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sp);
$answer = false;
$headers = [];
for ($i = 0; $i < 50 && false === $answer; $i++) {
    usleep(100000);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => 'listGroups&fogverified',
        'timeout' => 2,
    ]]);
    // fopen, not file_get_contents: the response headers come from the stream's
    // own metadata, not from the magic $http_response_header variable.
    $fp = @fopen("http://127.0.0.1:$port/maintenance/create_update_node.php", 'r', false, $ctx);
    if (false !== $fp) {
        $answer = (string) stream_get_contents($fp);
        $meta = stream_get_meta_data($fp);
        $headers = (array) ($meta['wrapper_data'] ?? []);
        fclose($fp);
    }
}
proc_terminate($server);
proc_close($server);
if (false === $answer) {
    fwrite(STDERR, "FAIL  the php -S server on port $port never answered\n");
    exit(1);
}
$statusLine = $headers[0] ?? '?';
$results[] = check("a web request gets 404 (got $statusLine)", false !== strpos($statusLine, ' 404'));
$results[] = check('a web request gets no group in the body', '' === $answer);
$results[] = check(
    'a web request loads nothing and reads no storage group',
    '' === (string) file_get_contents($calls)
);

// 2. The command line, no command or one that is not a command: usage error,
//    before any storage group is read.
foreach ([[], ['nope'], ['listGroups', 'ip=1.2.3.4'], ['listGroups', '--ip']] as $args) {
    $label = $args ? implode(' ', $args) : '(no arguments)';
    $r = runCli($args);
    $results[] = check("CLI: $label exits 2 (got {$r['status']})", 2 === $r['status']);
    $results[] = check("CLI: $label reads no storage group", false === strpos($r['calls'], 'storagegroup'));
}

// 3. The command line, listGroups: exit 0, the list, id and name only.
$r = runCli(['listGroups']);
$results[] = check("CLI: listGroups exits 0 (got {$r['status']})", 0 === $r['status']);
$results[] = check(
    "CLI: the body is each group's id and base64 name, lowest id first",
    $expected === $r['out']
);
$results[] = check(
    'the read asks for id and name, and nothing else',
    json_encode(['storagegroup', ['id', 'name']]) . "\n" === explode("LOADED\n", $r['calls'], 2)[1]
);
$results[] = check('the body carries no other field', false === strpos($r['out'], 'SECRET'));
$results[] = check('the body carries no markup, even for a name with < in it', false === strpos($r['out'], '<'));

$failed = count(array_filter($results, function ($r) {
    return !$r;
}));
printf("\n%d passed, %d failed\n", count($results) - $failed, $failed);
exit($failed > 0 ? 1 : 0);
