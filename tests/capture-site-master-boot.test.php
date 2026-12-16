<?php
/**
 * A capture goes to the master of the image's primary group (#2961).
 *
 * A site node can be the master of a group that is not the image's primary
 * group. A capture must not go there: only the primary group's master
 * replicates group to group (FOGReplicator::_replicateGroup), and the
 * replicator overwrites files that differ on the other groups, so a capture on
 * another group's master is lost. To capture at a site, the admin makes the
 * site's group the image's primary group.
 *
 * Each case renders the real IpxeBootMenu through the boot menu harness:
 *
 *  - a site master of a non-primary group does not get the capture;
 *  - the same with an image that has only the primary group;
 *  - a site master of the primary group gets it;
 *  - a scope with only a non-master site node, and no scope, take the master;
 *  - a host pinned to the site's scope follows the same rule;
 *  - a debug capture follows the same rule;
 *  - a plugin's node from the first hook still wins;
 *  - a deploy in the same scenario still takes the site node (control);
 *  - service/hostinfo.php records the same node.
 *
 * Usage: php tests/capture-site-master-boot.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

FogTestHarness::boot('capture-site-master-boot');
$t = new \FogChecks();

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function capRender(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    return (string)shell_exec($cmd);
}

$has = function ($out, $needle) {
    return false !== strpos($out, $needle);
};
$node = function ($id, $master, $group) {
    return [
        'id' => $id,
        'name' => 'Node' . $id,
        'ip' => '10.0.0.' . $id,
        'path' => '/images/',
        'isEnabled' => 1,
        'isMaster' => $master,
        'storagegroupID' => $group,
    ];
};
$deploy = [
    'id' => 1, 'imaging' => true, 'initneeded' => true, 'kernelArgs' => 'type=down',
];
$capture = [
    'id' => 2, 'imaging' => true, 'initneeded' => true, 'capture' => true,
    'kernelArgs' => 'type=up',
];
$debugCapture = [
    'id' => 3, 'imaging' => true, 'initneeded' => true, 'capture' => true,
    'debug' => true, 'kernelArgs' => 'type=up',
];

/**
 * A host with a task of one type, pinned to a scope when $pin is not null.
 *
 * @param array    $tasktype the task type fields
 * @param int|null $pin      the host's siteScopeID
 * @param int      $primary  the image's primary group
 * @param array    $groups   the image's storage groups
 *
 * @return array
 */
function capHost(array $tasktype, $pin = null, $primary = 1, array $groups = [1, 2])
{
    return [
        'id' => 1,
        'name' => 'testhost',
        'siteScopeID' => $pin,
        'task' => [
            'id' => 1,
            'typeID' => $tasktype['id'],
            'storagenodeID' => 1,
            'storagegroupID' => 1,
            'tasktype' => $tasktype,
            'image' => [
                'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
                'imagetype' => 'mps', 'partitiontype' => 'all',
                'primaryGroupID' => $primary, 'storagegroups' => $groups,
            ],
        ],
    ];
}

// Node 1 is the master of group 1 (the primary group). Node 5 is a site node
// and the master of group 2. Node 4 is a site node and not a master.
$scopes = [
    ['id' => 1, 'network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [5]],
    ['id' => 2, 'network' => '172.16.3.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [5]],
    ['id' => 3, 'network' => '172.16.4.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [4]],
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'extraStorageNodes' => [$node(3, 0, 1), $node(4, 0, 2), $node(5, 1, 2)],
    'scopes' => $scopes,
    'siteNodes' => [1 => '10.0.0.1', 3 => '10.0.0.3', 4 => '172.16.4.7', 5 => '172.16.2.5'],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [5], 2 => [5, 4]],
    'groupMasters' => [1 => 1, 2 => 5],
    'nodeLoads' => [4 => 0.5, 5 => 0.5],
];

// --- the capture stays on the primary group's master ----------------------
$out = capRender($base + ['host' => capHost($capture)]);
$t->check(
    '1: a site master of a non-primary group does not get the capture',
    $has($out, 'storage=10.0.0.1:/images/dev/') && !$has($out, '10.0.0.5')
        && $has($out, '#harness-task-node 1') && $has($out, '#harness-task-group 1')
);
$out = capRender($base + ['host' => capHost($capture, null, 1, [1])]);
$t->check(
    '1b: the same for an image that has only the primary group',
    $has($out, 'storage=10.0.0.1:/images/dev/') && !$has($out, '10.0.0.5')
        && $has($out, '#harness-task-node 1') && $has($out, '#harness-task-group 1')
);
$out = capRender($base + ['host' => capHost($capture, null, 2)]);
$t->check(
    '2: a site master of the primary group gets the capture',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-group 2') && $has($out, 'fosscripts=2')
);
$out = capRender(
    ['remoteaddr' => '172.16.4.40'] + $base + ['host' => capHost($capture, null, 2)]
);
$t->check(
    '3: a scope with only a non-master site node: the master of the primary group',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
);
$out = capRender(
    ['remoteaddr' => '172.16.4.40'] + $base + ['host' => capHost($capture, null, 1)]
);
$t->check(
    '3b: a scope with only a non-master site node, primary group 1: node 1',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
        && !$has($out, '10.0.0.4')
);
$out = capRender(['remoteaddr' => '192.168.9.9'] + $base + ['host' => capHost($capture)]);
$t->check(
    '4: no scope: the master of the primary group (node 1)',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
);
$out = capRender(
    ['remoteaddr' => '192.168.9.9'] + $base + ['host' => capHost($capture, 2, 1)]
);
$t->check(
    '5a: a host pinned to the site scope, primary group 1: node 1',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
        && !$has($out, '10.0.0.5')
);
$out = capRender(
    ['remoteaddr' => '192.168.9.9'] + $base + ['host' => capHost($capture, 2, 2)]
);
$t->check(
    '5b: a host pinned to the site scope, primary group 2: node 5',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-group 2')
);
$out = capRender($base + ['host' => capHost($debugCapture, null, 1)]);
$t->check(
    '6a: a debug capture, primary group 1: node 1, never the site master',
    $has($out, 'storage=10.0.0.1:/images/dev/') && !$has($out, '10.0.0.5')
        && $has($out, '#harness-task-node 1') && $has($out, '#harness-task-group 1')
);
$out = capRender($base + ['host' => capHost($debugCapture, null, 2)]);
$t->check(
    '6b: a debug capture, primary group 2: node 5',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-group 2')
);

// A Location-style plugin sets the node in the first hook and wins.
$out = capRender(
    $base + [
        'host' => capHost($capture, null, 1),
        'hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 3]]],
    ]
);
$t->check(
    '7: a node a plugin sets in the first hook still wins',
    $has($out, 'storage=10.0.0.3:/images/dev/') && $has($out, '#harness-task-node 3')
);

// Control: a deploy in the same scenario takes the site node.
$out = capRender($base + ['host' => capHost($deploy, null, 1)]);
$t->check(
    '8: control, a deploy takes the site node (node 5)',
    $has($out, 'storage=10.0.0.5:/images/') && $has($out, '#harness-task-node 5')
);

// --- service/hostinfo.php -------------------------------------------------
$hostinfo = [
    'extraStorageNodes' => $base['extraStorageNodes'],
    'scopes' => $scopes,
    'siteNodes' => $base['siteNodes'],
    'nodeLoads' => $base['nodeLoads'],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => $base['scopeEligible'],
    'groupMasters' => $base['groupMasters'],
    'printTaskNode' => true,
    'hostinfoTaskNode' => [1, 1],
];
/**
 * The reply's storage field and the node the task records for a capture.
 *
 * @param int   $primary the image's primary group
 * @param array $extra   scenario keys that replace the base ones
 *
 * @return array [storage, task node]
 */
function capReply($primary, array $extra = [])
{
    global $hostinfo;
    list(, $fields, $out) = renderParity(
        parityScenario(
            PARITY_CAPTURE,
            [],
            ['image' => parityImage(['primaryGroupID' => $primary, 'storagegroups' => [1, 2]])],
            $extra + $hostinfo
        )
    );
    return [
        (string)($fields['storage'] ?? '(absent)'),
        preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?',
    ];
}
list($storage, $recorded) = capReply(1);
$t->check(
    '9a: hostinfo, no taskinfo: the recorded node is the primary group master (node 1)',
    '10.0.0.1:/images/dev/' === $storage && '1' === $recorded
);
list($storage, $recorded) = capReply(1, ['hostinfoTaskNode' => [5, 2], 'hostinfoTaskinfo' => true]);
$t->check(
    '9b: hostinfo, taskinfo=1: the node the task recorded (node 5)',
    '10.0.0.5:/images/dev/' === $storage && '5' === $recorded
);

$t->finish();
