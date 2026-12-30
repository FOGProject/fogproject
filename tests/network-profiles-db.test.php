<?php
/**
 * The network profile against a real database: the reads of the export, the
 * writes of the import, and a round trip (#2313 phase 7).
 *
 * A fake database answers the SQL the managers send and so cannot say whether
 * that SQL is valid. This one runs it. Like tests/network-leases-db.test.php it
 * needs a server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-profiles-db.test.php
 *
 * It makes its own scratch database and drops it. Every table is made from
 * the schema manifest (commons/schema-expected.php), none by hand: a
 * hand-written table once named a column the real table did not have, and the
 * test passed while the page failed (#2313 phase 6).
 *
 *   A  the reads: menu names, managed menus, registration profiles, menu pairs
 *   B  the writes of NetworkProfileDbWriter: scope, reservation, menu limit,
 *      settings request, VLAN request
 *   C  a round trip: export, import into an empty database, export again
 *
 * Usage: php tests/network-profiles-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\User;
use FOG\Managers\NetworkReservationManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\NetworkVlanManager;
use FOG\Net\NetworkProfileDbWriter;
use FOG\Net\NetworkProfiles as P;
use FOG\Pages\NetworkManagement;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network profile SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netprofiles_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
// A transaction a defect leaves open would hold a metadata lock and hang the
// DROP below. Fail fast instead.
$admin->exec('SET SESSION lock_wait_timeout = 5');
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkDb extends FogFakeDb
{
    /** @var \PDO */
    public $real;

    /**
     * @return \PDO the real connection
     */
    public function link()
    {
        return $this->real;
    }
}

FogTestHarness::boot('network-profiles-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$tables = ['networkScopes', 'networkReservations', 'networkVlans', 'networkSettingsRequests',
    'pxeMenu', 'pxeMenuScopes', 'regProfiles', 'hosts', 'hostMAC', 'tasks',
    'nfsGroups', 'nfsGroupMembers', 'networkScopeNodes'];
// The managers' own SELECTs and writes go through query()/fetch()/get(); run
// them on the real connection. Anything else (the hook event lookup, the audit
// row) falls through to the fake.
$fake->responder = function ($sql, $params) use ($pdo, $tables) {
    $own = 1 === preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)/i', $sql);
    foreach ($tables as $table) {
        $own = $own || false !== strpos($sql, '`' . $table . '`');
    }
    if (!$own) {
        return null;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->columnCount() > 0 ? $st->fetchAll() : [];
};
$t = new FogChecks();

// An administrator ('*'), so no site scope narrows the host match.
$acting = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $acting);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// Every table comes from the manifest.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($tables as $table) {
    if (!isset($manifest['tables'][$table]['create'])) {
        fwrite(STDERR, "FAIL: $table is not in schema-expected.php\n");
        exit(1);
    }
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}
// A log of the nsEnabled each INSERT carried. A row that is inserted enabled
// and disabled a moment later ends up off, so only the INSERT shows it.
$pdo->exec('CREATE TABLE `scopeInsertLog` (`name` VARCHAR(255), `enabled` TINYINT)');
$pdo->exec(
    'CREATE TRIGGER `scopeInsertLogger` AFTER INSERT ON `networkScopes` FOR EACH ROW '
    . 'INSERT INTO `scopeInsertLog` VALUES (NEW.`nsName`, NEW.`nsEnabled`)'
);

// ---- The server ---------------------------------------------------------------
$config = [
    'NET_interface' => 'eth0', 'NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_proxy' => '',
    'DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.200', 'DHCP_router' => '192.0.2.1',
    'DHCP_dns_server_ip' => '192.0.2.10', 'DHCP_lease_time' => '3600', 'DHCP_ntp_servers' => '',
    'DHCP_domain_search' => '', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_dns' => '',
    'DHCP6_stateless' => '', 'DHCP6_ra' => '', 'DHCP6_slaac' => '', 'DHCP6_boot_only' => '', 'DHCP_dnsmasq_dns' => '',
    'DHCP_dnsmasq_domain' => '',
];
$ifaces = [
    ['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => [], 'fog' => true],
    ['name' => 'eth1', 'mac' => '', 'up' => true, 'ipv4' => ['203.0.113.5/24'], 'ipv6' => [], 'fog' => false],
    ['name' => 'eth2', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => [], 'fog' => false],
];
$pdo->exec("INSERT INTO `hosts` (`hostName`,`hostIP`) VALUES ('labpc01','')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`) VALUES (1,'aa:bb:cc:dd:ee:01')");
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`) VALUES ('Boot A'),('Managed Menu'),('Boot B')"
);
$pdo->exec(
    "INSERT INTO `regProfiles` (`rpName`,`rpSlug`,`rpMask`,`rpMenuID`,`rpEnabled`) VALUES "
    . "('Lab Registration','lab','LAB-##',2,1),('Spare','spare','SP-##',NULL,0)"
);

// Two storage nodes, in two groups: a scope can prefer one of them.
$pdo->exec("INSERT INTO `nfsGroups` (`ngName`) VALUES ('default'),('siteb')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmMemberName`,`ngmGroupID`,`ngmRootPath`,`ngmFTPPath`,`ngmHostname`,`ngmUser`,`ngmPass`) VALUES "
    . "('main-node',1,'/images','/images','10.0.0.1','fog','x'),('siteb-node',2,'/images','/images','10.0.0.2','fog','x')"
);

$scopes = new NetworkScopeManager();

// ---- A: the reads ---------------------------------------------------------------
$t->check(
    'A menuNames reads every menu entry by id',
    [1 => 'Boot A', 2 => 'Managed Menu', 3 => 'Boot B'] === $scopes->menuNames()
);
$t->check(
    'A managedMenus reads the entry a registration profile owns, with the profile name',
    [2 => 'Lab Registration'] === $scopes->managedMenus()
);
$t->check(
    'A regProfiles reads id, name and whether it is on, by name',
    [1 => ['name' => 'Lab Registration', 'enabled' => true], 2 => ['name' => 'Spare', 'enabled' => false]]
    === $scopes->regProfiles()
);
$t->check('A menuPairs is empty while no entry is limited', [] === $scopes->menuPairs());

// ---- B: the writes of the import ---------------------------------------------------
$env = ['supported' => true, 'interfaces' => $ifaces, 'scopes' => [], 'routes' => '',
    'vlanConfig' => '', 'serverAddress' => '192.0.2.10'];
$stateOf = function () use ($config, $ifaces, $scopes, $pdo) {
    return [
        'config' => $config,
        'interfaces' => $ifaces,
        'disabled' => ['settings' => '', 'scopes' => '', 'reservations' => ''],
        'scopes' => $scopes->all(),
        'reservations' => (new NetworkReservationManager())->all(),
        'vlans' => (new NetworkVlanManager())->listing(),
        'regProfiles' => array_map(
            function ($r) {
                return $r['name'];
            },
            $scopes->regProfiles()
        ),
        'storageNodes' => $pdo->query(
            'SELECT `ngmID`,`ngmMemberName` FROM `nfsGroupMembers`'
        )->fetchAll(\PDO::FETCH_KEY_PAIR),
        'storageGroups' => $pdo->query(
            'SELECT `ngID`,`ngName` FROM `nfsGroups`'
        )->fetchAll(\PDO::FETCH_KEY_PAIR),
        'menus' => $scopes->menuNames(),
        'managedMenus' => $scopes->managedMenus(),
        'menuPairs' => $scopes->menuPairs(),
    ];
};
$all = ['settings' => true, 'vlans' => true, 'scopes' => true, 'reservations' => true, 'menuLimits' => true];
$import = function (array $doc) use ($stateOf, $all, $env) {
    $state = $stateOf();
    $env['scopes'] = $state['scopes'];
    $plan = P::preview(
        $doc,
        $state,
        $all,
        function (array $i, array $rows) use ($env) {
            return NetworkManagement::vlanRequest('add', $i, $rows, $env);
        }
    );
    return [$plan, P::apply($plan, new NetworkProfileDbWriter(1))];
};
$export = function () use ($stateOf) {
    return P::export($stateOf(), ['settings' => true, 'vlans' => true], 'T', 'V');
};
$confirmVlans = function () use ($pdo) {
    $pdo->exec("UPDATE `networkVlans` SET `nvState` = 'confirmed' WHERE `nvState` = 'pending'");
};

$source = [
    'format' => 'fog-network-profile', 'version' => 1,
    'settings' => ['DHCP_lease_time' => '7200'] + array_diff_key(
        \FOG\Net\NetworkSettings::currentValues($config),
        ['DHCP_lease_time' => 1]
    ),
    'vlans' => [['parent' => 'eth2', 'vid' => 30, 'address' => '10.30.0.1/24']],
    'scopes' => [
        ['name' => 'Branch', 'description' => 'Branch office', 'family' => 'v4', 'vlan' => 20, 'kind' => 'relay',
            'interface' => '', 'network' => '10.20.0.0', 'prefix' => 24, 'rangeStart' => '10.20.0.100',
            'rangeEnd' => '10.20.0.200', 'router' => '10.20.0.1', 'dns' => '10.20.0.2', 'leaseTime' => 3600,
            'enabled' => true, 'regProfile' => 'Lab Registration', 'storageNodes' => ['siteb-node', 'main-node']],
        ['name' => 'Lab', 'description' => '', 'family' => 'v4', 'vlan' => null, 'kind' => 'direct',
            'interface' => 'eth1', 'network' => '203.0.113.0', 'prefix' => 24, 'rangeStart' => '203.0.113.100',
            'rangeEnd' => '203.0.113.200', 'router' => '', 'dns' => '', 'leaseTime' => null,
            'enabled' => false, 'regProfile' => null],
    ],
    'reservations' => [
        ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => 'pc-01', 'enabled' => true],
        ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.51', 'hostname' => '', 'enabled' => false],
    ],
    'menuLimits' => [['menu' => 'Boot A', 'scope' => 'Branch'], ['menu' => 'Boot A', 'scope' => 'Lab']],
];
list($plan, $res) = $import($source);
$t->check(
    'B the first import writes every object and refuses none',
    0 === $plan['counts']['refused'] && 0 === array_sum(array_column($res['sections'], 'failed'))
    && [] === $res['failed']
    && 7 + 1 === $plan['counts']['add'] + $plan['counts']['change']
);
$row = $pdo->query("SELECT * FROM `networkScopes` WHERE `nsName` = 'Branch'")->fetch();
$t->check(
    'B a scope is stored with its registration profile id, its VLAN and its lease time',
    1 === (int)$row['nsRegProfileID'] && 20 === (int)$row['nsVLAN'] && 3600 === (int)$row['nsLeaseTime']
    && '10.20.0.0' === $row['nsNetwork'] && 1 === (int)$row['nsEnabled'] && 'pending' === $row['nsState']
);
$nodeIdsOf = function ($name) use ($pdo) {
    return array_map(
        'intval',
        $pdo->query(
            'SELECT `nsnNodeID` FROM `networkScopeNodes` JOIN `networkScopes` ON `nsID` = `nsnScopeID` '
            . "WHERE `nsName` = '$name' ORDER BY `nsnNodeID`"
        )->fetchAll(\PDO::FETCH_COLUMN)
    );
};
$t->check('B a scope is stored with the ids of its site storage nodes', [1, 2] === $nodeIdsOf('Branch'));
$row = $pdo->query("SELECT * FROM `networkScopes` WHERE `nsName` = 'Lab'")->fetch();
$t->check('B a scope that the file turns off is stored off', 0 === (int)$row['nsEnabled'] && null === $row['nsRegProfileID']);
$t->check('B a scope that names no node stores no junction rows', [] === $nodeIdsOf('Lab'));
$inserted = [];
foreach ($pdo->query('SELECT `name`, `enabled` FROM `scopeInsertLog`')->fetchAll() as $logged) {
    $inserted[$logged['name']] = (int)$logged['enabled'];
}
$t->check(
    'B a scope the file turns off is INSERTED off: the row is never enabled, not even for a moment',
    ['Branch' => 1, 'Lab' => 0] === $inserted
);
// PHP 7.4's pdo_mysql returns integer columns as strings (8.1+ returns
// ints), and CI runs this test on 7.4, so the raw reads are cast here.
$rows = array_map(
    function ($r) {
        return [
            'nrClient' => $r['nrClient'],
            'nrHostID' => null === $r['nrHostID'] ? null : (int)$r['nrHostID'],
            'nrEnabled' => (int)$r['nrEnabled'],
        ];
    },
    $pdo->query('SELECT `nrClient`,`nrHostID`,`nrEnabled` FROM `networkReservations` ORDER BY `nrClient`')->fetchAll()
);
$t->check(
    'B a reservation is linked to the FOG host of its MAC, and one turned off is stored off',
    [['nrClient' => 'aa:bb:cc:dd:ee:01', 'nrHostID' => 1, 'nrEnabled' => 1],
        ['nrClient' => 'aa:bb:cc:dd:ee:02', 'nrHostID' => null, 'nrEnabled' => 0]] === $rows
);
$t->check(
    'B a menu limit is stored: the entry is limited to both scopes it names',
    [['menuID' => 1, 'scopeID' => 1], ['menuID' => 1, 'scopeID' => 2]] === $scopes->menuPairs()
);
$request = $pdo->query('SELECT `nsrPayload`,`nsrState` FROM `networkSettingsRequests`')->fetchAll();
$t->check(
    'B the settings go in as one pending request, not into any file',
    1 === count($request) && 'pending' === $request[0]['nsrState']
    && '7200' === (json_decode($request[0]['nsrPayload'], true)['DHCP_lease_time'] ?? null)
);
$vlan = array_map(
    function ($r) {
        $r['nvVID'] = (int)$r['nvVID'];
        return $r;
    },
    $pdo->query('SELECT `nvParent`,`nvVID`,`nvAddress`,`nvState`,`nvAction` FROM `networkVlans`')->fetchAll()
);
$t->check(
    'B a VLAN goes in as a pending add request, never confirmed',
    [['nvParent' => 'eth2', 'nvVID' => 30, 'nvAddress' => '10.30.0.1/24', 'nvState' => 'pending', 'nvAction' => 'add']] === $vlan
);
$before = $pdo->query('SELECT COUNT(*) FROM `networkScopes`')->fetchColumn();
$pdo->exec("INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) VALUES (3,1)");
list($plan2) = $import(['format' => 'fog-network-profile', 'version' => 1, 'menuLimits' => [['menu' => 'Boot A', 'scope' => 'Lab']]]);
$t->check(
    'B a menu limit that exists is Same, and the limits of other entries stay',
    ['same' => 1] === array_filter($plan2['counts']) && [['menuID' => 1, 'scopeID' => 1], ['menuID' => 1, 'scopeID' => 2], ['menuID' => 3, 'scopeID' => 1]] === $scopes->menuPairs()
);
$t->check('B the import deleted no scope', $before === $pdo->query('SELECT COUNT(*) FROM `networkScopes`')->fetchColumn());

// ---- C: round trip -----------------------------------------------------------------
$confirmVlans();
$doc1 = $export();
$t->check(
    'C the export of the database holds every object, by name',
    ['Branch', 'Lab'] === array_column($doc1['scopes'], 'name')
    && 'Lab Registration' === $doc1['scopes'][0]['regProfile']
    && ['main-node', 'siteb-node'] === $doc1['scopes'][0]['storageNodes'] && !array_key_exists('storageNodes', $doc1['scopes'][1])
    && [['parent' => 'eth2', 'vid' => 30, 'address' => '10.30.0.1/24']] === $doc1['vlans']
    && 2 === count($doc1['reservations']) && false === $doc1['reservations'][1]['enabled']
    && [['menu' => 'Boot A', 'scope' => 'Branch'], ['menu' => 'Boot A', 'scope' => 'Lab'], ['menu' => 'Boot B', 'scope' => 'Branch']] === $doc1['menuLimits']
);
foreach (['networkScopes', 'networkReservations', 'networkVlans', 'networkSettingsRequests', 'pxeMenuScopes', 'networkScopeNodes'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$t->check('C the database is empty of the profile', [] === $export()['scopes'] && [] === $export()['menuLimits']);
list($plan3, $res3) = $import(json_decode(json_encode($doc1), true));
$confirmVlans();
$doc2 = $export();
$t->check('C nothing is refused or failed on the empty database', 0 === $plan3['counts']['refused'] && [] === $res3['failed']);
$t->check('C export, import into an empty database, export again: equal', $doc1 === $doc2);
list($plan4) = $import(json_decode(json_encode($doc2), true));
$t->check(
    'C the same file imported again is all Same',
    0 === $plan4['counts']['add'] + $plan4['counts']['change'] + $plan4['counts']['refused']
);

// ---- D: the other writers of a scope keep the node ---------------------------------
$nodeOf = function () use ($nodeIdsOf) {
    return $nodeIdsOf('Branch');
};
$branch = $pdo->query("SELECT `nsID` FROM `networkScopes` WHERE `nsName` = 'Branch'")->fetchColumn();
$scopes->setEnabled((int)$branch, false);
$scopes->setEnabled((int)$branch, true);
$t->check('D the enable and disable toggle keeps the site storage nodes', [1, 2] === $nodeOf());
$edit = json_decode(json_encode($doc2), true);
$edit['scopes'][0]['description'] = 'Moved';
list($plan5) = $import($edit);
$t->check(
    'D an import that edits the scope and names its nodes keeps the nodes',
    1 === $plan5['counts']['change'] && [1, 2] === $nodeOf()
);
$gone = $edit;
$gone['scopes'][0]['storageNodes'] = ['main-node', 'no-such-node'];
list($plan6) = $import($gone);
$t->check(
    'D an import that names a node this server lacks refuses the scope and keeps the nodes',
    1 === $plan6['counts']['refused'] && [1, 2] === $nodeOf()
);
$shrink = $edit;
$shrink['scopes'][0]['storageNodes'] = ['siteb-node'];
list($plan7) = $import($shrink);
$t->check(
    'D an import with a shorter list replaces the set',
    1 === $plan7['counts']['change'] && [2] === $nodeOf()
);
$clear = $edit;
unset($clear['scopes'][0]['storageNodes']);
list($plan8) = $import($clear);
$t->check(
    'D an import with no storageNodes key empties the set',
    1 === $plan8['counts']['change'] && [] === $nodeOf() && !array_key_exists('storageNodes', $export()['scopes'][0])
);

// ---- E: the storage group of a scope (#2960) --------------------------------------
$groupOf = function () use ($pdo) {
    $v = $pdo->query("SELECT `nsStorageGroupID` FROM `networkScopes` WHERE `nsName` = 'Branch'")->fetchColumn();
    return null === $v ? null : (int)$v;
};
$withGroup = $clear;
$withGroup['scopes'][0]['storageGroup'] = 'SITEB';
list($plan9) = $import($withGroup);
$t->check(
    'E an import that names a storage group stores its id and no node list (*)',
    1 === $plan9['counts']['change'] && 2 === $groupOf() && [] === $nodeOf()
);
$out = $export();
$t->check(
    'E the export names the group by name, and has no storageNodes key (*)',
    'siteb' === ($out['scopes'][0]['storageGroup'] ?? null) && !array_key_exists('storageNodes', $out['scopes'][0])
);
list($plan10) = $import(json_decode(json_encode($out), true));
$notSame = count(array_filter($plan10['sections']['scopes'], function ($i) {
    return 'same' !== $i['status'];
}));
$t->check(
    'E the exported file imports back as Same, and the group is kept (*)',
    0 === $notSame && 2 === $groupOf()
);
$bothDoc = $withGroup;
$bothDoc['scopes'][0]['storageNodes'] = ['main-node'];
list($plan11) = $import($bothDoc);
$t->check(
    'E a file with a node list and a group refuses the scope and keeps the group',
    1 === $plan11['counts']['refused'] && 2 === $groupOf()
);
list($plan12) = $import($clear);
$t->check('E a file with no storageGroup key clears the group', 1 === $plan12['counts']['change'] && null === $groupOf());

// ---- F: a site with no network (#3688) -----------------------------------------
$codesOf = function (array $plan, $section) {
    $out = [];
    foreach ($plan['sections'][$section] as $item) {
        foreach ($item['errors'] as $e) {
            $out[] = $e['field'] . ':' . $e['code'];
        }
    }
    return $out;
};
$doc = function (array $scopes, array $limits = []) {
    return ['format' => 'fog-network-profile', 'version' => 1, 'scopes' => $scopes, 'menuLimits' => $limits];
};
$siteDoc = function ($name, array $over = []) {
    return $over + ['name' => $name, 'description' => '', 'family' => 'v4', 'vlan' => null,
        'network' => null, 'prefix' => null, 'enabled' => false, 'regProfile' => null, 'storageNodes' => ['siteb-node']];
};
list($plan13, $res13) = $import($doc([$siteDoc('Site 1'), $siteDoc('Site 2', ['storageNodes' => []])]));
$t->check(
    'F a site with no network and no nodes is refused, one with a node is Add',
    ['storageNodes:site_needs_nodes'] === $codesOf($plan13, 'scopes') && 1 === $plan13['counts']['add'] && [] === $res13['failed']
);
list(, $res14) = $import($doc([$siteDoc('Site 2', ['storageNodes' => [], 'storageGroup' => 'siteb'])]));
$siteRows = $pdo->query("SELECT * FROM `networkScopes` WHERE `nsName` LIKE 'Site _' ORDER BY `nsName`")->fetchAll();
$t->check(
    'F two sites with no network are stored: NULL network, NULL prefix, disabled',
    [] === $res14['failed'] && 2 === count($siteRows)
    && [null, null] === array_column($siteRows, 'nsNetwork') && [null, null] === array_column($siteRows, 'nsPrefix')
    && [0, 0] === array_map('intval', array_column($siteRows, 'nsEnabled'))
);
$exported = array_column($export()['scopes'], null, 'name');
$t->check(
    'F the export writes null for the network and the prefix',
    array_key_exists('network', $exported['Site 1']) && null === $exported['Site 1']['network'] && null === $exported['Site 1']['prefix']
);
$sites = json_decode(json_encode($doc([$exported['Site 1'], $exported['Site 2']])), true);
list($plan15) = $import($sites);
$t->check('F the exported sites import back as Same', 2 === $plan15['counts']['same'] && 0 === $plan15['counts']['change'] + $plan15['counts']['refused']);
$pdo->exec("DELETE FROM `networkScopes` WHERE `nsName` LIKE 'Site _'");
list($plan16, $res16) = $import($sites);
$again = array_column($export()['scopes'], null, 'name');
$t->check(
    'F export, delete, import, export again: equal',
    2 === $plan16['counts']['add'] && [] === $res16['failed']
    && [$exported['Site 1'], $exported['Site 2']] === [$again['Site 1'], $again['Site 2']]
);
list($plan17) = $import($doc([], [['menu' => 'Boot B', 'scope' => 'Site 1']]));
$t->check(
    'F a menu limit that names such a site is Refused and not stored',
    ['scope:no_network'] === $codesOf($plan17, 'menuLimits')
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `pxeMenuScopes` JOIN `networkScopes` ON `nsID` = `pmsScopeID` WHERE `nsNetwork` IS NULL")->fetchColumn()
);
$refusedByWriter = false;
try {
    (new NetworkProfileDbWriter(1))->addMenuLimit(3, 'Site 1');
} catch (\Exception $e) {
    $refusedByWriter = 'The scope has no network.' === $e->getMessage();
}
$t->check('F the writer refuses such a menu limit too', $refusedByWriter);
list($plan18) = $import($doc([$siteDoc('Site 3', ['regProfile' => 'Lab Registration'])]));
$t->check('F a registration profile on such a site is Refused', ['regProfile:profile_no_network'] === $codesOf($plan18, 'scopes'));
list($plan19) = $import($doc([$siteDoc('Site 3', ['network' => '10.88.0.0'])]));
list($plan20) = $import($doc([$siteDoc('Site 3', ['prefix' => 24])]));
$t->check(
    'F a file with only one of network and prefix is Refused on the other one',
    ['prefix:invalid'] === $codesOf($plan19, 'scopes') && ['network:invalid'] === $codesOf($plan20, 'scopes')
);
list($plan21) = $import($doc([$siteDoc('Site 3', ['rangeStart' => '10.88.0.10', 'rangeEnd' => '10.88.0.20'])]));
$t->check(
    'F a scope with a range and no network is Refused',
    1 === $plan21['counts']['refused']
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `networkScopes` WHERE `nsName` = 'Site 3'")->fetchColumn()
);

$t->finish();
