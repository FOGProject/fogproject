<?php
/**
 * A TFTP render keeps the task's node; only a live boot request moves it (#2991).
 *
 * UbootTftpSync::reconcile() and materialize() render a boot file for a host
 * with UbootBootMenu::buildForHost($Host, true, true), with no client
 * address. That render must read the node and group the task recorded, write
 * nothing to the task and arm nothing. If the recorded node is unusable, the
 * file's `storage=` line comes from the host's pin or the task's bootIP, and
 * the task is still not saved. A live boot request is unchanged: it picks and
 * saves the node. Each case renders through the boot menu harness, and the
 * ones marked (*) fail on the code before the fix.
 *
 * Usage: php tests/uboot-render-keeps-task-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$uboot = dirname(__DIR__) . '/packages/web/src/Boot/UbootBootMenu.php';
$ipxe = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array  $scenario  the scenario
 * @param string $classFile the menu class file
 *
 * @return string
 */
function keepRender(array $scenario, $classFile)
{
    global $renderer;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    return null === $out ? '' : (string)$out;
}

$deploy = [
    'id' => 1,
    'imaging' => true,
    'initneeded' => true,
    'kernelArgs' => 'type=down',
];

/**
 * A deploy task recorded on a node and group, with a boot address.
 *
 * @param int    $node   the recorded node
 * @param int    $group  the recorded group
 * @param int    $pin    the host's siteScopeID, 0 for none
 * @param string $bootIP the address the task booted from
 *
 * @return array
 */
function keepHost($node, $group, $pin = 0, $bootIP = '')
{
    global $deploy;
    return [
        'id' => 1,
        'name' => 'testhost',
        'siteScopeID' => $pin,
        'task' => [
            'id' => 1,
            'typeID' => 1,
            'storagenodeID' => $node,
            'storagegroupID' => $group,
            'bootIP' => $bootIP,
            'tasktype' => $deploy,
            'image' => [
                'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
                'imagetype' => 'mps', 'partitiontype' => 'all',
            ],
        ],
    ];
}

$node = function ($id, $group, $enabled = 1) {
    return [
        'id' => $id,
        'name' => 'Node' . $id,
        'ip' => '10.0.0.' . $id,
        'path' => '/images/',
        'isEnabled' => $enabled,
        'isMaster' => 0,
        'storagegroupID' => $group,
    ];
};
// Node 1 (group 1) is the main server and the least loaded. Nodes 2 and 3
// (172.16.2.x) are the site nodes of scope A; node 2 is in group 2.
$siteNodes = [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6', 4 => '172.16.3.7'];
$scopes = [
    ['id' => 1, 'network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
    ['id' => 2, 'network' => '172.16.3.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [4]],
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'printTaskWrites' => true,
    'extraStorageNodes' => [$node(2, 2), $node(3, 1), $node(4, 1), $node(5, 1, 0)],
    'scopes' => $scopes,
    'siteNodes' => $siteNodes,
    'remoteaddr' => '',
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [1 => 0.0, 2 => 0.5, 3 => 0.4, 4 => 0.5],
];

$results = [];
$has = function ($out, $needle) {
    return false !== strpos($out, $needle);
};

// (*) No client address: the task stays on its recorded site node and group.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(2, 2)] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
        && $has($out, '#harness-task-group 2') && $has($out, '#harness-task-saves 0'),
    'a render keeps the recorded site node and group, and saves nothing (*)'
];
$results[] = [
    $has($out, '#harness-arms 0'),
    'a render arms nothing (*)'
];

// (*) A pinned host keeps its recorded node too.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(2, 2, 2)] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
        && $has($out, '#harness-task-saves 0'),
    'a pinned host keeps its recorded node on a render'
];

// (*) The recorded node is not in the node row set: storage= comes from the
// task's bootIP scope (node 3 is the lighter site node), nothing is saved.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(9, 1, 0, '172.16.2.40')] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 9')
        && $has($out, '#harness-task-saves 0') && $has($out, '#harness-arms 0'),
    'an unknown recorded node: storage= from the bootIP site set, task unchanged (*)'
];

// (*) A disabled recorded node is unusable: the same.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(5, 1, 0, '172.16.2.40')] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-saves 0'),
    'a disabled recorded node: storage= from the bootIP site set, task unchanged (*)'
];

// (*) A recorded node outside the recorded group is unusable: the same.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(3, 2, 0, '172.16.2.40')] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-group 2')
        && $has($out, '#harness-task-saves 0'),
    'a recorded node outside the recorded group: the task is unchanged (*)'
];

// (*) An unusable node and a pinned host: the pin picks the file's node.
$out = keepRender(
    ['renderOnly' => true, 'host' => keepHost(9, 1, 2, '172.16.2.40')] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.4:/images/') && $has($out, '#harness-task-node 9')
        && $has($out, '#harness-task-saves 0'),
    'an unknown recorded node on a pinned host: storage= from the pin, task unchanged (*)'
];

// Control: a live iPXE boot with no address still takes the least-loaded node
// and saves it.
$out = keepRender(['host' => keepHost(2, 2)] + $base, $ipxe);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
        && !$has($out, '#harness-task-saves 0'),
    'a live iPXE boot with no address still picks and saves the least-loaded node'
];

// Control: a live U-Boot boot inside a scope still saves the site node.
$out = keepRender(
    ['remoteaddr' => '172.16.2.40', 'host' => keepHost(1, 1)] + $base,
    $uboot
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3')
        && !$has($out, '#harness-task-saves 0') && $has($out, '#harness-arms 1'),
    'a live boot inside a scope saves the site node and arms the task'
];

$failed = 0;
foreach ($results as [$ok, $what]) {
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
}
if ($failed) {
    echo "--- last render ---\n", $out;
}
exit($failed ? 1 : 0);
