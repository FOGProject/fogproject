<?php
/**
 * A network scope has a set of site storage nodes.
 *
 * A client that PXE boots from an address inside a scope deploys from the
 * least-loaded eligible node of the scope's set. What this pins:
 *
 *   A  NetworkScopes::siteNodeIDs(): the explicit list wins; otherwise the
 *      nodes whose address is an IP literal inside the scope (IPv4 by prefix,
 *      IPv6 /64, IPv4-mapped IPv6 as IPv4); a node with several addresses
 *      matches on any one; an empty result
 *   A2 NetworkScopes::nodeAddresses() and addressesByNode(): an IP literal
 *      comes back unchanged, `localhost` resolves to 127.0.0.1 and a name
 *      that cannot resolve (.invalid) gives []; both names answer the same on
 *      any box
 *   B  NetworkScopes::storageNodes(): none, a list of existing ids, a missing
 *      id, text that is no id, and a value that is no list
 *   C  NetworkScopes::nodeEligible(): a member that is online, a node that is
 *      not a member, an offline node, and an id that is not a node id
 *   D  StorageNode::canServeHttps() (#4193): the box, a pin, an address of
 *      this machine, and a storage node install
 *
 * DB-free: every helper is pure, except the two that resolve a name and
 * canServeHttps(), which binds a port to test an address.
 *
 * Usage: php tests/network-scope-storage-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Net\NetworkScopes as N;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-scope-storage-node');

$t = new FogChecks();

// ---- A: the site nodes of a scope -----------------------------------------
// node id => the node's addresses, as nodeAddresses() resolves them. 8 stands
// for a DNS name that resolved to two addresses, one of them inside 172.16.2.0/24.
$nodes = [
    5 => ['172.16.2.5'],
    6 => ['172.16.2.6'],
    7 => ['172.16.3.7'],
    8 => ['203.0.113.8', '172.16.2.8'],
    9 => ['2001:db8:50::9'],
    10 => ['2001:db8:51::10'],
    11 => ['::ffff:172.16.2.11'],
    12 => ['203.0.113.12', '2001:db8:60::12'],
    13 => [],
];
$v4 = ['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []];
$v6 = ['network' => '2001:db8:50::', 'prefix' => 64, 'family' => 'v6', 'storageNodeIDs' => []];

$t->check(
    'a v4 scope takes the nodes whose address is inside it (mapped v4 too)',
    [5, 6, 8, 11] === N::siteNodeIDs($v4, $nodes)
);
$t->check('a node outside the network is not in the set', !in_array(7, N::siteNodeIDs($v4, $nodes), true));
$t->check('a node matches when any one of its addresses is inside', in_array(8, N::siteNodeIDs($v4, $nodes), true));
$t->check(
    'a node with no address inside, or none at all, does not match',
    !in_array(12, N::siteNodeIDs($v4, $nodes), true) && !in_array(13, N::siteNodeIDs($v4, $nodes), true)
);
$t->check('the ids are ints', [5, 6, 8, 11] === N::siteNodeIDs($v4, $nodes));
$t->check('a v6 scope takes the nodes inside its /64 only', [9] === N::siteNodeIDs($v6, $nodes));
$t->check(
    'an IPv4 node is not in a v6 scope and an IPv6 node is not in a v4 scope',
    [] === N::siteNodeIDs($v6, [5 => '172.16.2.5']) && [] === N::siteNodeIDs($v4, [9 => '2001:db8:50::9'])
);
$wide = ['network' => '172.16.0.0', 'prefix' => 22, 'family' => 'v4', 'storageNodeIDs' => []];
$t->check('the prefix decides: a /22 holds both .2 and .3', [5, 6, 7, 8, 11] === N::siteNodeIDs($wide, $nodes));
$t->check(
    'the automatic set is ascending whatever the order of the nodes',
    [5, 6] === N::siteNodeIDs($v4, [6 => '172.16.2.6', 5 => '172.16.2.5'])
);
$t->check('no node inside the scope gives an empty set', [] === N::siteNodeIDs($v4, [7 => ['172.16.3.7'], 8 => ['siteb']]));
$t->check('no nodes at all gives an empty set', [] === N::siteNodeIDs($v4, []));
$explicit = $v4;
$explicit['storageNodeIDs'] = [7, 9];
$t->check('a non-empty explicit list wins over the automatic set', [7, 9] === N::siteNodeIDs($explicit, $nodes));
$explicit['storageNodeIDs'] = [9, 7];
$t->check('the explicit list comes back ascending', [7, 9] === N::siteNodeIDs($explicit, $nodes));
$explicit['storageNodeIDs'] = ['7'];
$t->check('an explicit id given as text is an int', [7] === N::siteNodeIDs($explicit, $nodes));
$noKey = ['network' => '172.16.2.0', 'prefix' => 24];
$t->check('a scope with no storageNodeIDs key uses the automatic set', [5, 6, 8, 11] === N::siteNodeIDs($noKey, $nodes));

// ---- A2: the addresses of a node hostname ---------------------------------
$t->check('an IPv4 literal is its own address', ['172.16.2.5'] === N::nodeAddresses('172.16.2.5'));
$t->check('an IPv6 literal is its own address', ['2001:db8:50::9'] === N::nodeAddresses('2001:db8:50::9'));
$t->check('a name that cannot resolve gives none', [] === N::nodeAddresses('no-such-host.invalid'));
$t->check('an empty hostname gives none', [] === N::nodeAddresses(''));
$t->check('localhost resolves to 127.0.0.1', in_array('127.0.0.1', N::nodeAddresses('localhost'), true));
$byNode = N::addressesByNode([
    3 => ['name' => 'a', 'group' => 'g', 'address' => '172.16.2.5'],
    4 => ['name' => 'b', 'group' => 'g', 'address' => 'localhost'],
    5 => ['name' => 'c', 'group' => 'g', 'address' => 'no-such-host.invalid'],
]);
$t->check(
    'addressesByNode() answers node id => addresses, as nodeAddresses() does',
    ['172.16.2.5'] === $byNode[3] && in_array('127.0.0.1', $byNode[4], true) && [] === $byNode[5]
);
// The memo: a boot resolves each hostname once, however many nodes share it
// and however many times the boot path asks. A counting resolver stands in
// for DNS; the names are unique to this test, so no earlier call primed them.
$lookups = [];
$counting = function ($hostname) use (&$lookups) {
    $lookups[] = $hostname;
    return ['10.9.9.9'];
};
$shared = [
    21 => ['address' => 'memo-a.test.invalid'],
    22 => ['address' => 'memo-a.test.invalid'],
    23 => ['address' => 'memo-b.test.invalid'],
];
$first = N::addressesByNode($shared, $counting);
$second = N::addressesByNode($shared, $counting);
$t->check(
    'two nodes with one name, asked twice, resolve that name once (lookups: '
    . implode(',', $lookups) . ')',
    ['memo-a.test.invalid', 'memo-b.test.invalid'] === $lookups
);
$t->check(
    'the memoized answer is the resolver\'s, for every node and both calls',
    $first === $second && ['10.9.9.9'] === $first[22] && ['10.9.9.9'] === $first[23]
);

// The extra addresses (#4182) come after the resolved ones, only when asked
// for, and never through the memo that two nodes with one name share.
$twins = [
    31 => ['address' => 'memo-a.test.invalid', 'extra' => ['10.0.2.5']],
    32 => ['address' => 'memo-a.test.invalid', 'extra' => ['10.0.3.5', '10.0.4.5']],
    33 => ['address' => 'memo-a.test.invalid'],
];
$t->check(
    'withExtra adds the extra addresses of each node after the resolved ones, and a row with no extra has none',
    [31 => ['10.9.9.9', '10.0.2.5'], 32 => ['10.9.9.9', '10.0.3.5', '10.0.4.5'], 33 => ['10.9.9.9']]
        === N::addressesByNode($twins, $counting, true)
);
$t->check(
    'without the parameter no node has an extra address, also after a call with it',
    [31 => ['10.9.9.9'], 32 => ['10.9.9.9'], 33 => ['10.9.9.9']] === N::addressesByNode($twins, $counting)
);

// ---- A4: siteNodeIDsForHost() with and without the extra addresses (#4182) -
$db = FogTestHarness::fakeDb();
$scopeRow = ['nsID' => 1, 'nsName' => 'B', 'nsNetwork' => '10.0.2.0', 'nsPrefix' => 24] + array_fill_keys(
    ['nsDescription', 'nsVLAN', 'nsKind', 'nsInterface', 'nsRangeStart', 'nsRangeEnd', 'nsRouter', 'nsDNS',
        'nsLeaseTime', 'nsEnabled', 'nsState', 'nsMessage', 'nsUpdatedAt', 'nsRegProfileID'],
    null
);
$scopeNodes = [];
$db->responder = function ($sql) use (&$scopeRow, &$scopeNodes) {
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return [$scopeRow];
    }
    if (false !== strpos($sql, 'FROM `networkScopeNodes`')) {
        return $scopeNodes;
    }
    if (false !== strpos($sql, 'FROM `nodeAddresses`')) {
        return [['naStorageNodeID' => 7, 'naAddress' => '10.0.2.5']];
    }
    if (false === strpos($sql, 'FROM `nfsGroupMembers`')) {
        return null;
    }
    if (false === strpos($sql, 'ngmMemberName')) {
        // The enabled nodes of the storage group of the scope.
        return [['ngmGroupID' => 3, 'ngmID' => 9]];
    }
    $rows = [];
    foreach ([7 => '10.0.1.5', 8 => '10.0.2.8', 9 => '10.0.9.9'] as $id => $ip) {
        $rows[] = ['ngmID' => $id, 'ngmMemberName' => 'n' . $id, 'ngmHostname' => $ip, 'ngmServeHttps' => 0, 'ngmTlsPin' => '', 'ngName' => 'g'];
    }
    return $rows;
};
$t->check(
    'siteNodeIDsForHost() without the parameter does not count an extra address',
    [8] === N::siteNodeIDsForHost(null, '10.0.2.77') && [8] === N::siteNodeIDsForAddress('10.0.2.77')
);
$t->check('siteNodeIDsForHost() with the parameter counts it', [7, 8] === N::siteNodeIDsForHost(null, '10.0.2.77', true));
$t->check('a client in no scope has no site node, with the parameter too', [] === N::siteNodeIDsForHost(null, '10.0.9.77', true));
$scopeNodes = [['nsnScopeID' => 1, 'nsnNodeID' => 9]];
$t->check('a scope with chosen nodes has the same nodes', [9] === N::siteNodeIDsForHost(null, '10.0.2.77', true));
$scopeNodes = [];
$scopeRow['nsStorageGroupID'] = 3;
$t->check('a scope with a storage group has the same nodes', [9] === N::siteNodeIDsForHost(null, '10.0.2.77', true));
$db->responder = null;

// ---- B: the explicit site nodes of a scope --------------------------------
$existing = [3, 4, 9];
$list = function ($v) use ($existing) {
    return N::storageNodes($v, $existing);
};
foreach ([null, '', []] as $none) {
    $r = $list($none);
    $t->check('no list ' . json_encode($none) . ' is stored as none', [] === $r['ids'] && '' === $r['error']);
}
$r = $list(['9', '4']);
$t->check('existing ids are kept, sorted, as ints', [4, 9] === $r['ids'] && '' === $r['error']);
$t->check('a repeated id is kept once', [4] === $list(['4', '4'])['ids']);
$t->check('ids of text in the existing list still work', [3] === N::storageNodes(['3'], ['3', '4'])['ids']);
$r = $list(['4', '99']);
$t->check('one missing id refuses the whole list', 'invalid' === $r['error'] && [] === $r['ids']);
foreach (['abc', '-1', '4.5', '04', '4 or 1', '0', '', [4], 4, '99999999999'] as $bad) {
    $t->check('the item ' . json_encode($bad) . ' is refused', 'invalid' === $list([$bad])['error']);
}
$t->check('a bare id that is not in a list is refused', 'invalid' === $list('4')['error']);
$t->check('with no nodes at all, every id is refused', 'invalid' === N::storageNodes(['4'], [])['error']);

// ---- A3: a scope that names a storage group (#2960) ------------------------
// The manager reads the group's enabled nodes with the row, so the rule is
// pure. The network nodes of $nodes never count for a group scope.
$grouped = $v4;
$grouped['storageGroupID'] = 3;
$grouped['storageGroupNodeIDs'] = [9, 7];
$t->check(
    'a group scope takes the group nodes, ascending, and ignores the network (*)',
    [7, 9] === N::siteNodeIDs($grouped, $nodes)
);
$grouped['storageGroupNodeIDs'] = [];
$t->check(
    'a group with no enabled node gives none and never the network nodes (*)',
    [] === N::siteNodeIDs($grouped, $nodes)
);
$noGroupNodes = $v4;
$noGroupNodes['storageGroupID'] = 3;
$t->check(
    'a group scope with no storageGroupNodeIDs key gives none (*)',
    [] === N::siteNodeIDs($noGroupNodes, $nodes)
);
$both = $v4;
$both['storageNodeIDs'] = [5];
$both['storageGroupID'] = 3;
$both['storageGroupNodeIDs'] = [7, 9];
$t->check('the explicit list beats the group', [5] === N::siteNodeIDs($both, $nodes));
foreach ([0, null, '0'] as $noGroup) {
    $zero = $v4;
    $zero['storageGroupID'] = $noGroup;
    $zero['storageGroupNodeIDs'] = [7];
    $t->check(
        'group ' . json_encode($noGroup) . ' uses the network set',
        [5, 6, 8, 11] === N::siteNodeIDs($zero, $nodes)
    );
}
$dup = $v4;
$dup['storageGroupID'] = 3;
$dup['storageGroupNodeIDs'] = ['9', 9, '7'];
$t->check('group node ids are distinct ints', [7, 9] === N::siteNodeIDs($dup, $nodes));
$t->check(
    'needsAddresses: only a scope with no list and no group',
    true === N::needsAddresses($v4)
    && true === N::needsAddresses($noKey)
    && true === N::needsAddresses($zero)
    && false === N::needsAddresses($explicit)
    && false === N::needsAddresses($grouped)
    && false === N::needsAddresses($both)
);

// ---- B2: the storage group and the one source of a scope ------------------
$groupsExist = [3];
$one = function ($v) use ($groupsExist) {
    return N::storageGroup($v, $groupsExist);
};
foreach ([null, '', '0'] as $none) {
    $r = $one($none);
    $t->check('storageGroup(' . json_encode($none) . ') names none', null === $r['id'] && '' === $r['error']);
}
$r = $one('3');
$t->check('storageGroup(3) is the id, as an int', 3 === $r['id'] && '' === $r['error']);
foreach (['4', '99', '00', '-1', 'abc', ' 3', '3 ', '3.0', '1e1', 3, true, ['3'], false, '99999999999'] as $bad) {
    $r = $one($bad);
    $t->check(
        'storageGroup(' . json_encode($bad) . ') is invalid',
        'invalid' === $r['error'] && null === $r['id']
    );
}
$src = function ($nodesIn, $groupIn) {
    return N::siteSource($nodesIn, $groupIn, [3, 4, 9], [3]);
};
$r = $src(null, null);
$t->check(
    'siteSource: no list and no group is none, no error',
    [] === $r['storageNodeIDs'] && null === $r['storageGroupID'] && [] === $r['errors']
);
$r = $src(['9', '4'], '');
$t->check(
    'siteSource: a list alone is kept',
    [4, 9] === $r['storageNodeIDs'] && null === $r['storageGroupID'] && [] === $r['errors']
);
$r = $src(null, '3');
$t->check(
    'siteSource: a group alone is kept',
    [] === $r['storageNodeIDs'] && 3 === $r['storageGroupID'] && [] === $r['errors']
);
$r = $src(['9'], '3');
$t->check(
    'siteSource: a list and a group is site_source_both on the group field (*)',
    ['storageGroupID' => 'site_source_both'] === $r['errors']
);
$r = $src(['99'], null);
$t->check('siteSource: a bad node is invalid on the node field', ['storageNodeIDs' => 'invalid'] === $r['errors']);
$r = $src(null, '99');
$t->check('siteSource: a bad group is invalid on the group field', ['storageGroupID' => 'invalid'] === $r['errors']);
$r = $src(false, null);
$t->check('siteSource: an unreadable node field is invalid', ['storageNodeIDs' => 'invalid'] === $r['errors']);
$r = $src(null, false);
$t->check('siteSource: an unreadable group field is invalid', ['storageGroupID' => 'invalid'] === $r['errors']);
$r = $src(['99'], '99');
$t->check(
    'siteSource: two bad fields give two invalid errors, not site_source_both',
    ['storageNodeIDs' => 'invalid', 'storageGroupID' => 'invalid'] === $r['errors']
);

// ---- C: whether a site node can serve a group -----------------------------
$t->check('a member of the enabled nodes that is online is eligible', N::nodeEligible(4, [3, 4], true));
$t->check('ids given as text compare as ints', N::nodeEligible(4, ['3', '4'], true));
$t->check('a node that is not in the enabled nodes is not eligible', !N::nodeEligible(5, [3, 4], true));
$t->check('an offline node is not eligible', !N::nodeEligible(4, [3, 4], false));
$t->check('id 0 is not eligible', !N::nodeEligible(0, [0, 3], true));
$t->check('a negative id is not eligible', !N::nodeEligible(-1, [-1], true));
$t->check('a group with no enabled nodes has no eligible node', !N::nodeEligible(4, [], true));

// ---- D: whether a node can serve HTTPS (#4193) ----------------------------
// 192.0.2.5 is a documentation address, so it is on no machine.
$can = static function (bool $box, string $pin, array $addresses): bool {
    return FogTestHarness::callStatic(StorageNode::class, 'canServeHttps', [$box, $pin, $addresses]);
};
$pin = str_repeat('A', 43) . '=';
$t->check('the box off is no, also with a pin and a local address', !$can(false, $pin, ['127.0.0.1']));
$t->check('the box and a valid pin is yes, also with no address', $can(true, $pin, []));
$t->check('the box and a bad pin is no', !$can(true, 'not-a-pin', ['192.0.2.5']));
$t->check('the box, no pin and a local address is yes', $can(true, '', ['127.0.0.1']));
$t->check('one local address of several is enough', $can(true, '', ['192.0.2.5', '127.0.0.1']));
$t->check('the box, no pin and a remote address is no', !$can(true, '', ['192.0.2.5']));
$t->check('the box, no pin and no address is no', !$can(true, '', []));
// Last: from here on this process is a storage node install.
define('DATABASE_USERNAME', 'fogstorage');
$t->check('on a storage node the box with no pin is yes', $can(true, '', ['192.0.2.5']));
$t->check('on a storage node the box off is no', !$can(false, '', ['192.0.2.5']));

$t->finish();
