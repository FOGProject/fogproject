<?php
/**
 * The named schema step gh3688-retire-location converts the locations of the
 * retired location plugin to sites with no network and pins their hosts
 * (#3688).
 *
 * THE RISK. A host that loses its location images from the wrong end of a WAN
 * link, and nobody is told. A plugin that is turned off must not turn on. A
 * half conversion has the settings gone and no sites. A foreign key that stays
 * blocks the delete of a storage group for good.
 *
 * WHAT THIS RUNS, on a scratch database with every other shipped step: the
 * step on the tables of the last plugin release and on the 1.5 tables, then
 * NetworkScopes::siteNodeIDsForHost() on the result.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3688-retire-location-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema gh3688 retire location: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/plugin-retire-db.php';

use FOG\Items\Host;
use FOG\Managers\NetworkScopeManager;
use FOG\Net\NetworkScopes;

/**
 * The step, with the tables of the plugin.
 */
class LocationRetireRig extends PluginRetireRig
{
    const STEP = 'gh3688-retire-location';
    const AUDITS = "`auditLog` WHERE `alType` = 'schema.location.convert'";
    const PLUGIN = 'location';
    const SETTING = "`globalSettings` WHERE `settingKey` = 'FOG_SNAPIN_LOCATION_SEND_ENABLED'";

    /**
     * What an installed plugin leaves.
     *
     * @param array $locations id => [name, group, node, tftp, description]
     * @param array $links     each [location, host], in the order of laID
     * @param int[] $hosts     the hosts
     * @param bool  $old       the 1.5 tables: MyISAM, an ENUM, no foreign key
     * @param array $plugin    pInstalled and pState
     */
    public function install(array $locations, array $links, array $hosts = [1, 2, 3], bool $old = false, array $plugin = ['1', '1']): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS `locationAssoc`');
        $this->pdo->exec('DROP TABLE IF EXISTS `location`');
        $this->pdo->exec('DELETE FROM `networkScopes`');
        $this->start($hosts, $plugin);
        $this->sql(
            'CREATE TABLE `location` (`lID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `lName` VARCHAR(255) NOT NULL,'
            . ' `lDesc` LONGTEXT NOT NULL, `lStorageGroupID` INT NOT NULL, `lStorageNodeID` INT '
            . ($old ? 'NOT NULL' : 'NULL DEFAULT NULL') . ', `lTftpEnabled` '
            . ($old ? "ENUM('0', '1') NOT NULL" : 'TINYINT(1) NOT NULL')
            . ($old ? ') ENGINE=MyISAM' : ', CONSTRAINT `fk_location_lStorageGroupID` FOREIGN KEY (`lStorageGroupID`)'
                . ' REFERENCES `nfsGroups` (`ngID`) ON DELETE RESTRICT, CONSTRAINT `a_hand_named_key` FOREIGN KEY'
                . ' (`lStorageNodeID`) REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE SET NULL) ENGINE=InnoDB')
            . ' DEFAULT CHARSET=utf8'
        );
        $this->sql(
            'CREATE TABLE `locationAssoc` (`laID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `laLocationID` INT NOT NULL,'
            . ' `laHostID` INT NOT NULL'
            . ($old ? ') ENGINE=MyISAM' : ', UNIQUE KEY (`laHostID`), CONSTRAINT `fk_locationAssoc_laLocationID` FOREIGN KEY'
                . ' (`laLocationID`) REFERENCES `location` (`lID`) ON DELETE CASCADE, CONSTRAINT `fk_locationAssoc_laHostID`'
                . ' FOREIGN KEY (`laHostID`) REFERENCES `hosts` (`hostID`) ON DELETE CASCADE) ENGINE=InnoDB')
        );
        foreach ($locations as $id => $l) {
            $this->sql(
                'INSERT INTO `location` (`lID`, `lName`, `lStorageGroupID`, `lStorageNodeID`, `lTftpEnabled`, `lDesc`)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $l[0], $l[1], $l[2], (string)($l[3] ?? 0), $l[4] ?? '']
            );
        }
        foreach ($links as $link) {
            $this->sql('INSERT INTO `locationAssoc` (`laLocationID`, `laHostID`) VALUES (?, ?)', $link);
        }
        $this->sql(
            'INSERT IGNORE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
            . " VALUES ('FOG_SNAPIN_LOCATION_SEND_ENABLED', 'd', '1', 'c')"
        );
    }

    /**
     * Every scope as name => [nodes, group, boot files].
     */
    public function scopes(): array
    {
        $out = [];
        foreach ((new NetworkScopeManager())->all() as $s) {
            $out[$s['name']] = [$s['storageNodeIDs'], (int)$s['storageGroupID'], (int)$s['bootFiles']];
        }
        return $out;
    }

    /**
     * Every host as id => the name of its site.
     */
    public function pins(): array
    {
        return $this->pdo->query(
            'SELECT `hostID`, `nsName` FROM `hosts` LEFT JOIN `networkScopes` ON `nsID` = `hostSiteScopeID` ORDER BY `hostID`'
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /**
     * A scope with a network that is there already.
     */
    public function scope(int $id, string $name): void
    {
        $this->sql(
            'INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`)'
            . " VALUES (?, ?, 'relay', ?, 24, '', '')",
            [$id, $name, '10.' . intdiv($id, 256) . '.' . $id % 256 . '.0']
        );
    }
}

$rig = new LocationRetireRig('schema-named-gh3688-retire-location-db');
$pdo = $rig->pdo;
$t = $rig->t;

$err = $rig->runStep();
$t->check('the step runs on a server that never had the plugin: ' . (string)$err, null === $err);
$t->check('and it reports nothing there', 0 === $rig->count(LocationRetireRig::AUDITS));

// ---------------------------------------------------------------------------
// The tables of the last plugin release.
// ---------------------------------------------------------------------------
$rig->install(
    [
        1 => ['With node', 910, 912, 1, "Two\nlines"],
        2 => ['With group', 920, null, 0],
        3 => ['No hosts', 910, null, 1],
    ],
    [[1, 1], [2, 2]],
    [1, 2, 3, 4]
);
$rig->scope(50, 'Old site');
$rig->sql('UPDATE `hosts` SET `hostSiteScopeID` = 50 WHERE `hostID` IN (1, 3)');
$roleID = (int)$pdo->query('SELECT MIN(`rID`) FROM `roles`')->fetchColumn();
foreach (['location.view', 'location.*', 'locationother.view'] as $grant) {
    $rig->sql('INSERT IGNORE INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (?, ?)', [$roleID, $grant]);
}
$hostsBefore = $rig->hostsWithout('hostSiteScopeID');
$t->check('setup: the plugin has four foreign keys', 4 === $rig->foreignKeys('location', 'locationAssoc'));
$active = new \ReflectionMethod(\FOG\Base\FOGBase::class, 'getActivePlugins');
if (PHP_VERSION_ID < 80100) {
    $active->setAccessible(true);
}
$t->check('setup: the plugin is active', in_array('location', $active->invoke(null), true));

$err = $rig->runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$converted = [
    'Old site' => [[], 0, 0],
    'With node' => [[912], 0, 1],
    'With group' => [[], 920, 0],
    'No hosts' => [[], 910, 1],
];
$t->check('a node wins over the group, and a location with no hosts converts too', $converted == $rig->scopes());
$t->check(
    'each host has the site of its location, a pin is replaced, and the others keep theirs',
    [1 => 'With node', 2 => 'With group', 3 => 'Old site', 4 => null] === $rig->pins()
);
$t->check('nothing else of any host changed', $hostsBefore === $rig->hostsWithout('hostSiteScopeID'));
$t->check(
    'the report has the counts and the replaced pin',
    $rig->says('3 of 3 location(s)', '2 host(s)', '"h1": Its site was "Old site"', 'now "With node"')
    && 'allowed' === $rig->report()[1] && 3 === (int)$rig->report()[2]
);
$t->check('the setting is gone', 0 === $rig->count(LocationRetireRig::SETTING));
$t->check('the plugins row is gone', 0 === $rig->count("`plugins` WHERE `pName` = 'location'"));
$t->check('no foreign key is left', 0 === $rig->foreignKeys('location', 'locationAssoc'));
$t->check(
    'the role grants are gone, and a node that only starts alike keeps its own',
    ['locationother.view'] === $rig->column("SELECT DISTINCT `rpName` FROM `rolePermissions` WHERE `rpName` LIKE 'location%'")
);
$t->check('the rows of the plugin stay', 3 === $rig->count('`location`') && 2 === $rig->count('`locationAssoc`'));

// A converted site is the row that the DHCP Scopes page stores.
$columns = static function (string $name) use ($pdo): array {
    $row = $pdo->query('SELECT * FROM `networkScopes` WHERE `nsName` = ' . $pdo->quote($name))->fetch(\PDO::FETCH_ASSOC);
    return array_diff_key($row, ['nsID' => 1, 'nsName' => 1, 'nsCreatedAt' => 1]);
};
$site = ['name' => 'By hand', 'description' => 'Two lines', 'vlan' => null, 'kind' => 'relay', 'interface' => '',
    'network' => '', 'prefix' => 0, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'dns' => '', 'leaseTime' => null,
    'family' => 'v4', 'enabled' => false, 'bootFiles' => true, 'storageNodeIDs' => [912]];
(new NetworkScopeManager())->add($site, 0);
$t->check(
    'a converted site equals one made by NetworkScopeManager::add(): '
    . json_encode(array_diff_assoc($columns('With node'), $columns('By hand'))),
    $columns('With node') === $columns('By hand')
);

// The real code of the boot path. No address: the pin alone decides.
$nodesOf = static function (int $hostID): array {
    return NetworkScopes::siteNodeIDsForHost(new Host($hostID), '');
};
$t->check('FOG gives host 1 the node of its location', [912] === $nodesOf(1));
$t->check('FOG gives host 2 the enabled nodes of the group: ' . json_encode($nodesOf(2)), in_array(921, $nodesOf(2), true)
    && [] === array_intersect([911, 912], $nodesOf(2)));
$t->check('a host with no location gets none (control)', [] === $nodesOf(4));

$was = [$rig->scopes(), $rig->pins()];
$rig->sql('UPDATE `hosts` SET `hostSiteScopeID` = 50 WHERE `hostID` = 2');
$rig->boot();
$t->check(
    'a boot with the plugin still bundled does not make it active',
    1 === $rig->count("`plugins` WHERE `pName` = 'location'") && !in_array('location', $active->invoke(null), true)
);
$err = $rig->runStep();
$t->check('a second run after a boot succeeds: ' . (string)$err, null === $err);
$t->check(
    'it adds no site, keeps a pin that was changed since, and writes no second report',
    $was[0] === $rig->scopes() && 'Old site' === $rig->pins()[2] && 1 === $rig->count(LocationRetireRig::AUDITS)
);
$pdo->exec('DELETE FROM `networkScopes`');
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 921');
$t->check('a leftover row does not block the delete of a storage node', 0 === $rig->count('`nfsGroupMembers` WHERE `ngmID` = 921'));
$rig->sql(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmUser`, `ngmIsEnabled`, `ngmMaxClients`) VALUES (921, 'node921', 920, '192.0.2.21', '/images', '/images', 'u', '1', 10)"
);

// ---------------------------------------------------------------------------
// The 1.5 tables: 0 for no node, an ENUM, and no unique host.
// ---------------------------------------------------------------------------
$rig->install(
    [
        1 => ['Node', 910, 911, 1],
        2 => ['Tftp off', 910, 0, 0],
        3 => ['Node gone', 920, 999, 1],
        4 => ['Nothing', 999, 0, 1],
        5 => ['Group gone', 999, 912, 0],
        6 => ['Silent', 930, 0, 0],
    ],
    // By laID. Host 1: the last wins. Host 2: the last has no source. Host 3:
    // the last exists no more. Host 4: only one without a source. Host 5: the
    // last gave no node, so the one before won. Host 6: only a silent one.
    // Host 7: the location with the lower ID is the later link.
    // Host 8: the plugin ignored a location whose group is gone.
    [
        [1, 1], [2, 1], [1, 2], [4, 2], [2, 3], [77, 3], [4, 4], [1, 5], [6, 5], [6, 6], [2, 7], [1, 7],
        [1, 8], [5, 8], [1, 88]
    ],
    [1, 2, 3, 4, 5, 6, 7, 8, 9],
    true
);
$rig->scope(50, 'Old site');
$rig->sql('UPDATE `hosts` SET `hostSiteScopeID` = 50 WHERE `hostID` IN (4, 9)');
$err = $rig->runStep();
$t->check('the step runs on the 1.5 tables: ' . (string)$err, null === $err);
$t->check(
    'the sources and the boot files are right: ' . json_encode($rig->scopes()),
    [
        'Old site' => [[], 0, 0],
        'Node' => [[911], 0, 1],
        'Tftp off' => [[], 910, 0],
        'Node gone' => [[], 920, 1],
        'Group gone' => [[912], 0, 0],
        'Silent' => [[], 930, 0],
    ] == $rig->scopes()
);
$t->check(
    'each host has the location that won: ' . json_encode($rig->pins()),
    [
        1 => 'Tftp off', 2 => 'Node', 3 => 'Tftp off', 4 => 'Old site', 5 => 'Node', 6 => 'Silent', 7 => 'Node',
        8 => 'Node', 9 => 'Old site'
    ] === $rig->pins()
);
$t->check(
    'the location with no source is named, with its hosts',
    $rig->says('5 of 6 location(s)', '"Nothing": It has no storage node and no storage group that exist. Its 2 host(s)')
    && 'partial' === $rig->report()[1]
);

// ---------------------------------------------------------------------------
// Names.
// ---------------------------------------------------------------------------
$long = str_repeat("\u{e9}", 70);
$rig->install(
    [
        1 => [$long, 910, 911, 0, str_repeat("\u{e9}", 300)],
        2 => [$long . 'x', 910, 911],
        3 => ['ANNEX', 910, 911],
        4 => ["Tab\there", 910, 911],
        5 => ["\t", 910, 911],
    ],
    [],
    [1]
);
$rig->scope(50, 'Annex');
$rig->scope(51, 'annex (location)');
$err = $rig->runStep();
$t->check(
    'names are cut by characters, cleaned and unique: ' . (string)$err . json_encode(array_keys($rig->scopes()), JSON_UNESCAPED_UNICODE),
    [
        'Annex', 'annex (location)', str_repeat("\u{e9}", 64), str_repeat("\u{e9}", 53) . ' (Location)',
        'ANNEX (Location 2)', 'Tab here', 'Location 5'
    ] === array_keys($rig->scopes())
);
$accepted = true;
foreach ((new NetworkScopeManager())->all() as $scope) {
    $accepted = $accepted && 1 === preg_match(NetworkScopes::TEXT, $scope['name'])
        && 1 === preg_match(NetworkScopes::TEXT, $scope['description']);
}
$t->check('the DHCP Scopes page accepts each name and description', $accepted);
$t->check(
    'the description is cut by characters',
    255 === (int)$pdo->query('SELECT MAX(CHAR_LENGTH(`nsDescription`)) FROM `networkScopes`')->fetchColumn()
);

// ---------------------------------------------------------------------------
// Past NetworkScopes::MAX_SCOPES. The locations with hosts are last by ID.
// ---------------------------------------------------------------------------
$rig->install(
    [
        1 => ['Idle 1', 910, 911], 2 => ['Idle 2', 910, 911], 3 => ['Used 3', 910, 911], 4 => ['Used 4', 910, 912],
        5 => ['Used 5', 920, null]
    ],
    [[3, 1], [4, 2], [5, 3]]
);
for ($id = 1; $id <= NetworkScopes::MAX_SCOPES - 2; $id++) {
    $rig->scope($id, "Net $id");
}
$err = $rig->runStep();
$t->check(
    'every location with hosts converts, past the limit: ' . (string)$err,
    [1 => 'Used 3', 2 => 'Used 4', 3 => 'Used 5'] === $rig->pins()
    && NetworkScopes::MAX_SCOPES + 1 === $rig->count('`networkScopes`')
);
$t->check('FOG gives a host its node when the site is past the limit', [911] === $nodesOf(1) && [912] === $nodesOf(2)
    && in_array(921, $nodesOf(3), true));
$t->check(
    'the report names each idle location that did not convert, and the limit',
    $rig->says('3 of 5 location(s)', '"Idle 1": It has no hosts', '"Idle 2": It has no hosts', 'FOG has 257 scopes')
);

// ---------------------------------------------------------------------------
// The rules that every retirement has.
// ---------------------------------------------------------------------------
$rig->commonCases(
    static function (array $plugin) use ($rig) {
        $rig->install([1 => ['One', 910, 911]], [[1, 1]], [1], true, $plugin);
        if (['0', '0'] === $plugin) {
            // The step before removed the setting with the row.
            $rig->sql('DELETE FROM ' . LocationRetireRig::SETTING);
        }
    },
    static function () use ($rig) {
        return [$rig->scopes(), $rig->pins()];
    },
    'location',
    'locationAssoc'
);

$t->finish();
