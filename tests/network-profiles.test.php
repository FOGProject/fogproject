<?php
/**
 * Network profiles (#2313 phase 7): the export, the parse, the preview, the
 * apply and the round trip.
 *
 * NetworkProfiles is pure. The preview runs the validator of each page on each
 * object (NetworkScopes, NetworkReservations, NetworkSettings, and the VLANs
 * page's own NetworkManagement::vlanRequest() through the callable), so these
 * checks drive the real validators with a server of this test's making. The
 * apply runs against a recording writer, and the round trip against a writer
 * that keeps rows the way the managers do.
 *
 *   A  export: the shape, the natural keys, no secret, no id, the permissions
 *   B  parse: a file that is not a profile, a version, a section, the size
 *   C  preview: Add, Change, Same and Refused for each section
 *   D  apply: what is written, in what order, and that nothing is deleted
 *   E  round trip: export, import into an empty server, export again
 *
 * Usage: php tests/network-profiles.test.php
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

use FOG\Net\NetworkProfiles as P;
use FOG\Net\NetworkProfileWriter;
use FOG\Net\NetworkSettings;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-profiles');
FogTestHarness::fakeDb();
$t = new FogChecks();

// ---- The server the checks run against -------------------------------------
$config = [
    'NET_interface' => 'eth0',
    'NET_fog_server_ip' => '192.0.2.10',
    'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes',
    'DHCP_engine' => 'dnsmasq',
    'DHCP_proxy' => '',
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200',
    'DHCP_router' => '192.0.2.1',
    'DHCP_dns_server_ip' => '192.0.2.10',
    'DHCP_lease_time' => '3600',
    'DHCP_ntp_servers' => '',
    'DHCP_domain_search' => '',
    'DHCP6_range_start' => '',
    'DHCP6_range_end' => '',
    'DHCP6_dns' => '',
    'DHCP6_stateless' => '',
    'DHCP6_ra' => '',
    'DHCP6_slaac' => '',
    'DHCP6_boot_only' => '',
    'DHCP_dnsmasq_dns' => '',
    'DHCP_dnsmasq_domain' => '',
    // What the installer keeps in the same files. None may reach a profile.
    'snmysqlpass' => 'sekrit-db-password',
    'PKI_web_leaf_external' => '/etc/ssl/private/key.pem',
    'NET_extra_server_names' => 'fog.example.test',
    'password' => 'sekrit',
];
$ifaces = [
    ['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => [], 'fog' => true],
    ['name' => 'eth1', 'mac' => '', 'up' => true, 'ipv4' => ['203.0.113.5/24'], 'ipv6' => [], 'fog' => false],
    ['name' => 'eth2', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => [], 'fog' => false],
];
$scopeRow = function (array $over) {
    return $over + [
        'id' => 1, 'name' => 'Branch', 'description' => 'Branch office',
        'vlan' => 20, 'kind' => 'relay', 'interface' => '',
        'network' => '10.20.0.0', 'prefix' => 24,
        'rangeStart' => '10.20.0.100', 'rangeEnd' => '10.20.0.200',
        'router' => '10.20.0.1', 'dns' => '10.20.0.2', 'leaseTime' => 3600,
        'enabled' => true, 'state' => 'applied', 'message' => '',
        'updatedAt' => '2026-12-01 00:00:00', 'regProfileID' => 7, 'family' => 'v4',
        'storageNodeIDs' => [],
    ];
};
$resRow = function (array $over) {
    return $over + [
        'id' => 1, 'family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01',
        'address' => '192.0.2.50', 'hostname' => 'pc-01', 'hostID' => 12,
        'enabled' => true, 'state' => 'applied', 'message' => '', 'updatedAt' => null,
    ];
};
$vlanRow = function (array $over) {
    return $over + [
        'id' => 1, 'parent' => 'eth2', 'vid' => 30, 'address' => '10.30.0.1/24',
        'state' => 'confirmed', 'action' => 'add', 'confirm' => true,
        'deadline' => null, 'message' => '', 'createdBy' => 1,
        'createdAt' => '2026-12-01 00:00:00', 'updatedAt' => null,
    ];
};
$state = [
    'config' => $config,
    'interfaces' => $ifaces,
    'disabled' => ['settings' => '', 'scopes' => '', 'reservations' => ''],
    'scopes' => [
        // Stored by id ascending, exported by name ascending.
        $scopeRow(['storageNodeIDs' => [21, 22]]),
        $scopeRow([
            'id' => 2, 'name' => 'Lab', 'description' => '', 'vlan' => null,
            'kind' => 'direct', 'interface' => 'eth1', 'network' => '203.0.113.0',
            'rangeStart' => '203.0.113.100', 'rangeEnd' => '203.0.113.200',
            'router' => '', 'dns' => '', 'leaseTime' => null, 'regProfileID' => null,
        ]),
    ],
    'reservations' => [$resRow([]), $resRow(['id' => 2, 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.51', 'hostname' => '', 'enabled' => false])],
    'vlans' => [
        $vlanRow([]),
        // A row that is not configuration: it is finished.
        $vlanRow(['id' => 3, 'vid' => 32, 'address' => '10.32.0.1/24', 'state' => 'removed']),
    ],
    'regProfiles' => [7 => 'Lab Registration', 8 => 'Spare'],
    'storageNodes' => [21 => 'siteb-node', 22 => 'sitea-node'],
    'storageGroups' => [3 => 'Site A', 4 => 'Empty'],
    'menus' => [3 => 'Boot A', 4 => 'Managed Menu', 5 => 'Boot B'],
    'managedMenus' => [4 => 'Lab Registration'],
    'menuPairs' => [['menuID' => 3, 'scopeID' => 1]],
];
$all = ['settings' => true, 'vlans' => true, 'scopes' => true, 'reservations' => true, 'menuLimits' => true];

$env = [
    'supported' => true,
    'interfaces' => $ifaces,
    'scopes' => $state['scopes'],
    'routes' => '',
    'vlanConfig' => '',
    'serverAddress' => '192.0.2.10',
];
// The VLANs page's own decision, as the page hands it to the preview.
$vlanRequest = function (array $input, array $rows) use ($env) {
    return NetworkManagement::vlanRequest('add', $input, $rows, $env);
};
$preview = function (array $doc, array $over = [], ?array $can = null) use ($state, $all, $vlanRequest) {
    return P::preview($doc, $over + $state, null === $can ? $all : $can, $vlanRequest);
};
$only = function (array $plan, $section) {
    return $plan['sections'][$section];
};
$codes = function (array $item) {
    $out = [];
    foreach ($item['errors'] as $e) {
        $out[] = ($e['field'] ? $e['field'] . ':' : '') . $e['code'];
    }
    return $out;
};

// ---- A: export ---------------------------------------------------------------
$doc = P::export($state, ['settings' => true, 'vlans' => true], '2026-12-03T00:00:00Z', '1.6.0-test');
// A VLAN in flight is not configuration either.
$withPending = $state;
$withPending['vlans'][] = $vlanRow(['id' => 2, 'vid' => 31, 'address' => '10.31.0.1/24', 'state' => 'pending']);
$withPending['vlans'][] = $vlanRow(['id' => 4, 'vid' => 33, 'address' => '10.33.0.1/24', 'action' => 'remove']);
$t->check(
    'A the header names the format, the version, the time and the server',
    'fog-network-profile' === $doc['format'] && 1 === $doc['version']
    && '2026-12-03T00:00:00Z' === $doc['exported'] && '1.6.0-test' === $doc['server']
);
$t->check(
    'A the sections are settings, scopes, reservations, vlans and menuLimits',
    ['format', 'version', 'exported', 'server', 'settings', 'scopes', 'reservations', 'vlans', 'menuLimits']
    === array_keys($doc)
);
$t->check(
    'A settings holds the keys the Network Settings page edits, and only those',
    array_keys($doc['settings']) === NetworkSettings::editableKeys($config)
    && [] === array_diff(array_keys($doc['settings']), array_keys(NetworkSettings::FIELDS))
);
$json = P::encode($doc);
foreach (['sekrit-db-password', 'sekrit', 'key.pem', 'snmysqlpass', 'PKI_', 'fog.example.test', 'NET_extra_server_names'] as $secret) {
    $t->check("A the file holds no \"$secret\"", false === strpos($json, $secret));
}
$walk = function ($v, $path) use (&$walk, $t) {
    if (is_array($v)) {
        foreach ($v as $k => $one) {
            if (is_string($k)) {
                $t->check(
                    "A no key of the file is a database id ($path.$k)",
                    1 !== preg_match('/(^id$|ID$|^hostID)/', $k) || 'regProfile' === $k
                );
            }
            $walk($one, $path . '.' . $k);
        }
    }
};
$walk($doc, 'doc');
$t->check(
    'A a scope is keyed by its name, with its registration profile by name',
    'Branch' === $doc['scopes'][0]['name'] && 'Lab Registration' === $doc['scopes'][0]['regProfile']
    && null === $doc['scopes'][1]['regProfile'] && true === $doc['scopes'][0]['enabled']
);
$t->check(
    'A a scope with an explicit node list exports the node names ascending, and only then',
    ['sitea-node', 'siteb-node'] === $doc['scopes'][0]['storageNodes']
    && !array_key_exists('storageNodes', $doc['scopes'][1])
);
$bootDoc = P::export(['scopes' => [$scopeRow(['bootFiles' => true]), $scopeRow(['id' => 2, 'name' => 'Zed', 'network' => '10.21.0.0'])]] + $state, ['settings' => true], 'T', 'V');
$t->check(
    'A an export carries bootFiles as a boolean on every scope',
    true === $bootDoc['scopes'][0]['bootFiles'] && false === $bootDoc['scopes'][1]['bootFiles']
);
$t->check(
    'A an export with no explicit list has no storageNodes key at all',
    false === strpos(P::encode(P::export(['scopes' => [$scopeRow(['storageNodeIDs' => []])]] + $state, ['settings' => true], 'T', 'V')), 'storageNode')
);
$t->check(
    'A a storage node id the server no longer knows exports no key',
    !array_key_exists('storageNodes', P::export(['scopes' => [$scopeRow(['storageNodeIDs' => [99]])]] + $state, ['settings' => true], 'T', 'V')['scopes'][0])
);
$groupDoc = P::export(
    ['scopes' => [$scopeRow(['storageGroupID' => 3]), $scopeRow(['id' => 2, 'name' => 'Zed', 'network' => '10.21.0.0'])]] + $state,
    ['settings' => true],
    'T',
    'V'
);
$t->check(
    'A a scope with a storage group exports its name, and a scope with none has no key (*)',
    'Site A' === ($groupDoc['scopes'][0]['storageGroup'] ?? null)
    && !array_key_exists('storageGroup', $groupDoc['scopes'][1])
);
$t->check(
    'A the first export has no storageGroup key anywhere, and a group id the server no longer knows exports no key',
    false === strpos(P::encode($doc), 'storageGroup')
    && !array_key_exists('storageGroup', P::export(['scopes' => [$scopeRow(['storageGroupID' => 99])]] + $state, ['settings' => true], 'T', 'V')['scopes'][0])
);
$t->check(
    'A a reservation is keyed by family and client, and carries its state on or off',
    'v4' === $doc['reservations'][0]['family'] && 'aa:bb:cc:dd:ee:01' === $doc['reservations'][0]['client']
    && false === $doc['reservations'][1]['enabled']
);
$t->check(
    'A only a confirmed VLAN is configuration: pending and removed rows stay out',
    [['parent' => 'eth2', 'vid' => 30, 'address' => '10.30.0.1/24']] === $doc['vlans']
    && $doc['vlans'] === P::export($withPending, ['settings' => true, 'vlans' => true], 'n', 'v')['vlans']
);
$t->check(
    'A a menu limit names the menu and the scope',
    [['menu' => 'Boot A', 'scope' => 'Branch']] === $doc['menuLimits']
);
$noVlan = P::export($state, ['settings' => true, 'vlans' => false], 'now', 'v');
$t->check(
    'A without network.vlan the VLAN section is left out and the file says so',
    !array_key_exists('vlans', $noVlan) && 'permission' === $noVlan['omitted']['vlans']
    && array_key_exists('scopes', $noVlan)
);
$none = P::export($state, ['settings' => false, 'vlans' => false], 'now', 'v');
$t->check(
    'A without settings.view every section is left out and named',
    ['settings' => 'permission', 'scopes' => 'permission', 'reservations' => 'permission',
        'vlans' => 'permission', 'menuLimits' => 'permission'] === $none['omitted']
    && !array_key_exists('settings', $none) && !array_key_exists('scopes', $none)
    && !array_key_exists('reservations', $none) && !array_key_exists('menuLimits', $none)
);
$shuffled = $state;
$shuffled['scopes'] = array_reverse($state['scopes']);
$t->check(
    'A the export is the same whatever order the rows come in',
    $doc === P::export($shuffled, ['settings' => true, 'vlans' => true], '2026-12-03T00:00:00Z', '1.6.0-test')
);
$unmanaged = P::export(['config' => ['DHCP_enabled' => ''] + $config] + $state, ['settings' => true, 'vlans' => true], 'n', 'v');
$t->check(
    'A a server that does not manage DHCP exports an empty settings object',
    [] === $unmanaged['settings'] && false !== strpos(P::encode($unmanaged), '"settings": {}')
);

// ---- B: parse ----------------------------------------------------------------
$parse = function ($text) {
    return P::parse($text);
};
$t->check('B the exported text parses back to the document', ['doc' => $doc, 'error' => '', 'section' => ''] === $parse($json));
$t->check('B text that is not JSON is refused', 'not_json' === $parse('{nope')['error']);
$t->check('B a JSON list is refused', 'not_json' === $parse('[1,2]')['error']);
$t->check('B an empty object is not a profile', 'not_json' === $parse('{}')['error']);
$t->check('B another format is refused', 'not_profile' === $parse('{"format":"fog-host-list","version":1}')['error']);
$t->check('B a missing version is refused', 'bad_version' === $parse('{"format":"fog-network-profile"}')['error']);
$t->check('B a later version is refused', 'bad_version' === $parse('{"format":"fog-network-profile","version":2}')['error']);
$t->check('B a version as text is refused', 'bad_version' === $parse('{"format":"fog-network-profile","version":"1"}')['error']);
$head = '{"format":"fog-network-profile","version":1,';
$bad = $parse($head . '"scopes":{"a":1}}');
$t->check('B a section that is an object is refused and named', 'bad_section' === $bad['error'] && 'scopes' === $bad['section']);
$t->check('B a section that is text is refused', 'bad_section' === $parse($head . '"vlans":"x"}')['error']);
$t->check('B an object that is a number is refused', 'bad_section' === $parse($head . '"vlans":[1]}')['error']);
$t->check('B settings that is a list is refused', 'bad_section' === $parse($head . '"settings":[1]}')['error']);
$t->check('B empty settings is allowed', '' === $parse($head . '"settings":{}}')['error']);
$many = $parse($head . '"menuLimits":[' . implode(',', array_fill(0, P::MAX_ITEMS + 1, '{}')) . ']}');
$t->check('B more than the most objects is refused and named', 'too_many' === $many['error'] && 'menuLimits' === $many['section']);
$t->check('B a file over the most bytes is refused', 'too_large' === $parse(str_repeat(' ', P::MAX_BYTES + 1))['error']);
$t->check('B a byte order mark is read past', '' === $parse("\xEF\xBB\xBF" . $json)['error']);

// ---- C: preview --------------------------------------------------------------
// C1 settings
$p = $preview(['settings' => $doc['settings']]);
$t->check('C settings equal to the server are Same', ['same'] === array_column($only($p, 'settings'), 'status'));
$changed = $doc['settings'];
$changed['DHCP_lease_time'] = '7200';
$p = $preview(['settings' => $changed]);
$item = $only($p, 'settings')[0];
$t->check(
    'C a changed setting is Change, field by field',
    'change' === $item['status'] && [['field' => 'DHCP_lease_time', 'old' => '3600', 'new' => '7200']] === $item['changes']
    && '7200' === $item['op']['values']['DHCP_lease_time']
);
$bad = $doc['settings'];
$bad['DHCP_range_start'] = 'not-an-address';
$item = $only($preview(['settings' => $bad]), 'settings')[0];
$t->check('C a setting the validator refuses is Refused with its code', 'refused' === $item['status'] && ['DHCP_range_start:invalid'] === $codes($item));
$extra = $doc['settings'] + ['evil' => 'x'];
$item = $only($preview(['settings' => $extra]), 'settings')[0];
$t->check('C a setting the engine does not know is Refused', 'refused' === $item['status'] && ['evil:unknown_key'] === $codes($item));
$missing = $doc['settings'];
unset($missing['DHCP_router']);
$item = $only($preview(['settings' => $missing]), 'settings')[0];
$t->check('C a setting missing from the file is Refused, never cleared', 'refused' === $item['status'] && ['DHCP_router:missing'] === $codes($item));
// A profile exported before DHCP6_boot_only existed still imports: the absent key takes the server's value.
$old = $doc['settings'];
unset($old['DHCP6_boot_only']);
$item = $only($preview(['settings' => $old]), 'settings')[0];
$t->check('C a settings object without DHCP6_boot_only (an older export) is Same, not Refused', 'same' === $item['status'] && [] === $item['errors']);
$old['DHCP_lease_time'] = '7200';
$item = $only($preview(['settings' => $old]), 'settings')[0];
$t->check(
    'C an older export with a changed value is Change, and the absent key keeps the server value',
    'change' === $item['status'] && '' === $item['op']['values']['DHCP6_boot_only'] && '7200' === $item['op']['values']['DHCP_lease_time']
);
// A server with the setting on and no pool (a stranded value): the absent key takes "yes", so the
// validator's own rule answers. Had it taken "" the import would be Same, and the setting silently cleared.
$item = $only($preview(['settings' => $old], ['config' => ['DHCP6_boot_only' => 'yes'] + $config]), 'settings')[0];
$t->check(
    'C an older export takes the server value of yes for the absent key (the validator then judges it)',
    'refused' === $item['status'] && ['DHCP6_boot_only:boot_only_needs_pool'] === $codes($item)
);
$item = $only($preview(['settings' => $changed], ['disabled' => ['settings' => 'Not the master node.'] + $state['disabled']]), 'settings')[0];
$t->check('C the settings of a server that cannot save are Refused with the page\'s reason', 'refused' === $item['status'] && 'disabled' === $item['errors'][0]['code'] && 'Not the master node.' === $item['errors'][0]['text']);
$item = $only($preview(['settings' => $changed], [], ['settings' => false] + $all), 'settings')[0];
$t->check('C settings without permission are Refused', 'refused' === $item['status'] && ['permission'] === $codes($item));
$t->check('C a file with no settings has no settings item', [] === $only($preview(['settings' => []]), 'settings'));

// C2 scopes
$s = $doc['scopes'];
$p = $preview(['scopes' => $s]);
$t->check('C scopes equal to the server are Same', ['same', 'same'] === array_column($only($p, 'scopes'), 'status'));
$new = $s[0];
$new['name'] = 'Annex';
$new['network'] = '10.40.0.0';
$new['rangeStart'] = '10.40.0.100';
$new['rangeEnd'] = '10.40.0.200';
$new['router'] = '10.40.0.1';
$new['regProfile'] = null;
$item = $only($preview(['scopes' => [$new]]), 'scopes')[0];
$t->check('C a scope the server lacks is Add', 'add' === $item['status'] && 'add' === $item['op']['kind'] && 'Annex 10.40.0.0/24' === $item['label']);
$chg = $s[0];
$chg['description'] = 'Moved';
$chg['rangeEnd'] = '10.20.0.220';
$chg['enabled'] = false;
$item = $only($preview(['scopes' => [$chg]]), 'scopes')[0];
$t->check(
    'C a scope with another value is Change, field by field',
    'change' === $item['status'] && 'edit' === $item['op']['kind'] && 1 === $item['op']['id']
    && [['field' => 'description', 'old' => 'Branch office', 'new' => 'Moved'],
        ['field' => 'rangeEnd', 'old' => '10.20.0.200', 'new' => '10.20.0.220'],
        ['field' => 'enabled', 'old' => 'yes', 'new' => 'no']] === $item['changes']
    && true === $item['op']['enabledChanged'] && false === $item['op']['enabled']
);
$noenabled = $s[0];
unset($noenabled['enabled']);
$t->check('C a scope with no "enabled" keeps the state it has', 'same' === $only($preview(['scopes' => [$noenabled]]), 'scopes')[0]['status']);
$overlap = $new;
$overlap['network'] = '10.20.0.0';
$overlap['rangeStart'] = '10.20.0.100';
$overlap['rangeEnd'] = '10.20.0.200';
$overlap['router'] = '10.20.0.1';
$item = $only($preview(['scopes' => [$overlap]]), 'scopes')[0];
$t->check('C a new scope on a taken network is Refused by the page\'s validator', 'refused' === $item['status'] && [] !== $codes($item));
$badnet = $new;
$badnet['network'] = 'banana';
$item = $only($preview(['scopes' => [$badnet]]), 'scopes')[0];
$t->check('C a scope with a bad network is Refused with the validator\'s code', 'refused' === $item['status'] && in_array('network:invalid', $codes($item), true));
$ref = $new;
$ref['regProfile'] = 'No Such Profile';
$noProfile = $ref;
$item = $only($preview(['scopes' => [$ref]]), 'scopes')[0];
$t->check('C a registration profile that does not exist refuses that scope only', 'refused' === $item['status'] && ['regProfile:missing_reference'] === $codes($item));
$other = $s[0];
$other['name'] = 'Second';
$other['network'] = '10.50.0.0';
$other['rangeStart'] = '10.50.0.100';
$other['rangeEnd'] = '10.50.0.200';
$other['router'] = '10.50.0.1';
$other['regProfile'] = null;
$p = $preview(['scopes' => [$noProfile, $other]]);
$t->check('C the other scopes of the file are still sorted', ['refused', 'add'] === array_column($only($p, 'scopes'), 'status'));
$ref['regProfile'] = 'spare';
$item = $only($preview(['scopes' => [$ref]]), 'scopes')[0];
$t->check('C a registration profile is found by name, not by case, and gives its id', 'add' === $item['status'] && 8 === $item['op']['values']['regProfileID']);
$node = $new;
$node['storageNodes'] = ['SITEA-node', 'siteb-node'];
$item = $only($preview(['scopes' => [$node]]), 'scopes')[0];
$t->check('C a storage node list is found by name, not by case, and gives the ids ascending', 'add' === $item['status'] && [21, 22] === $item['op']['values']['storageNodeIDs']);
$node['storageNodes'] = ['siteb-node', 'siteb-node'];
$item = $only($preview(['scopes' => [$node]]), 'scopes')[0];
$t->check('C a name listed twice gives its id once', 'add' === $item['status'] && [21] === $item['op']['values']['storageNodeIDs']);
$bare = $new;
unset($bare['storageNodes']);
$item = $only($preview(['scopes' => [$bare]]), 'scopes')[0];
$t->check('C a scope with no storageNodes key has an empty list', 'add' === $item['status'] && [] === $item['op']['values']['storageNodeIDs']);
$node['storageNodes'] = ['siteb-node', 'no-such-node'];
$p = $preview(['scopes' => [$node, $other]]);
$item = $only($p, 'scopes')[0];
$t->check('C one storage node name that does not exist refuses that scope only', 'refused' === $item['status'] && ['storageNodes:missing_reference'] === $codes($item) && 'add' === $only($p, 'scopes')[1]['status']);
$node['storageNodes'] = 'siteb-node';
$item = $only($preview(['scopes' => [$node]]), 'scopes')[0];
$t->check('C a storage node list that is not an array is Refused', 'refused' === $item['status'] && ['storageNodes:invalid'] === $codes($item));
$node['storageNodes'] = ['siteb-node', 5];
$item = $only($preview(['scopes' => [$node]]), 'scopes')[0];
$t->check('C a storage node name that is not text is Refused', 'refused' === $item['status'] && ['storageNodes:invalid'] === $codes($item));
$chgNode = $s[0];
$chgNode['storageNodes'] = ['sitea-node'];
$item = $only($preview(['scopes' => [$chgNode]]), 'scopes')[0];
$t->check(
    'C a changed storage node list is Change, with the old and the new names comma-joined',
    'change' === $item['status'] && [['field' => 'storageNodes', 'old' => 'sitea-node, siteb-node', 'new' => 'sitea-node']] === $item['changes']
    && [22] === $item['op']['values']['storageNodeIDs']
);
$sameNode = $s[0];
$item = $only($preview(['scopes' => [$sameNode]]), 'scopes')[0];
$t->check('C the exported list imports back as Same', 'same' === $item['status'] && [21, 22] === $item['op']['values']['storageNodeIDs']);
unset($chgNode['storageNodes']);
$item = $only($preview(['scopes' => [$chgNode]]), 'scopes')[0];
$t->check(
    'C a file with no storageNodes clears the list of a matched scope, shown as old and ""',
    'change' === $item['status'] && [['field' => 'storageNodes', 'old' => 'sitea-node, siteb-node', 'new' => '']] === $item['changes']
    && [] === $item['op']['values']['storageNodeIDs']
);
// The storage group of a scope (#2960): a name, never an id.
$grp = $new;
unset($grp['storageNodes']);
$grp['storageGroup'] = 'site a';
$item = $only($preview(['scopes' => [$grp]]), 'scopes')[0];
$t->check(
    'C a storage group is found by name, not by case, and gives its id (*)',
    'add' === $item['status'] && 3 === $item['op']['values']['storageGroupID'] && [] === $item['op']['values']['storageNodeIDs']
);
$bareGrp = $new;
unset($bareGrp['storageNodes']);
$item = $only($preview(['scopes' => [$bareGrp]]), 'scopes')[0];
$t->check(
    'C a scope with no storageGroup key has no group (*)',
    'add' === $item['status'] && array_key_exists('storageGroupID', $item['op']['values']) && null === $item['op']['values']['storageGroupID']
);
foreach ([null, ''] as $none) {
    $grp['storageGroup'] = $none;
    $item = $only($preview(['scopes' => [$grp]]), 'scopes')[0];
    $t->check('C storageGroup ' . json_encode($none) . ' names no group', 'add' === $item['status'] && null === $item['op']['values']['storageGroupID']);
}
$grp['storageGroup'] = 'No Such Group';
$p = $preview(['scopes' => [$grp, $other]]);
$item = $only($p, 'scopes')[0];
$t->check(
    'C a storage group that does not exist refuses that scope only (*)',
    'refused' === $item['status'] && ['storageGroup:missing_reference'] === $codes($item) && 'add' === $only($p, 'scopes')[1]['status']
);
foreach ([5, ['Site A'], true] as $bad) {
    $grp['storageGroup'] = $bad;
    $item = $only($preview(['scopes' => [$grp]]), 'scopes')[0];
    $t->check('C a storage group of ' . json_encode($bad) . ' is Refused', 'refused' === $item['status'] && ['storageGroup:invalid'] === $codes($item));
}
$both = $new;
$both['storageGroup'] = 'Site A';
$item = $only($preview(['scopes' => [$both]]), 'scopes')[0];
$t->check(
    'C a node list and a group together is refused with site_source_both (*)',
    'refused' === $item['status'] && ['storageGroup:site_source_both'] === $codes($item)
);
$chgGrp = $s[0];
unset($chgGrp['storageNodes']);
$chgGrp['storageGroup'] = 'Site A';
$item = $only($preview(['scopes' => [$chgGrp]]), 'scopes')[0];
$t->check(
    'C a changed group is Change, shown by name',
    'change' === $item['status']
    && in_array(['field' => 'storageGroup', 'old' => '', 'new' => 'Site A'], $item['changes'], true)
    && 3 === $item['op']['values']['storageGroupID']
);
$groupState = ['scopes' => [$scopeRow(['storageGroupID' => 3, 'storageNodeIDs' => []])]] + $state;
$groupExport = P::export($groupState, ['settings' => true], 'T', 'V');
$item = $only(P::preview(['scopes' => $groupExport['scopes']], $groupState, $all, $vlanRequest), 'scopes')[0];
$t->check(
    'C the exported group imports back as Same',
    'same' === $item['status'] && 3 === $item['op']['values']['storageGroupID']
);
$bootOn = $s[0];
$bootOn['bootFiles'] = true;
$item = $only($preview(['scopes' => [$bootOn]]), 'scopes')[0];
$t->check(
    'C a file with bootFiles true on a matched scope is Change, and the op carries true',
    'change' === $item['status'] && [['field' => 'bootFiles', 'old' => 'no', 'new' => 'yes']] === $item['changes']
    && true === $item['op']['values']['bootFiles']
);
$bootNew = $new;
$bootNew['bootFiles'] = true;
$item = $only($preview(['scopes' => [$bootNew]]), 'scopes')[0];
$t->check('C a new scope with bootFiles true carries it in the op', 'add' === $item['status'] && true === $item['op']['values']['bootFiles']);
$bootBad = $s[0];
$bootBad['bootFiles'] = 'yes';
$item = $only($preview(['scopes' => [$bootBad]]), 'scopes')[0];
$t->check('C a bootFiles that is not a boolean is Refused', 'refused' === $item['status'] && ['bootFiles:invalid'] === $codes($item));
$bootAbsent = $s[0];
unset($bootAbsent['bootFiles']);
$item = $only($preview(['scopes' => [$bootAbsent]]), 'scopes')[0];
$t->check(
    'C a file with no bootFiles key keeps the stored value: Same, and the op has no bootFiles key',
    'same' === $item['status'] && !array_key_exists('bootFiles', $item['op']['values'])
);
// The stored scope has the switch ON, and the file (an older export) omits the key.
$storedOn = $state['scopes'];
$storedOn[0]['bootFiles'] = true;
$item = $only($preview(['scopes' => [$bootAbsent]], ['scopes' => $storedOn]), 'scopes')[0];
$t->check(
    'C a stored scope with the switch on and a file with no bootFiles key is Same, not Change, and the op has no bootFiles key',
    'same' === $item['status'] && [] === $item['changes'] && !array_key_exists('bootFiles', $item['op']['values'])
);
$bootNone = $new;
unset($bootNone['bootFiles']);
$item = $only($preview(['scopes' => [$bootNone]]), 'scopes')[0];
$t->check('C a new scope with no bootFiles key has none in the op (the manager stores off)', 'add' === $item['status'] && !array_key_exists('bootFiles', $item['op']['values']));
$dupName = $preview(['scopes' => [$new, $new]]);
$t->check('C the same scope twice in the file: the second is Refused', ['add', 'refused'] === array_column($only($dupName, 'scopes'), 'status') && in_array('name:duplicate_in_document', $codes($only($dupName, 'scopes')[1]), true));
$unk = $new + ['id' => 5];
$item = $only($preview(['scopes' => [$unk]]), 'scopes')[0];
$t->check('C a database id in the file is a field nobody knows: Refused', 'refused' === $item['status'] && in_array('*:unknown_key', $codes($item), true));
$badEnabled = $new;
$badEnabled['enabled'] = 'yes';
$item = $only($preview(['scopes' => [$badEnabled]]), 'scopes')[0];
$t->check('C "enabled" that is not true or false is Refused', 'refused' === $item['status'] && in_array('enabled:invalid', $codes($item), true));
$item = $only($preview(['scopes' => [$new]], [], ['scopes' => false] + $all), 'scopes')[0];
$t->check('C scopes without permission are Refused', 'refused' === $item['status'] && ['permission'] === $codes($item));
$item = $only($preview(['scopes' => [$new]], ['disabled' => ['scopes' => 'No DHCP here.'] + $state['disabled']]), 'scopes')[0];
$t->check('C scopes on a server that cannot save them are Refused with the reason', 'refused' === $item['status'] && 'disabled' === $item['errors'][0]['code']);
$t->check('C a scope the file lacks is left alone: no item for it', 1 === count($only($preview(['scopes' => [$s[0]]]), 'scopes')));

// C2b site-only scopes: no range in the file, or a server that hands out no addresses
// Managed server, a scope with an empty range: it imports as a DISABLED site-only scope.
$siteDoc = $new;
$siteDoc['name'] = 'Annex Site';
$siteDoc['network'] = '10.41.0.0';
$siteDoc['rangeStart'] = '';
$siteDoc['rangeEnd'] = '';
$siteDoc['router'] = '';
$siteDoc['dns'] = '';
$siteDoc['leaseTime'] = null;
$item = $only($preview(['scopes' => [$siteDoc]]), 'scopes')[0];
$t->check(
    'C2b a scope with an empty range is Add, disabled, with no DHCP data (managed server)',
    'add' === $item['status'] && false === $item['op']['enabled']
    && '' === $item['op']['values']['rangeStart'] && '' === $item['op']['values']['rangeEnd']
    && 'relay' === $item['op']['values']['kind'] && '' === $item['op']['values']['interface']
    && '' === $item['op']['values']['router'] && null === $item['op']['values']['leaseTime']
);
$siteEnabled = $siteDoc;
$siteEnabled['enabled'] = true;
$item = $only($preview(['scopes' => [$siteEnabled]]), 'scopes')[0];
$t->check('C2b a scope with an empty range stays disabled even when the file says enabled', 'add' === $item['status'] && false === $item['op']['enabled']);
$siteGone = $siteDoc;
unset($siteGone['rangeStart'], $siteGone['rangeEnd']);
$item = $only($preview(['scopes' => [$siteGone]]), 'scopes')[0];
$t->check('C2b a scope whose file has no range keys is a site-only scope too', 'add' === $item['status'] && false === $item['op']['enabled']);
$siteHalf = $siteDoc;
$siteHalf['rangeStart'] = '10.41.0.100';
$item = $only($preview(['scopes' => [$siteHalf]]), 'scopes')[0];
$t->check('C2b half a range is not a site-only scope: it is Refused by the validator', 'refused' === $item['status'] && in_array('rangeEnd:invalid', $codes($item), true));
$siteOverlap = $siteDoc;
$siteOverlap['network'] = '10.20.0.0';
$item = $only($preview(['scopes' => [$siteOverlap]]), 'scopes')[0];
$t->check('C2b a site-only scope on a taken network is Refused: overlap is checked', 'refused' === $item['status'] && in_array('network:overlaps', $codes($item), true));
// An existing scope: the file with an empty range changes the site fields only.
$siteOld = $s[0];
$siteOld['description'] = 'Now a site';
$siteOld['rangeStart'] = '';
$siteOld['rangeEnd'] = '';
$item = $only($preview(['scopes' => [$siteOld]]), 'scopes')[0];
$t->check(
    'C2b an existing scope with an empty range in the file changes its site fields and keeps its range, router, DNS, lease time and enabled flag',
    'change' === $item['status'] && 'edit' === $item['op']['kind']
    && [['field' => 'description', 'old' => 'Branch office', 'new' => 'Now a site']] === $item['changes']
    && '10.20.0.100' === $item['op']['values']['rangeStart'] && '10.20.0.200' === $item['op']['values']['rangeEnd']
    && '10.20.0.1' === $item['op']['values']['router'] && 3600 === $item['op']['values']['leaseTime']
    && true === $item['op']['enabled'] && false === $item['op']['enabledChanged']
);
// A server that hands out no addresses: every scope is read as a site.
$siteState = [
    'config' => ['DHCP_enabled' => 'no'] + $config,
    'siteOnly' => true,
    'disabled' => ['settings' => 'FOG does not manage DHCP on this server.', 'scopes' => '', 'reservations' => 'FOG does not manage DHCP on this server.'],
];
$sitePreview = function (array $docScopes, array $over = []) use ($preview, $siteState) {
    return $preview(['scopes' => $docScopes], $over + $siteState);
};
$item = $only($sitePreview([$new]), 'scopes')[0];
$t->check(
    'C2b DHCP not managed: a full scope of the file is Add as a disabled site-only scope, its range, router and kind ignored',
    'add' === $item['status'] && false === $item['op']['enabled'] && 'Annex 10.40.0.0/24' === $item['label']
    && '' === $item['op']['values']['rangeStart'] && '' === $item['op']['values']['router']
    && 'relay' === $item['op']['values']['kind'] && null === $item['op']['values']['leaseTime']
);
$directDoc = $new;
$directDoc['kind'] = 'direct';
$directDoc['interface'] = 'no-such-if';
$directDoc['rangeStart'] = 'banana';
$item = $only($sitePreview([$directDoc]), 'scopes')[0];
$t->check('C2b DHCP not managed: a bad DHCP value of the file is not read', 'add' === $item['status'] && 'relay' === $item['op']['values']['kind']);
$item = $only($sitePreview([$s[0]]), 'scopes')[0];
$t->check('C2b DHCP not managed: the export of a full scope is Same, its DHCP data kept', 'same' === $item['status'] && '10.20.0.100' === $item['op']['values']['rangeStart'] && true === $item['op']['enabled']);
$offDoc = $s[0];
$offDoc['name'] = 'Branch';
$offDoc['description'] = 'Renamed site';
$offDoc['enabled'] = false;
$offDoc['rangeEnd'] = '10.20.0.250';
$item = $only($sitePreview([$offDoc]), 'scopes')[0];
$t->check(
    'C2b DHCP not managed: an existing scope takes the site fields only; "enabled" and the range of the file change nothing',
    'change' === $item['status'] && [['field' => 'description', 'old' => 'Branch office', 'new' => 'Renamed site']] === $item['changes']
    && '10.20.0.200' === $item['op']['values']['rangeEnd'] && true === $item['op']['enabled'] && false === $item['op']['enabledChanged']
);
// An existing scope with a range keeps its network when this server hands out no addresses.
$moveDoc = $s[0];
$moveDoc['network'] = '10.77.0.0';
$item = $only($sitePreview([$moveDoc]), 'scopes')[0];
$t->check(
    'C2b DHCP not managed: a file that moves the network of an existing scope with a range is Refused on the network field',
    'refused' === $item['status'] && ['network:has_range'] === $codes($item)
);
$movePrefix = $s[0];
$movePrefix['prefix'] = 23;
$item = $only($sitePreview([$movePrefix]), 'scopes')[0];
$t->check('C2b DHCP not managed: a file that changes only the prefix is Refused too', 'refused' === $item['status'] && ['network:has_range'] === $codes($item));
// A site with no network (#3688).
$bare = ['network' => null, 'prefix' => null, 'regProfile' => null, 'storageNodes' => ['siteb-node']];
$noNet = array_diff_key($bare + $new, array_flip(['rangeStart', 'rangeEnd']));
$item = $only($sitePreview([$noNet]), 'scopes')[0];
$t->check('C2b no network: such a site with a node is Add', 'add' === $item['status'] && 'Annex (no network)' === $item['label']);
$item = $only($sitePreview([$bare + $new]), 'scopes')[0];
$t->check('C2b no network: a file scope with a range is Refused', 'refused' === $item['status'] && ['network:missing'] === $codes($item));
$plain = $scopeRow(['regProfileID' => null, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'enabled' => false, 'storageNodeIDs' => [21]]);
$clearDoc = ['name' => 'Branch'] + $noNet;
$item = $only($sitePreview([$clearDoc], ['scopes' => [$plain], 'menuPairs' => []]), 'scopes')[0];
$t->check('C2b no network: a file may clear the network of a stored site', 'change' === $item['status']);
$item = $only($sitePreview([$clearDoc], ['scopes' => [$plain]]), 'scopes')[0];
$t->check('C2b no network: not while a menu entry is limited to it', 'refused' === $item['status'] && ['network:menu_limit'] === $codes($item));
$item = $only($sitePreview([$clearDoc], ['scopes' => [['regProfileID' => 7] + $plain], 'menuPairs' => []]), 'scopes')[0];
$t->check('C2b no network: not while it has a registration profile', 'refused' === $item['status'] && ['regProfile:profile_bound'] === $codes($item));
$item = $only($sitePreview([$siteOverlap]), 'scopes')[0];
$t->check('C2b DHCP not managed: overlap is refused', 'refused' === $item['status'] && in_array('network:overlaps', $codes($item), true));
$p = $sitePreview([$siteDoc, $siteDoc]);
$t->check('C2b DHCP not managed: the same scope twice in the file: the second is Refused', ['add', 'refused'] === array_column($only($p, 'scopes'), 'status'));
$item = $only($preview(['scopes' => [$new]], ['disabled' => ['scopes' => 'Not the master node.'] + $siteState['disabled']] + $siteState), 'scopes')[0];
$t->check('C2b DHCP not managed on a server that is not the master node: still Refused with the reason', 'refused' === $item['status'] && 'disabled' === $item['errors'][0]['code']);
$item = $only($sitePreview([$new], ['siteOnly' => false, 'config' => $config]), 'scopes')[0];
$t->check('C2b a managed server reads the same full scope as a full scope: enabled', 'add' === $item['status'] && true === $item['op']['enabled'] && '10.40.0.100' === $item['op']['values']['rangeStart']);

// C3 reservations
$r = $doc['reservations'];
$p = $preview(['reservations' => $r]);
$t->check('C reservations equal to the server are Same', ['same', 'same'] === array_column($only($p, 'reservations'), 'status'));
$add = ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:03', 'address' => '192.0.2.52', 'hostname' => 'pc-03', 'enabled' => true];
$item = $only($preview(['reservations' => [$add]]), 'reservations')[0];
$t->check('C a reservation the server lacks is Add', 'add' === $item['status'] && 'v4 aa:bb:cc:dd:ee:03 192.0.2.52' === $item['label']);
$chg = $r[0];
$chg['address'] = '192.0.2.60';
$chg['client'] = 'AA:BB:CC:DD:EE:01';
$item = $only($preview(['reservations' => [$chg]]), 'reservations')[0];
$t->check(
    'C a reservation found by its client (any case) with another address is Change',
    'change' === $item['status'] && [['field' => 'address', 'old' => '192.0.2.50', 'new' => '192.0.2.60']] === $item['changes']
    && 1 === $item['op']['id']
);
$take = $add;
$take['address'] = '192.0.2.50';
$item = $only($preview(['reservations' => [$take]]), 'reservations')[0];
$t->check('C a new reservation on a taken address is Refused', 'refused' === $item['status'] && in_array('address:dup_address', $codes($item), true));
$out = $add;
$out['address'] = '198.51.100.9';
$item = $only($preview(['reservations' => [$out]]), 'reservations')[0];
$t->check('C a reservation outside every subnet is Refused, and carries the address for the message', 'refused' === $item['status'] && in_array('address:outside_subnet', $codes($item), true) && '198.51.100.9' === $item['op']['detail']['address']);
// The scope a reservation sits in may be one that the same file adds.
$sc = $new;
$sc['name'] = 'Third';
$sc['network'] = '198.51.100.0';
$sc['rangeStart'] = '198.51.100.100';
$sc['rangeEnd'] = '198.51.100.200';
$sc['router'] = '198.51.100.1';
$p = $preview(['scopes' => [$sc], 'reservations' => [$out]]);
$t->check('C a reservation in a scope that the same file adds is Add', ['add'] === array_column($only($p, 'reservations'), 'status'));
$p = $preview(['scopes' => [array_merge($sc, ['enabled' => false])], 'reservations' => [$out]]);
$t->check('C a reservation in a scope that the file adds OFF is Refused', ['refused'] === array_column($only($p, 'reservations'), 'status'));
$twice = $preview(['reservations' => [$add, $add]]);
$t->check('C the same reservation twice in the file: the second is Refused', ['add', 'refused'] === array_column($only($twice, 'reservations'), 'status'));
$t->check('C a reservation file without permission is Refused', ['permission'] === $codes($only($preview(['reservations' => [$add]], [], ['reservations' => false] + $all), 'reservations')[0]));
$t->check('C a reservation on a server that cannot save is Refused', 'disabled' === $only($preview(['reservations' => [$add]], ['disabled' => ['reservations' => 'No.'] + $state['disabled']]), 'reservations')[0]['errors'][0]['code']);

// C4 VLANs
$v = $doc['vlans'];
$p = $preview(['vlans' => $v]);
$t->check('C a confirmed VLAN that the server has is Same', ['same'] === array_column($only($p, 'vlans'), 'status'));
$newVlan = ['parent' => 'eth2', 'vid' => 40, 'address' => '10.40.5.1/24'];
$item = $only($preview(['vlans' => [$newVlan]]), 'vlans')[0];
$t->check('C a VLAN the server lacks is Add, through the VLANs page\'s own check', 'add' === $item['status'] && 'eth2' === $item['op']['values']['parent'] && 40 === $item['op']['values']['vid']);
$other = ['parent' => 'eth2', 'vid' => 30, 'address' => '10.30.9.1/24'];
$item = $only($preview(['vlans' => [$other]]), 'vlans')[0];
$t->check('C a VLAN with another address is Refused: the import never changes one', 'refused' === $item['status'] && ['vid:vlan_exists'] === $codes($item));
$inflight = ['parent' => 'eth2', 'vid' => 31, 'address' => '10.31.0.1/24'];
$t->check('C a VLAN that is in flight is Refused, not Same', 'refused' === $only($preview(['vlans' => [$inflight]], $withPending), 'vlans')[0]['status']);
$item = $only($preview(['vlans' => [$newVlan]], $withPending), 'vlans')[0];
$t->check('C while a VLAN change is in flight a new VLAN is Refused', 'refused' === $item['status'] && ['vlans:in_flight'] === $codes($item));
$readd = ['parent' => 'eth2', 'vid' => 32, 'address' => '10.32.0.1/24'];
$item = $only($preview(['vlans' => [$readd]]), 'vlans')[0];
$t->check('C a VLAN that was removed may be added again', 'add' === $item['status']);
$bad = ['parent' => 'nope0', 'vid' => 41, 'address' => '10.41.0.1/24'];
$item = $only($preview(['vlans' => [$bad]]), 'vlans')[0];
$t->check('C a VLAN on an interface the server lacks is Refused with the page\'s code', 'refused' === $item['status'] && in_array('parent:nointerface', $codes($item), true));
$p = $preview(['vlans' => [$newVlan, ['parent' => 'eth2', 'vid' => 41, 'address' => '10.41.0.1/24']]]);
$t->check('C one VLAN change at a time: the second new VLAN of a file is Refused', ['add', 'refused'] === array_column($only($p, 'vlans'), 'status') && ['vlans:in_flight'] === $codes($only($p, 'vlans')[1]));
$t->check('C a VLAN given as text for its id is read the same', 'add' === $only($preview(['vlans' => [['parent' => 'eth2', 'vid' => '40', 'address' => '10.40.5.1/24']]]), 'vlans')[0]['status']);
$t->check('C a VLAN with a field of the wrong type is Refused', 'refused' === $only($preview(['vlans' => [['parent' => 'eth2', 'vid' => [40], 'address' => '10.40.5.1/24']]]), 'vlans')[0]['status']);
$t->check('C a VLAN without network.vlan is Refused', ['permission'] === $codes($only($preview(['vlans' => [$newVlan]], [], ['vlans' => false] + $all), 'vlans')[0]));
$envOff = ['supported' => false] + $env;
$off = P::preview(['vlans' => [$newVlan]], $state, $all, function (array $i, array $rows) use ($envOff) {
    return NetworkManagement::vlanRequest('add', $i, $rows, $envOff);
});
$t->check('C a server without netplan or NetworkManager refuses the VLAN', ['vlans:unsupported'] === $codes($off['sections']['vlans'][0]));

// C5 menu limits
$m = [['menu' => 'Boot A', 'scope' => 'Branch']];
$t->check('C a menu limit the server has is Same', ['same'] === array_column($only($preview(['menuLimits' => $m]), 'menuLimits'), 'status'));
$addM = ['menu' => 'Boot A', 'scope' => 'Lab'];
$item = $only($preview(['menuLimits' => [$addM]]), 'menuLimits')[0];
$t->check('C a menu limit the server lacks is Add', 'add' === $item['status'] && 3 === $item['op']['menuID'] && 'Lab' === $item['op']['scopeName']);
$item = $only($preview(['menuLimits' => [['menu' => 'No Menu', 'scope' => 'Lab']]]), 'menuLimits')[0];
$t->check('C a menu that does not exist refuses that limit only', 'refused' === $item['status'] && ['menu:missing_reference'] === $codes($item));
$item = $only($preview(['menuLimits' => [['menu' => 'Boot A', 'scope' => 'No Scope']]]), 'menuLimits')[0];
$t->check('C a scope that does not exist refuses that limit only', 'refused' === $item['status'] && ['scope:missing_reference'] === $codes($item));
$item = $only($preview(['menuLimits' => [['menu' => 'Managed Menu', 'scope' => 'Lab']]]), 'menuLimits')[0];
$t->check('C a menu entry that a registration profile manages is Refused', 'refused' === $item['status'] && ['menu:managed'] === $codes($item));
$dupMenu = ['menus' => [3 => 'Boot A', 9 => 'boot a']] + $state;
$item = $only($preview(['menuLimits' => [$addM]], $dupMenu), 'menuLimits')[0];
$t->check('C two menu entries with one name: Refused as ambiguous', ['menu:ambiguous'] === $codes($item));
$p = $preview(['scopes' => [$new], 'menuLimits' => [['menu' => 'Boot B', 'scope' => 'Annex']]]);
$t->check('C a limit to a scope that the same file adds is Add', ['add'] === array_column($only($p, 'menuLimits'), 'status'));
$p = $preview(['scopes' => [$noProfile], 'menuLimits' => [['menu' => 'Boot B', 'scope' => 'Annex']]]);
$t->check('C a limit to a scope that was Refused is Refused', ['refused'] === array_column($only($p, 'menuLimits'), 'status'));
$t->check('C the same limit twice in the file: the second is Refused', ['add', 'refused'] === array_column($only($preview(['menuLimits' => [$addM, $addM]]), 'menuLimits'), 'status'));
$first = ['menu' => 'Boot B', 'scope' => 'Branch'];
$second = ['menu' => 'Boot B', 'scope' => 'Lab'];
$p = $preview(['menuLimits' => [$first, $second, $addM]]);
$notes = array_map(
    function ($i) {
        return $i['notes'] ?? [];
    },
    $only($p, 'menuLimits')
);
$t->check(
    'C the first limit on an entry with none carries the note that it hides the entry elsewhere; a second one, and an entry that is already limited, do not',
    [['limits_hide_others'], [], []] === $notes
);
$t->check('C a menu limit without ipxe.edit is Refused', ['permission'] === $codes($only($preview(['menuLimits' => [$addM]], [], ['menuLimits' => false] + $all), 'menuLimits')[0]));
$t->check('C a limit that the file lacks is left alone: no item for it', [] === $only($preview(['menuLimits' => []]), 'menuLimits'));

// C6 counts, order, and that a preview writes nothing
$p = $preview(['settings' => $changed, 'scopes' => [$new, $s[0]], 'reservations' => [$add, $take]]);
$t->check('C the counts add up over every section', ['add' => 2, 'change' => 1, 'same' => 1, 'refused' => 1] === $p['counts']);
$t->check('C the sections come in the order the import applies them', ['settings', 'vlans', 'scopes', 'reservations', 'menuLimits'] === array_keys($p['sections']));
$before = serialize($state);
$preview($doc);
$t->check('C a preview does not change the state it reads', $before === serialize($state));
$t->check(
    'C the preview takes no writer: only the file, the state, the permissions and the VLAN check',
    ['doc', 'state', 'can', 'vlanRequest'] === array_map(
        function ($p) {
            return $p->getName();
        },
        (new \ReflectionMethod(P::class, 'preview'))->getParameters()
    )
);

// ---- D: apply ----------------------------------------------------------------
/**
 * A writer that records each call.
 */
class RecordingWriter implements NetworkProfileWriter
{
    /** @var array */
    public $calls = [];
    /** @var string section name to throw in */
    public $failOn = '';

    public function submitSettings(array $values): int
    {
        $this->calls[] = ['settings', $values];
        return $this->_fail('settings');
    }
    public function addVlan(array $values): int
    {
        $this->calls[] = ['vlan', $values];
        return $this->_fail('vlan');
    }
    public function addScope(array $values, bool $enabled): int
    {
        $this->calls[] = ['scope+', $values['name'], $enabled];
        return $this->_fail('scope+');
    }
    public function editScope(int $id, array $values, bool $enabled, bool $enabledChanged): void
    {
        $this->calls[] = ['scope~', $id, $values['name'], $enabled, $enabledChanged];
        $this->_fail('scope~');
    }
    public function addReservation(array $values, bool $enabled): int
    {
        $this->calls[] = ['res+', $values['client'], $enabled];
        return $this->_fail('res+');
    }
    public function editReservation(int $id, array $values, bool $enabled, bool $enabledChanged): void
    {
        $this->calls[] = ['res~', $id, $values['address'], $enabled, $enabledChanged];
        $this->_fail('res~');
    }
    public function addMenuLimit(int $menuID, string $scopeName): void
    {
        $this->calls[] = ['menu+', $menuID, $scopeName];
        $this->_fail('menu+');
    }
    private function _fail($name): int
    {
        if ($name === $this->failOn) {
            throw new \RuntimeException('SQL says: secret value');
        }
        return 1;
    }
}

$fileDoc = [
    'settings' => $changed,
    'vlans' => [$newVlan, $doc['vlans'][0]],
    'scopes' => [$new, array_merge($s[0], ['enabled' => false]), $badnet],
    'reservations' => [$add, $r[0], $take],
    'menuLimits' => [$addM, $m[0]],
];
$plan = $preview($fileDoc);
$w = new RecordingWriter();
$res = P::apply($plan, $w);
$t->check(
    'D apply writes the Add and Change objects, in the order of the sections',
    ['settings', 'vlan', 'scope+', 'scope~', 'res+', 'menu+'] === array_column($w->calls, 0)
);
$t->check(
    'D a scope change passes its id and whether "enabled" changed',
    ['scope~', 1, 'Branch', false, true] === $w->calls[3]
);
$t->check('D the Same and Refused objects are not written', 6 === count($w->calls));
$t->check(
    'D the result counts each section',
    ['add' => 0, 'change' => 1, 'same' => 0, 'refused' => 0, 'failed' => 0] === $res['sections']['settings']
    && ['add' => 1, 'change' => 0, 'same' => 1, 'refused' => 0, 'failed' => 0] === $res['sections']['vlans']
    && ['add' => 1, 'change' => 1, 'same' => 0, 'refused' => 1, 'failed' => 0] === $res['sections']['scopes']
    && ['add' => 1, 'change' => 0, 'same' => 1, 'refused' => 1, 'failed' => 0] === $res['sections']['reservations']
    && ['add' => 1, 'change' => 0, 'same' => 1, 'refused' => 0, 'failed' => 0] === $res['sections']['menuLimits']
);
$methods = array_map(
    function ($m) {
        return $m->getName();
    },
    (new \ReflectionClass(NetworkProfileWriter::class))->getMethods()
);
$t->check(
    'D the writer has no method that deletes: only submit, add, edit',
    [] === preg_grep('/delete|remove|destroy|clear|truncate|drop|replace|^set/i', $methods)
    && 7 === count($methods)
);
$w = new RecordingWriter();
$w->failOn = 'scope+';
$res = P::apply($plan, $w);
$t->check(
    'D a write that throws is counted failed, and the rest still run',
    1 === $res['sections']['scopes']['failed'] && 0 === $res['sections']['scopes']['add']
    && 1 === $res['sections']['scopes']['change'] && 1 === $res['sections']['reservations']['add']
);
$t->check(
    'D a failure names the class of the exception and never its message',
    [['section' => 'scopes', 'label' => 'Annex 10.40.0.0/24', 'error' => 'RuntimeException']] === $res['failed']
    && false === strpos(json_encode($res), 'secret value')
);
$w = new RecordingWriter();
P::apply($preview($doc), $w);
$t->check('D a file equal to the server writes nothing', [] === $w->calls);
// A site-only scope is written disabled (a new one) or with its flag unchanged (an existing one).
$w = new RecordingWriter();
P::apply($preview(['scopes' => [$siteDoc, $siteOld]]), $w);
$t->check(
    'D a site-only scope is written as a disabled add, and an existing one as an edit with its flag unchanged',
    [['scope+', 'Annex Site', false], ['scope~', 1, 'Branch', true, false]] === $w->calls
);
$w = new RecordingWriter();
P::apply($preview($fileDoc, [], ['settings' => false, 'vlans' => false, 'scopes' => false, 'reservations' => false, 'menuLimits' => false]), $w);
$t->check('D a user with no section permission writes nothing', [] === $w->calls);

// ---- E: round trip -------------------------------------------------------------
/**
 * A writer that keeps rows as the managers shape them, and applies a settings
 * request at once as the daemon does.
 */
class StoreWriter implements NetworkProfileWriter
{
    /** @var array */
    public $state;
    /** @var int */
    private $_next = 100;

    public function __construct(array $state)
    {
        $this->state = $state;
    }
    public function submitSettings(array $values): int
    {
        $this->state['config'] = $values + $this->state['config'];
        return 1;
    }
    public function addVlan(array $values): int
    {
        $this->state['vlans'][] = [
            'id' => ++$this->_next, 'parent' => $values['parent'], 'vid' => $values['vid'],
            'address' => $values['address'], 'state' => 'pending', 'action' => 'add',
        ];
        return $this->_next;
    }
    public function addScope(array $values, bool $enabled): int
    {
        $this->state['scopes'][] = $values + ['id' => ++$this->_next, 'enabled' => $enabled];
        return $this->_next;
    }
    public function editScope(int $id, array $values, bool $enabled, bool $enabledChanged): void
    {
        foreach ($this->state['scopes'] as $i => $row) {
            if ($row['id'] === $id) {
                $this->state['scopes'][$i] = $values + ['id' => $id, 'enabled' => $enabled];
            }
        }
    }
    public function addReservation(array $values, bool $enabled): int
    {
        $this->state['reservations'][] = $values + ['id' => ++$this->_next, 'enabled' => $enabled];
        return $this->_next;
    }
    public function editReservation(int $id, array $values, bool $enabled, bool $enabledChanged): void
    {
        foreach ($this->state['reservations'] as $i => $row) {
            if ($row['id'] === $id) {
                $this->state['reservations'][$i] = $values + ['id' => $id, 'enabled' => $enabled];
            }
        }
    }
    public function addMenuLimit(int $menuID, string $scopeName): void
    {
        foreach ($this->state['scopes'] as $row) {
            if (0 === strcasecmp($row['name'], $scopeName)) {
                $this->state['menuPairs'][] = ['menuID' => $menuID, 'scopeID' => $row['id']];
                return;
            }
        }
        throw new \RuntimeException('no scope');
    }
    /**
     * The administrator confirms every VLAN the daemon applied.
     *
     * @return void
     */
    public function confirmVlans(): void
    {
        foreach ($this->state['vlans'] as $i => $row) {
            if ('pending' === $row['state']) {
                $this->state['vlans'][$i]['state'] = 'confirmed';
            }
        }
    }
}
$exportOf = function (array $st) {
    return P::export($st, ['settings' => true, 'vlans' => true], 'T', 'V');
};
$source = $state;
$source['vlans'] = [$vlanRow([])];
$wanted = $exportOf($source);
$empty = ['scopes' => [], 'reservations' => [], 'vlans' => [], 'menuPairs' => [],
    'config' => array_merge($config, ['DHCP_lease_time' => '1800', 'DHCP_router' => '192.0.2.2'])] + $state;
$store = new StoreWriter($empty);
$parsed = P::parse(P::encode($wanted));
$runPlan = function (StoreWriter $store) use ($parsed, $all, $ifaces) {
    $env = ['supported' => true, 'interfaces' => $ifaces, 'scopes' => $store->state['scopes'],
        'routes' => '', 'vlanConfig' => '', 'serverAddress' => '192.0.2.10'];
    $plan = P::preview(
        $parsed['doc'],
        $store->state,
        $all,
        function (array $i, array $rows) use ($env) {
            return NetworkManagement::vlanRequest('add', $i, $rows, $env);
        }
    );
    return [$plan, P::apply($plan, $store)];
};
list($plan, $res) = $runPlan($store);
$t->check('E import into an empty server: nothing is refused', 0 === $plan['counts']['refused']);
$store->confirmVlans();
$t->check(
    'E export, import into an empty server, export again: the documents are equal',
    $wanted === $exportOf($store->state)
);
list($plan2) = $runPlan($store);
$t->check(
    'E the same file imported again is all Same',
    0 === $plan2['counts']['add'] + $plan2['counts']['change'] + $plan2['counts']['refused']
    && $plan2['counts']['same'] > 0
);
$more = $store->state;
$more['scopes'][] = $scopeRow(['id' => 900, 'name' => 'Extra', 'network' => '10.77.0.0', 'rangeStart' => '10.77.0.100', 'rangeEnd' => '10.77.0.200', 'router' => '10.77.0.1', 'regProfileID' => null]);
$store2 = new StoreWriter($more);
list($plan3) = $runPlan($store2);
$names = array_column($store2->state['scopes'], 'name');
$t->check('E an object the file lacks stays on the server', in_array('Extra', $names, true) && 0 === $plan3['counts']['refused']);

$t->finish();
