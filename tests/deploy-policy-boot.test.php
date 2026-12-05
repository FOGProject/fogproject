<?php
/**
 * The boot menu hands FOS a node only after the deploy policy (#2429).
 *
 * The rule is tests/deploy-policy.test.php's. This renders the real
 * IpxeBootMenu through the boot menu harness. DeployPolicy is the REAL class:
 * its mode is the IMAGEVERIFYDEPLOYPOLICY setting, its one data source (the
 * verification query) is the harness's VerifyDb, and the refusals asserted here
 * are its own messages. StorageGroup is a stub that records what the menu asks
 * of it. A scenario with `verifiedNodes` is in Require Verified; any other is
 * Off. The test pins the wiring:
 *
 *  1. getTasking() asks for a unicast deploy's node with the image id, and
 *     hands the FINAL node to the hand-off check: the overflow node, not the
 *     node it replaced. The overflow step is given the image id too.
 *  2. A refusal renders the reason and no kernel line, so FOS never mounts
 *     the node.
 *  3. A multicast task is checked as the session's master; a capture and a
 *     task that images nothing are not checked at all.
 *  4. falseTasking() (a pending host, a boot PIN, a session join) asks with
 *     the image id, checks the node before the boot token is issued, and
 *     issues none on a refusal.
 *  5. A multicast JOIN through falseTasking() streams from the master of the
 *     session's own group, as getTasking() does for a host with a task. It
 *     used to take the optimal node of the image's group: FOS reads the image
 *     files from storage= and takes the rendezvous address from storageip=
 *     (funcs.sh writeImage()), while the sender runs on that group's master.
 *
 * Usage: php tests/deploy-policy-boot.test.php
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

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function renderPolicy(array $scenario)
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
    return null === $out ? '' : (string)$out;
}

/**
 * A line the harness printed, as decoded JSON.
 *
 * @param string $out  the render
 * @param string $name the line's tag, without the '#harness-'
 *
 * @return mixed
 */
function harnessLine($out, $name)
{
    if (1 !== preg_match('/^#harness-' . preg_quote($name, '/') . ' (.*)$/m', $out, $m)) {
        return '(absent)';
    }
    return json_decode($m[1], true);
}

/**
 * A task for host 1, starting on node 1 in group 1.
 *
 * @param array $tasktype the task type fields
 *
 * @return array
 */
function policyTask(array $tasktype)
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
            'image' => [
                'id' => 7,
                'name' => 'win11',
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
    'id' => 1, 'imaging' => true, 'initneeded' => true, 'kernelArgs' => 'type=down',
];
$capture = [
    'id' => 2, 'imaging' => true, 'initneeded' => true, 'capture' => true,
    'kernelArgs' => 'type=up',
];
$multicast = [
    'id' => 8, 'imaging' => true, 'initneeded' => true, 'multicast' => true,
    'kernelArgs' => 'type=down mc=yes',
];
$wipe = [
    'id' => 18, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => '',
];
$node = function ($id) {
    return [
        'id' => $id, 'name' => 'Node' . $id, 'ip' => '10.0.0.' . $id,
        'path' => '/images/', 'isEnabled' => 1, 'isMaster' => 0,
    ];
};
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'printPolicy' => true,
    'extraStorageNodes' => [$node(2)],
];
$mcAssoc = [[
    'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 7,
    'port' => 53000, 'maxwait' => 7, 'family' => 0,
]];
$has = function ($out, $needle) {
    return false !== strpos($out, $needle);
};
$results = [];

// 1. A unicast deploy.
$out = renderPolicy($base + ['host' => policyTask($deploy)]);
$results[] = [
    ['optimal:7@group1'] === harnessLine($out, 'picked'),
    'getTasking(): the unicast pick is asked with the image id'
];
$results[] = [
    [] === harnessLine($out, 'checked') && $has($out, 'storage=10.0.0.1:/images/'),
    'getTasking(): policy Off asks the verification table nothing and renders the node'
];
$out = renderPolicy($base + ['verifiedNodes' => [1], 'host' => policyTask($deploy)]);
$results[] = [
    [[1]] === harnessLine($out, 'checked') && $has($out, 'storage=10.0.0.1:/images/')
        && !$has($out, 'echo Image'),
    'getTasking(): the node in storage= is the node the hand-off check saw'
];
$out = renderPolicy($base + ['overflowTo' => 2, 'verifiedNodes' => [2], 'host' => policyTask($deploy)]);
$results[] = [
    7 === harnessLine($out, 'overflow-image'),
    'getTasking(): the overflow step is given the image id'
];
$results[] = [
    [[2]] === harnessLine($out, 'checked')
        && $has($out, 'storage=10.0.0.2:/images/'),
    'getTasking(): the hand-off check sees the overflow node, the one FOS mounts'
];

// 2. A refusal, with the real policy's message: node 1 has no verified copy.
$out = renderPolicy($base + ['verifiedNodes' => [], 'host' => policyTask($deploy)]);
$results[] = [
    $has($out, 'echo Image win11 on node DefaultMember is not verified (Not Verified); the deploy is refused (policy Require Verified)')
        && !$has($out, 'storage=')
        && !$has($out, 'imgid='),
    'getTasking(): a refusal shows the reason and renders no kernel line'
];

// 3. Multicast, capture and a task that images nothing.
$out = renderPolicy($base + ['verifiedNodes' => [1], 'host' => policyTask($multicast), 'mcastAssoc' => $mcAssoc]);
$results[] = [
    [[1]] === harnessLine($out, 'checked')
        && ['master@group1'] === harnessLine($out, 'picked')
        && !$has($out, 'echo Image'),
    'getTasking(): a multicast task checks the master and picks no optimal node'
];
$out = renderPolicy(
    $base + [
        'verifiedNodes' => [],
        'imagesById' => [7 => ['name' => 'win11']],
        'host' => policyTask($multicast),
        'mcastAssoc' => $mcAssoc,
    ]
);
$results[] = [
    $has($out, 'echo Image win11 on master node DefaultMember is not verified (Not Verified); the multicast session is refused (policy Require Verified)')
        && !$has($out, 'storage='),
    'getTasking(): a multicast session whose master is refused renders the master message and no kernel line'
];
$out = renderPolicy($base + ['verifiedNodes' => [], 'host' => policyTask($capture)]);
$results[] = [
    [] === harnessLine($out, 'checked') && ['master@group1'] === harnessLine($out, 'picked')
        && !$has($out, 'echo Image'),
    'getTasking(): a capture is not checked'
];
$out = renderPolicy($base + ['verifiedNodes' => [], 'host' => policyTask($wipe)]);
$results[] = [
    [] === harnessLine($out, 'checked') && !$has($out, 'echo Image'),
    'getTasking(): a task that images nothing is not checked'
];

// 4. falseTasking(): a pending host or a boot PIN.
$image = [
    'id' => 7, 'name' => 'win11', 'osID' => 50, 'path' => 'testimage', 'format' => 5,
    'imagetype' => 'mps', 'partitiontype' => 'all', 'compress' => '3',
];
$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'printPolicy' => true,
    'falseTasking' => $image,
];
$out = renderPolicy($false + ['verifiedNodes' => [1]]);
$results[] = [
    ['optimal:7@group1'] === harnessLine($out, 'picked')
        && [[1]] === harnessLine($out, 'checked'),
    'falseTasking(): a unicast deploy is picked with the image id and checked'
];
$out = renderPolicy($false + ['verifiedNodes' => []]);
$results[] = [
    // The menu's own scaffold carries storage= (see lib/bootmenu-render.php),
    // so the kernel line of a deploy is told by imgid= and fogtoken=.
    $has($out, 'echo Image win11 on node DefaultMember is not verified (Not Verified); the deploy is refused (policy Require Verified)')
        && !$has($out, 'imgid=')
        && !$has($out, 'fogtoken='),
    'falseTasking(): a refusal shows the reason and renders no deploy kernel line'
];
$results[] = [
    $has($out, '#boottoken []'),
    'falseTasking(): a refusal issues no boot token'
];
$out = renderPolicy($false + ['verifiedNodes' => [1]]);
$results[] = [
    $has($out, '#boottoken [{') && $has($out, 'imgid=7'),
    'falseTasking(): without a refusal the same scenario issues a token and a deploy line'
];

// 5. A multicast join.
$join = ['id' => 1, 'port' => 53000, 'family' => 0];
$out = renderPolicy($false + ['falseTaskingSession' => $join, 'verifiedNodes' => [1]]);
$results[] = [
    ['master@group1'] === harnessLine($out, 'picked')
        && [[1]] === harnessLine($out, 'checked'),
    'falseTasking(): a join takes the master, not the optimal node, and checks it'
];
$out = renderPolicy($false + ['falseTaskingSession' => $join, 'verifiedNodes' => []]);
$results[] = [
    $has($out, 'echo Image win11 on master node DefaultMember is not verified (Not Verified); the multicast session is refused (policy Require Verified)'),
    'falseTasking(): a join whose master is unverified is refused with the master message'
];
$out = renderPolicy($false + ['falseTaskingSession' => $join + ['storagegroupID' => 2]]);
$results[] = [
    ['master@group2'] === harnessLine($out, 'picked'),
    'falseTasking(): a join takes the master of the session\'s own group'
];

// 6. Site nodes (BootMenuBase::scopeNode): under Require Verified the filter
// takes the unverified ones out of the candidates, so the least-loaded VERIFIED
// site node is chosen, and the idle unverified one is not. Nodes 2 and 3 are
// the site nodes of the client's network; node 2 is the idler.
$scopeBase = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'printTaskNode' => true,
    'printPolicy' => true,
    'extraStorageNodes' => [$node(2), $node(3), $node(4)],
    'scopes' => [
        ['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
    ],
    'siteNodes' => [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6', 4 => '172.16.3.7'],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3, 4]],
    'nodeLoads' => [2 => 0.1, 3 => 0.8],
    'host' => policyTask($deploy),
];
$out = renderPolicy($scopeBase);
$results[] = [
    $has($out, 'storage=10.0.0.2:/images/') && $has($out, '#harness-task-node 2'),
    'scope, not Require Verified: the idler site node 2 is chosen'
];
$out = renderPolicy($scopeBase + ['verifiedNodes' => [1, 3]]);
$results[] = [
    $has($out, 'storage=10.0.0.3:/images/') && $has($out, '#harness-task-node 3')
        && !$has($out, 'echo Image'),
    'scope, Require Verified: the unverified idle site node 2 is filtered out and the verified node 3 is chosen'
];
$out = renderPolicy($scopeBase + ['verifiedNodes' => [1]]);
$results[] = [
    $has($out, 'storage=10.0.0.1:/images/') && $has($out, '#harness-task-node 1'),
    'scope, Require Verified: with no verified site node the group\'s own verified node 1 is used'
];
$out = renderPolicy($scopeBase + ['verifiedNodes' => []]);
$results[] = [
    $has($out, 'echo Image win11 on node DefaultMember is not verified (Not Verified); the deploy is refused (policy Require Verified)')
        && !$has($out, 'imgid='),
    'scope, Require Verified: no verified node anywhere renders the refusal and no kernel line'
];

$failed = 0;
foreach ($results as [$ok, $what]) {
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
}
exit($failed ? 1 : 0);
