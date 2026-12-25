<?php
/**
 * A caller changes how another account signs in only when they hold
 * everything that account holds.
 *
 * The fields are the name, the password, the API switches, the sign-in
 * source, and whether the account is on. The REST half builds the real router in a php-cgi child, for a
 * single edit, a bulk edit and a create. The page half calls User::save(),
 * which the user page calls. Both use one scratch database
 * (tests/lib/api-write-safety-db.php).
 *
 * Also: the database import runs the file as SQL, so it needs full access.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/user-signin-fields-guard-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (getenv('SIGNIN_IMPORT')) {
    require_once __DIR__ . '/lib/edit-field-db.php';
    FogTestHarness::boot('user-signin-import');
    efdBind(wsafePdo((string)getenv('SIGNIN_DB')), (string)getenv('SIGNIN_DB'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('SIGNIN_IMPORT'))]);
    $_FILES['dbFile'] = ['error' => UPLOAD_ERR_NO_FILE];
    (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))->newInstanceWithoutConstructor()->configPost();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP user signin fields guard db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1,'admin'),(2,'viewer')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1,'*'),(2,'host.view')");
$user = $pdo->prepare('INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`) VALUES (?, ?, ?, ?)');
$old = password_hash('old', PASSWORD_BCRYPT, ['cost' => 4]);
foreach ([[10, 'boss', ''], [11, 'peer', ''], [12, 'nobody', ''], [13, 'dir', 'ldap'], [14, 'second-admin', '']] as $u) {
    $user->execute([$u[0], $u[1], $old, $u[2]]);
}
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 10), (2, 11), (1, 14), (1, 1)');

$row = static function ($id) use ($pdo) {
    return $pdo->query("SELECT * FROM `users` WHERE `uId` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'guard.signin'")->fetchColumn();
};
$held = 'user.view,user.create,user.edit,host.view';
$new = 'N3w-Passw0rd-Test!';

// --- the REST routes ---------------------------------------------------------
$cases = [
    // label, user, body, permissions, allowed
    ['the password of an administrator', 10, ['password' => $new], $held, false],
    ['the name of an administrator', 10, ['name' => 'other'], $held, false],
    ['the API switch of an administrator', 10, ['api' => '0'], $held, false],
    ['the API-only switch of an administrator', 10, ['apionly' => '1'], $held, false],
    ['the type of an administrator', 10, ['type' => 1], $held, false],
    ['the display name of an administrator', 10, ['display' => 'The Boss'], $held, true],
    ['the name of an administrator, sent back in capitals', 10, ['name' => 'BOSS', 'display' => 'x'], $held, true],
    ['the password of a user the caller covers', 11, ['password' => $new], $held, true],
    ['the password of a user with one permission more', 11, ['password' => $new], 'user.view,user.edit', false],
    ['the password of a user with no role', 12, ['password' => $new], $held, true],
    ['the name of a user with no role', 12, ['name' => 'somebody'], $held, true],
    ['the name of a directory account', 13, ['name' => 'boss2'], $held, false],
    ['the sign-in source of a directory account', 13, ['authsource' => ''], $held, false],
    ['the sign-in source of a local account', 12, ['authsource' => 'ldap'], $held, false],
    ['the sign-in source, by an administrator', 13, ['authsource' => ''], '*', true],
    ['the password of an administrator, by an administrator', 10, ['password' => $new], '*', true],
];
foreach ($cases as list($label, $id, $body, $perms, $allowed)) {
    foreach (["user/$id" => [], 'user/join' => ['ids' => [$id]]] as $path => $ids) {
        if (count($ids) && isset($body['name'])) {
            continue; // A bulk edit has its own rule for a unique name.
        }
        $pdo->exec('DELETE FROM `auditLog`');
        $before = $row($id);
        $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/' . $path, json_encode($ids + $body), ['SNAP_PERMS' => $perms]);
        $changed = $before !== $row($id);
        $t->check(
            "PUT $path, $label: " . ($allowed ? 'stored' : '403 and unchanged') . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 220),
            $allowed ? $r['status'] < 300 && $changed : 403 === $r['status'] && !$changed
        );
        $t->check("PUT $path, $label: the refusal is in the audit log", ($allowed ? 0 : 1) === $denied());
        $user->closeCursor();
        $pdo->exec("DELETE FROM `users` WHERE `uId` = $id");
        $user->execute([$id, $before['uName'], $before['uPass'], $before['uAuthSource']]);
    }
}

// --- an account that is turned on or off ------------------------------------
foreach ([
    // label, user, disabled before, disabled sent, permissions, allowed
    ['an administrator', 10, 1, 0, $held, false],
    ['an administrator, by an administrator', 10, 1, 0, '*', true],
    ['a user the caller covers', 11, 1, 0, $held, true],
    ['an administrator who stays disabled', 10, 1, 1, $held, true],
    ['an administrator who is on', 10, 0, 1, $held, false],
    ['an administrator who is on, by an administrator', 10, 0, 1, '*', true],
    ['a user who is on and the caller covers', 11, 0, 1, $held, true],
    ['an administrator who stays on', 10, 0, 0, $held, true],
] as list($label, $id, $was, $value, $perms, $allowed)) {
    foreach (["user/$id" => [], "api/v1/user/$id" => [], 'user/join' => ['ids' => [$id]]] as $path => $ids) {
        $pdo->exec("UPDATE `users` SET `uDisabled` = $was WHERE `uId` = $id");
        $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/' . $path, json_encode($ids + ['disabled' => $value, 'display' => 'seen']), ['SNAP_PERMS' => $perms]);
        $now = $row($id);
        $t->check(
            "PUT $path disabled $value on $label: " . ($allowed ? 'stored' : '403 and unchanged') . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 220),
            ($allowed ? [false, (string)$value, 'seen'] : [true, (string)$was, ''])
                === [403 === $r['status'], (string)$now['uDisabled'], (string)$now['uDisplay']]
        );
        $pdo->exec("UPDATE `users` SET `uDisabled` = 0, `uDisplay` = '' WHERE `uId` = $id");
    }
}

// v2 takes only a token, over HTTPS.
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?), (1, ?, ?, 1, NULL)')
    ->execute(['v2-narrow', hash('sha256', 'fog_v2_narrow'), '["user.*","host.view"]', 'v2-full', hash('sha256', 'fog_v2_full')]);
foreach (['fog_v2_narrow' => 403, 'fog_v2_full' => 200] as $token => $want) {
    $r = wsafeRequest(__FILE__, $db, 'PATCH', '/fog/api/v2/users/10', json_encode(['disabled' => true]), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTPS' => 'on'], false);
    $t->check(
        "PATCH v2 users/10 turns an administrator off: $want, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        (403 === $want ? 403 === $r['status'] && false !== strpos($r['body'], 'You cannot change how an account signs in') : $r['status'] < 300)
        && (403 === $want ? '0' : '1') === (string)$row(10)['uDisabled']
    );
}
$pdo->exec('UPDATE `users` SET `uDisabled` = 0 WHERE `uId` = 10');

// --- a new account -----------------------------------------------------------
foreach (['' => 201, 'ldap' => 403] as $source => $want) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/api/v1/user',
        json_encode(['name' => 'made' . $want, 'password' => $new] + ('' === $source ? [] : ['authsource' => $source])),
        ['SNAP_PERMS' => $held]
    );
    $made = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `uName` = 'made$want'")->fetchColumn();
    $t->check(
        "POST user with the source '$source' is $want, got " . $r['status'] . ' ' . substr($r['body'], 0, 220),
        $want === $r['status'] && (201 === $want ? 1 : 0) === $made
    );
}

$before = $row(10);
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/user', json_encode(['name' => 'boss', 'password' => $new]), ['SNAP_PERMS' => $held]);
$t->check('POST user with the name of an administrator changes nothing, got ' . $r['status'], $r['status'] >= 400 && $before === $row(10));
// One refusal in a bulk edit writes no row at all.
$before = $row(11);
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/user/join', json_encode(['ids' => [11, 10], 'password' => $new]), ['SNAP_PERMS' => $held]);
$t->check('a bulk edit with one refused user writes neither, got ' . $r['status'], 403 === $r['status'] && $before === $row(11));

// --- a token with a scope list -----------------------------------------------
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)')
    ->execute(['narrow', hash('sha256', 'fog_signin_narrow'), '["user.*","host.view"]']);
foreach ([1 => 403, 10 => 403, 11 => 200] as $id => $want) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'PUT',
        '/fog/api/v1/user/' . $id,
        json_encode(['password' => $new]),
        ['HTTP_AUTHORIZATION' => 'Bearer fog_signin_narrow'],
        false
    );
    $t->check("a narrow token of an administrator sets the password of user $id: $want, got " . $r['status'], $want === $r['status']);
    if (403 === $want) {
        $t->check(
            "and the answer names the missing scope ($id)",
            false !== strpos((string)($r['headers']['www-authenticate'] ?? ''), 'insufficient_scope')
        );
    }
}

// --- the page, sites and the sign-in -----------------------------------------
FogTestHarness::boot('user-signin-fields-guard');
$own = wsafePdo($db);
$own->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$own->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($own, $db);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$save = static function ($id, $key, $value) {
    try {
        (new User($id))->set($key, $value)->save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$as($held);
$t->check('User::save() refuses the password of an administrator', 403 === $save(10, 'password', $new));
$t->check('User::save() stores the caller\'s own password', 0 === $save(1, 'password', $new));
$t->check('User::save() stores the caller\'s own name', 0 === $save(1, 'name', 'me') && 'me' === $row(1)['uName']);
$t->check('and the password is the new one', password_verify($new, $row(1)['uPass']));
$t->check('a save without an id does not take over a name', 403 === $save(0, 'name', 'boss'));
$t->check('nor does one with a space before the name', 403 === $save(0, 'name', ' boss'));
$pdo->exec('RENAME TABLE `users` TO `usersAway`');
$t->check('a name that cannot be looked up is not a free name', 500 === $save(0, 'name', 'boss'));
$pdo->exec('RENAME TABLE `usersAway` TO `users`');
// The page of the administrator was open while another one renamed it.
$open = (new User(10))->editBaselineData();
$pdo->exec("UPDATE `users` SET `uName` = 'boss-new', `uAPIOnly` = 1 WHERE `uId` = 10");
$page = (new User(10))->setEditBaseline($open['fields'] ?? $open);
$page->set('name', 'boss')->set('apionly', 0)->set('display', 'late');
$code = 0;
try {
    $page->save();
} catch (\Exception $e) {
    $code = (int)$e->getCode();
}
$t->check("an old page saves the display name, got $code", 0 === $code && 'late' === $row(10)['uDisplay'] && 'boss-new' === $row(10)['uName'] && 1 === (int)$row(10)['uAPIOnly']);
$pdo->exec("UPDATE `users` SET `uName` = 'boss', `uAPIOnly` = 0 WHERE `uId` = 10");
// A posted baseline of '' does not free an API switch: '' is stored as 0.
$pdo->exec('UPDATE `users` SET `uAllowAPI` = 1 WHERE `uId` = 10');
$page = (new User(10))->setEditBaseline(['api' => User::editHash('')]);
$code = 0;
try {
    $page->set('api', '')->save();
} catch (\Exception $e) {
    $code = (int)$e->getCode();
}
$t->check("a false baseline does not turn the API off, got $code", 403 === $code && 1 === (int)$row(10)['uAllowAPI']);
// A failed read of the account's permissions is not "holds nothing".
$pdo->exec('RENAME TABLE `roleUserAssoc` TO `roleUserAssocAway`');
$as($held);
$t->check('a permission read that fails refuses', 403 === $save(10, 'password', $new));
$pdo->exec('RENAME TABLE `roleUserAssocAway` TO `roleUserAssoc`');
$as($held);
$pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 10');
$t->check('User::save() does not turn an administrator on', 403 === $save(10, 'disabled', 0) && 1 === (int)$row(10)['uDisabled']);
$pdo->exec('UPDATE `users` SET `uDisabled` = 0 WHERE `uId` = 10');
$t->check('User::save() does not turn an administrator off', 403 === $save(10, 'disabled', 1) && 0 === (int)$row(10)['uDisabled']);
$t->check('User::save() leaves a save with no sign-in change free', 0 === $save(10, 'display', 'again'));

// An old MD5 password is hashed again at sign-in, while another account is
// still signed in. That save is the person's own.
$pdo->exec("UPDATE `users` SET `uPass` = MD5('legacy') WHERE `uId` = 10");
$t->check('an old password still signs in', true === (new User())->passwordValidate('boss', 'legacy'));
$t->check('and is hashed again', 0 === strpos($row(10)['uPass'], '$2y$'));

$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one'), (902, 'two')");
$pdo->exec('DELETE FROM `siteUserMembers`');
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1), (901, 11), (902, 12)');
foreach ([11 => 200, 12 => 403] as $id => $want) {
    $code = $save($id, 'password', $new);
    $t->check(
        'a user of site ' . (11 === $id ? 'one' : 'two') . " for a caller in site one: $want, got $code",
        (200 === $want ? 0 : 403) === $code
    );
}

// --- the database import -----------------------------------------------------
// The page ends with exit, so each request runs in a child.
foreach (['settings.view,settings.edit' => false, '*' => true] as $perms => $allowed) {
    $out = shell_exec(
        'SIGNIN_IMPORT=' . escapeshellarg($perms) . ' SIGNIN_DB=' . escapeshellarg($db) . ' '
        . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null'
    );
    $refused = false !== strpos((string)$out, 'Only a user with full access can import a database.');
    $t->check(
        "an import with '$perms' is " . ($allowed ? 'read' : 'refused') . ', got ' . substr((string)$out, 0, 200),
        $allowed ? !$refused && false !== strpos((string)$out, 'No file was uploaded') : $refused
    );
}

$t->finish();
