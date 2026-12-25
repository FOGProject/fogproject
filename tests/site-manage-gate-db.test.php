<?php
/**
 * A site's name, description, members, grants and existence are managed only
 * by those who may (#2748, the catch-all and site management gate).
 *
 * Rule (2026-12-14): a user without full access may rename a site, change its
 * description, members or grants, or delete it, only for sites they belong
 * to, and never the catch-all site. The refusal is a 403 and a denied audit
 * row, and nothing is written. A user with full access is allowed everywhere.
 * If the check cannot answer, the change is refused.
 *
 * Every write path, through the real page or the real router:
 *
 * - the site edit page's General tab (a rename or a description change) and
 *   its Hosts, Users, Groups, User Groups, Grant Roles and Grant User Groups
 *   tabs (Site::save() is their one choke point, so REST PUT/PATCH
 *   /site/{id} is covered with them);
 * - REST PUT /site/join (the route has no PATCH), a bulk rename or description change:
 *   RouteJoining::_joiningUpdate() checks every resolved id once, so a refusal
 *   writes nothing;
 * - the Site tab of the user and user group pages, through the shared
 *   FOGPagePost::siteTabPost();
 * - the Site Grants tab of the role and user group pages, through
 *   FOGPagePost::assocPostInverse();
 * - site delete: the UI single and mass delete and the REST delete, through
 *   Route::deletemass() and Site::assertCatchAllDeletable().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_sitegate_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/site-manage-gate-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP site manage gate DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';

// SNAP_CHILD=1 is one real router request in a php-cgi child (the parent's
// wsafeRequest(), used by the host import, the rename, the description
// change and the PUT join cases at the end of this file).
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$pdo = efdBoot('sitegate');
$t = new FogChecks();

class SmgSite extends \FOG\Pages\SiteManagement
{
    use EfdPageStub;
}
class SmgUser extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}
class SmgUserGroup extends \FOG\Pages\UserGroupManagement
{
    use EfdPageStub;
}
class SmgRole extends \FOG\Pages\RoleManagement
{
    use EfdPageStub;
}

// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
// assocPost() and delete() call FOGBase::checkAuthAndCSRF() themselves, which
// the page stub does not reach, so a real token goes with the request.
$_SESSION['_csrf_token'] = 'smg-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'smg-token';

const SMG_RESTRICTED = [
    'site.view', 'site.edit', 'site.delete', 'user.view', 'user.edit',
    'usergroup.view', 'usergroup.edit', 'role.view', 'role.edit'
];

// The one map of the six membership and grant tables: table => [site column,
// object column]. smgTables() and the row lookup below both read it.
const SMG_TABLES = [
    'siteUserMembers' => ['sumSiteID', 'sumUserID'],
    'siteHostMembers' => ['shmSiteID', 'shmHostID'],
    'siteGroupMembers' => ['sgmSiteID', 'sgmGroupID'],
    'siteUserGroupMembers' => ['sugmSiteID', 'sugmUserGroupID'],
    'siteRoleGrants' => ['srgSiteID', 'srgRoleID'],
    'siteUserGroupGrants' => ['suggSiteID', 'suggGroupID']
];

/**
 * Acts as user 1 holding exactly these permissions ('*' is unrestricted).
 *
 * @param array $perms the permissions
 *
 * @return void
 */
function smgAs(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    \FOG\Auth\SiteScope::forgetCaches();
}

/**
 * The fixture: site 1 is the catch-all, site 2 is the user's own, site 3 is a
 * site the user does not belong to. User 1 is in sites 1 and 2, or in site 2
 * only when $ownOnly: the user page Site tab replaces the user's own
 * memberships, so a case that must be allowed starts with no catch-all.
 *
 * @param \PDO $pdo     the connection
 * @param bool $ownOnly true to leave user 1 out of the catch-all
 *
 * @return void
 */
function smgSeed(\PDO $pdo, $ownOnly = false)
{
    foreach (
        [
            'sites', 'siteUserMembers', 'siteHostMembers', 'siteGroupMembers',
            'siteUserGroupMembers', 'siteRoleGrants', 'siteUserGroupGrants',
            'auditLog', 'auditChange', 'roles', 'userGroups'
        ] as $table
    ) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec(
        "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES"
        . " (1, 'efcatch', '', 1), (2, 'efown', '', NULL), (3, 'efother', '', NULL)"
    );
    $pdo->exec(
        'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES '
        . ($ownOnly ? '(2, 1)' : '(1, 1), (2, 1)')
    );
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'efrole')");
    $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1, 'efugroup')");
    \FOG\Auth\SiteScope::forgetCaches();
}

/**
 * The denied rows the gate wrote.
 *
 * @param \PDO $pdo the connection
 *
 * @return array [type, outcome, subject id], by id
 */
function smgDenied(\PDO $pdo)
{
    // The driver returns alSubjectID as an int on some servers and as a
    // string on others (MariaDB 11.8), so compare it as an int.
    return array_map(static function ($row) {
        return [$row[0], $row[1], (int)$row[2]];
    }, $pdo->query(
        "SELECT `alType`, `alOutcome`, `alSubjectID` FROM `auditLog` "
        . "WHERE `alType` IN ('site.catchall', 'site.manage') AND `alOutcome` = 'denied' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM));
}

/**
 * How many site rows (any outcome) the gate wrote.
 *
 * @param \PDO $pdo the connection
 *
 * @return int
 */
function smgGateRows(\PDO $pdo)
{
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` IN ('site.catchall', 'site.manage')"
    )->fetchColumn();
}

/**
 * One real edit POST of a page, for the object with this id.
 *
 * @param string $class the stubbed page class
 * @param string $node  the page's node
 * @param string $tab   the tab id
 * @param int    $id    the edited object's id
 * @param array  $post  the POST fields
 * @param array  $list  the posted list, name => ids (additems, remitems)
 *
 * @return array [status, error]
 */
function smgPost($class, $node, $tab, $id, array $post, array $list = [])
{
    efdRequest($node, $tab, $post);
    $GLOBALS['id'] = $id;
    $GLOBALS['filter_input_array_fixture'] = $list;
    $_POST = $post + $list;
    $page = new $class();
    $status = 0;
    $error = '';
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    }
    return [$status, $error];
}

/**
 * One site delete, by one path.
 *
 * @param string $path ui-single, ui-mass or rest
 * @param array  $ids  the site ids
 *
 * @return array [status, text of the answer]
 */
function smgDelete($path, array $ids)
{
    $status = 200;
    $text = '';
    try {
        if ('rest' === $path) {
            \FOG\Router\Route::delete('Site', $ids[0]);
        } else {
            efdRequest('site', '', []);
            $GLOBALS['sub'] = 'delete';
            $GLOBALS['id'] = $ids[0];
            $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
            $_POST = ['remitems' => $ids];
            $page = new SmgSite();
            if ('ui-single' === $path) {
                $page->delete();
            } else {
                $page->deletemulti();
            }
        }
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $text = json_encode($sent->body);
    } catch (\RuntimeException $e) {
        $status = $e->getCode();
        $text = $e->getMessage();
    }
    return [$status, $text];
}

/**
 * The ids of the sites that still exist.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function smgSiteIDs(\PDO $pdo)
{
    return array_map('intval', $pdo->query('SELECT `siteID` FROM `sites` ORDER BY `siteID`')->fetchAll(\PDO::FETCH_COLUMN));
}

/**
 * Every membership and grant row, so a case can prove "nothing changed".
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function smgTables(\PDO $pdo)
{
    $out = [];
    foreach (SMG_TABLES as $table => $cols) {
        $out[$table] = $pdo->query('SELECT `' . implode('`, `', $cols) . "` FROM `$table` ORDER BY 1, 2")->fetchAll(\PDO::FETCH_NUM);
    }
    return $out;
}

// ---------------------------------------------------------------------------
// The paths. Each is [label, runner(siteID) => [status, error], the table and
// the row that proves the change landed for site N].
// ---------------------------------------------------------------------------
$paths = [
    'site tab users' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-user', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteUserMembers', $site, 7];
        }
    ],
    'site tab hosts' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-host', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteHostMembers', $site, 7];
        }
    ],
    'site tab groups' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-group', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteGroupMembers', $site, 7];
        }
    ],
    'site tab user groups' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-usergroup', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteUserGroupMembers', $site, 7];
        }
    ],
    'site tab grant roles' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-grantrole', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteRoleGrants', $site, 7];
        }
    ],
    'site tab grant user groups' => [
        function ($site) {
            return smgPost(SmgSite::class, 'site', 'site-grantusergroup', $site, [], ['confirmadd' => '1', 'additems' => [7]]);
        },
        function ($site) {
            return ['siteUserGroupGrants', $site, 7];
        }
    ],
    // The user adds THEMSELVES (user 1) to a site, from their own Site tab.
    'user page Site tab (self)' => [
        function ($site) {
            return smgPost(SmgUser::class, 'user', 'user-site', 1, ['site' => (string)$site]);
        },
        function ($site) {
            return ['siteUserMembers', $site, 1];
        },
        // Seeded with user 1 in their own site only: the tab replaces every
        // membership, so a user who sits in the catch-all may not use it.
        true
    ],
    'user group page Site tab' => [
        function ($site) {
            return smgPost(SmgUserGroup::class, 'usergroup', 'usergroup-site', 1, ['site' => (string)$site]);
        },
        function ($site) {
            return ['siteUserGroupMembers', $site, 1];
        }
    ],
    'role page Site Grants tab' => [
        function ($site) {
            return smgPost(SmgRole::class, 'role', 'role-site', 1, [], ['confirmadd' => '1', 'additems' => [$site]]);
        },
        function ($site) {
            return ['siteRoleGrants', $site, 1];
        }
    ],
    'user group page Site Grants tab' => [
        function ($site) {
            return smgPost(SmgUserGroup::class, 'usergroup', 'usergroup-sitegrant', 1, [], ['confirmadd' => '1', 'additems' => [$site]]);
        },
        function ($site) {
            return ['siteUserGroupGrants', $site, 1];
        }
    ]
];
$has = function (array $row) use ($pdo) {
    list($table, $site, $obj) = $row;
    return 1 === (int)$pdo->query(
        'SELECT COUNT(*) FROM `' . $table . '` WHERE `' . SMG_TABLES[$table][0] . "` = $site AND `"
        . SMG_TABLES[$table][1] . "` = $obj"
    )->fetchColumn();
};

foreach ($paths as $label => $path) {
    list($run, $row) = $path;
    $ownOnly = !empty($path[2]);

    // Restricted, a site they belong to that is not the catch-all: allowed.
    smgSeed($pdo, $ownOnly);
    smgAs(SMG_RESTRICTED);
    list($status, $error) = $run(2);
    $t->check("$label: a restricted user on their own site is allowed (202) [$status $error]", 202 === $status);
    $t->check("$label: the change landed on their own site", $has($row(2)));
    $t->check("$label: an allowed change writes no site gate row", 0 === smgGateRows($pdo));

    // Restricted, a site they do not belong to: 403, nothing changed, one row.
    smgSeed($pdo, $ownOnly);
    smgAs(SMG_RESTRICTED);
    $before = smgTables($pdo);
    list($status, $error) = $run(3);
    $t->check("$label: a restricted user on a site they do not belong to answers 403 [$status $error]", 403 === $status);
    $t->check("$label: nothing changed on that site", $before === smgTables($pdo));
    $denied = smgDenied($pdo);
    $t->check(
        "$label: one denied site.manage row for site 3 [" . json_encode($denied) . ']',
        [['site.manage', 'denied', 3]] === $denied
    );

    // Restricted, the catch-all (they ARE a member of it): 403.
    smgSeed($pdo, $ownOnly);
    smgAs(SMG_RESTRICTED);
    $before = smgTables($pdo);
    list($status, $error) = $run(1);
    $t->check("$label: a restricted user on the catch-all answers 403 [$status $error]", 403 === $status);
    $t->check("$label: nothing changed on the catch-all", $before === smgTables($pdo));
    $denied = smgDenied($pdo);
    $t->check(
        "$label: one denied site.catchall row for site 1 [" . json_encode($denied) . ']',
        [['site.catchall', 'denied', 1]] === $denied
    );

    // Unrestricted: allowed on every site, the catch-all and a stranger's.
    foreach ([1, 2, 3] as $site) {
        smgSeed($pdo, $ownOnly);
        smgAs(['*']);
        list($status, $error) = $run($site);
        $t->check("$label: an unrestricted user on site $site is allowed (202) [$status $error]", 202 === $status);
        $t->check("$label: the change landed on site $site", $has($row($site)));
        $t->check("$label: no denied row for an unrestricted user on site $site", [] === smgDenied($pdo));
    }

    // Fail closed. The catch-all lookup cannot answer (the column it reads is
    // renamed), then the caller's own site list cannot (one of the three
    // tables its UNION reads is renamed). The renamed table is one this path
    // does not write, so the path's own table still exists and "nothing
    // changed" reads it: a write that slipped through would show. The
    // caller's own site is the target, so only the failure refuses it. The
    // user page Site tab is skipped: its target is the user's one current
    // site, which the tab treats as "nothing to do" before the gate; the
    // user group Site tab runs the same siteTabPost().
    $victim = 'siteUserMembers' === $row(2)[0] ? 'siteRoleGrants' : 'siteUserMembers';
    foreach (
        $ownOnly ? [] : [
            'the catch-all lookup fails' => [
                'ALTER TABLE `sites` RENAME COLUMN `siteCatchAll` TO `siteCatchAllX`',
                'ALTER TABLE `sites` RENAME COLUMN `siteCatchAllX` TO `siteCatchAll`'
            ],
            "the caller's site list fails" => [
                "RENAME TABLE `$victim` TO `{$victim}X`",
                "RENAME TABLE `{$victim}X` TO `$victim`"
            ]
        ] as $what => $sql
    ) {
        smgSeed($pdo);
        smgAs(SMG_RESTRICTED);
        $before = smgTables($pdo);
        $pdo->exec($sql[0]);
        try {
            list($status, $error) = $run(2);
        } finally {
            $pdo->exec($sql[1]);
        }
        $t->check("$label: fails closed when $what: 403 [$status $error]", 403 === $status);
        $t->check("$label: fails closed when $what: nothing changed", $before === smgTables($pdo));
        $t->check(
            "$label: fails closed when $what: one denied row [" . json_encode(smgDenied($pdo)) . ']',
            1 === count(smgDenied($pdo))
        );
    }
}

// The grant tabs of the role and user group pages take a list of sites. A list
// that names one site the user may change and one they may not is refused
// whole: the allowed one must not be written before the refusal
// (assocPostInverse() checks every id first).
foreach (
    [
        'role page Site Grants tab' => [SmgRole::class, 'role', 'role-site'],
        'user group page Site Grants tab' => [SmgUserGroup::class, 'usergroup', 'usergroup-sitegrant']
    ] as $label => $page
) {
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    $before = smgTables($pdo);
    list($status, $error) = smgPost($page[0], $page[1], $page[2], 1, [], ['confirmadd' => '1', 'additems' => [2, 3]]);
    $t->check("$label: a list with an own site and a stranger's answers 403 [$status $error]", 403 === $status);
    $t->check("$label: the list changes neither site", $before === smgTables($pdo));
}

// ---------------------------------------------------------------------------
// Site delete: the UI single, the UI mass and the REST delete, all through
// Route::deletemass(). Site::assertCatchAllDeletable() is that one choke point.
// ---------------------------------------------------------------------------
foreach (['ui-single' => 'ui-single', 'ui-mass' => 'ui-mass', 'rest' => 'rest'] as $path) {
    // Own site, not the catch-all: allowed.
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    list($status, $text) = smgDelete($path, [2]);
    $t->check("delete ($path): a restricted user deleting their own site answers 200 [$status $text]", 200 === $status);
    $t->check("delete ($path): only their own site is gone [" . json_encode(smgSiteIDs($pdo)) . ']', [1, 3] === smgSiteIDs($pdo));
    $t->check("delete ($path): an allowed delete of an ordinary site writes no gate row", 0 === smgGateRows($pdo));

    // A site they do not belong to: 403, nothing deleted, one denied row.
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    list($status, $text) = smgDelete($path, [3]);
    $t->check("delete ($path): a restricted user deleting a site they do not belong to answers 403 [$status $text]", 403 === $status);
    $t->check("delete ($path): nothing was deleted [" . json_encode(smgSiteIDs($pdo)) . ']', [1, 2, 3] === smgSiteIDs($pdo));
    $denied = smgDenied($pdo);
    $t->check(
        "delete ($path): one denied site.manage row for site 3 [" . json_encode($denied) . ']',
        [['site.manage', 'denied', 3]] === $denied
    );

    // The catch-all (they are a member of it): 403.
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    list($status, $text) = smgDelete($path, [1]);
    $t->check("delete ($path): a restricted user deleting the catch-all answers 403 [$status $text]", 403 === $status);
    $t->check("delete ($path): the catch-all was not deleted [" . json_encode(smgSiteIDs($pdo)) . ']', [1, 2, 3] === smgSiteIDs($pdo));
    $t->check(
        "delete ($path): one denied site.catchall row [" . json_encode(smgDenied($pdo)) . ']',
        [['site.catchall', 'denied', 1]] === smgDenied($pdo)
    );

    // Unrestricted: any site.
    foreach ([1, 3] as $site) {
        smgSeed($pdo);
        smgAs(['*']);
        list($status, $text) = smgDelete($path, [$site]);
        $t->check("delete ($path): an unrestricted user deleting site $site answers 200 [$status $text]", 200 === $status);
        $t->check("delete ($path): site $site is gone", !in_array($site, smgSiteIDs($pdo), true));
        $t->check("delete ($path): no denied row for an unrestricted delete of site $site", [] === smgDenied($pdo));
    }

    // Fail closed: the caller's own site list cannot be read.
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    $pdo->exec('RENAME TABLE `siteUserMembers` TO `siteUserMembersX`');
    try {
        list($status, $text) = smgDelete($path, [2]);
        $remaining = smgSiteIDs($pdo);
        $denied = smgDenied($pdo);
    } finally {
        $pdo->exec('RENAME TABLE `siteUserMembersX` TO `siteUserMembers`');
    }
    $t->check("delete ($path): fails closed when the caller's site list fails: 403 [$status $text]", 403 === $status);
    $t->check("delete ($path): fails closed: nothing deleted [" . json_encode($remaining) . ']', [1, 2, 3] === $remaining);
    $t->check("delete ($path): fails closed: one denied row [" . json_encode($denied) . ']', 1 === count($denied));
}

// A mass delete that names one site the user may delete and one they may not
// is refused whole.
smgSeed($pdo);
smgAs(SMG_RESTRICTED);
list($status, $text) = smgDelete('ui-mass', [2, 3]);
$t->check("delete (ui-mass): a mix of an own site and a stranger's answers 403 [$status $text]", 403 === $status);
$t->check('delete (ui-mass): the mix deletes neither [' . json_encode(smgSiteIDs($pdo)) . ']', [1, 2, 3] === smgSiteIDs($pdo));

// A mass delete that names an id that does not exist and the caller's own
// site: the id that is not there is not a refusal, and the own site goes.
smgSeed($pdo);
smgAs(SMG_RESTRICTED);
list($status, $text) = smgDelete('ui-mass', [2, 99]);
$t->check("delete (ui-mass): an own site and a nonexistent id answers 200 [$status $text]", 200 === $status);
$t->check('delete (ui-mass): the own site is gone, the others stay [' . json_encode(smgSiteIDs($pdo)) . ']', [1, 3] === smgSiteIDs($pdo));

// ---------------------------------------------------------------------------
// Removals. The Site tab replaces every membership, so the sites the object
// is in now are gated as well as the chosen one. A restricted user may not
// take an object out of the catch-all or out of a stranger's site, by a
// blank choice or by choosing their own site.
// ---------------------------------------------------------------------------
$removals = [
    // [label, seed rows (user group 1 in these sites), posted site, status,
    //  denied rows, group 1's sites afterward]
    ['own site and the catch-all, chooses own site', [1, 2], '2', 403, [['site.catchall', 'denied', 1]], [1, 2]],
    ['own site and the catch-all, blank choice', [1, 2], '', 403, [['site.catchall', 'denied', 1]], [1, 2]],
    ['a stranger\'s site only, chooses own site', [3], '2', 403, [['site.manage', 'denied', 3]], [3]],
    ['a stranger\'s site only, blank choice', [3], '', 403, [['site.manage', 'denied', 3]], [3]],
    ['own site only, blank choice (allowed)', [2], '', 202, [], []],
    ['own site only, chooses own site (nothing to do)', [2], '2', 202, [], [2]]
];
foreach ($removals as $case) {
    list($what, $in, $site, $want, $wantDenied, $wantIn) = $case;
    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    foreach ($in as $siteID) {
        $pdo->exec("INSERT INTO `siteUserGroupMembers` (`sugmSiteID`, `sugmUserGroupID`) VALUES ($siteID, 1)");
    }
    $before = smgTables($pdo);
    list($status, $error) = smgPost(SmgUserGroup::class, 'usergroup', 'usergroup-site', 1, ['site' => $site]);
    $t->check("removal, user group Site tab, $what: answers $want [$status $error]", $want === $status);
    $now = array_map(
        'intval',
        $pdo->query('SELECT `sugmSiteID` FROM `siteUserGroupMembers` WHERE `sugmUserGroupID` = 1 ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN)
    );
    $t->check("removal, user group Site tab, $what: the group is in " . json_encode($wantIn) . ' [' . json_encode($now) . ']', $wantIn === $now);
    if (403 === $want) {
        $t->check("removal, user group Site tab, $what: nothing changed", $before === smgTables($pdo));
    }
    $t->check("removal, user group Site tab, $what: denied rows [" . json_encode(smgDenied($pdo)) . ']', $wantDenied === smgDenied($pdo));
}
// The user page: user 1 is in the catch-all and their own site. A blank
// choice would take them out of the catch-all: refused, nothing changed.
smgSeed($pdo);
smgAs(SMG_RESTRICTED);
$before = smgTables($pdo);
list($status, $error) = smgPost(SmgUser::class, 'user', 'user-site', 1, ['site' => '']);
$t->check("removal, user page Site tab (self), blank choice: a user in the catch-all answers 403 [$status $error]", 403 === $status);
$t->check('removal, user page Site tab (self), blank choice: nothing changed', $before === smgTables($pdo));
$t->check(
    'removal, user page Site tab (self), blank choice: one denied site.catchall row [' . json_encode(smgDenied($pdo)) . ']',
    [['site.catchall', 'denied', 1]] === smgDenied($pdo)
);

// ---------------------------------------------------------------------------
// The gate is off while the install has no real site (only the catch-all).
// The group and user group create pages preselect the catch-all there, so a
// non-* holder of group.create or usergroup.create must succeed.
// ---------------------------------------------------------------------------
class SmgGroup extends \FOG\Pages\GroupManagement
{
    use EfdPageStub;
}
/**
 * One create POST of a group or user group, with the catch-all chosen.
 *
 * @param string $class the stubbed page class
 * @param string $node  group or usergroup
 * @param string $name  the new object's name
 *
 * @return array [status, error]
 */
function smgCreate($class, $node, $name)
{
    $post = [$node => $name, 'description' => '', 'site' => '1', 'order' => '0'];
    efdRequest($node, '', $post);
    // A create names no object: the page constructor would look up id 1.
    $GLOBALS['sub'] = 'add';
    unset($GLOBALS['id']);
    $_POST = $post;
    $status = 0;
    $error = '';
    try {
        (new $class())->addPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    }
    return [$status, $error];
}
foreach (
    [
        'group' => [SmgGroup::class, 'group', 'group.create', 'groups', 'groupName', 'siteGroupMembers', 'sgmSiteID'],
        'usergroup' => [SmgUserGroup::class, 'usergroup', 'usergroup.create', 'userGroups', 'ugName', 'siteUserGroupMembers', 'sugmSiteID']
    ] as $label => $spec
) {
    list($class, $node, $perm, $table, $nameCol, $memberTable, $siteCol) = $spec;
    smgSeed($pdo);
    $pdo->exec('DELETE FROM `sites` WHERE `siteID` <> 1');
    smgAs([$perm, 'site.view']);
    list($status, $error) = smgCreate($class, $node, 'efnew-' . $label);
    $t->check("create ($label), only the catch-all exists: a non-* creator answers 201 [$status $error]", 201 === $status);
    $made = (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE `$nameCol` = 'efnew-$label'")->fetchColumn();
    $t->check("create ($label), only the catch-all exists: the $label was created", 1 === $made);
    $in = (int)$pdo->query("SELECT COUNT(*) FROM `$memberTable` WHERE `$siteCol` = 1")->fetchColumn();
    $t->check("create ($label), only the catch-all exists: it is in the catch-all", 1 === $in);
    $t->check("create ($label), only the catch-all exists: no denied row", [] === smgDenied($pdo));
}

// ---------------------------------------------------------------------------
// The CSV host import. A restricted user may import a host into a site they
// belong to only. Every row is checked before any row is applied: a refused
// import answers 403 and writes nothing, not even the rows before the bad one.
// ---------------------------------------------------------------------------
class SmgHost extends \FOG\Pages\HostManagement
{
    use EfdPageStub;
}
/**
 * One host import.
 *
 * @param string $text   the file text
 * @param bool   $isJson true for JSON
 *
 * @return array [status, body]
 */
function smgImport($text, $isJson = false)
{
    efdRequest('host', '', []);
    $GLOBALS['sub'] = 'import';
    unset($GLOBALS['id']);
    $page = new SmgHost();
    return $page->importText($text, $isJson);
}
/**
 * The names of the hosts that exist, and how many host site rows there are.
 *
 * @param \PDO $pdo the connection
 *
 * @return array [names, site rows]
 */
function smgHosts(\PDO $pdo)
{
    return [
        $pdo->query('SELECT `hostName` FROM `hosts` ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN),
        $pdo->query('SELECT `shmSiteID`, `shmHostID` FROM `siteHostMembers` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM)
    ];
}
$csvHead = "name,primac,associations\n";
$imports = [
    // [label, perms, rows, status, hosts imported, denied rows]
    ['restricted, own site only', SMG_RESTRICTED, ['efh1,aa:bb:cc:00:00:01,site:efown', 'efh2,aa:bb:cc:00:00:02,site:efown'], 202, ['efh1', 'efh2'], []],
    ['restricted, a stranger\'s site in the last row', SMG_RESTRICTED, ['efh1,aa:bb:cc:00:00:01,site:efown', 'efh2,aa:bb:cc:00:00:02,site:efother'], 403, [], [['site.manage', 'denied', 3]]],
    ['restricted, the catch-all in the first row', SMG_RESTRICTED, ['efh1,aa:bb:cc:00:00:01,site:efcatch', 'efh2,aa:bb:cc:00:00:02,site:efown'], 403, [], [['site.catchall', 'denied', 1]]],
    ['restricted, a row with no site', SMG_RESTRICTED, ['efh1,aa:bb:cc:00:00:01,', 'efh2,aa:bb:cc:00:00:02,site:efown'], 202, ['efh1', 'efh2'], []],
    ['unrestricted, every site', ['*'], ['efh1,aa:bb:cc:00:00:01,site:efcatch', 'efh2,aa:bb:cc:00:00:02,site:efother'], 202, ['efh1', 'efh2'], []]
];
foreach ($imports as $case) {
    list($what, $perms, $rows, $want, $wantHosts, $wantDenied) = $case;
    smgSeed($pdo);
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->exec('DELETE FROM `hostMAC`');
    smgAs($perms);
    list($status, $body) = smgImport($csvHead . implode("\n", $rows) . "\n");
    $detail = json_encode($body);
    $t->check("host import ($what): answers $want [$status $detail]", $want === $status);
    list($names, $siteRows) = smgHosts($pdo);
    $t->check("host import ($what): hosts imported " . json_encode($wantHosts) . ' [' . json_encode($names) . ']', $wantHosts === $names);
    if (403 === $want) {
        $t->check("host import ($what): no site row written [" . json_encode($siteRows) . ']', [] === $siteRows);
        $t->check("host import ($what): the answer is an error, not a success [$detail]", isset($body['error']) && !isset($body['msg']));
    } else {
        $t->check("host import ($what): every host with a site is in it [" . json_encode($siteRows) . ']', count($siteRows) === count(array_filter($rows, function ($r) {
            return false !== strpos($r, 'site:');
        })));
    }
    $t->check("host import ($what): denied rows [" . json_encode(smgDenied($pdo)) . ']', $wantDenied === smgDenied($pdo));
}
// A header-less CSV (positional columns): the first row is data, and it is
// checked too. And a JSON import: its rows are checked as well.
smgSeed($pdo);
$pdo->exec('DELETE FROM `hosts`');
smgAs(SMG_RESTRICTED);
$hostVars = \FOG\Base\FOGCore::getClass('Host', '', true);
$fields = array_values(array_diff(array_keys($hostVars['databaseFields']), ['id']));
$cells = ['aa:bb:cc:00:00:09'];
foreach ($fields as $field) {
    $cells[] = 'name' === $field ? 'efpos1' : '';
}
$cells[] = 'site:efother';
list($status, $body) = smgImport(implode(',', $cells) . "\n");
$t->check('host import (no header row, a stranger\'s site in the first row): answers 403 [' . $status . ' ' . json_encode($body) . ']', 403 === $status);
$t->check('host import (no header row): nothing written [' . json_encode(smgHosts($pdo)) . ']', [[], []] === smgHosts($pdo));
list($status, $body) = smgImport(
    json_encode([['name' => 'efj1', 'primac' => 'aa:bb:cc:00:00:0a', 'associations' => 'site:efown'], ['name' => 'efj2', 'primac' => 'aa:bb:cc:00:00:0b', 'associations' => 'site:efother']]),
    true
);
$t->check('host import (JSON, a stranger\'s site in the second row): answers 403 [' . $status . ' ' . json_encode($body) . ']', 403 === $status);
$t->check('host import (JSON): nothing written [' . json_encode(smgHosts($pdo)) . ']', [[], []] === smgHosts($pdo));

// Scorecard row 53: the restricted pre-check reads the rows in chunks. More
// rows than one chunk, the bad row in the last chunk: the import fails closed,
// and not one row of the earlier chunks is imported. With every row in the
// caller's own site, all rows import, so the rows are read again after the check.
$chunkRows = 2;
FogTestHarness::setStatic('FOGPage', 'importCheckChunkRows', $chunkRows);
$bigRows = static function ($lastSite) use ($chunkRows) {
    $rows = [];
    for ($i = 1; $i <= $chunkRows + 3; $i++) {
        $rows[] = sprintf('efbig%d,aa:bb:cd:%02x:%02x:%02x,site:%s', $i, $i >> 16, ($i >> 8) & 255, $i & 255, $i === $chunkRows + 3 ? $lastSite : 'efown');
    }

    return $rows;
};
foreach ([false, true] as $asJson) {
    $form = $asJson ? 'JSON' : 'CSV';
    smgSeed($pdo);
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->exec('DELETE FROM `hostMAC`');
    smgAs(SMG_RESTRICTED);
    $rows = $bigRows('efother');
    if ($asJson) {
        $text = json_encode(array_map(static function ($r) {
            list($n, $m, $a) = explode(',', $r);

            return ['name' => $n, 'primac' => $m, 'associations' => $a];
        }, $rows));
    } else {
        $text = $csvHead . implode("\n", $rows) . "\n";
    }
    list($status, $body) = smgImport($text, $asJson);
    $t->check("host import ($form, a stranger's site in a later chunk): answers 403 [$status]", 403 === $status);
    $t->check("host import ($form, a later chunk fails): nothing imported [" . json_encode(smgHosts($pdo)[0]) . ']', [[], []] === smgHosts($pdo));
    $rows = $bigRows('efown');
    $text = $asJson
        ? json_encode(array_map(static function ($r) {
            list($n, $m, $a) = explode(',', $r);

            return ['name' => $n, 'primac' => $m, 'associations' => $a];
        }, $rows))
        : $csvHead . implode("\n", $rows) . "\n";
    list($status, $body) = smgImport($text, $asJson);
    $t->check("host import ($form, every chunk passes): answers 202 [$status]", 202 === $status);
    $t->check("host import ($form, every chunk passes): every row imported", count($rows) === count(smgHosts($pdo)[0]));
}
// Back to the shipped chunk size for the rest of the file.
FogTestHarness::setStatic('FOGPage', 'importCheckChunkRows', 500);

// A restricted user who is NOT in the catch-all imports a host into their own
// site. The new host is in no site yet, so Site::save() (G1) would refuse it
// as an object the caller cannot see. Site::applyHostSite() writes the row
// directly instead: the host lands in the site, with no DENIED row.
smgSeed($pdo, true);
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec('DELETE FROM `hostMAC`');
smgAs(SMG_RESTRICTED);
list($status, $body) = smgImport($csvHead . "efh1,aa:bb:cc:00:00:01,site:efown\n");
$t->check('host import (not in the catch-all, own site): answers 202 [' . $status . ' ' . json_encode($body) . ']', 202 === $status);
$efh1 = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'efh1'")->fetchColumn();
list($names, $siteRows) = smgHosts($pdo);
$t->check('host import (not in the catch-all, own site): the host is in site 2 [' . json_encode($siteRows) . ']', $efh1 > 0 && [[2, $efh1]] === array_map(function ($r) {
    return array_map('intval', $r);
}, $siteRows));
$t->check('host import (not in the catch-all, own site): no denied row [' . json_encode(smgDenied($pdo)) . ']', [] === smgDenied($pdo));

// An import row that names an existing host of another site, by name. The
// import never updates a host that exists: the row fails as "already exists"
// before its associations are applied, so the host is not re-homed into the
// caller's site and keeps its own.
smgSeed($pdo, true);
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec('DELETE FROM `hostMAC`');
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (50, 'efforeign')");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (3, 50)');
\FOG\Auth\SiteScope::forgetCaches();
smgAs(SMG_RESTRICTED);
list($status, $body) = smgImport($csvHead . "efforeign,aa:bb:cc:00:00:05,site:efown\n");
$detail = json_encode($body);
$t->check("host import (an existing foreign host by name): the row fails as already existing [$status $detail]", false !== strpos($detail, 'already exists'));
list($names, $siteRows) = smgHosts($pdo);
$t->check('host import (an existing foreign host by name): no new host [' . json_encode($names) . ']', ['efforeign'] === $names);
$t->check('host import (an existing foreign host by name): it stays in site 3 only [' . json_encode($siteRows) . ']', [[3, 50]] === array_map(function ($r) {
    return array_map('intval', $r);
}, $siteRows));

// ---------------------------------------------------------------------------
// #2867. A site-scoped importer (not in the catch-all) whose row names no
// site this server has: the object goes to the importer's only site. Before,
// a host or group in no site was hidden from the user who imported it, so a
// Pull group's host import could not join the group it had just created.
// ---------------------------------------------------------------------------
/**
 * One group import (JSON, the form Pull group sends).
 *
 * @param array $rows the group rows
 *
 * @return array [status, body]
 */
function smgGroupImport(array $rows)
{
    efdRequest('group', '', []);
    $GLOBALS['sub'] = 'import';
    unset($GLOBALS['id']);
    return (new SmgGroup())->importText(json_encode($rows), true);
}
$smgReset = static function (\PDO $pdo, $ownOnly = true) {
    smgSeed($pdo, $ownOnly);
    foreach (['hosts', 'hostMAC', 'groups', 'groupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    FogTestHarness::setStatic('FOGPage', 'associationMaps', []);
    smgAs(SMG_RESTRICTED);
};
$groupSites = static function (\PDO $pdo) {
    return array_map(static function ($r) {
        return array_map('intval', $r);
    }, $pdo->query(
        'SELECT `sgmSiteID`, `sgmGroupID` FROM `siteGroupMembers` ORDER BY 1, 2'
    )->fetchAll(\PDO::FETCH_NUM));
};
foreach (['no site' => '', 'a site this server does not have' => 'site:efnowhere'] as $what => $assoc) {
    $smgReset($pdo);
    list($status, $body) = smgImport($csvHead . "efh1,aa:bb:cc:00:00:01,$assoc\n");
    $efh1 = (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = 'efh1'")->fetchColumn();
    list(, $siteRows) = smgHosts($pdo);
    $t->check("#2867 host import ($what): answers 202 [$status " . json_encode($body) . ']', 202 === $status);
    $t->check("#2867 host import ($what): the host is in the importer's site [" . json_encode($siteRows) . ']', $efh1 > 0 && [[2, $efh1]] === array_map(function ($r) {
        return array_map('intval', $r);
    }, $siteRows));
    $t->check("#2867 host import ($what): the answer names the site it chose", false !== strpos((string)($body['warning'] ?? ''), 'assigned efown'));

    $smgReset($pdo);
    $row = ['name' => 'efg1'] + ('' === $assoc ? [] : ['associations' => $assoc]);
    list($status, $body) = smgGroupImport([$row]);
    $efg1 = (int)$pdo->query("SELECT `groupID` FROM `groups` WHERE `groupName` = 'efg1'")->fetchColumn();
    $t->check("#2867 group import ($what): answers 202 [$status " . json_encode($body) . ']', 202 === $status);
    $t->check("#2867 group import ($what): the group is in the importer's site [" . json_encode($groupSites($pdo)) . ']', $efg1 > 0 && [[2, $efg1]] === $groupSites($pdo));
}
// A group row that names the importer's own site lands there; a stranger's
// site is refused before any row is written, as for a host.
$smgReset($pdo);
list($status) = smgGroupImport([['name' => 'efg1', 'associations' => 'site:efown']]);
$efg1 = (int)$pdo->query("SELECT `groupID` FROM `groups` WHERE `groupName` = 'efg1'")->fetchColumn();
$t->check("#2867 group import (own site): answers 202 [$status]", 202 === $status);
$t->check('#2867 group import (own site): the group is in site 2 [' . json_encode($groupSites($pdo)) . ']', $efg1 > 0 && [[2, $efg1]] === $groupSites($pdo));
$smgReset($pdo);
list($status) = smgGroupImport([['name' => 'efg1', 'associations' => 'site:efown'], ['name' => 'efg2', 'associations' => 'site:efother']]);
$t->check("#2867 group import (a stranger's site in the second row): answers 403 [$status]", 403 === $status);
$t->check('#2867 group import (a stranger\'s site): nothing written', 0 === (int)$pdo->query('SELECT COUNT(*) FROM `groups`')->fetchColumn());

// The reporter's path: Pull group runs a group import, then a host import
// whose row joins that group, in one request. The host must join the group.
$smgReset($pdo);
list($gStatus) = smgGroupImport([['name' => 'efpulled']]);
FogTestHarness::setStatic('FOGPage', 'associationMaps', []);
list($hStatus, $hBody) = smgImport(json_encode([['name' => 'efh1', 'primac' => 'aa:bb:cc:00:00:01', 'associations' => 'groups:efpulled']]), true);
$member = (int)$pdo->query(
    "SELECT COUNT(*) FROM `groupMembers` `gm` JOIN `groups` `g` ON `g`.`groupID` = `gm`.`gmGroupID`"
    . " JOIN `hosts` `h` ON `h`.`hostID` = `gm`.`gmHostID` WHERE `g`.`groupName` = 'efpulled' AND `h`.`hostName` = 'efh1'"
)->fetchColumn();
$t->check("#2867 pull group shape: both imports answer 202 [$gStatus $hStatus]", 202 === $gStatus && 202 === $hStatus);
$t->check('#2867 pull group shape: the host joined the group it created [' . json_encode($hBody) . ']', 1 === $member);

// An importer in two real sites (no catch-all) must name one: a row with no
// site is refused before any row is written, with one DENIED row.
$smgReset($pdo);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (3, 1)');
\FOG\Auth\SiteScope::forgetCaches();
list($status, $body) = smgGroupImport([['name' => 'efg1', 'associations' => 'site:efown'], ['name' => 'efg2']]);
$t->check("#2867 group import (two sites, a row with no site): answers 403 [$status " . json_encode($body) . ']', 403 === $status);
$t->check('#2867 group import (two sites): nothing written', 0 === (int)$pdo->query('SELECT COUNT(*) FROM `groups`')->fetchColumn());
$t->check('#2867 group import (two sites): one denied row [' . json_encode(smgDenied($pdo)) . ']', [['site.manage', 'denied', 0]] === smgDenied($pdo));

// An importer in the catch-all sees an object in no site, so nothing is
// chosen for them: the row stays in no site, as before.
$smgReset($pdo, false);
list($status) = smgGroupImport([['name' => 'efg1']]);
$t->check("#2867 group import (in the catch-all, no site): answers 202 [$status]", 202 === $status);
$t->check('#2867 group import (in the catch-all, no site): the group is in no site', [] === $groupSites($pdo));

// ---------------------------------------------------------------------------
// Create (build D). A create form that posts a site is held to the same rule
// as the edit tab, before the insert: a restricted user creating a user, a
// group or a user group in a stranger's site or in the catch-all (while sites
// are in use) is refused with 403 and nothing is created. In their own site
// the create answers 201.
// ---------------------------------------------------------------------------
/**
 * One create POST of a user, group or user group in the posted site.
 *
 * @param string $class the stubbed page class
 * @param string $node  user, group or usergroup
 * @param string $name  the new object's name
 * @param string $site  the posted site id
 *
 * @return array [status, error]
 */
function smgCreateIn($class, $node, $name, $site)
{
    $post = [
        $node => $name, 'description' => '', 'site' => $site, 'order' => '0',
        'password' => 'Efnew-Passw0rd-1!', 'password_name' => 'Efnew-Passw0rd-1!', 'display' => ''
    ];
    efdRequest($node, '', $post);
    $GLOBALS['sub'] = 'add';
    unset($GLOBALS['id']);
    $_POST = $post;
    $status = 0;
    $error = '';
    try {
        (new $class())->addPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    }
    return [$status, $error];
}
foreach (
    [
        'user' => [SmgUser::class, 'user.create', 'users', 'uName', 'siteUserMembers', 'sumSiteID'],
        'group' => [SmgGroup::class, 'group.create', 'groups', 'groupName', 'siteGroupMembers', 'sgmSiteID'],
        'usergroup' => [SmgUserGroup::class, 'usergroup.create', 'userGroups', 'ugName', 'siteUserGroupMembers', 'sugmSiteID']
    ] as $label => $spec
) {
    list($class, $perm, $table, $nameCol, $memberTable, $siteCol) = $spec;
    $cases = [
        // [what, posted site, status, denied rows, created]
        ['a stranger\'s site', '3', 403, [['site.manage', 'denied', 3]], 0],
        ['the catch-all', '1', 403, [['site.catchall', 'denied', 1]], 0],
        ['their own site', '2', 201, [], 1]
    ];
    foreach ($cases as $case) {
        list($what, $site, $want, $wantDenied, $wantMade) = $case;
        smgSeed($pdo);
        $pdo->exec("DELETE FROM `$table` WHERE `$nameCol` LIKE 'efnewd-%'");
        smgAs([$perm, 'site.view']);
        $name = 'efnewd-' . $label;
        $before = smgTables($pdo);
        list($status, $error) = smgCreateIn($class, $label, $name, $site);
        $t->check("create ($label) in $what: answers $want [$status $error]", $want === $status);
        $made = (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE `$nameCol` = '$name'")->fetchColumn();
        $t->check("create ($label) in $what: $wantMade created [$made]", $wantMade === $made);
        if (403 === $want) {
            $t->check("create ($label) in $what: no membership row written", $before === smgTables($pdo));
        }
        $t->check("create ($label) in $what: denied rows [" . json_encode(smgDenied($pdo)) . ']', $wantDenied === smgDenied($pdo));
    }
}

// ---------------------------------------------------------------------------
// Only the catch-all exists (no real site). Site scoping is off then, so the
// gate stays off for a member change, a create and a host import. The
// catch-all's own flag and delete gates do not depend on it. A failed read of
// the sites keeps the gate on (SiteScope::sitesInUse() answers true then).
// ---------------------------------------------------------------------------
/**
 * Seeds the fixture, then leaves only the catch-all site.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function smgOnlyCatchAll(\PDO $pdo)
{
    smgSeed($pdo);
    $pdo->exec('DELETE FROM `sites` WHERE `siteID` <> 1');
    $pdo->exec('DELETE FROM `siteUserMembers` WHERE `sumSiteID` <> 1');
    \FOG\Auth\SiteScope::forgetCaches();
}
smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
list($status, $error) = smgDelete('ui-single', [1]);
$t->check("no real sites: a restricted delete of the catch-all still answers 403 [$status $error]", 403 === $status);
$t->check('no real sites: the catch-all is still there', [1] === smgSiteIDs($pdo));

smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
list($status, $error) = smgPost(SmgSite::class, 'site', 'site-general', 1, ['site' => 'efcatch', 'description' => '']);
$t->check("no real sites: a restricted change of the Catch-All box still answers 403 [$status $error]", 403 === $status);
$flag = $pdo->query('SELECT `siteCatchAll` FROM `sites` WHERE `siteID` = 1')->fetchColumn();
$t->check('no real sites: the catch-all flag is unchanged [' . var_export($flag, true) . ']', '1' === (string)$flag);

smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
list($status, $error) = smgPost(SmgSite::class, 'site', 'site-user', 1, [], ['confirmadd' => '1', 'additems' => [7]]);
$t->check("no real sites: a restricted member tab change is allowed (202) [$status $error]", 202 === $status);
$t->check('no real sites: the member landed', $has(['siteUserMembers', 1, 7]));
$t->check('no real sites: the member change writes no gate row', 0 === smgGateRows($pdo));

// A rename while only the catch-all exists: assertCanManage() is off then (the
// existing no-real-sites decision), so a restricted rename of the catch-all is
// allowed. The catch-all box stays as it was (posted ticked).
smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
list($status, $error) = smgPost(SmgSite::class, 'site', 'site-general', 1, ['site' => 'efrenamed', 'description' => '', 'catchall' => '']);
$t->check("no real sites: a restricted rename of the catch-all is allowed (202) [$status $error]", 202 === $status);
$t->check('no real sites: the catch-all was renamed', 'efrenamed' === $pdo->query('SELECT `siteName` FROM `sites` WHERE `siteID` = 1')->fetchColumn());
$t->check('no real sites: the rename writes no denied row', [] === smgDenied($pdo));

smgOnlyCatchAll($pdo);
$pdo->exec('DELETE FROM `hosts`');
$pdo->exec('DELETE FROM `hostMAC`');
smgAs(SMG_RESTRICTED);
list($status, $body) = smgImport($csvHead . "efh1,aa:bb:cc:00:00:01,site:efcatch\n");
$t->check('no real sites: a restricted host import answers 202 [' . $status . ' ' . json_encode($body) . ']', 202 === $status);
$t->check('no real sites: the host was imported [' . json_encode(smgHosts($pdo)) . ']', ['efh1'] === smgHosts($pdo)[0]);
$t->check('no real sites: the import writes no gate row', 0 === smgGateRows($pdo));

// A failed read of the sites keeps the gate on: the member change is refused.
smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
$before = smgTables($pdo);
$pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAll` TO `siteCatchAllX`');
try {
    list($status, $error) = smgPost(SmgSite::class, 'site', 'site-user', 1, [], ['confirmadd' => '1', 'additems' => [7]]);
} finally {
    $pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAllX` TO `siteCatchAll`');
}
$t->check("no real sites, sites read fails: the member change is refused (403) [$status $error]", 403 === $status);
$t->check('no real sites, sites read fails: nothing changed', $before === smgTables($pdo));

// ---------------------------------------------------------------------------
// The site edit page draws what the gate accepts (#3443): a user whom it
// refuses gets no control that writes, and the drawing writes no gate row.
// ---------------------------------------------------------------------------
/**
 * Draws the site edit page for one site.
 *
 * @param int $id the site id
 *
 * @return string the markup
 */
function smgDraw($id)
{
    efdRequest('site', '', []);
    $GLOBALS['id'] = $id;
    $page = new SmgSite();
    ob_start();
    $page->edit();
    return ob_get_clean();
}
/**
 * Does the page show this button, not hidden?
 *
 * @param string $html the markup
 * @param string $id   the button's id
 *
 * @return bool
 */
function smgShows($html, $id)
{
    return 1 === preg_match('/<button[^>]*id="' . $id . '"[^>]*>/', $html, $m)
        && false === strpos($m[0], 'd-none');
}
$smgSlugs = ['site-host', 'site-user', 'site-group', 'site-usergroup', 'site-grantrole', 'site-grantusergroup'];
$smgCreate = ['host.create', 'user.create', 'group.create', 'usergroup.create', 'role.create'];
foreach (
    [
        // [what, permissions, site, controls show, Delete shows, box is live]
        ['full access, the catch-all', ['*'], 1, true, true, true],
        ['full access, any site', ['*'], 3, true, true, true],
        ['restricted, an own site', array_merge(SMG_RESTRICTED, $smgCreate), 2, true, true, false],
        ["restricted, a stranger's site", array_merge(SMG_RESTRICTED, $smgCreate), 3, false, false, false],
        ['restricted, the catch-all', array_merge(SMG_RESTRICTED, $smgCreate), 1, false, false, false]
    ] as list($what, $perms, $id, $shown, $delete, $box)
) {
    smgSeed($pdo);
    smgAs($perms);
    $html = smgDraw($id);
    $t->check("draw ($what): General Update", $shown === smgShows($html, 'general-send'));
    $t->check("draw ($what): Delete", $delete === smgShows($html, 'general-delete'));
    foreach ($smgSlugs as $slug) {
        foreach (['send', 'remove', 'create'] as $button) {
            $t->check("draw ($what): $slug-$button", $shown === smgShows($html, "$slug-$button"));
        }
        $t->check("draw ($what): the $slug list stays", false !== strpos($html, "id=\"$slug-table\""));
    }
    $tag = preg_match('/<input[^>]*id="catchall"[^>]*>/', $html, $m) ? $m[0] : '';
    $t->check("draw ($what): Catch-All box", '' !== $tag && $box === (false === strpos($tag, ' disabled ')));
    $t->check("draw ($what): no gate row", 0 === smgGateRows($pdo));
    // The same answer as the post.
    list($status) = smgPost(SmgSite::class, 'site', 'site-grantrole', $id, [], ['confirmadd' => '1', 'additems' => [1]]);
    $t->check("draw ($what): the grant post agrees [$status]", $shown === (202 === $status));
}

// The host create form puts the host of a restricted user in a site of theirs
// (#3414), so the add after Create New Host works for them too. A host in no
// site, which they cannot see, is still refused.
foreach (
    [
        'full access' => [['*'], true, true],
        'restricted, in the catch-all' => [SMG_RESTRICTED, false, true],
        'restricted' => [SMG_RESTRICTED, true, false]
    ] as $what => list($perms, $ownOnly, $unsited)
) {
    smgSeed($pdo, $ownOnly);
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (60, 'efunsited')");
    smgAs(array_merge($perms, $smgCreate));
    $html = smgDraw(2);
    $t->check("Create New Host ($what)", smgShows($html, 'site-host-create'));
    foreach (['site-host-send', 'site-user-create', 'site-group-create', 'site-usergroup-create', 'site-grantrole-create'] as $id) {
        $t->check("Create New Host ($what): $id stays", smgShows($html, $id));
    }
    list($status) = smgPost(SmgSite::class, 'site', 'site-host', 2, [], ['confirmadd' => '1', 'additems' => [60]]);
    $t->check("Create New Host ($what): the add of a host in no site [$status]", $unsited ? 202 === $status : 403 === $status);
    $pdo->exec('DELETE FROM `siteHostMembers`');
    $pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (2, 60)');
    list($status) = smgPost(SmgSite::class, 'site', 'site-host', 2, [], ['confirmadd' => '1', 'additems' => [60]]);
    $t->check("Create New Host ($what): the add of the new host [$status]", 202 === $status);
}
$pdo->exec('DELETE FROM `hosts`');

// The last ordinary site: the user may change it, and may not delete it.
smgSeed($pdo);
$pdo->exec('DELETE FROM `sites` WHERE `siteID` = 3');
smgAs(SMG_RESTRICTED);
$html = smgDraw(2);
$t->check('draw (restricted, the last site): General Update', smgShows($html, 'general-send'));
$t->check('draw (restricted, the last site): no Delete', !smgShows($html, 'general-delete'));

// Only the catch-all: the gate is off, so Update shows. The disabled box
// posts nothing, so the page sends the set flag in a hidden field.
smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
$html = smgDraw(1);
$t->check('draw (restricted, no real sites): General Update', smgShows($html, 'general-send'));
$t->check('draw (restricted, no real sites): no Delete', !smgShows($html, 'general-delete'));
$t->check(
    'draw (restricted, no real sites): the page posts the flag as it is',
    1 === preg_match('/<input[^>]*name="catchall"[^>]*type="hidden"/', $html)
);

// ---------------------------------------------------------------------------
// The Site tab of an object draws what siteTabPost() accepts (#3443). Host,
// user, group and user group share renderSiteTab().
// ---------------------------------------------------------------------------
foreach (
    [
        // [what, permissions, the caller's sites, the object's sites,
        // live, the sites offered: own ones and the selected one]
        ['full access, the catch-all', ['*'], [2], [1], true, '1,2,3'],
        ['restricted, in no site', SMG_RESTRICTED, [2], [], true, '2'],
        ['restricted, in an own site', SMG_RESTRICTED, [2], [2], true, '2'],
        ["restricted, in a stranger's site", SMG_RESTRICTED, [2], [3], false, '2,3'],
        ["restricted, in an own site and a stranger's", SMG_RESTRICTED, [2], [2, 3], false, '2'],
        ['restricted, in the catch-all', SMG_RESTRICTED, [1, 2], [1], false, '1,2'],
        ['restricted with no site, in no site', SMG_RESTRICTED, [], [], false, ''],
        ['restricted in the catch-all only, in no site', SMG_RESTRICTED, [1], [], false, '']
    ] as list($what, $perms, $own, $sites, $live, $want)
) {
    $seed = static function () use ($pdo, $perms, $own, $sites) {
        smgSeed($pdo);
        $pdo->exec('DELETE FROM `siteUserMembers`');
        foreach ($own as $id) {
            $pdo->exec("INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES ($id, 1)");
        }
        foreach ($sites as $id) {
            $pdo->exec("INSERT INTO `siteUserGroupMembers` (`sugmSiteID`, `sugmUserGroupID`) VALUES ($id, 1)");
        }
        smgAs(array_merge($perms, ['site.create']));
    };
    $seed();
    efdRequest('usergroup', '', []);
    $page = new SmgUserGroup();
    ob_start();
    $page->usergroupSite();
    $html = ob_get_clean();
    $select = preg_match('/<select[^>]*name="site"[^>]*>/', $html, $m) ? $m[0] : '';
    $t->check("Site tab ($what): Update", $live === smgShows($html, 'site-send'));
    $t->check(
        "Site tab ($what): the picker",
        // With no site to offer, the page says so in place of the picker.
        $live === ('' !== $select && 1 !== preg_match('/ disabled\b/', $select))
    );
    preg_match('/<select[^>]*name="site".*?<\/select>/s', $html, $m);
    preg_match_all('/<option[^>]*value="(\d+)"/', $m[0] ?? '', $options);
    $offered = array_map('intval', $options[1]);
    sort($offered);
    $offered = implode(',', $offered);
    $t->check("Site tab ($what): the sites offered [$offered]", $want === $offered);
    preg_match_all('/<option[^>]*value="(\d+)" selected/', $m[0] ?? '', $selected);
    $t->check(
        "Site tab ($what): the selected site",
        implode(',', array_slice($sites, 0, 1)) === implode(',', $selected[1])
    );
    $t->check("Site tab ($what): Create New", in_array('*', $perms, true) === smgShows($html, 'usergroup-site-create'));
    $t->check("Site tab ($what): no gate row", 0 === smgGateRows($pdo));
    // Every choice that changes something, through the real post.
    $statuses = [];
    foreach ([0, 1, 2, 3] as $choice) {
        if (implode(',', $sites) === ($choice > 0 ? (string)$choice : '')) {
            continue;
        }
        $seed();
        list($status) = smgPost(SmgUserGroup::class, 'usergroup', 'usergroup-site', 1, ['site' => (string)$choice]);
        $statuses[] = (int)$status;
    }
    $t->check("Site tab ($what): the post agrees [" . implode(' ', $statuses) . ']', $live === in_array(202, $statuses, true));
}

// No sites in use: the picker offers the catch-all, as before.
smgOnlyCatchAll($pdo);
smgAs(SMG_RESTRICTED);
efdRequest('usergroup', '', []);
$page = new SmgUserGroup();
ob_start();
$page->usergroupSite();
$html = ob_get_clean();
$t->check('Site tab (no real sites): Update', smgShows($html, 'site-send'));
$t->check('Site tab (no real sites): the catch-all is offered', 1 === preg_match('/<option[^>]*value="1"/', $html));

// ---------------------------------------------------------------------------
// The site grants tabs of the role and user group pages mark each site that
// assocPostInverse() refuses.
// ---------------------------------------------------------------------------
/**
 * The real answer of a page's getSitesList(), site id => row.
 *
 * getItemsList() echoes its answer and exits, so the output callback takes
 * the text and throws before the exit.
 *
 * @param string $class the stubbed page class
 * @param string $node  the page's node
 *
 * @return array
 */
function smgSiteRows($class, $node)
{
    efdRequest($node, '', []);
    $page = new $class();
    $text = '';
    $level = ob_get_level();
    // The outer buffer takes what the throwing callback lets through.
    ob_start();
    ob_start(static function ($chunk) use (&$text) {
        $text .= $chunk;
        if ('' !== $chunk) {
            throw new \LengthException('sent');
        }
        return '';
    }, 1);
    try {
        $page->getSitesList();
    } catch (\LengthException $e) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
    return array_column((array)(json_decode($text, true)['data'] ?? []), null, 'id');
}
foreach (
    [
        [SmgRole::class, 'role', 'role-site', 'roleSites', 'siteRoleGrants'],
        [SmgUserGroup::class, 'usergroup', 'usergroup-sitegrant', 'usergroupSiteGrants', 'siteUserGroupGrants']
    ] as list($class, $node, $slug, $method, $table)
) {
    foreach (
        [
            'full access' => [['*'], []],
            'restricted' => [SMG_RESTRICTED, [1, 3]]
        ] as $what => list($perms, $locked)
    ) {
        smgSeed($pdo);
        $pdo->exec("INSERT INTO `$table` (`" . implode('`, `', SMG_TABLES[$table]) . '`) VALUES (3, 1)');
        smgAs($perms);
        $rows = smgSiteRows($class, $node);
        $got = [];
        foreach ($rows as $id => $row) {
            if (true === ($row['locked'] ?? null)) {
                $got[] = (int)$id;
            }
        }
        sort($got);
        $t->check("$slug list ($what): every site is listed", 3 === count($rows));
        $t->check("$slug list ($what): the locked sites [" . json_encode($got) . ']', $locked === $got);
        $t->check("$slug list ($what): the grant shows", 'associated' === ($rows[3]['association'] ?? ''));
        $t->check("$slug list ($what): no gate row", 0 === smgGateRows($pdo));
        // Not $id: smgPost() writes $GLOBALS['id'].
        foreach ([1, 2, 3] as $site) {
            // A save clears the permission cache, so set it for each post.
            smgAs($perms);
            list($status, $error) = smgPost($class, $node, $slug, 1, [], ['confirmadd' => '1', 'additems' => [$site]]);
            $t->check("$slug ($what), site $site: the post agrees [$status $error]", in_array($site, $locked, true) ? 403 === $status : 202 === $status);
        }
    }
    // The post also takes site.edit.
    foreach ([[SMG_RESTRICTED, true], [array_diff(SMG_RESTRICTED, ['site.edit']), false]] as list($perms, $shown)) {
        smgSeed($pdo);
        smgAs(array_values($perms));
        efdRequest($node, '', []);
        $page = new $class();
        ob_start();
        $page->$method();
        $html = ob_get_clean();
        foreach (['send', 'remove'] as $button) {
            $t->check("$slug-$button " . ($shown ? 'with' : 'without') . ' site.edit', $shown === smgShows($html, "$slug-$button"));
        }
    }
}

// No other list carries the key.
$lockUsers = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/*/*.php') as $file) {
    if (false !== strpos((string)file_get_contents($file), 'self::siteLockColumn()')) {
        $lockUsers[] = basename($file, '.php');
    }
}
$t->check('only the two site grants lists send the lock', ['RoleManagement', 'UserGroupManagement'] === $lockUsers);

// ---------------------------------------------------------------------------
// Adding an object to a site (G1). A restricted user may add a host, user,
// group or user group to a site only if they can already see it under the
// site visibility rule (SiteScope::filterInScope(): the object is in one of
// the caller's sites). Otherwise they could add a host from another site to
// their own and so gain reach over it. Refused (403) before any write, with
// a DENIED site.manage row.
//
// Fixture: user 1 is in sites 2 and 4 only (not the catch-all, which makes a
// user see everything). Object 8 is in site 2, so visible. Object 9 is in
// site 3 only, so not visible.
// ---------------------------------------------------------------------------
foreach (
    [
        'users' => ['site-user', 'siteUserMembers'],
        'hosts' => ['site-host', 'siteHostMembers'],
        'groups' => ['site-group', 'siteGroupMembers'],
        'user groups' => ['site-usergroup', 'siteUserGroupMembers']
    ] as $what => $spec
) {
    list($tab, $table) = $spec;
    $siteCol = SMG_TABLES[$table][0];
    $objCol = SMG_TABLES[$table][1];
    $seedAdd = function () use ($pdo, $table, $siteCol, $objCol) {
        smgSeed($pdo, true);
        $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES (4, 'efown2', '', NULL)");
        $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (4, 1)');
        $pdo->exec("INSERT INTO `$table` (`$siteCol`, `$objCol`) VALUES (2, 8), (3, 9)");
        \FOG\Auth\SiteScope::forgetCaches();
    };
    $add = function ($site, array $ids) use ($tab) {
        return smgPost(SmgSite::class, 'site', $tab, $site, [], ['confirmadd' => '1', 'additems' => $ids]);
    };

    $seedAdd();
    smgAs(SMG_RESTRICTED);
    $before = smgTables($pdo);
    list($status, $error) = $add(2, [9]);
    $t->check("add $what: a restricted user adding another site's object to their own site answers 403 [$status $error]", 403 === $status);
    $t->check("add $what: no row was written", $before === smgTables($pdo));
    $t->check("add $what: one denied site.manage row for site 2 [" . json_encode(smgDenied($pdo)) . ']', [['site.manage', 'denied', 2]] === smgDenied($pdo));

    $seedAdd();
    smgAs(SMG_RESTRICTED);
    $before = smgTables($pdo);
    list($status, $error) = $add(4, [8, 9]);
    $t->check("add $what: a list with a visible and a foreign object answers 403 [$status $error]", 403 === $status);
    $t->check("add $what: the list wrote neither", $before === smgTables($pdo));

    $seedAdd();
    smgAs(SMG_RESTRICTED);
    list($status, $error) = $add(4, [8]);
    $t->check("add $what: a restricted user adding an object they can see is allowed (202) [$status $error]", 202 === $status);
    $t->check("add $what: the object landed", $has([$table, 4, 8]));
    $t->check("add $what: an allowed add writes no gate row", 0 === smgGateRows($pdo));

    $seedAdd();
    smgAs(['*']);
    list($status, $error) = $add(2, [9]);
    $t->check("add $what: an unrestricted user may add any object (202) [$status $error]", 202 === $status);
    $t->check("add $what: the object landed for them", $has([$table, 2, 9]));
}

// ---------------------------------------------------------------------------
// The host import through the REAL router, on both prefixes (a php-cgi child
// per request, against a scratch database of its own). A restricted caller
// whose second row names a site they do not belong to is refused with 403
// before any row is applied: nothing is imported and one DENIED site.manage
// row is written. The refusal comes out in each prefix's own error body.
// ---------------------------------------------------------------------------
$rdb = wsafeSetup();
$rpdo = wsafePdo($rdb);
/**
 * Seeds the router database: the catch-all (1), efown (2, the caller is a
 * member), efother (3) and efzstranger (4), and no hosts, host rows or audit
 * rows. Site 4 sorts after efown, so a bulk edit over [2, 4] reaches the
 * caller's own site first.
 *
 * @param \PDO $rpdo the router database connection
 *
 * @return void
 */
function smgRouterSeed(\PDO $rpdo)
{
    $rpdo->exec('DELETE FROM `sites`');
    $rpdo->exec('DELETE FROM `siteUserMembers`');
    $rpdo->exec('DELETE FROM `hosts`');
    $rpdo->exec('DELETE FROM `hostMAC`');
    $rpdo->exec('DELETE FROM `siteHostMembers`');
    $rpdo->exec('DELETE FROM `auditLog`');
    $rpdo->exec('DELETE FROM `auditChange`');
    $rpdo->exec(
        "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES"
        . " (1, 'efcatch', '', 1), (2, 'efown', '', NULL), (3, 'efother', '', NULL),"
        . " (4, 'efzstranger', '', NULL)"
    );
    $rpdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
}
$importCsv = "name,primac,associations\n"
    . "efh1,aa:bb:cc:00:00:01,site:efown\n"
    . "efh2,aa:bb:cc:00:00:02,site:efother\n";
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    smgRouterSeed($rpdo);
    $r = wsafeRequest(
        __FILE__,
        $rdb,
        'POST',
        $prefix . '/host/import',
        $importCsv,
        ['SNAP_PERMS' => 'host.create,host.view,site.view', 'CONTENT_TYPE' => 'text/csv']
    );
    $body = json_decode($r['body'], true);
    $body = is_array($body) ? $body : [];
    $t->check("router $label: a restricted host import naming a stranger's site answers 403 [{$r['status']} {$r['body']}]", 403 === $r['status']);
    // What the wire sends, read from a real run: on both prefixes the problem
    // document with code auth.forbidden, which also carries the `error` and
    // `title` keys the import's 403 declares.
    $t->check("router $label: the body is the problem document with code auth.forbidden [" . ($body['code'] ?? '') . ']', 'auth.forbidden' === ($body['code'] ?? ''));
    $t->check(
        "router $label: the problem detail carries the refusal [" . ($body['detail'] ?? '') . ']',
        false !== strpos((string)($body['detail'] ?? ''), 'only the sites you belong to')
    );
    $t->check(
        "router $label: the body also carries the declared {error, title} [" . $r['body'] . ']',
        isset($body['error'], $body['title'])
        && false !== strpos((string)$body['error'], 'only the sites you belong to')
    );
    $hosts = (int)$rpdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn();
    $t->check("router $label: no host row was created [$hosts]", 0 === $hosts);
    $siteRows = (int)$rpdo->query('SELECT COUNT(*) FROM `siteHostMembers`')->fetchColumn();
    $t->check("router $label: no host site row was written [$siteRows]", 0 === $siteRows);
    $t->check("router $label: one DENIED site.manage row for site 3 [" . json_encode(smgDenied($rpdo)) . ']', [['site.manage', 'denied', 3]] === smgDenied($rpdo));
}

// ---------------------------------------------------------------------------
// A rename, or a description change, of a site that exists (#2748). A caller
// without full access may do it only for a site they belong to and never the
// catch-all: Site::save() calls assertCanManage() when `name` or `description`
// is dirty. Through the General tab post and through the router, PUT
// /fog/site/{id} and /fog/api/v1/site/{id}. A refusal changes nothing.
// ---------------------------------------------------------------------------
$siteNames = static function (\PDO $p) {
    return $p->query('SELECT `siteName`, `siteDesc` FROM `sites` ORDER BY `siteID`')->fetchAll(\PDO::FETCH_NUM);
};
$general = static function ($site, $name, $desc = '') {
    // The catch-all box is posted as it is stored, so the rename is the only change.
    return smgPost(SmgSite::class, 'site', 'site-general', $site, ['site' => $name, 'description' => $desc] + (1 === $site ? ['catchall' => ''] : []));
};

foreach (['name' => ['efrenamed', ''], 'description' => [null, 'efnewdesc']] as $what => $change) {
    list($newName, $newDesc) = $change;
    $name = static function ($site) use ($newName) {
        return $newName ?? ['efcatch', 'efown', 'efother'][$site - 1];
    };

    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    $before = $siteNames($pdo);
    list($status, $error) = $general(3, $name(3), $newDesc);
    $t->check("rename ($what), General tab: a restricted user on a stranger's site answers 403 [$status $error]", 403 === $status);
    $t->check("rename ($what), General tab: the stranger's site is unchanged", $before === $siteNames($pdo));
    $t->check("rename ($what), General tab: one denied site.manage row for site 3 [" . json_encode(smgDenied($pdo)) . ']', [['site.manage', 'denied', 3]] === smgDenied($pdo));

    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    $before = $siteNames($pdo);
    list($status, $error) = $general(1, $name(1), $newDesc);
    $t->check("rename ($what), General tab: a restricted user on the catch-all answers 403 [$status $error]", 403 === $status);
    $t->check("rename ($what), General tab: the catch-all is unchanged", $before === $siteNames($pdo));
    $t->check("rename ($what), General tab: one denied site.catchall row for site 1 [" . json_encode(smgDenied($pdo)) . ']', [['site.catchall', 'denied', 1]] === smgDenied($pdo));

    smgSeed($pdo);
    smgAs(SMG_RESTRICTED);
    list($status, $error) = $general(2, $name(2), $newDesc);
    $t->check("rename ($what), General tab: a restricted user on their own site is allowed (202) [$status $error]", 202 === $status);
    $t->check("rename ($what), General tab: their own site changed [" . json_encode($siteNames($pdo)[1]) . ']', [$name(2), $newDesc] === $siteNames($pdo)[1]);
    $t->check("rename ($what), General tab: an allowed change writes no site gate row", 0 === smgGateRows($pdo));

    foreach ([1, 3] as $site) {
        smgSeed($pdo);
        smgAs(['*']);
        list($status, $error) = $general($site, $name($site), $newDesc);
        $t->check("rename ($what), General tab: a full-access user on site $site is allowed (202) [$status $error]", 202 === $status);
        $t->check("rename ($what), General tab: site $site changed", [$name($site), $newDesc] === $siteNames($pdo)[$site - 1]);
        $t->check("rename ($what), General tab: no denied row for a full-access user on site $site", [] === smgDenied($pdo));
    }
}

// The router. A php-cgi child per request: a restricted caller holds only
// site.edit and is in site 2, not in the catch-all (1) or site 3.
$rrename = static function ($prefix, $method, $path, $body, $perms, $extraSql = null) use ($rdb, $rpdo) {
    smgRouterSeed($rpdo);
    // Rows added after the seed, which would otherwise delete them.
    if (null !== $extraSql) {
        $rpdo->exec($extraSql);
    }
    return wsafeRequest(
        __FILE__,
        $rdb,
        $method,
        $prefix . $path,
        $body,
        null === $perms ? [] : ['SNAP_PERMS' => $perms]
    );
};
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    $rename = '{"name":"efrenamed"}';
    $r = $rrename($prefix, 'PUT', '/site/3', $rename, 'site.edit');
    $t->check("router $label: a restricted PUT /site/3 renaming a stranger's site answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: the stranger's site keeps its name [" . json_encode($siteNames($rpdo)) . ']', 'efother' === $siteNames($rpdo)[2][0]);
    $t->check("router $label: one DENIED site.manage row for site 3 [" . json_encode(smgDenied($rpdo)) . ']', [['site.manage', 'denied', 3]] === smgDenied($rpdo));

    $r = $rrename($prefix, 'PUT', '/site/1', $rename, 'site.edit');
    $t->check("router $label: a restricted PUT /site/1 renaming the catch-all answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: the catch-all keeps its name [" . json_encode($siteNames($rpdo)) . ']', 'efcatch' === $siteNames($rpdo)[0][0]);
    $t->check("router $label: one DENIED site.catchall row for site 1 [" . json_encode(smgDenied($rpdo)) . ']', [['site.catchall', 'denied', 1]] === smgDenied($rpdo));

    $r = $rrename($prefix, 'PUT', '/site/2', $rename, 'site.edit');
    $t->check("router $label: a restricted PUT /site/2 renaming their own site succeeds [{$r['status']}]", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("router $label: their own site was renamed [" . json_encode($siteNames($rpdo)) . ']', 'efrenamed' === $siteNames($rpdo)[1][0]);

    foreach ([1, 3] as $site) {
        $r = $rrename($prefix, 'PUT', '/site/' . $site, $rename, null);
        $t->check("router $label: a full-access PUT /site/$site succeeds [{$r['status']}]", $r['status'] >= 200 && $r['status'] < 300);
        $t->check("router $label: site $site was renamed [" . json_encode($siteNames($rpdo)) . ']', 'efrenamed' === $siteNames($rpdo)[$site - 1][0]);
    }

    // A description change is gated the same way: PATCH /site/3 by a
    // restricted caller on a stranger's site.
    $r = $rrename($prefix, 'PATCH', '/site/3', '{"description":"efnewdesc"}', 'site.edit');
    $t->check("router $label: a restricted PATCH /site/3 changing a stranger's description answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: the stranger's description is unchanged [" . json_encode($siteNames($rpdo)) . ']', '' === $siteNames($rpdo)[2][1]);
    $t->check("router $label: one DENIED site.manage row for site 3 (description) [" . json_encode(smgDenied($rpdo)) . ']', [['site.manage', 'denied', 3]] === smgDenied($rpdo));

    // The bulk rename, PUT /site/join (the route has no PATCH): one refused
    // id refuses all of them, so the caller's own site is not renamed first.
    $r = $rrename($prefix, 'PUT', '/site/join', '{"ids":[2,4],"name":"efrenamed"}', 'site.edit');
    $t->check("router $label: a restricted PUT /site/join over [own, stranger] answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: PUT /site/join over [own, stranger]: neither site was renamed [" . json_encode($siteNames($rpdo)) . ']', 'efown' === $siteNames($rpdo)[1][0] && 'efzstranger' === $siteNames($rpdo)[3][0]);
    $t->check("router $label: PUT /site/join over [own, stranger]: one DENIED site.manage row for site 4 [" . json_encode(smgDenied($rpdo)) . ']', [['site.manage', 'denied', 4]] === smgDenied($rpdo));

    $r = $rrename($prefix, 'PUT', '/site/join', '{"ids":[2],"name":"efrenamed"}', 'site.edit');
    $t->check("router $label: a restricted PUT /site/join over their own site succeeds [{$r['status']}]", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("router $label: PUT /site/join over their own site: it was renamed [" . json_encode($siteNames($rpdo)) . ']', 'efrenamed' === $siteNames($rpdo)[1][0]);
    $t->check("router $label: PUT /site/join over their own site: no denied row [" . json_encode(smgDenied($rpdo)) . ']', [] === smgDenied($rpdo));

    // A description-only join: it cannot hit the unique-name 409, so the 403
    // is the pre-check's own.
    $r = $rrename($prefix, 'PUT', '/site/join', '{"ids":[2,4],"description":"efjoindesc"}', 'site.edit');
    $t->check("router $label: a restricted description-only PUT /site/join over [own, stranger] answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: description-only join over [own, stranger]: no description changed [" . json_encode($siteNames($rpdo)) . ']', '' === $siteNames($rpdo)[1][1] && '' === $siteNames($rpdo)[3][1]);
    $t->check("router $label: description-only join over [own, stranger]: one DENIED site.manage row for site 4 [" . json_encode(smgDenied($rpdo)) . ']', [['site.manage', 'denied', 4]] === smgDenied($rpdo));

    // "%" used to resolve through the LIKE to every site. A non-digit id is
    // refused with 400 now (#2843), before the join reads or writes a site,
    // so no denied row is written either. The resolved-id site.manage
    // pre-check is covered by the [own, stranger] cases above.
    $r = $rrename($prefix, 'PUT', '/site/join', '{"ids":"%","description":"efjoindesc"}', 'site.edit');
    $t->check("router $label: a restricted PUT /site/join with ids '%' answers 400 [{$r['status']}]", 400 === $r['status']);
    $descs = array_column($siteNames($rpdo), 1);
    $t->check("router $label: join with ids '%': no site's description changed [" . json_encode($descs) . ']', ['', '', '', ''] === $descs);
    $t->check("router $label: join with ids '%': no denied row was written [" . json_encode(smgDenied($rpdo)) . ']', [] === smgDenied($rpdo));

    // "2%" used to resolve through the LIKE to sites 2 (own) and 21 (a
    // stranger's, named to sort after efown). It is refused as a whole now.
    $r = $rrename(
        $prefix,
        'PUT',
        '/site/join',
        '{"ids":"2%","description":"efwild"}',
        'site.edit',
        "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES (21, 'efzzwild', '', NULL)"
    );
    $t->check("router $label: a restricted PUT /site/join with ids '2%' answers 400 [{$r['status']}]", 400 === $r['status']);
    // MariaDB 11.8 returns the id as a string, so cast it.
    $wild = array_map(static function ($row) {
        return [(int)$row[0], $row[1]];
    }, $rpdo->query('SELECT `siteID`, `siteDesc` FROM `sites` WHERE `siteID` IN (2, 21) ORDER BY `siteID`')->fetchAll(\PDO::FETCH_NUM));
    $t->check("router $label: join with ids '2%': neither site 2 nor site 21 changed [" . json_encode($wild) . ']', [[2, ''], [21, '']] === $wild);
    $t->check("router $label: join with ids '2%': no denied row was written [" . json_encode(smgDenied($rpdo)) . ']', [] === smgDenied($rpdo));

    // A nonexistent id resolves to nothing: only the own site is saved, and
    // nothing is refused.
    $r = $rrename($prefix, 'PUT', '/site/join', '{"ids":[2,999],"description":"efjoindesc"}', 'site.edit');
    $t->check("router $label: a restricted description-only PUT /site/join over [own, nonexistent] succeeds [{$r['status']}]", $r['status'] >= 200 && $r['status'] < 300);
    $t->check("router $label: join over [own, nonexistent]: the own site's description changed [" . json_encode($siteNames($rpdo)) . ']', 'efjoindesc' === $siteNames($rpdo)[1][1]);
    $t->check("router $label: join over [own, nonexistent]: no denied row [" . json_encode(smgDenied($rpdo)) . ']', [] === smgDenied($rpdo));
}

$t->finish();
