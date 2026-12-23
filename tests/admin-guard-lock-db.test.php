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
 * The last case runs deletemass() in this process inside an outer
 * PDODB::transaction(). The lock must stay held until the COMMIT: released
 * at the end of deletemass(), a second request could pass the guard before
 * this delete commits.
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

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

/*
 * Two administrators, users 20 and 21. Role 1 holds '*'. User 20 holds it
 * through roleUserAssoc row 1, user 21 through row 2. The seed's API users
 * (1 and 2) hold no role, so they do not count.
 */
$reset = static function () use ($pdo) {
    foreach (['roleUserAssoc', 'rolePermissions', 'roles'] as $table) {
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
// Another database's guard lock does not block this one.
$other = 'fog_admin_guard_' . md5($db . '_other');
$holder->query('SELECT GET_LOCK(' . $holder->quote($other) . ', 30)')->fetchColumn();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/roleuserassociation/1');
$t->check(
    'the guard lock of another database does not block the delete, got ' . $r['status'],
    200 === $r['status'] && 1 === $rows()
);
$holder->query('SELECT RELEASE_LOCK(' . $holder->quote($other) . ')')->fetchColumn();

// deletemass() inside an outer transaction, in this process. The lock is
// still held when deletemass() returns, and is free after the COMMIT.
$reset();
// Quiet first: the request cases above already loaded init.php's constants.
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::boot('admin-guard-lock-db');
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$caller = (new \FOG\Items\User())->set('id', 10)->set('name', 'u10');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $caller);
}
FogTestHarness::setStatic('Authorization', '_permCache', [10 => ['*']]);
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

$t->finish();
