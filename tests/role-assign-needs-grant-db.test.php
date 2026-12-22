<?php
/**
 * A caller can assign a role only when they hold everything it grants.
 *
 * Authorization::assertCanGrant() guards the permissions of a role. Nothing
 * guarded who receives one: a caller with only user group permissions joined
 * a group, gave that group the administrator role, and had full access.
 *
 * A user gains a role in three ways, and each has a REST write and a page
 * write: a role on the user, a role on a user group, a user in a group. The
 * REST half builds the REAL router in a php-cgi child; the page half calls
 * the same model methods the association tabs call. Both use one scratch
 * database (tests/lib/api-write-safety-db.php).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/role-assign-needs-grant-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\Role;
use FOG\Items\RoleUserAssociation;
use FOG\Items\User;
use FOG\Items\UserGroup;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * A plugin that stores a role at sign-in, as the LDAP and OIDC plugins do:
 * from the login event, and from a public route.
 */
class RoleAtSignIn
{
    public static function grant()
    {
        (new RoleUserAssociation())->set('roleID', 1)->set('userID', 2)->save();
        echo 'granted';
    }
    public function listenerCount($event)
    {
        return 0;
    }
    public function processEvent($event, $arguments = [])
    {
        if ('USER_LOGGING_IN' === $event) {
            (new RoleUserAssociation())->set('roleID', 1)->set('userID', 2)->save();
            return;
        }
        if ('API_PLUGIN_ROUTES' === $event) {
            $arguments['routes'][] = [
                'name' => 'signInTest',
                'method' => 'GET',
                'path' => '/ext/signin/callback',
                'handler' => [self::class, 'grant'],
                'auth' => 'public'
            ];
        }
    }
}

/**
 * Called by apiRouteChild() before the request runs.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    if ('1' === (string)getenv('SNAP_SIGN_IN')) {
        FogTestHarness::setStatic('FOGBase', 'HookManager', new RoleAtSignIn());
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP role assign needs grant db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// Roles: 1 full access, 2 what the caller holds, 3 a node wildcard,
// 4 nothing, 5 a reserved name, which no user can hold and grants nothing.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1,'admin'),(2,'viewer'),(3,'hosts'),(4,'empty'),(5,'odd')");
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
    . "(1,'*'),(2,'host.view'),(3,'host.*'),(5,'unmapped.x')"
);
// Groups: 1 holds the admin role, 2 holds no role, 3 holds the viewer role.
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1,'admins'),(2,'plain'),(3,'viewers')");
$reset = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `roleUserAssoc`');
    $pdo->exec('DELETE FROM `roleUserGroupAssoc`');
    $pdo->exec('DELETE FROM `userGroupMembers`');
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec('INSERT INTO `roleUserGroupAssoc` (`rugGroupID`, `rugRoleID`) VALUES (1, 1), (3, 2)');
};
$count = static function ($table, $where) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
};

$held = 'host.view,role.view,role.create,role.edit,role.delete,user.view,user.create,user.edit,'
    . 'usergroup.view,usergroup.create,usergroup.edit,usergroup.delete';
$call = static function ($method, $path, $body, $perms) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        ['SNAP_PERMS' => $perms]
    );
};

// --- the REST routes ---------------------------------------------------------
$cases = [
    // label, class, body, table, where, permissions, allowed
    ['the admin role to a user', 'roleuserassociation', ['roleID' => 1, 'userID' => 1],
        'roleUserAssoc', '`ruaRoleID` = 1', $held, false],
    ['the admin role to a user group', 'roleusergroupassociation', ['roleID' => 1, 'usergroupID' => 2],
        'roleUserGroupAssoc', '`rugRoleID` = 1 AND `rugGroupID` = 2', $held, false],
    ['a user into a group with the admin role', 'usergroupmember', ['usergroupID' => 1, 'userID' => 1],
        'userGroupMembers', '`ugmGroupID` = 1', $held, false],
    ['a node wildcard the caller holds one action of', 'roleuserassociation', ['roleID' => 3, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 3', $held, false],
    ['a node wildcard the caller holds', 'roleuserassociation', ['roleID' => 3, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 3', $held . ',host.*', true],
    ['a role the caller covers', 'roleuserassociation', ['roleID' => 2, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 2', $held, true],
    ['a role with no permission', 'roleuserassociation', ['roleID' => 4, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 4', $held, true],
    ['a role with only a reserved name', 'roleuserassociation', ['roleID' => 5, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 5', $held, true],
    ['a user into a group with no role', 'usergroupmember', ['usergroupID' => 2, 'userID' => 2],
        'userGroupMembers', '`ugmGroupID` = 2', $held, true],
    ['a user into a group whose role the caller covers', 'usergroupmember', ['usergroupID' => 3, 'userID' => 2],
        'userGroupMembers', '`ugmGroupID` = 3', $held, true],
    ['the admin role, by an administrator', 'roleuserassociation', ['roleID' => 1, 'userID' => 2],
        'roleUserAssoc', '`ruaRoleID` = 1', '*', true],
];
foreach ($cases as list($label, $class, $body, $table, $where, $perms, $allowed)) {
    $reset();
    $r = $call('POST', $class, $body, $perms);
    $got = $r['status'] . ' ' . substr($r['body'], 0, 200);
    $t->check(
        "POST $label is " . ($allowed ? 'stored' : '403') . ", got $got",
        $allowed ? ($r['status'] >= 200 && $r['status'] < 300) : 403 === $r['status']
    );
    $t->check("$label: the row is " . ($allowed ? 'there' : 'absent'), ($allowed ? 1 : 0) === $count($table, $where));
    $t->check(
        "$label: " . ($allowed ? 'no refusal' : 'one refusal') . ' in the audit log',
        ($allowed ? 0 : 1) === $count('auditLog', "`alType` = 'guard.assign'")
    );
}
$reset();
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (50, 2, 1), (51, 1, 2)');
$r = $call('PUT', 'roleuserassociation/50', ['roleID' => 1], $held);
$t->check(
    'PUT cannot turn a held row into the admin role, got ' . $r['status'],
    403 === $r['status'] && 0 === $count('roleUserAssoc', '`ruaID` = 50 AND `ruaRoleID` = 1')
);

// The other two links, moved to the admin role or the admin group.
$pdo->exec('INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugGroupID`, `rugRoleID`) VALUES (60, 2, 2)');
$pdo->exec('INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (70, 2, 1)');
$r = $call('PUT', 'roleusergroupassociation/60', ['roleID' => 1], $held);
$t->check('PUT moves no group to the admin role, got ' . $r['status'], 403 === $r['status']);
$r = $call('PUT', 'usergroupmember/70', ['usergroupID' => 1], $held);
$t->check('PUT moves no user to the admin group, got ' . $r['status'], 403 === $r['status']);
$t->check(
    'and both rows are unchanged',
    1 === $count('roleUserGroupAssoc', '`rugID` = 60 AND `rugRoleID` = 2')
    && 1 === $count('userGroupMembers', '`ugmID` = 70 AND `ugmGroupID` = 2')
);
// A client that sends back the link it read grants nothing new.
$r = $call('PUT', 'roleuserassociation/51', ['name' => 'renamed', 'roleID' => 1, 'userID' => 2], $held);
$t->check(
    'PUT of an unchanged admin link is stored, got ' . $r['status'],
    200 === $r['status'] && 1 === $count('roleUserAssoc', "`ruaID` = 51 AND `ruaName` = 'renamed'")
);
// The bulk edit runs in a transaction. A rollback must not take the audit
// row of the refusal with it.
foreach (
    [
        ['roleuserassociation', ['ids' => [50], 'roleID' => 1]],
        ['roleusergroupassociation', ['ids' => [60], 'roleID' => 1]],
        ['usergroupmember', ['ids' => [70], 'usergroupID' => 1]],
    ] as list($class, $body)
) {
    $pdo->exec('DELETE FROM `auditLog`');
    $r = $call('PUT', $class . '/join', $body, $held);
    $t->check(
        "PUT $class/join is 403 with its audit row, got " . $r['status'],
        403 === $r['status'] && 1 === $count('auditLog', "`alType` = 'guard.assign'")
    );
}
// A token of an administrator assigns only what its scopes cover, and the
// answer names the missing scope (scorecard row 75).
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)');
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)'
)->execute(['narrow', hash('sha256', 'fog_assign_narrow'), '["role.*","host.view"]']);
foreach ([1 => 403, 2 => 201] as $role => $want) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/api/v1/roleuserassociation',
        json_encode(['roleID' => $role, 'userID' => 2]),
        ['HTTP_AUTHORIZATION' => 'Bearer fog_assign_narrow'],
        false
    );
    $json = json_decode($r['body'], true);
    $header = (string)($r['headers']['www-authenticate'] ?? '');
    $t->check("a narrow token assigns role $role: $want, got " . $r['status'] . ' ' . $header, $want === $r['status']);
    if (403 === $want) {
        $t->check('the v1 problem code is auth.forbidden', 'auth.forbidden' === ($json['code'] ?? ''));
        $t->check('the header names the missing scope', false !== strpos($header, 'insufficient_scope'));
    }
}
// v2 writes these links from the lists of its own objects, by token only.
$pdo->prepare('UPDATE `apiTokens` SET `atScopes` = ?')
    ->execute(['["user.*","usergroup.*","role.*","host.view"]']);
foreach ([
    ['roles/1', ['userIds' => [1, 2]], 'roleUserAssoc', '`ruaUserID` = 2'],
    ['user-groups/1', ['userIds' => [2]], 'userGroupMembers', '`ugmGroupID` = 1'],
    ['user-groups/2', ['roleIds' => [1]], 'roleUserGroupAssoc', '`rugGroupID` = 2'],
] as list($path, $body, $table, $where)) {
    $reset();
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)');
    $r = wsafeRequest(
        __FILE__,
        $db,
        'PATCH',
        '/fog/api/v2/' . $path,
        json_encode($body),
        ['HTTP_AUTHORIZATION' => 'Bearer fog_assign_narrow', 'HTTPS' => 'on'],
        false
    );
    $t->check(
        "v2 PATCH $path " . json_encode($body) . ' is refused, got ' . $r['status'] . ' ' . substr($r['body'], 0, 300),
        403 === $r['status'] && 0 === $count($table, $where) && 1 === $count('auditLog', "`alType` = 'guard.assign'")
    );
}

// The OIDC callback is a public route. The browser can still hold the session
// of another account, whose permissions say nothing about the new grant.
$reset();
$r = wsafeRequest(
    __FILE__,
    $db,
    'GET',
    '/fog/ext/signin/callback',
    '',
    ['SNAP_PERMS' => $held, 'SNAP_SESSION' => '1', 'SNAP_SIGN_IN' => '1'],
    false
);
$t->check(
    'a public sign-in route stores a role over another session, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    false !== strpos($r['body'], 'granted') && 1 === $count('roleUserAssoc', '`ruaRoleID` = 1')
);

// --- the page writes, in this process ----------------------------------------
FogTestHarness::boot('role-assign-needs-grant-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($bound, $db);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
/** The code a save is refused with, or 0. */
$code = static function (callable $save) {
    try {
        $save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};

$pages = [
    'the Roles tab of a user' => [function () {
        (new User(2))->set('display', 'changed')->addRole([1])->save();
    }, 'roleUserAssoc', '`ruaRoleID` = 1'],
    'the Groups tab of a user' => [function () {
        (new User(2))->set('display', 'changed')->set('usergroups', [1])->save();
    }, 'userGroupMembers', '`ugmGroupID` = 1'],
    'the Users tab of a role' => [function () {
        (new Role(1))->addUser([2])->save();
    }, 'roleUserAssoc', '`ruaRoleID` = 1'],
    'the User Groups tab of a role' => [function () {
        (new Role(1))->addUserGroup([2])->save();
    }, 'roleUserGroupAssoc', '`rugRoleID` = 1 AND `rugGroupID` = 2'],
    'the Roles tab of a user group' => [function () {
        (new UserGroup(2))->addRole([1])->save();
    }, 'roleUserGroupAssoc', '`rugRoleID` = 1 AND `rugGroupID` = 2'],
    'the Members tab of a user group' => [function () {
        (new UserGroup(1))->addUser([2])->save();
    }, 'userGroupMembers', '`ugmGroupID` = 1'],
    'a bulk insert' => [function () {
        (new \FOG\Managers\RoleUserAssociationManager())->insertBatch(['userID', 'roleID'], [[2, 2], [2, 1]]);
    }, 'roleUserAssoc', '`ruaRoleID` = 1'],
];
foreach ($pages as $label => list($save, $table, $where)) {
    $reset();
    $pdo->exec("UPDATE `users` SET `uDisplay` = 'before' WHERE `uId` = 2");
    $as($held);
    $got = $code($save);
    $t->check("$label refuses with 403, got $got", 403 === $got);
    $t->check("$label writes no link", 0 === $count($table, $where));
    $t->check("$label writes nothing else", 0 === $count('users', "`uDisplay` = 'changed'"));
    $as('*');
    $got = $code($save);
    $t->check("$label works for an administrator, got $got", 0 === $got && 1 === $count($table, $where));
}

// A refused create leaves no user behind.
$reset();
$as($held);
$got = $code(static function () {
    (new User())->set('name', 'half-made')->set('password', 'x')->addRole([1])->save();
});
$t->check("a new user with the admin role is refused, got $got", 403 === $got);
$t->check('and is not stored', 0 === $count('users', "`uName` = 'half-made'"));

// What must keep working for the same limited caller.
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (1, 2)');
$got = $code(static function () {
    (new User(2))->addRole([2])->save();
});
$t->check("a role is added beside one the caller lacks, got $got", 0 === $got && 1 === $count('roleUserAssoc', '`ruaRoleID` = 2'));
$got = $code(static function () {
    $user = new User(2);
    $user->set('roles', $user->get('roles'))->save();
});
$t->check("the same list saved again, got $got", 0 === $got && 2 === $count('roleUserAssoc', '`ruaUserID` = 2'));
$got = $code(static function () {
    (new User(2))->removeRole([1])->save();
});
$t->check("a removal, got $got", 0 === $got && 0 === $count('roleUserAssoc', '`ruaUserID` = 2 AND `ruaRoleID` = 1'));

// A directory sign-in stores its own grant, whoever holds the session.
$got = $code(static function () {
    Authorization::asSignIn(static function () {
        (new User(2))->addRole([1])->save();
    });
});
$t->check("a directory sign-in stores a role, got $got", 0 === $got && 1 === $count('roleUserAssoc', '`ruaUserID` = 2 AND `ruaRoleID` = 1'));
$reset();
$hooksProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
$hooksProp->setAccessible(true);
$hooks = $hooksProp->getValue();
$hooksProp->setValue(null, new RoleAtSignIn());
$got = $code(static function () {
    (new User())->passwordValidate('nobody-here', 'x');
});
$hooksProp->setValue(null, $hooks);
$t->check("the login event stores a role over another session, got $got", 1 === $count('roleUserAssoc', '`ruaRoleID` = 1'));
$reset();
try {
    Authorization::asSignIn(static function () {
        throw new \Exception('sign-in failed');
    });
} catch (\Exception $e) {
    // The check must be on again after a failed sign-in.
}
$assign = static function () {
    (new RoleUserAssociation())->set('roleID', 1)->set('userID', 2)->save();
};
$t->check('the check is on again after a sign-in that throws', 403 === $code($assign));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$t->check('with no signed-in user the check does not apply', 0 === $code($assign));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$pdo->exec('DROP TABLE `rolePermissions`');
$t->check('a read that fails refuses', 0 !== $code($assign));

$t->finish();
