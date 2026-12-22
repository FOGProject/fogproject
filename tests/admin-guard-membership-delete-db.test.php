<?php
/**
 * The last-administrator guard judges a membership or permission row delete
 * (#3346), against a real scratch database.
 *
 * THE RISK.
 *  - RouteEntityDelete::_assertDeleteGuards() returned early for a class not
 *    in its list, and the list held only user, role and usergroup. So
 *    DELETE /rolepermission/{id} on the last '*' row, or
 *    DELETE /roleuserassociation/{id} on the row that makes the last
 *    administrator one, answered 200, and no account could administer FOG.
 *    The two user group classes had the same gap. dev-branch calls the
 *    guard for every class.
 *
 * Each class is tried through the REST single delete (Route::delete()) and
 * through deletemass(): the row that holds the last administrator is
 * refused and stays; a row that does not is deleted.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/admin-guard-membership-delete-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP admin guard membership delete db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('admin-guard-membership-delete-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// The caller holds '*' but has no row in users, so it is not counted as an
// administrator: the rows below decide the answer.
$user = (new \FOG\Items\User())->set('id', 10)->set('name', 'u10');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [10 => ['*']]);

$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};

/*
 * One administrator, user 20, and one plain user, user 22.
 *  - Role 1 holds '*' (rpID 1) and 'host.view' (rpID 2). Role 2 holds
 *    'host.view' (rpID 3).
 *  - $viaGroup false: user 20 holds role 1 (ruaID 1), user 22 holds role 2
 *    (ruaID 2).
 *  - $viaGroup true: user 20 is in group 7 (ugmID 1), which holds role 1
 *    (rugID 1); user 22 is in group 8 (ugmID 2), which holds role 2
 *    (rugID 2).
 */
$reset = static function ($viaGroup) use ($pdo) {
    foreach ([
        'roleUserAssoc', 'roleUserGroupAssoc', 'userGroupMembers',
        'userGroups', 'rolePermissions', 'roles', 'users'
    ] as $table) {
        $pdo->exec('DELETE FROM `' . $table . '`');
    }
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'Administrator'), (2, 'Viewer')");
    $pdo->exec(
        'INSERT INTO `rolePermissions` (`rpID`, `rpRoleID`, `rpName`) '
        . "VALUES (1, 1, '*'), (2, 1, 'host.view'), (3, 2, 'host.view')"
    );
    foreach ([20 => 'admin', 22 => 'plain'] as $id => $name) {
        $pdo->exec(
            'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`, `uAPIOnly`) '
            . "VALUES ($id, '$name', 'x', '', '0')"
        );
    }
    if (!$viaGroup) {
        $pdo->exec(
            'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) '
            . "VALUES (1, 'a', 1, 20), (2, 'b', 2, 22)"
        );
        return;
    }
    $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`, `ugDesc`) VALUES (7, 'admins', ''), (8, 'viewers', '')");
    $pdo->exec(
        'INSERT INTO `userGroupMembers` (`ugmID`, `ugmName`, `ugmGroupID`, `ugmUserID`) '
        . "VALUES (1, 'a', 7, 20), (2, 'b', 8, 22)"
    );
    $pdo->exec(
        'INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugName`, `rugGroupID`, `rugRoleID`) '
        . "VALUES (1, 'a', 7, 1), (2, 'b', 8, 2)"
    );
};

// A top-level delete. A refusal throws; answers [status, body], 0 for a
// delete that landed.
$attempt = static function (callable $delete) {
    try {
        Route::asValue($delete);
    } catch (\Throwable $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [0, ''];
};
$paths = [
    'single DELETE' => static function ($class, $id) {
        return static function () use ($class, $id) {
            Route::delete($class, $id);
        };
    },
    'deletemass' => static function ($class, $id) {
        return static function () use ($class, $id) {
            Route::deletemass($class, ['id' => [$id]]);
        };
    },
];

// class => [group scenario, table, id column, the last admin's row, a row
// that is not].
$cases = [
    'rolepermission' => [false, 'rolePermissions', 'rpID', 1, 2],
    'roleuserassociation' => [false, 'roleUserAssoc', 'ruaID', 1, 2],
    'usergroupmember' => [true, 'userGroupMembers', 'ugmID', 1, 2],
    'roleusergroupassociation' => [true, 'roleUserGroupAssoc', 'rugID', 1, 2],
];

foreach ($cases as $class => list($viaGroup, $table, $idCol, $lastRow, $otherRow)) {
    $has = static function ($id) use ($count, $table, $idCol) {
        return 1 === $count(
            'SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $idCol . '` = ' . (int)$id
        );
    };
    foreach ($paths as $path => $make) {
        $reset($viaGroup);
        list($code, $body) = $attempt($make($class, $lastRow));
        $t->check(
            "$class $path: the last administrator's row is refused, got $code $body",
            $code >= 400 && $has($lastRow) && $has($otherRow)
        );
        $reset($viaGroup);
        list($code, $body) = $attempt($make($class, $otherRow));
        $t->check(
            "$class $path: a row that is not the last administrator's is deleted, got $code $body",
            0 === $code && !$has($otherRow) && $has($lastRow)
        );
    }
}

$t->finish();
