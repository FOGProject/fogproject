<?php
/**
 * A caller assigns a role, or adds a user to a user group, only when they are
 * in every site it grants.
 *
 * A role and a user group can grant a site (siteRoleGrants,
 * siteUserGroupGrants) beside permissions. tests/role-assign-needs-grant-db
 * holds the permission half of the same two checks. The REST half here drives
 * the real router; the model half drives what the association tabs call.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/role-assign-needs-site-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\Role;
use FOG\Items\RoleUserAssociation;
use FOG\Items\User;
use FOG\Items\UserGroup;
use FOG\Items\UserGroupMember;
use FOG\Managers\RoleUserAssociationManager;
use FOG\Managers\RoleUserGroupAssociationManager;
use FOG\Managers\UserGroupMemberManager;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP role assign needs site: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// Every role grants only host.view, which the caller holds. Role 1 grants no
// site, role 2 the caller's site A, role 3 site B, role 4 the catch-all.
// Group 1 grants nothing, 2 site A, 3 site B, 4 holds role 3.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1,'none'),(2,'a'),(3,'b'),(4,'all')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1,'host.view'),(2,'host.view'),(3,'host.view'),(4,'host.view')");
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1,'none'),(2,'a'),(3,'b'),(4,'viarole')");
$reset = static function () use ($pdo) {
    foreach (
        ['roleUserAssoc', 'roleUserGroupAssoc', 'userGroupMembers', 'auditLog', 'sites', 'siteUserMembers',
            'siteUserGroupMembers', 'siteRoleGrants', 'siteUserGroupGrants'] as $table
    ) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES (1,'all','',1),(2,'A','',NULL),(3,'B','',NULL)");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2,1),(2,2)');
    $pdo->exec('INSERT INTO `siteUserGroupMembers` (`sugmSiteID`, `sugmUserGroupID`) VALUES (2,1),(2,2),(2,3),(2,4)');
    $pdo->exec('INSERT INTO `siteRoleGrants` (`srgSiteID`, `srgRoleID`) VALUES (2,2),(3,3),(1,4)');
    $pdo->exec('INSERT INTO `siteUserGroupGrants` (`suggSiteID`, `suggGroupID`) VALUES (2,2),(3,3)');
    $pdo->exec('INSERT INTO `roleUserGroupAssoc` (`rugGroupID`, `rugRoleID`) VALUES (4,3)');
};
$count = static function ($table, $where) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
};
$held = 'host.view,role.view,role.create,role.edit,user.view,user.create,user.edit,'
    . 'usergroup.view,usergroup.create,usergroup.edit';
$call = static function ($method, $path, $body, $perms) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, '/fog/' . $path, json_encode($body), ['SNAP_PERMS' => $perms]);
};

// --- the REST routes ---------------------------------------------------------
$role = ['roleuserassociation', 'roleUserAssoc', '`ruaRoleID` = %d', 'roleID', ['userID' => 2]];
$group = ['usergroupmember', 'userGroupMembers', '`ugmGroupID` = %d', 'usergroupID', ['userID' => 2]];
$toGroup = ['roleusergroupassociation', 'roleUserGroupAssoc', '`rugGroupID` = 1 AND `rugRoleID` = %d', 'roleID', ['usergroupID' => 1]];
/** @var array<int, array<int, mixed>> $cases */
$cases = [
    // label, link, id, permissions, allowed, setup SQL
    ['a role that grants no site', $role, 1, $held, true, ''],
    ['a role that grants the caller\'s site', $role, 2, $held, true, ''],
    ['a role that grants another site', $role, 3, $held, false, ''],
    ['a role that grants the catch-all', $role, 4, $held, false, ''],
    ['the same role to a user group', $toGroup, 3, $held, false, ''],
    ['a group that grants no site', $group, 1, $held, true, ''],
    ['a group that grants the caller\'s site', $group, 2, $held, true, ''],
    ['a group that grants another site', $group, 3, $held, false, ''],
    ['a group whose role grants another site', $group, 4, $held, false, ''],
    ['another site, with full access', $role, 3, '*', true, ''],
    ['another site through a group, with full access', $group, 3, '*', true, ''],
    ['another site, by a member of the catch-all', $role, 3, $held, true,
        'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1,1)'],
    ['another site, by a member of both', $role, 3, $held, true,
        'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (3,1)'],
    ['a stale grant, on a server with no ordinary site', $role, 3, $held, true,
        'DELETE FROM `sites` WHERE `siteCatchAll` IS NULL'],
];
foreach ($cases as list($label, $link, $id, $perms, $allowed, $sql)) {
    list($class, $table, $where, $field, $body) = $link;
    $reset();
    if ('' !== $sql) {
        $pdo->exec($sql);
    }
    $r = $call('POST', $class, $body + [$field => $id], $perms);
    $stored = $r['status'] >= 200 && $r['status'] < 300;
    $made = $count($table, sprintf($where, $id));
    $refused = $count('auditLog', "`alType` = 'guard.assign' AND `alOutcome` = 'denied'");
    $t->check(
        "POST $class, $label: " . ($allowed ? 'stored' : '403, no row and one audit row') . ', got '
        . $r['status'] . ' ' . substr($r['body'], 0, 150),
        [$allowed, !$allowed, $allowed ? 1 : 0, $allowed ? 0 : 1]
        === [$stored, 403 === $r['status'], $made, $refused]
    );
}
$reset();
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (50, 1, 2)');
$r = $call('PUT', 'roleuserassociation/join', ['ids' => [50], 'roleID' => 3], $held);
$t->check(
    'the bulk edit is 403 and keeps its audit row, got ' . $r['status'],
    403 === $r['status'] && 1 === $count('roleUserAssoc', '`ruaID` = 50 AND `ruaRoleID` = 1')
    && 1 === $count('auditLog', "`alType` = 'guard.assign'")
);

// --- the page writes, in this process ----------------------------------------
FogTestHarness::boot('role-assign-needs-site-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($bound, $db);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $held)]);
$code = static function (callable $save) {
    SiteScope::forgetCaches();
    try {
        $save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$reset();
$got = $code(static function () {
    (new User(2))->addRole([3])->save();
});
$t->check("the Roles tab of a user is refused, got $got", 403 === $got && 0 === $count('roleUserAssoc', '1'));
$got = $code(static function () {
    (new User(2))->set('usergroups', [3])->save();
});
$t->check("the Groups tab of a user is refused, got $got", 403 === $got && 0 === $count('userGroupMembers', '1'));
$got = $code(static function () {
    (new User(2))->addRole([1, 2])->save();
});
$t->check("roles inside the caller's sites are stored, got $got", 0 === $got && 2 === $count('roleUserAssoc', '1'));

$join = static function () {
    (new UserGroupMember())->set('usergroupID', 3)->set('userID', 2)->save();
};
$assign = static function () {
    (new RoleUserAssociation())->set('roleID', 3)->set('userID', 2)->save();
};
$got = $code(static function () use ($assign, $join) {
    Authorization::asSignIn(static function () use ($assign, $join) {
        $assign();
        $join();
    });
});
$t->check("a directory sign-in is not limited, got $got", 0 === $got);
$reset();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$got = $code($assign) + $code($join);
$t->check("a run with no user is not limited, got $got", 0 === $got);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

// A read that fails refuses, whichever table it is.
foreach (['siteUserMembers' => $assign, 'siteUserGroupGrants' => $join, 'siteRoleGrants' => $assign] as $table => $save) {
    $written = $save === $join ? 'userGroupMembers' : 'roleUserAssoc';
    $reset();
    $pdo->exec("RENAME TABLE `$table` TO `hidden`");
    $got = $code($save);
    $pdo->exec("RENAME TABLE `hidden` TO `$table`");
    $t->check("an unreadable $table refuses, got $got", 0 !== $got && 0 === $count($written, '1'));
}

// The other writers of the same links: the managers' bulk insert, and the
// Users and Roles tabs of a role and of a user group. Role 3 and group 3
// grant site B, role 2 and group 2 the caller's site A.
$writers = [
    'RoleUserAssociationManager::insertBatch()' => ['roleUserAssoc', static function ($id) {
        (new RoleUserAssociationManager())->insertBatch(['roleID', 'userID'], [[$id, 2]]);
    }],
    'RoleUserGroupAssociationManager::insertBatch()' => ['roleUserGroupAssoc', static function ($id) {
        (new RoleUserGroupAssociationManager())->insertBatch(['roleID', 'usergroupID'], [[$id, 1]]);
    }],
    'UserGroupMemberManager::insertBatch()' => ['userGroupMembers', static function ($id) {
        (new UserGroupMemberManager())->insertBatch(['usergroupID', 'userID'], [[$id, 2]]);
    }],
    'Role::save() with a user' => ['roleUserAssoc', static function ($id) {
        (new Role($id))->set('name', 'renamed')->set('users', [2])->save();
    }],
    'Role::save() with a user group' => ['roleUserGroupAssoc', static function ($id) {
        (new Role($id))->set('name', 'renamed')->set('usergroups', [1])->save();
    }],
    'UserGroup::save() with a user' => ['userGroupMembers', static function ($id) {
        (new UserGroup($id))->set('name', 'renamed')->set('users', [2])->save();
    }],
    'UserGroup::save() with a role' => ['roleUserGroupAssoc', static function ($id) {
        (new UserGroup(1))->set('name', 'renamed')->set('roles', [$id])->save();
    }],
];
foreach ($writers as $label => list($table, $write)) {
    $reset();
    $pdo->exec('DELETE FROM `roleUserGroupAssoc`');
    $got = $code(static function () use ($write) {
        $write(3);
    });
    $t->check(
        "$label: another site is refused, got $got",
        403 === $got && 0 === $count($table, '1') && 1 === $count('auditLog', "`alType` = 'guard.assign'")
        // The check runs before the row itself is written.
        && 0 === $count('roles', "`rName` = 'renamed'") && 0 === $count('userGroups', "`ugName` = 'renamed'")
    );
    $got = $code(static function () use ($write) {
        $write(2);
    });
    $t->check("$label: the caller's own site is stored, got $got", 0 === $got && 1 === $count($table, '1'));
    $pdo->exec("UPDATE `roles` SET `rName` = CONCAT('r', `rID`)");
    $pdo->exec("UPDATE `userGroups` SET `ugName` = CONCAT('g', `ugID`)");
}

$t->finish();
