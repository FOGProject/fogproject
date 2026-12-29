<?php
/**
 * A client in a network scope deploys from the least-loaded site node.
 *
 * A scope has a set of site storage nodes: its explicit list, or else every
 * node whose address is inside its network. FOS mounts the node in the kernel
 * argument `storage=` and never asks again, so the boot menu chooses at PXE
 * boot. This renders the real IpxeBootMenu (BootMenuBase::getTasking() and
 * IpxeBootMenu::falseTasking()) through the boot menu harness and checks, for
 * each case, the node in `storage=` and the group and node the task records:
 *
 *   - of two site nodes, the less-loaded one wins; a tie keeps the order;
 *   - an offline or ineligible site node is no candidate;
 *   - an explicit list beats the automatic set, and a node whose address does
 *     not resolve is not in the automatic set;
 *   - a site node eligible only in a secondary group is chosen, and the task
 *     takes that group; the lowest load wins across groups;
 *   - no eligible site node, or a client outside every scope, falls back to
 *     the least-loaded node;
 *   - a node a plugin sets in the first hook beats the scope, and a full one
 *     is still moved by the overflow step;
 *   - a full site node is not moved out of the set;
 *   - a capture and a debug boot are unchanged;
 *   - falseTasking() takes the choice for a unicast deploy, not for a
 *     multicast join;
 *   - a node that only an extra address puts in the scope counts for a unicast
 *     deploy and a capture, not for multicast or WIM (#4182), and not when it
 *     can serve HTTPS: serveHttps with a pin, or an address of this machine, or
 *     a menu that a storage node renders (#4193).
 *
 * The eligibility rule and the set rule are
 * tests/network-scope-storage-node.test.php's. The harness StorageGroup says
 * which node ids each group finds eligible, and the harness StorageNode says
 * the load of each node. The addresses are IP literals, except `localhost` and
 * an `.invalid` name, which use the real resolver and answer the same on any
 * box.
 *
 * Usage: php tests/scope-node-at-pxe-boot.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function renderScope(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    $out = null === $out ? '' : (string)$out;
    scopeRenders($out);
    return $out;
}

/**
 * The renders so far, one per case in order, so a failing case can print
 * its own. Pass an output to record it.
 *
 * @param string|null $add a render to record
 *
 * @return array
 */
function scopeRenders($add = null)
{
    static $renders = [];
    if (null !== $add) {
        $renders[] = $add;
    }
    return $renders;
}

/**
 * A task for host 1, starting on node 1 in group 1.
 *
 * @param array $tasktype the task type fields
 * @param array $image    extra image fields
 *
 * @return array
 */
function scopeTask(array $tasktype, array $image = [])
{
    return [
        'id' => 1,
        'name' => 'testhost',
        'task' => [
            'id' => 1,
            'typeID' => $tasktype['id'],
            'storagenodeID' => 1,
            'storagegroupID' => 1,
            'tasktype' => $tasktype,
            'image' => $image + [
                'id' => 1,
                'osID' => 50,
                'path' => 'testimage',
                'format' => 5,
                'imagetype' => 'mps',
                'partitiontype' => 'all',
            ],
        ],
    ];
}

$deploy = [
    'id' => 1,
    'imaging' => true,
    'initneeded' => true,
    'kernelArgs' => 'type=down',
];
$capture = [
    'id' => 2,
    'imaging' => true,
    'initneeded' => true,
    'capture' => true,
    'kernelArgs' => 'type=up',
];
$debug = [
    'id' => 3,
    'imaging' => false,
    'initneeded' => true,
    'debug' => true,
    'kernelArgs' => '',
];
$node = function ($id) {
    return [
        'id' => $id,
        'name' => 'Node' . $id,
        'ip' => '10.0.0.' . $id,
        'path' => '/images/',
        'isEnabled' => 1,
        'isMaster' => 0,
    ];
};
// Node 1 (10.0.0.1) is the harness default and the least-loaded pick. Nodes 2
// and 3 are the site nodes of 172.16.2.0/24 by address, with an empty
// explicit list: the automatic set is {2, 3}. Node 4 is on another site.
$siteNodes = [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6', 4 => '172.16.3.7'];
$scope = [
    ['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scope,
    'siteNodes' => $siteNodes,
    'remoteaddr' => '172.16.2.40',
    // Group 1 finds nodes 2, 3 and 4 eligible; the loads are equal.
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [2 => 0.5, 3 => 0.5],
];

$results = [];
$has = function ($out, $needle) {
    return false !== strpos($out, $needle);
};

// Equal loads: the first candidate, node 2 (ascending ids), wins.
$out = renderScope($base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
        && $has($out, '#harness-task-group 1'),
    'a load tie keeps the candidate order: the first site node is in storage= and the task'
];

$out = renderScope(['nodeLoads' => [2 => 0.9, 3 => 0.2]] + $base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'of two site nodes, the less-loaded one wins (the second)'
];

$out = renderScope(['nodeLoads' => [2 => 0.1, 3 => 0.8]] + $base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2'),
    'of two site nodes, the less-loaded one wins (the first)'
];

$out = renderScope(['nodeLoads' => [2 => 0.9, 3 => 0.2, 4 => 0.0]] + $base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/'),
    'a node on another site is not in the automatic set, however idle'
];

// Node 2 is offline or disabled: no group finds it eligible.
$out = renderScope(
    ['scopeEligible' => [1 => [3, 4]], 'nodeLoads' => [2 => 0.0, 3 => 0.9]]
    + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'a site node that is offline is no candidate: the other one is chosen'
];

// The explicit list names node 3 only: it beats the automatic set.
$out = renderScope(
    ['scopes' => [['storageNodeIDs' => [3]] + $scope[0]], 'nodeLoads' => [2 => 0.0, 3 => 0.9]]
    + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'an explicit list beats the automatic set'
];

// The explicit list names a node whose address is outside the scope.
$out = renderScope(
    ['scopes' => [['storageNodeIDs' => [4]] + $scope[0]]] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.4:/images/') && $has($out, '#harness-task-node 4'),
    'an explicit node is used whatever its address'
];

// Node 2's name does not resolve (.invalid never does): only node 3 is
// inside the network, even though node 2 is idle.
$out = renderScope(
    ['siteNodes' => [2 => 'no-such-host.invalid'] + $siteNodes, 'nodeLoads' => [2 => 0.0, 3 => 0.9]]
    + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'a node whose name does not resolve is not in the automatic set'
];

// Node 2's name is `localhost`, which the real resolver answers with
// 127.0.0.1: the scope 127.0.0.0/8 holds it, and the client 127.0.0.5 is in
// that scope. The other nodes are outside it, so only a resolved address can
// put node 2 in the set.
$out = renderScope(
    [
        'scopes' => [['network' => '127.0.0.0', 'prefix' => 8, 'family' => 'v4', 'storageNodeIDs' => []]],
        'siteNodes' => [1 => '10.0.0.1', 2 => 'localhost'],
        'remoteaddr' => '127.0.0.5',
        'scopeEligible' => [1 => [2]],
    ] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2'),
    'a site node whose name resolves to an address inside the scope is in the automatic set'
];

// An explicit list is the set as it stands: no node hostname is read, so none
// is resolved. The automatic set reads the nodes twice, with and without the
// extra addresses, and NetworkScopes::addressesByNode() keeps each name.
$out = renderScope(
    ['scopes' => [['storageNodeIDs' => [3]] + $scope[0]]] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, '#harness-node-reads 0'),
    'a scope with an explicit list resolves no hostname'
];
$out = renderScope($base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, '#harness-node-reads 2'),
    'a scope with no explicit list reads the node addresses, with and without the extra ones'
];

// A scope that names a storage group (#2960) takes the group's enabled nodes,
// read with the row: node 3 only, though node 2 is idle and inside the
// network. No node hostname is read, so none is resolved.
$out = renderScope(
    [
        'scopes' => [['storageGroupID' => 7, 'storageGroupNodeIDs' => [3]] + $scope[0]],
        'nodeLoads' => [2 => 0.0, 3 => 0.9],
    ] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3')
        && $has($out, '#harness-node-reads 0'),
    'a group scope deploys from its group node, with no hostname resolved (*)'
];

// Node 2 is eligible only in group 2, which is the image's second group.
$secondary = $base + ['host' => scopeTask($deploy, ['storagegroups' => [1, 2]])];
$secondary['scopeEligible'] = [2 => [2]];
$out = renderScope($secondary);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2')
        && $has($out, '#harness-task-group 2'),
    'a site node eligible only in a secondary group is chosen, and its group is the task group'
];

// Each group has a site node; the lower load wins across groups.
$across = $base + ['host' => scopeTask($deploy, ['storagegroups' => [1, 2]])];
$across['scopeEligible'] = [1 => [2], 2 => [3]];
$across['nodeLoads'] = [2 => 0.7, 3 => 0.1];
$out = renderScope($across);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-group 2'),
    'the lowest load wins across groups, and its group is the task group'
];

// The image lists the primary group in a later position: it is still asked
// first, and wins a tie when both groups find the node eligible.
$both = $base + ['host' => scopeTask($deploy, ['storagegroups' => [2, 1]])];
$both['scopeEligible'] = [1 => [2], 2 => [2]];
$out = renderScope($both);
$results[] = [
    $has($out, '#harness-task-group 1'),
    'the primary group is asked before the others'
];

// No group finds a site node eligible: the getter's node.
$none = $base + ['host' => scopeTask($deploy, ['storagegroups' => [1, 2]])];
$none['scopeEligible'] = [];
$out = renderScope($none);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1')
        && $has($out, '#harness-task-group 1'),
    'no eligible site node falls back to the least-loaded node'
];

// A scope with an empty set (no node inside it, no list).
$out = renderScope(
    ['siteNodes' => [1 => '10.0.0.1']] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'a scope with an empty set gets the least-loaded node'
];

// The client address is in no scope.
$out = renderScope(
    ['remoteaddr' => '192.168.9.9'] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'a client outside every scope gets the least-loaded node'
];

// No scopes at all.
$out = renderScope(
    ['scopes' => []] + $base + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/'),
    'no scopes: the least-loaded node'
];

// A request with no address (an empty REMOTE_ADDR) holds in no scope.
$out = renderScope(['remoteaddr' => ''] + $base + ['host' => scopeTask($deploy)]);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'a request with no address gets the least-loaded node'
];

// A plugin sets node 3 in the hook events: it beats the site choice (node 2).
$hook = $base + [
    'host' => scopeTask($deploy),
    'nodeLoads' => [2 => 0.0, 3 => 0.9],
    'hookMutations' => [
        'BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 3]],
    ],
];
$out = renderScope($hook);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'a node a plugin sets in the first hook wins over the scope'
];

// The plugin sets its node in the first hook only: the scope still must not
// replace it.
$out = renderScope(
    $hook + ['hookFirstOnly' => ['BOOT_TASK_NEW_SETTINGS']]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'a node set in the first hook only still wins over the scope'
];

// That plugin node is full: the overflow step still moves it.
$out = renderScope($hook + ['overflowTo' => 1]);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/')
        && $has($out, '#harness-overflow-asked [3]'),
    'a full plugin node is still moved by the overflow step'
];

// The storage pool of the image is off on the idler site node (#4172).
$out = renderScope(
    $base + ['host' => scopeTask($deploy), 'nodeLoads' => [2 => 0.0, 3 => 0.9], 'storagePoolRoots' => [2 => null]]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3'),
    'a site node whose storage pool is off is no candidate'
];
$out = renderScope(
    $base + ['host' => scopeTask($deploy), 'storagePoolRoots' => [2 => null, 3 => null]]
);
$results[] = [
    !$has($out, 'storage=10.0.0.2:') && !$has($out, 'storage=10.0.0.3:') && $has($out, 'storage=10.0.0.'),
    'with the storage pool off on each site node the pick of the group is used'
];
// A plugin node keeps its place, and the boot refuses it.
$out = renderScope($hook + ['storagePoolRoots' => [3 => null]]);
$results[] = [
    !$has($out, 'storage=10.0.0.') && $has($out, 'Assigned storage path is unavailable'),
    'a node that a plugin sets is not replaced when its storage pool is off'
];
// A location with no node of its own gives the pick of its group.
$out = renderScope($hook + ['storagePoolRoots' => [3 => null], 'groupPicks' => [3]]);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'a node that a pick without the image gave is picked again when its storage pool is off'
];

// Every site node is full: the chosen one stays, and the overflow step is
// not asked, so the client waits at check-in instead of crossing the WAN.
$out = renderScope(
    $base + ['host' => scopeTask($deploy), 'overflowTo' => 4, 'nodeLoads' => [2 => 1.0, 3 => 1.2]]
);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/')
        && $has($out, '#harness-task-node 2')
        && $has($out, '#harness-overflow-asked []'),
    'a full site node is not moved out of the set'
];

// A node picked by the getter is still moved when it is full.
$out = renderScope(
    ['remoteaddr' => '192.168.9.9'] + $base
    + ['host' => scopeTask($deploy), 'overflowTo' => 3]
);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/')
        && $has($out, '#harness-overflow-asked [1]'),
    'a full getter node is still moved by the overflow step'
];

// A capture writes to the master, scope or not.
$out = renderScope($base + ['host' => scopeTask($capture)]);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'a capture ignores the site nodes'
];

// A debug boot is not an imaging task.
$out = renderScope($base + ['host' => scopeTask($debug)]);
$results[] = [
    !$has($out, 'storage=10.0.0.2:') && $has($out, '#harness-task-node 1'),
    'a debug boot ignores the site nodes'
];

// A multicast task streams from the master, scope or not. In getTasking()
// the master getter already keeps it off the site nodes; the shared gate's
// multicast arm is pinned in tests/hostinfo-scope-node.test.php, where no
// getter guard stands in front of it.
$multicast = [
    'id' => 8,
    'imaging' => true,
    'initneeded' => true,
    'multicast' => true,
    'kernelArgs' => 'type=down mc=yes',
];
$out = renderScope(
    $base + [
        'host' => scopeTask($multicast),
        'mcastAssoc' => [[
            'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1,
            'port' => 53000, 'maxwait' => 7, 'family' => 0,
        ]],
    ]
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/')
        && !$has($out, 'storage=10.0.0.2:')
        && $has($out, '#harness-task-node 1'),
    'a multicast task ignores the site nodes'
];

// A wipe and an inventory boot image nothing: they keep today's node.
$wipe = [
    'id' => 18, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => '',
];
$out = renderScope($base + ['host' => scopeTask($wipe)]);
$results[] = [
    !$has($out, 'storage=10.0.0.2:') && $has($out, '#harness-task-node 1'),
    'a wipe boot ignores the site nodes'
];
$inventory = [
    'id' => 10, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => '',
];
$out = renderScope($base + ['host' => scopeTask($inventory)]);
$results[] = [
    !$has($out, 'storage=10.0.0.2:') && $has($out, '#harness-task-node 1'),
    'an inventory boot ignores the site nodes'
];

// falseTasking(): a pending host's Deploy Image, and the boot-PIN deploy.
$image = [
    'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
    'imagetype' => 'mps', 'partitiontype' => 'all', 'compress' => '3',
];
$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => $scope,
    'siteNodes' => $siteNodes,
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [2 => 0.9, 3 => 0.2],
    'falseTasking' => $image,
];
$out = renderScope($false);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/'),
    'falseTasking: a unicast deploy takes the least-loaded site node'
];
$out = renderScope(
    ['falseTasking' => $image + ['storagegroups' => [1, 2]],
     'scopeEligible' => [2 => [2]]] + $false
);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/'),
    'falseTasking: a site node eligible only in a secondary group is chosen'
];
$out = renderScope(['scopeEligible' => []] + $false);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/'),
    'falseTasking: no eligible site node falls back'
];
$out = renderScope(['remoteaddr' => '192.168.9.9'] + $false);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/'),
    'falseTasking: a client outside every scope gets the least-loaded node'
];
$out = renderScope(
    $false + ['falseTaskingSession' => ['id' => 1, 'port' => 53000, 'family' => 0]]
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/')
        && !$has($out, 'storage=10.0.0.3:'),
    'falseTasking: a multicast join ignores the site nodes'
];

// #4182: node 5 is a NAS outside the network. Only its extra address puts it
// in the scope, for a unicast deploy and a capture. The master of group 1 is
// node 1, so a task that does not choose the NAS stays on node 1.
$nas = function (array $fields = []) use ($node) {
    return $fields + ['ip' => '10.0.1.5', 'isMaster' => 1, 'storagegroupID' => 1] + $node(5);
};
$extra = [
    'extraStorageNodes' => [$nas()],
    'siteNodes' => [1 => '10.0.0.1', 5 => '10.0.1.5'],
    'siteNodeExtra' => [5 => ['172.16.2.55']],
    'scopeEligible' => [1 => [5]],
    'nodeLoads' => [5 => 0.5],
] + $base;
$onNas = function ($out, $dir = '') use ($has) {
    return $has($out, "storage=172.16.2.55:/images/$dir") && $has($out, '#harness-task-node 5');
};
$onMain = function ($out, $dir = '') use ($has) {
    return $has($out, "storage=10.0.0.1:/images/$dir") && $has($out, '#harness-task-node 1');
};
// captureSiteMaster() reads the groups of the image.
$captureHost = scopeTask($capture, ['storagegroups' => [1]]);
$results[] = [
    $onNas(renderScope($extra + ['host' => scopeTask($deploy)])),
    'a node with only an extra address in the scope is chosen for a unicast deploy, at that address'
];
$results[] = [
    $onNas(renderScope($extra + ['host' => $captureHost]), 'dev/'),
    'a node with only an extra address in the scope is chosen for a capture, at that address'
];
$results[] = [
    $onMain(renderScope(['siteNodeExtra' => []] + $extra + ['host' => scopeTask($deploy)])),
    'without the extra address the deploy stays on the least-loaded node'
];
$results[] = [
    $onMain(renderScope(
        ['scopes' => [['storageNodeIDs' => [1]] + $scope[0]], 'scopeEligible' => [1 => [1, 5]]]
        + $extra + ['host' => scopeTask($deploy)]
    )),
    'a scope with chosen nodes does not take the node with the extra address'
];
$out = renderScope(['falseTasking' => $image] + $extra);
$results[] = [
    $has($out, 'storage=172.16.2.55:/images/'),
    'falseTasking: a unicast deploy takes the node with the extra address'
];
$out = renderScope(
    ['falseTasking' => $image, 'falseTaskingSession' => ['id' => 1, 'port' => 53000, 'family' => 0]] + $extra
);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && !$has($out, '172.16.2.55'),
    'falseTasking: a multicast join does not count the extra address'
];
// A child is ready for node 5, so the client moves if the scope finds the node.
$session = [
    'host' => scopeTask($multicast),
    'mcastAssoc' => [[
        'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1,
        'port' => 53000, 'maxwait' => 7, 'family' => 0,
    ]],
    'mcChild' => ['id' => 77, 'port' => 53100, 'parentID' => 1, 'nodeID' => 5],
    'printSiteChild' => true,
] + $extra;
$out = renderScope($session);
$results[] = [
    $onMain($out) && $has($out, '#harness-child-calls []'),
    'a multicast client stays in its session: the extra address makes no site child'
];
$out = renderScope(['siteNodes' => [5 => '172.16.2.5'] + $extra['siteNodes']] + $session);
$results[] = [
    !$has($out, '#harness-child-calls []'),
    'control: the primary address in the scope asks for a site child'
];

// HTTPS uses the primary address, so a node that can serve HTTPS is not chosen.
// serveHttps is 1 by default, and a NAS has no pin, so it is chosen (#4193).
$pin = str_repeat('A', 43) . '=';
$pinned = ['serveHttps' => 1, 'tlsPin' => $pin];
$here = ['serveHttps' => 1, 'ip' => '127.0.0.1'];
$hereNodes = ['siteNodes' => [5 => '127.0.0.1'] + $extra['siteNodes']];
$onNode = ['storageNodeInstall' => true];
foreach ([
    ['a deploy, serveHttps and no pin', scopeTask($deploy), ['serveHttps' => 1], '', true],
    ['a deploy, serveHttps and a pin', scopeTask($deploy), $pinned, '', false],
    ['a deploy and acceptUpload', scopeTask($deploy), ['acceptUpload' => 1], '', true],
    ['a capture, serveHttps and no pin', $captureHost, ['serveHttps' => 1], 'dev/', true],
    ['a capture, serveHttps, acceptUpload and no pin', $captureHost, ['serveHttps' => 1, 'acceptUpload' => 1], 'dev/', true],
    ['a capture, serveHttps and a pin', $captureHost, $pinned, 'dev/', false],
    ['a capture and acceptUpload', $captureHost, ['acceptUpload' => 1], 'dev/', true],
    ['a deploy and the node of this server', scopeTask($deploy), $here, '', false, $hereNodes],
    ['a capture and the node of this server', $captureHost, $here, 'dev/', false, $hereNodes],
    ['a deploy from a storage node menu', scopeTask($deploy), ['serveHttps' => 1], '', false, $onNode],
    ['a capture from a storage node menu', $captureHost, ['serveHttps' => 1], 'dev/', false, $onNode],
    ['a storage node menu and no serveHttps', scopeTask($deploy), [], '', true, $onNode],
] as $case) {
    list($what, $host, $fields, $dir, $chosen, $scenario) = $case + [5 => []];
    $out = renderScope(['extraStorageNodes' => [$nas($fields)]] + $scenario + $extra + ['host' => $host]);
    $results[] = [
        $chosen ? $onNas($out, $dir) : $onMain($out, $dir),
        "$what: the node with the extra address is " . ($chosen ? 'chosen' : 'not chosen')
    ];
}
$out = renderScope(
    [
        'extraStorageNodes' => [$nas(['ip' => '172.16.2.5'] + $pinned)],
        'siteNodes' => [1 => '10.0.0.1', 5 => '172.16.2.5'],
    ] + $extra + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, 'storage=172.16.2.5:/images/') && $has($out, '#harness-task-node 5'),
    'a node that serves HTTPS and is inside by its primary address is chosen as before'
];
$out = renderScope(
    [
        'extraStorageNodes' => [$nas($pinned), $node(2)],
        'siteNodes' => [2 => '172.16.2.2'] + $extra['siteNodes'],
        'scopeEligible' => [1 => [2, 5]],
        'nodeLoads' => [2 => 0.9, 5 => 0.0],
    ] + $extra + ['host' => scopeTask($deploy)]
);
$results[] = [
    $has($out, '#harness-task-node 2'),
    'a dropped node leaves the other site node of the scope'
];
// A scope that names its nodes has no node by an extra address alone: no node
// address is read, so no name is looked up, and the pin drops no node.
foreach ([
    'chosen nodes' => ['storageNodeIDs' => [5]],
    'a storage group' => ['storageGroupID' => 7, 'storageGroupNodeIDs' => [5]],
] as $what => $source) {
    $out = renderScope(
        ['scopes' => [$source + $scope[0]], 'extraStorageNodes' => [$nas($pinned)]]
        + $extra + ['host' => scopeTask($deploy)]
    );
    $results[] = [
        $has($out, '#harness-task-node 5') && $has($out, '#harness-node-reads 0'),
        "a scope with $what keeps a node that can serve HTTPS, and reads no node address"
    ];
}
// A WIM task boots WinPE from a node that serves HTTPS. Node 1 does and the
// NAS does not, so choosing the NAS would refuse the boot.
$wim = [
    'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
    'httpproto' => 'https',
    'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
    'storageNodeIp' => '192.0.2.7',
    'storageNodeFields' => [
        'tlsPin' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'serveHttps' => 1,
        'acceptUpload' => 1, 'ftppath' => '/images', 'webroot' => 'fog',
    ],
    'winpeMedia' => [5 => ['pe-wim', true, true]],
];
foreach (['deploy' => [$deploy, ['verifiedNodes' => [1, 5]]], 'capture' => [$capture, []]] as $what => list($type, $more)) {
    $host = scopeTask($type, ['engine' => 'wim', 'isEnabled' => 1, 'storagegroups' => [1]]);
    $host['task']['hostID'] = 1;
    $out = renderScope($wim + $more + $extra + ['host' => $host]);
    $results[] = [
        $has($out, '/ipxe/wimboot') && $has($out, '#harness-task-node 1'),
        "a WIM $what does not count the extra address"
    ];
}

$failed = 0;
$firstFail = null;
foreach ($results as $i => [$ok, $what]) {
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $what);
    if (!$ok && null === $firstFail) {
        $firstFail = $i;
    }
    $failed += $ok ? 0 : 1;
}
if ($failed) {
    // Each case has one render, in order. If the counts differ, the
    // pairing is unknown, so print the last render instead.
    $renders = scopeRenders();
    $paired = count($renders) === count($results);
    echo $paired ? "--- first failing render ---\n" : "--- last render ---\n";
    echo $paired ? $renders[$firstFail] : end($renders);
}
exit($failed ? 1 : 0);
