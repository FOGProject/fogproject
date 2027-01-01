<?php
/**
 * The iPXE boot menu and a WinPE entry served from a site node (#2914, E1).
 *
 * THE RISK. A WinPE entry loads three files that a client runs. When
 * SiteBootFiles::pickWinpe() names a node, each initrd line fetches from the
 * node first and falls back to the master, like the kernel and init lines
 * (tests/bootmenu-site-boot-files.test.php). The wimboot line stays on the
 * master. With no node the lines are exactly part D's. A fixed-answer
 * stand-in (tests/lib/bootmenu-sbf-render.php) gives the pick, and the real
 * menu runs in the golden harness:
 *  - a node: the three exact `initrd --timeout 10000 <node> <name> || initrd
 *    <master> <name>` lines, over http and over https;
 *  - no node: the five lines of tests/bootmenu-winpe-entry.test.php;
 *  - the selector gets the client address, the scheme and the media id;
 *  - two entries with the same media ask once, two media ask once each, and
 *    the scope is read once for the request.
 *
 * Usage: php tests/bootmenu-winpe-site.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-sbf-render.php';
$ipxe = $root . '/packages/web/src/Boot/IpxeBootMenu.php';

$fails = [];
$check = function (string $what, bool $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $what;
    }
};

$render = function (array $scenario) use ($renderer, $ipxe) {
    $log = tempnam(sys_get_temp_dir(), 'sbw');
    $scenario['sbfLog'] = $log;
    $proc = proc_open(
        [PHP_BINARY, $renderer, json_encode($scenario), $ipxe],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = '';
    if (is_resource($proc)) {
        $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    $calls = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $call = json_decode($line, true);
        if (isset($call['winpe'])) {
            $calls[] = $call;
        }
    }
    unlink($log);
    $logged = [];
    $keep = [];
    foreach (explode("\n", $out) as $line) {
        if (0 === strpos($line, 'FOG site boot files')) {
            $logged[] = $line;
        } else {
            $keep[] = $line;
        }
    }
    return [implode("\n", $keep), $calls, $logged];
};
$block = function (string $out, string $label) {
    $at = strpos($out, "\n:$label\n");
    if (false === $at) {
        return '';
    }
    $rest = substr($out, $at + 1);
    $next = strpos($rest, "\n:", 1);
    return false === $next ? $rest : substr($rest, 0, $next);
};

$rows = [
    ['id' => 200, 'name' => 'winpe.a', 'winpeID' => 5, 'params' => ''],
    ['id' => 201, 'name' => 'winpe.b', 'winpeID' => 5, 'params' => ''],
    ['id' => 202, 'name' => 'winpe.c', 'winpeID' => 6, 'params' => ''],
    ['id' => 203, 'name' => 'plain.entry', 'winpeID' => null, 'params' => 'echo PLAIN_PARAMS'],
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'remoteaddr' => '172.30.0.9',
    'winpeMedia' => [5 => ['pe-a', true], 6 => ['pe-c', true]],
    'menuRows' => $rows,
];
$NODE = 'http://172.30.0.2/fog/service/ipxe/';

// 1. A node: the exact lines, wimboot on the master.
[$out, $calls, $logged] = $render($base + ['sbfWinpePick' => [4, $NODE]]);
$master = 'http://10.0.0.1/fog/service/ipxe';
$want = "\n:winpe.a\n"
    . "kernel $master/wimboot\n"
    . "initrd --timeout 10000 {$NODE}winpe/5/bcd BCD || initrd $master/winpe/5/bcd BCD\n"
    . "initrd --timeout 10000 {$NODE}winpe/5/boot.sdi boot.sdi || initrd $master/winpe/5/boot.sdi boot.sdi\n"
    . "initrd --timeout 10000 {$NODE}winpe/5/boot.wim boot.wim || initrd $master/winpe/5/boot.wim boot.wim\n"
    . "boot || goto MENU\n";
$check('node: the script is exactly the five lines, node first and master as the fallback', "\n" . $block($out, 'winpe.a') . "\n" === $want);
$check('node: the wimboot line is on the master, never the node', false === strpos($out, $NODE . 'wimboot'));
$check('node: the plain entry is untouched', false === strpos($block($out, 'plain.entry'), 'winpe'));

// 2. The selector's arguments, and one ask for each media.
$check(
    'node: pickWinpe is asked once for each media, with the client address and scheme',
    [
        ['ip' => '172.30.0.9', 'scheme' => 'http', 'winpe' => 5],
        ['ip' => '172.30.0.9', 'scheme' => 'http', 'winpe' => 6],
    ] === array_map(function ($c) {
        return ['ip' => $c['ip'], 'scheme' => $c['scheme'], 'winpe' => $c['winpe']];
    }, $calls)
);
$check(
    'node: three entries read the scopes once, not once each',
    2 === count($calls) && $calls[0]['scopeReads'] === $calls[1]['scopeReads']
);
$check(
    'node: the second entry of media 5 has the same lines as the first',
    str_replace('winpe.a', 'winpe.b', $block($out, 'winpe.a')) === $block($out, 'winpe.b')
);
$check('node: the pick is logged once for each media', 2 === count($logged));

// 3. Over https the node base is the one the selector gave.
$NODES = 'https://172.30.0.2/fog/service/ipxe/';
[$out, $calls] = $render($base + ['sbfWinpePick' => [4, $NODES], 'httpproto' => 'https']);
$check(
    'https: the selector is asked with https and the lines use the node https base',
    'https' === ($calls[0]['scheme'] ?? '')
    && false !== strpos($block($out, 'winpe.a'), "initrd --timeout 10000 {$NODES}winpe/5/boot.wim boot.wim || initrd https://10.0.0.1/fog/service/ipxe/winpe/5/boot.wim boot.wim\n")
);

// 4. No node: part D's five lines.
[$out, $calls, $logged] = $render($base);
$want = "\n:winpe.a\n"
    . "kernel $master/wimboot\n"
    . "initrd $master/winpe/5/bcd BCD\n"
    . "initrd $master/winpe/5/boot.sdi boot.sdi\n"
    . "initrd $master/winpe/5/boot.wim boot.wim\n"
    . "boot || goto MENU\n";
$check('no node: the script is exactly part D\'s five lines', "\n" . $block($out, 'winpe.a') . "\n" === $want);
$check('no node: no --timeout on any initrd line', false === strpos($out, 'initrd --timeout'));
$check('no node: nothing is logged', [] === $logged);

// 5. A WIM task (#3029 U2): every line comes from the pinned https master,
// even with a site node that holds the media (#3280). The injected files
// carry the pin and the script, and the site node's copy is not checked
// for a task. The web host is a TEST-NET address with a stored pin, so the
// transport guard admits the task.
$task = [
    'httpproto' => 'https',
    'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
    'storageNodeIp' => '192.0.2.7',
    'storageNodeFields' => [
        'tlsPin' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'serveHttps' => 1,
        'webroot' => 'fog',
    ],
    'verifiedNodes' => [1],
    'winpeMedia' => [5 => ['pe-a', true, true], 6 => ['pe-c', true]],
    'printTaskNode' => true,
    'printTaskWrites' => true,
    'host' => [
        'id' => 1,
        'name' => 'testhost',
        'task' => [
            'id' => 1, 'hostID' => 1, 'typeID' => 1,
            'tasktype' => ['id' => 1, 'imaging' => true, 'initneeded' => true],
            'image' => ['id' => 7, 'engine' => 'wim', 'isEnabled' => 1],
        ],
    ],
];
[$out, $calls] = $render($task + ['sbfWinpePick' => [4, $NODE]] + $base);
$tls = 'https://192.0.2.7/fog/service';
$fail = ' || goto winpetaskfailed';
$check(
    'task: every line from the pinned https master, none from the site node',
    false !== strpos(
        $out,
        "kernel $tls/ipxe/wimboot$fail\n"
        . "initrd $tls/ipxe/winpe/5/bcd BCD$fail\n"
        . "initrd $tls/ipxe/winpe/5/boot.sdi boot.sdi$fail\n"
        . "initrd $tls/ipxe/winpe/5/boot.wim boot.wim$fail\n"
        . "initrd -n fogwinpe.ps1 $tls/winpe/fogwinpe.ps1 fogwinpe.ps1$fail\n"
        . "initrd -n winpeshl.ini $tls/winpe/winpeshl.ini winpeshl.ini$fail\n"
        . "params$fail\nparam fogmac 00:11:22:33:44:55$fail\nparam fogtaskid 1$fail\n"
        . "initrd -n fog.ini $tls/winpe/config.php##params fog.ini$fail\n"
        . "boot$fail\n"
    )
    && false === strpos($out, $NODE)
    && false !== strpos($out, "#harness-task-node 1\n")
    && false !== strpos($out, "#harness-arms 1\n")
);

if ($fails) {
    echo "FAIL (" . count($fails) . "):\n  - " . implode("\n  - ", $fails) . "\n";
    exit(1);
}
echo "ok  boot menu WinPE site node checks passed\n";
exit(0);
