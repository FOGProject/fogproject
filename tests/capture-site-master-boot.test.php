<?php
/**
 * A capture goes to the master of the host's site (#2961).
 *
 * A site node can be the master of a group that is not the image's primary
 * group. A capture goes there when that group is one of the image's groups:
 * the task records that group, and when the capture lands, replication copies
 * from it (ImageSource, ADR 0060). With no site master that qualifies, the
 * capture goes to the master of the image's primary group, as before.
 *
 * Each case renders the real IpxeBootMenu through the boot menu harness:
 *
 *  - a site master of a non-primary group of the image gets the capture, and
 *    the task records its group;
 *  - the same with an image that lacks that group: the primary group's master;
 *  - a site master of the primary group gets it;
 *  - a scope with only a non-master site node, and no scope, take the primary
 *    group's master;
 *  - a host pinned to the site's scope follows the same rule;
 *  - a debug capture follows the same rule;
 *  - a master that is offline or disabled is skipped; two masters: the lowest
 *    id wins;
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

// --- the capture goes to the site master ----------------------------------
$out = capRender($base + ['host' => capHost($capture)]);
$t->check(
    '1: a site master of a non-primary group of the image gets the capture (node 5, group 2)',
    $has($out, 'storage=10.0.0.5:/images/dev/') && !$has($out, 'storage=10.0.0.1')
        && $has($out, '#harness-task-node 5') && $has($out, '#harness-task-group 2')
        && $has($out, 'fosscripts=2')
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
    '5a: a host pinned to the site scope, primary group 1: the site master, node 5',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-group 2') && $has($out, 'fosscripts=2')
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
    '6a: a debug capture, primary group 1: the site master, node 5',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
        && $has($out, '#harness-task-group 2') && $has($out, 'fosscripts=2')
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

// --- the site master must qualify -------------------------------------------
$offline = ['extraStorageNodes' => [$node(3, 0, 1), $node(4, 0, 2), $node(5, 1, 2) + ['online' => 0]]];
$out = capRender($offline + $base + ['host' => capHost($capture)]);
$t->check(
    '10: the site master is offline: the primary group\'s master (node 1)',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
        && $has($out, '#harness-task-group 1') && !$has($out, '10.0.0.5')
);
$disabled = ['extraStorageNodes' => [$node(3, 0, 1), $node(4, 0, 2), array_merge($node(5, 1, 2), ['isEnabled' => 0])]];
$out = capRender($disabled + $base + ['host' => capHost($capture)]);
$t->check(
    '10b: the site master is disabled: the primary group\'s master (node 1)',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
        && $has($out, '#harness-task-group 1') && !$has($out, '10.0.0.5')
);
// A scope that names two masters of the image's groups.
$twoScopes = $scopes;
$twoScopes[] = ['id' => 4, 'network' => '172.16.5.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [6, 5]];
$two = [
    'scopes' => $twoScopes,
    'siteNodes' => $base['siteNodes'] + [6 => '172.16.5.6'],
    'remoteaddr' => '172.16.5.40',
    'extraStorageNodes' => [$node(3, 0, 1), $node(4, 0, 2), $node(5, 1, 2), $node(6, 1, 2)],
];
$out = capRender($two + $base + ['host' => capHost($capture)]);
$t->check(
    '11: two masters in the scope: the lowest id (node 5)',
    $has($out, 'storage=10.0.0.5:/images/dev/') && $has($out, '#harness-task-node 5')
);
$two['extraStorageNodes'] = [$node(3, 0, 1), $node(4, 0, 2), $node(5, 1, 2) + ['online' => 0], $node(6, 1, 2)];
$out = capRender($two + $base + ['host' => capHost($capture)]);
$t->check(
    '11b: the lowest master is offline: the next one (node 6)',
    $has($out, 'storage=10.0.0.6:/images/dev/') && $has($out, '#harness-task-node 6')
);
$out = capRender($base + ['host' => capHost($capture, null, 1, [1, 3])]);
$t->check(
    '13: the scope\'s only master is in a group the image lacks: the primary group (node 1)',
    $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
        && $has($out, '#harness-task-group 1') && !$has($out, '10.0.0.5')
);
// The task records the site's group, so check-out finds the same node.
$out = capRender($base + ['host' => capHost($capture)]);
$t->check(
    '12: the task records group 2, the site master\'s group, with its node',
    $has($out, '#harness-task-group 2') && $has($out, '#harness-task-node 5')
        && !$has($out, '#harness-task-group 1')
);

// --- the image is on a storage pool of the node (#3128) --------------------
// The task has no pin, so the capture would go to the node's own store. The
// primary master is the node that was checked when the task was made.
foreach (['its pool' => 7, 'a pool that is off' => 'off'] as $what => $pool) {
    $out = capRender(['capturePools' => [5 => $pool]] + $base + ['host' => capHost($capture)]);
    $t->check(
        "14: $what on the site master: the primary group's master (node 1)",
        $has($out, 'storage=10.0.0.1:/images/dev/') && $has($out, '#harness-task-node 1')
            && $has($out, '#harness-task-group 1') && !$has($out, '10.0.0.5')
    );
}
$out = capRender(['capturePools' => [5 => false]] + $base + ['host' => capHost($capture)]);
$t->check(
    '14a: a failed read on the site master: refused, with no text of the database',
    !$has($out, 'storage=') && $has($out, 'The server could not resolve the image storage.')
        && !$has($out, 'private database fault') && !$has($out, 'Fatal')
);
$out = capRender(['capturePools' => [1 => 7, 5 => 7]] + $base + ['host' => capHost($capture)]);
$t->check(
    '14d: a pool on the primary master too: the capture is refused at boot',
    !$has($out, 'storage=') && $has($out, 'does not go to the storage pool') && !$has($out, 'Fatal')
);
$out = capRender(['capturePools' => [1 => 7]] + $base + ['host' => capHost($capture)]);
$t->check('14b: a pool of another node stops nothing', $has($out, 'storage=10.0.0.5:/images/dev/'));
$out = capRender(['capturePools' => [5 => 7]] + $base + ['host' => capHost($deploy)]);
$t->check('14c: a deploy is not asked', $has($out, 'storage=10.0.0.5:/images/'));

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
