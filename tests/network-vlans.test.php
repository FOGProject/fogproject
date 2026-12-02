<?php
/**
 * NetworkVlans: the validator and the file text of /opt/fog/.fogvlans.
 *
 * #2313. The same function runs on the page and in the root daemon, so what it
 * accepts is what reaches a root-owned file. Every refusal and the accepted
 * case are pinned here, with no host behind them: the interfaces, the scopes,
 * the rows, the default route and the request address are all arguments.
 *
 *   A  the accepted add, canonical, and the input shapes
 *   B  the VLAN id, the parent name, the interface that must exist
 *   C  "<parent>.<vid>" that exists, and the address (form, network, broadcast)
 *   D  the overlap with a local network, a scope, another VLAN
 *   E  one change at a time
 *   F  a removal: the row FOG made, the default route, the request interface
 *   G  the helpers: confirmSeconds(), scopeInterfaceRefusal(),
 *      defaultRouteInterfaces(), inFlight()
 *   H  render(): the exact bytes, the second wall
 *
 * Usage: php tests/network-vlans.test.php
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

use FOG\Net\NetworkVlans as V;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkScopes.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkVlans.php';

$t = new FogChecks();

$ifaces = [
    ['name' => 'eth0', 'ipv4' => ['10.0.0.5/24'], 'fog' => true],
    ['name' => 'enp0s8', 'ipv4' => ['172.16.5.9/16'], 'fog' => false],
    ['name' => 'eth0.50', 'ipv4' => ['10.50.0.2/24'], 'fog' => false],
    ['name' => 'averylongname1', 'ipv4' => [], 'fog' => false],
    ['name' => 'nolink', 'ipv4' => [], 'fog' => false],
];
$scopes = [['network' => '192.168.100.0', 'prefix' => 24]];
$rows = [
    ['id' => 1, 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24', 'state' => 'confirmed', 'action' => 'add'],
    ['id' => 2, 'parent' => 'enp0s8', 'vid' => 41, 'address' => '172.41.0.2/24', 'state' => 'removed', 'action' => 'remove'],
];
$add = function (array $in, array $over = []) use ($ifaces, $scopes, $rows) {
    $a = $over + ['ifaces' => $ifaces, 'scopes' => $scopes, 'rows' => $rows];
    return V::validate(
        'add',
        $in + ['parent' => 'enp0s8', 'vid' => '30', 'address' => '172.30.0.2/24'],
        $a['ifaces'],
        $a['scopes'],
        $a['rows'],
        'eth0',
        ''
    );
};
$remove = function (array $in, array $over = []) use ($ifaces, $scopes, $rows) {
    $a = $over + ['ifaces' => $ifaces, 'rows' => $rows, 'route' => 'eth0', 'server' => ''];
    return V::validate('remove', $in, $a['ifaces'], $scopes, $a['rows'], $a['route'], $a['server']);
};
$err = function (array $result) {
    return $result['errors'];
};

// ---- A. the accepted add ---------------------------------------------------
$r = $add([]);
$t->check(
    'A: an add on an existing parent with a free VID and a free subnet is accepted, canonical',
    [] === $r['errors'] && ['parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24', 'name' => 'enp0s8.30'] === $r['values']
);
$r = $add(['vid' => 30, 'parent' => 'enp0s8']);
$t->check('A: the VID may be an int', [] === $r['errors'] && 30 === $r['values']['vid']);
$t->check('A: an unknown action is refused', ['action' => 'invalid'] === V::validate('edit', [], $ifaces, $scopes, $rows, '', '')['errors']);
$t->check('A: a missing field is "missing"', ['vid' => 'missing', 'address' => 'missing'] === V::validate('add', ['parent' => 'enp0s8'], $ifaces, $scopes, $rows, '', '')['errors']);
$t->check('A: a field that is not text is "invalid"', ['vid' => 'invalid'] === $err($add(['vid' => ['30']])));

// ---- B. the VLAN id and the parent -----------------------------------------
foreach (['0', '4095', '-1', '030', '3o', ' 30', '30 ', '', '99999', '1.5'] as $bad) {
    $e = $err($add(['vid' => $bad]));
    $t->check("B: the VID '$bad' is refused", isset($e['vid']) && in_array($e['vid'], ['invalid', 'missing'], true));
}
$t->check('B: VID 1 and VID 4094 are accepted', [] === $add(['vid' => '1'])['errors'] && [] === $add(['vid' => '4094'])['errors']);
$t->check('B: a parent that is not an interface of the host is "nointerface"', ['parent' => 'nointerface'] === $err($add(['parent' => 'eth9'])));
$t->check('B: a parent that is a VLAN is refused ("eth0.50")', ['parent' => 'parent_is_vlan'] === $err($add(['parent' => 'eth0.50'])));
$t->check('B: a parent with an "@" is refused as a VLAN', ['parent' => 'parent_is_vlan'] === $err($add(['parent' => 'eth0.50@eth0'])));
$t->check('B: a parent over 10 characters is refused ("averylongname1")', ['parent' => 'parent_too_long'] === $err($add(['parent' => 'averylongname1'])));
$ten = [['name' => 'abcdefghij', 'ipv4' => [], 'fog' => false]];
$t->check('B: a parent of exactly 10 characters is accepted', [] === $add(['parent' => 'abcdefghij'], ['ifaces' => $ten])['errors']);
foreach (['eth 0', "eth0\n", 'eth0;ls', 'ETH$0', "e'th"] as $bad) {
    $t->check('B: the parent ' . json_encode($bad) . ' is "invalid"', ['parent' => 'invalid'] === $err($add(['parent' => $bad])));
}

// ---- C. the interface that exists, and the address -------------------------
$t->check('C: "<parent>.<vid>" that is an interface of the host is "exists"', ['vid' => 'exists'] === $err($add(['parent' => 'eth0', 'vid' => '50'])));
$t->check('C: "<parent>.<vid>" held by a live row is "exists"', ['vid' => 'exists'] === $err($add(['vid' => '40', 'address' => '172.99.0.2/24'])));
$t->check('C: a finished row (removed) of the same pair does not block it', [] === $add(['vid' => '41', 'address' => '172.41.0.2/24'])['errors']);
foreach (['172.30.0.2', '172.30.0.2/', '172.30.0.2/7', '172.30.0.2/31', '172.30.0.2/32', '172.30.0.2/08', '172.30.0.2/24 ', "172.30.0.2/24\n", '172.30.0.256/24', '172.030.0.2/24', '172.30.0/24', 'fe80::1/64', '172.30.0.2/24/1', '172.30.0.2/ab', ''] as $bad) {
    $e = $err($add(['address' => $bad]));
    $t->check('C: the address ' . json_encode($bad) . ' is refused', isset($e['address']) && in_array($e['address'], ['invalid', 'missing'], true));
}
$t->check('C: /8 and /30 are the ends that are accepted', [] === $add(['address' => '172.30.0.2/30'])['errors'] && [] === $add(['address' => '172.30.0.2/8', 'vid' => '31'], ['ifaces' => [['name' => 'enp0s8', 'ipv4' => [], 'fog' => false]], 'scopes' => [], 'rows' => []])['errors']);
$t->check('C: the network address is "network_address"', ['address' => 'network_address'] === $err($add(['address' => '172.30.0.0/24'])));
$t->check('C: the broadcast address is "broadcast_address"', ['address' => 'broadcast_address'] === $err($add(['address' => '172.30.0.255/24'])));
$t->check('C: a /30 refuses both of its end addresses', 'network_address' === $err($add(['address' => '172.30.0.0/30']))['address'] && 'broadcast_address' === $err($add(['address' => '172.30.0.3/30']))['address']);

// ---- D. the overlaps -------------------------------------------------------
$t->check('D: a subnet that overlaps a local network is "overlaps_local"', ['address' => 'overlaps_local'] === $err($add(['address' => '10.0.0.77/24'])));
$t->check('D: a subnet that CONTAINS a local network overlaps it', ['address' => 'overlaps_local'] === $err($add(['address' => '10.1.2.3/8'])));
$t->check('D: a subnet inside a local network overlaps it', ['address' => 'overlaps_local'] === $err($add(['address' => '172.16.7.1/30'])));
$t->check('D: the network of another VLAN interface counts as local', ['address' => 'overlaps_local'] === $err($add(['address' => '10.50.0.9/24'])));
$t->check('D: a subnet that overlaps a DHCP scope is "overlaps_scope"', ['address' => 'overlaps_scope'] === $err($add(['address' => '192.168.100.1/25'])));
$t->check('D: a subnet that overlaps a live VLAN row is "overlaps_vlan"', ['address' => 'overlaps_vlan'] === $err($add(['address' => '172.40.0.77/24', 'vid' => '31'], ['ifaces' => [['name' => 'enp0s8', 'ipv4' => [], 'fog' => false]]])));
$t->check(
    'D: a finished row does not hold its subnet',
    [] === $add(['address' => '172.41.0.9/24', 'vid' => '31'])['errors']
);
$t->check('D: a subnet next to a local network does not overlap it', [] === $add(['address' => '10.0.1.5/24'])['errors']);

// ---- E. one change at a time ---------------------------------------------
foreach (['pending', 'applying', 'awaiting', 'removing'] as $state) {
    $busy = array_merge($rows, [['id' => 9, 'parent' => 'enp0s8', 'vid' => 99, 'address' => '172.99.0.2/24', 'state' => $state, 'action' => 'add']]);
    $t->check("E: a row that is $state refuses another add", ['vlans' => 'in_flight'] === $err($add([], ['rows' => $busy])));
}
$asked = array_merge($rows, [['id' => 9, 'parent' => 'enp0s8', 'vid' => 99, 'address' => '172.99.0.2/24', 'state' => 'confirmed', 'action' => 'remove']]);
$t->check('E: a confirmed row with a removal asked for is in flight', ['vlans' => 'in_flight'] === $err($add([], ['rows' => $asked])));
$t->check(
    'E: the row being validated (its id) is not another change',
    [] === V::validate('add', ['id' => 9, 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24'], $ifaces, $scopes, array_merge($rows, [['id' => 9, 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24', 'state' => 'pending', 'action' => 'add']]), 'eth0', '')['errors']
);
$many = [];
for ($i = 1; $i <= V::MAX_VLANS; $i++) {
    $many[] = ['id' => $i, 'parent' => 'enp0s8', 'vid' => 1000 + $i, 'address' => '172.' . (100 + ($i % 100)) . '.' . $i . '.2/24', 'state' => 'confirmed', 'action' => 'add'];
}
$t->check('E: the limit of rows refuses an add', ['vlans' => 'too_many'] === $err($add([], ['rows' => $many])));

// ---- F. a removal ----------------------------------------------------------
$live = array_merge($ifaces, [['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24'], 'fog' => false]]);
$r = $remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live]);
$t->check('F: a confirmed row FOG made is removable', [] === $r['errors'] && 'enp0s8.40' === $r['values']['name'] && '172.40.0.2/24' === $r['values']['address']);
$t->check('F: a name that is no row and no interface is "notfound"', ['vid' => 'notfound'] === $err($remove(['parent' => 'enp0s8', 'vid' => '77'])));
$t->check('F: an interface FOG did not make (no row) is "not_owned"', ['vid' => 'not_owned'] === $err($remove(['parent' => 'eth0', 'vid' => '50'])));
foreach (['pending', 'applying', 'awaiting', 'removing', 'rolledback', 'failed', 'removed'] as $state) {
    $other = [['id' => 1, 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24', 'state' => $state, 'action' => 'add']];
    $e = $err($remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'rows' => $other]));
    $t->check("F: a row that is $state is not removable", isset($e['vid']) && 'not_owned' === $e['vid']);
}
$t->check('F: the interface that carries the default route is "default_route"', ['vid' => 'default_route'] === $err($remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'route' => 'enp0s8.40'])));
$t->check('F: a list of default routes is read too', ['vid' => 'default_route'] === $err($remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'route' => ['eth0', 'enp0s8.40']])));
$t->check('F: another interface with the default route does not refuse it', [] === $remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'route' => ['eth0']])['errors']);
$t->check('F: the interface the request arrived on is "request_interface"', ['vid' => 'request_interface'] === $err($remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'server' => '172.40.0.2'])));
$t->check('F: a request that arrived on another interface does not refuse it', [] === $remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'server' => '10.0.0.5'])['errors']);
$t->check('F: no request address (the daemon) does not refuse it', [] === $remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'server' => ''])['errors']);
$t->check('F: a removal with a bad VID or a parent that is a VLAN is refused', ['vid' => 'invalid'] === $err($remove(['parent' => 'enp0s8', 'vid' => '0'])) && ['parent' => 'parent_is_vlan'] === $err($remove(['parent' => 'enp0s8.40', 'vid' => '1'])));
$t->check(
    'F: the daemon names the row by id, and a removal asked for is not "another change"',
    [] === V::validate('remove', ['id' => 1, 'parent' => 'enp0s8', 'vid' => 40], $live, $scopes, [['id' => 1, 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24', 'state' => 'confirmed', 'action' => 'remove']], 'eth0', '')['errors']
);
$t->check(
    'F: with another change in flight a removal is refused too',
    ['vlans' => 'in_flight'] === $err($remove(['parent' => 'enp0s8', 'vid' => '40'], ['ifaces' => $live, 'rows' => array_merge($rows, [['id' => 9, 'parent' => 'enp0s8', 'vid' => 99, 'address' => '172.99.0.2/24', 'state' => 'awaiting', 'action' => 'add']])]))
);

// ---- G. the helpers ----------------------------------------------------------
$t->check('G: confirmSeconds(): the default, the bounds, and junk', 120 === V::confirmSeconds('120') && 120 === V::confirmSeconds('') && 120 === V::confirmSeconds('abc') && 120 === V::confirmSeconds(null) && 60 === V::confirmSeconds('5') && 600 === V::confirmSeconds('9999') && 90 === V::confirmSeconds(' 90 ') && 120 === V::confirmSeconds('-5') && 120 === V::confirmSeconds('1.5'));
$t->check(
    'G: scopeInterfaceRefusal(): a FOG VLAN that is not confirmed is refused, a confirmed one and a plain interface are not',
    'vlan_unconfirmed' === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'awaiting']])
    && 'vlan_unconfirmed' === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'pending']])
    && null === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'confirmed']])
    && null === V::scopeInterfaceRefusal('eth0', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'awaiting']])
    && null === V::scopeInterfaceRefusal('eth0.9', [])
);
$t->check(
    'G: a row rolled back or removed no longer refuses a scope on that name',
    null === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'rolledback']])
    && null === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'removed']])
);
$t->check(
    'G: a failed row still refuses a scope: the interface is not back to what it was',
    'vlan_unconfirmed' === V::scopeInterfaceRefusal('enp0s8.30', [['parent' => 'enp0s8', 'vid' => 30, 'state' => 'failed']])
);
$routeHead = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n";
$route = function ($iface, $dest, $flags, $mask) {
    return "$iface\t$dest\t0100000A\t$flags\t0\t0\t100\t$mask\t0\t0\t0\n";
};
$t->check(
    'G: defaultRouteInterfaces() reads /proc/net/route: the default routes that are up, each interface once',
    ['eth0', 'wlan0'] === V::defaultRouteInterfaces(
        $routeHead . $route('eth0', '00000000', '0003', '00000000') . $route('eth0', '0000000A', '0001', '00FFFFFF')
        . $route('wlan0', '00000000', '0001', '00000000') . $route('eth0', '00000000', '0003', '00000000')
    )
    && [] === V::defaultRouteInterfaces('') && [] === V::defaultRouteInterfaces($routeHead)
    && [] === V::defaultRouteInterfaces($routeHead . $route('eth0', '0000000A', '0001', '00FFFFFF'))
    && [] === V::defaultRouteInterfaces($routeHead . $route('eth0', '00000000', '0002', '00000000'))
    && [] === V::defaultRouteInterfaces($routeHead . $route('eth0', '00000000', '0003', '00FFFFFF'))
    && ['enp0s8.40'] === V::defaultRouteInterfaces($routeHead . $route('enp0s8.40', '00000000', '0001', '00000000'))
    && [] === V::defaultRouteInterfaces($routeHead . $route('eth0;ls', '00000000', '0003', '00000000'))
);
$t->check(
    'G: inFlight()',
    V::inFlight(['state' => 'pending']) && V::inFlight(['state' => 'awaiting']) && V::inFlight(['state' => 'confirmed', 'action' => 'remove'])
    && !V::inFlight(['state' => 'confirmed', 'action' => 'add']) && !V::inFlight(['state' => 'removed', 'action' => 'remove']) && !V::inFlight(['state' => 'rolledback'])
);
$t->check('G: interfaceName()', 'eth0.30' === V::interfaceName('eth0', 30));

// ---- H. render() -----------------------------------------------------------
$lines = [
    ['verb' => 'keep', 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24'],
    ['verb' => 'add', 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24'],
];
$t->check(
    'H: the exact bytes of an apply',
    "# FOG VLAN interfaces. Written by FOGNetworkServices. Do not edit.\nop apply\ntimeout 120\nvlan keep enp0s8 40 172.40.0.2/24\nvlan add enp0s8 30 172.30.0.2/24\n" === V::render('apply', 120, $lines)
);
$t->check('H: the exact bytes of a confirm: no timeout, no row', "# FOG VLAN interfaces. Written by FOGNetworkServices. Do not edit.\nop confirm\n" === V::render('confirm', 0, []));
$t->check('H: the timeout is held to the bounds', false !== strpos(V::render('apply', 5, []), "timeout 60\n") && false !== strpos(V::render('apply', 5000, []), "timeout 600\n"));
$t->check('H: an op that is not confirm is apply', false !== strpos(V::render("confirm\nvlan add x 1 1.2.3.4/24", 0, []), "op apply\n"));
$second = [
    ['verb' => 'add', 'parent' => 'eth0 x', 'vid' => 30, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => "eth0\nvlan add evil 1 1.1.1.1/24", 'vid' => 30, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => 'averylongname1', 'vid' => 30, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => 'eth1', 'vid' => 0, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => 'eth1', 'vid' => 4095, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => 'eth1', 'vid' => 30, 'address' => '172.30.0.2/31'],
    ['verb' => 'add', 'parent' => 'eth1', 'vid' => 30, 'address' => "172.30.0.2/24\n"],
    ['verb' => 'add', 'parent' => 'eth1', 'vid' => 30, 'address' => '172.030.0.2/24'],
    ['verb' => 'del', 'parent' => 'eth1', 'vid' => 30, 'address' => '172.30.0.2/24'],
    ['verb' => 'add', 'parent' => "eth'1", 'vid' => 30, 'address' => '172.30.0.2/24'],
    ['verb' => 'remove', 'parent' => 'eth1', 'vid' => 31, 'address' => '172.31.0.2/24'],
];
$t->check(
    'H: a row that fails the contract is left out, and only the good one is written',
    "# FOG VLAN interfaces. Written by FOGNetworkServices. Do not edit.\nop apply\ntimeout 120\nvlan remove eth1 31 172.31.0.2/24\n" === V::render('apply', 120, $second)
);
$t->check('H: no written value holds a quote or a line break beyond the line ends', 0 === preg_match("/['\"\\r]/", V::render('apply', 120, $second)));
$t->check('H: the same input gives the same bytes', V::render('apply', 120, $lines) === V::render('apply', 120, $lines));

// ---- I. the VLAN devices of the kernel -----------------------------------------
$cfg = "VLAN Dev name\t | VLAN ID\nName-Type: VLAN_NAME_TYPE_RAW_PLUS_VID_NO_PAD\neth0.30        | 30  | eth0\nvlan5          | 5  | enp0s8\n";
$t->check(
    'I: vlanDevices() reads /proc/net/vlan/config: the name column of each row, whatever the name',
    ['eth0.30', 'vlan5'] === V::vlanDevices($cfg) && [] === V::vlanDevices('') && [] === V::vlanDevices("garbage\n; rm -rf /\n")
);
$t->check(
    'I: a parent that the kernel lists as a VLAN device is "parent_is_vlan", though its name has no dot',
    'parent_is_vlan' === (V::validate('add', ['parent' => 'vlan5', 'vid' => '30', 'address' => '172.30.0.2/24'], array_merge($ifaces, [['name' => 'vlan5', 'ipv4' => [], 'fog' => false]]), $scopes, $rows, 'eth0', '', V::vlanDevices($cfg))['errors']['parent'] ?? '')
);
$t->check(
    'I: and without the kernel list, the same name is a legal parent',
    [] === V::validate('add', ['parent' => 'vlan5', 'vid' => '30', 'address' => '172.30.0.2/24'], array_merge($ifaces, [['name' => 'vlan5', 'ipv4' => [], 'fog' => false]]), $scopes, $rows, 'eth0', '')['errors']
);

// ---- J. a confirmed VLAN that stays: validateKeep() -----------------------------------
$keepRow = ['id' => 1, 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24', 'state' => 'confirmed', 'action' => 'add'];
$withOwn = array_merge($ifaces, [['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24'], 'fog' => false]]);
$t->check(
    'J: a VLAN that is fine stays, though its own interface holds its subnet',
    [] === V::validateKeep($keepRow, $withOwn, $scopes, [])
);
$t->check(
    'J: a parent that is gone is "nointerface"',
    'nointerface' === (V::validateKeep(['parent' => 'gone9'] + $keepRow, $withOwn, $scopes, [])['parent'] ?? '')
);
$t->check(
    'J: a parent that is a VLAN, by name or by the kernel list, is "parent_is_vlan"',
    'parent_is_vlan' === (V::validateKeep(['parent' => 'eth0.50'] + $keepRow, $withOwn, $scopes, [])['parent'] ?? '')
    && ['parent' => 'parent_is_vlan'] === V::validateKeep($keepRow, $withOwn, $scopes, [], ['enp0s8'])
);
$t->check(
    'J: a subnet that now overlaps a local network, a DHCP scope or another VLAN is refused, by its own code',
    ['address' => 'overlaps_local'] === V::validateKeep($keepRow, array_merge($withOwn, [['name' => 'eth2', 'ipv4' => ['172.40.1.1/16'], 'fog' => false]]), $scopes, [])
    && ['address' => 'overlaps_scope'] === V::validateKeep($keepRow, $withOwn, [['network' => '172.40.0.0', 'prefix' => 24]], [])
    && ['address' => 'overlaps_vlan'] === V::validateKeep($keepRow, $withOwn, $scopes, [['id' => 2, 'parent' => 'enp0s8', 'vid' => 41, 'address' => '172.40.0.9/16', 'state' => 'confirmed', 'action' => 'add']])
);
$t->check(
    'J: a direct scope served on the VLAN itself is its own scope, not an overlap; the same subnet on another interface still is',
    [] === V::validateKeep($keepRow, $withOwn, [['network' => '172.40.0.0', 'prefix' => 24, 'interface' => 'enp0s8.40']], [])
    && ['address' => 'overlaps_scope'] === V::validateKeep($keepRow, $withOwn, [['network' => '172.40.0.0', 'prefix' => 24, 'interface' => 'eth1']], [])
);
$t->check(
    'J: a finished row is not "another VLAN"',
    [] === V::validateKeep($keepRow, $withOwn, $scopes, [['id' => 2, 'parent' => 'enp0s8', 'vid' => 41, 'address' => '172.40.0.9/16', 'state' => 'removed', 'action' => 'remove']])
);
$t->check(
    'J: a row with a bad VID or address is refused ("invalid")',
    ['vid' => 'invalid'] === V::validateKeep(['vid' => 4095] + $keepRow, $withOwn, $scopes, [])
    && ['address' => 'invalid'] === V::validateKeep(['address' => 'x'] + $keepRow, $withOwn, $scopes, [])
);
$t->check(
    'K: the mask and the overlap are the scopes class\'s own, one place',
    0xFFFFFF00 === FOG\Net\NetworkScopes::maskOf(24) && true === FOG\Net\NetworkScopes::overlaps(ip2long('10.0.0.0'), 0xFF000000, ip2long('10.1.0.0'), 0xFFFF0000)
    && false === FOG\Net\NetworkScopes::overlaps(ip2long('10.0.0.0'), 0xFFFFFF00, ip2long('10.0.1.0'), 0xFFFFFF00)
);

$t->finish();
