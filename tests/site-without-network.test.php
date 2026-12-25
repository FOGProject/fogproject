<?php
/**
 * A site-only network scope may have no network (#3688).
 *
 * THE RISK. Hosts are pinned to such a site by hand. A reader that takes its
 * empty network for an address would put other machines in the site, show them
 * a limited menu entry or give them a registration profile. This pins the pure
 * half in NetworkScopes, NetworkCounts and the page:
 *
 *   A  validateSite(): neither, both, or only one of network and prefix
 *   B  siteSave(): a stored site gets or loses its network; a scope with a
 *      range does not lose it
 *   C  noNetworkErrors(): nodes, registration profile, menu limit
 *   D  scopeForAddress() and profileAllowed(): never a match
 *   E  siteNodeIDs(): the named nodes, and never every node
 *   F  counts and validate() skip it, and the page text
 *
 * DB-free. tests/site-without-network-db.test.php runs the SQL.
 *
 * Usage: php tests/site-without-network.test.php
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

use FOG\Net\NetworkCounts;
use FOG\Net\NetworkScopes as N;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('site-without-network');
$t = new FogChecks();

$input = function (array $over = []) {
    return $over + ['name' => 'Annex', 'description' => '', 'vlan' => '', 'network' => '', 'prefix' => '', 'family' => 'v4'];
};
// A stored site with no network, as NetworkScopeManager shapes it.
$none = [
    'id' => 9, 'name' => 'Annex', 'description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '',
    'network' => '', 'prefix' => 0, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'dns' => '',
    'leaseTime' => null, 'family' => 'v4', 'enabled' => false, 'regProfileID' => null,
    'storageNodeIDs' => [4], 'storageGroupID' => null,
];
$real = ['id' => 1, 'name' => 'Branch', 'network' => '10.20.0.0', 'prefix' => 24] + $none;

// ---- A: validateSite() ------------------------------------------------------
foreach (['v4', 'v6'] as $family) {
    $r = N::validateSite($input(['family' => $family]), []);
    $t->check(
        "$family: no network and no prefix is a site with no network",
        [] === $r['errors'] && '' === $r['values']['network'] && 0 === $r['values']['prefix']
        && $family === $r['values']['family'] && '' === $r['values']['rangeStart']
    );
    $r = N::validateSite($input(['family' => $family, 'network' => null, 'prefix' => null]), []);
    $t->check("$family: null in both is no network too", [] === $r['errors'] && '' === $r['values']['network']);
}
$t->check('both given is a site with a network', '10.40.0.0' === (N::validateSite($input(['network' => '10.40.0.0', 'prefix' => '24']), [])['values']['network'] ?? null));
$t->check('only the network is an error on the prefix', ['prefix' => 'invalid'] === N::validateSite($input(['network' => '10.40.0.0']), [])['errors']);
$t->check('only the prefix is an error on the network', ['network' => 'invalid'] === N::validateSite($input(['prefix' => '24']), [])['errors']);
$t->check('v6: only the network is an error on the prefix', ['prefix'] === array_keys(N::validateSite($input(['family' => 'v6', 'network' => '2001:db8:5::']), [])['errors']));
$t->check('v6: only the prefix is an error on the network', ['network'] === array_keys(N::validateSite($input(['family' => 'v6', 'prefix' => '64']), [])['errors']));
$absent = $input();
unset($absent['network'], $absent['prefix']);
$t->check('an absent key is still missing', ['network' => 'missing', 'prefix' => 'missing'] === N::validateSite($absent, [])['errors']);
$t->check('a second site with no network does not overlap the first', [] === N::validateSite($input(['name' => 'Annex 2']), [$none])['errors']);
$t->check('a site with a network does not overlap one that has none', [] === N::validateSite($input(['name' => 'X', 'network' => '10.40.0.0', 'prefix' => '24']), [$none])['errors']);
$t->check('the name is still unique', ['name' => 'duplicate'] === N::validateSite($input(), [$none])['errors']);

// ---- B: siteSave() ----------------------------------------------------------
$t->check('a stored site can lose its network', '' === (N::siteSave($input(), [], $real)['values']['network'] ?? null));
$t->check('a stored site can get a network', '10.40.0.0' === (N::siteSave($input(['network' => '10.40.0.0', 'prefix' => '24']), [], $none)['values']['network'] ?? null));
$ranged = ['rangeStart' => '10.20.0.10', 'rangeEnd' => '10.20.0.20'] + $real;
$t->check('a scope with a range can not lose its network', ['network' => 'range_no_network'] === N::siteSave($input(), [], $ranged)['errors']);
$blank = ['network' => '', 'prefix' => '', 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'dns' => '', 'leaseTime' => ''];
$t->check('a form with none of these fields asks for no network', N::asksNoNetwork($blank) && N::asksNoNetwork([]));
$t->check('the kind and the interface do not count', N::asksNoNetwork(['kind' => 'direct', 'interface' => 'eth1'] + $blank));
foreach (array_keys($blank) as $key) {
    $t->check("a form with $key does not", !N::asksNoNetwork([$key => '0'] + $blank) && !N::asksNoNetwork([$key => ' '] + $blank));
}

// ---- C: noNetworkErrors() ----------------------------------------------------
$row = function (array $over = []) use ($none) {
    return $over + $none;
};
$t->check('named nodes are enough', [] === N::noNetworkErrors($row()));
$t->check('a storage group is enough', [] === N::noNetworkErrors($row(['storageNodeIDs' => [], 'storageGroupID' => 2])));
$t->check('neither is refused', ['storageNodeIDs' => 'site_needs_nodes'] === N::noNetworkErrors($row(['storageNodeIDs' => []])));
$t->check('a registration profile is refused', ['regProfileID' => 'profile_no_network'] === N::noNetworkErrors($row(['regProfileID' => 7])));
$t->check('clearing the network of a bound scope is refused', ['regProfileID' => 'profile_bound'] === N::noNetworkErrors($row(), ['regProfileID' => 7] + $real));
$t->check('clearing the network of a menu limit is refused', ['network' => 'menu_limit'] === N::noNetworkErrors($row(), $real, true));
$t->check('a scope with a network has none of these rules', [] === N::noNetworkErrors(['storageNodeIDs' => [], 'regProfileID' => 7] + $real, ['regProfileID' => 7] + $real, true));

// ---- D: never a match ---------------------------------------------------------
$shapes = [
    'shaped' => $none,
    'null columns' => ['network' => null, 'prefix' => null] + $none,
    'v6 family' => ['family' => 'v6'] + $none,
    'a prefix alone' => ['prefix' => 24] + $none,
    'a v6 prefix alone' => ['family' => 'v6', 'prefix' => 64] + $none,
];
foreach ($shapes as $label => $scope) {
    foreach (['0.0.0.0', '10.20.0.5', '255.255.255.255', '::', '::1', '::ffff:0.0.0.0', '2001:db8::5', ''] as $ip) {
        $t->check("$label: no match for '$ip'", null === N::scopeForAddress($ip, [$scope]));
        $t->check("$label: its profile is not allowed from '$ip'", !N::profileAllowed(7, $ip, [['regProfileID' => 7] + $scope]));
    }
}
$t->check('it does not hide a scope that matches', 1 === (N::scopeForAddress('10.20.0.5', [$none, $real])['id'] ?? null));

// ---- E: the nodes ---------------------------------------------------------------
$nodes = [1 => ['10.0.0.1'], 4 => ['10.9.9.9'], 5 => ['0.0.0.0'], 6 => ['::']];
$t->check('it uses the nodes it names', [4] === N::siteNodeIDs($none, $nodes));
$t->check('it uses the nodes of its storage group', [1, 4] === N::siteNodeIDs($row(['storageNodeIDs' => [], 'storageGroupID' => 2, 'storageGroupNodeIDs' => [4, 1]]), $nodes));
$orphan = $row(['storageNodeIDs' => []]);
$t->check('with neither it has no node, not every node', [] === N::siteNodeIDs($orphan, $nodes));
$t->check(
    'with neither it needs no address, and a scope with a network still does',
    !N::needsAddresses($orphan) && !N::needsAddresses($none) && N::needsAddresses(['storageNodeIDs' => []] + $real)
);
// The lookup of a pinned host. A query for the storage nodes comes before any
// hostname is resolved, so no such query means no lookup.
$db = FogTestHarness::fakeDb();
$asked = 0;
$db->responder = function ($sql) use (&$asked) {
    $asked += false !== strpos($sql, 'nfsGroupMembers') ? 1 : 0;
    return [];
};
$lookup = new \ReflectionMethod(N::class, '_siteNodeIDsOf');
$lookup->setAccessible(true);
$t->check('the lookup of such a site gives [] and reads no node', [] === $lookup->invoke(null, $orphan) && 0 === $asked);
$lookup->invoke(null, ['storageNodeIDs' => []] + $real);
$t->check('the same lookup with a network reads the nodes', 1 === $asked);
$cell = new \ReflectionMethod(NetworkManagement::class, '_siteNodesCell');
$cell->setAccessible(true);
$listPage = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$t->check('the list warns about it', false !== strpos($cell->invoke($listPage, $orphan, [], []), 'No storage nodes'));
$t->check('a scope with a network keeps its dash', '&mdash;' === $cell->invoke($listPage, ['storageNodeIDs' => []] + $real, [], []));

// ---- E2: a schema step whose read fails ------------------------------------------
\FOG\Items\Schema::$namedFile = null;
$steps = array_column(\FOG\Items\Schema::namedSteps(), null, 'id');
$altered = 0;
$db->responder = function ($sql) use ($db, &$altered) {
    $altered += 0 === strpos($sql, 'ALTER') ? 1 : 0;
    $db->error = 'read failed';
    return [];
};
foreach (['gh3688-site-without-network' => 1, 'gh3535-multicast-session-site' => 2] as $id => $count) {
    $statements = $steps[$id]['run']();
    $t->check("$id has $count statements", $count === count($statements));
    foreach ($statements as $n => $statement) {
        $t->check("$id statement $n returns the error of a failed read, and changes nothing", 'read failed' === $statement() && 0 === $altered);
    }
}
$db->error = false;
$db->responder = null;

// ---- F: the other readers -------------------------------------------------------
$rows = NetworkCounts::networks([], [], [$none, $real]);
$siteKey = 'scope' . (int)$none['id'];
// Host 5 is on the network of the other scope and pinned to the site. Host 6
// has no address. Host 7 is pinned to the scope with a network.
$counts = NetworkCounts::count(
    [5 => '10.20.0.9', 7 => '10.99.0.1'],
    [5, 6, 6],
    ['10.20.0.9'],
    [],
    $rows,
    [5 => (int)$none['id'], 6 => (int)$none['id'], 7 => 1]
);
$t->check(
    'the counts of a site with no network are its pinned hosts and their tasks: ' . json_encode($counts),
    2 === $counts[$siteKey]['hosts'] && 3 === $counts[$siteKey]['tasks']
    && 0 === $counts[$siteKey]['leases'] && null === $counts[$siteKey]['pool']
);
$t->check(
    'a scope with a network still counts by address only',
    1 === $counts['scope1']['hosts'] && 1 === $counts['scope1']['tasks'] && 1 === $counts['scope1']['leases']
);
$t->check('a label says no network', 'Annex (no network)' === N::label($none) && 'Branch 10.20.0.0/24' === N::label($real));
$full = ['name' => 'Lab', 'description' => '', 'vlan' => '', 'kind' => 'relay', 'interface' => '', 'network' => '', 'prefix' => '',
    'rangeStart' => '10.50.0.10', 'rangeEnd' => '10.50.0.20', 'router' => '10.50.0.1', 'dns' => '', 'leaseTime' => '', 'family' => 'v4'];
$managed = ['NET_interface' => 'eth0', 'NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_proxy' => ''];
$t->check(
    'validate() still requires the network and the prefix of a DHCP scope',
    ['prefix' => 'invalid', 'network' => 'invalid'] === N::validate($full, $managed, [], [])['errors']
);
$codes = [N::SITE_NEEDS_NODES, N::PROFILE_NO_NETWORK, N::PROFILE_BOUND, N::MENU_LIMIT, N::RANGE_NO_NETWORK];
$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$text = new \ReflectionMethod(NetworkManagement::class, '_netScopeError');
$text->setAccessible(true);
$words = [];
foreach ($codes as $code) {
    $words[] = $text->invoke($text->isStatic() ? null : $page, $code, 'v4');
}
$t->check('each code has its own words on the page', count($codes) === count(array_unique($words)) && [] === array_intersect($codes, $words));
$modals = new \ReflectionMethod(NetworkManagement::class, '_scopeModals');
$modals->setAccessible(true);
foreach ([
    1 => 'Leave empty for a site that hosts are pinned to by hand.',
    0 => 'For a site that hosts are pinned to by hand, leave the network, prefix, range, router, DNS servers and lease time empty.',
] as $siteOnly => $help) {
    $html = (string)$modals->invoke($page, ['NET_interface' => 'no-such-if'], [], [], (bool)$siteOnly);
    $t->check(($siteOnly ? 'the site-only' : 'the DHCP') . ' form has its help line', false !== strpos($html, $help));
}

$t->finish();
