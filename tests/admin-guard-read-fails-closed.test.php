<?php
/**
 * The last-administrator guard refuses when it cannot read its rows (#3351).
 *
 * THE RISK.
 *  - Authorization::_remaining() read the rows of a membership or permission
 *    delete through Route::getIds(). Route::ids() turns a rejected query into
 *    an empty list, and the guard read that as "these rows grant nothing".
 *    It then answered "an administrator remains", and the delete went on.
 *    Route::deletemass()'s own id read had the same fault.
 *  - The guard and the DELETE it judges ran with no lock, so two deletes
 *    could each pass. The race itself is driven against a real database in
 *    admin-guard-lock-db.test.php. Here: FOGController::destroy() takes and
 *    frees the lock, and only for the classes the guard judges.
 *
 * Driven through the real Authorization::assertAdminRemainsAfterDelete() with
 * the harness fake database. The fixture holds two administrators, users 1
 * and 2, each with role 1 ('*') through roleUserAssoc rows 1 and 2. Deleting
 * row 1 leaves user 2, so a healthy read allows it. Each read of the guard is
 * then made to fail in turn, and each must refuse.
 *
 * DB-free.
 *
 * Usage: php tests/admin-guard-read-fails-closed.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\RoleUserAssociation;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
FogTestHarness::boot('admin-guard-read-fails-closed');
error_reporting(E_ERROR | E_PARSE);
$db = FogTestHarness::fakeDb();

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

/*
 * The fixture's knobs, on one object so each case changes them in place.
 * The guard's own reads of roleUserAssoc carry a WHERE and project one or
 * three columns. adminExistsGiven()'s wholesale read has no WHERE.
 *  - fail: the projection whose guard read fails; '' fails none.
 *  - idRead: deletemass()'s own id read projects exactly `ruaID`. 'fail'
 *    fails it, 'empty' answers it with no row, '' answers it as usual.
 *  - admins: the users that hold role 1.
 */
class AdminGuardReadFixture
{
    /** @var string */
    public $fail = '';
    /** @var string */
    public $idRead = '';
    /** @var int[] */
    public $admins = [1, 2];
    /**
     * Which read of `users` fails, with ->error set and no rows, the way
     * fetch_all can answer a refused statement: 'uID' (the bare read),
     * 'uAuthSource', 'uAPIOnly', or '' for none.
     *
     * @var string
     */
    public $failUsers = '';
    /**
     * Which read of `users` breaks at the fetch, after the statement ran:
     * the names of $failUsers, or 'special' for the read of the users of the
     * special account types.
     *
     * @var string
     */
    public $fetchUsers = '';
}
$fx = new AdminGuardReadFixture();
$db->responder = function ($sql, $params) use ($fx, $db) {
    $flat = preg_replace('/\s+/', ' ', trim($sql));
    $db->error = false;
    $db->fetchError = false;
    if (false !== strpos($flat, 'FROM `roleUserAssoc` WHERE')) {
        $projection = (string)substr($flat, 0, (int)strpos($flat, ' FROM'));
        if ('SELECT `ruaID`' === $projection && 'fail' === $fx->idRead) {
            $db->error = 'Table roleUserAssoc is not readable';
            return false;
        }
        if ('SELECT `ruaID`' === $projection && 'empty' === $fx->idRead) {
            return [];
        }
        if ('' !== $fx->fail && false !== strpos($projection, $fx->fail)) {
            $db->error = 'Table roleUserAssoc is not readable';
            return false;
        }
        // Row r belongs to user r and grants role 1. The guard only asks
        // about row 1 and its owner, user 1, so every shape it reads (the
        // owner of a row, or every row of an owner) is that one row.
        return [['ruaID' => 1, 'ruaUserID' => 1, 'ruaRoleID' => 1]];
    }
    if (0 === strpos($flat, 'SELECT `uID`') && false !== strpos($flat, 'FROM `users`')) {
        $column = 'uID';
        foreach (['uAuthSource', 'uAPIOnly', 'uType', 'uDisabled'] as $extra) {
            if (false !== strpos($flat, '`' . $extra . '`')) {
                $column = $extra;
            }
        }
        $special = false !== strpos($flat, 'WHERE `uType` IN');
        if ($column === $fx->failUsers) {
            $db->error = 'Table users is not readable';
            return [];
        }
        if (($special ? 'special' : $column) === $fx->fetchUsers) {
            $db->fetchError = 'Table users broke while it was read';
            return [];
        }
        // User 2 is the one of a special account type.
        if ($special) {
            return [['uID' => 2]];
        }
        if ('uAuthSource' === $column) {
            return [['uID' => 1, 'uAuthSource' => ''], ['uID' => 2, 'uAuthSource' => '']];
        }
        if ('uAPIOnly' === $column) {
            return [['uID' => 1, 'uAPIOnly' => '0'], ['uID' => 2, 'uAPIOnly' => '0']];
        }
        if ('uDisabled' === $column) {
            return [['uID' => 1, 'uDisabled' => '0'], ['uID' => 2, 'uDisabled' => '0']];
        }
        if ('uType' === $column) {
            return [['uID' => 1, 'uType' => '0'], ['uID' => 2, 'uType' => '0']];
        }
        return [['uID' => 1], ['uID' => 2]];
    }
    if (false !== strpos($flat, 'FROM `roleUserAssoc`')) {
        return array_map(
            function ($u) {
                return ['ruaRoleID' => 1, 'ruaUserID' => $u];
            },
            $fx->admins
        );
    }
    if (false !== strpos($flat, 'FROM `userGroupMembers`')
        || false !== strpos($flat, 'FROM `roleUserGroupAssoc`')
    ) {
        return [];
    }
    if (false !== strpos($flat, 'FROM `rolePermissions`')) {
        return [['rpRoleID' => 1]];
    }
    return null;
};

/**
 * Run the guard on deleting roleUserAssoc row 1. Answers the refusal text,
 * or '' when the guard allowed the delete.
 */
$guard = static function () {
    try {
        Authorization::assertAdminRemainsAfterDelete('roleuserassociation', [1]);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
};

/**
 * How many DELETE statements the fake logged from offset $from on.
 */
$deletesSince = static function ($from) use ($db) {
    return count(
        array_filter(
            array_slice($db->log, $from),
            function ($sql) {
                return 1 === preg_match('/^\s*DELETE\b/i', $sql);
            }
        )
    );
};

// Healthy: two administrators, deleting one membership row is allowed.
$got = $guard();
$t->check("healthy read: deleting one of two administrators' rows is allowed, got '$got'", '' === $got);

// The fixture can refuse: with one administrator left, the same delete goes.
$fx->admins = [1];
$got = $guard();
$t->check("healthy read: deleting the last administrator's row is refused, got '$got'", '' !== $got);
$fx->admins = [1, 2];

// The owner read fails. Before the fix: no owners, so nothing changed, so
// "an administrator remains".
$fx->fail = 'SELECT `ruaUserID`';
$got = $guard();
$t->check("the owner read fails: the delete is refused, got '$got'", '' !== $got);
$t->check(
    "the refusal names the read, got '$got'",
    false !== strpos($got, 'could not read roleUserAssoc')
);

// The read of the owners' rows fails. Before the fix this read was a
// getIds() of `ruaID`; with the fix it reads the three columns together.
$fx->fail = 'SELECT `ruaID`';
$got = $guard();
$t->check("the read of the owner's rows fails: the delete is refused, got '$got'", '' !== $got);
$fx->fail = '';

// The reads of `users` that the user delete's guard makes: the user ids,
// the sign-in sources, the API-only flags, the account types. Each fails with ->error set and
// no rows. Before the fix, an empty read of either column counted every
// administrator as local and interactive, and the delete went on.
$userGuard = static function () {
    try {
        Authorization::assertAdminRemainsAfterDelete('user', [2]);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
};
$fx->failUsers = '';
$got = $userGuard();
$t->check("healthy read: deleting one of two administrators is allowed, got '$got'", '' === $got);
foreach (['uID', 'uAuthSource', 'uAPIOnly', 'uType', 'uDisabled'] as $column) {
    $fx->failUsers = $column;
    $got = $userGuard();
    $t->check(
        "the users read of $column fails: the delete is refused for that reason, got '$got'",
        false !== strpos($got, 'uDisabled' === $column ? 'disabled flags could not be read' : 'could not read users')
    );
}
$fx->failUsers = '';

// A read of `users` that breaks at the fetch sets ->error only then. Before
// the fix it counted as no rows: no users meant no local administrator to
// protect, and no special users meant they counted as administrators.
$localGuard = static function () {
    try {
        Authorization::assertLocalAdminRemains(['excludeUsers' => [1]]);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
};
$fx->fetchUsers = 'uID';
$got = $userGuard();
$t->check(
    "the users read breaks at the fetch: the delete is refused for that reason, got '$got'",
    false !== strpos($got, 'could not read users')
);
$got = $localGuard();
$t->check(
    "the users read breaks at the fetch: the last-local-administrator guard refuses, got '$got'",
    false !== strpos($got, 'could not read users')
);
$fx->fetchUsers = '';
$got = $localGuard();
$t->check("healthy read: user 2 is left, so the change is allowed, got '$got'", '' === $got);

// The same with a special account type, whose users do not count. User 2 is
// one, so without user 1 nobody is left.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'USER_TYPES_FILTER',
    static function ($arguments) {
        $arguments['types'][] = 9;
    }
);
$got = $localGuard();
$t->check(
    "special type, healthy read: excluding the only other administrator is refused, got '$got'",
    false !== strpos($got, 'This would leave no account')
);
foreach (['uID', 'special'] as $read) {
    $fx->fetchUsers = $read;
    $got = $localGuard();
    $t->check(
        "special type, the $read read of users breaks at the fetch: refused, got '$got'",
        false !== strpos($got, 'could not read users')
    );
}
$fx->fetchUsers = '';
FogTestHarness::setStatic('FOGBase', 'HookManager', new \FOG\Base\HookManager());

// deletemass()'s own id read, before the guard. Before the fix a failed read
// gave the guard no ids, the guard returned at once, and the DELETE ran on
// the request's filter. Answers [refusal text or '', DELETE statements].
$mass = static function () use ($db, $deletesSince) {
    $from = count($db->log);
    $got = '';
    try {
        \FOG\Router\Route::asValue(
            function () {
                \FOG\Router\Route::deletemass('roleuserassociation', ['id' => [1]]);
            }
        );
    } catch (\Throwable $e) {
        $got = $e->getMessage();
    }
    return [$got, $deletesSince($from)];
};
$fx->idRead = 'fail';
list($got, $deletes) = $mass();
$t->check(
    "deletemass(): a failed id read refuses with the guard's message, got '$got'",
    false !== strpos($got, 'could not read roleUserAssoc')
);
$t->check("deletemass(): a failed id read issues no DELETE, got $deletes", 0 === $deletes);
// A read that matches no row is not an error: the delete runs as before.
$fx->idRead = 'empty';
list($got, $deletes) = $mass();
$t->check("deletemass(): an id read with no row is not refused, got '$got'", '' === $got);
$fx->idRead = '';
list($got, $deletes) = $mass();
$t->check(
    "deletemass(): a healthy id read deletes one of two administrators' rows, got '$got', $deletes DELETE",
    '' === $got && $deletes > 0
);

// FOGController::destroy() takes the guard lock and frees it, for a class the
// guard judges. RoleUserAssociation has no destroy() of its own. Row 1 is one
// of two administrators' rows, so the guard allows it to go.
$lockLog = static function ($from) use ($db) {
    $out = [];
    foreach (array_slice($db->pdo->log, $from) as $sql) {
        if (preg_match('/^\s*SELECT\s+(GET_LOCK|RELEASE_LOCK)\(/i', $sql, $m)) {
            $out[] = strtoupper($m[1]);
        }
    }
    return $out;
};
$from = count($db->pdo->log);
$row = (new RoleUserAssociation())->set('id', 1)->set('name', 'a');
$result = $row->destroy();
$t->check('destroy() of one of two administrators\' rows succeeds', false !== $result);
$t->check(
    'destroy() takes the guard lock, then frees it, got ' . implode(',', $lockLog($from)),
    ['GET_LOCK', 'RELEASE_LOCK'] === $lockLog($from)
);

// A class the guard does not judge takes no lock.
$from = count($db->pdo->log);
$os = (new \FOG\Items\OS())->set('id', 3)->set('name', 'other');
$os->destroy();
$t->check(
    'OS::destroy() takes no guard lock, got ' . implode(',', $lockLog($from)),
    [] === $lockLog($from)
);

// The lock not obtained: destroy() refuses and issues no DELETE.
$busyPdo = new class extends FogFakePdo {
    public function lockStatement($sql)
    {
        if (preg_match('/^\s*SELECT\s+GET_LOCK\(/i', $sql)) {
            return new FogFakeStatement([[0 => '0']], $this->bindLog, $sql);
        }
        return parent::lockStatement($sql);
    }
};
$db->pdo = $busyPdo;
$from = count($db->log);
$row = (new RoleUserAssociation())->set('id', 1)->set('name', 'a');
$result = $row->destroy();
$t->check('the guard lock not obtained: destroy() answers false', false === $result);
$t->check('the guard lock not obtained: destroy() issues no DELETE', 0 === $deletesSince($from));
$t->check(
    'the guard lock not obtained: no RELEASE_LOCK for a lock never held, got ' . implode(',', $lockLog(0)),
    ['GET_LOCK'] === $lockLog(0)
);

$t->finish();
