<?php
/**
 * The VLANs page (#2313 phase 2): what it refuses, who may use it, and what it
 * prints.
 *
 * NetworkManagement::vlanRequest() is the page's decision. It reads nothing
 * and writes nothing, so this test DRIVES it for every refusal: the typed
 * name, the interface the administrator's own request arrived on, a removal
 * only of a confirmed row, a confirmation only of an awaiting row. The handler
 * itself (netvlansPost()) reads php://input through filter_input() and ends
 * in exit, which a CLI test cannot drive, so what it does around the decision
 * is pinned in its source: the permission is checked before anything is read,
 * and the decision gets the request address and the default routes.
 *
 *   A  an add, through the real validator
 *   B  a removal: the typed name, the request interface, the default route
 *   C  a removal only of a confirmed row; a confirmation only of an awaiting one
 *   D  network.vlan for the GET, the POST, and the menu entry
 *   E  the handler's own gates, and the audit rows
 *   F  the rows of the list and what each one allows, the table and the dialogs
 *   G  a message for every code
 *   H  the script
 *
 * Usage: php tests/network-vlans-page.test.php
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

use FOG\Auth\Authorization;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-vlans-page');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$pageSrc = $src('src/Pages/NetworkManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- The server the checks run against ------------------------------------
$iface = function ($name, array $v4 = []) {
    return ['name' => $name, 'mac' => '', 'up' => true, 'ipv4' => $v4, 'ipv6' => [], 'fog' => false];
};
$interfaces = [
    $iface('eth0', ['10.0.0.5/24']),
    $iface('enp0s8'),
    $iface('enp0s8.40', ['172.40.0.2/24']),
];
$routes = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
    . "eth0\t00000000\t0100000A\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
$vlanConfig = "VLAN Dev name\t | VLAN ID\nName-Type: VLAN_NAME_TYPE_RAW_PLUS_VID_NO_PAD\nenp0s8.40 | 40 | enp0s8\n";
$row = function ($id, $vid, $state, $action = 'add') {
    return [
        'id' => $id, 'parent' => 'enp0s8', 'vid' => $vid, 'address' => '172.' . $vid . '.0.2/24',
        'state' => $state, 'action' => $action, 'confirm' => false, 'deadline' => null,
        'message' => '', 'createdBy' => 1, 'createdAt' => '2026-12-02 00:00:00', 'updatedAt' => null,
    ];
};
$rows = [$row(1, 40, 'confirmed')];
$env = [
    'supported' => true,
    'interfaces' => $interfaces,
    'scopes' => [],
    'routes' => $routes,
    'vlanConfig' => $vlanConfig,
    'serverAddress' => '192.168.1.1',
];
$ask = function ($action, array $input, ?array $r = null, array $e = []) use ($rows, $env) {
    return NetworkManagement::vlanRequest($action, $input, $r ?? $rows, $e + $env);
};
$codes = function (array $res) {
    return $res['errors'];
};

// ---- A. An add --------------------------------------------------------------
$res = $ask('add', ['parent' => 'enp0s8', 'vid' => '50', 'address' => '172.50.0.2/24']);
$t->check(
    'A: a good add goes ahead with the canonical values',
    200 === $res['status'] && [] === $res['errors'] && 'enp0s8.50' === $res['values']['name']
    && '172.50.0.2/24' === $res['values']['address']
);
$t->check(
    'A: a system with neither netplan nor NetworkManager refuses an add',
    ['vlans' => 'unsupported'] === $codes($ask('add', ['parent' => 'enp0s8', 'vid' => '50', 'address' => '172.50.0.2/24'], null, ['supported' => false]))
);
$t->check(
    'A: a VLAN device is no parent, whatever its name',
    ['parent' => 'parent_is_vlan'] === $codes($ask('add', ['parent' => 'enp0s8.40', 'vid' => '50', 'address' => '172.50.0.2/24']))
);
$res = $ask('add', ['parent' => 'enp0s8', 'vid' => '5000', 'address' => '172.50.0.2']);
$t->check(
    'A: a bad VLAN ID and a bad address are refused with a 422 and one code each',
    422 === $res['status'] && ['vid' => 'invalid', 'address' => 'invalid'] === $res['errors']
);
$t->check(
    'A: an add on top of a live VLAN of the same pair is refused as existing',
    ['vid' => 'exists'] === $codes($ask('add', ['parent' => 'enp0s8', 'vid' => '40', 'address' => '172.99.0.2/24']))
);

// ---- B. A removal -----------------------------------------------------------
$res = $ask('remove', ['id' => '1', 'typed' => 'enp0s8.40']);
$t->check(
    'B: a removal with the exact name, off the interface, goes ahead with its row',
    200 === $res['status'] && [] === $res['errors'] && 1 === $res['row']['id']
);
foreach (['' => 'empty', 'enp0s8.40 ' => 'a trailing space', ' enp0s8.40' => 'a leading space',
    'ENP0S8.40' => 'other case', 'enp0s8' => 'the parent only', 'enp0s8.4' => 'a prefix'] as $typed => $why) {
    $t->check(
        "B: a typed name that is $why is refused",
        ['typed' => 'name_mismatch'] === $codes($ask('remove', ['id' => '1', 'typed' => (string)$typed]))
    );
}
$t->check(
    'B: a removal with no typed name at all is refused',
    ['typed' => 'name_mismatch'] === $codes($ask('remove', ['id' => '1']))
);
$res = $ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['serverAddress' => '172.40.0.2']);
$t->check(
    'B: a request that arrived on the interface being removed is refused',
    422 === $res['status'] && ['vid' => 'request_interface'] === $res['errors']
);
$t->check(
    'B: a request that arrived on another interface is not',
    [] === $codes($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['serverAddress' => '10.0.0.5']))
);
$t->check(
    'B: with no request address the removal is refused, not waved through',
    ['vid' => 'request_unknown'] === $codes($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['serverAddress' => '']))
);
$t->check(
    'B: a dual-stack address (::ffff:a.b.c.d) is the IPv4 address, so the check still sees it',
    '172.40.0.2' === NetworkManagement::vlanRequestIpv4('::ffff:172.40.0.2')
    && '10.0.0.5' === NetworkManagement::vlanRequestIpv4('10.0.0.5')
    && '' === NetworkManagement::vlanRequestIpv4(null)
    && '' === NetworkManagement::vlanRequestIpv4(false)
);
$t->check(
    'B: an IPv6 address is no IPv4 address, so a removal from an IPv6 session fails closed',
    '' === NetworkManagement::vlanRequestIpv4('2001:db8::1') && '' === NetworkManagement::vlanRequestIpv4('::1')
    && '' === NetworkManagement::vlanRequestIpv4('::ffff:2001:db8::1') && '' === NetworkManagement::vlanRequestIpv4('300.1.1.1')
    && '172.40.0.2' === NetworkManagement::vlanRequestIpv4('::FFFF:172.40.0.2')
    && ['vid' => 'request_unknown'] === $codes($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['serverAddress' => NetworkManagement::vlanRequestIpv4('2001:db8::1')]))
);
$t->check(
    'B: a refused removal or confirmation carries its row, so the audit row names the interface',
    1 === ($ask('remove', ['id' => '1', 'typed' => 'x'])['row']['id'] ?? 0)
    && 1 === ($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['serverAddress' => '172.40.0.2'])['row']['id'] ?? 0)
    && 2 === ($ask('remove', ['id' => '2', 'typed' => 'enp0s8.41'], [$row(2, 41, 'failed')])['row']['id'] ?? 0)
    && 2 === ($ask('confirm', ['id' => '2'], [$row(2, 41, 'confirmed')])['row']['id'] ?? 0)
    && null === $ask('remove', ['id' => '9', 'typed' => 'x'])['row']
);
$t->check(
    'B: when the default route cannot be read the removal is refused',
    ['vid' => 'route_unknown'] === $codes($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['routes' => null]))
);
$viaVlan = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
    . "enp0s8.40\t00000000\t0100000A\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
$t->check(
    'B: the interface that carries the default route is not removed',
    ['vid' => 'default_route'] === $codes($ask('remove', ['id' => '1', 'typed' => 'enp0s8.40'], null, ['routes' => $viaVlan]))
);

// ---- C. Only the right state ------------------------------------------------
foreach (['pending', 'applying', 'awaiting', 'removing', 'rolledback', 'failed', 'removed'] as $state) {
    $t->check(
        "C: a row that is $state is not removed",
        ['id' => 'not_confirmed'] === $codes($ask('remove', ['id' => '2', 'typed' => 'enp0s8.41'], [$row(2, 41, $state)]))
    );
}
$t->check(
    'C: a confirmed row with a removal already asked for is not removed again',
    ['id' => 'not_confirmed'] === $codes($ask('remove', ['id' => '2', 'typed' => 'enp0s8.41'], [$row(2, 41, 'confirmed', 'remove')]))
);
$t->check(
    'C: a row that does not exist is a 404',
    404 === $ask('remove', ['id' => '9', 'typed' => 'x'])['status'] && 404 === $ask('confirm', ['id' => '9'])['status']
);
$awaiting = [$row(2, 41, 'awaiting')];
$res = $ask('confirm', ['id' => '2'], $awaiting);
$t->check('C: an awaiting row is confirmed', 200 === $res['status'] && 2 === $res['row']['id']);
$t->check(
    'C: an awaiting removal is confirmed too',
    200 === $ask('confirm', ['id' => '2'], [$row(2, 41, 'awaiting', 'remove')])['status']
);
foreach (['pending', 'applying', 'confirmed', 'removing', 'rolledback', 'failed', 'removed'] as $state) {
    $t->check(
        "C: a row that is $state is not confirmed",
        ['id' => 'not_awaiting'] === $codes($ask('confirm', ['id' => '2'], [$row(2, 41, $state)]))
    );
}
$res = $ask('merge', ['id' => '1']);
$t->check('C: an action the page does not know is a 400', 400 === $res['status'] && ['action' => 'invalid'] === $res['errors']);

// ---- D. network.vlan --------------------------------------------------------
$t->check(
    'D: the page and its POST resolve to network.vlan',
    'network.vlan' === Authorization::resolvePagePermission('network', 'netvlans', false)
    && 'network.vlan' === Authorization::resolvePagePermission('network', 'netvlans', true)
);
$as = function ($perms, $perm) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    return Authorization::can($perm, 1);
};
$t->check(
    'D: settings.view and settings.edit do not open it',
    !$as(['settings.view', 'settings.edit', 'settings.*'], 'network.vlan')
);
$t->check(
    'D: network.vlan opens it, and so does *',
    $as(['network.vlan'], 'network.vlan') && $as(['*'], 'network.vlan')
);
// The menu entry, as the permission filter of FOGPage::subMenu() sees it.
$menuPerm = Authorization::resolvePagePermission('network', 'netvlans', false);
$t->check(
    'D: the VLANs menu entry is kept for network.vlan and dropped for settings.*',
    $as(['network.vlan'], $menuPerm) && !$as(['settings.*'], $menuPerm)
    && $as(['settings.view'], Authorization::resolvePagePermission('network', 'netscopes', false))
);
foreach (['src/Base/FOGPage.php', 'src/Hooks/SubMenuData.php'] as $file) {
    $t->check(
        "D: $file lists VLANs in the network menu",
        1 === preg_match(
            "/case 'network':.*?'netscopes' => _\('DHCP Scopes'\),\s*'nettopology' => _\('Network Topology'\),\s*'netrelay' => _\('Routing and Relay'\),\s*'netpxe' => _\('PXE Health'\),\s*'netvlans' => _\('VLANs'\),/s",
            $src($file)
        )
    );
}

// ---- E. The handlers' own gates ---------------------------------------------
$post = methodBody($pageSrc, 'netvlansPost');
$get = methodBody($pageSrc, 'netvlans');
$t->check('E: the write checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'E: the write checks network.vlan itself, before it reads anything',
    '' !== $post && false !== strpos($post, "Authorization::refuses('network.vlan')")
    && strpos($post, "Authorization::refuses('network.vlan')") < strpos($post, 'filter_input(')
    && strpos($post, "Authorization::refuses('network.vlan')") < strpos($post, 'new NetworkVlanManager()')
    && false !== strpos($post, 'HTTP_FORBIDDEN')
);
$t->check(
    'E: the page checks network.vlan itself, before it reads a row',
    '' !== $get && false !== strpos($get, "Authorization::refuses('network.vlan')")
    && strpos($get, "Authorization::refuses('network.vlan')") < strpos($get, 'new NetworkVlanManager()')
    && false !== strpos($get, 'HTTP_FORBIDDEN')
);
$t->check(
    'E: the list answers only after the authorization and CSRF check',
    false !== strpos($get, 'self::checkAuthAndCSRF()')
    && false !== strpos($get, "Authorization::refuses('network.vlan')")
    && strpos($get, 'self::checkAuthAndCSRF()') < strpos($get, "Authorization::refuses('network.vlan')")
);
$t->check(
    'E: the write reads with filter_input(), never $_REQUEST or $_POST',
    false === strpos($post, '$_REQUEST') && false === strpos($post, '$_POST')
    && false === strpos($get, '$_REQUEST') && false === strpos($get, '$_GET')
);
$envSrc = methodBody($pageSrc, '_vlanEnv');
$t->check(
    'E: the write decides with vlanRequest(), given the environment of now',
    false !== strpos($post, 'self::vlanRequest(') && false !== strpos($post, '$this->_vlanEnv()')
);
$t->check(
    'E: the environment reads SERVER_ADDR with filter_input(INPUT_SERVER)',
    1 === preg_match("/filter_input\(\s*INPUT_SERVER,\s*'SERVER_ADDR'\s*\)/", $envSrc)
    && false !== strpos($envSrc, 'self::vlanRequestIpv4(')
);
$t->check(
    'E: the environment holds the default routes and the interfaces',
    false !== strpos($envSrc, 'NetworkServiceRunner::defaultRoutes()')
    && false !== strpos($envSrc, '(new NetworkServices())->interfaces()')
);
$decide = methodBody($pageSrc, 'vlanRequest');
$t->check(
    'E: the decision gives the validator the request address and the default routes',
    false !== strpos($decide, "(string)\$env['serverAddress'],\n")
    && false !== strpos($decide, "NetworkVlans::defaultRouteInterfaces((string)\$env['routes'])")
);
$t->check(
    'E: the write stores through the manager only: add(), requestRemove(), requestConfirm()',
    false !== strpos($post, '$manager->add($values, $userId)')
    && false !== strpos($post, '$manager->requestRemove($row[\'id\'])')
    && false !== strpos($post, '$manager->requestConfirm($row[\'id\'])')
    && false !== strpos($post, 'NetworkVlanManager::duplicateField($ex)')
);
$t->check(
    'E: a request and a refusal each write an audit row, with the existing constants',
    1 === substr_count($post, 'Audit::VLAN_REQUESTED') && 1 === substr_count($post, 'Audit::VLAN_REFUSED')
    && false !== strpos($post, "(in_array(\$action, self::VLAN_ACTIONS, true) ? \$action : 'invalid')")
    && false !== strpos(methodBody($pageSrc, 'vlanRequest'), 'in_array($action, self::VLAN_ACTIONS, true)')
    && 1 === preg_match("/const VLAN_ACTIONS = \['add', 'remove', 'confirm'\];/", $pageSrc)
    && false !== strpos($post, 'NetworkAuditRows::vlan($type, (array)$row, $text, $outcome)')
    && false !== strpos($src('src/Net/NetworkAuditRows.php'), "'permission' => 'network.vlan'")
    && 1 === preg_match('/const VLAN_REQUESTED/', $src('src/Audit/Audit.php'))
);

// ---- F. The rows of the list, the table and the dialogs ---------------------
$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$listRows = new \ReflectionMethod(NetworkManagement::class, '_vlanRows');
$listRows->setAccessible(true);
$evil = $row(7, 70, 'failed');
$evil['parent'] = '<script>p</script>';
$evil['address'] = '"><img src=x>';
$evil['message'] = '<b onclick=1>m</b>';
$soon = $row(8, 80, 'awaiting');
$soon['deadline'] = gmdate('Y-m-d H:i:s', time() + 3600);
$sent = ['id' => 9, 'confirm' => true] + $soon;
$listed = $listRows->invoke(
    $page,
    [$evil, $row(1, 40, 'confirmed'), $soon, $row(3, 43, 'confirmed', 'remove'), $sent]
);
$t->check(
    'F: a row holds the plain values, which the script escapes',
    ['<script>p</script>', '"><img src=x>', '<b onclick=1>m</b>']
    === [$listed[0]['parent'], $listed[0]['address'], $listed[0]['message']]
);
$t->check(
    'F: a row has these keys, and the VLAN ID is a number',
    ['id', 'name', 'parent', 'vid', 'address', 'addressSort', 'state', 'action', 'message', 'left', 'mayConfirm', 'mayRemove']
    === array_keys($listed[1]) && 40 === $listed[1]['vid'] && 1 === $listed[1]['id']
);
$t->check(
    'F: only an awaiting row with no stored confirmation may be confirmed',
    [false, false, true, false, false] === array_column($listed, 'mayConfirm')
);
$t->check(
    'F: only a confirmed add may be removed',
    [false, true, false, false, false] === array_column($listed, 'mayRemove')
);
$t->check(
    'F: an awaiting row has its seconds left, and another row has none',
    is_int($listed[2]['left']) && $listed[2]['left'] > 0 && null === $listed[1]['left']
);
$t->check(
    'F: an awaiting row with no deadline, or with a bad one, has 0 seconds left',
    [0, 0] === array_column(
        $listRows->invoke($page, [$row(2, 41, 'awaiting'), ['deadline' => 'never'] + $row(2, 41, 'awaiting')]),
        'left'
    )
);
$t->check(
    'F: the interface name is "<parent>.<vid>" in the row, for the Remove dialog',
    'enp0s8.40' === $listed[1]['name']
);
$t->check(
    'F: the address sorts by its value without the prefix length, and no address is empty',
    '4ac280002' === $listed[1]['addressSort']
    && '' === $listRows->invoke($page, [['address' => ''] + $row(2, 41, 'failed')])[0]['addressSort']
);
$table = new \ReflectionMethod(NetworkManagement::class, '_vlansTable');
$table->setAccessible(true);
$withAdd = (string)$table->invoke($page, true);
$noAdd = (string)$table->invoke($page, false);
$t->check(
    'F: Add VLAN is there only when FOG can add one, and Remove selected always',
    1 === substr_count($withAdd, 'id="vlanAdd"') && 0 === substr_count($noAdd, 'id="vlanAdd"')
    && 1 === substr_count($withAdd, 'id="vlanRemove"') && 1 === substr_count($noAdd, 'id="vlanRemove"')
);
$t->check(
    'F: the yellow line starts hidden, with a whole sentence for each text of the script',
    1 === preg_match('/<div class="alert alert-warning d-none" id="vlansWaiting"([^>]*)>/', $withAdd, $m)
    && false !== strpos($m[1], 'data-add="The new VLAN %s waits for confirmation."')
    && false !== strpos($m[1], 'data-remove="The removal of %s waits for confirmation."')
    && false !== strpos($m[1], 'data-left="Seconds left to confirm: %d"')
    && false !== strpos($m[1], 'data-poll-error="The list could not be refreshed. FOG tries again."')
);
$parents = NetworkManagement::vlanParents($interfaces, ['enp0s8.40']);
$t->check(
    'F: the parent select offers physical interfaces only',
    ['eth0', 'enp0s8'] === array_column($parents, 'name')
);
$addModal = methodBody($pageSrc, '_vlanAddModal');
// The real modal, rendered: the red flags are text the administrator reads.
$render = new \ReflectionMethod(NetworkManagement::class, '_vlanAddModal');
$render->setAccessible(true);
$modalHtml = html_entity_decode((string)$render->invoke($page), ENT_QUOTES, 'UTF-8');
$t->check(
    'F: the add modal carries the red flags in an alert-danger box',
    1 === preg_match('/<div class="alert alert-danger">.*?Check before you apply:.*?<\/div>/s', $modalHtml, $box)
    && false !== strpos($box[0], 'The switch port must be a trunk that carries this VLAN.')
    && false !== strpos($box[0], 'An untrusted port can expose FOG to that network.')
    && false !== strpos($box[0], 'The native or untagged VLAN of the switch port must stay the same, or the untagged traffic of this server stops.')
    && false !== strpos($box[0], 'A DHCP scope on this interface starts serving as soon as the VLAN is confirmed.')
    && false !== strpos($box[0], 'If FOG cannot be reached on its own address after the change, do nothing: the server undoes the change by itself.')
    && false !== strpos($modalHtml, 'id="vlan-parent"') && false !== strpos($modalHtml, 'id="vlan-vid"')
    && false !== strpos($modalHtml, 'id="vlan-address"')
);
// The red flag about the administrator's own address.
$warn = new \ReflectionMethod(NetworkManagement::class, '_vlanClientWarning');
$warn->setAccessible(true);
$named = html_entity_decode((string)$warn->invoke($page, '10.1.20.50'), ENT_QUOTES, 'UTF-8');
$unnamed = html_entity_decode((string)$warn->invoke($page, ''), ENT_QUOTES, 'UTF-8');
$t->check(
    'F: the red flag names the address the administrator connects from',
    false !== strpos($named, 'You are connected from 10.1.20.50.')
    && false !== strpos($named, 'the server replies to you can leave through the new VLAN and your session can drop')
    && false !== strpos($named, 'Confirm from a computer on another subnet.')
);
$t->check(
    'F: with no known IPv4 address the red flag is the same warning without an address',
    false === strpos($unnamed, 'You are connected from') && false === strpos($unnamed, '%s')
    && false !== strpos($unnamed, 'If the new subnet contains the address you connect from')
    && false !== strpos($unnamed, 'Confirm from a computer on another subnet.')
);
$t->check(
    'F: the address is escaped',
    false === strpos((string)$warn->invoke($page, '<b onclick=1>x</b>'), '<b')
    && false !== strpos((string)$warn->invoke($page, '<b onclick=1>x</b>'), '&lt;b')
);
$t->check(
    'F: the add modal carries the red flag, built from REMOTE_ADDR through the IPv4 normalizer',
    false !== strpos($addModal, "\$this->_vlanClientWarning(")
    && 1 === preg_match("/vlanRequestIpv4\(filter_input\(INPUT_SERVER, 'REMOTE_ADDR'\)\)/", $addModal)
    && false !== strpos($modalHtml, 'Confirm from a computer on another subnet.')
);
$t->check(
    'F: the page shows the unsupported message and no Add button without netplan or NetworkManager',
    false !== strpos($get, "\$this->_netVlanError('unsupported')")
    && 1 === preg_match("/VLANs are not supported on this system: FOG manages '/", methodBody($pageSrc, '_netVlanError'))
    && 1 === substr_count($pageSrc, 'VLANs are not supported on this system')
    && false !== strpos($get, '$this->_vlansTable($supported)')
    && 1 === preg_match('/if \(\$supported\) \{\s*\$modals \.= \$this->_vlanAddModal\(\);/', $get)
    && false !== strpos(methodBody($pageSrc, 'vlanSupported'), "is_dir('/etc/netplan')")
    && false !== strpos(methodBody($pageSrc, 'vlanSupported'), "'/usr/bin/nmcli'")
    && false !== strpos(methodBody($pageSrc, 'vlanSupported'), "'/bin/nmcli'")
);
// The page's test must match the root script's: an /etc/netplan directory
// without the netplan binary, or nmcli with NetworkManager stopped, is not
// supported (apply-vlan.sh exits 3 there, after the request was stored).
$t->check(
    'F: netplan needs its binary, systemd-run and systemctl; NetworkManager must be running',
    1 === preg_match(
        "/\\\$netplan = is_dir\('\/etc\/netplan'\)\s*&& \\\$any\(\['\/usr\/sbin\/netplan'[^;]*?\]\)"
        . "\s*&& \\\$any\(\['\/usr\/bin\/systemd-run'[^;]*?\]\)\s*&& \\\$any\(\['\/usr\/bin\/systemctl'[^;]*?\]\);/",
        methodBody($pageSrc, 'vlanSupported')
    )
    && 1 === preg_match("/nmcli'\]\)\s*&& is_dir\('\/run\/NetworkManager'\);/", methodBody($pageSrc, 'vlanSupported'))
    && false !== strpos(methodBody($pageSrc, 'vlanSupported'), 'return $netplan || $nm;')
);
$t->check(
    'F: Add and Apply are btn-primary float-end, Remove is btn-danger float-end like the other delete modals, the dismiss buttons are btn-outline-secondary float-start',
    false !== strpos(methodBody($pageSrc, '_vlansTable'), "'btn btn-primary float-end'")
    && false !== strpos($addModal, "'btn btn-primary float-end'")
    && false !== strpos(methodBody($pageSrc, '_vlanRemoveModal'), "'btn btn-danger float-end'")
    && 2 === substr_count($addModal . methodBody($pageSrc, '_vlanRemoveModal'), "'btn btn-outline-secondary float-start'")
);

// ---- G. A message for every code --------------------------------------------
$doc = $src('src/Net/NetworkVlans.php');
$codeList = [];
if (preg_match('/A code is (invalid.*?)\n     \*\//s', $doc, $m)) {
    $list = (string)preg_replace('/[\s*]+/', ' ', $m[1]);
    foreach (preg_split('/[\s,.]+/', $list) as $word) {
        if (preg_match('/^[a-z_]+$/', $word) && !in_array($word, ['or', 'a', 'is', 'code'], true)) {
            $codeList[$word] = true;
        }
    }
}
// What the validator assigns, read from its code and not its docblock.
preg_match_all("/(?:errors\[[^\]]+\]\s*(?:\?\?\s*[^=]*)?=|return\s+|\\\$code\s*=)\s*'([a-z_]+)'/", $doc, $mm);
foreach ($mm[1] as $word) {
    // vlan_unconfirmed is the answer of scopeInterfaceRefusal(), a message of the scopes page.
    if (!in_array($word, ['add', 'remove', 'apply', 'confirm', 'recover', 'confirmed', 'rolledback', 'removed', 'failed', 'vlan_unconfirmed'], true)) {
        $codeList[$word] = true;
    }
}
$codeList += ['missing' => true, 'notfound' => true];
$t->check('G: the validator names its codes (found ' . count($codeList) . ')', count($codeList) >= 17);
$error = new \ReflectionMethod(NetworkManagement::class, '_netVlanError');
$error->setAccessible(true);
$fallback = $error->invoke($page, 'no_such_code');
$errBody = methodBody($pageSrc, '_netVlanError');
$unmapped = [];
foreach (array_keys($codeList) as $code) {
    $text = $error->invoke($page, $code);
    if ('' === $text || ($text === $fallback && false === strpos($errBody, "case '$code':"))) {
        $unmapped[] = $code;
    }
}
$t->check(
    'G: every validator code and every page code has its own message'
    . ([] === $unmapped ? '' : ' (missing: ' . implode(', ', $unmapped) . ')'),
    [] === $unmapped
);
$pageCodes = ['name_mismatch', 'not_confirmed', 'not_awaiting', 'expired', 'route_unknown', 'request_unknown', 'unsupported'];
$bad = [];
foreach ($pageCodes as $code) {
    if (false === strpos($errBody, "case '$code':")) {
        $bad[] = $code;
    }
}
$t->check('G: the codes of the page have a case each' . ([] === $bad ? '' : ' (missing: ' . implode(', ', $bad) . ')'), [] === $bad);

// ---- H. The script ----------------------------------------------------------
$jsPath = $web . '/management/js/fog/network/fog.network.netvlans.js';
$t->check('H: the script exists, named by the fog.<node>.<sub>.js convention', is_file($jsPath));
$js = $src('management/js/fog/network/fog.network.netvlans.js');
$t->check(
    'H: it posts to sub=netvlans and holds add, remove and confirm',
    false !== strpos($js, 'sub=netvlans') && false !== strpos($js, '#vlanSave')
    && false !== strpos($js, "action: 'remove'") && false !== strpos($js, "action: 'confirm'")
);
$t->check(
    'H: the poll is a setInterval, guarded on its own grid, and there is no setTimeout chain',
    false !== strpos($js, 'setInterval(') && false === strpos($js, 'setTimeout')
    && 1 === preg_match('/setInterval\(function\(\) \{\s*if \(!document\.querySelector\(GRID\)\) \{\s*clearInterval\(timer\);\s*return;/', $js)
    && 1 === preg_match("/function refresh\(\) \{\s*if \(busy \|\| !document\.querySelector\(GRID\)\)/", $js)
);
$t->check(
    'H: it polls every 3 seconds, and only while a row is not finished',
    false !== strpos($js, 'POLL_SECONDS = 3') && false !== strpos($js, 'if (pending && ticks % POLL_SECONDS === 0)')
);
$t->check(
    'H: Remove is disabled until the typed name equals the interface name',
    false !== strpos($js, "prop('disabled', \$(this).val() !== removeName)")
    && false !== strpos($js, "typed: \$('#vlan-typed').val()")
);

$t->finish();
