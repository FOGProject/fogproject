<?php
/**
 * API access that an administrator turned off stays off (#4226).
 *
 * users.uAPIOffBy (schema step gh4226-user-api-off-by) is 'signin' when a
 * sign-in plugin turned API access off, and '' when an administrator did or
 * nobody knows. Only User::directoryApi() turns it on again at a sign-in, and
 * only over 'signin'. This test drives the real model, the real user page and
 * the real router against a scratch database:
 *
 * - each row of the rule table, and a new account;
 * - each writer that stores '': the page, v1, v2, the unversioned API, a bulk
 *   edit and an import. None of them can store 'signin';
 * - a change by another connection between the load and the save, in both
 *   orders, and inside a transaction that has read the row before;
 * - a read that fails, a save that is refused, and a database that has not
 *   run the step yet;
 * - the audit row of a sign-in that changes API access (#4384);
 * - the two texts of the API tab, and the warning after a turn-on.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * FOG_TEST_SERIAL: it forces a race between two connections.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/user-api-off-by-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Db\DatabaseManager;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user api off by db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
// The rival: a connection of its own, which commits each statement.
$pdo = wsafePdo($db);

$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$pdo->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`) VALUES (40, 'kim', 'x', 'ldap'), (41, 'boss', 'x', '')"
);
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (1, 41)');

$put = static function ($api, $offBy, $id = 40) use ($pdo) {
    $pdo->prepare('UPDATE `users` SET `uAllowAPI` = ?, `uAPIOffBy` = ? WHERE `uId` = ?')->execute([$api, $offBy, $id]);
};
// 'on' or 'off', and who: 'off/signin', 'off/', 'on/'.
$state = static function ($where = '`uId` = 40') use ($pdo) {
    $row = $pdo->query("SELECT `uAllowAPI`, `uAPIOffBy` FROM `users` WHERE $where")->fetch(\PDO::FETCH_NUM);
    return $row ? ($row[0] ? 'on' : 'off') . '/' . $row[1] : 'none';
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};

// ===========================================================================
// Through the router.
// ===========================================================================
$bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'HTTPS' => 'on'];
$rest = static function ($method, $uri, $body, array $more = []) use ($db, $bearer) {
    return wsafeRequest(__FILE__, $db, $method, '/fog/' . $uri, is_string($body) ? $body : json_encode($body), $more + $bearer, false);
};
$routes = [
    // method, path, what else the body holds, off, on
    'unversioned' => ['PUT', 'user/40', [], 0, 1],
    'v1' => ['PUT', 'api/v1/user/40', [], 0, 1],
    'v2' => ['PATCH', 'api/v2/users/40', [], false, true],
    'bulk edit' => ['PUT', 'user/join', ['ids' => [40]], 0, 1],
];
foreach ($routes as $label => list($method, $uri, $ids, $off, $on)) {
    foreach (['on/' => [1, ''], 'off/signin' => [0, 'signin']] as $from => $set) {
        $put($set[0], $set[1]);
        $r = $rest($method, $uri, $ids + ['api' => $off]);
        $t->check(
            "$label: an off over $from is the administrator's, got " . $state() . ' ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
            $r['status'] < 300 && 'off/' === $state()
        );
    }
    $put(0, 'signin');
    $r = $rest($method, $uri, $ids + ['display' => 'seen by ' . $label]);
    $t->check("$label: a save without api keeps signin, got " . $state(), $r['status'] < 300 && 'off/signin' === $state());
    $r = $rest($method, $uri, $ids + ['api' => $on]);
    $t->check("$label: a turn-on clears it, got " . $state(), $r['status'] < 300 && 'on/' === $state());
    $put(0, '');
    $r = $rest($method, $uri, $ids + ['apiOffBy' => 'signin']);
    $t->check(
        "$label: apiOffBy cannot be set, got " . $r['status'] . ' ' . $state(),
        $r['status'] >= 400 && $r['status'] < 500 && 'off/' === $state()
    );
}
// v2 leaves an unchanged value out of a write, but not an off. A PUT sends
// back what a GET showed: with the etag in the body, and without it.
foreach ([40 => [], 41 => ['SNAP_PERMS' => 'user.view,user.edit']] as $id => $env) {
    $who = $env ? 'v2, a caller with less access than the account' : 'v2';
    $uri = "api/v2/users/$id";
    $at = "`uId` = $id";
    foreach ([true, false] as $tagged) {
        $label = "$who: PUT " . ($tagged ? 'with' : 'without') . ' the etag';
        // An off by a caller with less access is not a decision about the account.
        foreach (['off/signin' => $env ? 'off/signin' : 'off/', 'off/' => 'off/', 'on/' => 'on/'] as $from => $want) {
            $put('on/' === $from ? 1 : 0, 'off/signin' === $from ? 'signin' : '', $id);
            $shown = (array)json_decode($rest('GET', $uri, '', $env)['body'], true);
            if (!$tagged) {
                unset($shown['etag']);
            }
            $r = $rest('PUT', $uri, $shown, $env);
            $answer = (array)json_decode($r['body'], true);
            $t->check(
                "$label: what it read over $from gives $want, got " . $state($at) . ' ' . $r['status'] . ' ' . substr($r['body'], 0, 300),
                200 === $r['status'] && $want === $state($at)
                    && ('on/' === $want) === $answer['api'] && explode('/', $want)[1] === $answer['apiOffBy']
                    && $answer['etag'] === (json_decode($rest('GET', $uri, '', $env)['body'], true)['etag'] ?? null)
            );
        }
    }
    foreach ([[0, 'signin', ['api' => false], $env ? 'off/signin' : 'off/'], [0, 'signin', ['display' => 'x'], 'off/signin'], [1, '', ['api' => true], 'on/']] as list($api, $offBy, $body, $want)) {
        $put($api, $offBy, $id);
        $r = $rest('PATCH', $uri, $body, $env);
        $t->check(
            "$who: PATCH " . json_encode($body) . " gives $want, got " . $state($at) . ' ' . $r['status'] . ' ' . substr($r['body'], 0, 300),
            200 === $r['status'] && $want === $state($at)
        );
    }
}
$put(0, 'signin', 41);
$r = $rest('PATCH', 'api/v2/users/41', ['api' => true], ['SNAP_PERMS' => 'user.view,user.edit']);
$t->check('v2: a caller with less access does not turn it on, got ' . $r['status'], 403 === $r['status'] && 'off/signin' === $state('`uId` = 41'));
$put(1, '', 41);
$r = $rest('PATCH', 'api/v2/users/41', ['api' => false], ['SNAP_PERMS' => 'user.view,user.edit']);
$t->check('v2: nor off, got ' . $r['status'], 403 === $r['status'] && 'on/' === $state('`uId` = 41'));
$put(0, 'signin');
$tag = json_decode($rest('GET', 'api/v2/users/40', '')['body'], true)['etag'];
$pdo->exec("UPDATE `users` SET `uDisplay` = 'other' WHERE `uId` = 40");
$r = $rest('PATCH', 'api/v2/users/40', ['api' => false, 'etag' => $tag]);
$t->check('v2: an old etag is refused, got ' . $r['status'], 412 === $r['status'] && 'off/signin' === $state());

$put(0, 'signin');
$r = $rest('GET', 'user/40', '');
$t->check('the API shows apiOffBy', 'signin' === (json_decode($r['body'], true)['apiOffBy'] ?? null));
$r = $rest('POST', 'api/v1/user', ['name' => 'made', 'password' => 'N3w-Passw0rd-Test!', 'apiOffBy' => 'signin']);
$t->check(
    'a create cannot set apiOffBy, got ' . $r['status'] . ' ' . substr($r['body'], 0, 300),
    422 === $r['status'] && false !== strpos($r['body'], 'apiOffBy') && 'none' === $state("`uName` = 'made'")
);

$r = $rest('POST', 'user/import', "name,api,apiOffBy\nlena,0,signin\n", ['CONTENT_TYPE' => 'text/csv']);
$t->check(
    "an import stores its off as the administrator's, got " . $state("`uName` = 'lena'") . ' ' . substr($r['body'], 0, 300),
    'off/' === $state("`uName` = 'lena'")
);
$r = $rest('GET', 'user/export', '');
$t->check(
    'the export has the users and not apiOffBy, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    200 === $r['status'] && false !== strpos($r['body'], 'lena') && false === stripos($r['body'], 'apiOffBy')
);

// A sign-in stores its off between the load and the save of an administrator.
$put(1, '');
$r = $rest('PUT', 'user/40', ['api' => 0], [
    'SNAP_RACE_MATCH' => '/FOR UPDATE/',
    'SNAP_RACE_SQL' => "UPDATE `users` SET `uAllowAPI` = 0, `uAPIOffBy` = 'signin' WHERE `uId` = 40",
    'SNAP_RACE_OWN_CONN' => '1',
]);
$t->check(
    'an administrator who turns it off just after the sign-in wins, got ' . $state(),
    '1' === ($r['headers']['x-snap-raced'] ?? '') && $r['status'] < 300 && 'off/' === $state()
);

// ===========================================================================
// In process.
// ===========================================================================
FogTestHarness::boot('user-api-off-by');
$own = efdConnect($db);
efdBind($own, $db);
$app = FogTestHarness::getStatic('FOGBase', 'DB');
$throws = static function (callable $work) {
    try {
        $work();
    } catch (\Throwable $e) {
        return get_class($e) . ' ' . $e->getMessage();
    }
    return '';
};
$columns = static function () {
    DatabaseManager::forgetTableColumns();
};
$rows = static function () use ($count) {
    return $count('SELECT COUNT(*) FROM `auditLog`') . ' ' . $count('SELECT COUNT(*) FROM `auditChange`')
        . ' ' . $count('SELECT COUNT(*) FROM `history`');
};

$t->check('a plugin can ask for the rule', defined(User::class . '::SIGN_IN_KEEPS_API_OFF'));

// --- the rule table ----------------------------------------------------------
/** @var array<int, array{int, string, bool, bool, string}> $table */
$table = [
    // api,off by, allowed, sure, the state after it
    [1, '', true, true, 'on/'],
    [1, '', true, false, 'on/'],
    [1, '', false, true, 'off/signin'],
    [1, '', false, false, 'off/signin'],
    [0, 'signin', true, true, 'on/'],
    [0, 'signin', true, false, 'off/signin'],
    [0, 'signin', false, true, 'off/signin'],
    [0, 'signin', false, false, 'off/signin'],
    [0, '', true, true, 'off/'],
    [0, '', true, false, 'off/'],
    [0, '', false, true, 'off/'],
    [0, '', false, false, 'off/'],
];
foreach ($table as list($api, $offBy, $allowed, $sure, $want)) {
    $label = ($api ? 'on' : 'off') . "/$offBy, " . ($allowed ? 'allowed' : 'not allowed') . ', ' . ($sure ? 'sure' : 'not sure');
    $put($api, $offBy);
    $was = $state();
    $user = new User(40);
    $before = $rows();
    $threw = $throws(static function () use ($user, $allowed, $sure) {
        $user->directoryApi($allowed, $sure);
    });
    $t->check("rule: $label gives $want, got " . $state() . " $threw", '' === $threw && $want === $state());
    $t->check(
        "rule: $label leaves the same in the object",
        $want === ($user->get('api') ? 'on' : 'off') . '/' . $user->get('apiOffBy')
    );
    if ($was === $want) {
        $t->check("rule: $label writes no history and no audit row", $before === $rows());
    } else {
        $t->check("rule: $label writes a history row", $before !== $rows());
    }
}

// The administrator turns it on and off again: no sign-in gives it back.
$put(0, 'signin');
(new User(40))->set('api', 1)->save();
$t->check('a turn-on clears signin, got ' . $state(), 'on/' === $state());
(new User(40))->set('api', 0)->save();
(new User(40))->directoryApi(true, true);
$t->check('and the off after it stays, got ' . $state(), 'off/' === $state());
$put(0, 'signin');
(new User(40))->set('api', 0)->save();
$t->check('an off over an off by the sign-in is stored, got ' . $state(), 'off/' === $state());

// --- endDirectoryApi() and the mark --------------------------------------------
foreach (['on/' => [1, '', 'off/signin'], 'off/signin' => [0, 'signin', 'off/signin'], 'off/' => [0, '', 'off/']] as $from => $case) {
    $put($case[0], $case[1]);
    $user = new User(40);
    $user->endDirectoryApi();
    $t->check("endDirectoryApi() over $from saves nothing", $from === $state());
    $user->save();
    $t->check("endDirectoryApi() over $from gives {$case[2]}, got " . $state(), $case[2] === $state());
}
$put(1, '');
$user = new User(40);
$put(0, '');
$user->endDirectoryApi();
$user->save();
$t->check('endDirectoryApi() on an old object keeps the off of an administrator, got ' . $state(), 'off/' === $state());

$put(1, '');
(new User(40))->set('api', 0)->set('apiOffBy', 'signin')->save();
$t->check('other code cannot store signin with an off, got ' . $state(), 'off/' === $state());
(new User(40))->set('apiOffBy', 'signin')->save();
$t->check('nor alone, got ' . $state(), 'off/' === $state());
$put(1, '');
$user = new User(40);
$user->endDirectoryApi();
$user->set('api', 0)->save();
$t->check('api set after the sign-in is the decision of the new caller, got ' . $state(), 'off/' === $state());

// The mark is gone after a save that is refused.
$put(1, '');
$user = new User(40);
$user->endDirectoryApi();
$user->set('disabled', 'maybe');
$threw = $throws([$user, 'save']);
$user->set('disabled', 0)->save();
$t->check("the mark lasts for one save, also a refused one ($threw), got " . $state(), '' !== $threw && 'off/' === $state());

// --- the audit row of a sign-in (#4384) ----------------------------------------
$last = static function () use ($count) {
    return $count('SELECT COALESCE(MAX(`alID`), 0) FROM `auditLog`');
};
// The user.api.signin rows after a row, each with its change rows.
$signIns = static function ($after) use ($pdo) {
    $found = [];
    $rows = $pdo->query("SELECT * FROM `auditLog` WHERE `alType` = 'user.api.signin' AND `alID` > $after ORDER BY `alID`");
    foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $changes = $pdo->query(
            'SELECT `acField`, `acOldValue`, `acNewValue` FROM `auditChange` WHERE `acAuditID` = '
            . (int)$row['alID'] . ' ORDER BY `acField`'
        );
        $found[] = [
            implode(' ', [
                $row['alOutcome'], $row['alSubjectType'], $row['alSubjectID'],
                $row['alSubjectLabel'], $row['alCreatedBy'], $row['alRenderable']
            ]),
            array_map(static function ($change) {
                return implode('|', $change);
            }, $changes->fetchAll(\PDO::FETCH_NUM))
        ];
    }
    return $found;
};
$audited = static function ($label, array $want, $after) use ($t, $signIns) {
    $got = $signIns($after);
    $t->check("audit: $label, got " . json_encode($got), $want === $got);
};
$allowed = 'allowed user 40 kim kim 1';
Audit::restoreCurrent(null);
$put(1, '');
$after = $last();
(new User(40))->directoryApi(false, true);
$audited('an off by a sign-in', [[$allowed, ['api|1|0', 'apiOffBy||signin']]], $after);
$after = $last();
(new User(40))->directoryApi(true, true);
$audited('an on by a sign-in', [[$allowed, ['api|0|1', 'apiOffBy|signin|']]], $after);
$after = $last();
(new User(40))->directoryApi(true, true);
$user = new User(40);
$user->startDirectoryApi(true);
$user->set('display', 'same api')->save();
$audited('a sign-in that changes no api', [], $after);
$t->check('audit: a sign-in leaves no header', null === Audit::current());
(new User(40))->set('api', 0)->save();
$audited('an administrator is no sign-in', [], $after);

// The other path, with one more column in the save.
$put(1, '');
$after = $last();
$user = new User(40);
$user->endDirectoryApi();
$user->set('display', 'shown')->save();
$audited(
    'endDirectoryApi() and save()',
    [[$allowed, ['api|1|0', 'apiOffBy||signin', 'display|same api|shown']]],
    $after
);
// A new object with the name of an account writes that account.
$after = $last();
$user = (new User())->set('name', 'kim')->set('password', 'x')->set('authsource', 'ldap');
$user->startDirectoryApi(true);
$user->save();
$got = $signIns($after);
$t->check(
    'audit: a taken name has the old value of the account, got ' . json_encode($got),
    1 === count($got) && $allowed === $got[0][0]
        && in_array('api|0|1', $got[0][1], true) && in_array('apiOffBy|signin|', $got[0][1], true)
);

// The header of the request stays the header.
$header = Audit::record(['type' => 'test.header']);
$headerID = $last();
$put(1, '');
(new User(40))->directoryApi(false, true);
$t->check('audit: the header of before is current again', is_object($header) && $header === Audit::current());
(new User(40))->set('display', 'after')->save();
$t->check(
    'audit: a later write attaches to it',
    1 === $count(
        "SELECT COUNT(*) FROM `auditChange` WHERE `acField` = 'display' AND `acNewValue` = 'after' AND `acAuditID` = "
        . $headerID
    )
);

// A write that is refused, in the transaction of save() and in that of directoryApi().
$put(1, '');
$pdo->exec(
    "CREATE TRIGGER `apiAuditStop` BEFORE UPDATE ON `users` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stop'"
);
$after = $last();
$user = new User(40);
$user->endDirectoryApi();
$saved = $user->save();
$audited('a refused save() is a failed change', [['failed user 40 kim kim 1', []]], $after);
$t->check('audit: and it returns false and keeps the header', false === $saved && $header === Audit::current());
$after = $last();
$threw = $throws(static function () {
    (new User(40))->directoryApi(false, true);
});
$pdo->exec('DROP TRIGGER `apiAuditStop`');
$audited("a refused directoryApi() leaves no row ($threw)", [], $after);
$t->check('audit: and it throws and keeps the header', '' !== $threw && 'on/' === $state() && $header === Audit::current());

// No place for the audit row: the sign-in goes on.
foreach (['directoryApi()', 'endDirectoryApi() and save()'] as $path) {
    foreach ([null, $header] as $current) {
        $put(1, '');
        Audit::restoreCurrent($current);
        $user = new User(40);
        $pdo->exec('RENAME TABLE `auditLog` TO `auditLogAway`');
        $threw = $throws(static function () use ($user, $path) {
            if ('directoryApi()' === $path) {
                $user->directoryApi(false, true);
                return;
            }
            $user->endDirectoryApi();
            if (!$user->save()) {
                throw new \Exception('false');
            }
        });
        $pdo->exec('RENAME TABLE `auditLogAway` TO `auditLog`');
        $t->check(
            "audit: with no auditLog, $path turns it off and keeps the header, got " . $state() . " $threw",
            '' === $threw && 'off/signin' === $state() && $current === Audit::current()
        );
    }
}
Audit::restoreCurrent(null);

// --- a new account -------------------------------------------------------------
$new = static function ($name, $allowed) {
    $user = (new User())->set('name', $name)->set('password', 'x')->set('authsource', 'ldap');
    $user->startDirectoryApi($allowed);
    return $user;
};
$user = $new('first', false);
$t->check('startDirectoryApi() saves nothing', 'none' === $state("`uName` = 'first'"));
$user->plainInsert()->save();
$t->check('a new account that starts off holds signin, got ' . $state("`uName` = 'first'"), 'off/signin' === $state("`uName` = 'first'"));
$user->directoryApi(true, false);
$t->check('an answer that is not sure leaves it off', 'off/signin' === $state("`uName` = 'first'"));
$user->directoryApi(true, true);
$t->check('the first sure sign-in turns it on, got ' . $state("`uName` = 'first'"), 'on/' === $state("`uName` = 'first'"));
$new('second-new', true)->plainInsert()->save();
$t->check('a new account that starts on, got ' . $state("`uName` = 'second-new'"), 'on/' === $state("`uName` = 'second-new'"));
(new User())->set('name', 'by-admin')->set('password', 'x')->set('api', 0)->save();
$t->check('a new account of an administrator that is off, got ' . $state("`uName` = 'by-admin'"), 'off/' === $state("`uName` = 'by-admin'"));
// Without plainInsert(), a taken name writes the account that has it.
foreach ([false, true] as $allowed) {
    $put(0, '');
    $new('kim', $allowed)->save();
    $t->check(
        'a new object with a taken name keeps the off of an administrator, got ' . $state(),
        'off/' === $state() && 1 === $count("SELECT COUNT(*) FROM `users` WHERE `uName` = 'kim'")
    );
}
$put(0, 'signin');
(new User())->set('name', 'kim')->set('password', 'x')->set('api', 0)->save();
$t->check('and an off through a taken name is the decision of an administrator, got ' . $state(), 'off/' === $state());

// --- two at once ----------------------------------------------------------------
$put(1, '');
$user = new User(40);
$put(0, '');
$user->directoryApi(true, true);
$t->check('an off between the load and the save of a sign-in stays, got ' . $state(), 'off/' === $state());
$put(1, '');
$user = new User(40);
$put(0, '');
$user->directoryApi(false, true);
$t->check('also when the directory does not allow it, got ' . $state(), 'off/' === $state());

// Inside a transaction, a plain SELECT gives the old row. MariaDB can refuse
// the locking read there, which is right too.
foreach ([true, false] as $allowed) {
    $put($allowed ? 0 : 1, $allowed ? 'signin' : '');
    $threw = $throws(static function () use ($app, $put, $allowed) {
        $app->transaction(static function () use ($put, $allowed) {
            $user = new User(40);
            $put(0, '');
            $user->directoryApi($allowed, true);
        });
    });
    $t->check("an off after the first read of a transaction stays ($threw), got " . $state(), 'off/' === $state());
}
$put(1, '');
$user = new User(40);
$put(0, 'signin');
$user->set('api', 0)->save();
$t->check('a sign-in between the load and the save of an administrator loses, got ' . $state(), 'off/' === $state());
$put(1, '');
$threw = $throws(static function () use ($app, $put) {
    $app->transaction(static function () use ($put) {
        $user = new User(40);
        $put(0, 'signin');
        $user->set('api', 0)->save();
    });
});
$t->check("and in a transaction it loses or the save is refused ($threw), got " . $state(), 'off/' === $state() || '' !== $threw);

// The right to change a sign-in is judged by the row that is overwritten.
$put(1, '', 41);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['user.view', 'user.edit']]);
$threw = $throws(static function () use ($app, $put) {
    $app->transaction(static function () use ($put) {
        $user = new User(41);
        $put(0, '', 41);
        $user->set('api', 1)->save();
    });
});
$t->check("a user with less access does not turn an administrator's on, got " . $state('`uId` = 41') . " $threw", '' !== $threw && 'off/' === $state('`uId` = 41'));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// --- a read or a write that fails ---------------------------------------------
$put(0, 'signin');
$user = new User(40);
DatabaseManager::tableColumns('users');
$pdo->exec('RENAME TABLE `users` TO `usersAway`');
$threw = $throws(static function () use ($user) {
    $user->directoryApi(true, true);
});
$saved = $throws(static function () use ($user) {
    if (!$user->set('api', 1)->save()) {
        throw new \Exception('false');
    }
});
$pdo->exec('RENAME TABLE `usersAway` TO `users`');
$t->check("a failed read throws ($threw) and changes nothing", '' !== $threw && 'off/signin' === $state());
$t->check("a save with a failed read is no success ($saved)", '' !== $saved);
$t->check('an account that is gone throws', '' !== $throws(static function () {
    (new User(4040))->directoryApi(true, true);
}));

$pdo->exec(
    "CREATE TRIGGER `apiOffByStop` BEFORE UPDATE ON `users` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stop'"
);
$user = new User(40);
$threw = $throws(static function () use ($user) {
    $user->directoryApi(true, true);
});
$pdo->exec('DROP TRIGGER `apiOffByStop`');
$t->check("a failed write throws ($threw) and changes nothing", '' !== $threw && 'off/signin' === $state());
$user->set('display', 'later')->save();
$t->check('a later save of that object does not turn it on, got ' . $state(), 'off/signin' === $state());

$known = FogTestHarness::getStatic(DatabaseManager::class, '_tableColumns');
FogTestHarness::setStatic(DatabaseManager::class, '_tableColumns', ['users' => []]);
$t->check('an empty column list throws at a sign-in', '' !== $throws(static function () {
    (new User(40))->directoryApi(true, true);
}));
$t->check('and at a save that sets api', '' !== $throws(static function () {
    (new User(40))->set('api', 1)->save();
}));
$t->check('and at a new account', '' !== $throws([$new('unread', false), 'save']));
$t->check('and nothing is stored', 'off/signin' === $state() && 'none' === $state("`uName` = 'unread'"));
FogTestHarness::setStatic(DatabaseManager::class, '_tableColumns', $known);

// ===========================================================================
// The API tab.
// ===========================================================================
class UaoPage extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}
$page = static function () use ($pdo) {
    $pdo->exec("UPDATE `users` SET `uAuthSource` = 'ldap' WHERE `uId` = 1");
};
$page();
// Posts the tab with the baseline of the page as it was before $between.
$post = static function ($checked, ?callable $between = null) {
    $base = efdBaseline(UaoPage::class, 'user');
    if (null !== $between) {
        $between();
    }
    $fields = ['apitoken' => '', 'fog_base' => json_encode($base)] + ($checked ? ['apienabled' => 'on'] : []);
    $GLOBALS['efd_last_body'] = '';
    list($status, $error) = efdPost(UaoPage::class, 'user', 'user-api', $fields);
    return [$status, $error, (array)json_decode((string)$GLOBALS['efd_last_body'], true)];
};
$mine = static function () use ($state) {
    return $state('`uId` = 1');
};
$put(1, '', 1);
list($status, $error) = $post(false);
$t->check("tab: an off is the administrator's, got " . $mine() . " $status $error", 202 === $status && 'off/' === $mine());
foreach ([[0, 'signin', false], [0, '', false], [1, '', true]] as list($api, $offBy, $checked)) {
    $put($api, $offBy, 1);
    $was = $mine();
    list($status) = $post($checked);
    $t->check("tab: an Update with the box unchanged keeps $was, got " . $mine(), 202 === $status && $was === $mine());
}
$put(1, '', 1);
list($status, $error) = $post(false, static function () use ($put) {
    $put(0, 'signin', 1);
});
$t->check("tab: an off after a sign-in that came between is stored, got " . $mine() . " $status $error", 202 === $status && 'off/' === $mine());

$note = static function () {
    $el = efdParse(efdRender(UaoPage::class, 'user'))->getElementById('api-off-note');
    return null === $el ? '' : $el->textContent;
};
$put(0, 'signin', 1);
$t->check('text: none without a listener', '' === $note());
$put(0, '', 1);
list($status, , $body) = $post(true);
$t->check('warning: none without a listener', 202 === $status && isset($body['msg']) && !isset($body['warning']) && 'on/' === $mine());

$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$asked = 0;
$hooks->register('USER_API_LIMIT', static function ($args) use (&$asked) {
    $asked++;
    $args['notes'][] = 'Off on HQ for ' . $args['User']->get('name') . '.';
});
$put(0, 'signin', 1);
$t->check('text: a sign-in keeps it off, got ' . $note(), 0 === strpos($note(), 'A sign-in keeps API access off: '));
$put(0, '', 1);
$t->check('text: no sign-in turns it on, got ' . $note(), 0 === strpos($note(), 'API access is off, and no sign-in turns it on, also when "Allow API" is on.'));
$put(1, '', 1);
$t->check('text: none while API access is on', '' === $note());
$pdo->exec("UPDATE `users` SET `uAuthSource` = '' WHERE `uId` = 1");
$put(0, '', 1);
$t->check('text: none for a local account', '' === $note());
$put(0, 'signin', 1);
$t->check('text: a local account that a sign-in turned off, got ' . $note(), 0 === strpos($note(), 'A sign-in keeps API access off: '));
$page();

list($status, , $body) = $post(true);
$t->check(
    'warning: the sentence of the plugin after a turn-on, got ' . json_encode($body),
    202 === $status && 'on/' === $mine() && 1 === $asked
        && 'Off on HQ for ' . (new User(1))->get('name') . '.' === ($body['warning'] ?? '')
);
list(, , $body) = $post(true);
$t->check('warning: none when it was on already', 1 === $asked && !isset($body['warning']));
list(, , $body) = $post(false);
$t->check('warning: none after a turn-off', 1 === $asked && !isset($body['warning']) && 'off/' === $mine());
unset($hooks->data['USER_API_LIMIT']);
$hooks->register('USER_API_LIMIT', static function () {
    throw new \RuntimeException('no directory');
});
list($status, , $body) = $post(true);
$t->check('warning: a listener that throws does not stop the save', 202 === $status && !isset($body['warning']) && 'on/' === $mine());
unset($hooks->data['USER_API_LIMIT']);

// ===========================================================================
// Before the schema step has run.
// ===========================================================================
$pdo->exec('ALTER TABLE `users` DROP COLUMN `uAPIOffBy`');
$columns();
$old = static function ($where = '`uId` = 40') use ($pdo) {
    $api = $pdo->query("SELECT `uAllowAPI` FROM `users` WHERE $where")->fetchColumn();
    return false === $api ? 'none' : ($api ? 'on' : 'off');
};
foreach ([1, 0] as $api) {
    foreach ([[true, true], [true, false], [false, true], [false, false]] as list($allowed, $sure)) {
        $pdo->exec("UPDATE `users` SET `uAllowAPI` = $api WHERE `uId` = 40");
        $threw = $throws(static function () use ($allowed, $sure) {
            (new User(40))->directoryApi($allowed, $sure);
        });
        $want = $api && $allowed ? 'on' : 'off';
        $t->check("no column: api $api, " . json_encode([$allowed, $sure]) . " gives $want, got " . $old() . " $threw", '' === $threw && $want === $old());
    }
}
foreach (['late-off' => false, 'late-on' => true] as $name => $allowed) {
    $threw = $throws([$new($name, $allowed)->plainInsert(), 'save']);
    $t->check("no column: a new account is stored $threw", '' === $threw && ($allowed ? 'on' : 'off') === $old("`uName` = '$name'"));
}
foreach ([1 => 'on', 0 => 'off'] as $api => $want) {
    $saved = null;
    $threw = $throws(static function () use ($api, &$saved) {
        $saved = (new User(40))->set('api', $api)->set('display', "old $api")->save();
    });
    $t->check("no column: a save that sets api stores it $threw", '' === $threw && $saved && $want === $old());
}
$threw = $throws(static function () {
    $user = (new User())->set('id', 40)->set('name', 'kim')->set('password', 'x')->set('api', 0);
    if (!$user->save()) {
        throw new \Exception('false');
    }
});
$t->check("no column: a row that is written whole is stored $threw", '' === $threw);
$threw = $throws(static function () {
    if (!(new User(40))->set('display', 'plain')->save()) {
        throw new \Exception('false');
    }
});
$t->check("no column: a save without api works $threw", '' === $threw);

// The column is gone here, so the step puts it back, and a second run changes
// nothing. The manifest names the same definition.
$columns = static function () use ($pdo) {
    return $pdo->query("SHOW COLUMNS FROM `users` LIKE 'uAPIOffBy'")->fetchAll(\PDO::FETCH_ASSOC);
};
// The file reads self::$DB, so it loads inside Schema, as in the updater.
$run = \Closure::bind(static function () {
    $step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4226-user-api-off-by.php';
    foreach ($step['run']() as $change) {
        if (true !== $change()) {
            return false;
        }
    }
    return true;
}, null, \FOG\Items\Schema::class);
$t->check('the step adds the column', [] === $columns() && $run());
$made = $columns()[0] ?? [];
$t->check('the column has the definition', ['varchar(20)', 'NO', ''] === [$made['Type'] ?? null, $made['Null'] ?? null, $made['Default'] ?? null]);
$t->check('a second run changes nothing', $run() && [$made] === $columns());
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the manifest has the column of the step',
    "varchar(20) NOT NULL DEFAULT ''" === ($manifest['tables']['users']['columns']['uAPIOffBy'] ?? '')
);

$t->finish();
