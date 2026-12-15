<?php
/**
 * The Location plugin keeps precedence over a site child (#2892, S6).
 *
 * A host in a Location gets the node the plugin picks. The site child rule
 * never overrides that: a multicast client whose first BOOT_TASK_NEW_SETTINGS
 * hook sets a StorageNode keeps the session and the node the plugin chose, in
 * every shape the plugin uses, and no child is asked for or made. The same
 * session with no plugin and a client in a scope does split, so the test
 * can tell "no child because Location won" from "no child at all".
 *
 * The daemon half (a node Location promoted lists sessions with no node as
 * today) is tests/multicast-site-claim.test.php.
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
$assoc = [
    'id' => 1, 'taskID' => 1, 'msID' => 5, 'image' => 1,
    'port' => 53000, 'maxwait' => 7, 'storagegroupID' => 1,
];
$base = [
    'extraStorageNodes' => [$node(2), $node(3)],
    'scopes' => [['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []]],
    'siteNodes' => [1 => '10.0.0.1', 2 => '172.16.2.5', 3 => '172.16.2.6'],
    'nodeLoads' => [2 => 0.5, 3 => 0.5],
    'remoteaddr' => '172.16.2.40',
    'scopeEligible' => [1 => [2, 3]],
    'printTaskNode' => true,
    'printSiteChild' => true,
    'settings' => ['FOG_MULTICAST_RENDEZVOUS' => '239.255.1.2'],
    'mcChild' => ['id' => 77, 'port' => 53100],
    'mcastAssoc' => [$assoc],
];

/**
 * Renders one scenario and reads what the boot menu did.
 *
 * @param array $extra scenario keys
 *
 * @return array kernel variables, task node, childFor calls, moves
 */
function locationBoot(array $extra)
{
    list($kernel, , $out) = renderParity(
        parityScenario(PARITY_MULTICAST, [], ['imageID' => 1], $extra)
    );
    return [
        kernelVars($kernel),
        preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?',
        preg_match('/^#harness-child-calls (.*)$/m', $out, $c) ? json_decode($c[1], true) : null,
        preg_match('/^#harness-moves (.*)$/m', $out, $v) ? json_decode($v[1], true) : null,
    ];
}

// The anchor: no plugin, a scoped client. It splits.
list($vars, $recorded, $calls) = locationBoot($base);
$t->check(
    'with no plugin the scoped client gets a child (the test can see a split)',
    1 === count($calls) && '2' === $recorded && '53100' === ($vars['port'] ?? '')
);

// Location picks the master (node 1) in both hooks.
list($vars, $recorded, $calls, $moves) = locationBoot(
    ['hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 1]]]] + $base
);
$t->check(
    'Location picks node 1: node 1, the parent\'s port, the rendezvous, no child',
    '1' === $recorded
    && '10.0.0.1:/images/' === ($vars['storage'] ?? '')
    && '53000' === ($vars['port'] ?? '')
    && '239.255.1.2' === ($vars['mcastrdv'] ?? '')
    && [] === $calls && [] === $moves
);

// Location picks a node that is itself one of the scope's site nodes (3).
list($vars, $recorded, $calls, $moves) = locationBoot(
    ['hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 3]]]] + $base
);
$t->check(
    'Location picks a node that is also a site node (3): node 3 stays, no child is asked for',
    '3' === $recorded && [] === $calls && [] === $moves
);

// Location sets the node in the first hook only (the shape that sets it, then
// leaves the second call alone).
list($vars, $recorded, $calls, $moves) = locationBoot(
    [
        'hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 1]]],
        'hookFirstOnly' => ['BOOT_TASK_NEW_SETTINGS'],
    ] + $base
);
$t->check(
    'Location sets the node in the first hook only: node 1, no child',
    '1' === $recorded && [] === $calls && [] === $moves
);

// Location with a client in no scope: untouched, as today.
list($vars, $recorded, $calls) = locationBoot(
    ['remoteaddr' => '192.168.9.9'] + $base
);
$t->check(
    'a client in no scope is served as today, by the master, no child',
    '1' === $recorded && [] === $calls
);

$t->finish();
