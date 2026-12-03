<?php
/**
 * service/hostinfo.php gives a registration-made task its scope node.
 *
 * A task that registration made never went through getTasking(), so the boot
 * menu chose no node for it. A scoped client that registers and deploys at
 * once must still image from the node its network scope names, and the task
 * must record that node, so check-in counts the node FOS mounts.
 *
 * Each case renders a scenario through the boot menu harness, which runs
 * hostinfo.php's own node block (cut out by its anchors), with the task reset
 * to the node and group it was created with (hostinfoTaskNode):
 *
 *   - a unicast deploy takes the scope node, and the task records it;
 *   - a capture, a multicast task and a wipe task are unaffected;
 *   - a node a plugin sets in the hook wins over the scope;
 *   - taskinfo=1 (a boot from the boot menu) keeps the recorded node;
 *   - a client in no scope keeps today's fallback.
 *
 * Requires no database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new \FogChecks();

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
// Node 1 is the harness default and the load-based pick. The scope's site
// nodes are 2 and 3 (their addresses are inside 172.16.2.0/24), with equal
// loads, so node 2 wins the tie.
$extra = [
    'extraStorageNodes' => [$node(2), $node(3)],
    'scopes' => [['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []]],
    'siteNodes' => [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6'],
    'nodeLoads' => [2 => 0.5, 3 => 0.5],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3]],
    'printTaskNode' => true,
    'hostinfoTaskNode' => [1, 1],
];

/**
 * The reply's storage field and the node and group the task records.
 *
 * @param array $taskType the task type
 * @param array $extra    scenario keys added
 * @param array $task     task fields added
 *
 * @return array [storage, task node, task group]
 */
function scopeReply(array $taskType, array $extra, array $task = [])
{
    list(, $fields, $out) = renderParity(parityScenario($taskType, [], $task, $extra));
    $node = preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?';
    $group = preg_match('/^#harness-task-group (\S+)$/m', $out, $g) ? $g[1] : '?';
    return [(string)($fields['storage'] ?? '(absent)'), $node, $group];
}

list($storage, $node2, $group) = scopeReply(PARITY_DEPLOY, $extra);
$t->check(
    'a registration-made deploy mounts the scope node',
    '10.0.0.2:/images/' === $storage
);
$t->check(
    'the task records the scope node and its group',
    '2' === $node2 && '1' === $group
);

// The less-loaded site node wins, and the task records it.
list($storage, $node2, $group) = scopeReply(
    PARITY_DEPLOY,
    ['nodeLoads' => [2 => 0.9, 3 => 0.1]] + $extra
);
$t->check(
    'a registration-made deploy mounts the less-loaded site node, and the task records it',
    '10.0.0.3:/images/' === $storage && '3' === $node2 && '1' === $group
);

// The site node 2 is offline: only node 3 is a candidate.
list($storage, $node2) = scopeReply(
    PARITY_DEPLOY,
    ['scopeEligible' => [1 => [3]], 'nodeLoads' => [2 => 0.0, 3 => 0.9]] + $extra
);
$t->check(
    'a site node that is not eligible is no candidate',
    '10.0.0.3:/images/' === $storage && '3' === $node2
);

// The scope node is eligible only in group 2, a secondary group of the image.
$secondary = ['scopeEligible' => [2 => [2]]] + $extra;
list($storage, $node2, $group) = scopeReply(
    PARITY_DEPLOY,
    $secondary,
    ['image' => parityImage(['storagegroups' => [1, 2]])]
);
$t->check(
    'a scope node eligible only in a secondary group is mounted',
    '10.0.0.2:/images/' === $storage
);
$t->check(
    'the task records that node and the secondary group',
    '2' === $node2 && '2' === $group
);

list($storage, $recorded) = scopeReply(PARITY_CAPTURE, $extra);
$t->check(
    'a capture ignores the scope node',
    '10.0.0.1:/images/dev/' === $storage && '1' === $recorded
);

// hostinfo.php has no getter guard in front of the shared gate, so these two
// cases are what pins its multicast and non-imaging arms.
list($storage, $recorded) = scopeReply(
    PARITY_MULTICAST,
    $extra + [
        'mcastAssoc' => [[
            'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1,
            'port' => 53000, 'maxwait' => 7,
        ]],
    ],
    ['imageID' => 1]
);
$t->check(
    'a multicast task ignores the scope node',
    '10.0.0.2:/images/' !== $storage && '1' === $recorded
);

list($storage, $recorded) = scopeReply(PARITY_WIPE, $extra);
$t->check(
    'a wipe task ignores the scope node',
    '10.0.0.2:/images/' !== $storage && '1' === $recorded
);

$plugin = $extra + [
    'hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 3]]],
];
list($storage, $recorded) = scopeReply(PARITY_DEPLOY, $plugin);
$t->check(
    'a node a plugin sets in the hook wins over the scope',
    '10.0.0.3:/images/' === $storage && '1' === $recorded
);

list($storage, $recorded) = scopeReply(PARITY_DEPLOY, $extra + ['hostinfoTaskinfo' => true]);
$t->check(
    'taskinfo=1 keeps the node the boot menu recorded',
    '10.0.0.1:/images/' === $storage && '1' === $recorded
);

list($storage, $recorded) = scopeReply(PARITY_DEPLOY, ['remoteaddr' => '192.168.9.9'] + $extra);
$t->check(
    'a client in no scope keeps the fallback',
    '10.0.0.1:/images/' === $storage && '1' === $recorded
);

$t->finish();
