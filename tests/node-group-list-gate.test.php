<?php
/**
 * create_update_node.php's listGroups read answers only through the gate the
 * registration call already has, and answers with nothing but each storage
 * group's id and name.
 *
 * The installer asks it which storage groups a new storage node can join. The
 * gate is the endpoint's top-level code, before any branch: a same-machine
 * caller, then the fogverified sentinel. A list branch placed above that code,
 * or one that read more than id and name, would pass a test that lifted the
 * function alone. So this runs the REAL file, top to bottom, in its own php
 * process, with commons/base.inc.php swapped for a stub that defines the four
 * classes the file uses. The stub's Route::getIds() answers from fixed rows
 * that carry a third field, and records what it was asked for.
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

// The file requires '../commons/base.inc.php' relative to the working
// directory, so the copy runs from a maintenance/ beside a stub commons/.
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

file_put_contents("$tmp/commons/base.inc.php", <<<'PHP'
<?php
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

// Sets the request before the real file runs, and prints the status after.
file_put_contents("$tmp/prepend.php", <<<'PHP'
<?php
$_SERVER['REMOTE_ADDR'] = getenv('GATE_REMOTE');
$_SERVER['SERVER_ADDR'] = getenv('GATE_SERVER');
$_POST = json_decode(getenv('GATE_POST'), true);
register_shutdown_function(function () {
    fwrite(STDERR, 'STATUS=' . var_export(http_response_code(), true));
});
PHP
);

/**
 * Runs the endpoint once.
 *
 * @param string $remote REMOTE_ADDR.
 * @param string $server SERVER_ADDR.
 * @param array  $post   The POST fields.
 *
 * @return array{out: string, status: string, calls: string}
 */
function runEndpoint($remote, $server, array $post)
{
    global $tmp;
    $calls = "$tmp/calls";
    @unlink($calls);
    touch($calls);
    $cmd = sprintf(
        'cd %s && GATE_REMOTE=%s GATE_SERVER=%s GATE_POST=%s GATE_CALLS=%s %s -d auto_prepend_file=%s create_update_node.php',
        escapeshellarg("$tmp/maintenance"),
        escapeshellarg($remote),
        escapeshellarg($server),
        escapeshellarg(json_encode($post)),
        escapeshellarg($calls),
        escapeshellarg(PHP_BINARY),
        escapeshellarg("$tmp/prepend.php")
    );
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    preg_match('/STATUS=(\S+)/', $err, $m);
    return ['out' => $out, 'status' => $m[1] ?? '?', 'calls' => (string) file_get_contents($calls)];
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

$list = ['listGroups' => '', 'fogverified' => ''];
$expected = '3 ' . base64_encode('default') . "\n5 " . base64_encode('second <site>');

// 1. A caller on another machine: refused before any read.
$r = runEndpoint('192.0.2.99', '192.0.2.10', $list);
$results[] = check("another machine gets 403 (got {$r['status']})", '403' === $r['status']);
$results[] = check('another machine gets no group in the body', '' === $r['out']);
$results[] = check('another machine causes no storage group read', '' === $r['calls']);

// 2. The same machine without the fogverified sentinel: nothing.
$r = runEndpoint('127.0.0.1', '192.0.2.10', ['listGroups' => '']);
$results[] = check('no fogverified gets no group in the body', '' === $r['out']);
$results[] = check('no fogverified causes no storage group read', '' === $r['calls']);

// 3. Through both gates, by loopback and by the server's own address.
foreach (['127.0.0.1', '192.0.2.10'] as $remote) {
    $r = runEndpoint($remote, '192.0.2.10', $list);
    $results[] = check("from $remote the list answers 200 (got {$r['status']})", '200' === $r['status']);
    $results[] = check(
        "from $remote the body is each group's id and base64 name, lowest id first",
        $expected === $r['out']
    );
}
$results[] = check(
    'the read asks for id and name, and nothing else',
    json_encode(['storagegroup', ['id', 'name']]) . "\n" === $r['calls']
);
$results[] = check('the body carries no other field', false === strpos($r['out'], 'SECRET'));
$results[] = check('the body carries no markup, even for a name with < in it', false === strpos($r['out'], '<'));

$failed = count(array_filter($results, function ($r) {
    return !$r;
}));
printf("\n%d passed, %d failed\n", count($results) - $failed, $failed);
exit($failed > 0 ? 1 : 0);
