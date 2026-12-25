<?php
/**
 * A caller takes away only the access they hold (#3767).
 *
 * user.delete was enough to delete an administrator, and user.edit was
 * enough to take the administrator role off one. The rule sits in
 * Authorization::assertAdminRemainsAfterDelete(), which every top-level
 * delete by id passes: the REST delete, the pages (deletemass()), a model
 * destroy() and the links that User::save(), Role::save() and UserGroup::save() drop.
 *
 * A second administrator exists in every case, so the last-administrator
 * check never answers in place of this rule.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/account-removal-needs-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\Role;
use FOG\Items\RoleUserAssociation;
use FOG\Items\User;
use FOG\Items\UserGroup;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP account removal needs access db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// Roles: 1 full access, 2 what the caller holds. Group 1 gives role 1,
// group 3 gives role 2. The caller is user 1.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1,'admin'),(2,'viewer')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1,'*'),(2,'host.view')");
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1,'admins'),(3,'viewers')");
$reset = static function () use ($pdo) {
    foreach (['roleUserAssoc', 'roleUserGroupAssoc', 'userGroupMembers', 'auditLog', 'siteUserMembers', 'sites', 'siteRoleGrants'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DELETE FROM `users` WHERE `uId` >= 10');
    $pass = $pdo->quote(password_hash('old', PASSWORD_BCRYPT, ['cost' => 4]));
    $pdo->exec(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES '
        . "(10,'boss',$pass),(11,'peer',$pass),(12,'nobody',$pass),(13,'grouped',$pass),(14,'second-admin',$pass)"
    );
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (1,1,10),(2,2,11),(3,1,14),(4,1,1)');
    $pdo->exec('INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugGroupID`, `rugRoleID`) VALUES (1,1,1),(3,3,2)');
    $pdo->exec('INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (1,1,13),(3,3,11)');
};
$count = static function ($table, $where) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
};
$held = 'host.view,user.view,user.edit,user.delete,role.view,role.edit,role.delete,'
    . 'usergroup.view,usergroup.edit,usergroup.delete';

// --- the REST delete ---------------------------------------------------------
$cases = [
    // label, path, table, where, permissions, allowed, audit type
    ['an administrator', 'user/10', 'users', '`uId` = 10', $held, false, 'guard.account'],
    ['an administrator through a group', 'user/13', 'users', '`uId` = 13', $held, false, 'guard.account'],
    ['a user the caller covers', 'user/11', 'users', '`uId` = 11', $held, true, ''],
    ['a user with one permission more', 'user/11', 'users', '`uId` = 11', 'user.view,user.delete', false, 'guard.account'],
    ['a user with no role', 'user/12', 'users', '`uId` = 12', $held, true, ''],
    ['an administrator, by an administrator', 'user/10', 'users', '`uId` = 10', '*', true, ''],
    ['the admin role of a user', 'roleuserassociation/1', 'roleUserAssoc', '`ruaID` = 1', $held, false, 'guard.assign'],
    ['a role the caller covers', 'roleuserassociation/2', 'roleUserAssoc', '`ruaID` = 2', $held, true, ''],
    ['the admin role of a group', 'roleusergroupassociation/1', 'roleUserGroupAssoc', '`rugID` = 1', $held, false, 'guard.assign'],
    ['a role of a group, covered', 'roleusergroupassociation/3', 'roleUserGroupAssoc', '`rugID` = 3', $held, true, ''],
    ['a member of the admin group', 'usergroupmember/1', 'userGroupMembers', '`ugmID` = 1', $held, false, 'guard.assign'],
    ['a member of a covered group', 'usergroupmember/3', 'userGroupMembers', '`ugmID` = 3', $held, true, ''],
    ['the admin role, by an administrator', 'roleuserassociation/1', 'roleUserAssoc', '`ruaID` = 1', '*', true, ''],
];
foreach ($cases as list($label, $path, $table, $where, $perms, $allowed, $audit)) {
    $reset();
    $links = $count('roleUserAssoc', '1') + $count('userGroupMembers', '1');
    $r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/' . $path, '', ['SNAP_PERMS' => $perms]);
    $t->check(
        "DELETE $path, $label: " . ($allowed ? 'gone' : '403 and still there') . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
        ($allowed ? $r['status'] < 300 : 403 === $r['status']) && ($allowed ? 0 : 1) === $count($table, $where)
    );
    if (!$allowed) {
        $t->check("$label: the links are all there", $links === $count('roleUserAssoc', '1') + $count('userGroupMembers', '1'));
        $t->check("$label: one refusal in the audit log", 1 === $count('auditLog', "`alType` = '$audit'"));
    }
}

// --- an edit that moves a link away ------------------------------------------
foreach ([
    ['roleuserassociation/1', ['roleID' => 2], 'roleUserAssoc', '`ruaID` = 1 AND `ruaRoleID` = 1 AND `ruaUserID` = 10'],
    ['roleuserassociation/join', ['ids' => [1], 'roleID' => 2], 'roleUserAssoc', '`ruaID` = 1 AND `ruaRoleID` = 1'],
    ['roleusergroupassociation/1', ['roleID' => 2], 'roleUserGroupAssoc', '`rugID` = 1 AND `rugRoleID` = 1'],
    ['usergroupmember/1', ['usergroupID' => 3], 'userGroupMembers', '`ugmID` = 1 AND `ugmGroupID` = 1'],
] as list($path, $body, $table, $where)) {
    $reset();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/' . $path, json_encode($body), ['SNAP_PERMS' => $held]);
    $t->check("PUT $path takes no administrator access away, got " . $r['status'], 403 === $r['status'] && 1 === $count($table, $where));
    $t->check("PUT $path: one refusal in the audit log", 1 === $count('auditLog', "`alType` = 'guard.assign'"));
}

// --- a v2 member list that drops one. v2 takes only a token, over HTTPS -------
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?), (1, ?, ?, 1, NULL)')
    ->execute(['v2-narrow', hash('sha256', 'fog_v2_narrow'), '["role.*","usergroup.*","user.*","host.view"]', 'v2-full', hash('sha256', 'fog_v2_full')]);
foreach ([
    ['roles/1', ['userIds' => [1, 14]], 'roleUserAssoc', '`ruaID` = 1'],
    ['user-groups/1', ['userIds' => []], 'userGroupMembers', '`ugmID` = 1'],
    ['user-groups/1', ['roleIds' => []], 'roleUserGroupAssoc', '`rugID` = 1'],
] as list($path, $body, $table, $where)) {
    foreach (['fog_v2_narrow' => 403, 'fog_v2_full' => 200] as $token => $want) {
        $reset();
        $r = wsafeRequest(__FILE__, $db, 'PATCH', '/fog/api/v2/' . $path, json_encode($body), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTPS' => 'on'], false);
        $t->check(
            "PATCH v2 $path " . key($body) . ": $want, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
            (403 === $want ? 403 === $r['status'] && false !== strpos($r['body'], 'You cannot take ') : $r['status'] < 300)
            && (403 === $want ? 1 : 0) === $count($table, $where)
        );
    }
}

// --- a token with a scope list -----------------------------------------------
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)')
    ->execute(['narrow', hash('sha256', 'fog_removal_narrow'), '["user.*","role.*","host.view"]']);
foreach (['user/10' => 403, 'user/1' => 403, 'roleuserassociation/1' => 403, 'user/11' => 200] as $path => $want) {
    $reset();
    $r = wsafeRequest(
        __FILE__,
        $db,
        'DELETE',
        '/fog/api/v1/' . $path,
        '',
        ['HTTP_AUTHORIZATION' => 'Bearer fog_removal_narrow'],
        false
    );
    $t->check(
        "a narrow token of an administrator deletes $path: $want, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        403 === $want ? 403 === $r['status'] : $r['status'] < 300
    );
    if (403 === $want) {
        $t->check(
            "and the answer names the missing scope ($path)",
            false !== strpos((string)($r['headers']['www-authenticate'] ?? ''), 'insufficient_scope')
        );
    }
}

// --- the pages and the models ------------------------------------------------
FogTestHarness::boot('account-removal-needs-access');
$own = wsafePdo($db);
$own->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$own->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($own, $db);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$run = static function (callable $work) {
    try {
        // asValue(): a refused deletemass() throws, and does not end this run.
        Route::asValue($work);
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$pages = [
    // label, work, table, where
    ['the user list deletes', static function () {
        Route::deletemass('user', ['id' => [11, 10]]);
    }, 'users', '`uId` IN (10, 11)', 2],
    ['User::destroy()', static function () {
        (new User(10))->destroy();
    }, 'users', '`uId` = 10', 1],
    ['the role tab of the user page', static function () {
        (new User(10))->set('display', 'changed')->removeRole([1])->save();
    }, 'roleUserAssoc', '`ruaID` = 1', 1],
    ['the group tab of the user page', static function () {
        (new User(13))->removeGroup([1])->save();
    }, 'userGroupMembers', '`ugmID` = 1', 1],
    ['the user tab of the role page', static function () {
        (new Role(1))->removeUser([10])->save();
    }, 'roleUserAssoc', '`ruaID` = 1', 1],
    ['the role tab of the group page', static function () {
        (new UserGroup(1))->removeRole([1])->save();
    }, 'roleUserGroupAssoc', '`rugID` = 1', 1],
    ['the group tab of the role page', static function () {
        (new Role(1))->removeUserGroup([1])->save();
    }, 'roleUserGroupAssoc', '`rugID` = 1', 1],
    ['the member tab of the group page', static function () {
        (new UserGroup(1))->removeUser([13])->save();
    }, 'userGroupMembers', '`ugmID` = 1', 1],
    ['a link destroyed directly', static function () {
        // destroy() reports a refusal with false.
        if (!(new RoleUserAssociation(1))->destroy()) {
            throw new \Exception('refused', 403);
        }
    }, 'roleUserAssoc', '`ruaID` = 1', 1],
];
foreach ($pages as list($label, $work, $table, $where, $rows)) {
    $reset();
    $as($held);
    $code = $run($work);
    $t->check("$label: refused, got $code", 403 === $code && $rows === $count($table, $where));
    $t->check("$label: nothing else is written", 0 === $count('users', "`uDisplay` = 'changed'"));
    $as('*');
    $code = $run($work);
    $t->check("$label: an administrator may, got $code", 0 === $code && 0 === $count($table, $where));
}

$reset();
$as($held);
$t->check(
    'a role the caller covers comes off',
    0 === $run(static function () {
        (new User(11))->removeRole([2])->save();
    }) && 0 === $count('roleUserAssoc', '`ruaID` = 2')
);
// A caller drops their own role: they hold all it gives.
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (9, 2, 1)');
$t->check(
    'a caller drops their own role',
    0 === $run(static function () {
        (new User(1))->removeRole([2])->save();
    }) && 0 === $count('roleUserAssoc', '`ruaID` = 9')
);
// A directory sign-in takes roles away while another account is signed in.
$t->check(
    'a directory sign-in takes the admin role away',
    0 === $run(static function () {
        Authorization::asSignIn(static function () {
            (new User(10))->removeRole([1])->save();
        });
    }) && 0 === $count('roleUserAssoc', '`ruaID` = 1')
);

// A read that fails is not "gives nothing".
$reset();
$as($held);
$pdo->exec('RENAME TABLE `rolePermissions` TO `rolePermissionsAway`');
$code = $run(static function () {
    Route::deletemass('roleuserassociation', ['id' => [1]]);
});
$user = $run(static function () {
    Route::deletemass('user', ['id' => [10]]);
});
$pdo->exec('RENAME TABLE `rolePermissionsAway` TO `rolePermissions`');
$t->check("a role that cannot be read stays, got $code", 0 !== $code && 1 === $count('roleUserAssoc', '`ruaID` = 1'));
$t->check("an account whose access cannot be read stays, got $user", 0 !== $user && 1 === $count('users', '`uId` = 10'));

// The LDAP uninstall deletes its accounts last, so the page asks first.
$ask = new \ReflectionMethod(\FOG\Pages\PluginManagement::class, '_assertUsersRemovable');
$ask->setAccessible(true);
$pdo->exec("INSERT INTO `plugins` (`pID`, `pName`, `pState`, `pInstalled`) VALUES (77, 'ldap', 1, 1), (78, 'oidc', 1, 1)");
foreach ([
    ['an administrator from LDAP', 10, 77, $held, 403],
    ['the same, by an administrator', 10, 77, '*', 0],
    ['a covered LDAP account', 11, 77, $held, 0],
    ['another plugin', 10, 78, $held, 0],
] as list($label, $id, $plugin, $perms, $want)) {
    $reset();
    $as($perms);
    $pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` = $id");
    $code = $run(static function () use ($ask, $plugin) {
        $ask->invoke(null, [$plugin]);
    });
    $t->check("uninstall with $label: $want, got $code", $want === $code);
}
$pdo->exec('RENAME TABLE `users` TO `usersAway`');
$code = 'passed';
try {
    Route::asValue(static function () use ($ask) {
        $ask->invoke(null, [77]);
    });
} catch (\Exception $e) {
    $code = $e->getMessage();
}
$pdo->exec('RENAME TABLE `usersAway` TO `users`');
$t->check("uninstall when the accounts cannot be read: refused, got $code", false !== strpos($code, 'could not read'));

// Sites count, as for a password.
$reset();
$as($held);
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one'), (902, 'two')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1), (901, 11), (901, 12), (902, 12)');
$pdo->exec('INSERT INTO `siteRoleGrants` (`srgSiteID`, `srgRoleID`) VALUES (902, 2)');
SiteScope::forgetCaches();
$code = $run(static function () {
    Route::deletemass('user', ['id' => [12]]);
});
$t->check("a user of one site more stays, got $code", 403 === $code && 1 === $count('users', '`uId` = 12'));
$code = $run(static function () {
    (new User(11))->removeRole([2])->save();
});
$t->check("a role that gives another site stays, got $code", 403 === $code && 1 === $count('roleUserAssoc', '`ruaID` = 2'));

$t->finish();
