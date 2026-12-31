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
 * One post, and what it changed (efdRun() over the roles row).
 *
 * @param \PDO   $pdo      the connection
 * @param string $tab      the tab id
 * @param array  $post     the POST fields
 * @param bool   $siblings false skips the other-table checksum
 *
 * @return array [status, error, changed roles columns, changed other tables
 *               or null]
 */
function efoRun(\PDO $pdo, $tab, array $post, $siblings = true)
{
    return efdRun($pdo, 'roles', 'rID', function () use ($tab, $post) {
        return efoPost($tab, $post);
    }, $siblings);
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
$hostNames = ['host.create', 'host.delete', 'host.edit', 'host.task', 'host.view'];
$tabs = [
    'role-permission' => [
        'names' => ['allperm', 'permission[]'],
        'states' => [true => array_merge($hostNames, ['image.view']), false => []]
    ],
    'role-tasktype' => [
        // One hidden input for each allowed type, so none with no grant.
        'names' => ['tasktypeall', 'tasktype[]'],
        'emptyNames' => ['tasktypeall'],
        'states' => [true => ['tasktype.1'], false => []],
        // What Allow selected and Do not allow selected make of the list.
        'known' => ['tasktype[]' => ['tasktype.2']]
    ]
];
// One throwaway post first: the first request after the tables are made
// writes the hook event registry, and that is not an edit's doing. Both
// warm-up posts discard their result, so they skip the checksum ($siblings
// false).
efoSeed($pdo, ['host.*']);
efoRun($pdo, 'role-permission', efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission')))), false);
// Granting full access names a hook event for the first time as well (the
// registry row is written once, and is not the edit's doing).
efoSeed($pdo, ['host.*']);
$rowsFirst = efdElements(efdGeneralForm(efoTab('role-permission')));
efoRun($pdo, 'role-permission', efdChanged($rowsFirst, 0), false);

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
        $want = $perms ? $spec['names'] : ($spec['emptyNames'] ?? $spec['names']);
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

        // The other-table checksum (CHECKSUM TABLE over every table) is the
        // cost of this sweep. Every box of a name posts through the same
        // handler line, so ONE box of each name, in each state, gets the full
        // sibling diff; the rest assert the roles row (efdChangedColumns()) and
        // the rolePermissions rows (efoPerms()), which is where a box of that
        // name could write wrongly.
        $full = [];
        foreach ($rows as $i => $r) {
            $el = $r['el'];
            $what = "$state: changing {$r['name']}" . ($el->hasAttribute('value') ? ' (' . $el->getAttribute('value') . ')' : '');
            $t->check(
                "$what: the element opts out and declares nothing",
                $el->hasAttribute('data-fog-no-field') && !$el->hasAttribute('data-fog-field')
            );
            efoSeed($pdo, $perms);
            $isFull = !isset($full[$r['name']]);
            $full[$r['name']] = true;
            $run = efoRun($pdo, $tabId, efdChanged($rows, $i, $spec['known'] ?? []), $isFull);
            efdOptOutChecks($t, $what, 'Role', $r['name'], $map, $run, ['history']);
            if (!$isFull) {
                // The post wrote rolePermissions rows (the allowlist's table).
                $t->check("$what: the permission rows changed", efoPerms($pdo) !== $held);
            }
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
// efdStaleConflict() cannot run this case: it makes the other admin's change
// by writing a column of the edited row, and this conflict is a
// rolePermissions row (no column), posted with the array fixture efoPost()
// sets. So the result is built by hand and the shared efdConflictChecks()
// judges it: 409, the roles row unchanged, the tables written, the field
// named, the body not empty.
$r = [
    'status' => $status,
    'error' => $error,
    'body' => (string)$GLOBALS['efd_last_body'],
    'before' => $roleBefore,
    'after' => efdRow($pdo, 'roles', 'rID'),
    'written' => efdSiblingDiff($siblings, efdSiblings($pdo, 'roles'))
];
efdConflictChecks($t, ['label' => 'role-tasktype', 'conflictKey' => 'permissions'], $r);
$t->check('role-tasktype conflict: no RolePermission row changed [' . implode(',', efoPerms($pdo)) . ']', $permsBefore === efoPerms($pdo));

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

// An action may hold a dot (ADR 0067 D3): system.metrics.view is the action
// metrics.view of the node system. It is granted, kept and removed as any
// other, and a tab that does not touch the node leaves it as stored.
$post = static function (array $held, array $ticked) use ($pdo) {
    efoSeed($pdo, $held);
    $fields = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
    $fields['permission[]'] = $ticked;
    $fields['fog_base'] = json_encode(efdBaseline(EfoPage::class, 'role'));
    list($status, $error) = efoPost('role-permission', $fields);

    return $status . ' ' . $error . ' ' . implode(',', efoPerms($pdo));
};
foreach (
    [
        'it is granted' => [['host.view'], ['host.view', 'system.metrics.view'], 'host.view,system.metrics.view'],
        'it is removed' => [['host.view', 'system.metrics.view'], ['host.view'], 'host.view'],
        'it is kept when another node changes' => [
            ['host.view', 'system.metrics.view'], ['host.view', 'image.view', 'system.metrics.view'],
            'host.view,image.view,system.metrics.view'
        ],
        'an unknown action of three parts is dropped' => [['host.view'], ['host.view', 'system.other.view'], 'host.view'],
        'system.* without it stores the rest by name' => [
            ['system.*'], ['system.export', 'system.pki'], 'system.export,system.pki'
        ],
        'system.* is stored by name when another node changes' => [
            ['system.*'], ['image.view', 'system.export', 'system.metrics.view', 'system.pki'],
            'image.view,system.export,system.metrics.view,system.pki'
        ],
    ] as $what => list($held, $ticked, $want)
) {
    $got = $post($held, $ticked);
    $t->check("system.metrics.view: $what [$got]", '202  ' . $want === $got);
}

// ---------------------------------------------------------------------------
// #4215: a ticked permission is stored by its name, never as '<area>.*'.
// ---------------------------------------------------------------------------
// The form as rendered, for a role that holds a whole area as '<area>.*'.
$rendered = static function (array $held) use ($pdo) {
    efoSeed($pdo, $held);
    $fields = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
    $fields['fog_base'] = json_encode(efdBaseline(EfoPage::class, 'role'));
    list($status, $error) = efoPost('role-permission', $fields);

    return $status . ' ' . $error . ' ' . implode(',', efoPerms($pdo));
};
$hostList = implode(',', $hostNames);
foreach (
    [
        'host.* as rendered becomes its five names' => [['host.*'], $hostList],
        'every <area>.* does' => [['activity.*', 'host.*'], 'activity.view,' . $hostList],
        'tasktype.* stays' => [['host.*', 'tasktype.*'], $hostList . ',tasktype.*'],
        '* stays alone' => [['*'], '*'],
    ] as $what => list($held, $want)
) {
    $got = $rendered($held);
    $t->check("#4215: $what [$got]", '202  ' . $want === $got);
}

// An action that a later release adds is given to nobody who ticked boxes.
// User 2 holds role 1 and nothing else.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'role-holder', 'x')");
$laterAction = static function ($area) use ($pdo) {
    \FOG\Auth\Authorization::resetCache();
    $registry = \FOG\Auth\Authorization::registry();
    $registry[$area][] = 'later';
    FogTestHarness::setStatic('Authorization', '_registry', $registry);
    $pdo->exec('INSERT IGNORE INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 2)');
    $answer = [
        \FOG\Auth\Authorization::can("$area.view", 2),
        \FOG\Auth\Authorization::can("$area.later", 2)
    ];
    \FOG\Auth\Authorization::resetCache();

    return $answer;
};
foreach (['host' => $hostNames, 'activity' => ['activity.view']] as $area => $boxes) {
    $post([], $boxes);
    $t->check("#4215: a role with every $area box ticked does not get a later action", [true, false] === $laterAction($area));
    efoSeed($pdo, ["$area.*"]);
    $t->check("#4215: a role with a stored $area.* gets it", [true, true] === $laterAction($area));
    $rendered(["$area.*"]);
    $t->check("#4215: until the next Update on this tab", [true, false] === $laterAction($area));
}
// The action arrives between the page load and the Update: nobody ticked it.
efoSeed($pdo, ['host.*']);
$fields = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
$fields['fog_base'] = json_encode(efdBaseline(EfoPage::class, 'role'));
$registry = \FOG\Auth\Authorization::registry();
$registry['host'][] = 'later';
FogTestHarness::setStatic('Authorization', '_registry', $registry);
list($status, $error) = efoPost('role-permission', $fields);
$t->check(
    '#4215: an action added while the page was open is not given [' . implode(',', efoPerms($pdo)) . ']',
    202 === $status && $hostNames === efoPerms($pdo)
);

// The names of a held '<area>.*' are no new grant: a user with role.edit and
// no host permission saves the role. A new grant is still refused.
$asEditor = static function (array $held, array $ticked) use ($pdo) {
    efoSeed($pdo, $held);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['role.view', 'role.edit']]);
    $fields = ['permission[]' => $ticked, 'fog_base' => json_encode(efdBaseline(EfoPage::class, 'role'))];
    list($status) = efoPost('role-permission', $fields);

    return $status . ' ' . implode(',', efoPerms($pdo));
};
$got = $asEditor(['host.*'], $hostNames);
$t->check("#4215: a user with role.edit and no host permission saves a role with host.* [$got]", '202 ' . $hostList === $got);
$got = $asEditor(['host.*'], array_merge($hostNames, ['image.view']));
$t->check("a permission that this user does not hold is refused, and nothing is written [$got]", '403 host.*' === $got || '400 host.*' === $got);

// The Task Types and General tabs leave '<area>.*' as it is.
efoSeed($pdo, ['host.*', 'tasktype.1']);
list($status) = efoPost('role-tasktype', [
    'tasktype[]' => ['tasktype.1', 'tasktype.2'],
    'fog_base' => json_encode(efdBaseline(EfoPage::class, 'role'))
]);
$t->check(
    '#4215: the Task Types tab leaves host.* as stored [' . implode(',', efoPerms($pdo)) . ']',
    202 === $status && ['host.*', 'tasktype.1', 'tasktype.2'] === efoPerms($pdo)
);
efoSeed($pdo, ['host.*']);
list($status) = efoPost('role-general', ['role' => 'efrole2', 'description' => 'd', 'allowednetworks' => '']);
$t->check('#4215: so does the General tab', 202 === $status && ['host.*'] === efoPerms($pdo));

// A client that asks for '<area>.*' gets it. PUT /role refuses the list, so a
// REST client writes the rolepermission row; other code sets the role's list.
$applyEdit = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_applyEditFields');
$classVars = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_classVars');
if (PHP_VERSION_ID < 80100) {
    $applyEdit->setAccessible(true);
    $classVars->setAccessible(true);
}
efoSeed($pdo, ['host.view']);
$rowID = (int)$pdo->query('SELECT `rpID` FROM `rolePermissions` WHERE `rpRoleID` = 1')->fetchColumn();
$row = new \FOG\Items\RolePermission($rowID);
$applyEdit->invoke(null, $row, 'rolepermission', $classVars->invoke(null, 'RolePermission'), (object)['name' => 'host.*']);
$row->save();
$t->check('REST: a PUT of a rolepermission with host.* stores host.* [' . implode(',', efoPerms($pdo)) . ']', ['host.*'] === efoPerms($pdo));
efoSeed($pdo, ['host.view']);
$role = new \FOG\Items\Role(1);
$role->get('permissions');
$role->set('permissions', ['host.*'])->save();
$t->check('a role list that names host.* stores host.* [' . implode(',', efoPerms($pdo)) . ']', ['host.*'] === efoPerms($pdo));

// ---------------------------------------------------------------------------
// A permission with no box on the page stays: an area the registry does not
// have (a plugin that is off), or an action its area does not have.
// ---------------------------------------------------------------------------
foreach (
    [
        'an Update with no click keeps it' => [
            ['host.gone', 'host.view', 'location.*', 'location.view'], ['host.view'],
            'host.gone,host.view,location.*,location.view'
        ],
        'an Update of another area keeps it' => [
            ['host.view', 'location.view'], ['image.view'], 'image.view,location.view'
        ],
        'unticking every box keeps it' => [['host.*', 'location.view'], [], 'location.view'],
        'a posted name that the role does not hold is dropped' => [
            ['host.view'], ['host.view', 'location.view', 'host.gone', 'host.*', '*'], 'host.view'
        ],
    ] as $what => list($held, $ticked, $want)
) {
    $got = $post($held, $ticked);
    $t->check("no box: $what [$got]", '202  ' . $want === $got);
}
// The plugin comes on while the page is open: location.view has a box now,
// but this page never drew it. The form as rendered keeps it.
$pluginOn = static function (array $held, array $change = []) use ($pdo) {
    efoSeed($pdo, $held);
    $fields = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
    $fields['fog_base'] = json_encode(efdBaseline(EfoPage::class, 'role'));
    $registry = \FOG\Auth\Authorization::registry();
    $registry['location'] = ['view', 'edit'];
    FogTestHarness::setStatic('Authorization', '_registry', $registry);
    list($status, $error) = efoPost('role-permission', array_filter($change + $fields));

    return $status . ' ' . $error . ' ' . implode(',', efoPerms($pdo));
};
foreach (
    [
        'an Update with no click keeps it' => [['host.view', 'location.view'], [], 'host.view,location.view'],
        'so does an Update of another area' => [
            ['host.view', 'location.view'], ['permission[]' => ['image.view']], 'image.view,location.view'
        ],
        'a forged nobox[] adds nothing' => [
            ['host.view'], ['nobox[]' => ['*', 'user.*', 'user.edit', 'location.view', 'tasktype.*', 'tasktype.1']], 'host.view'
        ],
        'also when the posted baseline claims that the role holds them' => [
            ['host.view'],
            [
                'nobox[]' => ['*', 'user.*', 'user.edit', 'location.view'],
                'fog_base' => json_encode([
                    'node' => 'role', 'id' => 1,
                    'lists' => ['permissions' => ['*', 'user.*', 'user.edit', 'location.view', 'host.view']]
                ])
            ],
            'host.view'
        ],
        'location.* stays as its names' => [
            ['host.view', 'location.*'], [], 'host.view,location.edit,location.view'
        ],
        'also when no box is ticked' => [
            ['host.view', 'location.*'], ['permission[]' => []], 'location.edit,location.view'
        ],
        'a forged user.* adds nothing without a baseline' => [
            ['host.view'], ['nobox[]' => ['user.*'], 'fog_base' => ''], 'host.view'
        ],
        'nor with a forged baseline' => [
            ['host.view'],
            [
                'nobox[]' => ['user.*'],
                'fog_base' => json_encode([
                    'node' => 'role', 'id' => 1, 'lists' => ['permissions' => ['host.view', 'user.*']]
                ])
            ],
            'host.view'
        ],
        'the boxes that the page drew decide, whatever nobox[] says' => [
            ['host.*'], ['nobox[]' => ['host.*'], 'permission[]' => ['host.view']], 'host.view'
        ],
        'Administrator wins over nobox[]' => [['host.view', 'location.view'], ['allperm' => '1'], '*'],
    ] as $what => list($held, $change, $want)
) {
    $got = $pluginOn($held, $change);
    $t->check("no box, and the plugin comes on: $what [$got]", '202  ' . $want === $got);
}
// Two saves of pages drawn while the plugin was off. The first turns
// location.* into its names. The same page then posts the baseline that the
// first response moved, and a second page still posts the old one.
$revoke = "DELETE FROM `rolePermissions` WHERE `rpRoleID` = 1 AND `rpName` LIKE 'location.%'";
foreach (
    [
        'the same page' => [true, '', 'host.view,location.edit,location.view'],
        'a second page' => [false, '', 'host.view,location.edit,location.view'],
        'the same page, after another admin revoked location' => [true, $revoke, 'host.view'],
        'a second page, after another admin revoked location' => [false, $revoke, 'host.view'],
    ] as $what => list($moved, $between, $want)
) {
    efoSeed($pdo, ['host.view', 'location.*']);
    $fields = efdDefaults(efdElements(efdGeneralForm(efoTab('role-permission'))));
    $base = efdBaseline(EfoPage::class, 'role');
    $fields['fog_base'] = json_encode($base);
    $registry = \FOG\Auth\Authorization::registry();
    $registry['location'] = ['view', 'edit'];
    FogTestHarness::setStatic('Authorization', '_registry', $registry);
    list($first) = efoPost('role-permission', $fields);
    $mid = implode(',', efoPerms($pdo));
    if ($moved) {
        $body = (array)json_decode($GLOBALS['efd_last_body'], true);
        $base['lists'] = $body['base']['lists'] ?? [];
        $fields['fog_base'] = json_encode($base);
    }
    if ('' !== $between) {
        $pdo->exec($between);
    }
    // The first save dropped the cached registry: the plugin is still on.
    FogTestHarness::setStatic('Authorization', '_registry', $registry);
    list($second, $error) = efoPost('role-permission', $fields);
    $got = implode(',', efoPerms($pdo));
    $t->check(
        "no box, two saves: $what [$first $mid, $second $error $got]",
        202 === $first && 'host.view,location.edit,location.view' === $mid
        && 202 === $second && $want === $got
    );
}

// The save inserts before it deletes: a failed insert keeps the old rows.
efoSeed($pdo, ['host.view']);
$pdo->exec(
    "CREATE TRIGGER `efo_no_insert` BEFORE INSERT ON `rolePermissions` FOR EACH ROW SIGNAL SQLSTATE '45000'"
);
$threw = false;
try {
    $role = new \FOG\Items\Role(1);
    $role->get('permissions');
    $role->set('permissions', ['image.view'])->save();
} catch (\Exception $e) {
    $threw = true;
}
$pdo->exec('DROP TRIGGER `efo_no_insert`');
$t->check(
    'a failed insert is reported, and leaves the old rows [' . implode(',', efoPerms($pdo)) . ']',
    $threw && ['host.view'] === efoPerms($pdo)
);
// The unique key ignores case, so this insert updates the row it replaces.
efoSeed($pdo, ['Host.View']);
$role = new \FOG\Items\Role(1);
$role->get('permissions');
$role->set('permissions', ['host.view'])->save();
$t->check(
    'a name that changes only its case stays [' . implode(',', efoPerms($pdo)) . ']',
    ['host.view'] === efoPerms($pdo)
);
// The boxes that the Maintainer button ticks, posted as the browser does.
// role-permission-page.test.php pins the list itself.
efoSeed($pdo, []);
$ticked = [];
foreach (efdElements(efdGeneralForm(efoTab('role-permission'))) as $r) {
    if (in_array('maintainer', explode(' ', $r['el']->getAttribute('data-perm-fills')), true)) {
        $ticked[] = $r['el']->getAttribute('value');
    }
}
sort($ticked);
$got = $post([], $ticked);
$t->check(
    'the boxes of Maintainer are stored by name, and nothing else [' . $got . ']',
    39 === count($ticked) && in_array('biosprofile.edit', $ticked, true)
    && '202  ' . implode(',', $ticked) === $got
);
$t->check(
    'Maintainer stores no Delete, no Users, no Roles and no Create or Edit on Tasks',
    [] === preg_grep('/\.delete$|\*|^(user|usergroup|role|site|settings|system|apitoken)\.|^task\.(create|edit)$/', efoPerms($pdo))
);
// Administrator stores '*' alone, as before.
efoSeed($pdo, ['host.view', 'location.view']);
list($status) = efoPost('role-permission', [
    'allperm' => '1', 'fog_base' => json_encode(efdBaseline(EfoPage::class, 'role'))
]);
$t->check('no box: Administrator stores * alone', 202 === $status && ['*'] === efoPerms($pdo));

// The warning about System: Export shows only when the registry has it.
$note = 'System: Export downloads the whole database, with password hashes and tokens.';
$t->check('role-permission: the System: Export warning is shown', false !== strpos((string)efdGeneralForm(efoTab('role-permission'))->textContent, $note));
$registry = \FOG\Auth\Authorization::registry();
$registry['system'] = ['pki'];
FogTestHarness::setStatic('Authorization', '_registry', $registry);
$t->check('role-permission: no warning without system.export', false === strpos((string)efdGeneralForm(efoTab('role-permission'))->textContent, $note));
\FOG\Auth\Authorization::resetCache();

// #4504: the task types cannot be read during the save. The posted types then
// looked like removed ones, so the save cleared the grants and answered 202.
efoSeed($pdo, ['host.*', 'tasktype.1', 'tasktype.2']);
$post = ['tasktype[]' => ['tasktype.1'], 'fog_base' => json_encode(efdBaseline(EfoPage::class, 'role'))];
\FOG\Auth\Authorization::resetCache();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$pdo->exec('RENAME TABLE `taskTypes` TO `taskTypesAway`');
list($status, $error) = efoPost('role-tasktype', $post);
$pdo->exec('RENAME TABLE `taskTypesAway` TO `taskTypes`');
$t->check(
    "#4504: a save without the task types is refused, and the role keeps its grants [$status $error " . implode(',', efoPerms($pdo)) . ']',
    500 === $status && '' !== (string)$error && ['host.*', 'tasktype.1', 'tasktype.2'] === efoPerms($pdo)
);
// The next request is a new process.
\FOG\Auth\Authorization::resetCache();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
list($status) = efoPost('role-tasktype', $post);
$t->check(
    '#4504: the same save works when they can be read again [' . $status . ' ' . implode(',', efoPerms($pdo)) . ']',
    202 === $status && ['host.*', 'tasktype.1'] === efoPerms($pdo)
);

$t->finish();
