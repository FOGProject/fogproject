<?php
/**
 * service/hostinfo.php names the site node of a child session (#2892, S2).
 *
 * A task that PXE boot moved into a site child records the site node, but
 * hostinfo.php's own choice would be the recorded node or the hook's, and its
 * reply overrides FOS's kernel line. When the task's session has a site node
 * (msNodeID), that node is the StorageNode of the reply, and the reply has no
 * mcastrdv: the rendezvous address belongs to the group master. Each case
 * renders hostinfo.php's own node block through the boot menu harness, with
 * the task reset to the node it was created with (the master, node 1).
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

$node = function ($id, $enabled = 1) {
    return [
        'id' => $id, 'name' => 'Node' . $id, 'ip' => '10.0.0.' . $id,
        'path' => '/images/', 'isEnabled' => $enabled, 'isMaster' => 0,
    ];
};
$child = [
    'id' => 1, 'taskID' => 1, 'msID' => 77, 'image' => 1,
    'port' => 53100, 'maxwait' => 7, 'parentID' => 5, 'nodeID' => 3,
];
$extra = [
    'extraStorageNodes' => [$node(2), $node(3), $node(4, 0)],
    'printTaskNode' => true,
    'hostinfoTaskNode' => [1, 1],
    'settings' => ['FOG_MULTICAST_RENDEZVOUS' => '239.255.1.2'],
    'mcastAssoc' => [$child],
];

/**
 * The reply's fields for a scenario.
 *
 * @param array $extra scenario keys
 *
 * @return array
 */
function siteReply(array $extra)
{
    list(, $fields) = renderParity(
        parityScenario(PARITY_MULTICAST, [], ['imageID' => 1], $extra)
    );
    return (array)$fields;
}

$fields = siteReply($extra);
$t->check(
    'the reply mounts the session\'s site node, not the recorded master',
    '10.0.0.3:/images/' === ($fields['storage'] ?? '')
    && '10.0.0.3' === ($fields['storageip'] ?? '')
);
$t->check(
    'and has no mcastrdv',
    !array_key_exists('mcastrdv', $fields)
);

$fields = siteReply($extra + ['hostinfoTaskinfo' => true]);
$t->check(
    'a boot-menu boot (taskinfo=1) gets the site node too',
    '10.0.0.3:/images/' === ($fields['storage'] ?? '')
);

// A site node that is disabled is no site node: the usual choice stands.
$gone = $child;
$gone['nodeID'] = 4;
$fields = siteReply(['mcastAssoc' => [$gone]] + $extra);
$t->check(
    'a disabled site node is not mounted: the recorded node stays',
    '10.0.0.1:/images/' === ($fields['storage'] ?? '')
);

// A session with no site node: the master and its rendezvous, as before.
$plain = $child;
unset($plain['nodeID'], $plain['parentID']);
$fields = siteReply(['mcastAssoc' => [$plain]] + $extra);
$t->check(
    'a session with no site node mounts the master, with the rendezvous',
    '10.0.0.1:/images/' === ($fields['storage'] ?? '')
    && '239.255.1.2' === ($fields['mcastrdv'] ?? '')
);

$t->finish();
