<?php
/**
 * The shared page code shows, counts, exports and changes only the rows of the
 * caller's sites (#3414).
 *
 * THE RISK. The association tabs, their counts, the association posts, the
 * printer default posts, the exports, the group inventory, the bundle counts,
 * the API token batch, the DHCP reservations and the saved filter shares did
 * not ask which site an id is in. A person of one site could list, count or
 * change the hosts, users and user groups of another. And a group or a user
 * group they made was in no site, so they could not see it.
 *
 * THE WORLD is tests/lib/site-walk.php, plus the rows of spsSeed(). The person
 * who is limited reaches site 10 (north). Row 2 of each table is of the south.
 * Role 20 and site 10's own lists hold people of both sites.
 *
 * Each write is checked in the tables: a refused request changes nothing, a
 * good one changes its row, and a hidden member stays after both.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The scratch database is fog_editfield_sharedpage_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/shared-page-site-scope-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Managers\APITokenManager;
use FOG\Managers\SavedFilterManager;
use FOG\Pages\BundleManagement;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\NetworkManagement;
use FOG\Pages\PrinterManagement;
use FOG\Pages\RoleManagement;
use FOG\Pages\SiteManagement;
use FOG\Pages\UserGroupManagement;
use FOG\Pages\UserManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP shared page site scope: FOG_TEST_DSN not set\n";
    exit(0);
}
// The page reads its network settings from this directory.
if (getenv('SPS_BASE_DIR')) {
    define('FOG_BASE_DIR', (string)getenv('SPS_BASE_DIR'));
}

require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/site-walk.php';
siteWalkChild();

$pdo = efdBoot('sharedpage');
$t = new FogChecks();

/**
 * Puts the world back, with the rows this test adds.
 *
 * @param \PDO        $pdo   the connection
 * @param bool|string $sites false for an install with no sites, 'catchall'
 *                           to put user 2 in the catch-all site too
 * @param string      $ip    this machine's address, for the master node
 *
 * @return void
 */
function spsSeed(\PDO $pdo, $sites, $ip)
{
    siteWalkSeed($pdo, (bool)$sites);
    foreach ([
        'rolePermissions', 'printers', 'printerAssoc','roleUserGroupAssoc', 'siteUserGroupMembers', 'bundles',
        'bundleAssoc', 'groupBundleAssoc', 'apiTokens', 'savedFilters', 'savedFilterUserAssoc',
        'savedFilterGroupAssoc', 'savedFilterRoleAssoc', 'networkReservations', 'nfsGroupMembers',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $rows = [
        // 6 is a second person of the north.
        "INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (6, 'northmate', 'x')",
        // The administrator of the "last administrator" guard.
        "INSERT INTO `roles` (`rID`, `rName`) VALUES (20, 'mixed'), (21, 'admins')",
        "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (21, '*')",
        'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (12, 21, 1)',
        'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (10, 20, 6), (11, 20, 5)',
        'INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugRoleID`, `rugGroupID`) VALUES (1, 20, 7), (2, 20, 8)',
        "INSERT INTO `printers` (`pID`, `pAlias`, `pConfig`) VALUES (1, 'laser', 'Cups')",
        'INSERT INTO `printerAssoc` (`paID`, `paHostID`, `paPrinterID`, `paIsDefault`) VALUES (1, 1, 1, 0), (2, 2, 1, 1)',
        // Group 1 is of the north and holds a south host. Host 1 has no
        // inventory, so a pairing by position names the wrong host.
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 1), (3, 1)',
        'DELETE FROM `inventory`',
        "INSERT INTO `inventory` (`iID`, `iHostID`, `iSysman`, `iBiosversion`, `iBiosdate`) VALUES "
            . "(2, 2, 'south-maker', 'v2', '2002-02-02'), (3, 3, 'north-maker', 'v3', '2003-03-03')",
        "INSERT INTO `bundles` (`bID`, `bName`) VALUES (1, 'office')",
        'INSERT INTO `bundleAssoc` (`baHostID`, `baBundleID`) VALUES (1, 1), (2, 1)',
        'INSERT INTO `groupBundleAssoc` (`gbaGroupID`, `gbaBundleID`) VALUES (1, 1), (2, 1)',
        "INSERT INTO `apiTokens` (`atID`, `atUserID`, `atName`, `atHash`) VALUES (1, 2, 'n', 'h1'), (2, 5, 's', 'h2'), (3, 6, 'n2', 'h3')",
        "INSERT INTO `savedFilters` (`sfID`, `sfUserID`, `sfCreatorID`, `sfTable`, `sfName`) VALUES (1, 2, 2, 'host', 'mine')",
        'INSERT INTO `savedFilterUserAssoc` (`sfuaFilterID`, `sfuaUserID`) VALUES (1, 5), (1, 6)',
        'INSERT INTO `savedFilterGroupAssoc` (`sfgaFilterID`, `sfgaUserGroupID`) VALUES (1, 7), (1, 8)',
        // 3 is of no host.
        'INSERT INTO `networkReservations` (`nrID`, `nrFamily`, `nrClient`, `nrAddress`, `nrHostID`) VALUES '
            . "(1, 'v4', '02:00:00:00:00:01', '192.0.2.21', 1), (2, 'v4', '02:00:00:00:00:02', '192.0.2.22', 2), "
            . "(3, 'v4', '02:00:00:00:00:77', '192.0.2.23', NULL)",
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`, `ngmGroupID`) '
            . "VALUES (1, 'self', '1', '1', " . $pdo->quote($ip) . ', 1)',
    ];
    if ($sites) {
        $rows[] = 'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 6)';
        $rows[] = 'INSERT INTO `siteUserGroupMembers` (`sugmSiteID`, `sugmUserGroupID`) VALUES (10, 7), (11, 8)';
    }
    if ('catchall' === $sites) {
        $rows[] = "INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (12, 'everything', 1)";
        $rows[] = 'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (12, 2)';
    }
    foreach ($rows as $sql) {
        $pdo->exec($sql);
    }
}

/**
 * The callers: name => [user id, the sites for spsSeed(), is limited].
 *
 * @return array
 */
function spsCallers()
{
    return [
        'admin' => [1, true, false], 'nosites' => [2, false, false],
        'catchall' => [2, 'catchall', false], 'member' => [2, true, true],
    ];
}

$ip = '';
foreach (net_get_interfaces() ?: [] as $name => $info) {
    foreach ('lo' === $name ? [] : ($info['unicast'] ?? []) as $entry) {
        $found = (string)($entry['address'] ?? '');
        if ('' === $ip && filter_var($found, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = $found;
        }
    }
}
$dir = (string)tempnam(sys_get_temp_dir(), 'sps-');
unlink($dir);
mkdir($dir);
file_put_contents($dir . '/.fognetwork', implode("\n", [
    "NET_interface='eth0'", "NET_fog_server_ip='192.0.2.10'", "NET_subnet_mask='255.255.255.0'",
    "DHCP_enabled='yes'", "DHCP_engine='dnsmasq'", "DHCP_router='192.0.2.1'",
    "DHCP_range_start='192.0.2.100'", "DHCP_range_end='192.0.2.200'",
]) . "\n");
putenv('SPS_BASE_DIR=' . $dir);
register_shutdown_function(static function () use ($dir) {
    @unlink($dir . '/.fognetwork');
    @rmdir($dir);
});

$perms = [];
foreach (['host', 'group', 'user', 'usergroup', 'role', 'printer', 'site', 'bundle', 'apitoken', 'settings', 'savedfilter'] as $node) {
    foreach (['view', 'create', 'edit', 'delete'] as $verb) {
        $perms[] = $node . '.' . $verb;
    }
}
// Runs one page method as one person.
$ask = static function ($user, $class, $method, array $more = []) use ($pdo, $perms) {
    return siteWalkRun(__FILE__, $pdo, $user, ['kind' => 'page', 'cgi' => true, 'class' => $class, 'method' => $method, 'perms' => $perms] + $more);
};
// Saves one tab of an edit page.
$save = static function ($user, $class, $node, $id, $tab, array $post, array $lists = []) use ($ask) {
    return $ask($user, $class, 'editPost', ['open' => [$node, 'edit', $id, $tab], 'post' => $post, 'lists' => $lists]);
};
// The rows of a table as text, one per row.
$rows = static function ($sql) use ($pdo) {
    return array_map(static function ($row) {
        return implode(':', array_map('strval', $row));
    }, $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM));
};
$is = static function ($label, $want, $got, $body = '') use ($t) {
    $t->check($label . ', got ' . json_encode($got) . ' ' . substr((string)$body, 0, 160), $want === $got);
};
$callers = spsCallers();

// --- 1. Association tabs and their counts ----------------------------------

// name => [class, node, method, every id, the ids of the north, all and north associated]
$tabs = [
    'printer hosts' => [PrinterManagement::class, 'printer', 1, 'getHostsList', [1, 2, 3, 4, 5], [1, 3, 4], null, null],
    'printer default hosts' => [PrinterManagement::class, 'printer', 1, 'getHostsDefaultList', [1, 2], [1], null, null],
    'role users' => [RoleManagement::class, 'role', 20, 'getUsersList', [1, 2, 3, 4, 5, 6], [2, 6], null, null],
    'role user groups' => [RoleManagement::class, 'role', 20, 'getUserGroupsList', [7, 8], [7], null, null],
    'user user groups' => [UserManagement::class, 'user', 6, 'getGroupsList', [7, 8], [7], null, null],
    'user group users' => [UserGroupManagement::class, 'usergroup', 7, 'getUsersList', [1, 2, 3, 4, 5, 6], [2, 6], 1, 0],
    'site hosts' => [SiteManagement::class, 'site', 10, 'getHostsList', [1, 2, 3, 4, 5], [1, 3, 4], 3, 3],
    'site users' => [SiteManagement::class, 'site', 10, 'getUsersList', [1, 2, 3, 4, 5, 6], [2, 6], 2, 2],
    'site groups' => [SiteManagement::class, 'site', 10, 'getGroupsList', [1, 2], [1], 1, 1],
    'site user groups' => [SiteManagement::class, 'site', 10, 'getUserGroupsList', [7, 8], [7], null, null],
    'site grant user groups' => [SiteManagement::class, 'site', 10, 'getGrantUserGroupsList', [7, 8], [7], null, null],
    'group hosts' => [GroupManagement::class, 'group', 1, 'getHostsList', [1, 2, 3, 4, 5], [1, 3, 4], 3, 2],
];
foreach ($callers as $who => list($user, $sites, $limited)) {
    spsSeed($pdo, $sites, $ip);
    foreach ($tabs as $name => list($class, $node, $id, $method, $all, $north, $countAll, $countNorth)) {
        if (!$sites && 'site' === $node) {
            continue;
        }
        $got = $ask($user, $class, $method, ['open' => [$node, 'edit', $id, null]]);
        $want = $limited ? $north : $all;
        $is("$who: the $name tab lists the right rows", $want, $got['ids'], $got['body']);
        $is("$who: ... and the filtered count agrees", count($want), (int)$got['total']);
        // The default tab filters the hosts, and the whole count is unfiltered.
        $whole = 'getHostsDefaultList' === $method ? ($limited ? 3 : 5) : count($want);
        $is("$who: ... and so does the whole count", $whole, (int)$got['whole']);
        $count = $limited ? $countNorth : $countAll;
        if (null !== $count) {
            $said = json_decode($got['body'], true)['recordsAssociated'] ?? null;
            $is("$who: ... and recordsAssociated counts what the person sees", $count, $said);
        }
    }
    $notes = $ask($user, RoleManagement::class, 'edit', ['open' => ['role', 'edit', 20, null]]);
    $t->check("$who: the role edit page opens, got {$notes['body']}", false === strpos($notes['body'], 'FATAL') && '' !== $notes['body']);
    foreach (['users', 'usergroups'] as $field) {
        $got = $ask($user, RoleManagement::class, 'assocCount', ['open' => ['role', 'edit', 20, null], 'args' => [$field]]);
        $is("$who: the role card counts the $field the tab lists", $limited ? '1' : '2', $got['body']);
    }
}

// --- 2. Association posts --------------------------------------------------

// name => [class, node, id, tab, the table as text, hidden id, visible id to add]
$posts = [
    'printer hosts' => [
        PrinterManagement::class, 'printer', 1, 'printer-host',
        'SELECT `paHostID` FROM `printerAssoc` WHERE `paPrinterID` = 1 ORDER BY 1', 2, 3, 5, 404,
    ],
    'role users' => [
        RoleManagement::class, 'role', 20, 'role-user',
        'SELECT `ruaUserID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 20 ORDER BY 1', 5, 2, 5, 404,
    ],
    'role user groups' => [
        RoleManagement::class, 'role', 20, 'role-usergroup',
        'SELECT `rugGroupID` FROM `roleUserGroupAssoc` WHERE `rugRoleID` = 20 ORDER BY 1', 8, 7, 8, 404,
    ],
    'group hosts' => [
        GroupManagement::class, 'group', 1, 'group-host',
        'SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = 1 ORDER BY 1', 2, 4, 5, 404,
    ],
    'site grant user groups' => [
        SiteManagement::class, 'site', 10, 'site-grantusergroup',
        'SELECT `suggGroupID` FROM `siteUserGroupGrants` WHERE `suggSiteID` = 10 ORDER BY 1', 8, 7, 8, 404,
    ],
    // Site::save() makes this refusal, and it stays a 403.
    'site hosts' => [
        SiteManagement::class, 'site', 10, 'site-host',
        'SELECT `shmHostID` FROM `siteHostMembers` WHERE `shmSiteID` = 10 ORDER BY 1', 5, 1, 5, 403,
    ],
];
foreach ($posts as $name => list($class, $node, $id, $tab, $sql, $gone, $good, $new, $code)) {
    spsSeed($pdo, true, $ip);
    $before = $rows($sql);
    $add = static function ($user, $ids) use ($save, $class, $node, $id, $tab) {
        return $save($user, $class, $node, $id, $tab, ['confirmadd' => '1'], ['additems' => $ids]);
    };
    $del = static function ($user, $ids) use ($save, $class, $node, $id, $tab) {
        return $save($user, $class, $node, $id, $tab, ['confirmdel' => '1'], ['remitems' => $ids]);
    };
    foreach (['hidden' => [(string)$new], 'visible and hidden' => [(string)$good, (string)$new]] as $kind => $ids) {
        $got = $add(2, $ids);
        $is("member: $name, adding a $kind id is refused", $code, $got['status'], $got['body']);
        $is('... and nothing is written', $before, $rows($sql));
    }
    if (404 === $code) {
        $got = $add(2, ['999']);
        $is("member: $name, adding a missing id gets the same answer", 404, $got['status'], $got['body']);
        $is('... and nothing is written', $before, $rows($sql));
        $got = $del(2, [(string)$gone]);
        $is("member: $name, removing a hidden id is refused", 404, $got['status'], $got['body']);
        $is('... and nothing is written', $before, $rows($sql));
    }
    $got = $add(2, [(string)$good]);
    $want = array_values(array_unique(array_merge($before, [(string)$good])));
    sort($want);
    $is("member: $name, adding a visible id is accepted", 202, $got['status'], $got['body']);
    $is('... and the hidden member stays', $want, $rows($sql));
    $got = $del(2, [(string)$good]);
    $is("member: $name, removing a visible id is accepted", 202, $got['status'], $got['body']);
    $is('... and the hidden member stays', array_values(array_diff($want, [(string)$good])), $rows($sql));
    $got = $add(1, [(string)$new]);
    $is("admin: $name, adding any id is accepted", 202, $got['status'], $got['body']);
    $t->check('... and it is written', in_array((string)$new, $rows($sql), true));
}
// The group tab of a user page posts user groups, not host groups.
spsSeed($pdo, true, $ip);
$sql = 'SELECT `ugmGroupID` FROM `userGroupMembers` WHERE `ugmUserID` = 6 ORDER BY 1';
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (9, 'south plain')");
$pdo->exec('INSERT INTO `siteUserGroupMembers` (`sugmSiteID`, `sugmUserGroupID`) VALUES (11, 9)');
$got = $save(2, UserManagement::class, 'user', 6, 'user-group', ['confirmadd' => '1'], ['additems' => ['9']]);
$is('member: a user group of another site is refused on a user', 404, $got['status'], $got['body']);
$is('... and nothing is written', [], $rows($sql));
// These were refused with a 403 before, because group 8 and role 6 grant the
// south. A hidden id in the same request does not change the answer.
$got = $save(2, UserManagement::class, 'user', 6, 'user-group', ['confirmadd' => '1'], ['additems' => ['8']]);
$is('member: a user group that grants another site is still a 403', 403, $got['status'], $got['body']);
$is('... and nothing is written', [], $rows($sql));
$sql = 'SELECT `ruaUserID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 6';
$got = $save(2, RoleManagement::class, 'role', 6, 'role-user', ['confirmadd' => '1'], ['additems' => ['3']]);
$is('member: a role that grants another site is still a 403', 403, $got['status'], $got['body']);
$is('... and nothing is written', ['5'], $rows($sql));
$got = $save(2, UserGroupManagement::class, 'usergroup', 8, 'usergroup-member', ['confirmadd' => '1'], ['additems' => ['3']]);
$is('member: ... and so is a new member of such a user group', 403, $got['status'], $got['body']);
spsSeed($pdo, false, $ip);
$got = $save(2, PrinterManagement::class, 'printer', 1, 'printer-host', ['confirmadd' => '1'], ['additems' => ['5']]);
$is('nosites: any host is accepted', 202, $got['status'], $got['body']);
// Another site of the south: the refusal of Site::save() comes first.
spsSeed($pdo, true, $ip);
$got = $save(2, SiteManagement::class, 'site', 11, 'site-grantusergroup', ['confirmadd' => '1'], ['additems' => ['8']]);
$is("member: a grant on another site's page is still a 403", 403, $got['status'], $got['body']);

// --- 3. The printer defaults -----------------------------------------------

$sql = 'SELECT `paHostID`, `paIsDefault` FROM `printerAssoc` ORDER BY `paHostID`';
foreach (['confirmadddefault' => 'additems', 'confirmdeldefault' => 'remitems'] as $button => $field) {
    spsSeed($pdo, true, $ip);
    foreach ([['2'], ['1', '2'], ['5']] as $ids) {
        $got = $save(2, PrinterManagement::class, 'printer', 1, 'printer-host', [$button => '1'], [$field => $ids]);
        $is("member: $button of " . implode(',', $ids) . ' is refused', 404, $got['status'], $got['body']);
        $is('... and nothing is written', ['1:0', '2:1'], $rows($sql));
    }
    $got = $save(2, PrinterManagement::class, 'printer', 1, 'printer-host', [$button => '1'], [$field => ['1']]);
    $is("member: $button of a visible host is accepted", 202, $got['status'], $got['body']);
    $is('... and the hidden host keeps its default', 'additems' === $field ? ['1:1', '2:1'] : ['1:0', '2:1'], $rows($sql));
    $got = $save(1, PrinterManagement::class, 'printer', 1, 'printer-host', [$button => '1'], [$field => ['2']]);
    $is("admin: $button of any host is accepted", 202, $got['status'], $got['body']);
}

// --- 4. Exports, and the import of the same file ---------------------------

$tables = [
    'SELECT * FROM `groupMembers` ORDER BY `gmID`', 'SELECT * FROM `printerAssoc` ORDER BY `paID`',
    'SELECT * FROM `siteHostMembers` ORDER BY `shmID`', 'SELECT * FROM `siteGroupMembers` ORDER BY `sgmID`',
];
foreach ($callers as $who => list($user, $sites, $limited)) {
    foreach (['group' => [GroupManagement::class, 'north'], 'printer' => [PrinterManagement::class, 'laser']] as $node => list($class, $row)) {
        spsSeed($pdo, $sites, $ip);
        $was = array_map($rows, $tables);
        $file = $ask($user, $class, 'exportAll', ['open' => [$node, 'export', null, null]])['body'];
        $t->check("$who: the $node export holds its row, got " . substr($file, 0, 200), false !== strpos($file, $row));
        $t->check("$who: ... with its visible host", false !== strpos($file, 'north-1'));
        $t->check(
            "$who: ... and " . ($limited ? 'no host' : 'the host') . ' of the south',
            $limited === (false === strpos($file, 'south-1'))
        );
        $got = $ask($user, $class, 'importText', ['open' => [$node, 'import', null, null], 'args' => [$file, false]]);
        $t->check("$who: the import of that $node file answers, got " . substr($got['body'], 0, 200), is_array(json_decode($got['body'], true)));
        $is('... and no association is lost', $was, array_map($rows, $tables));
    }
}

// --- 5. Group inventory and bundle counts ----------------------------------

foreach ($callers as $who => list($user, $sites, $limited)) {
    spsSeed($pdo, $sites, $ip);
    $html = $ask($user, GroupManagement::class, 'groupInventory', ['open' => ['group', 'edit', 1, null]])['body'];
    $north = strpos($html, 'north-2 ');
    $t->check(
        "$who: the group inventory names the host of the row, got " . substr(strip_tags($html), 0, 200),
        false !== $north && false !== strpos($html, 'north-maker', $north)
        && false === strpos(substr($html, $north), 'south-maker')
    );
    $t->check("$who: ... and names no host that has no inventory", false === strpos($html, 'north-1 '));
    $t->check("$who: ... and " . ($limited ? 'hides' : 'shows') . ' the south host', $limited === (false === strpos($html, 'south-')));
    $t->check("$who: ... and shows the BIOS date and the BIOS version", 1 === substr_count($html, '2003-03-03') && 1 === substr_count($html, '"v3"'));
    $t->check(
        "$who: ... and the element ids hold the host id, not the name",
        1 === preg_match('/href="#([^"]*-3)"/', $html, $link) && false !== strpos($html, 'id="' . $link[1] . '"')
        && false === strpos($html, '"#north-2"') && false === strpos($html, 'id="north-2"')
        && false !== strpos($html, 'group-inventory-form-3"')
    );
    $got = $ask($user, BundleManagement::class, 'countsFor', ['args' => [[1]]]);
    $said = json_decode($got['body'], true)[1] ?? [];
    $is("$who: the bundle list counts the groups and hosts", $limited ? [1, 1] : [2, 2], [$said['groups'] ?? null, $said['hosts'] ?? null], $got['body']);
}

// --- 6. The API token batch ------------------------------------------------

$sql = 'SELECT `atID`, `atEnabled` FROM `apiTokens` ORDER BY `atID`';
foreach ([[2], [1, 2], [1, 999]] as $ids) {
    foreach (['setEnabledMany' => [$ids, false, 2], 'revokeMany' => [$ids, 2]] as $method => $args) {
        spsSeed($pdo, true, $ip);
        $got = $ask(2, APITokenManager::class, $method, ['args' => $args]);
        $is("member: $method of " . implode(',', $ids) . ' is refused', 404, $got['status'], $got['body']);
        $is('... and nothing is written', ['1:1', '2:1', '3:1'], $rows($sql));
    }
}
spsSeed($pdo, true, $ip);
$got = $ask(2, APITokenManager::class, 'setEnabledMany', ['args' => [[1, 3], false, 2]]);
$is('member: the tokens of the north are changed', ['1:0', '2:1', '3:0'], $rows($sql), $got['body']);
$got = $ask(1, APITokenManager::class, 'revokeMany', ['args' => [[1, 2, 999], 1]]);
$is('admin: any token is revoked, and a missing one is skipped', ['3:0'], $rows($sql), $got['body']);

// --- 7. A create that names no site ----------------------------------------

// node => [page, the posted fields, table, id, name, membership table, its object, its site]
$creates = [
    'group' => [GroupManagement::class, ['group' => 'fresh'], 'groups', 'groupID', 'groupName', 'siteGroupMembers', 'sgmGroupID', 'sgmSiteID'],
    'usergroup' => [UserGroupManagement::class, ['usergroup' => 'fresh'], 'userGroups', 'ugID', 'ugName', 'siteUserGroupMembers', 'sugmUserGroupID', 'sugmSiteID'],
    'host' => [HostManagement::class, ['host' => 'fresh', 'mac' => '02:00:00:00:0f:01'], 'hosts', 'hostID', 'hostName', 'siteHostMembers', 'shmHostID', 'shmSiteID'],
    'user' => [UserManagement::class, ['user' => 'fresh', 'password' => 'Fresh-Pass-2026!', 'password_name' => 'Fresh-Pass-2026!'],'users', 'uId', 'uName', 'siteUserMembers', 'sumUserID', 'sumSiteID'],
];
foreach ($creates as $node => list($class, $fields, $table, $id, $name, $members, $object, $site)) {
    // [the sites of the new object, its id]
    $creates[$node] = [
        $class, $fields,
        "SELECT `$site` FROM `$members` JOIN `$table` ON `$id` = `$object` WHERE `$name` = 'fresh'",
        "SELECT COUNT(*) FROM `$table` WHERE `$name` = 'fresh'",
        "SELECT `$id` FROM `$table` WHERE `$name` = 'fresh'",
        $members,
    ];
}
$forget = static function () use ($pdo) {
    foreach (['groups' => 'groupName', 'userGroups' => 'ugName', 'hosts' => 'hostName', 'users' => 'uName'] as $table => $name) {
        $pdo->exec("DELETE FROM `$table` WHERE `$name` = 'fresh'");
    }
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` LIKE '02:00:00:00:0f:%'");
};
foreach ($creates as $node => list($class, $fields, $sites, $count, $newID, $members)) {
    $make = static function ($user, array $post, array $more = []) use ($ask, $class, $fields, $node) {
        return $ask($user, $class, 'addPost', ['open' => [$node, 'add', null, null], 'post' => $fields + $post] + $more);
    };
    foreach (['no Site field' => [], 'a blank Site field' => ['site' => '']] as $how => $post) {
        spsSeed($pdo, true, $ip);
        $got = $make(2, $post);
        $is("member: a $node made with $how is in their only site", ['10'], $rows($sites), $got['body']);
        $list = siteWalkRun(__FILE__, $pdo, 2, ['kind' => 'route', 'method' => 'listem', 'args' => [$node], 'perms' => $perms]);
        $t->check('... and they see it, got ' . json_encode($list['ids']), in_array((int)$pdo->query($newID)->fetchColumn(), (array)$list['ids'], true));

        $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
        $forget();
        $got = $make(2, $post);
        $is("a member of two sites is asked for the site of a $node with $how", 400, $got['status'], $got['body']);
        $t->check('... by name, got ' . $got['body'], false !== strpos($got['body'], 'Choose a site'));
        $is('... and nothing is made', ['0'], $rows($count));
        $got = $make(2, ['site' => '11']);
        $is('... and the site they choose is used', ['11'], $rows($sites), $got['body']);

        spsSeed($pdo, true, $ip);
        $pdo->exec('DELETE FROM `siteUserMembers` WHERE `sumUserID` = 2');
        $got = $make(2, $post);
        $is("a person with no site makes a $node with $how", 201, $got['status'], $got['body']);
        $is('... which is made', ['1'], $rows($count));
        $is('... in no site', [], $rows($sites));
        $t->check('... and they are told they cannot see it, got ' . $got['body'], false !== strpos($got['body'], 'You cannot see it'));

        spsSeed($pdo, true, $ip);
        $got = $make(2, $post, ['fail' => "INTO `$members`"]);
        $is("member: a $node whose site is not stored is an error with $how", 500, $got['status'], $got['body']);
        $t->check('... with no SQL in it', false === stripos($got['body'], 'this read fails'));
        $is('... and nothing is made', ['0'], $rows($count));

        foreach (['admin' => [1, true], 'nosites' => [2, false], 'catchall' => [2, 'catchall']] as $who => list($user, $has)) {
            spsSeed($pdo, $has, $ip);
            $got = $make($user, $post);
            $is("$who: a $node with $how is made", ['1'], $rows($count), $got['body']);
            $is('... in no site', [], $rows($sites));
            $t->check('... with no note', false === strpos($got['body'], 'You cannot see it'));
        }
    }
    spsSeed($pdo, true, $ip);
    $pdo->exec('DELETE FROM `siteUserMembers` WHERE `sumUserID` = 2');
    $html = $ask(2, $class, 'add', ['open' => [$node, 'add', null, null]])['body'];
    $t->check("a person with no site: the $node form says they cannot see it", false !== strpos($html, 'You cannot see it'));
    spsSeed($pdo, true, $ip);
    $got = $make(2, ['site' => '11']);
    $is("member: a $node in a site of others is refused", 403, $got['status'], $got['body']);
    $is('... and nothing is made', ['0'], $rows($count));
    $html = $ask(2, $class, 'add', ['open' => [$node, 'add', null, null]])['body'];
    $t->check("member: the $node form selects their only site", 1 === preg_match('/<option[^>]*value="10"[^>]*selected/', $html));
    $t->check('... and offers no other', false === strpos($html, 'value="11"'));
    $must = '/<select[^>]*name="site"[^>]*\srequired/';
    $t->check('... and it is not required', 0 === preg_match($must, $html));
    $html = $ask(1, $class, 'add', ['open' => [$node, 'add', null, null]])['body'];
    $t->check("admin: the $node form offers every site", false !== strpos($html, 'value="10"') && false !== strpos($html, 'value="11"'));
    $t->check('... and selects none', 0 === preg_match('/<option[^>]*value="1[01]"[^>]*selected/', $html));
    $t->check('... and does not require one', 0 === preg_match($must, $html));
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
    $html = $ask(2, $class, 'add', ['open' => [$node, 'add', null, null]])['body'];
    $t->check("a person of two sites: the $node form requires a site", 1 === preg_match($must, $html));
}
// The host list makes a group by a typed name.
list(, , $groupSites, $groupCount) = $creates['group'];
$typed = static function ($user) use ($ask) {
    return $ask($user, HostManagement::class, 'saveGroup', [
        'open' => ['host', 'saveGroup', null, null], 'post' => ['action' => 'add'],
        'lists' => ['hosts' => ['1'], 'groups' => [], 'groups_new' => ['fresh']],
    ]);
};
spsSeed($pdo, true, $ip);
$got = $typed(2);
$is('member: a group typed on the host list is in their only site', ['10'], $rows($groupSites), $got['body']);
$t->check('... with no note', false === strpos($got['body'], 'You cannot see them'));
spsSeed($pdo, true, $ip);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
$got = $typed(2);
$is('a member of two sites: a group typed on the host list is made', [202, ['1']], [$got['status'], $rows($groupCount)], $got['body']);
$is('... in no site', [], $rows($groupSites));
$is('... with its host', ['1'], $rows("SELECT `gmHostID` FROM `groupMembers` JOIN `groups` ON `groupID` = `gmGroupID` WHERE `groupName` = 'fresh'"));
$t->check('... and they are told they cannot see it, got ' . $got['body'], false !== strpos($got['body'], 'You cannot see them'));
$forget();
$got = $typed(1);
$is('admin: a group typed on the host list is made', ['1'], $rows($groupCount), $got['body']);
$is('... in no site', [], $rows($groupSites));
$t->check('... with no note', false === strpos($got['body'], 'You cannot see them'));

spsSeed($pdo, true, $ip);
$got = $ask(2, HostManagement::class, 'saveGroup', [
    'open' => ['host', 'saveGroup', null, null], 'post' => ['action' => 'add'],
    'lists' => ['hosts' => ['1'], 'groups' => [], 'groups_new' => ['fresh']], 'fail' => 'INTO `siteGroupMembers`',
]);
// A failed write is the server's fault (#4543).
$is('member: a typed group whose site is not stored answers 500', 500, $got['status'], $got['body']);
$is('... and nothing is made', ['0'], $rows($groupCount));

// --- 8. DHCP reservations --------------------------------------------------

$t->check('this machine has an IPv4 address for the master node check', '' !== $ip);
$sql = 'SELECT `nrID`, `nrClient`, `nrAddress`, IFNULL(`nrHostID`, 0), `nrEnabled` FROM `networkReservations` ORDER BY `nrID`';
$change = static function ($user, array $post) use ($ask) {
    return $ask($user, NetworkManagement::class, 'netreservationsPost', [
        'open' => ['network', 'netreservations', null, null],
        'post' => $post + ['family' => 'v4', 'hostname' => ''],
    ]);
};
$free = '02:00:00:00:00:99';
spsSeed($pdo, true, $ip);
// The rows of the table (#4204). Host 2 is of the south, and row 2 is its.
$hidden = (string)$pdo->query('SELECT `hostName` FROM `hosts` WHERE `hostID` = 2')->fetchColumn();
$t->check('host 2 has a name to hide', '' !== $hidden);
foreach (['member' => 2, 'admin' => 1] as $who => $user) {
    $got = $ask($user, NetworkManagement::class, 'getnetreservations', ['open' => ['network', 'getnetreservations', null, null]]);
    $is("$who: the table lists every reservation", [200, [1, 2, 3]], [$got['status'], $got['ids']], $got['body']);
    $list = array_column((array)(json_decode($got['body'], true)['data'] ?? []), null, 'id');
    $link = '<a href="../management/index.php?node=host&amp;sub=edit&amp;id=%d">%s</a>';
    if ('admin' === $who) {
        $is('admin: ... with the host of another site', sprintf($link, 2, $hidden), $list[2]['host'] ?? null);
        continue;
    }
    $is('member: ... with "Not in your sites" for the host of another site', 'Not in your sites', $list[2]['host'] ?? null);
    $t->check(
        'member: ... and nothing else of that host: no name, no ID and no link',
        false === strpos($got['body'], $hidden) && false === strpos($got['body'], 'id=2')
        && [] === array_diff(array_keys($list[2] ?? ['none' => 1]), array_keys($list[3] ?? []))
        && [] === preg_grep('/^host(ID|Name|Hidden)$/', array_keys($list[2] ?? []))
    );
    $t->check('member: ... and a link to their own host', false !== strpos($list[1]['host'] ?? '', 'sub=edit&amp;id=1">'));
}
$before = $rows($sql);
foreach ([
    'a delete of a hidden host' => ['action' => 'delete', 'id' => '2'],
    'a toggle of a hidden host' => ['action' => 'toggle', 'id' => '2', 'enabled' => '0'],
    'an edit of a hidden host' => ['action' => 'edit', 'id' => '2', 'client' => $free, 'address' => '192.0.2.31'],
    'a delete of a missing row' => ['action' => 'delete', 'id' => '999'],
    'an edit to the MAC of a hidden host' => ['action' => 'edit', 'id' => '1', 'client' => '02:00:00:00:00:05', 'address' => '192.0.2.31'],
    'an add for the MAC of a hidden host' => ['action' => 'add', 'client' => '02:00:00:00:00:05', 'address' => '192.0.2.32'],
] as $name => $post) {
    // Host 5 is of the south and has no reservation yet.
    $pdo->exec("REPLACE INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES (50, 5, '02:00:00:00:00:05', 0, 1)");
    $got = $change(2, $post);
    $is("member: $name is not found", 404, $got['status'], $got['body']);
    $is('... and nothing is written', $before, $rows($sql));
}
// The reservation of a hidden host can hold no host id: the MAC names it.
spsSeed($pdo, true, $ip);
$pdo->exec("REPLACE INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES (50, 5, '02:00:00:00:00:05', 0, 1)");
$pdo->exec("UPDATE `networkReservations` SET `nrHostID` = NULL, `nrClient` = '02:00:00:00:00:05' WHERE `nrID` = 2");
$before = $rows($sql);
foreach ([
    'a delete' => ['action' => 'delete', 'id' => '2'],
    'a toggle' => ['action' => 'toggle', 'id' => '2', 'enabled' => '0'],
    'an edit' => ['action' => 'edit', 'id' => '2', 'client' => $free, 'address' => '192.0.2.31'],
] as $name => $post) {
    $got = $change(2, $post);
    $is("NO HOST ID: member, $name of the MAC of a hidden host is not found", 404, $got['status'], $got['body']);
    $is('NO HOST ID: ... and nothing is written', $before, $rows($sql));
}
$got = $change(1, ['action' => 'toggle', 'id' => '2', 'enabled' => '0']);
$is('NO HOST ID: admin changes it', '2:02:00:00:00:00:05:192.0.2.22:0:0', $rows($sql)[1], $got['body']);
$pdo->exec("UPDATE `networkReservations` SET `nrHostID` = NULL, `nrClient` = '02:00:00:00:00:01' WHERE `nrID` = 1");
$got = $change(2, ['action' => 'toggle', 'id' => '1', 'enabled' => '0']);
$is('NO HOST ID: member changes the one of their own host', '1:02:00:00:00:00:01:192.0.2.21:0:0', $rows($sql)[0], $got['body']);

spsSeed($pdo, true, $ip);
$got = $change(2, ['action' => 'edit', 'id' => '1', 'client' => '02:00:00:00:00:01', 'address' => '192.0.2.31']);
$is('member: their own host is edited', '1:02:00:00:00:00:01:192.0.2.31:1:1', $rows($sql)[0], $got['body']);
$got = $change(2, ['action' => 'toggle', 'id' => '3', 'enabled' => '0']);
$is('member: a row with no host is changed', '3:02:00:00:00:00:77:192.0.2.23:0:0', $rows($sql)[2], $got['body']);
$got = $change(2, ['action' => 'add', 'client' => $free, 'address' => '192.0.2.40']);
$is('member: a MAC of no host is added', 4, count($rows($sql)), $got['body']);
$got = $change(1, ['action' => 'delete', 'id' => '2']);
$is('admin: any row is deleted', 3, count($rows($sql)), $got['body']);
$got = $change(1, ['action' => 'add', 'client' => '02:00:00:00:00:05', 'address' => '192.0.2.32']);
$is('admin: the MAC of any host is added', 4, count($rows($sql)), $got['body']);

// --- 9. Saved filter shares ------------------------------------------------

$shares = 'SELECT `sfuaUserID` FROM `savedFilterUserAssoc` WHERE `sfuaFilterID` = 1 ORDER BY 1';
$roles = 'SELECT `sfraRoleID` FROM `savedFilterRoleAssoc` WHERE `sfraFilterID` = 1 ORDER BY 1';
$groups = 'SELECT `sfgaUserGroupID` FROM `savedFilterGroupAssoc` WHERE `sfgaFilterID` = 1 ORDER BY 1';
foreach ($callers as $who => list($user, $sites, $limited)) {
    spsSeed($pdo, $sites, $ip);
    $got = siteWalkRun(__FILE__, $pdo, $user, ['kind' => 'route', 'method' => 'savedfiltertargets', 'args' => [], 'perms' => $perms]);
    $said = (array)json_decode($got['body'], true);
    $ids = static function ($key) use ($said) {
        $out = array_map('intval', array_column($said[$key] ?? [], 'id'));
        sort($out);
        return $out;
    };
    $is("$who: a filter can be shared with these users", $limited ? [2, 6] : [1, 2, 3, 4, 5, 6], $ids('users'), $got['body']);
    $is("$who: ... and these user groups", $limited ? [7] : [7, 8], $ids('groups'));
    $is("$who: ... and every role", [5, 6, 20, 21], $ids('roles'));
    $got = $ask($user, SavedFilterManager::class, 'shares', ['args' => [1, 2]]);
    $said = (array)json_decode($got['body'], true);
    $is("$who: the share list names these users", $limited ? [6] : [5, 6], $said['users'] ?? null, $got['body']);
    $is("$who: ... and these user groups", $limited ? [7] : [7, 8], $said['groups'] ?? null);
    $ask($user, SavedFilterManager::class, 'setShares', ['args' => [1, 2, ['users' => [2], 'groups' => []]]]);
    $is("$who: an edit replaces the shares they see, and keeps a hidden one", $limited ? ['2', '5'] : ['2'], $rows($shares));
    $is("$who: ... and the same for user groups", $limited ? ['8'] : [], $rows($groups));
    $pdo->exec('DELETE FROM `savedFilterUserAssoc`');
    $ask($user, SavedFilterManager::class, 'setShares', ['args' => [1, 2, ['users' => [5, 6]]]]);
    $is("$who: a new share with a hidden user is dropped", $limited ? ['6'] : ['5', '6'], $rows($shares));
    spsSeed($pdo, $sites, $ip);
    $ask($user, SavedFilterManager::class, 'setShares', ['args' => [1, 2, ['groups' => []]]]);
    $is("SHARES: $who, a missing key clears the set", $limited ? ['5'] : [], $rows($shares));

    // A person who may not list a set: no key and an empty list clear it, the
    // ids of their own GET keep it, and a new id is added: sharing needs no
    // permission. A share outside their sites stays in every case.
    if (1 === $user) {
        continue;
    }
    foreach (['users' => 'user.view', 'groups' => 'usergroup.view', 'roles' => 'role.view'] as $key => $perm) {
        // An id the person may share with, which the filter does not have.
        $new = ['users' => 2, 'groups' => 7, 'roles' => 6][$key];
        foreach (['no key', 'an empty list', 'the ids of the GET', 'the ids of the GET and a new one'] as $how) {
            spsSeed($pdo, $sites, $ip);
            $pdo->exec('INSERT INTO `savedFilterRoleAssoc` (`sfraFilterID`, `sfraRoleID`) VALUES (1, 5)');
            $pdo->exec('DELETE FROM `savedFilterGroupAssoc` WHERE `sfgaUserGroupID` = 7');
            $was = ['users' => $rows($shares), 'groups' => $rows($groups), 'roles' => $rows($roles)];
            $sent = ['users' => [], 'groups' => [], 'roles' => []];
            $want = $limited ? ['users' => ['5'], 'groups' => ['8'], 'roles' => []] : $sent;
            if ('no key' === $how) {
                unset($sent[$key]);
            } elseif ('an empty list' !== $how) {
                $got = siteWalkRun(__FILE__, $pdo, $user, [
                    'kind' => 'route', 'method' => 'savedfilter', 'args' => [1], 'perms' => $perms, 'without' => [$perm],
                ]);
                $sent[$key] = json_decode($got['body'], true)['shares'][$key] ?? null;
                $hidden = $limited ? ['users' => ['5'], 'groups' => ['8'], 'roles' => []][$key] : [];
                $is("SHARES: $who without $perm, the GET names the $key", array_values(array_diff($was[$key], $hidden)), array_map('strval', (array)$sent[$key]), $got['body']);
                $want[$key] = $was[$key];
                if ('the ids of the GET' !== $how) {
                    $sent[$key][] = $new;
                    $want[$key][] = (string)$new;
                    sort($want[$key]);
                }
            }
            $ask($user, SavedFilterManager::class, 'setShares', ['args' => [1, 2, $sent], 'without' => [$perm]]);
            $is("SHARES: $who without $perm, $how for $key", $want, ['users' => $rows($shares), 'groups' => $rows($groups), 'roles' => $rows($roles)]);
        }
    }
}

// --- 10. A REST create -----------------------------------------------------

$bodies = [
    'group' => ['name' => 'fresh'], 'usergroup' => ['name' => 'fresh'],
    'host' => ['name' => 'fresh', 'macs' => ['02:00:00:00:0f:01']],
    'user' => ['name' => 'fresh', 'password' => 'Fresh-Pass-2026!'],
];
$rest = static function ($user, $method, $node, array $body, array $more = []) use ($pdo, $perms) {
    return siteWalkRun(__FILE__, $pdo, $user, [
        'kind' => 'route', 'cgi' => true, 'method' => $method, 'args' => [$node], 'body' => json_encode($body), 'perms' => $perms,
    ] + $more);
};
// The two routes that make an object: route => [class => its body].
foreach (['create' => $bodies, 'joining' => ['group' => ['names' => ['fresh'], 'hosts' => [1]]]] as $method => $of) {
    foreach ($of as $node => $body) {
        list(, , $sites, $count, $newID, $members) = $creates[$node];
        $what = "$method $node";
        spsSeed($pdo, true, $ip);
        $got = $rest(2, $method, $node, $body);
        $is("member: $what is in their only site", ['10'], $rows($sites), $got['body']);
        $t->check('... and answers, got ' . $got['status'] . ' ' . substr($got['body'], 0, 160), in_array($got['status'], [200, 201], true));
        if ('joining' === $method) {
            $is('... with its hosts', ['1'], $rows("SELECT `gmHostID` FROM `groupMembers` JOIN `groups` ON `groupID` = `gmGroupID` WHERE `groupName` = 'fresh'"));
        }
        $forget();
        $got = $rest(2, $method, $node, $body + ['siteID' => 10]);
        $is("member: $what may name their site", ['10'], $rows($sites), $got['body']);
        foreach (['the site of others' => 11, 'a missing site' => 999, 'no whole number' => '10.5'] as $how => $bad) {
            $forget();
            $got = $rest(2, $method, $node, $body + ['siteID' => $bad]);
            $is("member: $what with $how is refused", 404, $got['status'], $got['body']);
            $is('... and nothing is made', ['0'], $rows($count));
        }
        $got = $rest(2, $method, $node, $body, ['fail' => "INTO `$members`"]);
        $is("member: $what whose site is not stored is an error", 500, $got['status'], $got['body']);
        $is('... and nothing is made', ['0'], $rows($count));

        // A body from before siteID answers as it did before (#3414).
        $made = 'create' === $method ? 200 : 201;
        foreach ([
            'one site' => ['', [], ['10']],
            'two sites' => ['INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)', [], []],
            'no site' => ['DELETE FROM `siteUserMembers` WHERE `sumUserID` = 2', [], []],
            'sites that cannot be read' => ['', ['fail' => 'FROM `siteUserMembers`'], []],
        ] as $who => list($sql, $more, $want)) {
            spsSeed($pdo, true, $ip);
            if ('' !== $sql) {
                $pdo->exec($sql);
            }
            // Without a site they see no host, so a list of hosts is a 404.
            $old = in_array($who, ['one site', 'two sites'], true) ? $body : array_diff_key($body, ['hosts' => 0]);
            $got = $rest(2, $method, $node, $old, $more);
            $is("OLD BODY: a person with $who, $what", [$made, ['1']], [$got['status'], $rows($count)], $got['body']);
            $is("... $who, $what: its sites", $want, $rows($sites));
        }
        // An empty siteID names no site: the same answer as no key.
        foreach ([0, '0', null, ''] as $empty) {
            $how = json_encode($empty);
            spsSeed($pdo, true, $ip);
            $got = $rest(2, $method, $node, $body + ['siteID' => $empty]);
            $is("EMPTY SITE: member, $what with siteID $how", [$made, ['10']], [$got['status'], $rows($sites)], $got['body']);
            $forget();
            $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
            $got = $rest(2, $method, $node, $body + ['siteID' => $empty]);
            $is("EMPTY SITE: a member of two sites, $what with siteID $how", [$made, ['1'], []], [$got['status'], $rows($count), $rows($sites)], $got['body']);
            $forget();
            $got = $rest(1, $method, $node, $body + ['siteID' => $empty]);
            $is("EMPTY SITE: an administrator, $what with siteID $how", [$made, ['1'], []], [$got['status'], $rows($count), $rows($sites)], $got['body']);
        }
        spsSeed($pdo, true, $ip);
        $got = $rest(1, $method, $node, $body);
        $is("OLD BODY: an administrator, $what",[$made, ['1']], [$got['status'], $rows($count)], $got['body']);

        spsSeed($pdo, true, $ip);
        $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
        $got = $rest(2, $method, $node, $body + ['siteID' => 11]);
        $is("a member of two sites: $what is in the site they choose", ['11'], $rows($sites), $got['body']);

        foreach (['admin' => [1, true], 'nosites' => [2, false], 'catchall' => [2, 'catchall']] as $who => list($user, $has)) {
            spsSeed($pdo, $has, $ip);
            $got = $rest($user, $method, $node, $body);
            $is("$who: $what is made", ['1'], $rows($count), $got['body']);
            $is('... in no site', [], $rows($sites));
        }
        spsSeed($pdo, true, $ip);
        $got = $rest(1, $method, $node, $body + ['siteID' => 11]);
        $is("admin: $what may name any site", ['11'], $rows($sites), $got['body']);
        $forget();
        $got = $rest(1, $method, $node, $body + ['siteID' => 999]);
        $is("admin: $what with a missing site is refused", 400, $got['status'], $got['body']);
        $is('... and nothing is made', ['0'], $rows($count));
    }
}
spsSeed($pdo, true, $ip);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
$got = $rest(2, 'joining', 'group', ['names' => ['north'], 'hosts' => [3]]);
$is('a member of two sites: a join that makes no group needs no site', 201, $got['status'], $got['body']);
$html = $ask(2, SiteManagement::class, 'siteHosts', ['open' => ['site', 'edit', 10, null]])['body'];
$t->check('member: a site page offers the create of a host', false !== strpos($html, 'Create New Host'));

// --- 11. An import ---------------------------------------------------------

$files = [
    'group' => "name\nfresh\n", 'host' => "primac,name\n02:00:00:00:0f:01,fresh\n",
    'user' => "name,password\nfresh,Fresh-Pass-2026!\n",
];
foreach ($files as $node => $file) {
    list($class, , $sites, $count, , $members) = $creates[$node];
    $import = static function ($user, $text, array $more = []) use ($ask, $class, $node) {
        return $ask($user, $class, 'importText', ['open' => [$node, 'import', null, null], 'args' => [$text, false]] + $more);
    };
    spsSeed($pdo, true, $ip);
    $got = $import(2, $file);
    $is("member: an imported $node is in their only site", ['10'], $rows($sites), $got['body']);
    $t->check('... and the answer names the site, got ' . $got['body'], false !== strpos($got['body'], 'north'));
    if ('user' === $node) {
        $said = json_decode(trim($got['body']), true)[1] ?? [];
        $t->check(
            'IMPORT BODY: a member gets the msg of before and a warning, got ' . $got['body'],
            0 === strpos($said['msg'] ?? '', 'All items imported successfully') && false !== strpos($said['warning'] ?? '', 'north')
        );
        // A row that had a warning before still answers with no msg.
        $forget();
        $got = $import(2, "name,password\nfresh,\n");
        $said = json_decode(trim($got['body']), true)[1] ?? [];
        $t->check(
            'IMPORT BODY: a row with no password is still a warning only, got ' . $got['body'],
            !isset($said['msg']) && false !== strpos($said['warning'] ?? '', 'No password imported')
            && false !== strpos($said['warning'] ?? '', 'north')
        );
    }
    $forget();
    $got = $import(2, $file, ['fail' => "INTO `$members`"]);
    $is("member: an imported $node whose site is not stored is not made", ['0'], $rows($count), $got['body']);
    $t->check('... and its row is a failed one, got ' . $got['body'], false !== strpos($got['body'], 'Failed: 1'));
    $t->check('... with no SQL in it', false === stripos($got['body'], 'this read fails'));
    foreach (['several sites' => 'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)', 'no site' => 'DELETE FROM `siteUserMembers` WHERE `sumUserID` = 2'] as $how => $sql) {
        spsSeed($pdo, true, $ip);
        $pdo->exec($sql);
        $got = $import(2, $file);
        if ('user' === $node) {
            // A user row cannot name a site, so the file is not refused.
            $is("OLD BODY: a person with $how, an import of a user", ['1'], $rows($count), $got['body']);
            $is('... in no site', [], $rows($sites));
            $t->check('... and the answer says so, got ' . $got['body'], false !== strpos($got['body'], 'The imported users are in no site'));
            $said = json_decode(trim($got['body']), true)[1] ?? [];
            $t->check(
                "IMPORT BODY: a person with $how gets the msg of before and a warning, got " . $got['body'],
                0 === strpos($said['msg'] ?? '', 'All items imported successfully')
                && 0 === strpos($said['warning'] ?? '', 'The imported users are in no site')
                && 'Import Succeeded' === ($said['title'] ?? '')
            );
            continue;
        }
        $t->check("a person with $how: the $node import is refused, got " . $got['body'], '[403,' === substr(ltrim($got['body']), 0, 5));
        $is('... and nothing is made', ['0'], $rows($count));
    }
    foreach (['admin' => [1, true], 'nosites' => [2, false], 'catchall' => [2, 'catchall']] as $who => list($user, $has)) {
        spsSeed($pdo, $has, $ip);
        $got = $import($user, $file);
        $is("$who: an imported $node is made", ['1'], $rows($count), $got['body']);
        $is('... in no site', [], $rows($sites));
        $t->check('... with no note', false === strpos($got['body'], 'are in no site'));
    }
    if ('user' === $node) {
        continue;
    }
    // The file can name the site.
    $named = str_replace(["\n02", "\nfresh", ',fresh'], ["\n02", "\nfresh,site:south", ',fresh,site:south'], $file);
    $named = preg_replace('/\n/', ",associations\n", $named, 1);
    spsSeed($pdo, true, $ip);
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (11, 2)');
    foreach (['a member of two sites' => 2, 'admin' => 1] as $who => $user) {
        $forget();
        $got = $import($user, $named);
        $is("$who: an imported $node is in the site its row names", ['11'], $rows($sites), $got['body']);
        $forget();
        $got = $import($user, $named, ['fail' => "INTO `$members`"]);
        $is('... and is not made when that site is not stored', ['0'], $rows($count), $got['body']);
    }
}

$t->finish();
