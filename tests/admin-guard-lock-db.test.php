<?php
/**
 * Two concurrent deletes cannot both pass the last-administrator guard
 * (#3351), against a real scratch database.
 *
 * THE RISK. Route::deletemass() ran Authorization::assertAdminRemainsAfterDelete()
 * with no lock, and the DELETE ran later. Two requests that each delete the
 * role membership of one of the last two administrators both read the guard
 * before either DELETE landed. Both passed, and no account could administer
 * FOG. The guard and the DELETE now run under
 * GET_LOCK(CONCAT('fog_admin_guard_', MD5(DATABASE()))).
 *
 * Every request case builds the REAL router in a php-cgi child against a
 * real scratch database (tests/lib/api-write-safety-db.php). The race starts
 * two children behind a barrier so their requests overlap, and widens the
 * window between the guard and the DELETE with a slow DELETE
 * (SNAP_SLOW_SQL): without the lock both answer 200. With it, exactly one
 * does.
 *
 * One case runs deletemass() in this process inside an outer
 * PDODB::transaction(). The lock must stay held until the COMMIT: released
 * at the end of deletemass(), a second request could pass the guard before
 * this delete commits.
 *
 * #3719 adds the last administrator who can sign in to the web interface:
 * the delete of a role, a group, a permission or a membership may not take
 * them away, the page checks refuse with the same text, and a User::save()
 * that makes an account API-only or hands it to a directory takes the same
 * lock, so two saves cannot each count the other account. An edit of a
 * permission, role or membership row is judged like its delete, on the state
 * it leaves.
 *
 * #3747 adds the last administrator who can sign in without a directory: an
 * API-only account does not count as one, and that administrator cannot
 * become API-only. #3791 adds an account type that the password sign-in
 * refuses, with the same two rules.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: races two requests on a server-wide GET_LOCK and depends on a slowed DELETE overlapping the other request; CPU load from tests running beside it can spread the two requests apart.
 *
 * Usage: FOG_TEST_DSN=... php tests/admin-guard-lock-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP admin guard lock db: FOG_TEST_DSN not set\n";
    exit(0);
}

/**
 * Binds this process to the scratch database, signed in as an administrator.
 *
 * @param string $db the scratch database
 *
 * @return void
 */
function guardBoot($db)
{
    FogTestHarness::boot('admin-guard-lock-db');
    FogTestHarness::fakeDb();
    apiRouteBindRealDb($db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $caller = (new \FOG\Items\User())->set('id', 10)->set('name', 'u10');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $caller);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [10 => ['*']]);
}
/**
 * Runs one check of a page class. Answers the refusal text, or ''.
 *
 * @param string      $class  the page class
 * @param string      $method the check, private or public
 * @param object|null $obj    the object of the page
 * @param array       $args   the arguments of the check
 *
 * @return string
 */
function guardPage($class, $method, $obj, array $args = [])
{
    $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $prop = new \ReflectionProperty($class, 'obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $obj);
    $call = new \ReflectionMethod($class, $method);
    $call->setAccessible(true);
    try {
        $call->invokeArgs($page, $args);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
}
// A page's delete check answers with exit, so it runs in a child.
if (getenv('GUARD_PAGE')) {
    guardBoot((string)getenv('GUARD_DB'));
    if ('role' === getenv('GUARD_PAGE')) {
        guardPage(\FOG\Pages\RoleManagement::class, '_guardRoleRemoval', null, [[1]]);
    } else {
        guardPage(\FOG\Pages\UserGroupManagement::class, '_guardGroupRemoval', null, [[5]]);
    }
    echo 'allowed';
    exit(0);
}
// One save() as a page or a plugin does it, with no transaction.
if (getenv('GUARD_SAVE')) {
    guardBoot((string)getenv('GUARD_DB'));
    $model = 'FOG\\Items\\' . (getenv('GUARD_MODEL') ?: 'User');
    try {
        $saved = (new $model((int)getenv('GUARD_SAVE')))
            ->set((string)getenv('GUARD_KEY'), (string)getenv('GUARD_VALUE'))
            ->save();
        echo $saved ? "stored\n" : "failed\n";
    } catch (\Exception $e) {
        echo $e->getMessage() . "\n";
    }
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

/*
 * Two administrators, users 20 and 21. Role 1 holds '*'. User 20 holds it
 * through roleUserAssoc row 1, user 21 through row 2. The seed's API users
 * (1 and 2) hold no role, so they do not count.
 */
$reset = static function () use ($pdo) {
    foreach (['roleUserAssoc', 'rolePermissions', 'roles', 'userGroups', 'userGroupMembers', 'roleUserGroupAssoc'] as $table) {
        $pdo->exec('DELETE FROM `' . $table . '`');
    }
    $pdo->exec('DELETE FROM `users` WHERE `uId` IN (20, 21, 22)');
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'Administrator')");
    $pdo->exec("INSERT INTO `rolePermissions` (`rpID`, `rpRoleID`, `rpName`) VALUES (1, 1, '*')");
    foreach ([20 => 'admin20', 21 => 'admin21'] as $id => $name) {
        $pdo->exec(
            'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`, `uAPIOnly`) '
            . "VALUES ($id, '$name', 'x', '', '0')"
        );
    }
    $pdo->exec(
        'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) '
        . "VALUES (1, 'a', 1, 20), (2, 'b', 1, 21)"
    );
};
// The guard lock of this scratch database, as the server spells it. Every
// connection here is to the scratch database, so DATABASE() names it.
$lockName = (string)$pdo->query("SELECT CONCAT('fog_admin_guard_', MD5(DATABASE()))")->fetchColumn();
$t->check('the lock name carries the database', 'fog_admin_guard_' . md5($db) === $lockName);
$rows = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `roleUserAssoc`')->fetchColumn();
};

// One delete alone: one of two administrators' rows goes.
$reset();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check('one delete of one of two administrators\' rows answers 200, got ' . $r['status'], 200 === $r['status'] && 1 === $rows());
$t->check('the lock is free after the delete', '1' === (string)$pdo->query('SELECT IS_FREE_LOCK(' . $pdo->quote($lockName) . ')')->fetchColumn());

// The race: both rows at once, 5 rounds. Exactly one answers 200, and one
// administrator remains.
$slow = ['SNAP_SLOW_SQL' => '/^DELETE FROM .roleUserAssoc./', 'SNAP_SLOW_MS' => '500'];
$bad = [];
for ($round = 1; $round <= 5; $round++) {
    $reset();
    $res = wsafeConcurrent(
        __FILE__,
        $db,
        [
            ['DELETE', '/fog/roleuserassociation/1', '', []],
            ['DELETE', '/fog/roleuserassociation/2', '', []],
        ],
        $slow
    );
    $wins = count(
        array_filter(
            [$res[0]['status'], $res[1]['status']],
            function ($status) {
                return 200 === $status;
            }
        )
    );
    $loser = 200 === $res[0]['status'] ? $res[1] : $res[0];
    if (1 === $wins
        && 1 === $rows()
        && false !== strpos($loser['body'], 'This would leave no account able to administer FOG')
    ) {
        continue;
    }
    $bad[] = "round $round: " . implode('/', [$res[0]['status'], $res[1]['status']])
        . ' rows left ' . $rows() . ' loser ' . substr($loser['body'], 0, 160);
}
$t->check(
    'two concurrent deletes of the last two administrators\' rows: exactly one '
    . 'answers 200, the other is refused, one administrator remains (' . implode('; ', $bad) . ')',
    [] === $bad
);

// The lock held elsewhere for longer than the wait: the delete is refused
// (fail closed) with a 409 that says why, and nothing is deleted.
$reset();
$holder = wsafePdo($db);
$t->check(
    'the test holds the guard lock',
    '1' === (string)$holder->query('SELECT GET_LOCK(' . $holder->quote($lockName) . ', 30)')->fetchColumn()
);
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check(
    'a delete that cannot take the guard lock answers 409, got ' . $r['status'],
    409 === $r['status']
);
$t->check(
    'the 409 says another change is in progress, got ' . substr($r['body'], 0, 200),
    false !== strpos($r['body'], 'Another change to administrator access or to the sites is in progress')
);
$t->check('a delete that cannot take the guard lock deletes nothing', 2 === $rows());
$holder->query('SELECT RELEASE_LOCK(' . $holder->quote($lockName) . ')')->fetchColumn();
// The full wait was tested above. From here on, a request that finds the lock
// busy waits one second for it, not ten.
$short = ['SNAP_LOCK_WAIT' => '1'];
// Another database's guard lock does not block this one.
$other = 'fog_admin_guard_' . md5($db . '_other');
$holder->query('SELECT GET_LOCK(' . $holder->quote($other) . ', 30)')->fetchColumn();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check(
    'the guard lock of another database does not block the delete, got ' . $r['status'],
    200 === $r['status'] && 1 === $rows()
);
$holder->query('SELECT RELEASE_LOCK(' . $holder->quote($other) . ')')->fetchColumn();

/*
 * #3719: user 20 is the only administrator who can sign in. User 21 is
 * API-only and holds '*' through role 2. With $group, user 20 holds role 1
 * through user group 5 instead of directly.
 */
$plain = 'This would leave no account able to administer FOG';
$signIn = 'This would leave no account able to sign in and administer FOG';
$mixed = static function ($group = false) use ($reset, $pdo) {
    $reset();
    $pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 21');
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (2, 'Service')");
    $pdo->exec("INSERT INTO `rolePermissions` (`rpID`, `rpRoleID`, `rpName`) VALUES (2, 2, '*')");
    $pdo->exec('UPDATE `roleUserAssoc` SET `ruaRoleID` = 2 WHERE `ruaID` = 2');
    if ($group) {
        $pdo->exec('DELETE FROM `roleUserAssoc` WHERE `ruaID` = 1');
        $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (5, 'admins')");
        $pdo->exec('INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (1, 5, 20)');
        $pdo->exec('INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugGroupID`, `rugRoleID`) VALUES (1, 5, 1)');
    }
};
$deletes = [
    // class, id, table, id column, through a user group
    ['user', 20, 'users', 'uId', false],
    ['role', 1, 'roles', 'rID', false],
    ['rolepermission', 1, 'rolePermissions', 'rpID', false],
    ['roleuserassociation', 1, 'roleUserAssoc', 'ruaID', false],
    ['usergroup', 5, 'userGroups', 'ugID', true],
    ['usergroupmember', 1, 'userGroupMembers', 'ugmID', true],
    ['roleusergroupassociation', 1, 'roleUserGroupAssoc', 'rugID', true],
];
foreach ($deletes as list($class, $id, $table, $column, $group)) {
    $there = static function () use ($pdo, $table, $column, $id) {
        return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = $id")->fetchColumn();
    };
    $mixed($group);
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "/fog/$class/$id");
    $t->check(
        "DELETE $class of the only administrator who can sign in: refused, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        406 === $r['status'] && false !== strpos($r['body'], $signIn) && 1 === $there()
    );
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "/fog/api/v1/$class/$id");
    $t->check(
        "DELETE v1 $class of the only administrator who can sign in: 422, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        422 === $r['status'] && 1 === $there()
    );
    // No administrator can sign in now, so there is nothing to protect.
    $mixed($group);
    $pdo->exec('UPDATE `users` SET `uAPIOnly` = 1');
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "/fog/$class/$id");
    $t->check(
        "DELETE $class when no administrator can sign in now: allowed, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        200 === $r['status'] && 0 === $there()
    );
    // The other administrator is gone as well: the plain message comes first.
    $mixed($group);
    $pdo->exec('DELETE FROM `rolePermissions` WHERE `rpID` = 2');
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "/fog/$class/$id");
    $t->check(
        "DELETE $class of the last administrator: the plain message, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        $r['status'] >= 400 && false !== strpos($r['body'], $plain) && 1 === $there()
    );
}
// The local question is not asked here: this is how all administrators move
// to a directory on purpose.
$mixed();
$pdo->exec("UPDATE `users` SET `uAPIOnly` = 0, `uAuthSource` = 'ldap' WHERE `uId` = 21");
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check('the role of the last local administrator can go when a directory one stays, got ' . $r['status'], 200 === $r['status'] && 1 === $rows());

// The last administrator who signs in with a FOG password (#3747). User 20 is
// that one, user 21 is a directory administrator, user 22 is a local one who
// is API-only, so not a way in.
$break = 'This would leave no account able to administer FOG without its identity provider';
$apiLocal = static function () use ($reset, $pdo) {
    $reset();
    $pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` = 21");
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAPIOnly`, `uAuthSource`) VALUES (22, 'admin22', 'x', 1, '')");
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 22)');
};
$there = static function () use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `uId` = 20 AND `uAPIOnly` = 0 AND `uDisabled` = 0 AND `uAuthSource` = ''")->fetchColumn();
};
foreach ([
    'becomes API-only' => ['PUT', '/fog/user/20', '{"apionly":1}'],
    'becomes API-only in a bulk edit' => ['PUT', '/fog/user/join', '{"ids":[20],"apionly":1}'],
    'moves to a directory' => ['PUT', '/fog/user/20', '{"authsource":"ldap"}'],
    'is disabled' => ['PUT', '/fog/user/20', '{"disabled":1}'],
    'is deleted' => ['DELETE', '/fog/user/20', ''],
] as $label => list($method, $uri, $body)) {
    $apiLocal();
    $r = wsafeRequest(__FILE__, $db, $method, $uri, $body);
    $t->check(
        "the last local administrator who can sign in $label: refused, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $r['status'] >= 400 && false !== strpos($r['body'], $break) && 1 === $there()
    );
    $apiLocal();
    $pdo->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 22');
    $r = wsafeRequest(__FILE__, $db, $method, $uri, $body);
    $t->check("allowed when a second one can sign in: $label, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $r['status'] < 300 && 0 === $there());
}
// An account type that the password sign-in refuses locks the account out (#3791).
$typeOf = static function ($id = 20) use ($pdo) {
    return (int)$pdo->query("SELECT `uType` FROM `users` WHERE `uId` = $id")->fetchColumn();
};
foreach (['/fog/user/20' => '{"type":2}', '/fog/api/v1/user/20' => '{"type":2}', '/fog/user/join' => '{"ids":[20],"type":2}'] as $uri => $body) {
    // The other administrator is API-only, so nobody could sign in.
    $reset();
    $pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 21');
    $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body);
    $t->check("PUT $uri type 2 on the last administrator who can sign in: refused, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $r['status'] >= 400 && false !== strpos($r['body'], $signIn) && 0 === $typeOf());
    $apiLocal();
    $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body);
    $t->check("PUT $uri type 2 on the last local administrator: refused, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $r['status'] >= 400 && false !== strpos($r['body'], $break) && 0 === $typeOf());
    $reset();
    $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body);
    $t->check("PUT $uri type 2 with a second administrator is stored, got " . $r['status'], $r['status'] < 300 && 2 === $typeOf());
}
// The database rounds a fraction, so 1.6 would be stored as 2.
foreach (['1.6', '"1.6"', '-0.6', '99'] as $spelling) {
    $apiLocal();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"type":' . $spelling . '}');
    $t->check("PUT type $spelling on the last local administrator: refused, got " . $r['status'] . ' stored ' . $typeOf(), $r['status'] >= 400 && 0 === $typeOf());
}
$apiLocal();
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"type":1.4}');
$t->check('PUT type 1.4 is stored as 1, got ' . $r['status'] . ' stored ' . $typeOf(), 200 === $r['status'] && 1 === $typeOf());
// An administrator with such a type is not the one who remains.
$reset();
$pdo->exec('UPDATE `users` SET `uType` = 2 WHERE `uId` = 21');
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/user/20');
$t->check('DELETE user when the other administrator has type 2: refused, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $r['status'] >= 400 && 1 === $there());
// A type that signs in takes nothing away.
$apiLocal();
foreach (['{"type":1}' => 1, '{"type":0,"display":"x"}' => 0] as $body => $want) {
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body);
    $t->check("PUT $body on the last administrator is stored, got " . $r['status'], 200 === $r['status'] && $want === $typeOf());
}
// Neither does a type that is stored already.
$apiLocal();
$pdo->exec('UPDATE `users` SET `uType` = 2 WHERE `uId` = 20');
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"type":2,"display":"seen"}');
$t->check('PUT the stored type 2 again is stored, got ' . $r['status'], 200 === $r['status'] && 2 === $typeOf());
// The last one is disabled already. The API-only account is still no way in, so
// a change of another user is allowed and their own removal is refused.
foreach (['PUT' => '{"apionly":1}', 'DELETE' => ''] as $method => $body) {
    foreach ([20 => false, 23 => true] as $id => $allowed) {
        $apiLocal();
        $pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
        $pdo->exec("REPLACE INTO `users` (`uId`, `uName`, `uPass`) VALUES (23, 'person23', 'x')");
        $r = wsafeRequest(__FILE__, $db, $method, "/fog/user/$id", $body);
        $t->check(
            "the last local administrator is disabled: $method of user $id is " . ($allowed ? 'allowed' : 'refused') . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
            $allowed ? 200 === $r['status'] : $r['status'] >= 400 && false !== strpos($r['body'], $break)
        );
    }
}
$pdo->exec('DELETE FROM `users` WHERE `uId` = 23');
// Nothing left to protect: an install with only directory administrators.
$apiLocal();
$pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` = 20");
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"apionly":1}');
$t->check('an install with no such administrator is not refused, got ' . $r['status'], 200 === $r['status']);

// Two changes at once, each of which counts the other administrator.
$slow = ['SNAP_SLOW_SQL' => '/^(UPDATE .users. SET|DELETE FROM .roleUserAssoc.)/', 'SNAP_SLOW_MS' => '500'];
$left = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `roleUserAssoc` JOIN `users` ON `uId` = `ruaUserID` WHERE `uAPIOnly` = 0 AND `uAuthSource` = '' AND `uDisabled` = 0"
    )->fetchColumn();
};
$races = [
    'two saves that each make an administrator API-only' => [
        ['PUT', '/fog/user/20', '{"apionly":1}', []],
        ['PUT', '/fog/user/21', '{"apionly":1}', []],
    ],
    'two saves that each hand an administrator to a directory' => [
        ['PUT', '/fog/user/20', '{"authsource":"ldap"}', []],
        ['PUT', '/fog/user/21', '{"authsource":"ldap"}', []],
    ],
    'a save that makes one API-only and a delete of the role of the other' => [
        ['PUT', '/fog/user/20', '{"apionly":1}', []],
        ['DELETE', '/fog/roleuserassociation/2', '', []],
    ],
];
foreach ($races as $label => $requests) {
    $bad = [];
    for ($round = 1; $round <= 3; $round++) {
        $reset();
        $res = wsafeConcurrent(__FILE__, $db, $requests, $slow);
        $wins = ($res[0]['status'] < 300 ? 1 : 0) + ($res[1]['status'] < 300 ? 1 : 0);
        if (1 !== $wins || 1 !== $left()) {
            $bad[] = "round $round: " . $res[0]['status'] . '/' . $res[1]['status'] . ' left ' . $left()
                . ' ' . substr($res[0]['body'], 0, 120) . ' ' . substr($res[1]['body'], 0, 120);
        }
    }
    $t->check("$label: exactly one lands and one administrator remains (" . implode('; ', $bad) . ')', [] === $bad);
}

// The same two saves outside a transaction, as the user page and a sign-in
// plugin do them. The REST edit above has a transaction, whose locking reads
// make the two collide even without the named lock.
foreach (['apionly' => ['1', $signIn], 'authsource' => ['ldap', 'This would leave no account able to administer FOG without its identity provider']] as $key => list($value, $want)) {
    $reset();
    $one = 'GUARD_DB=' . escapeshellarg($db) . " GUARD_KEY=$key GUARD_VALUE=$value"
        . " SNAP_SLOW_SQL='/^UPDATE .users. SET/' SNAP_SLOW_MS=2000 GUARD_SAVE=%d "
        . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null';
    $out = (string)shell_exec(sprintf($one, 20) . ' & ' . sprintf($one, 21) . ' & wait');
    $t->check(
        "two User::save() at once that each set $key: one is stored, the other is refused, got $out left " . $left(),
        1 === substr_count($out, "stored\n") && false !== strpos($out, $want) && 1 === $left()
    );
}

// The lock is busy: a save that the guards judge is refused, and every
// other save does not ask for the lock.
$holder->query('SELECT GET_LOCK(' . $holder->quote($lockName) . ', 30)')->fetchColumn();
foreach (['{"apionly":1}' => false, '{"authsource":"ldap"}' => false, '{"apionly":0}' => true, '{"display":"x"}' => true] as $body => $allowed) {
    $reset();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body, $short);
    $t->check(
        "PUT user $body while the lock is busy: " . ($allowed ? 'stored' : '409 and unchanged') . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 160),
        $allowed ? $r['status'] < 300 : 409 === $r['status'] && 2 === $left()
    );
}
// The value that is stored already takes nothing away.
foreach (['uAPIOnly' => '{"apionly":1}', 'uAuthSource' => '{"authsource":"ldap"}'] as $column => $body) {
    $reset();
    $pdo->exec("UPDATE `users` SET `uAPIOnly` = 1, `uAuthSource` = 'ldap' WHERE `uId` = 20");
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body);
    $t->check(
        "PUT user $body with $column stored so already needs no lock, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        200 === $r['status']
    );
}
$holder->query('SELECT RELEASE_LOCK(' . $holder->quote($lockName) . ')')->fetchColumn();

// Every spelling that is a number and not zero is API-only: MySQL stores
// "01" as 1, so the guard must not read it as something else.
$flag = static function ($id = 20) use ($pdo) {
    return (string)$pdo->query("SELECT `uAPIOnly` FROM `users` WHERE `uId` = $id")->fetchColumn();
};
foreach (['"01"', '"1.0"', '" 1"', '"1 "', '"+1"', '"1e0"', '"001"', '"2"', '2', '-1', 'true'] as $spelling) {
    $body = '{"apionly":' . $spelling . '}';
    foreach (['/fog/user/20' => 406, '/fog/api/v1/user/20' => 422] as $uri => $status) {
        $mixed();
        $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body);
        $t->check(
            "PUT $uri $body of the only administrator who can sign in: $status and unchanged, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            $status === $r['status'] && false !== strpos($r['body'], $signIn) && '0' === $flag()
        );
    }
    $mixed();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/join', '{"ids":[20],"apionly":' . $spelling . '}');
    $t->check("a bulk edit with apionly $spelling is refused, got " . $r['status'], $r['status'] >= 400 && '0' === $flag());
    $reset();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body);
    $t->check("PUT $body with another administrator left stores 1, got " . $r['status'] . ' ' . $flag(), 200 === $r['status'] && '1' === $flag());
}
foreach (['0', '"0"', '"0.0"', '""', 'false', 'null'] as $spelling) {
    $mixed();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"apionly":' . $spelling . '}');
    $t->check("PUT apionly $spelling is allowed and stores 0, got " . $r['status'] . ' ' . $flag(), 200 === $r['status'] && '0' === $flag());
}
// A value that is not a flag is refused: it must not turn API-only off.
foreach (['"true"', '"yes"', '"on"', '"1abc"', '"0x1"', '[1]', '{"a":1}'] as $spelling) {
    foreach (['/fog/user/21', '/fog/api/v1/user/21'] as $uri) {
        $mixed();
        $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, '{"apionly":' . $spelling . '}');
        $t->check(
            "PUT $uri apionly $spelling of an API-only account is refused and unchanged, got " . $r['status'] . ' ' . $flag(21),
            $r['status'] >= 400 && $r['status'] < 500 && '1' === $flag(21)
        );
    }
    $r = wsafeRequest(__FILE__, $db, 'POST', '/fog/user', '{"name":"made","password":"Made-up-1234","apionly":' . $spelling . '}');
    $made = $pdo->query("SELECT COUNT(*) FROM `users` WHERE `uName` = 'made'")->fetchColumn();
    $t->check("POST user with apionly $spelling creates nothing, got " . $r['status'], $r['status'] >= 400 && $r['status'] < 500 && 0 === (int)$made);
}
// A row that holds 2 is API-only for the guard too.
$mixed();
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 2 WHERE `uId` = 21');
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check('an administrator whose stored flag is 2 cannot sign in, so the delete is refused, got ' . $r['status'], $r['status'] >= 400 && 2 === $rows());

/*
 * Disabled accounts (#3158 U5a). Two administrators who disable each other at
 * once each count the other one: over REST, and as a page saves.
 */
$bad = [];
for ($round = 1; $round <= 3; $round++) {
    $reset();
    $res = wsafeConcurrent(
        __FILE__,
        $db,
        [
            ['PUT', '/fog/user/20', '{"disabled":1}', []],
            ['PUT', '/fog/user/21', '{"disabled":1}', []],
        ],
        $slow
    );
    $wins = (200 === $res[0]['status'] ? 1 : 0) + (200 === $res[1]['status'] ? 1 : 0);
    if (1 !== $wins || 1 !== $left()) {
        $bad[] = "round $round: " . $res[0]['status'] . '/' . $res[1]['status'] . ' left ' . $left();
    }
}
$t->check('two requests at once that each disable an administrator: exactly one lands (' . implode('; ', $bad) . ')', [] === $bad);
$reset();
$one = 'GUARD_DB=' . escapeshellarg($db) . ' GUARD_KEY=disabled GUARD_VALUE=1'
    . " SNAP_SLOW_SQL='/^UPDATE .users. SET/' SNAP_SLOW_MS=2000 GUARD_SAVE=%d "
    . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null';
$out = (string)shell_exec(sprintf($one, 20) . ' & ' . sprintf($one, 21) . ' & wait');
$t->check(
    "two User::save() at once that each disable an administrator: one is stored, the other is refused, got $out left " . $left(),
    1 === substr_count($out, "stored\n") && false !== strpos($out, $plain) && 1 === $left()
);
// Only a real change to disabled takes the lock.
$off = static function ($id = 20) use ($pdo) {
    return (string)$pdo->query("SELECT `uDisabled` FROM `users` WHERE `uId` = $id")->fetchColumn();
};
$holder->query('SELECT GET_LOCK(' . $holder->quote($lockName) . ', 60)')->fetchColumn();
$reset();
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"disabled":1}', $short);
$t->check('a disable while the lock is busy: 409 and unchanged, got ' . $r['status'], 409 === $r['status'] && '0' === $off());
$pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
foreach (['{"disabled":1}', '{"disabled":1,"display":"x"}', '{"disabled":0}'] as $body) {
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body);
    $t->check("PUT user $body of a disabled account needs no lock, got " . $r['status'] . ' ' . substr($r['body'], 0, 160), 200 === $r['status']);
}
$holder->query('SELECT RELEASE_LOCK(' . $holder->quote($lockName) . ')')->fetchColumn();
// A disabled account that is saved again is not judged: here it is the last
// one that could sign in.
$mixed();
$pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"disabled":1,"display":"x"}');
$t->check('a re-save of a disabled account is stored, got ' . $r['status'] . ' ' . substr($r['body'], 0, 160), 200 === $r['status']);
// Every number that is not zero is disabled.
foreach (['1', '"1"', '"01"', '"1.0"', '" 1"', '"1 "', '"+1"', '"1e0"', '"0.5"', '2', '-1', 'true'] as $spelling) {
    $body = '{"disabled":' . $spelling . '}';
    foreach (['/fog/user/20' => 406, '/fog/api/v1/user/20' => 422] as $uri => $status) {
        $mixed();
        $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body);
        $t->check(
            "PUT $uri $body of the only administrator who can sign in: $status and unchanged, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            $status === $r['status'] && false !== strpos($r['body'], $signIn) && '0' === $off()
        );
    }
    $mixed();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/join', '{"ids":[20],"disabled":' . $spelling . '}');
    $t->check("a bulk edit with disabled $spelling is refused, got " . $r['status'], $r['status'] >= 400 && '0' === $off());
    $reset();
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', $body);
    $t->check("PUT $body with another administrator left stores 1, got " . $r['status'] . ' ' . $off(), 200 === $r['status'] && '1' === $off());
}
// The API skips a null, so it changes nothing.
foreach (['0' => '0', '"0"' => '0', '"0.0"' => '0', '""' => '0', 'false' => '0', 'null' => '1'] as $spelling => $want) {
    $reset();
    $pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/20', '{"disabled":' . $spelling . '}');
    $t->check("PUT disabled $spelling leaves $want, got " . $r['status'] . ' ' . $off(), 200 === $r['status'] && $want === $off());
}
// A value that is not a flag must not turn an account on.
foreach (['"true"', '"yes"', '"1abc"', '"0x1"', '[1]'] as $spelling) {
    foreach (['/fog/user/20', '/fog/api/v1/user/20'] as $uri) {
        $reset();
        $pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
        $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, '{"disabled":' . $spelling . '}');
        $t->check(
            "PUT $uri disabled $spelling is refused and unchanged, got " . $r['status'] . ' ' . $off(),
            $r['status'] >= 400 && $r['status'] < 500 && '1' === $off()
        );
    }
}
/*
 * The only administrator of one kind is disabled already. A change that has
 * nothing to do with them takes nothing away, so it is allowed. Their own
 * removal is still refused: they can be enabled again.
 */
$kinds = [
    'local' => ["`uAuthSource` = 'ldap'", 'This would leave no account able to administer FOG without its identity provider', '{"authsource":"ldap"}'],
    'interactive' => ['`uAPIOnly` = 1', $signIn, '{"apionly":1}'],
];
foreach ($kinds as $kind => list($other, $want, $edit)) {
    $seed = static function () use ($reset, $pdo, $other) {
        $reset();
        $pdo->exec("UPDATE `users` SET $other WHERE `uId` = 21");
        $pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 20');
        $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (22, 'person22', 'x')");
    };
    foreach (['DELETE' => '', 'PUT' => $edit] as $method => $body) {
        $seed();
        $r = wsafeRequest(__FILE__, $db, $method, '/fog/user/22', $body);
        $t->check(
            "the only $kind administrator is disabled: $method of another user is allowed, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            200 === $r['status']
        );
        $seed();
        $r = wsafeRequest(__FILE__, $db, $method, '/fog/user/20', $body);
        $t->check(
            "the only $kind administrator is disabled: $method of that account is refused, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            406 === $r['status'] && false !== strpos($r['body'], $want)
        );
    }
}

// A bulk edit judges each account after the one before it.
$reset();
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/join', '{"ids":[20,21],"apionly":1}');
$t->check('a bulk edit that makes both API-only is refused and writes neither, got ' . $r['status'], $r['status'] >= 400 && 2 === $left());

/*
 * An edit of a link row is judged like its delete. Over $mixed(): user 22
 * can sign in and holds nothing, role 3 grants nothing, user group 6 is
 * empty.
 */
$linked = static function ($group) use ($mixed, $pdo) {
    $mixed($group);
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (22, 'person22', 'x')");
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (3, 'Viewer')");
    $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (6, 'others')");
};
$row = static function ($table, $column, $id = 1) use ($pdo) {
    return $pdo->query("SELECT * FROM `$table` WHERE `$column` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$links = [
    // class, model, table, id column, through a group, an owner who does not
    // help, a value that does not help, an edit that keeps an administrator
    // with the SQL it needs first, and the column of the value
    ['rolepermission', 'RolePermission', 'rolePermissions', 'rpID', false, ['roleID' => 3], ['name' => 'host.view'],
        ['roleID' => 3], "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (3, 22)", 'rpName'],
    ['roleuserassociation', 'RoleUserAssociation', 'roleUserAssoc', 'ruaID', false, ['userID' => 21], ['roleID' => 3],
        ['userID' => 22], '', 'ruaRoleID'],
    ['roleusergroupassociation', 'RoleUserGroupAssociation', 'roleUserGroupAssoc', 'rugID', true, ['usergroupID' => 6], ['roleID' => 3],
        ['usergroupID' => 6], 'INSERT INTO `userGroupMembers` (`ugmGroupID`, `ugmUserID`) VALUES (6, 22)', 'rugRoleID'],
    ['usergroupmember', 'UserGroupMember', 'userGroupMembers', 'ugmID', true, ['userID' => 21], ['usergroupID' => 6],
        ['userID' => 22], '', 'ugmGroupID'],
];
foreach ($links as list($class, $model, $table, $column, $group, $owner, $value, $move, $before, $valueColumn)) {
    foreach ([$owner, $value] as $body) {
        $linked($group);
        $was = $row($table, $column);
        $json = json_encode($body);
        $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/1", $json);
        $t->check(
            "PUT $class $json of the only administrator who can sign in: 406 and unchanged, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            406 === $r['status'] && false !== strpos($r['body'], $signIn) && $was === $row($table, $column)
        );
        $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/api/v1/$class/1", $json);
        $t->check(
            "PUT v1 $class $json: 422 and unchanged, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
            422 === $r['status'] && $was === $row($table, $column)
        );
        $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/join", json_encode(['ids' => [1]] + $body));
        $t->check("a bulk edit of $class $json is refused, got " . $r['status'], $r['status'] >= 400 && $was === $row($table, $column));
    }
    // Nobody else at all: the plain message.
    $linked($group);
    $pdo->exec('DELETE FROM `rolePermissions` WHERE `rpID` = 2');
    $was = $row($table, $column);
    $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/1", json_encode($value));
    $t->check(
        "PUT $class of the last administrator: the plain message, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        $r['status'] >= 400 && false !== strpos($r['body'], $plain) && $was === $row($table, $column)
    );
    // Another person who can sign in becomes the administrator.
    $linked($group);
    if ('' !== $before) {
        $pdo->exec($before);
    }
    $was = $row($table, $column);
    $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/1", json_encode($move));
    $t->check(
        "PUT $class that moves the access to another person who can sign in: stored, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        200 === $r['status'] && $was !== $row($table, $column)
    );
    // The busy lock: only a changed grant asks for it.
    $linked($group);
    $was = $row($table, $column);
    $same = [(string)key($value) => $was[$valueColumn]];
    $holder->query('SELECT GET_LOCK(' . $holder->quote($lockName) . ', 60)')->fetchColumn();
    $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/1", json_encode($value), $short);
    $t->check(
        "PUT $class while the lock is busy: 409 and unchanged, got " . $r['status'] . ' ' . substr($r['body'], 0, 160),
        409 === $r['status'] && $was === $row($table, $column)
    );
    $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/$class/1", json_encode($same));
    $t->check("PUT $class with the stored value needs no lock, got " . $r['status'] . ' ' . substr($r['body'], 0, 160), 200 === $r['status']);
    $new = ['rolepermission' => ['roleID' => 3, 'name' => 'host.view'], 'roleuserassociation' => ['userID' => 22, 'roleID' => 3], 'roleusergroupassociation' => ['usergroupID' => 6, 'roleID' => 3], 'usergroupmember' => ['userID' => 22, 'usergroupID' => 5]];
    $r = wsafeRequest(__FILE__, $db, 'POST', "/fog/$class", json_encode($new[$class]));
    $t->check("POST $class needs no lock, got " . $r['status'] . ' ' . substr($r['body'], 0, 160), $r['status'] < 300);
    $holder->query('SELECT RELEASE_LOCK(' . $holder->quote($lockName) . ')')->fetchColumn();
}
// The new owner keeps what they hold: user 20 stays the administrator.
$linked(false);
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (3, 3, 22)");
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/roleuserassociation/3', '{"userID":20}');
$t->check('a role moved to the administrator does not take the roles they hold, got ' . $r['status'] . ' ' . substr($r['body'], 0, 160), 200 === $r['status']);
// Two edits at once, each of which counts the other administrator.
$editSlow = ['SNAP_SLOW_SQL' => '/^UPDATE .roleUserAssoc. SET/', 'SNAP_SLOW_MS' => '500'];
$admins = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `roleUserAssoc` WHERE `ruaRoleID` = 1')->fetchColumn();
};
$bad = [];
for ($round = 1; $round <= 3; $round++) {
    $reset();
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (3, 'Viewer')");
    $res = wsafeConcurrent(
        __FILE__,
        $db,
        [
            ['PUT', '/fog/roleuserassociation/1', '{"roleID":3}', []],
            ['PUT', '/fog/roleuserassociation/2', '{"roleID":3}', []],
        ],
        $editSlow
    );
    $wins = (200 === $res[0]['status'] ? 1 : 0) + (200 === $res[1]['status'] ? 1 : 0);
    if (1 !== $wins || 1 !== $admins()) {
        $bad[] = "round $round: " . $res[0]['status'] . '/' . $res[1]['status'] . ' left ' . $admins();
    }
}
$t->check('two edits at once of the last two administrators\' rows: exactly one lands (' . implode('; ', $bad) . ')', [] === $bad);
$reset();
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (3, 'Viewer')");
$one = 'GUARD_DB=' . escapeshellarg($db) . ' GUARD_MODEL=RoleUserAssociation GUARD_KEY=roleID GUARD_VALUE=3'
    . " SNAP_SLOW_SQL='/^UPDATE .roleUserAssoc. SET/' SNAP_SLOW_MS=2000 GUARD_SAVE=%d "
    . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null';
$out = (string)shell_exec(sprintf($one, 1) . ' & ' . sprintf($one, 2) . ' & wait');
$t->check(
    "two save() at once outside a transaction: one is stored, the other is refused, got $out left " . $admins(),
    1 === substr_count($out, "stored\n") && false !== strpos($out, $plain) && 1 === $admins()
);

// The delete checks of the two pages.
foreach (['role' => false, 'usergroup' => true] as $page => $group) {
    foreach ([$signIn, $plain] as $want) {
        $mixed($group);
        if ($plain === $want) {
            $pdo->exec('DELETE FROM `rolePermissions` WHERE `rpID` = 2');
        }
        $out = (string)shell_exec(
            'GUARD_PAGE=' . $page . ' GUARD_DB=' . escapeshellarg($db) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null'
        );
        $t->check(
            "the $page page delete check refuses with the text of the guard, got " . substr($out, 0, 160),
            false !== strpos($out, '"error":"' . $want . '."') && false !== strpos($out, '"title":"Delete Fail"')
        );
    }
}

// deletemass() inside an outer transaction, in this process. The lock is
// still held when deletemass() returns, and is free after the COMMIT.
$reset();
// Quiet first: the request cases above already loaded init.php's constants.
error_reporting(E_ERROR | E_PARSE);
guardBoot($db);
$usedBy = static function () use ($holder, $lockName) {
    return $holder->query('SELECT IS_USED_LOCK(' . $holder->quote($lockName) . ')')->fetchColumn();
};
$during = 'not run';
$error = '';
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(
        function () use ($usedBy, &$during) {
            Route::asValue(
                function () {
                    Route::deletemass('roleuserassociation', ['id' => [1]]);
                }
            );
            $during = $usedBy();
        }
    );
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
$after = $usedBy();
$t->check(
    "deletemass() in a transaction: the delete succeeds, got '$error'",
    '' === $error && 1 === $rows()
);
$t->check(
    'deletemass() in a transaction: the lock is still held after deletemass() returns, got '
    . var_export($during, true),
    null !== $during && 'not run' !== $during
);
$t->check(
    'deletemass() in a transaction: the lock is free after the COMMIT, got ' . var_export($after, true),
    null === $after
);

// The guard reads the latest committed rows inside a transaction. A first
// read fixes the transaction's snapshot (REPEATABLE READ). Another
// connection then removes the other administrator's role row and commits.
// A guard that read the old snapshot would still count that administrator
// and let the last one go.
$reset();
$snapError = '';
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(
        function () use ($holder) {
            FogTestHarness::getStatic('FOGBase', 'DB')
                ->query('SELECT `uId` FROM `users` WHERE `uId` = 20')
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
            $holder->exec('DELETE FROM `roleUserAssoc` WHERE `ruaID` = 2');
            Route::asValue(
                function () {
                    Route::deletemass('roleuserassociation', ['id' => [1]]);
                }
            );
        }
    );
} catch (\Throwable $e) {
    $snapError = $e->getMessage();
}
$t->check(
    "deletemass() in a transaction after another connection removed the other administrator: refused, got '"
    . substr($snapError, 0, 160) . "'",
    false !== strpos($snapError, 'This would leave no account able to administer FOG')
);
$t->check(
    'the last administrator\'s row is still there',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `roleUserAssoc` WHERE `ruaID` = 1')->fetchColumn()
);

// The delete's own id read sees the latest rows too. The snapshot holds
// rows 1 and 2. Another connection then gives a third user the role and
// commits. A delete by role must judge all three rows: with a stale id read
// it judged rows 1 and 2, counted the third user as the one left, and then
// its DELETE removed all three.
$reset();
$filterError = '';
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(
        function () use ($holder) {
            FogTestHarness::getStatic('FOGBase', 'DB')
                ->query('SELECT `ruaID` FROM `roleUserAssoc`')
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
            $holder->exec(
                'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`, `uAPIOnly`) '
                . "VALUES (22, 'admin22', 'x', '', '0')"
            );
            $holder->exec(
                'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) '
                . "VALUES (3, 'c', 1, 22)"
            );
            Route::asValue(
                function () {
                    Route::deletemass('roleuserassociation', ['roleID' => [1]]);
                }
            );
        }
    );
} catch (\Throwable $e) {
    $filterError = $e->getMessage();
}
// MariaDB 11.6+ (innodb_snapshot_isolation) refuses the locking read of a
// row changed after the snapshot with error 1020 before the guard decides;
// the delete is refused either way. MySQL and older MariaDB reach the guard,
// so there a database error means the locking read itself is broken.
$isMaria = false !== stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(), 'mariadb');
$t->check(
    "a delete by role after another connection added an administrator: refused, got '"
    . substr($filterError, 0, 160) . "'",
    false !== strpos($filterError, 'This would leave no account able to administer FOG')
    || ($isMaria && false !== strpos($filterError, 'General error: 1020 '))
);
$t->check(
    'every administrator row is still there',
    3 === $rows()
);
$pdo->exec('DELETE FROM `roleUserAssoc` WHERE `ruaID` = 3');
$pdo->exec('DELETE FROM `users` WHERE `uId` = 22');

// A User::save() in a transaction holds the lock until the COMMIT too.
$reset();
$during = 'not run';
FogTestHarness::getStatic('FOGBase', 'DB')->transaction(
    function () use ($usedBy, &$during) {
        (new \FOG\Items\User(20))->set('apionly', 1)->save();
        $during = $usedBy();
    }
);
$t->check(
    'User::save() in a transaction: the lock is held until the COMMIT, got ' . var_export($during, true),
    null !== $during && 'not run' !== $during && null === $usedBy() && 1 === $left()
);
// A write that the database refuses releases the lock.
$reset();
$pdo->exec("CREATE TRIGGER `guard_no_write` BEFORE UPDATE ON `users` FOR EACH ROW SIGNAL SQLSTATE '45000'");
$saved = true;
try {
    $saved = (new \FOG\Items\User(20))->set('apionly', 1)->save();
} catch (\Exception $e) {
    $saved = false;
}
$pdo->exec('DROP TRIGGER `guard_no_write`');
$t->check('a failed User::save() releases the lock', false === $saved && null === $usedBy());

/*
 * A save that did not load its row writes every column, so it is judged by
 * the row it lands on: the id it was built with, or the account that holds
 * the name (users.uName is unique).
 */
$local = 'This would leave no account able to administer FOG without its identity provider';
$directory = static function () use ($reset, $pdo) {
    $reset();
    $pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` = 21");
};
$unloaded = [
    'a new User with a taken name' => function ($key, $value) {
        return (new \FOG\Items\User())->set('name', 'admin20')->set('password', 'x')->set($key, $value);
    },
    'a new User with a taken name in spaces and capitals' => function ($key, $value) {
        return (new \FOG\Items\User())->set('name', ' Admin20 ')->set('password', 'x')->set($key, $value);
    },
    'a User built from an array' => function ($key, $value) {
        return new \FOG\Items\User(['id' => 20, 'name' => 'admin20', 'password' => 'x', $key => $value]);
    },
];
foreach ($unloaded as $label => $make) {
    foreach ([['apionly', 1, $mixed, $signIn], ['apionly', '01', $mixed, $signIn], ['disabled', 1, $mixed, $signIn], ['disabled', '01', $mixed, $signIn], ['authsource', 'ldap', $directory, $local]] as list($key, $value, $seed, $want)) {
        $seed();
        $was = $row('users', 'uId', 20);
        $got = '';
        try {
            $got = $make($key, $value)->save() ? 'stored' : 'failed';
        } catch (\Exception $e) {
            $got = $e->getMessage();
        }
        $t->check(
            "$label and $key " . json_encode($value) . " is refused, got '$got'",
            $want . '.' === $got && $was === $row('users', 'uId', 20) && null === $usedBy()
        );
    }
}
$reset();
$got = '';
try {
    $got = (new \FOG\Items\User(['id' => 20, 'name' => 'admin20', 'password' => 'x', 'disabled' => 'yes']))->save() ? 'stored' : 'failed';
} catch (\Exception $e) {
    $got = $e->getMessage();
}
$t->check("a User built with disabled 'yes' is refused, got '$got'", 'The disabled setting must be 0 or 1.' === $got && '0' === $off());
$pdo->exec('UPDATE `users` SET `uDisabled` = 2 WHERE `uId` = 21');
$t->check('isDisabled() is true for a stored 2', true === (new \FOG\Items\User(21))->isDisabled() && false === (new \FOG\Items\User(20))->isDisabled());
// One answer for a stored 2.
$reset();
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 2 WHERE `uId` = 21');
$t->check('isAPIOnly() is true for a stored 2', true === (new \FOG\Items\User(21))->isAPIOnly() && false === (new \FOG\Items\User(20))->isAPIOnly());

// The audit row of the sign-in refusal names what was refused.
$subject = static function () use ($pdo) {
    return $pdo->query('SELECT `alType`, `alSubjectType`, `alSubjectID`, `alAffectedCount` FROM `auditLog`')->fetchAll(\PDO::FETCH_NUM);
};
$refused = [
    'user' => [20, function () {
        (new \FOG\Items\User(20))->set('apionly', 1)->save();
    }],
    'roleuserassociation' => [1, function () {
        \FOG\Auth\Authorization::assertAdminRemainsAfterDelete('roleuserassociation', [1]);
    }],
];
foreach ($refused as $class => list($id, $change)) {
    $mixed();
    $pdo->exec('DELETE FROM `auditLog`');
    try {
        $change();
    } catch (\Exception $e) {
        // The audit row is the answer.
    }
    $t->check(
        "the refusal of $class $id names it in the audit row, got " . json_encode($subject()),
        [['guard.lastinteractiveadmin', $class, $id, 1]] == $subject()
    );
}

// A read that fails is not "no administrator now", which would let the
// change through.
foreach (['roleUserAssoc', 'userGroupMembers', 'roleUserGroupAssoc', 'rolePermissions'] as $table) {
    foreach (['assertInteractiveAdminRemains', 'assertLocalAdminRemains'] as $guard) {
        $mixed();
        $pdo->exec("RENAME TABLE `$table` TO `guardAway`");
        $got = 'allowed';
        try {
            (new \ReflectionMethod(\FOG\Auth\Authorization::class, $guard))->invoke(null, ['excludeUsers' => [20]]);
        } catch (\Exception $e) {
            $got = $e->getMessage();
        }
        $pdo->exec("RENAME TABLE `guardAway` TO `$table`");
        $t->check(
            "$guard() when $table cannot be read: refused for that reason, got '$got'",
            'The administrator check could not read ' . $table . ', so this change is refused.' === $got
        );
    }
}

// An edit whose table cannot be read is refused, and releases the lock.
foreach ($links as list($class, $model, $table, $column, $group, $owner, $value)) {
    $linked($group);
    $modelClass = 'FOG\\Items\\' . $model;
    $link = new $modelClass(1);
    foreach ($value as $key => $new) {
        $link->set($key, $new);
    }
    $pdo->exec("RENAME TABLE `$table` TO `guardAway`");
    $got = '';
    try {
        $got = $link->save() ? 'stored' : 'failed';
    } catch (\Exception $e) {
        $got = $e->getMessage();
    }
    $pdo->exec("RENAME TABLE `guardAway` TO `$table`");
    $t->check(
        "$model::save() when $table cannot be read: refused for that reason, got '$got'",
        'The administrator check could not read ' . $table . ', so this change is refused.' === $got && null === $usedBy()
    );
}

// The checks of the edit pages, which run before the save: the same texts
// as the delete, and the same audit row.
$user = \FOG\Pages\UserManagement::class;
$role = \FOG\Pages\RoleManagement::class;
$userGroup = \FOG\Pages\UserGroupManagement::class;
$pages = [
    // page, check, through a user group, the edited object, arguments
    [$user, 'userRolePost', false, function () {
        return (new \FOG\Items\User(20))->removeRole([1]);
    }],
    [$user, 'userGroupPost', true, function () {
        return (new \FOG\Items\User(20))->removeGroup([5]);
    }],
    [$role, '_setPermissionsGuarded', false, function () {
        return new \FOG\Items\Role(1);
    }, [[]]],
    [$role, 'roleUserPost', false, function () {
        return (new \FOG\Items\Role(1))->removeUser([20]);
    }],
    [$role, 'roleUserGroupPost', true, function () {
        return (new \FOG\Items\Role(1))->removeUserGroup([5]);
    }],
    [$userGroup, 'usergroupMemberPost', true, function () {
        return (new \FOG\Items\UserGroup(5))->removeUser([20]);
    }],
    [$userGroup, 'usergroupRolePost', true, function () {
        return (new \FOG\Items\UserGroup(5))->removeRole([1]);
    }],
];
foreach ($pages as $page) {
    list($class, $method, $group, $make) = $page;
    foreach (['guard.lastinteractiveadmin' => $signIn, 'guard.lastadmin' => $plain] as $type => $want) {
        $mixed($group);
        if ($plain === $want) {
            $pdo->exec('DELETE FROM `rolePermissions` WHERE `rpID` = 2');
        }
        $pdo->exec('DELETE FROM `auditLog`');
        $got = guardPage($class, $method, $make(), $page[4] ?? []);
        $audit = $pdo->query('SELECT `alType` FROM `auditLog`')->fetchAll(\PDO::FETCH_COLUMN);
        $t->check(
            "$method refuses with the text and the audit row of the guard, got '$got' " . json_encode($audit),
            $want . '.' === $got && [$type] === $audit
        );
    }
    $mixed($group);
    $pdo->exec('UPDATE `users` SET `uAPIOnly` = 1');
    $got = guardPage($class, $method, $make(), $page[4] ?? []);
    $t->check("$method when no administrator can sign in now: allowed, got '$got'", '' === $got);
}

$t->finish();
