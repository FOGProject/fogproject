<?php
/**
 * The Routing and Relay page (#2313): its menu entry, its permission, and
 * what it prints.
 *
 * NetworkManagement::_relayView() is the page's markup. It reads nothing, so
 * this test DRIVES it with fixture scopes, leases and routing text, the way the
 * VLANs page test drives vlanRequest(). netrelay() itself only gathers the
 * inputs from /proc and the database.
 *
 *   A  the menu entry, in both copies, between DHCP Scopes and VLANs
 *   B  settings.view for the GET, and no POST handler
 *   C  a relay scope row: a route, no route, a failed state, an escaped name
 *   D  no relay scope: the pointer to DHCP Scopes
 *   E  the cards: router settings, another DHCP server
 *
 * Usage: php tests/network-relay-page.test.php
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

FogTestHarness::boot('network-relay-page');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';

// ---- A: the menu ---------------------------------------------------------
foreach (['src/Base/FOGPage.php' => 'FOGPage', 'src/Hooks/SubMenuData.php' => 'SubMenuData'] as $rel => $label) {
    $src = (string)file_get_contents($web . '/' . $rel);
    $at = function ($key) use ($src) {
        return strpos($src, "'" . $key . "' => _(");
    };
    $t->check(
        $label . ': Routing and Relay sits between DHCP Scopes and VLANs',
        false !== $at('netrelay') && $at('netscopes') < $at('netrelay') && $at('netrelay') < $at('netvlans')
        && false !== strpos($src, "'netrelay' => _('Routing and Relay')")
    );
}

// ---- B: the permission ---------------------------------------------------
$t->check(
    'a GET of netrelay resolves to settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netrelay', false)
);
$t->check('the page has no POST handler', !method_exists(NetworkManagement::class, 'netrelayPost'));

// ---- the page, driven ----------------------------------------------------
/**
 * One /proc/net/route line for 0.0.0.0/0 through 10.0.0.1 on eth0.
 *
 * @return string the table
 */
function defaultRouteOnly()
{
    return "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
        . "eth0\t00000000\t0100000A\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
}
$ref = new \ReflectionClass(NetworkManagement::class);
$page = $ref->newInstanceWithoutConstructor();
$view = $ref->getMethod('_relayView');
$view->setAccessible(true);
$scope = function (array $over = []) {
    return $over + [
        'id' => 7, 'name' => 'Branch', 'description' => '', 'vlan' => null,
        'kind' => 'relay', 'interface' => '', 'network' => '192.168.50.0',
        'prefix' => 24, 'rangeStart' => '192.168.50.10',
        'rangeEnd' => '192.168.50.200', 'router' => '192.168.50.1', 'dns' => '',
        'leaseTime' => null, 'enabled' => true, 'state' => 'applied',
        'message' => '', 'updatedAt' => null, 'regProfileID' => null,
    ];
};
$in = function (array $over = []) use ($scope) {
    return $over + [
        'scopes' => [$scope()],
        'leases' => [['family' => 'v4', 'address' => '192.168.50.20', 'seen' => '2026-12-01 10:00:00']],
        'routes' => defaultRouteOnly(),
        'listening' => true,
        'ifaceUp' => ['eth0' => true],
        'config' => ['DHCP_enabled' => 'yes', 'NET_fog_server_ip' => '10.0.0.5'],
    ];
};
$render = function (array $input) use ($view, $page) {
    return (string)$view->invoke($page, $input);
};

// ---- C: a relay scope row ------------------------------------------------
$html = $render($in());
$t->check('a relay scope row renders with its subnet', false !== strpos($html, 'id="relayTable"') && false !== strpos($html, 'Branch') && false !== strpos($html, '192.168.50.0/24'));
$t->check('a route shows the interface and the gateway', false !== strpos($html, 'eth0') && false !== strpos($html, 'via 10.0.0.1'));
$t->check('a healthy scope shows No problem found and counts its lease', false !== strpos($html, 'text-bg-success') && false !== strpos($html, '>No problem found<') && false !== strpos($html, 'Newest:'));
$html = $render($in(['routes' => "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"]));
$t->check('no route shows No route and the sentence', false !== strpos($html, 'No route') && false !== strpos($html, 'no route to the scope router') && false === strpos($html, '>No problem found<'));
$html = $render($in(['scopes' => [$scope(['router' => ''])]]));
$t->check('an empty router looks up the scope network: a default route is a route, not a problem', false === strpos($html, 'No route') && false !== strpos($html, '>No problem found<') && false !== strpos($html, 'eth0 via 10.0.0.1'));
$noDefault = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
    . "eth1\t0032A8C0\t00000000\t0001\t0\t0\t0\t00FFFFFF\t0\t0\t0\n";
$html = $render($in(['routes' => $noDefault, 'scopes' => [$scope(['router' => ''])]]));
$t->check('an empty router with a connected route to the network shows it as connected', false !== strpos($html, 'eth1 (connected)') && false === strpos($html, 'No route'));
$html = $render($in(['routes' => $noDefault, 'scopes' => [$scope(['router' => '172.16.0.1'])]]));
$t->check('a router with no route still shows No route', false !== strpos($html, 'No route'));
$t->check('the route cell breaks the line before the badge, with or without a router', false !== strpos($html, '172.16.0.1<br><span class="badge text-bg-danger">'));
$html = $render($in(['routes' => '', 'scopes' => [$scope(['router' => ''])]]));
$t->check('no router: a dash, a line break, then the badge', false !== strpos($html, '&mdash;<br><span class="badge text-bg-danger">'));
$html = $render($in(['scopes' => [$scope(['enabled' => false, 'state' => 'pending'])]]));
$t->check('a disabled scope shows Disabled in the service state column', false !== strpos($html, '<td>Disabled</td>') && false !== strpos($html, 'This scope is disabled'));
$html = $render($in(['routes' => null]));
$t->check('an unreadable table says so and does not claim No route', false !== strpos($html, 'Cannot read routes') && false === strpos($html, '>No route<'));
$html = $render($in(['leases' => []]));
$t->check('zero leases shows the hint and still says No problem found', false !== strpos($html, 'No client has received an address') && false !== strpos($html, '>No problem found<'));
$html = $render($in(['scopes' => [$scope(['state' => 'failed', 'message' => 'range <b>bad</b>'])]]));
$t->check('a failed scope shows its message, escaped', false !== strpos($html, 'range &lt;b&gt;bad&lt;/b&gt;') && false === strpos($html, '<b>bad</b>'));
$html = $render($in(['scopes' => [$scope(['name' => '<script>x</script>'])]]));
$t->check('the scope name is escaped', false === strpos($html, '<script>x') && false !== strpos($html, '&lt;script&gt;'));
$html = $render($in(['scopes' => [$scope(['kind' => 'direct', 'name' => 'Local'])]]));
$t->check('a direct scope is not listed', false === strpos($html, 'Local') && false === strpos($html, 'relayTable'));

// A site-only scope (no range) is kind relay in the table but hands out
// nothing: it is not listed and has no problem list.
$siteOnly = $scope(['id' => 8, 'name' => 'SiteB', 'network' => '172.16.2.0', 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'enabled' => false]);
$html = $render($in(['scopes' => [$siteOnly]]));
$t->check(
    'a site-only relay scope is not listed, has no problem list, and the page says there is no relay scope',
    false === strpos($html, 'SiteB') && false === strpos($html, '172.16.2.0') && false === strpos($html, 'relayTable')
    && false === strpos($html, 'text-bg-danger') && false !== strpos($html, 'There is no relay scope yet.')
);
$html = $render($in(['scopes' => [$scope(), $siteOnly]]));
$t->check('a site-only relay scope next to a real one: only the real one is listed', false !== strpos($html, 'Branch') && false === strpos($html, 'SiteB'));
$siteOnly6 = $siteOnly + ['family' => 'v6'];
$t->check('a site-only IPv6 scope makes no IPv6 note', false === strpos($render($in(['scopes' => [$siteOnly6]])), 'relayV6Note'));

// ---- an IPv6 relay scope (#2313) ----------------------------------------
$s6 = $scope(['id' => 9, 'name' => 'Six', 'family' => 'v6', 'network' => '2001:db8:50::', 'prefix' => 64, 'router' => '']);
$html = $render($in(['scopes' => [$scope(), $s6]]));
$t->check('an IPv6 relay scope is not listed in the table', false !== strpos($html, 'Branch') && false === strpos($html, 'Six') && false === strpos($html, '2001:db8:50::'));
$t->check('...and the page says it does not check one', false !== strpos($html, 'id="relayV6Note"') && false !== strpos($html, 'does not check an IPv6 relay scope'));
$t->check('no IPv6 relay scope: no note', false === strpos($render($in([])), 'relayV6Note'));
$html = $render($in(['scopes' => [$s6]]));
$t->check('only an IPv6 relay scope: no table, the pointer, and the note', false === strpos($html, 'relayTable') && false !== strpos($html, 'There is no relay scope yet.') && false !== strpos($html, 'relayV6Note'));
$html = $render($in(['scopes' => [$scope(['kind' => 'direct', 'family' => 'v6', 'name' => 'Six direct'])]]));
$t->check('an IPv6 direct scope makes no note', false === strpos($html, 'relayV6Note'));

// ---- D: no relay scope ---------------------------------------------------
$html = $render($in(['scopes' => []]));
$t->check('the table says what the page cannot see', false !== strpos($render($in([])), 'cannot see the router or the firewall'));
$t->check('no relay scope prints the pointer to DHCP Scopes', false !== strpos($html, 'There is no relay scope yet.') && false !== strpos($html, 'sub=netscopes') && false === strpos($html, 'relayTable'));

// ---- E: the other cards --------------------------------------------------
$t->check('the router card gives the FOG address in all three examples', substr_count($html, '10.0.0.5') >= 4);
$t->check('the router card names the three router kinds', false !== strpos($html, 'ip helper-address 10.0.0.5') && false !== strpos($html, 'dhcp-relay') && false !== strpos($html, 'dhcrelay'));
$card3 = substr($html, (int)strpos($html, 'Another DHCP server'));
$t->check('the other-server card gives option 66 as the FOG address', false !== strpos($card3, 'Option 66') && false !== strpos($card3, 'Option 67') && false !== strpos($card3, '<code>10.0.0.5</code>'));
$t->check('the other-server card links the 1.6 Windows DHCP docs', false !== strpos($card3, 'docs.fogproject.org/1.6/installation/network-setup/dhcp-server-settings'));
$off = $render($in(['config' => ['DHCP_enabled' => 'no', 'NET_fog_server_ip' => '10.0.0.5']]));
$t->check('with DHCP off the card is emphasized and the scope shows the problem', false !== strpos($off, 'card-warning') && false !== strpos($off, 'does not serve DHCP'));
// #2900: the card shows this server's boot files, the table and two examples.
$bf = ['bios' => 'undionly.kkpxe', 'uefi32' => 'i386-efi/snponly.efi', 'uefi64' => 'secureboot/snponly-shimx64.efi', 'arm64' => 'a&b.efi'];
$withFiles = $render($in(['bootFiles' => $bf]));
$c = substr($withFiles, (int)strpos($withFiles, 'Another DHCP server'));
$t->check(
    'the other-server card shows each boot file and the table header',
    false !== strpos($c, 'undionly.kkpxe') && false !== strpos($c, 'i386-efi/snponly.efi')
    && false !== strpos($c, 'secureboot/snponly-shimx64.efi') && false !== strpos($c, 'default.ipxe')
    && false !== strpos($c, 'Client type') && false !== strpos($c, 'Vendor class match')
    && false !== strpos($c, 'Option 67 boot file')
);
$t->check(
    'the other-server card has both examples in details blocks, with this server address',
    2 === substr_count($c, '<details') && false !== strpos($c, 'ISC dhcpd example')
    && false !== strpos($c, 'dnsmasq ProxyDHCP example')
    && false !== strpos($c, 'next-server 10.0.0.5;') && false !== strpos($c, 'dhcp-range=10.0.0.5,proxy')
);
$t->check(
    'the boot file names are escaped',
    false !== strpos($c, 'a&amp;b.efi') && false === strpos($c, 'a&b.efi')
);
$t->check(
    'the other-server card links the ProxyDHCP docs and states the site rule',
    false !== strpos($c, 'docs.fogproject.org/1.6/installation/network-setup/proxy-dhcp')
    && false !== strpos($c, 'Every site uses these values')
);
$t->check(
    'a name that is not recorded shows as not recorded',
    false !== strpos(substr($render($in(['bootFiles' => ['bios' => 'undionly.kkpxe']])), (int)strpos($html, 'Another DHCP server')), 'Not recorded by the installer')
);
$t->check(
    'without bootFiles the card says the names could not be read, with no examples',
    false !== strpos($card3, 'The boot file names could not be read on this server.')
    && false === strpos($card3, '<details') && false === strpos($card3, 'bootFileTable')
);
// No server address: the table stays, the examples do not.
$cardOf = function ($h) {
    return substr($h, (int)strpos($h, 'Another DHCP server'));
};
$noIp = $cardOf($render($in(['bootFiles' => $bf, 'config' => ['DHCP_enabled' => 'yes']])));
$t->check(
    'without a server address the card prints no examples and says why',
    false !== strpos($noIp, 'The examples need the address of this server, which the installer did not record.')
    && false === strpos($noIp, '<details') && false !== strpos($noIp, 'bootFileTable')
    && false !== strpos($noIp, 'undionly.kkpxe')
);
// No boot file recorded at all: the table shows the not-recorded rows only.
$none = $cardOf($render($in(['bootFiles' => ['bios' => null, 'uefi32' => null, 'uefi64' => null, 'arm64' => null]])));
$t->check(
    'with no boot file recorded the card prints no examples and says why',
    false !== strpos($none, 'The installer recorded no boot file names on this server, so there are no examples.')
    && false === strpos($none, '<details') && false !== strpos($none, 'Not recorded by the installer')
);

// _relayBootFiles() is pure: the config in, the names out.
$bfm = $ref->getMethod('_relayBootFiles');
$bfm->setAccessible(true);
$t->check('_relayBootFiles: an empty config (unreadable file) is null', null === $bfm->invoke($page, []));
$got = $bfm->invoke($page, ['NET_boot_bios' => 'undionly.kkpxe', 'NET_boot_uefi64' => 'x/shim.efi', 'NET_fog_server_ip' => '10.0.0.5']);
$t->check(
    '_relayBootFiles: the recorded names, null for the others, in the arch order',
    ['bios' => 'undionly.kkpxe', 'uefi32' => null, 'uefi64' => 'x/shim.efi', 'arm64' => null] === $got
);
$t->check(
    '_relayBootFiles: a key with the wrong prefix is not picked up',
    ['bios' => null, 'uefi32' => null, 'uefi64' => null, 'arm64' => null]
        === $bfm->invoke($page, ['boot_bios' => 'a', 'NET_bootbios' => 'b', 'NET_BOOT_uefi64' => 'c', 'X_NET_boot_arm64' => 'd'])
);
$t->check('with DHCP on the card is not emphasized', false === strpos($html, 'card-warning'));

$t->finish();
