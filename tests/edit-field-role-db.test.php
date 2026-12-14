<?php
/**
 * Every tag on a role edit input names what the input writes (#2748 slice 4c).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time:
 *
 * - General: the form as rendered writes nothing; name, description and
 *   allowednetworks each write exactly their column; a stale baseline is
 *   refused with a 409 that writes nothing;
 * - Permissions and Task Types: every input opts out (RATCHET_OPTOUTS, Role).
 *   Each posts a change that writes RolePermission rows and no column of the
 *   roles row, which is what the allowlist says. The form as rendered writes
 *   nothing;
 * - these two tabs have no dirty column, so a stale column cannot refuse
 *   them. Role::save() raises its own EditConflict for the permission list
 *   (Items/Role.php, _permissionDelta). The test builds the real scenario:
 *   another admin grants tasktype.* after the page loads, while this tab
 *   unticks one id. 409, field `permissions`, no RolePermission row changed.
 *
 * The role handlers read no write before save() on the General, Permissions
 * and Task Types tabs (roleGeneralPost, rolePermissionPost, roleTaskTypePost
 * only set values). The Site tab's roleSitePost writes through each Site
 * before the Role is saved (FOGPagePost::assocPostInverse); that tab has no
 * input of this page's own and no column that could go stale (scorecard row
 * 30).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_role_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-role-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field role DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
// The Permissions and Task Types handlers read their lists with
// filter_input_array(), which answers null under the CLI.
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
$pdo = efdBoot('role');
$t = new FogChecks();

/**
 * The real role page, stubbed as EfdPageStub says.
 */
class EfoPage extends \FOG\Pages\RoleManagement
{
    use EfdPageStub;
}

/**
 * Seed role 1 (the edited role), role 2 (the administrator who keeps the
 * last-admin guards quiet, held by user 1) and two task types.
 *
 * @param \PDO  $pdo   the connection
 * @param array $perms the permission rows role 1 holds
 *
 * @return void
 */
function efoSeed(\PDO $pdo, array $perms)
{
    efdClear($pdo, ['roles', 'rolePermissions', 'roleUserAssoc', 'taskTypes']);
    $pdo->exec(
        "INSERT INTO `roles` (`rID`, `rName`, `rDesc`, `rAllowedNetworks`) VALUES"
        . " (1, 'efrole', 'original description', '10.0.0.0/24'),"
        . " (2, 'efadmin', 'the administrator', '')"
    );
    $pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)');
    $pdo->exec(
        "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'x'), (2, 'Capture', 'x')"
    );
    $q = $pdo->prepare('INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, ?)');
    foreach ($perms as $perm) {
        $q->execute([$perm]);
    }
    // The registry and the task type names are cached per request, and a
    // reset drops the signed-in user's grant cache too.
    \FOG\Auth\Authorization::resetCache();
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
}

/**
 * Role 1's permission rows, sorted.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function efoPerms(\PDO $pdo)
{
    return $pdo->query('SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = 1 ORDER BY `rpName`')
        ->fetchAll(\PDO::FETCH_COLUMN);
}

/**
 * The config of one tab, enough for efdGeneralForm().
 *
 * @param string $tab the tab id
 *
 * @return array
 */
function efoTab($tab)
{
    return ['class' => EfoPage::class, 'node' => 'role', 'tab' => $tab];
}

/**
 * One role edit POST, with its lists given to the array fixture as a browser
 * sends them.
 *
 * @param string $tab  the tab id
 * @param array  $post the POST fields, a list under a name that ends in []
 *
 * @return array [status, error]
 */
function efoPost($tab, array $post)
{
    $browser = efdBrowserPost($post);
    $GLOBALS['filter_input_array_fixture'] = array_filter($browser, 'is_array');
    return efdPost(EfoPage::class, 'role', $tab, $browser);
}

/**
 * One post, and what it changed.
 *
 * @param \PDO   $pdo  the connection
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return array [status, error, changed roles columns, changed other tables]
 */
function efoRun(\PDO $pdo, $tab, array $post)
{
    $before = efdRow($pdo, 'roles', 'rID');
    $siblings = efdSiblings($pdo, 'roles');
    list($status, $error) = efoPost($tab, $post);
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'roles', 'rID')),
        efdSiblingDiff($siblings, efdSiblings($pdo, 'roles'))
    ];
}

// ---------------------------------------------------------------------------
// General: three declared inputs.
// ---------------------------------------------------------------------------
$cfg = efoTab('role-general') + [
    'label' => 'role',
    'model' => 'Role',
    'optClass' => 'Role',
    'table' => 'roles',
    'idCol' => 'rID',
    'names' => ['role', 'description', 'allowednetworks'],
    'states' => [true],
    // The list is validated: a CIDR other than the stored one.
    'known' => ['allowednetworks' => '10.1.0.0/16'],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    'seed' => function (\PDO $pdo) {
        efoSeed($pdo, ['host.*']);
    }
];
efdGeneralChecks($t, $pdo, $cfg);

// A stale baseline on a General field: 409, nothing written. The form holds
// no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

// ---------------------------------------------------------------------------
// Permissions and Task Types: every input opts out, and writes RolePermission
// rows.
// ---------------------------------------------------------------------------
$map = efdKeys('Role');
$tabs = [
    'role-permission' => [
        'names' => ['allperm', 'permission[]'],
        'states' => [true => ['host.*', 'image.view'], false => []]
    ],
    'role-tasktype' => [
        'names' => ['tasktypeall', 'tasktype[]'],
        'states' => [true => ['tasktype.1'], false => []]
    ]
];
// One throwaway post first: the first request after the tables are made
// writes the hook event registry, and that is not an edit's doing.
efoSeed($pdo, ['host.*']);
efoRun($pdo, 'role-permission', efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission')))));
// Granting full access names a hook event for the first time as well (the
// registry row is written once, and is not the edit's doing).
efoSeed($pdo, ['host.*']);
$rowsFirst = efdElements(efdGeneralForm(efoTab('role-permission')));
efoRun($pdo, 'role-permission', efdChanged($rowsFirst, 0));

// Not $tab: efdRequest() writes the global $tab, which this loop would lose.
foreach ($tabs as $tabId => $spec) {
    foreach ($spec['states'] as $checked => $perms) {
        $state = "$tabId (" . ($checked ? 'granted' : 'nothing granted') . ')';
        efoSeed($pdo, $perms);
        $form = efdGeneralForm(efoTab($tabId));
        $t->check("$state: the page has the form", null !== $form);
        if (null === $form) {
            continue;
        }
        $rows = efdElements($form);
        $names = array_values(array_unique(array_column($rows, 'name')));
        sort($names);
        $want = $spec['names'];
        sort($want);
        $t->check("$state: the form posts exactly [" . implode(',', $want) . '] [' . implode(',', $names) . ']', $want === $names);

        list($status, $error, $changed, $sib) = efoRun($pdo, $tabId, efdDefaults($rows));
        $t->check(
            "$state: the form as rendered saves (202) and writes nothing"
            . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '') . ('' !== $error ? " [$status $error]" : ''),
            202 === $status && [] === $changed
        );
        $t->check(
            "$state: the form as rendered writes no other table but the audit row [" . implode(',', $sib) . ']',
            [] === array_diff($sib, ['history'])
        );
        $held = $perms;
        sort($held);
        $t->check("$state: the form as rendered leaves the rows as they were", efoPerms($pdo) === $held);

        foreach ($rows as $i => $r) {
            $el = $r['el'];
            $what = "$state: changing {$r['name']}" . ($el->hasAttribute('value') ? ' (' . $el->getAttribute('value') . ')' : '');
            $t->check(
                "$what: the element opts out and declares nothing",
                $el->hasAttribute('data-fog-no-field') && !$el->hasAttribute('data-fog-field')
            );
            efoSeed($pdo, $perms);
            list($status, $error, $changed, $sib) = efoRun($pdo, $tabId, efdChanged($rows, $i));
            efdOptOutChecks($t, $what, 'Role', $r['name'], $map, $status, $error, $changed, $sib, ['history']);
        }
    }
}

// ---------------------------------------------------------------------------
// The real conflict: Role::save() refuses "every type but this one".
//
// The page loads with tasktype.1 and tasktype.2 granted. Another admin then
// grants tasktype.* (every type, including types added later). This tab
// unticks tasktype.2. That list has no stored form, so Role::save() raises
// its own EditConflict for `permissions` and writes nothing.
// ---------------------------------------------------------------------------
efoSeed($pdo, ['tasktype.1', 'tasktype.2']);
$stale = efdBaseline(EfoPage::class, 'role');
$post = efdDefaults(efdElements(efdGeneralForm(efoTab('role-tasktype'))));
$post['tasktype[]'] = ['tasktype.1'];
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, 'tasktype.*')");
$post['fog_base'] = json_encode($stale);
$permsBefore = efoPerms($pdo);
$roleBefore = efdRow($pdo, 'roles', 'rID');
$siblings = efdSiblings($pdo, 'roles');
$GLOBALS['efd_last_body'] = '';
list($status, $error) = efoPost('role-tasktype', $post);
$body = (string)$GLOBALS['efd_last_body'];
$decoded = (array)json_decode($body, true);
$fields = array_column((array)($decoded['conflicts'] ?? []), 'field');
$written = efdSiblingDiff($siblings, efdSiblings($pdo, 'roles'));
$t->check("role-tasktype conflict: another admin's tasktype.* with one id unticked answers 409 [$status $error]", 409 === $status);
$t->check(
    'role-tasktype conflict: conflicts[] names the field permissions [' . implode(',', $fields) . ']',
    in_array('permissions', $fields, true)
);
$t->check('role-tasktype conflict: no RolePermission row changed [' . implode(',', efoPerms($pdo)) . ']', $permsBefore === efoPerms($pdo));
$t->check(
    'role-tasktype conflict: the roles row is as the other admin left it',
    [] === efdChangedColumns($roleBefore, efdRow($pdo, 'roles', 'rID'))
);
$t->check(
    'role-tasktype conflict: no table is written but the activity log and the failure hook event [' . implode(',', $written) . ']',
    [] === array_diff($written, ['history', 'hookEvents'])
);
$t->check('role-tasktype conflict: the body is not empty', '' !== $body);

// The Permissions tab cannot raise that conflict: it keeps the Task Types half
// of the list from its own baseline. It merges instead. Another admin grants
// host.delete after the page loads; this tab unticks image.view. Both
// changes land.
efoSeed($pdo, ['host.view', 'image.view']);
$stale = efdBaseline(EfoPage::class, 'role');
$post = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
$post['permission[]'] = ['host.view'];
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, 'host.delete')");
$post['fog_base'] = json_encode($stale);
list($status, $error) = efoPost('role-permission', $post);
$t->check("role-permission merge: another admin's grant and this tab's untick both land (202) [$status $error]", 202 === $status);
$t->check(
    'role-permission merge: host.delete (theirs) and host.view are held, image.view is gone [' . implode(',', efoPerms($pdo)) . ']',
    ['host.delete', 'host.view'] === efoPerms($pdo)
);

$t->finish();
