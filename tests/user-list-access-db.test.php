<?php
/**
 * Accounts and API access turned on or off from the user list, against a
 * scratch database.
 *
 * The REAL user page, the REAL model, the REAL guards and the REAL audit log.
 * Only the CSRF gate is off and the answer is captured.
 * tests/user-list-access-permission.test.php holds the CSRF gate, the
 * permission, the scope gate and the buttons, through the real dispatch.
 *
 * THE RISK. The list sends one post for each ticked user. It must do what the
 * edit page does, and no more:
 *
 *  - who asks: the own account, also behind an impersonation, the last
 *    administrator who can sign in, and a user with access or a site that the
 *    caller does not have are refused with the text of the model;
 *  - one after the other: with every administrator ticked, one stays;
 *  - the same value twice, also an off over an off by a sign-in (#4226);
 *  - an error: a user who is deleted while the post runs makes no new row, and
 *    a sign-in plugin that throws does not stop the save;
 *  - edge input: no ID, another field, and a value that is not 0 or 1.
 *
 * And: only the one column changes, a token is made only for a user with none
 * and never shown, and the audit rows are those of the edit page.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_useraccess_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/user-list-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user list access DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('useraccess');
// The seed rows name only the columns the tests read.
$pdo->exec("SET SESSION sql_mode = ''");
// Some saves fail on purpose, and each one is logged.
ini_set('error_log', '/dev/null');
@mkdir(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);
FogTestHarness::setStatic('FOGBase', 'ajax', true);
// Identity reads the real user of an impersonation only from a session.
session_id('ula' . getmypid());
$t = new FogChecks();

/** The real user page, stubbed as EfdPageStub says. */
class UlaPage extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}
/** The events that ran, and what the listeners do. */
class UlaEvents
{
    /** @var bool whether the listener deletes the user who is saved */
    public static $delete = false;
    /** @var string[] */
    private static $_ran = [];
    /**
     * @param string $event the event that ran
     *
     * @return void
     */
    public static function add($event)
    {
        self::$_ran[] = $event;
    }
    /**
     * The events since the last call whose name starts so.
     *
     * @param string $start the start of the names
     *
     * @phpstan-impure
     *
     * @return string[]
     */
    public static function take($start)
    {
        $ran = array_values(preg_grep('/^' . $start . '/', self::$_ran) ?: []);
        self::$_ran = [];
        return $ran;
    }
}

const ULA_TOKEN = 'sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const ULA_SELF = 'You cannot disable your own account.';
const ULA_MORE = 'You cannot change how an account signs in when it has access that you do not have.';

/**
 * Sign in as a user, with the access that the database gives.
 *
 * @param int $id the user
 *
 * @return void
 */
$signIn = static function ($id) {
    $user = new User($id);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    $_SESSION = [Identity::SESSION_REAL => $id];
    FogTestHarness::setStatic('Authorization', '_permCache', []);
    Authorization::resetCache();
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $name => $value) {
        FogTestHarness::setStatic('SiteScope', $name, $value);
    }
};
/**
 * Puts the world back, signed in as anna.
 *
 * 1 anna and 4 boss are the administrators. 2 ben may view hosts, and has a
 * token. 3 carl has no role, no token and is API-only. 5 dora is a directory
 * user. 6 eve may edit users and view hosts.
 */
$seed = static function () use ($pdo, $signIn) {
    efdClear($pdo, [
        'users', 'roles', 'rolePermissions', 'roleUserAssoc', 'sites', 'siteUserMembers', 'auditLog', 'auditChange', 'history'
    ]);
    $user = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uDisplay`, `uAllowAPI`, `uAPIToken`, `uAPIOnly`, `uAuthSource`)'
        . " VALUES (?, ?, 'x', ?, ?, ?, ?, ?)"
    );
    foreach ([
        [1, 'anna', 'Anna', 0, '', 0, ''],
        [2, 'ben', 'Ben', 0, ULA_TOKEN, 0, ''],
        [3, 'carl', 'Carl', 0, '', 1, ''],
        [4, 'boss', 'Boss', 1, '', 0, ''],
        [5, 'dora', 'Dora', 0, '', 0, 'ldap'],
        [6, 'eve', 'Eve', 0, '', 0, '']
    ] as $row) {
        $user->execute($row);
    }
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin'), (2, 'viewer'), (3, 'editor')");
    $pdo->exec(
        "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*'), (2, 'host.view'),"
        . " (3, 'user.view'), (3, 'user.edit'), (3, 'host.view')"
    );
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (1, 4), (2, 2), (3, 6)');
    Audit::restoreCurrent(null);
    $signIn(1);
};
/** Every user, by ID. */
$users = static function () use ($pdo) {
    $rows = [];
    foreach ($pdo->query('SELECT * FROM `users` ORDER BY `uId`')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $rows[(int)$row['uId']] = $row;
    }
    return $rows;
};
/** What differs between two reads of every user: 'ID column old>new'. */
$diff = static function (array $before, array $after) {
    $out = [];
    foreach ($before + $after as $id => $unused) {
        foreach (($before[$id] ?? []) + ($after[$id] ?? []) as $column => $unusedToo) {
            $was = $before[$id][$column] ?? 'none';
            $now = $after[$id][$column] ?? 'none';
            if ($was !== $now) {
                $out[] = "$id $column " . ('uAPIToken' === $column ? 'changed' : "$was>$now");
            }
        }
    }
    return implode(', ', $out);
};
/** The IDs of the disabled users. */
$off = static function () use ($pdo) {
    return implode(',', $pdo->query('SELECT `uId` FROM `users` WHERE `uDisabled` <> 0 ORDER BY `uId`')->fetchAll(\PDO::FETCH_COLUMN));
};
/** One request: $work runs the handler of a new page. */
$request = static function ($id, $tab, array $post, callable $work) {
    efdRequest('user', $tab, $post);
    $GLOBALS['sub'] = '' === $tab ? 'access' : 'edit';
    $GLOBALS['id'] = $id;
    if (null === $id) {
        unset($GLOBALS['id']);
    }
    // The permission gate of a request writes this row first.
    Audit::restoreCurrent(null);
    Audit::record(['type' => 'route.gate', 'permission' => 'user.edit']);
    try {
        $work(new UlaPage());
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (array)$sent->body];
    }
    return [0, []];
};
/** One post of the user list. Answers [status, body]. */
$post = static function ($id, $field, $value) use ($request) {
    return $request($id, '', ['field' => $field, 'value' => $value], static function ($page) {
        $page->accessPost();
    });
};
/** The audit trail, without the times and the IDs of the rows. */
$trail = static function () use ($pdo) {
    return [
        $pdo->query('SELECT `alType`, `alOutcome`, `alPermission`, `alSubjectType`, `alSubjectID`, `alText` FROM `auditLog` ORDER BY `alID`')
            ->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT `acSubjectType`, `acSubjectID`, `acField`, `acOldValue`, `acNewValue` FROM `auditChange` ORDER BY `acID`')
            ->fetchAll(\PDO::FETCH_NUM)
    ];
};
$changes = static function () use ($trail) {
    // The first run of an event also records its name.
    return implode(', ', preg_grep('/^user /', array_map(static function (array $row) {
        return implode(' ', $row);
    }, $trail()[1])));
};
$denied = static function ($type) use ($pdo) {
    $s = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = ? AND `alOutcome` = 'denied'");
    $s->execute([$type]);
    return (int)$s->fetchColumn();
};
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
foreach (['USER_EDIT_POST', 'USER_EDIT_SUCCESS', 'USER_EDIT_FAIL'] as $event) {
    $hooks->register($event, static function () use ($event) {
        UlaEvents::add($event);
    });
}

// ------------------------------------------------- 1. enable and disable

foreach ([2 => 'ben', 3 => 'carl, who is API-only', 5 => 'dora of the directory'] as $id => $who) {
    $seed();
    $before = $users();
    UlaEvents::take('');
    $got = $post($id, 'enabled', '0');
    $t->check(
        "disable $who: 202 and no more than the text: " . json_encode($got),
        [202, ['msg' => 'User updated!', 'title' => 'User Update Success']] === $got
    );
    $t->check("disable $who: one column of one user: " . $diff($before, $users()), "$id uDisabled 0>1" === $diff($before, $users()));
    $t->check("disable $who: one audit change: " . $changes(), "user $id disabled 0 1" === $changes());
    $t->check("disable $who: the hooks of the edit page ran", ['USER_EDIT_POST', 'USER_EDIT_SUCCESS'] === UlaEvents::take('USER_EDIT'));
    // It sets the value and is no toggle.
    $got = $post($id, 'enabled', '0');
    $t->check(
        "disable $who again: 202 and no change: " . json_encode($got),
        202 === $got[0] && "$id uDisabled 0>1" === $diff($before, $users()) && "user $id disabled 0 1" === $changes()
    );
    $got = $post($id, 'enabled', '1');
    $t->check("enable $who: as before the disable: " . json_encode($got), 202 === $got[0] && $before === $users());
    $t->check("enable $who: one more audit change: " . $changes(), "user $id disabled 0 1, user $id disabled 1 0" === $changes());
}

// The edit page of the same user leaves the same rows.
$seed();
$post(2, 'enabled', '0');
$fromList = $trail();
$seed();
$got = $request(2, 'user-general', ['user' => 'ben', 'display' => 'Ben'], static function ($page) {
    $page->editPost();
});
$t->check(
    'the audit rows of a disable are those of the edit page: ' . json_encode($fromList),
    202 === $got[0] && '2' === $off() && 1 === count($fromList[1]) && $fromList === $trail()
);

// -------------------------------------------------------- 2. the guards

$seed();
$before = $users();
UlaEvents::take('');
$got = $post(1, 'enabled', '0');
$t->check('the own account: 400 with the text of today: ' . json_encode($got), 400 === $got[0] && ULA_SELF === ($got[1]['error'] ?? ''));
$t->check('the own account: nothing changed, and the refusal is in the audit log', $before === $users() && 1 === $denied('guard.selfdisable'));
$t->check('the own account: the failure hook of the edit page ran', ['USER_EDIT_POST', 'USER_EDIT_FAIL'] === UlaEvents::take('USER_EDIT'));

// boss is the mask, and anna is the real user.
foreach (['boss' => 4, 'anna' => 1] as $who => $id) {
    $seed();
    $signIn(4);
    $_SESSION = [Identity::SESSION_REAL => 1, Identity::SESSION_MASK => 4];
    $got = $post($id, 'enabled', '0');
    $t->check(
        "anna impersonates boss, and disables $who: refused: " . json_encode($got),
        400 === $got[0] && ULA_SELF === ($got[1]['error'] ?? '') && '' === $off()
    );
}

// The example of the brief: anna, ben and carl.
$seed();
$answers = [];
foreach ([1, 2, 3] as $id) {
    $answers[] = $post($id, 'enabled', '0')[0];
}
$t->check('anna, ben and carl: anna is refused, the others are disabled: ' . $off(), [400, 202, 202] === $answers && '2,3' === $off());

// Every administrator is ticked, in both orders.
foreach ([[1, 4], [4, 1]] as $order) {
    $seed();
    foreach ($order as $id) {
        $post($id, 'enabled', '0');
    }
    $t->check('every administrator ticked, ' . implode(' then ', $order) . ': one stays: ' . $off(), '4' === $off());
}
// anna is API-only, so boss and gus are the two who can sign in.
$seed();
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 1');
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (7, 'gus', 'x')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 7)');
$signIn(1);
$first = $post(4, 'enabled', '0');
$second = $post(7, 'enabled', '0');
$t->check(
    'two administrators who can sign in: the first goes, the second is refused: ' . json_encode([$first, $second]),
    202 === $first[0] && 400 === $second[0] && '4' === $off()
    && '' !== (string)($second[1]['error'] ?? '') && ULA_SELF !== $second[1]['error']
);

// eve holds user.edit and not '*'.
foreach ([
    'disables an administrator' => [4, 'enabled', '0', 0],
    'enables a disabled administrator' => [4, 'enabled', '1', 1],
    'turns the API access of an administrator off' => [4, 'api', '0', 0]
] as $what => list($id, $field, $value, $was)) {
    $seed();
    $pdo->exec("UPDATE `users` SET `uDisabled` = $was WHERE `uId` = $id");
    $signIn(6);
    $before = $users();
    $got = $post($id, $field, $value);
    $t->check(
        "a user with less access $what: 403: " . json_encode($got),
        403 === $got[0] && ULA_MORE === ($got[1]['error'] ?? '') && $before === $users() && 1 === $denied('guard.signin')
    );
}
$seed();
$pdo->exec('UPDATE `users` SET `uAllowAPI` = 0 WHERE `uId` = 4');
$signIn(6);
$before = $users();
$got = $post(4, 'api', '1');
$t->check('a user with less access gives an administrator API access: 403: ' . json_encode($got), 403 === $got[0] && $before === $users());
$pdo->exec("UPDATE `users` SET `uAPIOffBy` = 'signin' WHERE `uId` = 4");
$before = $users();
$got = $post(4, 'api', '0');
$t->check(
    'nor decides that an API access that a sign-in turned off stays off: 403: ' . json_encode($got),
    403 === $got[0] && ULA_MORE === ($got[1]['error'] ?? '') && $before === $users()
);
$got = $post(2, 'enabled', '0');
$t->check('and changes a user whose access they hold: ' . json_encode($got), 202 === $got[0] && '2' === $off());

// eve and ben are in site 10, carl is in site 11.
$seed();
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'ula-a'), (11, 'ula-b')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 6), (10, 2), (11, 3)');
$signIn(6);
$t->check(
    'the scope gate of the dispatcher tells the two sites apart',
    Authorization::objectInScope('user', 2) && !Authorization::objectInScope('user', 3)
);
$got = $post(3, 'enabled', '0');
$t->check('a user of another site is refused by the save too: ' . json_encode($got), 403 === $got[0] && '' === $off());
$got = $post(2, 'enabled', '0');
$t->check('a user of the own site is changed: ' . json_encode($got), 202 === $got[0] && '2' === $off());

// ----------------------------------------------------------- 3. API access

$none = ['msg' => 'User updated!', 'title' => 'User Update Success', 'notes' => []];
$seed();
$before = $users();
$got = $post(2, 'api', '1');
$t->check('API access on: 202, and the answer has no token: ' . json_encode($got), [202, $none] === $got);
$t->check('API access on: a stored token stays: ' . $diff($before, $users()), '2 uAllowAPI 0>1' === $diff($before, $users()));
$got = $post(2, 'api', '0');
$t->check('API access off: as before: ' . json_encode($got), 202 === $got[0] && !isset($got[1]['notes']) && $before === $users());

$seed();
$before = $users();
$got = $post(3, 'api', '1');
$made = $users()[3]['uAPIToken'];
$t->check('API access on for a user with no token: 202, and the answer has no token: ' . json_encode($got), [202, $none] === $got);
$t->check(
    'API access on for a user with no token: one is made: ' . $diff($before, $users()),
    '3 uAllowAPI 0>1, 3 uAPIToken changed' === $diff($before, $users()) && 1 === preg_match('/^sha256:[0-9a-f]{64}$/', $made)
);
$post(3, 'api', '1');
$post(3, 'api', '0');
$post(3, 'api', '1');
$t->check('and it stays after on, off and on', $made === $users()[3]['uAPIToken']);
$t->check('no audit row holds it', false === strpos(json_encode($trail()), $made));

// An off by a sign-in becomes the decision of the administrator.
$seed();
$pdo->exec("UPDATE `users` SET `uAPIOffBy` = 'signin' WHERE `uId` = 5");
$before = $users();
$got = $post(5, 'api', '0');
$t->check(
    'an off over an off by a sign-in is stored: ' . $diff($before, $users()),
    202 === $got[0] && '5 uAPIOffBy signin>' === $diff($before, $users())
);
(new User(5))->directoryApi(true, true);
$t->check('and the next sign-in does not turn it on', '0' === (string)$users()[5]['uAllowAPI']);

// What a sign-in plugin says about it.
$hooks->register('USER_API_LIMIT', static function ($args) {
    UlaEvents::add('USER_API_LIMIT');
    // Not a sentence: it is left out, and the rest is still a list.
    $args['notes'][] = 7;
    $args['notes'][] = 'HQ does not allow API access for ' . $args['User']->get('name') . '.';
});
$seed();
$got = $post(5, 'api', '1');
$t->check(
    'a directory user: changed, with the sentence of the plugin as a list: ' . json_encode($got),
    202 === $got[0] && '1' === (string)$users()[5]['uAllowAPI']
    && ['HQ does not allow API access for dora.'] === ($got[1]['notes'] ?? null)
);
$got = $post(5, 'api', '1');
$t->check('a second turn-on says it again: ' . json_encode($got), ['HQ does not allow API access for dora.'] === ($got[1]['notes'] ?? null));
$t->check('the plugin was asked for each turn-on', 2 === count(UlaEvents::take('USER_API_LIMIT')));
foreach ([['api', '0'], ['enabled', '0'], ['enabled', '1']] as list($field, $value)) {
    $got = $post(5, $field, $value);
    $t->check("$field $value asks no plugin: " . json_encode($got), 202 === $got[0] && [] === UlaEvents::take('USER_API_LIMIT') && !isset($got[1]['notes']));
}
$signIn(6);
$got = $post(4, 'api', '0');
$t->check('a refusal has no notes', 403 === $got[0] && !isset($got[1]['notes']) && [] === UlaEvents::take('USER_API_LIMIT'));
unset($hooks->data['USER_API_LIMIT']);
$hooks->register('USER_API_LIMIT', static function () {
    throw new \RuntimeException('no directory');
});
$seed();
$got = $post(5, 'api', '1');
$t->check('a plugin that throws does not stop the save: ' . json_encode($got), [202, $none] === $got && '1' === (string)$users()[5]['uAllowAPI']);
unset($hooks->data['USER_API_LIMIT']);

// ----------------------------------------------- 4. edge input and an error

UlaEvents::take('');
foreach ([
    'no field' => [null, '0'],
    'another field' => ['apionly', '1'],
    'the name of the model' => ['disabled', '1'],
    'a field in capitals' => ['API', '1'],
    'a list of fields' => [['enabled'], '0'],
    'no value' => ['enabled', null],
    'an empty value' => ['enabled', ''],
    'the value 2' => ['enabled', '2'],
    'the value -1' => ['api', '-1'],
    'the value 00' => ['api', '00'],
    'a value that is a word' => ['enabled', 'off'],
    'a list of values' => ['enabled', ['0']]
] as $what => list($field, $value)) {
    $seed();
    $before = $users();
    $got = $post(2, $field, $value);
    $t->check(
        "$what: 400 and nothing changed: " . json_encode($got),
        400 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), 'Nothing was changed.') && $before === $users()
    );
    $t->check("$what: the audit row says failed", 'failed' === ($trail()[0][0][1] ?? '') && [] === $trail()[1]);
}
$t->check('a request that is refused so runs no edit hook', [] === UlaEvents::take('USER_EDIT'));

foreach ([['enabled', '0'], ['api', '1']] as list($field, $value)) {
    $seed();
    $before = $users();
    $got = $post(null, $field, $value);
    $t->check(
        "no ID, $field: 404 and no new row: " . json_encode($got),
        404 === $got[0] && 'This user no longer exists.' === ($got[1]['error'] ?? '') && $before === $users()
    );
}
$t->check('and no edit hook', [] === UlaEvents::take('USER_EDIT'));

// Another administrator deletes the user after the page loaded them.
$hooks->register('USER_EDIT_POST', static function () use ($pdo) {
    if (UlaEvents::$delete) {
        $pdo->exec('DELETE FROM `users` WHERE `uId` = 3');
    }
});
foreach ([['enabled', '0'], ['api', '1']] as list($field, $value)) {
    $seed();
    UlaEvents::$delete = true;
    $got = $post(3, $field, $value);
    UlaEvents::$delete = false;
    $t->check(
        "a user who is deleted while $field is saved: no success and no new row: " . json_encode($got),
        $got[0] >= 400 && [1, 2, 4, 5, 6] === array_keys($users())
    );
}

$t->finish();
