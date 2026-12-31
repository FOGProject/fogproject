<?php
/**
 * A multicast client in a network scope boots into a site child (#2892, S2).
 *
 * getTasking() asks BootMenuBase::multicastSiteChild() for a multicast task.
 * The client's scope names site nodes; one of them gets a child of the
 * client's session, and the client mounts that node and the child's port,
 * with no rendezvous address. The harness stands the model behind it in
 * (tests/lib/bootmenu-harness.php): its childFor() and moveTask() record the
 * calls, and the real SQL of both is tests/multicast-site-child-db.test.php's.
 *
 * Covered:
 *  - a client in a scope gets the child's storage, storageip and port, and no
 *    mcastrdv; the task records the node and its group; the task moves;
 *  - a second client of the site joins the node that holds the child, even
 *    when another site node is lighter;
 *  - a client whose task is already in a child keeps it and the site node;
 *  - the parent stays for: no scope, a site node that is the group master, a
 *    Location host, a refusal, an unverified copy under Require Verified, a
 *    named session, a session past its window, a node with no address in the
 *    session's family, and a move that fails (the empty child is canceled);
 *  - a capture and a deploy are unchanged.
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
// Node 1 is the harness default and the master of the session's group. The
// scope's site nodes are 2 and 3, with equal loads, so node 2 wins the tie.
$assoc = [
    'id' => 1, 'taskID' => 1, 'msID' => 5, 'image' => 1,
    'port' => 53000, 'maxwait' => 7, 'storagegroupID' => 1,
];
$extra = [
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
 * @param array $taskType the task type
 * @param array $extra    scenario keys
 *
 * @return array kernel variables, task node, task group, childFor calls, moves
 */
function childBoot(array $taskType, array $extra)
{
    list($kernel, , $out) = renderParity(
        parityScenario($taskType, [], ['imageID' => 1], $extra)
    );
    $vars = kernelVars($kernel);
    return [
        $vars,
        preg_match('/^#harness-task-node (\S+)$/m', $out, $m) ? $m[1] : '?',
        preg_match('/^#harness-task-group (\S+)$/m', $out, $g) ? $g[1] : '?',
        preg_match('/^#harness-child-calls (.*)$/m', $out, $c) ? json_decode($c[1], true) : null,
        preg_match('/^#harness-moves (.*)$/m', $out, $v) ? json_decode($v[1], true) : null,
    ];
}

// A client in no scope: the master serves the session, with a rendezvous.
list($vars, $node1, , $calls, $moves) = childBoot(
    PARITY_MULTICAST,
    ['remoteaddr' => '192.168.9.9'] + $extra
);
$t->check(
    'no scope: the master serves it, with the rendezvous address',
    '10.0.0.1:/images/' === ($vars['storage'] ?? '')
    && '1' === $node1
    && '239.255.1.2' === ($vars['mcastrdv'] ?? '')
    && '53000' === ($vars['port'] ?? '')
);
$t->check('no scope: no child asked for, no task moved', [] === $calls && [] === $moves);

// A client in the scope: the child's node, port and no rendezvous.
list($vars, $node2, $group, $calls, $moves) = childBoot(PARITY_MULTICAST, $extra);
$t->check(
    'a scoped client mounts the site node',
    '10.0.0.2:/images/' === ($vars['storage'] ?? '')
    && '10.0.0.2' === ($vars['storageip'] ?? '')
    && '10.0.0.2' === ($vars['ftp'] ?? '')
);
$t->check('and gets the child\'s port, not the parent\'s', '53100' === ($vars['port'] ?? ''));
$t->check(
    'and no mcastrdv: the address is the master\'s',
    !array_key_exists('mcastrdv', $vars)
);
$t->check('the task records the site node and its group', '2' === $node2 && '1' === $group);
$t->check(
    'childFor() was asked for the site node of parent 5',
    [[5, 2, 1]] === $calls
);
$t->check(
    'the task moved from the parent into the child',
    [[1, 5, 77]] === $moves
);

// A second client of the site: node 3 is lighter, but node 2 holds the child.
$lighter = ['nodeLoads' => [2 => 0.9, 3 => 0.1]] + $extra;
list($vars, $recorded, , $calls) = childBoot(PARITY_MULTICAST, $lighter);
$t->check(
    'with no child yet, the lighter site node is picked',
    3 === ($calls[0][1] ?? 0) && '3' === $recorded
);
list($vars, $recorded, , $calls) = childBoot(PARITY_MULTICAST, ['mcHeldNodes' => [2]] + $lighter);
$t->check(
    'a second client joins the node that holds the child, though it is heavier',
    2 === ($calls[0][1] ?? 0) && '2' === $recorded
    && '10.0.0.2:/images/' === ($vars['storage'] ?? '')
);

// A client whose task is already in a child keeps it.
$inChild = [
    'id' => 1, 'taskID' => 1, 'msID' => 77, 'image' => 1,
    'port' => 53100, 'maxwait' => 7, 'storagegroupID' => 1,
    'parentID' => 5, 'nodeID' => 2,
];
list($vars, $recorded, , $calls, $moves) = childBoot(
    PARITY_MULTICAST,
    ['mcastAssoc' => [$inChild]] + $extra
);
$t->check(
    'a host that boots again keeps its child, the site node and the port',
    '10.0.0.2:/images/' === ($vars['storage'] ?? '')
    && '2' === $recorded
    && '53100' === ($vars['port'] ?? '')
    && !array_key_exists('mcastrdv', $vars)
);
$t->check('and nothing is made or moved', [] === $calls && [] === $moves);

// The parent stays.
$stays = function ($label, array $over) use ($t, $extra) {
    list($vars, $recorded, , $calls, $moves) = childBoot(PARITY_MULTICAST, $over + $extra);
    $t->check(
        $label,
        '10.0.0.1:/images/' === ($vars['storage'] ?? '')
        && '1' === $recorded
        && '53000' === ($vars['port'] ?? '')
        && [] === $moves
    );
    return $calls;
};
$stays(
    'a site node that is the group master keeps the client in the parent',
    [
        'siteNodes' => [1 => '172.16.2.1'],
        'scopeEligible' => [1 => [1]],
    ]
);
$stays(
    'a Location host (a node from the first hook) keeps its node, no child',
    ['hookMutations' => ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 1]]]]
);
$calls = $stays('a refusal (capacity, ports, lock) keeps the client in the parent', ['mcChild' => null]);
$t->check('the refusal asked once', 1 === count($calls));
list($vars, , , $calls) = childBoot(PARITY_MULTICAST, ['verifiedNodes' => [1]] + $extra);
$t->check(
    'Require Verified with no verified site node: the parent stays, no child asked',
    [] === $calls && '10.0.0.1:/images/' === ($vars['storage'] ?? '')
);
list($vars, , , $calls) = childBoot(PARITY_MULTICAST, ['verifiedNodes' => [1, 3]] + $extra);
$t->check(
    'Require Verified: the verified site node is the one asked',
    3 === ($calls[0][1] ?? 0)
);
$calls = $stays(
    'a named session (sessclients) is never split',
    ['mcastAssoc' => [$assoc + ['sessclients' => 4]]]
);
$t->check('and no child is asked for', [] === $calls);
$calls = $stays(
    'a session past its window moves no one',
    ['mcastAssoc' => [$assoc + ['windowClosed' => 1]]]
);
$t->check('and no child is asked for after the window', [] === $calls);
// Session family 6: node 1 (the master) has an IPv6 address, node 2 has none.
$v6 = [
    'mcastAssoc' => [$assoc + ['family' => 6]],
    'familyAddresses' => [6 => 'fd00::1'],
];
list($vars, , , $calls) = childBoot(
    PARITY_MULTICAST,
    $v6 + ['nodeFamilyAddresses' => [2 => [6 => '']]] + $extra
);
$t->check(
    'a site node with no address in the session\'s family is dropped: the next one is asked',
    3 === ($calls[0][1] ?? 0)
);
list($vars, , , $calls) = childBoot(
    PARITY_MULTICAST,
    $v6 + ['nodeFamilyAddresses' => [2 => [6 => ''], 3 => [6 => '']]] + $extra
);
$t->check(
    'with no site node in the family, no child is asked for and the parent stays',
    [] === $calls && 'fd00::1' === ltrim(rtrim((string)($vars['storageip'] ?? ''), ']'), '[')
);

list($vars, $recorded, , $calls, $moves) = childBoot(PARITY_MULTICAST, ['mcMoveFails' => true] + $extra);
$t->check(
    'a move that fails keeps the client in the parent',
    '10.0.0.1:/images/' === ($vars['storage'] ?? '') && '53000' === ($vars['port'] ?? '')
    && '1' === $recorded
);
$t->check(
    'and the empty child is canceled',
    [[1, 5, 77], ['cancel', 77]] === $moves
);

// A capture and a unicast deploy are unchanged.
list($vars, $recorded, , $calls) = childBoot(PARITY_CAPTURE, $extra);
$t->check(
    'a capture keeps the master and asks for no child',
    '10.0.0.1:/images/dev/' === ($vars['storage'] ?? '') && '1' === $recorded && [] === $calls
);
list($vars, $recorded, , $calls) = childBoot(PARITY_DEPLOY, $extra);
$t->check(
    'a deploy takes the scope node as before and asks for no child',
    '10.0.0.2:/images/' === ($vars['storage'] ?? '') && '2' === $recorded && [] === $calls
);

// --- drift: the harness stand-ins repeat two real rules --------------------
// siteNode() and isPinned() are copied into the harness. A copy that no
// longer matches the real body, whitespace aside, fails here, as
// tests/url-host.test.php does for urlHost().
/**
 * The source of one method, from its signature to its closing brace, with the
 * whitespace collapsed.
 *
 * @param string $file   the file
 * @param string $method the method name
 *
 * @return string
 */
function childMethodSource($file, $method)
{
    $found = preg_match(
        '/    public function ' . preg_quote($method, '/') . '\(.*?\n    }\n/s',
        (string)file_get_contents($file),
        $m
    );
    return $found ? preg_replace('/\s+/', ' ', trim($m[0])) : '';
}
$realFile = dirname(__DIR__) . '/packages/web/src/Items/MulticastSession.php';
$harnessFile = __DIR__ . '/lib/bootmenu-harness.php';
foreach (['siteNode', 'isPinned', 'skipsRendezvous'] as $method) {
    $real = childMethodSource($realFile, $method);
    $t->check(
        "the harness $method() is the real body",
        '' !== $real && $real === childMethodSource($harnessFile, $method)
    );
}

$t->finish();
