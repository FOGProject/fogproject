<?php
/**
 * A DHCP scope names a preferred storage node.
 *
 * A client that PXE boots from an address inside a scope deploys from the
 * node the scope names, when that node is eligible. What this pins:
 *
 *   A  NetworkScopes::preferredNodeID(): an IPv4 address inside and outside a
 *      scope, an IPv4-mapped IPv6 address, an IPv6 /64 inside and outside, a
 *      scope that names no node, and no scopes at all
 *   B  NetworkScopes::storageNode(): none, an existing id, a missing id, and
 *      text that is no id
 *   C  NetworkScopes::nodeEligible(): a member that is online, a node that is
 *      not a member, an offline node, and an id that is not a node id
 *
 * DB-free: every helper is pure.
 *
 * Usage: php tests/network-scope-storage-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\NetworkScopes as N;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-scope-storage-node');

$t = new FogChecks();

// ---- A: the node that the scope of an address names ----------------------
$rows = [
    ['network' => '10.9.8.0', 'prefix' => 24, 'storageNodeID' => 4],
    ['network' => '172.16.4.0', 'prefix' => 22, 'storageNodeID' => null],
    ['network' => '2001:db8:50::', 'prefix' => 64, 'family' => 'v6', 'storageNodeID' => 9],
    ['network' => '2001:db8:51::', 'prefix' => 64, 'family' => 'v6', 'storageNodeID' => null],
];
$t->check('an IPv4 address inside a scope gets its node', 4 === N::preferredNodeID('10.9.8.77', $rows));
$t->check('the id is an int', is_int(N::preferredNodeID('10.9.8.77', $rows)));
$t->check('an IPv4 address outside every scope gets none', null === N::preferredNodeID('203.0.113.5', $rows));
$t->check('an IPv4-mapped IPv6 address is the IPv4 address', 4 === N::preferredNodeID('::ffff:10.9.8.5', $rows));
$t->check('an IPv4-mapped address outside gets none', null === N::preferredNodeID('::ffff:10.9.9.5', $rows));
$t->check('an IPv6 address inside a /64 gets its node', 9 === N::preferredNodeID('2001:db8:50::77', $rows));
$t->check('an IPv6 address in the next /64 gets none', null === N::preferredNodeID('2001:db8:52::1', $rows));
$t->check('a scope with a null storageNodeID gets none', null === N::preferredNodeID('172.16.5.9', $rows));
$t->check('an IPv6 scope with a null storageNodeID gets none', null === N::preferredNodeID('2001:db8:51::5', $rows));
$t->check(
    'a scope that holds the address but has no storageNodeID key gets none',
    null === N::preferredNodeID('10.9.8.5', [['network' => '10.9.8.0', 'prefix' => 24]])
);
$t->check('no scopes, no node', null === N::preferredNodeID('10.9.8.5', []));
$t->check('garbage is in no scope', null === N::preferredNodeID('garbage', $rows));
// As the manager shapes it: a string id from a raw row still reads as an int.
$t->check(
    'a node id that arrives as text is an int',
    7 === N::preferredNodeID('10.1.1.1', [['network' => '10.1.1.0', 'prefix' => 24, 'storageNodeID' => '7']])
);

// ---- B: the node id of a scope --------------------------------------------
$existing = [3, 4, 9];
$node = function ($v) use ($existing) {
    return N::storageNode($v, $existing);
};
foreach ([null, '', '0'] as $none) {
    $r = $node($none);
    $t->check('no node ' . json_encode($none) . ' is stored as NULL', null === $r['id'] && '' === $r['error']);
}
$t->check('an existing id is kept as an int', 4 === $node('4')['id'] && '' === $node('4')['error']);
$t->check('the last existing id is kept', 9 === $node('9')['id']);
$t->check('an existing id given as text of ints in the list still works', 3 === N::storageNode('3', ['3', '4'])['id']);
$t->check('an int is not posted text, so it is refused', 'invalid' === $node(9)['error']);
$t->check('a missing id is refused', 'invalid' === $node('99')['error'] && null === $node('99')['id']);
foreach (['abc', '-1', '4.5', '04', '4 or 1', [4], '99999999999'] as $bad) {
    $t->check('the id ' . json_encode($bad) . ' is refused', 'invalid' === $node($bad)['error']);
}
$t->check('with no nodes at all, every id is refused', 'invalid' === N::storageNode('4', [])['error']);

// ---- C: whether a preferred node can serve a group ------------------------
$t->check('a member of the enabled nodes that is online is eligible', N::nodeEligible(4, [3, 4], true));
$t->check('ids given as text compare as ints', N::nodeEligible(4, ['3', '4'], true));
$t->check('a node that is not in the enabled nodes is not eligible', !N::nodeEligible(5, [3, 4], true));
$t->check('an offline node is not eligible', !N::nodeEligible(4, [3, 4], false));
$t->check('id 0 is not eligible', !N::nodeEligible(0, [0, 3], true));
$t->check('a negative id is not eligible', !N::nodeEligible(-1, [-1], true));
$t->check('a group with no enabled nodes has no eligible node', !N::nodeEligible(4, [], true));

$t->finish();
